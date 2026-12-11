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

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_register_endpoint_is_disabled(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Attacker',
            'email' => 'attacker@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'device_name' => 'curl',
        ]);

        $this->assertContains($response->status(), [403, 404]);
        $this->assertDatabaseMissing('users', ['email' => 'attacker@example.com']);
    }

    public function test_user_is_superadmin_is_not_mass_assignable(): void
    {
        $user = User::create([
            'name' => 'Regular User',
            'email' => 'regular@example.com',
            'password' => bcrypt('password123'),
            'is_superadmin' => true,
        ]);

        $this->assertFalse((bool) $user->fresh()->is_superadmin);
    }

    public function test_login_is_rate_limited_after_five_attempts(): void
    {
        User::factory()->create([
            'email' => 'staff@sanken.test',
            'password' => bcrypt('secret123'),
        ]);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'staff@sanken.test',
                'password' => 'wrong-password',
                'device_name' => 'mobile',
            ])->assertStatus(401);
        }

        $this->postJson('/api/login', [
            'email' => 'staff@sanken.test',
            'password' => 'wrong-password',
            'device_name' => 'mobile',
        ])->assertStatus(429);
    }

    public function test_sanctum_token_expiration_is_configured_and_logout_revokes_token(): void
    {
        $this->assertNotNull(config('sanctum.expiration'));
        $this->assertGreaterThan(0, config('sanctum.expiration'));

        $user = User::factory()->create([
            'email' => 'logout@sanken.test',
            'password' => bcrypt('password123'),
        ]);

        $token = $user->createToken('mobile')->plainTextToken;

        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_send_detail_requires_approve_or_permission_and_masks_phone_and_internal_errors(): void
    {
        Config::set('database.connections.dummy_iak', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('dummy_iak');

        $schema = Schema::connection('dummy_iak');
        $schema->create('or130a', function ($table) {
            $table->id();
            $table->string('so_noso')->unique();
            $table->string('so_nocust');
            $table->string('so_name');
            $table->unsignedBigInteger('so_harga')->default(0);
            $table->date('so_hdate');
            $table->date('so_dtso');
            $table->string('so_cekstat', 10)->nullable()->default('');
            $table->string('so_status', 5)->default('@');
        });
        $schema->create('or131a', function ($table) {
            $table->id();
            $table->string('so_noso');
            $table->string('so_kode')->nullable();
            $table->unsignedInteger('so_qty')->default(1);
            $table->unsignedBigInteger('so_harga')->default(0);
        });

        Http::fake(function () {
            throw new \RuntimeException('cURL error 28: Operation timed out after 3001 ms for http://127.0.0.1:3081/api/sendText');
        });

        $permIak = Permission::create(['name' => 'view-db-iak']);
        $permApprove = Permission::create(['name' => 'approve-or']);

        $viewerRole = Role::create(['name' => 'viewer']);
        $viewerRole->permissions()->attach($permIak->id);

        $viewer = User::factory()->create(['is_superadmin' => false]);
        $viewer->roles()->attach($viewerRole->id);

        Sanctum::actingAs($viewer);
        $this->postJson('/api/approve-or/IAK/1DIM02/send-detail')->assertForbidden();

        // Single-PT endpoints reject ALL
        $approverRole = Role::create(['name' => 'approver']);
        $approverRole->permissions()->attach([$permIak->id, $permApprove->id]);
        $approver = User::factory()->create(['phone' => '081234567890', 'is_superadmin' => false]);
        $approver->roles()->attach($approverRole->id);

        Sanctum::actingAs($approver);
        $this->getJson('/api/approve-or/ALL/1DIM02')->assertForbidden();
        $this->postJson('/api/approve-or/ALL/1DIM02/approve', ['so_noso' => ['SO1']])->assertForbidden();

        $res = $this->postJson('/api/approve-or/IAK/1DIM02/send-detail')->assertOk();
        $phone = $res->json('data.recipients.0.phone');
        $error = $res->json('data.recipients.0.error');

        $this->assertNotSame('081234567890', $phone);
        $this->assertStringContainsString('****', $phone);
        $this->assertStringNotContainsString('127.0.0.1', (string) $error);
        $this->assertStringNotContainsString('3081', (string) $error);
    }

    public function test_cors_config_does_not_allow_wildcard_origin(): void
    {
        $allowedOrigins = config('cors.allowed_origins');
        $this->assertIsArray($allowedOrigins);
        $this->assertNotContains('*', $allowedOrigins);
    }
}
