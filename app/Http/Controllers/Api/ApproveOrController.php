<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\PtDatabaseService;
use App\Services\WahaService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ApproveOrController extends Controller
{
    public function __construct(
        private PtDatabaseService $ptService,
        private WahaService $wahaService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $allowedPts = $this->ptService->allowedPts($user);
        $targetPts = $this->ptService->resolveTargetPts($user, $request->query('pt'));

        if ($targetPts === null) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Anda tidak memiliki akses ke database PT tersebut.',
            ], 403);
        }

        $search = $request->query('search');
        $today = now()->toDateString();

        $items = $this->ptService->queryUnion($targetPts, function ($db) use ($search, $today) {
            $rows = $db->table('or130a as a')
                ->leftJoin('tb_cab as c', DB::raw('SUBSTR(a.so_nocust, 1, 1)'), '=', 'c.kd_cab')
                ->where('a.so_hdate', '<=', $today)
                ->whereRaw("COALESCE(a.so_cekstat, '') = ''")
                ->where('a.so_status', '@')
                ->where('a.so_dtso', '>=', '2021-01-01')
                ->when($search, function ($q) use ($search) {
                    $q->where(function ($sub) use ($search) {
                        $sub->where('a.so_nocust', 'like', "%{$search}%")
                            ->orWhere('a.so_name', 'like', "%{$search}%")
                            ->orWhere('a.so_kota', 'like', "%{$search}%")
                            ->orWhere('c.nm_cab', 'like', "%{$search}%");
                    });
                })
                ->selectRaw('a.so_noso, a.so_kota as jns, c.nm_cab as cabang, a.so_nocust as toko, a.so_name as nm_toko, a.so_harga')
                ->get();

            if ($rows->isEmpty()) {
                return collect();
            }

            $validNoso = $db->table('or131a')
                ->whereIn('so_noso', $rows->pluck('so_noso')->unique()->all())
                ->distinct()
                ->pluck('so_noso')
                ->flip();

            return $rows
                ->filter(fn ($row) => $validNoso->has($row->so_noso))
                ->groupBy('toko')
                ->map(function ($group) {
                    $first = $group->first();

                    return (object) [
                        'jns' => $first->jns,
                        'cabang' => $first->cabang,
                        'toko' => $first->toko,
                        'nm_toko' => $first->nm_toko,
                        'harga' => (int) $group->sum('so_harga'),
                    ];
                })
                ->values();
        });

        return response()->json([
            'success' => true,
            'message' => 'Berhasil mengambil daftar Approve OR',
            'data' => [
                'allowed_pts' => array_values(array_map(fn ($pt) => [
                    'code' => $pt['code'],
                    'name' => $pt['name'],
                ], $allowedPts)),
                'show_all_tab' => count($allowedPts) > 1,
                'summary' => [
                    'total_amount' => $items->sum('harga'),
                    'total_count' => $items->count(),
                ],
                'items' => $items,
            ],
        ]);
    }

    public function show(Request $request, string $pt, string $toko): JsonResponse
    {
        $targetPts = $this->ptService->resolveTargetPts($request->user(), $pt);

        if ($targetPts === null || empty($targetPts)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Anda tidak memiliki akses ke database PT tersebut.',
            ], 403);
        }

        $entity = reset($targetPts);

        return response()->json([
            'success' => true,
            'message' => 'Berhasil mengambil detail cek kredit OR',
            'data' => $this->buildCreditSummary($entity, $toko),
        ]);
    }

    public function sendDetail(Request $request, string $pt, string $toko): JsonResponse
    {
        $targetPts = $this->ptService->resolveTargetPts($request->user(), $pt);

        if ($targetPts === null || empty($targetPts)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Anda tidak memiliki akses ke database PT tersebut.',
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:255'],
            'role_ids' => ['sometimes', 'array'],
            'role_ids.*' => ['integer', 'exists:roles,id'],
        ]);

        $entity = reset($targetPts);
        $cooldownKey = "waha_send_detail:{$entity['code']}:{$toko}";
        if (! Cache::add($cooldownKey, true, now()->addSeconds(60))) {
            return response()->json([
                'success' => false,
                'message' => 'Detail OR baru saja dikirim. Tunggu 1 menit sebelum mengirim ulang.',
            ], 429);
        }

        $summary = $this->buildCreditSummary($entity, $toko);
        $storeName = DB::connection($entity['connection'])
            ->table('or130a')
            ->where('so_nocust', $toko)
            ->value('so_name') ?? $toko;

        $recipientsQuery = User::query()
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->where(function ($q) {
                $q->where('is_superadmin', true)->orWhereHas('roles');
            });

        if (! empty($validated['role_ids'])) {
            $roleIds = $validated['role_ids'];
            $recipientsQuery->whereHas('roles', fn ($q) => $q->whereIn('roles.id', $roleIds));
        }

        $recipients = $recipientsQuery->get();

        $results = [];
        $sentCount = 0;
        $failedCount = 0;

        foreach ($recipients as $recipient) {
            $message = $this->formatWahaDetailMessage($summary, $storeName, $recipient->name, $validated['notes'] ?? null);
            $result = $this->wahaService->sendText($recipient->phone, $message);
            $result['sent'] ? $sentCount++ : $failedCount++;

            $results[] = [
                'user_id' => $recipient->id,
                'name' => $recipient->name,
                'phone' => $recipient->phone,
                'sent' => $result['sent'],
                'error' => $result['error'],
            ];
        }

        if ($sentCount > 0) {
            Cache::forever($this->sentDetailFlagKey($entity['code'], $toko), true);
        }

        return response()->json([
            'success' => true,
            'message' => "Detail OR dikirim ke {$sentCount} penerima WA",
            'data' => [
                'sent_count' => $sentCount,
                'failed_count' => $failedCount,
                'recipients' => $results,
            ],
        ]);
    }

    private function buildCreditSummary(array $entity, string $toko): array
    {
        $db = DB::connection($entity['connection']);
        $today = Carbon::today();

        $pendingOrAmount = (int) $db->table('or130a')
            ->where('so_nocust', $toko)
            ->where('so_hdate', '<=', $today->toDateString())
            ->whereRaw("COALESCE(so_cekstat, '') = ''")
            ->where('so_status', '@')
            ->where('so_dtso', '>=', '2021-01-01')
            ->sum('so_harga');

        $hasAr010a = Schema::connection($entity['connection'])->hasTable('ar010a');
        $customer = $hasAr010a
            ? $db->table('ar010a')->select('mp_nocust', 'mp_custno', 'mp_t_cost')->where('mp_nocust', $toko)->first()
            : null;

        $groupCode = $customer?->mp_custno ?: null;
        $limit = (int) ($customer?->mp_t_cost ?? 0);

        $relatedStores = ($hasAr010a && $groupCode)
            ? $db->table('ar010a')->where('mp_custno', $groupCode)->pluck('mp_nocust')->all()
            : [$toko];

        if (empty($relatedStores)) {
            $relatedStores = [$toko];
        }

        $totalDoDebt = 0;
        $totalArDebt = 0;
        $ovdLt50 = 0;
        $ovd5070 = 0;
        $ovdGt70 = 0;
        $debtByPt = [];

        foreach (PtDatabaseService::ENTITIES as $ptCode => $ptInfo) {
            $ptDb = DB::connection($ptInfo['connection']);

            $ptStores = ($groupCode && Schema::connection($ptInfo['connection'])->hasTable('ar010a'))
                ? $ptDb->table('ar010a')->where('mp_custno', $groupCode)->pluck('mp_nocust')->all()
                : $relatedStores;

            if (empty($ptStores)) {
                $debtByPt[$ptCode] = ['belum_jadi_faktur' => 0, 'piutang_faktur' => 0, 'total' => 0];
                continue;
            }

            $doDebt = (int) $ptDb->table('sa131a')
                ->where('do_grdo', 'like', 'D%')
                ->where('do_statux', '@')
                ->whereIn('do_nocust', $ptStores)
                ->selectRaw("COALESCE(SUM(CASE WHEN do_status = '@' AND COALESCE(do_nofak, '') = '' AND do_qty != 0 THEN do_harga WHEN COALESCE(do_status, '') = '' THEN do_harga ELSE 0 END), 0) as hutang")
                ->value('hutang');

            $arRows = $ptDb->table('ar020a')
                ->where('fa_grfak', 'FT')
                ->where('fa_status', '@')
                ->whereIn('fa_nocust', $ptStores)
                ->selectRaw('fa_dtdue, (fa_harga - fa_hgkas) as sisa')
                ->get();

            $arDebt = 0;
            foreach ($arRows as $arRow) {
                $sisa = (int) $arRow->sisa;
                $arDebt += $sisa;

                if ($sisa <= 0 || empty($arRow->fa_dtdue)) {
                    continue;
                }

                $daysOverdue = (int) Carbon::parse($arRow->fa_dtdue)->diffInDays($today, false);
                if ($daysOverdue > 70) {
                    $ovdGt70 += $sisa;
                } elseif ($daysOverdue >= 50) {
                    $ovd5070 += $sisa;
                } elseif ($daysOverdue > 0) {
                    $ovdLt50 += $sisa;
                }
            }

            $ptTotal = $doDebt + $arDebt;
            $debtByPt[$ptCode] = [
                'belum_jadi_faktur' => $doDebt,
                'piutang_faktur' => $arDebt,
                'total' => $ptTotal,
            ];
            $totalDoDebt += $doDebt;
            $totalArDebt += $arDebt;
        }

        $totalDebt = $totalDoDebt + $totalArDebt;

        return [
            'pt_code' => $entity['code'],
            'pt_name' => $entity['name'],
            'toko' => $toko,
            'group_code' => $groupCode,
            'related_stores' => $relatedStores,
            'limit' => $limit,
            'nilai_or' => $pendingOrAmount,
            'belum_jadi_faktur' => $totalDoDebt,
            'piutang_faktur' => $totalArDebt,
            'total_hutang' => $totalDebt,
            'ovd_lt_50' => $ovdLt50,
            'ovd_50_70' => $ovd5070,
            'ovd_gt_70' => $ovdGt70,
            // shortcut: giro titip tables are not yet mapped; defaults to 0 until giro table schema is provided
            'giro_lt_50' => 0,
            'giro_gt_50' => 0,
            'debt_by_pt' => $debtByPt,
            'is_over_limit' => ($totalDebt + $pendingOrAmount) > $limit,
            'has_sent_detail' => (bool) Cache::get($this->sentDetailFlagKey($entity['code'], $toko), false),
        ];
    }

    private function formatWahaDetailMessage(array $summary, string $storeName, string $recipientName, ?string $notes): string
    {
        $fmt = fn (int $n) => 'Rp '.number_format($n, 0, ',', '.');
        $statusLimit = $summary['is_over_limit'] ? 'OVER LIMIT' : 'AMAN';

        $lines = [
            "Halo *{$recipientName}*, berikut detail pengajuan OR ({$summary['pt_code']}):",
            "Toko: {$storeName} ({$summary['toko']})",
            'Nilai OR: '.$fmt($summary['nilai_or']),
            'Belum Jadi Faktur: '.$fmt($summary['belum_jadi_faktur']),
            'Piutang Faktur: '.$fmt($summary['piutang_faktur']),
            'Total Hutang: '.$fmt($summary['total_hutang']),
            'OVD < 50: '.$fmt($summary['ovd_lt_50']),
            'OVD 50-70: '.$fmt($summary['ovd_50_70']),
            'OVD > 70: '.$fmt($summary['ovd_gt_70']),
            'Limit Kredit: '.$fmt($summary['limit']),
            "Status Limit: {$statusLimit}",
            'Waktu: '.now()->format('d/m/Y H:i'),
        ];

        if (! empty($notes)) {
            $lines[] = "Catatan: {$notes}";
        }

        return implode("\n", $lines);
    }

    private function sentDetailFlagKey(string $ptCode, string $toko): string
    {
        return "waha_sent_detail_flag:{$ptCode}:{$toko}";
    }

    public function approve(Request $request, string $pt, string $toko): JsonResponse
    {
        $targetPts = $this->ptService->resolveTargetPts($request->user(), $pt);

        if ($targetPts === null || empty($targetPts)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Anda tidak memiliki akses ke database PT tersebut.',
            ], 403);
        }

        $validated = $request->validate([
            'so_noso' => ['required', 'array', 'min:1'],
            'so_noso.*' => ['required', 'string', 'max:55'],
            'notes' => ['nullable', 'string', 'max:255'],
            'cabang' => ['nullable', 'string', 'max:20'],
        ]);

        $selectedNoSo = array_values(array_unique(array_filter(
            array_map('trim', $validated['so_noso']),
            fn (string $noSo) => $noSo !== ''
        )));

        if (empty($selectedNoSo)) {
            return response()->json([
                'success' => false,
                'message' => 'Daftar nomor OR (so_noso) tidak boleh kosong.',
            ], 422);
        }

        $entity = reset($targetPts);
        $db = DB::connection($entity['connection']);
        $now = now();
        $today = $now->toDateString();
        $currentTime = $now->toTimeString();

        try {
            $db->beginTransaction();

            $pendingRows = $db->table('or130a')
                ->where('so_nocust', $toko)
                ->whereIn('so_noso', $selectedNoSo)
                ->where('so_hdate', '<=', $today)
                ->whereRaw("COALESCE(so_cekstat, '') = ''")
                ->where('so_status', '@')
                ->where('so_dtso', '>=', '2021-01-01')
                ->lockForUpdate()
                ->get(['so_noso', 'so_name', 'so_harga']);

            if ($pendingRows->isEmpty()) {
                $db->rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Tidak ada OR pending yang sesuai dengan nomor OR yang dipilih.',
                ], 404);
            }

            $matchedNoSo = $pendingRows->pluck('so_noso')->all();
            $totalNominal = (int) $pendingRows->sum('so_harga');
            $firstRecord = $pendingRows->first();

            // Step A: Update status header OR (or130a)
            $updateData = [
                'so_cekstat' => '@',
                'so_appdate' => $today,
                'so_apptime' => $currentTime,
                'so_ket3' => 'MOBILE',
                'so_huser' => $request->user()->name,
            ];
            if (! empty($validated['notes'])) {
                $updateData['so_ket1'] = $validated['notes'];
            }

            $affected = $db->table('or130a')
                ->where('so_nocust', $toko)
                ->whereIn('so_noso', $matchedNoSo)
                ->whereRaw("COALESCE(so_cekstat, '') = ''")
                ->update($updateData);

            // Resolve customer induk (KdToko) and cabang dynamically
            $kdToko = $db->table('ar010a')
                ->where('mp_nocust', $toko)
                ->value('mp_custno');
            $kdToko = ! empty($kdToko) ? trim((string) $kdToko) : $toko;

            $cabang = $validated['cabang']
                ?? $db->table('tb_cab')->where('kd_cab', substr($toko, 0, 1))->value('nm_cab')
                ?? '';

            $apUser = substr((string) ($request->user()->username ?? $request->user()->name ?? ''), 0, 25);
            $note = substr("{$kdToko} || {$kdToko} || " . implode(', ', $matchedNoSo) . " = {$totalNominal}", 0, 500);

            // Step B: Insert history approval limit (applimit)
            $db->table('applimit')->insert([
                'Cabang' => substr((string) $cabang, 0, 20),
                'KdToko' => substr($kdToko, 0, 20),
                'Note' => $note,
                'HUser' => 'APP',
                'HDate' => $today,
                'APUser' => $apUser,
                'APDate' => $today,
                'APTime' => $currentTime,
                'Status' => '1',
                'Akses' => '1',
                'Nominal' => $totalNominal,
            ]);

            // Step C: Master Induk (ar010a) — tidak ada update khusus di codebase, dibiarkan agar tidak bentrok dengan Step D.
            // Step D: Reset hutang dan faktur seluruh customer anak yang berinduk ke KdToko
            $updatedChildren = $db->table('ar010a')
                ->where('mp_nocust', '!=', $kdToko)
                ->where('mp_custno', $kdToko)
                ->update([
                    'mp_hutang' => 0,
                    'mp_faktur' => '',
                ]);

            $db->table('activity_logs')->insert([
                'type' => 'or_approved',
                'title' => "Approve OR {$toko}",
                'description' => "{$firstRecord->so_name} ({$affected} SO) - Rp " . number_format($totalNominal, 0, ',', '.'),
                'occurred_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }

            return response()->json([
                'success' => false,
                'message' => 'Gagal memproses approval OR: ' . $e->getMessage(),
            ], 500);
        }

        Cache::forget($this->sentDetailFlagKey($entity['code'], $toko));

        return response()->json([
            'success' => true,
            'message' => 'OR toko berhasil di-approve',
            'data' => [
                'pt_code' => $entity['code'],
                'toko' => $toko,
                'kd_toko' => $kdToko,
                'status' => '@',
                'so_noso' => $matchedNoSo,
                'updated_count' => $affected,
                'updated_children_count' => $updatedChildren,
                'total_amount' => $totalNominal,
            ],
        ]);
    }

    public function reject(Request $request, string $pt, string $toko): JsonResponse
    {
        return $this->updateStatus($request, $pt, $toko, 'R');
    }

    private function updateStatus(Request $request, string $pt, string $toko, string $cekStat): JsonResponse
    {
        $targetPts = $this->ptService->resolveTargetPts($request->user(), $pt);

        if ($targetPts === null || empty($targetPts)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: Anda tidak memiliki akses ke database PT tersebut.',
            ], 403);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $entity = reset($targetPts);
        $db = DB::connection($entity['connection']);

        $pendingQuery = $db->table('or130a')
            ->where('so_nocust', $toko)
            ->where('so_hdate', '<=', now()->toDateString())
            ->whereRaw("COALESCE(so_cekstat, '') = ''")
            ->where('so_status', '@')
            ->where('so_dtso', '>=', '2021-01-01');

        $totalAmount = (int) (clone $pendingQuery)->sum('so_harga');
        $firstRecord = (clone $pendingQuery)->first();

        if (! $firstRecord) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada OR pending untuk toko tersebut.',
            ], 404);
        }

        $now = now();
        $updateData = [
            'so_cekstat' => $cekStat,
            'so_appdate' => $now->toDateString(),
            'so_apptime' => $now->format('H:i:s'),
            'so_huser' => $request->user()->name,
        ];
        if (! empty($validated['notes'])) {
            $updateData['so_ket1'] = $validated['notes'];
        }
        $affected = $pendingQuery->update($updateData);
        Cache::forget($this->sentDetailFlagKey($entity['code'], $toko));

        $actionLabel = $cekStat === 'Y' ? 'Approve OR' : 'Reject OR';
        $db->table('activity_logs')->insert([
            'type' => $cekStat === 'Y' ? 'or_approved' : 'or_rejected',
            'title' => "{$actionLabel} {$toko}",
            'description' => "{$firstRecord->so_name} ({$affected} SO) - Rp ".number_format($totalAmount, 0, ',', '.'),
            'occurred_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return response()->json([
            'success' => true,
            'message' => $cekStat === 'Y' ? 'OR toko berhasil di-approve' : 'OR toko berhasil di-reject',
            'data' => [
                'pt_code' => $entity['code'],
                'toko' => $toko,
                'status' => $cekStat,
                'updated_count' => $affected,
                'total_amount' => $totalAmount,
            ],
        ]);
    }
}
