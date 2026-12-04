<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SipetraProfileSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SipetraProfileSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    public function test_sync_from_oauth_payload_updates_all_profile_fields_and_normalizes_gender(): void
    {
        Storage::fake('public');
        Http::fake([
            'https://bpsdemak.com/storage/avatars/demo.jpg' => Http::response('fake-image-bytes', 200, [
                'Content-Type' => 'image/jpeg',
            ]),
        ]);

        $user = User::factory()->create([
            'name' => 'Nama Lama',
            'email' => 'pegawai@bps.go.id',
            'sipetra_id' => 55,
        ]);
        $user->profile()->update([
            'full_name' => 'Nama Lama',
            'nip' => '340012345', // NIP lama yang sebelumnya terlanjur masuk
        ]);

        $service = app(SipetraProfileSyncService::class);
        $profile = $service->syncFromOAuthPayload($user, [
            'id' => 55,
            'name' => 'Nama Baru, S.Stat',
            'email' => 'pegawai@bps.go.id',
            'nip' => '340012345',
            'nip_baru' => '199001012015031001',
            'phone_number' => '081234567890',
            'address' => 'Jl. Pemuda No. 1, Demak',
            'jenis_kelamin' => 'LK',
            'tempat_lahir' => 'Demak',
            'tanggal_lahir' => '1990-01-01',
            'is_active' => true,
            'employee' => [
                'jabatan' => 'Statistisi Ahli Muda',
                'golongan' => 'III/c',
            ],
        ], 'https://bpsdemak.com/storage/avatars/demo.jpg');

        $this->assertSame('Nama Baru, S.Stat', $profile->full_name);
        $this->assertSame('199001012015031001', $profile->nip);
        $this->assertSame('340012345', $profile->old_nip);
        $this->assertSame('Statistisi Ahli Muda', $profile->jabatan);
        $this->assertSame('III/c', $profile->pangkat_golongan);
        $this->assertSame('081234567890', $profile->phone);
        $this->assertSame('Jl. Pemuda No. 1, Demak', $profile->address);
        $this->assertSame('L', $profile->gender);
        $this->assertSame('Demak', $profile->birth_place);
        $this->assertSame('1990-01-01', $profile->birth_date?->format('Y-m-d'));
        $this->assertSame('aktif', $profile->employment_status);
        $this->assertNotEmpty($profile->avatar_path);
        Storage::disk('public')->assertExists($profile->avatar_path);
    }

    public function test_sync_all_from_database_updates_existing_users_and_handles_missing_connection(): void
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
            'id' => 77,
            'name' => 'Siti Aminah, S.ST',
            'email' => 'siti@bps.go.id',
            'nip' => '340099999',
            'nip_baru' => '199205052016022001',
            'jabatan' => 'Pranata Komputer Ahli Pertama',
            'golongan' => 'III/b',
            'jenis_kelamin' => 'PR',
            'tempat_lahir' => 'Semarang',
            'tanggal_lahir' => '1992-05-05',
            'alamat' => 'Ds. Betokan, Demak',
            'phone' => '085611122233',
            'avatar_url' => null,
            'is_active' => 1,
        ]);

        $user = User::factory()->create([
            'name' => 'Siti Lama',
            'email' => 'SITI@bps.go.id',
            'sipetra_id' => null,
        ]);

        $service = app(SipetraProfileSyncService::class);
        $summary = $service->syncAllFromDatabase([$user->id]);

        $this->assertSame(1, $summary['synced']);
        $this->assertSame(0, $summary['errors']);

        $user->refresh()->load('profile');
        $this->assertSame(77, (int) $user->sipetra_id);
        $this->assertSame('Siti Aminah, S.ST', $user->name);
        $this->assertSame('Siti Aminah, S.ST', $user->profile->full_name);
        $this->assertSame('199205052016022001', $user->profile->nip);
        $this->assertSame('340099999', $user->profile->old_nip);
        $this->assertSame('P', $user->profile->gender);
        $this->assertSame('III/b', $user->profile->pangkat_golongan);
        $this->assertSame('085611122233', $user->profile->phone);
        $this->assertSame('Ds. Betokan, Demak', $user->profile->address);
        $this->assertSame('aktif', $user->profile->employment_status);

        // Graceful fallback when sipetra DB is unreachable
        Config::set('database.connections.sipetra', [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => '65432',
            'database' => 'nonexistent_db',
            'username' => 'bad',
            'password' => 'bad',
        ]);
        DB::purge('sipetra');

        $fallbackSummary = $service->syncAllFromDatabase([$user->id]);
        $this->assertSame(0, $fallbackSummary['synced']);
        $this->assertSame(1, $fallbackSummary['errors']);
    }
}
