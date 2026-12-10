<?php

namespace Tests\Feature;

use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use App\Settings\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

class SuratTugasVerifyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSettings::fake(SystemSettings::defaults());
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);
    }

    public function test_verify_page_displays_lampiran_members_with_fallbacks_and_count_badge(): void
    {
        $terlampir = User::factory()->create(['name' => 'Terlampir']);

        $memberMitra = User::factory()->create(['name' => 'Ahmad Mitra']);
        $memberMitra->syncRoles(['Mitra']);
        $memberMitra->profile->update([
            'full_name' => 'Ahmad Mitra, S.E.',
            'jabatan' => null,
        ]);

        $memberOrganik = User::factory()->create(['name' => 'Siti Organik']);
        $memberOrganik->syncRoles(['Organik']);
        $memberOrganik->profile->update([
            'full_name' => 'Siti Organik, S.Stat',
            'jabatan' => 'Statistisi Ahli Pertama',
        ]);

        $memberWithoutProfile = User::factory()->create(['name' => 'Budi Tanpa Profil']);
        $memberWithoutProfile->syncRoles([]);
        $memberWithoutProfile->profile()->delete();
        $memberWithoutProfile->unsetRelation('profile');

        $suratTugas = $this->createSuratTugas([
            'user_id' => $terlampir->id,
            'nomor_surat' => 'B-0101/33210/KP.650/2026',
            'jabatan' => 'Petugas Lapangan',
            'hash' => 'verifyhashlampiran1234567890abcd',
        ]);
        $suratTugas->syncLampiranUsers([$memberMitra->id, $memberOrganik->id, $memberWithoutProfile->id]);

        $response = $this->get(route('surat-tugas.verify', $suratTugas->hash));

        $response->assertOk();
        $response->assertSee('Daftar Petugas Terlampir (3 Orang)');
        $response->assertSee('Ahmad Mitra, S.E.');
        $response->assertSee('Mitra Statistik');
        $response->assertSee('Siti Organik, S.Stat');
        $response->assertSee('Pegawai Organik');
        $response->assertSee('Budi Tanpa Profil');
        $response->assertSee('Petugas Lapangan');
        $this->assertMatchesRegularExpression('/<td[^>]*>\s*-\s*<\/td>/', $response->getContent());
    }

    public function test_verify_page_for_legacy_surat_tugas_without_lampiran_omits_lampiran_section(): void
    {
        $regularUser = User::factory()->create(['name' => 'Pegawai Reguler']);
        $regularUser->profile->update([
            'full_name' => 'Pegawai Reguler, S.Stat',
            'jabatan' => 'Statistisi Ahli Pertama',
        ]);

        $suratTugas = $this->createSuratTugas([
            'user_id' => $regularUser->id,
            'nomor_surat' => 'B-0102/33210/KP.650/2026',
            'hash' => 'verifyhashreguler1234567890abcde',
        ]);

        $response = $this->get(route('surat-tugas.verify', $suratTugas->hash));

        $response->assertOk();
        $response->assertSee('Pegawai Reguler, S.Stat');
        $response->assertDontSee('Daftar Petugas Terlampir');
    }

    public function test_verify_pdf_route_returns_pdf_payload(): void
    {
        $terlampir = User::factory()->create(['name' => 'Terlampir']);
        $member = User::factory()->create(['name' => 'Siti Aminah']);
        $member->profile->update([
            'full_name' => 'Siti Aminah, A.Md',
            'jabatan' => 'Mitra Pendata',
        ]);

        $suratTugas = $this->createSuratTugas([
            'user_id' => $terlampir->id,
            'nomor_surat' => 'B-0103/33210/KP.650/2026',
            'jabatan' => 'Petugas Lapangan',
            'hash' => 'verifyhashpdf1234567890abcdefgh',
        ]);
        $suratTugas->syncLampiranUsers([$member->id]);

        $response = $this->get(route('surat-tugas.verify.pdf', $suratTugas->hash));

        $response->assertOk();

        $payload = $response->baseResponse instanceof StreamedResponse
            ? $response->streamedContent()
            : $response->getContent();

        $this->assertStringStartsWith('%PDF-', $payload);
    }

    private function createSuratTugas(array $overrides = []): SuratTugas
    {
        if (! isset($overrides['survey_id'])) {
            $survey = Survey::create([
                'name' => 'Survei Verifikasi',
                'dasar_surat' => 'DIPA BPS Kabupaten Demak Tahun 2026',
                'start_date' => '2026-12-01',
                'end_date' => '2026-12-10',
                'is_active' => true,
            ]);
            $overrides['survey_id'] = $survey->id;
        }

        return SuratTugas::create(array_merge([
            'nomor_surat' => 'B-0100/33210/KP.650/2026',
            'nomor_urut' => 100,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'tanggal' => '2026-12-01',
            'waktu_mulai' => '2026-12-01',
            'waktu_selesai' => '2026-12-10',
            'keperluan' => 'Pelaksanaan Survei Verifikasi',
            'tempat_tugas' => 'Kabupaten Demak',
            'signer_name' => 'Khomarudin',
            'signer_nip' => '197512091999011001',
            'signer_title' => 'Kepala Badan Pusat Statistik Kabupaten Demak',
            'signer_city' => 'Demak',
            'status' => 'approved',
            'hash' => 'verifyhashdefault1234567890abcd',
        ], $overrides));
    }
}
