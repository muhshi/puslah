<?php

namespace Tests\Feature;

use App\Models\LaporanLembur;
use App\Models\LaporanPerjalananDinas;
use App\Models\SuratTugas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class FileDownloadSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    public function test_blocks_double_encoded_path_traversal_attempt(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Mitra');

        $response = $this->actingAs($user)->get('/download/file?path=%252e%252e%252f.env');

        $this->assertTrue(in_array($response->getStatusCode(), [400, 403, 404], true));
    }

    public function test_blocks_non_whitelisted_directory_and_non_public_disk(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Mitra');

        Storage::disk('public')->put('exports/secret.pdf', 'pdf-bytes');

        $this->actingAs($user)
            ->get('/download/file?path=exports/secret.pdf')
            ->assertForbidden();

        $this->actingAs($user)
            ->get('/download/file?path=laporan-foto/test.jpg&disk=local')
            ->assertForbidden();
    }

    public function test_allows_whitelisted_public_photo_download(): void
    {
        $user = User::factory()->create();
        $user->assignRole('Mitra');

        Storage::disk('public')->put('laporan-foto/sample.jpg', 'image-bytes');

        $this->actingAs($user)
            ->get('/download/file?path=laporan-foto/sample.jpg&name=foto.jpg')
            ->assertOk();
    }

    public function test_blocks_other_user_from_downloading_lpd_photos_zip(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $intruder->assignRole('Mitra');

        $st = SuratTugas::create([
            'user_id' => $owner->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Statistisi',
            'keperluan' => 'Uji',
            'tanggal' => '2026-12-30',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala',
            'signer_city' => 'Demak',
        ]);

        $lpd = LaporanPerjalananDinas::create([
            'surat_tugas_id' => $st->id,
            'nomor_surat_tugas' => $st->nomor_surat,
            'tujuan' => 'Demak',
            'tanggal_kunjungan' => '2026-12-30',
            'uraian_kegiatan' => 'Selesai',
        ]);

        $this->actingAs($intruder)
            ->get(route('lpd.download-photos-zip', $lpd))
            ->assertForbidden();
    }

    public function test_blocks_other_user_from_downloading_lembur_photos_zip(): void
    {
        $owner = User::factory()->create();
        $intruder = User::factory()->create();
        $intruder->assignRole('Mitra');

        $lembur = LaporanLembur::create([
            'user_id' => $owner->id,
            'waktu' => '2026-12-30',
            'mulai' => '17:00:00',
            'selesai' => '19:00:00',
            'pekerjaan' => 'Olah data',
        ]);

        $this->actingAs($intruder)
            ->get(route('laporan-lembur.download-photos-zip', $lembur))
            ->assertForbidden();
    }

    public function test_allows_owner_and_super_admin_access_to_lpd_and_lembur_photos_zip(): void
    {
        $owner = User::factory()->create();
        $owner->assignRole('Mitra');
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');

        $st = SuratTugas::create([
            'user_id' => $owner->id,
            'nomor_surat' => 'B-0002/33210/KP.650/2026',
            'nomor_urut' => 2,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Statistisi',
            'keperluan' => 'Uji',
            'tanggal' => '2026-12-30',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala',
            'signer_city' => 'Demak',
        ]);

        $lpd = LaporanPerjalananDinas::create([
            'surat_tugas_id' => $st->id,
            'nomor_surat_tugas' => $st->nomor_surat,
            'tujuan' => 'Demak',
            'tanggal_kunjungan' => '2026-12-30',
            'uraian_kegiatan' => 'Selesai',
        ]);

        $lembur = LaporanLembur::create([
            'user_id' => $owner->id,
            'waktu' => '2026-12-30',
            'mulai' => '17:00:00',
            'selesai' => '19:00:00',
            'pekerjaan' => 'Olah data',
        ]);

        // Authorized users without photos receive 404 (not 403), confirming authorization succeeded
        $this->actingAs($owner)
            ->get(route('lpd.download-photos-zip', $lpd))
            ->assertNotFound();

        $this->actingAs($admin)
            ->get(route('lpd.download-photos-zip', $lpd))
            ->assertNotFound();

        $this->actingAs($owner)
            ->get(route('laporan-lembur.download-photos-zip', $lembur))
            ->assertNotFound();

        $this->actingAs($admin)
            ->get(route('laporan-lembur.download-photos-zip', $lembur))
            ->assertNotFound();
    }
}
