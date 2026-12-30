<?php

namespace Tests\Feature;

use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use App\Services\SuratTugasPdfService;
use App\Settings\SystemSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasPdfTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSettings::fake(SystemSettings::defaults());
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);
    }

    public function test_dompdf_allows_data_uri_protocol_for_inline_images_and_qr(): void
    {
        $protocols = config('dompdf.options.allowed_protocols');

        $this->assertIsArray($protocols);
        $this->assertArrayHasKey('data://', $protocols);
    }

    public function test_approved_surat_tugas_pdf_renders_logo_and_qr_without_dompdf_warnings(): void
    {
        global $_dompdf_warnings;
        $_dompdf_warnings = [];

        $user = User::factory()->create(['name' => 'Pegawai Uji']);
        $user->profile->update([
            'full_name' => 'Pegawai Uji, S.Stat',
            'jabatan' => 'Statistisi Ahli Pertama',
        ]);

        $survey = Survey::create([
            'name' => 'Survei Uji Coba',
            'dasar_surat' => 'DIPA BPS Kabupaten Demak Tahun 2026',
            'start_date' => '2026-11-26',
            'end_date' => '2026-11-27',
            'is_active' => true,
        ]);

        $suratTugas = SuratTugas::create([
            'survey_id' => $survey->id,
            'user_id' => $user->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Pendataan Lapangan',
            'tanggal' => '2026-11-26',
            'waktu_mulai' => '2026-11-26',
            'waktu_selesai' => '2026-11-27',
            'keperluan' => 'Pelaksanaan Survei Uji Coba',
            'tempat_tugas' => 'Kabupaten Demak',
            'signer_name' => 'Khomarudin',
            'signer_nip' => '197512091999011001',
            'signer_title' => 'Kepala Badan Pusat Statistik Kabupaten Demak',
            'signer_city' => 'Demak',
            'status' => 'approved',
            'hash' => 'testhash1234567890abcdefghijklmn',
        ]);

        $pdf = app(SuratTugasPdfService::class)->renderPdf($suratTugas);
        $output = $pdf->output();
        $warnings = implode("\n", $_dompdf_warnings ?? []);

        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertDoesNotMatchRegularExpression('/Permission denied|protocol is not supported|Image not found/i', $warnings);
        $this->assertStringContainsString('/Subtype /Image', $output);
        $this->assertGreaterThan(0, $pdf->getDomPDF()->getCanvas()->get_cpdf()->numImages);
        $this->assertGreaterThan(15000, strlen($output));
    }

    public function test_regular_surat_tugas_without_lampiran_renders_single_page_without_lampiran_section(): void
    {
        global $_dompdf_warnings;
        $_dompdf_warnings = [];

        $suratTugas = $this->createSuratTugas(['nomor_surat' => 'B-0002/33210/KP.650/2026']);

        $service = app(SuratTugasPdfService::class);
        $viewData = $service->buildViewData($suratTugas);
        $html = view('surat-tugas.pdf_table_layout', $viewData)->render();

        $this->assertStringNotContainsString('Lampiran Surat Tugas', $html);

        $pdf = $service->renderPdf($suratTugas);
        $pdf->output();

        $this->assertSame(1, $pdf->getDomPDF()->getCanvas()->get_page_count());
        $this->assertNoUnexpectedDompdfWarnings();
    }

    public function test_surat_tugas_with_lampiran_renders_four_column_lampiran_page(): void
    {
        global $_dompdf_warnings;
        $_dompdf_warnings = [];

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
            'jabatan' => 'Fungsional Umum Subbagian Umum',
        ]);

        $memberWithoutRoleOrJabatan = User::factory()->create(['name' => 'Budi Tanpa Jabatan']);
        $memberWithoutRoleOrJabatan->syncRoles([]);
        $memberWithoutRoleOrJabatan->profile->update([
            'full_name' => 'Budi Tanpa Jabatan',
            'jabatan' => null,
        ]);

        $suratTugas = $this->createSuratTugas([
            'user_id' => $terlampir->id,
            'nomor_surat' => 'B-0003/33210/KP.650/2026',
            'jabatan' => 'Petugas Pendataan Lapangan',
            'keperluan' => 'Pelaksanaan Survei Sosial Ekonomi Nasional',
            'tanggal' => '2026-11-26',
        ]);
        $suratTugas->syncLampiranUsers([$memberMitra->id, $memberOrganik->id, $memberWithoutRoleOrJabatan->id]);

        $service = app(SuratTugasPdfService::class);
        $viewData = $service->buildViewData($suratTugas);
        $html = view('surat-tugas.pdf_table_layout', $viewData)->render();

        $this->assertStringContainsString('Lampiran Surat Tugas', $html);
        $this->assertStringContainsString($suratTugas->keperluan, $html);
        $this->assertStringContainsString($suratTugas->nomor_surat, $html);
        $this->assertStringContainsString($suratTugas->tanggal->translatedFormat('d F Y'), $html);
        $this->assertStringContainsString('NO', $html);
        $this->assertStringContainsString('N A M A', $html);
        $this->assertStringContainsString('JABATAN', $html);
        $this->assertStringContainsString('BERTUGAS SEBAGAI', $html);
        $this->assertStringContainsString('(1)', $html);
        $this->assertStringContainsString('(2)', $html);
        $this->assertStringContainsString('(3)', $html);
        $this->assertStringContainsString('(4)', $html);
        $this->assertStringContainsString('Ahmad Mitra, S.E.', $html);
        $this->assertStringContainsString('Mitra Statistik', $html);
        $this->assertStringContainsString('Siti Organik, S.Stat', $html);
        $this->assertStringContainsString('Pegawai Organik', $html);
        $this->assertStringNotContainsString('Fungsional Umum Subbagian Umum', $html);
        $this->assertStringContainsString('Budi Tanpa Jabatan', $html);
        $this->assertMatchesRegularExpression('/<td[^>]*>\s*-\s*<\/td>/', $html);

        $pdf = $service->renderPdf($suratTugas);
        $output = $pdf->output();

        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertGreaterThanOrEqual(2, $pdf->getDomPDF()->getCanvas()->get_page_count());
        $this->assertNoUnexpectedDompdfWarnings();
    }

    public function test_multi_page_lampiran_with_45_members_renders_three_or_more_pages_without_warnings(): void
    {
        global $_dompdf_warnings;
        $_dompdf_warnings = [];

        $terlampir = User::factory()->create(['name' => 'Terlampir']);
        $memberIds = [];

        for ($i = 1; $i <= 45; $i++) {
            $member = User::factory()->create(['name' => "Petugas Lapangan {$i}"]);
            $member->profile->update([
                'full_name' => "Petugas Lapangan Nomor {$i}",
                'jabatan' => 'Mitra Statistik',
            ]);
            $memberIds[] = $member->id;
        }

        $suratTugas = $this->createSuratTugas([
            'user_id' => $terlampir->id,
            'nomor_surat' => 'B-0004/33210/KP.650/2026',
        ]);
        $suratTugas->syncLampiranUsers($memberIds);

        $pdf = app(SuratTugasPdfService::class)->renderPdf($suratTugas);
        $output = $pdf->output();

        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertGreaterThanOrEqual(3, $pdf->getDomPDF()->getCanvas()->get_page_count());
        $this->assertNoUnexpectedDompdfWarnings();
    }

    public function test_preview_route_returns_200_and_includes_lampiran_data(): void
    {
        $terlampir = User::factory()->create(['name' => 'Terlampir']);
        $member = User::factory()->create(['name' => 'Siti Aminah']);
        $member->profile->update([
            'full_name' => 'Siti Aminah, A.Md',
            'jabatan' => 'Mitra Pendata',
        ]);

        $suratTugas = $this->createSuratTugas([
            'user_id' => $terlampir->id,
            'nomor_surat' => 'B-0005/33210/KP.650/2026',
            'status' => 'draft',
            'hash' => null,
        ]);
        $suratTugas->syncLampiranUsers([$member->id]);

        $admin = User::factory()->create();
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $admin->assignRole('super_admin');

        $response = $this->actingAs($admin)->get(route('surat-tugas.preview', ['id' => $suratTugas->id]));

        $response->assertOk();
        $response->assertSee('Lampiran Surat Tugas');
        $response->assertSee('Siti Aminah, A.Md');
        $response->assertSee('Mitra Statistik');
        $response->assertSee($suratTugas->nomor_surat);

        $service = app(SuratTugasPdfService::class);
        $this->assertNull($service->buildViewData($suratTugas->fresh(), false)['qrBase64']);
        $this->assertNotNull($service->buildViewData($suratTugas->fresh(), true)['qrBase64']);
    }

    private function assertNoUnexpectedDompdfWarnings(): void
    {
        global $_dompdf_warnings;

        $unexpectedWarnings = array_values(array_filter(
            $_dompdf_warnings ?? [],
            fn (string $warning): bool => $warning !== "'text_justify' is not a recognized CSS property."
        ));

        $this->assertSame([], $unexpectedWarnings);
    }

    private function createSuratTugas(array $overrides = []): SuratTugas
    {
        if (! isset($overrides['user_id'])) {
            $user = User::factory()->create(['name' => 'Pegawai Uji']);
            $user->profile->update([
                'full_name' => 'Pegawai Uji, S.Stat',
                'jabatan' => 'Statistisi Ahli Pertama',
            ]);
            $overrides['user_id'] = $user->id;
        }

        if (! isset($overrides['survey_id'])) {
            $survey = Survey::create([
                'name' => 'Survei Uji Coba',
                'dasar_surat' => 'DIPA BPS Kabupaten Demak Tahun 2026',
                'start_date' => '2026-11-26',
                'end_date' => '2026-11-27',
                'is_active' => true,
            ]);
            $overrides['survey_id'] = $survey->id;
        }

        return SuratTugas::create(array_merge([
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Pendataan Lapangan',
            'tanggal' => '2026-11-26',
            'waktu_mulai' => '2026-11-26',
            'waktu_selesai' => '2026-11-27',
            'keperluan' => 'Pelaksanaan Survei Uji Coba',
            'tempat_tugas' => 'Kabupaten Demak',
            'signer_name' => 'Khomarudin',
            'signer_nip' => '197512091999011001',
            'signer_title' => 'Kepala Badan Pusat Statistik Kabupaten Demak',
            'signer_city' => 'Demak',
            'status' => 'approved',
            'hash' => 'testhash1234567890abcdefghijklmn',
        ], $overrides));
    }
}
