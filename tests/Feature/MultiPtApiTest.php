<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MultiPtApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['dummy_iak', 'dummy_sam', 'dummy_rvg'] as $conn) {
            Config::set("database.connections.{$conn}", [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
            ]);
            DB::purge($conn);

            $schema = Schema::connection($conn);
            $schema->create('tb_cab', function ($table) {
                $table->string('kd_cab', 10)->primary();
                $table->string('nm_cab');
            });
            $schema->create('or130a', function ($table) {
                $table->id();
                $table->string('so_noso')->unique();
                $table->string('so_nocust');
                $table->string('so_name');
                $table->string('so_kota')->nullable();
                $table->unsignedBigInteger('so_harga')->default(0);
                $table->date('so_hdate');
                $table->date('so_dtso');
                $table->string('so_cekstat', 10)->nullable()->default('');
                $table->string('so_status', 5)->default('@');
                $table->string('so_huser')->nullable();
                $table->date('so_appdate')->nullable();
                $table->time('so_apptime')->nullable();
                $table->string('so_ket1')->nullable();
                $table->string('so_ket3', 20)->nullable();
            });
            $schema->create('applimit', function ($table) {
                $table->id();
                $table->string('Cabang', 20)->default('');
                $table->string('KdToko', 20)->default('');
                $table->string('Note', 500)->default('');
                $table->string('HUser', 25)->default('APP');
                $table->date('HDate')->nullable();
                $table->string('APUser', 25)->default('');
                $table->date('APDate')->nullable();
                $table->time('APTime')->nullable();
                $table->string('Status', 5)->default('1');
                $table->string('Akses', 5)->default('1');
                $table->unsignedBigInteger('Nominal')->default(0);
            });
            $schema->create('or131a', function ($table) {
                $table->id();
                $table->string('so_noso');
                $table->string('so_kode')->nullable();
                $table->unsignedInteger('so_qty')->default(1);
                $table->unsignedBigInteger('so_harga')->default(0);
                $table->timestamps();
            });
            $schema->create('ar010a', function ($table) {
                $table->string('mp_nocust')->primary();
                $table->string('mp_custno')->nullable();
                $table->unsignedBigInteger('mp_t_cost')->default(0);
                $table->unsignedBigInteger('mp_hutang')->default(0);
                $table->string('mp_faktur', 50)->nullable()->default('');
                $table->timestamps();
            });
            $schema->create('sa131a', function ($table) {
                $table->id();
                $table->string('do_grdo', 10);
                $table->string('do_nocust');
                $table->string('do_nofak')->nullable()->default('');
                $table->string('do_status', 5)->nullable()->default('');
                $table->string('do_statux', 5)->default('@');
                $table->unsignedInteger('do_qty')->default(0);
                $table->unsignedBigInteger('do_harga')->default(0);
                $table->timestamps();
            });
            $schema->create('ar020a', function ($table) {
                $table->id();
                $table->string('fa_grfak', 10);
                $table->string('fa_nocust');
                $table->string('fa_status', 5)->default('@');
                $table->date('fa_dtdue')->nullable();
                $table->unsignedBigInteger('fa_harga')->default(0);
                $table->unsignedBigInteger('fa_hgkas')->default(0);
                $table->timestamps();
            });
            $schema->create('products', function ($table) {
                $table->id();
                $table->string('sku')->unique();
                $table->string('name');
                $table->string('category');
                $table->unsignedBigInteger('price');
                $table->unsignedInteger('stock')->default(0);
                $table->timestamps();
            });
            $schema->create('activity_logs', function ($table) {
                $table->id();
                $table->string('type')->default('info');
                $table->string('title');
                $table->string('description');
                $table->timestamp('occurred_at');
                $table->timestamps();
            });
        }

        $today = now()->toDateString();

        // Seed IAK: 1DIM02 (group 1DIM01, limit 20jt)
        DB::connection('dummy_iak')->table('tb_cab')->insert(['kd_cab' => '1', 'nm_cab' => 'Jakarta Pusat']);
        DB::connection('dummy_iak')->table('ar010a')->insert([
            ['mp_nocust' => '1DIM01', 'mp_custno' => '1DIM01', 'mp_t_cost' => 20000000, 'mp_hutang' => 5000000, 'mp_faktur' => 'FT01'],
            ['mp_nocust' => '1DIM02', 'mp_custno' => '1DIM01', 'mp_t_cost' => 20000000, 'mp_hutang' => 3000000, 'mp_faktur' => 'FT02'],
        ]);
        DB::connection('dummy_iak')->table('or130a')->insert([
            'so_noso' => 'SO/IAK/001',
            'so_nocust' => '1DIM02',
            'so_name' => 'Toko Dimensi 2',
            'so_kota' => 'Jakarta',
            'so_harga' => 10000000,
            'so_hdate' => $today,
            'so_dtso' => $today,
            'so_cekstat' => '',
            'so_status' => '@',
        ]);
        DB::connection('dummy_iak')->table('or131a')->insert(['so_noso' => 'SO/IAK/001', 'so_kode' => 'SKN-DP-01', 'so_qty' => 2, 'so_harga' => 5000000]);
        DB::connection('dummy_iak')->table('sa131a')->insert([
            'do_grdo' => 'DO1',
            'do_nocust' => '1DIM01',
            'do_nofak' => '',
            'do_status' => '@',
            'do_statux' => '@',
            'do_qty' => 2,
            'do_harga' => 5000000,
        ]);

        // Seed SAM: 2SAM01 pending OR + 1DIM02 in ar010a & debt in ar020a
        DB::connection('dummy_sam')->table('tb_cab')->insert(['kd_cab' => '2', 'nm_cab' => 'Bandung']);
        DB::connection('dummy_sam')->table('ar010a')->insert([
            'mp_nocust' => '1DIM02',
            'mp_custno' => '1DIM01',
            'mp_t_cost' => 20000000,
        ]);
        DB::connection('dummy_sam')->table('or130a')->insert([
            'so_noso' => 'SO/SAM/001',
            'so_nocust' => '2SAM01',
            'so_name' => 'Toko SAM',
            'so_kota' => 'Bandung',
            'so_harga' => 2000000,
            'so_hdate' => $today,
            'so_dtso' => $today,
            'so_cekstat' => '',
            'so_status' => '@',
        ]);
        DB::connection('dummy_sam')->table('or131a')->insert(['so_noso' => 'SO/SAM/001', 'so_qty' => 1, 'so_harga' => 2000000]);
        DB::connection('dummy_sam')->table('ar020a')->insert([
            'fa_grfak' => 'FT',
            'fa_nocust' => '1DIM02',
            'fa_status' => '@',
            'fa_dtdue' => now()->subDays(80)->toDateString(),
            'fa_harga' => 10000000,
            'fa_hgkas' => 2000000,
        ]);

        // Seed RVG product
        DB::connection('dummy_rvg')->table('products')->insert([
            'sku' => 'SKN-RVG-1',
            'name' => 'AC Sanken',
            'category' => 'AC',
            'price' => 3000000,
            'stock' => 10,
        ]);
    }

    public function test_user_only_sees_permitted_pt_or_list_and_credit_check_aggregates_group_debt(): void
    {
        $permIak = Permission::create(['name' => 'view-db-iak']);
        $roleIak = Role::create(['name' => 'admin-iak']);
        $roleIak->permissions()->attach($permIak->id);

        $userIak = User::factory()->create(['is_superadmin' => false]);
        $userIak->roles()->attach($roleIak->id);

        Sanctum::actingAs($userIak);

        $this->getJson('/api/approve-or')
            ->assertOk()
            ->assertJsonPath('data.show_all_tab', false)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.pt_code', 'IAK')
            ->assertJsonPath('data.items.0.cabang', 'Jakarta Pusat')
            ->assertJsonPath('data.items.0.toko', '1DIM02')
            ->assertJsonPath('data.items.0.harga', 10000000);

        // Credit check: 5jt (belum jadi faktur / IAK DO) + 8jt (piutang faktur >70d / SAM AR) = 13jt, + 10jt OR > 20jt limit
        $this->getJson('/api/approve-or/IAK/1DIM02')
            ->assertOk()
            ->assertJsonPath('data.group_code', '1DIM01')
            ->assertJsonPath('data.limit', 20000000)
            ->assertJsonPath('data.belum_jadi_faktur', 5000000)
            ->assertJsonPath('data.piutang_faktur', 8000000)
            ->assertJsonPath('data.ovd_gt_70', 8000000)
            ->assertJsonPath('data.ovd_lt_50', 0)
            ->assertJsonPath('data.ovd_50_70', 0)
            ->assertJsonPath('data.has_sent_detail', false)
            ->assertJsonPath('data.total_hutang', 13000000)
            ->assertJsonPath('data.nilai_or', 10000000)
            ->assertJsonPath('data.is_over_limit', true)
            ->assertJsonCount(1, 'data.or_list')
            ->assertJsonPath('data.or_list.0.so_noso', 'SO/IAK/001')
            ->assertJsonPath('data.or_list.0.so_harga', 10000000)
            ->assertJsonPath('data.or_list.0.items.0.item_code', 'SKN-DP-01')
            ->assertJsonPath('data.or_list.0.items.0.qty', 2)
            ->assertJsonPath('data.or_list.0.items.0.unit_price', 5000000);

        // Forbidden for SAM
        $this->getJson('/api/approve-or?pt=SAM')->assertForbidden();
    }

    public function test_approve_or_requires_permission_and_updates_so_cekstat(): void
    {
        $permIak = Permission::create(['name' => 'view-db-iak']);
        $permApprove = Permission::create(['name' => 'approve-or']);

        $viewerRole = Role::create(['name' => 'viewer-iak']);
        $viewerRole->permissions()->attach($permIak->id);

        $approverRole = Role::create(['name' => 'finance-iak']);
        $approverRole->permissions()->attach([$permIak->id, $permApprove->id]);

        $viewer = User::factory()->create(['is_superadmin' => false]);
        $viewer->roles()->attach($viewerRole->id);

        Sanctum::actingAs($viewer);
        $this->postJson('/api/approve-or/IAK/1DIM02/approve', ['so_noso' => ['SO/IAK/001']])->assertForbidden();

        $approver = User::factory()->create(['is_superadmin' => false, 'name' => 'Pak Nano']);
        $approver->roles()->attach($approverRole->id);

        Sanctum::actingAs($approver);
        $this->postJson('/api/approve-or/IAK/1DIM02/approve', [
            'so_noso' => ['SO/IAK/001'],
            'notes' => 'Disetujui',
        ])
            ->assertOk()
            ->assertJsonPath('data.status', '@')
            ->assertJsonPath('data.updated_count', 1)
            ->assertJsonPath('data.updated_children_count', 1)
            ->assertJsonPath('data.total_amount', 10000000);

        $this->assertSame('@', DB::connection('dummy_iak')->table('or130a')->where('so_noso', 'SO/IAK/001')->value('so_cekstat'));
        $this->assertSame('MOBILE', DB::connection('dummy_iak')->table('or130a')->where('so_noso', 'SO/IAK/001')->value('so_ket3'));

        $applimit = DB::connection('dummy_iak')->table('applimit')->first();
        $this->assertNotNull($applimit);
        $this->assertSame('Jakarta Pusat', $applimit->Cabang);
        $this->assertSame('1DIM01', $applimit->KdToko);
        $this->assertStringContainsString('1DIM01 || 1DIM02 || SO/IAK/001 = 10000000', $applimit->Note);
        $this->assertSame(10000000, (int) $applimit->Nominal);

        $child = DB::connection('dummy_iak')->table('ar010a')->where('mp_nocust', '1DIM02')->first();
        $this->assertSame(0, (int) $child->mp_hutang);
        $this->assertSame('', $child->mp_faktur);

        // No longer appears in pending list
        $this->getJson('/api/approve-or')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');

        // Dashboard & Reports count '@' approved OR
        $superadmin = User::factory()->create(['is_superadmin' => true]);
        Sanctum::actingAs($superadmin);
        $this->getJson('/api/dashboard?pt=IAK')
            ->assertOk()
            ->assertJsonPath('data.summary.total_omset', 10000000);
        $this->getJson('/api/reports/activities?pt=IAK')
            ->assertOk()
            ->assertJsonPath('data.performance.approved_or_count', 1)
            ->assertJsonPath('data.performance.total_omset', 10000000);
    }

    public function test_products_reports_dashboard_and_banners_endpoints(): void
    {
        $superadmin = User::factory()->create(['is_superadmin' => true]);
        Sanctum::actingAs($superadmin);

        $this->postJson('/api/banners', [
            'badge_text' => 'PROMO',
            'title' => 'CASHBACK 5%',
            'is_active' => true,
        ])->assertCreated();

        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonCount(1, 'data.banners')
            ->assertJsonPath('data.summary.pending_or_count', 2);

        $this->getJson('/api/products')
            ->assertOk()
            ->assertJsonCount(1, 'data.products');

        $this->getJson('/api/reports/activities')
            ->assertOk()
            ->assertJsonPath('data.performance.total_stock', 10);
    }

    public function test_send_detail_triggers_waha_to_users_with_roles_and_phone(): void
    {
        Http::fake([
            '*/api/sendText' => Http::response(['id' => 'msg-1'], 200),
        ]);

        $role = Role::create(['name' => 'bos']);
        $boss = User::factory()->create(['phone' => '081234567890', 'is_superadmin' => false]);
        $boss->roles()->attach($role->id);

        $noPhoneUser = User::factory()->create(['phone' => null, 'is_superadmin' => false]);
        $noPhoneUser->roles()->attach($role->id);

        $permIak = Permission::create(['name' => 'view-db-iak']);
        $permApprove = Permission::create(['name' => 'approve-or']);
        $adminRole = Role::create(['name' => 'admin']);
        $adminRole->permissions()->attach([$permIak->id, $permApprove->id]);

        $admin = User::factory()->create(['phone' => null, 'is_superadmin' => false]);
        $admin->roles()->attach($adminRole->id);

        Sanctum::actingAs($admin);

        $this->postJson('/api/approve-or/IAK/1DIM02/send-detail', ['notes' => 'Mohon dicek'])
            ->assertOk()
            ->assertJsonPath('data.sent_count', 1)
            ->assertJsonPath('data.failed_count', 0);

        Http::assertSent(function ($request) {
            return $request['chatId'] === '6281234567890@c.us'
                && str_contains($request['text'], '1DIM02')
                && str_contains($request['text'], 'OVD > 70')
                && str_contains($request['text'], 'Mohon dicek');
        });

        // has_sent_detail is now true
        $this->getJson('/api/approve-or/IAK/1DIM02')
            ->assertOk()
            ->assertJsonPath('data.has_sent_detail', true);

        // Second immediate call within 60s hits anti-spam cooldown (429)
        $this->postJson('/api/approve-or/IAK/1DIM02/send-detail')
            ->assertStatus(429)
            ->assertJson(['success' => false]);
    }

    public function test_send_detail_does_not_lock_cooldown_when_all_deliveries_fail(): void
    {
        Http::fake([
            '*/api/sendText' => Http::response(['error' => 'WAHA down'], 500),
        ]);

        $role = Role::create(['name' => 'bos']);
        $boss = User::factory()->create(['phone' => '081234567890', 'is_superadmin' => false]);
        $boss->roles()->attach($role->id);

        $superadmin = User::factory()->create(['is_superadmin' => true]);
        Sanctum::actingAs($superadmin);

        $this->postJson('/api/approve-or/IAK/1DIM02/send-detail')
            ->assertOk()
            ->assertJsonPath('data.sent_count', 0)
            ->assertJsonPath('data.failed_count', 1);

        // Retry immediately should NOT return 429 since sent_count was 0
        $this->postJson('/api/approve-or/IAK/1DIM02/send-detail')
            ->assertOk()
            ->assertJsonPath('data.sent_count', 0);
    }
}
