<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SipetraWebhookAndCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    public function test_sipetra_webhook_rejects_invalid_secret_and_syncs_valid_payload(): void
    {
        Config::set('services.sipetra.webhook_secret', 'rahasia-super-aman');

        $user = User::factory()->create([
            'name' => 'Pegawai Awal',
            'email' => 'pegawai@bps.go.id',
            'sipetra_id' => 101,
        ]);

        // Invalid secret
        $this->postJson('/api/webhooks/sipetra/user-updated', [
            'id' => 101,
            'name' => 'Hacker',
        ], ['X-Sipetra-Webhook-Secret' => 'salah'])
            ->assertUnauthorized();

        // Valid secret
        $this->postJson('/api/webhooks/sipetra/user-updated', [
            'id' => 101,
            'name' => 'Pegawai Updated, S.ST',
            'email' => 'pegawai@bps.go.id',
            'nip' => '340011223',
            'nip_baru' => '199101012015031002',
            'jabatan' => 'Statistisi Ahli Madya',
            'golongan' => 'IV/a',
            'phone' => '081299998888',
            'alamat' => 'Demak Kota',
            'jenis_kelamin' => 'LK',
            'is_active' => true,
        ], ['X-Sipetra-Webhook-Secret' => 'rahasia-super-aman'])
            ->assertSuccessful()
            ->assertJson(['status' => 'synced']);

        $user->refresh()->load('profile');
        $this->assertSame('Pegawai Updated, S.ST', $user->name);
        $this->assertSame('199101012015031002', $user->profile->nip);
        $this->assertSame('340011223', $user->profile->old_nip);
        $this->assertSame('Statistisi Ahli Madya', $user->profile->jabatan);
        $this->assertSame('IV/a', $user->profile->pangkat_golongan);
        $this->assertSame('L', $user->profile->gender);
    }

    public function test_artisan_sync_profiles_command_syncs_from_sipetra_connection(): void
    {
        Config::set('database.connections.sipetra', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('sipetra');

        Schema::connection('sipetra')->create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('nip')->nullable();
            $table->string('nip_baru')->nullable();
            $table->string('jabatan')->nullable();
            $table->string('golongan')->nullable();
            $table->string('jenis_kelamin')->nullable();
            $table->string('tempat_lahir')->nullable();
            $table->date('tanggal_lahir')->nullable();
            $table->string('alamat')->nullable();
            $table->string('phone')->nullable();
            $table->string('avatar_url')->nullable();
            $table->boolean('is_active')->default(true);
        });

        DB::connection('sipetra')->table('users')->insert([
            'id' => 202,
            'name' => 'Andi Wijaya',
            'email' => 'andi@bps.go.id',
            'nip' => '340055555',
            'nip_baru' => '199303032018011003',
            'jabatan' => 'Statistisi Pertama',
            'golongan' => 'III/a',
            'jenis_kelamin' => 'L',
            'is_active' => 1,
        ]);

        $user = User::factory()->create([
            'name' => 'Andi Lama',
            'email' => 'andi@bps.go.id',
            'sipetra_id' => 202,
        ]);

        $this->artisan('sipetra:sync-profiles', ['--user' => $user->id])
            ->assertExitCode(0);

        $user->refresh()->load('profile');
        $this->assertSame('Andi Wijaya', $user->profile->full_name);
        $this->assertSame('199303032018011003', $user->profile->nip);
    }
}
