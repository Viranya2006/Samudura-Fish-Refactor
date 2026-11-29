<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_returns_token_and_profile(): void
    {
        User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Cashier',
            'email' => 'cashier@test.local',
            'password' => Hash::make('secret123'),
            'role' => 'cashier',
            'permissions' => ['sales' => true],
            'is_active' => true,
            'must_reset_password' => false,
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'cashier@test.local',
            'password' => 'secret123',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.email', 'cashier@test.local')
            ->assertJsonPath('profile.role', 'cashier')
            ->assertJsonStructure(['token', 'user', 'profile']);
    }

    public function test_products_require_auth(): void
    {
        $this->getJson('/api/products')->assertUnauthorized();
    }

    public function test_multiple_devices_can_share_same_account_concurrently(): void
    {
        User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Shared Cashier',
            'email' => 'shared@test.local',
            'password' => Hash::make('secret123'),
            'role' => 'cashier',
            'permissions' => ['sales' => true],
            'is_active' => true,
            'must_reset_password' => false,
        ]);

        $login1 = $this->postJson('/api/login', [
            'email' => 'shared@test.local',
            'password' => 'secret123',
        ])->assertOk();

        $login2 = $this->postJson('/api/login', [
            'email' => 'shared@test.local',
            'password' => 'secret123',
        ])->assertOk();

        $token1 = $login1->json('token');
        $token2 = $login2->json('token');

        $this->assertNotEmpty($token1);
        $this->assertNotEmpty($token2);
        $this->assertNotSame($token1, $token2);

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)->getJson('/api/me')->assertOk();
        $this->withToken($token1)->getJson('/api/products')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token2)->getJson('/api/me')->assertOk();
        $this->withToken($token2)->getJson('/api/products')->assertOk();
    }

    public function test_logout_on_one_device_keeps_other_device_logged_in(): void
    {
        User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Shared Cashier',
            'email' => 'shared2@test.local',
            'password' => Hash::make('secret123'),
            'role' => 'cashier',
            'permissions' => ['sales' => true],
            'is_active' => true,
            'must_reset_password' => false,
        ]);

        $token1 = $this->postJson('/api/login', [
            'email' => 'shared2@test.local',
            'password' => 'secret123',
        ])->assertOk()->json('token');

        $token2 = $this->postJson('/api/login', [
            'email' => 'shared2@test.local',
            'password' => 'secret123',
        ])->assertOk()->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token2)->postJson('/api/logout')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token2)->getJson('/api/me')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)->getJson('/api/me')->assertOk();
        $this->withToken($token1)->getJson('/api/products')->assertOk();
    }

    public function test_deactivating_user_revokes_all_active_tokens(): void
    {
        User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Admin',
            'email' => 'admin@test.local',
            'password' => Hash::make('secret123'),
            'role' => 'admin',
            'permissions' => [],
            'is_active' => true,
            'must_reset_password' => false,
        ]);

        $target = User::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Shared Cashier',
            'email' => 'shared3@test.local',
            'password' => Hash::make('secret123'),
            'role' => 'cashier',
            'permissions' => ['sales' => true],
            'is_active' => true,
            'must_reset_password' => false,
        ]);

        $adminToken = $this->postJson('/api/login', [
            'email' => 'admin@test.local',
            'password' => 'secret123',
        ])->assertOk()->json('token');

        $token1 = $this->postJson('/api/login', [
            'email' => 'shared3@test.local',
            'password' => 'secret123',
        ])->assertOk()->json('token');

        $token2 = $this->postJson('/api/login', [
            'email' => 'shared3@test.local',
            'password' => 'secret123',
        ])->assertOk()->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)
            ->patchJson("/api/users/{$target->id}", ['is_active' => false])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withToken($token1)->getJson('/api/me')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->withToken($token2)->getJson('/api/me')->assertUnauthorized();
    }
}
