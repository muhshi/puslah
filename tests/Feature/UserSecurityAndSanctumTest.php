<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserSecurityAndSanctumTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    public function test_user_serialization_hides_oauth_and_telegram_tokens(): void
    {
        $user = User::factory()->create([
            'sipetra_token' => 'secret-sipetra-access',
            'sipetra_refresh_token' => 'secret-sipetra-refresh',
            'telegram_auth_token' => 'secret-telegram-token',
        ]);

        $array = $user->toArray();

        $this->assertArrayNotHasKey('password', $array);
        $this->assertArrayNotHasKey('remember_token', $array);
        $this->assertArrayNotHasKey('sipetra_token', $array);
        $this->assertArrayNotHasKey('sipetra_refresh_token', $array);
        $this->assertArrayNotHasKey('telegram_auth_token', $array);
    }

    public function test_activity_log_excludes_user_passwords_and_tokens(): void
    {
        $user = User::factory()->create([
            'sipetra_token' => 'tok-1',
            'sipetra_refresh_token' => 'ref-1',
            'telegram_auth_token' => 'tg-1',
        ]);

        $user->update([
            'name' => 'Nama Baru',
            'password' => Hash::make('NewSecret123!'),
            'sipetra_token' => 'tok-2',
            'sipetra_refresh_token' => 'ref-2',
            'telegram_auth_token' => 'tg-2',
        ]);

        $activities = Activity::where('subject_type', User::class)
            ->where('subject_id', $user->id)
            ->get();

        $this->assertNotEmpty($activities);
        $updated = $activities->firstWhere('event', 'updated');
        $this->assertNotNull($updated);
        $this->assertSame('Nama Baru', $updated->properties['attributes']['name'] ?? null);

        foreach ($activities as $activity) {
            $props = json_encode($activity->properties->toArray());
            $this->assertStringNotContainsString('sipetra_token', $props);
            $this->assertStringNotContainsString('sipetra_refresh_token', $props);
            $this->assertStringNotContainsString('telegram_auth_token', $props);
            $this->assertStringNotContainsString('remember_token', $props);
            $this->assertStringNotContainsString('"password"', $props);
        }

        $countBeforeSecretOnlyUpdate = Activity::where('subject_type', User::class)
            ->where('subject_id', $user->id)
            ->count();

        $user->update([
            'sipetra_token' => 'tok-3',
            'telegram_auth_token' => 'tg-3',
        ]);

        $this->assertSame(
            $countBeforeSecretOnlyUpdate,
            Activity::where('subject_type', User::class)
                ->where('subject_id', $user->id)
                ->count()
        );
    }

    public function test_api_login_issues_sanctum_token_and_rate_limits_bruteforce(): void
    {
        $user = User::factory()->create([
            'email' => 'api@bpsdemak.com',
            'password' => Hash::make('SecretPass123!'),
            'sipetra_token' => 'must-not-leak',
        ]);

        $response = $this->postJson('/api/login', [
            'email' => 'api@bpsdemak.com',
            'password' => 'SecretPass123!',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['data' => ['access_token', 'token_type', 'user']]);

        $this->assertArrayNotHasKey('sipetra_token', $response->json('data.user'));

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'api@bpsdemak.com',
                'password' => 'wrong-password',
            ]);
        }

        $this->postJson('/api/login', [
            'email' => 'api@bpsdemak.com',
            'password' => 'wrong-password',
        ])->assertStatus(429);
    }
}
