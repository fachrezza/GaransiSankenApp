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
use Illuminate\Support\Facades\Log;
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

        $items = $this->ptService->queryUnion($targetPts, function ($db, $code, $pt) use ($search, $today) {
            $schema = Schema::connection($pt['connection']);
            if (! $schema->hasTable('or130a') || ! $schema->hasTable('or131a')) {
                return collect();
            }

            $cabMap = $schema->hasTable('tb_cab')
                ? $db->table('tb_cab')->pluck('nm_cab', 'kd_cab')
                : collect();

            $matchingCabCodes = $search
                ? $cabMap->filter(fn ($nm) => stripos((string) $nm, $search) !== false)->keys()->all()
                : [];

            $rows = $db->table('or130a as a')
                ->where('a.so_hdate', '<=', $today)
                ->whereRaw("COALESCE(a.so_cekstat, '') = ''")
                ->where('a.so_status', '@')
                ->where('a.so_dtso', '>=', '2021-01-01')
                ->when($search, function ($q) use ($search, $matchingCabCodes) {
                    $q->where(function ($sub) use ($search, $matchingCabCodes) {
                        $sub->where('a.so_nocust', 'like', "%{$search}%")
                            ->orWhere('a.so_name', 'like', "%{$search}%")
                            ->orWhere('a.so_kota', 'like', "%{$search}%");

                        foreach ($matchingCabCodes as $kdCab) {
                            $sub->orWhere('a.so_nocust', 'like', "{$kdCab}%");
                        }
                    });
                })
                ->select('a.so_noso', 'a.so_kota as jns', 'a.so_nocust as toko', 'a.so_name as nm_toko', 'a.so_harga')
                ->get();

            if ($rows->isEmpty()) {
                return collect();
            }

            $validNoso = collect();
            foreach ($rows->pluck('so_noso')->unique()->chunk(500) as $chunk) {
                $found = $db->table('or131a')
                    ->whereIn('so_noso', $chunk->all())
                    ->distinct()
                    ->pluck('so_noso');
                $validNoso = $validNoso->merge($found);
            }
            $validNosoSet = $validNoso->flip();

            return $rows
                ->filter(fn ($row) => $validNosoSet->has($row->so_noso))
                ->groupBy('toko')
                ->map(function ($group) use ($cabMap) {
                    $first = $group->first();

                    return (object) [
                        'jns' => $first->jns,
                        'cabang' => $cabMap->get(substr((string) $first->toko, 0, 1)),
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
        $targetPts = $this->ptService->resolveTargetPts($request->user(), $pt, false);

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
        $targetPts = $this->ptService->resolveTargetPts($request->user(), $pt, false);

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
        if (Cache::has($cooldownKey)) {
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
                'phone' => $this->maskPhone((string) $recipient->phone),
                'sent' => $result['sent'],
                'error' => $result['error'],
            ];
        }

        if ($sentCount > 0) {
            Cache::put($cooldownKey, true, now()->addSeconds(60));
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
        $todayString = $today->toDateString();

        $orList = $this->buildOrList($db, $entity['connection'], $toko, $todayString);
        $pendingOrAmount = array_sum(array_column($orList, 'so_harga'));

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
            try {
                $ptDb = DB::connection($ptInfo['connection']);
                $ptSchema = Schema::connection($ptInfo['connection']);

                $ptStores = ($groupCode && $ptSchema->hasTable('ar010a'))
                    ? $ptDb->table('ar010a')->where('mp_custno', $groupCode)->pluck('mp_nocust')->all()
                    : $relatedStores;

                if (empty($ptStores)) {
                    $debtByPt[$ptCode] = ['belum_jadi_faktur' => 0, 'piutang_faktur' => 0, 'total' => 0];
                    continue;
                }

                $doDebt = $ptSchema->hasTable('sa131a')
                    ? (int) $ptDb->table('sa131a')
                        ->where('do_grdo', 'like', 'D%')
                        ->where('do_statux', '@')
                        ->whereIn('do_nocust', $ptStores)
                        ->selectRaw("COALESCE(SUM(CASE WHEN do_status = '@' AND COALESCE(do_nofak, '') = '' AND do_qty != 0 THEN do_harga WHEN COALESCE(do_status, '') = '' THEN do_harga ELSE 0 END), 0) as hutang")
                        ->value('hutang')
                    : 0;

                $arDebt = 0;
                if ($ptSchema->hasTable('ar020a')) {
                    $hasDueDate = $ptSchema->hasColumn('ar020a', 'fa_dtdue');
                    $arRows = $ptDb->table('ar020a')
                        ->where('fa_grfak', 'FT')
                        ->where('fa_status', '@')
                        ->whereIn('fa_nocust', $ptStores)
                        ->selectRaw(($hasDueDate ? 'fa_dtdue' : 'NULL as fa_dtdue').', (fa_harga - fa_hgkas) as sisa')
                        ->get();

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
                }

                $ptTotal = $doDebt + $arDebt;
                $debtByPt[$ptCode] = [
                    'belum_jadi_faktur' => $doDebt,
                    'piutang_faktur' => $arDebt,
                    'total' => $ptTotal,
                ];
                $totalDoDebt += $doDebt;
                $totalArDebt += $arDebt;
            } catch (\Throwable $e) {
                Log::warning("Gagal membaca hutang PT {$ptCode} untuk toko {$toko}: {$e->getMessage()}");
                $debtByPt[$ptCode] = ['belum_jadi_faktur' => 0, 'piutang_faktur' => 0, 'total' => 0];
            }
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
            'or_list' => $orList,
        ];
    }

    /**
     * Build pending OR header list with detail items from or130a and or131a.
     */
    private function buildOrList($db, string $connection, string $toko, string $today): array
    {
        $schema = Schema::connection($connection);
        if (! $schema->hasTable('or130a') || ! $schema->hasTable('or131a')) {
            return [];
        }

        $headers = $db->table('or130a')
            ->where('so_nocust', $toko)
            ->where('so_hdate', '<=', $today)
            ->whereRaw("COALESCE(so_cekstat, '') = ''")
            ->where('so_status', '@')
            ->where('so_dtso', '>=', '2021-01-01')
            ->orderBy('so_dtso')
            ->orderBy('so_noso')
            ->get(['so_noso', 'so_dtso', 'so_status', 'so_harga']);

        if ($headers->isEmpty()) {
            return [];
        }

        $columns = $schema->getColumnListing('or131a');
        $pickCol = fn (array $candidates) => collect($candidates)->first(fn ($col) => in_array($col, $columns, true));

        $codeCol = $pickCol(['so_kdbrg', 'so_kode', 'kd_brg', 'item_code']);
        $nameCol = $pickCol(['brg_nama', 'nm_brg', 'so_nmbrg', 'so_nama', 'item_name', 'nama_barang']);
        $qtyCol = $pickCol(['so_qty', 'qty']);
        $priceCol = $pickCol(['so_harga', 'unit_price', 'harga']);

        $selectCols = array_values(array_unique(array_filter(['so_noso', $codeCol, $nameCol, $qtyCol, $priceCol])));
        $detailRows = collect();
        foreach ($headers->pluck('so_noso')->unique()->chunk(500) as $chunk) {
            $detailRows = $detailRows->concat(
                $db->table('or131a')->whereIn('so_noso', $chunk->all())->get($selectCols)
            );
        }

        $productNames = collect();
        if (! $nameCol && $codeCol && $schema->hasTable('products') && $schema->hasColumns('products', ['sku', 'name'])) {
            $codes = $detailRows->pluck($codeCol)->filter()->unique()->values()->all();
            if (! empty($codes)) {
                $productNames = $db->table('products')->whereIn('sku', $codes)->pluck('name', 'sku');
            }
        }

        $itemsByNoso = $detailRows->groupBy('so_noso');

        $orList = [];
        foreach ($headers as $header) {
            $rows = $itemsByNoso->get($header->so_noso);
            if (! $rows || $rows->isEmpty()) {
                continue;
            }

            $items = $rows->map(function ($row) use ($codeCol, $nameCol, $qtyCol, $priceCol, $productNames) {
                $itemCode = $codeCol ? (string) ($row->{$codeCol} ?? '') : '';
                $itemName = $nameCol
                    ? (string) ($row->{$nameCol} ?? '')
                    : (string) ($productNames->get($itemCode) ?? $itemCode);

                return [
                    'item_code' => $itemCode,
                    'item_name' => $itemName !== '' ? $itemName : $itemCode,
                    'qty' => (int) ($qtyCol ? ($row->{$qtyCol} ?? 0) : 0),
                    'unit_price' => (int) ($priceCol ? ($row->{$priceCol} ?? 0) : 0),
                ];
            })->values()->all();

            $orList[] = [
                'so_noso' => (string) $header->so_noso,
                'so_dtso' => (string) ($header->so_dtso ?? ''),
                'so_status' => (string) ($header->so_status ?? '@'),
                'so_harga' => (int) ($header->so_harga ?? 0),
                'items' => $items,
            ];
        }

        return $orList;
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

    private function maskPhone(string $phone): string
    {
        $trimmed = trim($phone);
        $len = strlen($trimmed);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        if ($len <= 8) {
            return substr($trimmed, 0, 2).str_repeat('*', $len - 4).substr($trimmed, -2);
        }

        return substr($trimmed, 0, 4).'****'.substr($trimmed, -4);
    }

    public function approve(Request $request, string $pt, string $toko): JsonResponse
    {
        $targetPts = $this->ptService->resolveTargetPts($request->user(), $pt, false);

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
        $schema = Schema::connection($entity['connection']);
        $orColumns = $schema->getColumnListing('or130a');
        $hasAr010a = $schema->hasTable('ar010a');
        $hasTbCab = $schema->hasTable('tb_cab');
        $hasApplimit = $schema->hasTable('applimit');
        $canResetChildren = $hasAr010a && $schema->hasColumns('ar010a', ['mp_hutang', 'mp_faktur']);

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
            $candidateUpdate = [
                'so_cekstat' => '@',
                'so_appdate' => $today,
                'so_apptime' => $currentTime,
                'so_ket3' => 'MOBILE',
                'so_huser' => substr((string) ($request->user()->name ?? ''), 0, 50),
            ];
            if (! empty($validated['notes'])) {
                $candidateUpdate['so_ket1'] = substr($validated['notes'], 0, 255);
            }
            $updateData = array_filter(
                $candidateUpdate,
                fn ($col) => in_array($col, $orColumns, true),
                ARRAY_FILTER_USE_KEY
            );

            $affected = $db->table('or130a')
                ->where('so_nocust', $toko)
                ->whereIn('so_noso', $matchedNoSo)
                ->whereRaw("COALESCE(so_cekstat, '') = ''")
                ->update($updateData);

            // Resolve customer induk (KdToko) and cabang dynamically
            $kdToko = $hasAr010a
                ? $db->table('ar010a')->where('mp_nocust', $toko)->value('mp_custno')
                : null;
            $kdToko = ! empty($kdToko) ? trim((string) $kdToko) : $toko;

            $cabang = $validated['cabang']
                ?? ($hasTbCab ? $db->table('tb_cab')->where('kd_cab', substr($toko, 0, 1))->value('nm_cab') : null)
                ?? '';

            $apUser = substr((string) ($request->user()->username ?? $request->user()->name ?? ''), 0, 25);
            $note = substr("{$kdToko} || {$toko} || ".implode(', ', $matchedNoSo)." = {$totalNominal}", 0, 500);

            // Step B: Insert history approval limit (applimit)
            if ($hasApplimit) {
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
            }

            // Step C: Master Induk (ar010a) — tidak ada update khusus di codebase, dibiarkan agar tidak bentrok dengan Step D.
            // Step D: Reset hutang dan faktur seluruh customer anak yang berinduk ke KdToko
            $updatedChildren = $canResetChildren
                ? $db->table('ar010a')
                    ->where('mp_nocust', '!=', $kdToko)
                    ->where('mp_custno', $kdToko)
                    ->update([
                        'mp_hutang' => 0,
                        'mp_faktur' => '',
                    ])
                : 0;

            $this->logPtActivity(
                $db,
                $entity['connection'],
                'or_approved',
                "Approve OR {$toko}",
                "{$firstRecord->so_name} ({$affected} SO) - Rp ".number_format($totalNominal, 0, ',', '.'),
                $now
            );

            $db->commit();
        } catch (\Throwable $e) {
            if ($db->transactionLevel() > 0) {
                $db->rollBack();
            }

            Log::error('Gagal memproses approval OR', [
                'pt' => $entity['code'],
                'toko' => $toko,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => config('app.debug')
                    ? 'Gagal memproses approval OR: '.$e->getMessage()
                    : 'Gagal memproses approval OR.',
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
        $targetPts = $this->ptService->resolveTargetPts($request->user(), $pt, false);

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
        $orColumns = Schema::connection($entity['connection'])->getColumnListing('or130a');
        $candidateUpdate = [
            'so_cekstat' => $cekStat,
            'so_appdate' => $now->toDateString(),
            'so_apptime' => $now->format('H:i:s'),
            'so_huser' => substr((string) ($request->user()->name ?? ''), 0, 50),
        ];
        if (! empty($validated['notes'])) {
            $candidateUpdate['so_ket1'] = substr($validated['notes'], 0, 255);
        }
        $updateData = array_filter(
            $candidateUpdate,
            fn ($col) => in_array($col, $orColumns, true),
            ARRAY_FILTER_USE_KEY
        );

        $affected = $pendingQuery->update($updateData);
        Cache::forget($this->sentDetailFlagKey($entity['code'], $toko));

        $this->logPtActivity(
            $db,
            $entity['connection'],
            'or_rejected',
            "Reject OR {$toko}",
            "{$firstRecord->so_name} ({$affected} SO) - Rp ".number_format($totalAmount, 0, ',', '.'),
            $now
        );

        return response()->json([
            'success' => true,
            'message' => 'OR toko berhasil di-reject',
            'data' => [
                'pt_code' => $entity['code'],
                'toko' => $toko,
                'status' => $cekStat,
                'updated_count' => $affected,
                'total_amount' => $totalAmount,
            ],
        ]);
    }

    private function logPtActivity($db, string $connection, string $type, string $title, string $description, Carbon $now): void
    {
        if (! Schema::connection($connection)->hasTable('activity_logs')) {
            return;
        }

        $db->table('activity_logs')->insert([
            'type' => $type,
            'title' => substr($title, 0, 255),
            'description' => substr($description, 0, 255),
            'occurred_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
