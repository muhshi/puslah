<?php

namespace Tests\Feature;

use App\Filament\Resources\SuratTugasResource\Pages\CreateBulkSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\CreateSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\ListSuratTugas;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use App\Settings\SystemSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasSmartOverlapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSettings::fake(SystemSettings::defaults());
        Gate::before(fn () => true);

        foreach (['super_admin', 'Kepala', 'Kasubag', 'Ketua Tim', 'Operator', 'Mitra', 'Organik'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function createSt(
        User $user,
        Survey $survey,
        string $mulai,
        string $selesai,
        int $urut = 1,
        ?string $overlapReason = null,
        ?string $tanggal = null
    ): SuratTugas {
        $tanggal ??= $mulai;
        $year = (int) substr($tanggal, 0, 4);
        $pad = str_pad((string) $urut, 4, '0', STR_PAD_LEFT);

        return SuratTugas::create([
            'user_id' => $user->id,
            'survey_id' => $survey->id,
            'nomor_surat' => "B-{$pad}/33210/KP.650/{$year}",
            'nomor_urut' => $urut,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => $survey->name,
            'tanggal' => $tanggal,
            'waktu_mulai' => $mulai,
            'waktu_selesai' => $selesai,
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
            'overlap_reason' => $overlapReason,
        ]);
    }

    public function test_long_duration_overlap_is_classified_as_soft_in_both_directions(): void
    {
        // Boundary check: 29 days vs 30 days inclusive
        $this->assertFalse(SuratTugas::isDurationLong('2026-12-01', '2026-12-29'));
        $this->assertTrue(SuratTugas::isDurationLong('2026-12-01', '2026-12-30'));

        $user = User::factory()->create(['name' => 'MURIAN']);
        $ubinan = Survey::create(['name' => 'Ubinan Subround 3 2026']);
        $ksa = Survey::create(['name' => 'KSA Padi Desember 2026']);

        // Existing ST is 122 days (>= 30 days)
        $ubinanSt = $this->createSt($user, $ubinan, '2026-09-01', '2026-12-31', 4451);

        $result = SuratTugas::classifyOverlap($user->id, $ksa->id, '2026-12-21', '2026-12-31');
        $this->assertNull($result['blocking']);
        $this->assertNotNull($result['soft']);
        $this->assertSame($ubinanSt->id, $result['soft']->id);

        // Reverse direction: existing ST is 11 days (< 30), incoming is 122 days (>= 30)
        $user2 = User::factory()->create(['name' => 'PETUGAS 2']);
        $ksaSt = $this->createSt($user2, $ksa, '2026-12-21', '2026-12-31', 4452);

        $reverse = SuratTugas::classifyOverlap($user2->id, $ubinan->id, '2026-09-01', '2026-12-31');
        $this->assertNull($reverse['blocking']);
        $this->assertNotNull($reverse['soft']);
        $this->assertSame($ksaSt->id, $reverse['soft']->id);
    }

    public function test_short_blocking_overlap_is_not_masked_by_long_soft_overlap(): void
    {
        $user = User::factory()->create(['name' => 'MURIAN']);
        $ubinan = Survey::create(['name' => 'Ubinan Subround 3']);
        $pelatihan = Survey::create(['name' => 'Pelatihan Susenas']);
        $ksa = Survey::create(['name' => 'KSA Padi']);

        // Created first: long-duration soft ST
        $ubinanSt = $this->createSt($user, $ubinan, '2026-09-01', '2026-12-31', 1);
        // Created second: short-duration blocking ST
        $pelatihanSt = $this->createSt($user, $pelatihan, '2026-12-22', '2026-12-24', 2);

        $result = SuratTugas::classifyOverlap($user->id, $ksa->id, '2026-12-21', '2026-12-31');
        $this->assertNotNull($result['blocking']);
        $this->assertSame($pelatihanSt->id, $result['blocking']->id);
        $this->assertNotNull($result['soft']);
        $this->assertSame($ubinanSt->id, $result['soft']->id);
    }

    public function test_operator_can_create_ksa_overlapping_with_ubinan_and_records_auto_overlap_reason(): void
    {
        $operator = User::factory()->create(['name' => 'Operator Tim Produksi']);
        $operator->assignRole('Operator');

        $pegawai = User::factory()->create(['name' => 'MURIAN']);
        $pegawai->assignRole('Organik');

        $ubinan = Survey::create(['name' => 'Ubinan Subround 3', 'is_active' => true]);
        $ksa = Survey::create(['name' => 'KSA Padi Desember 2026', 'is_active' => true]);
        SurveyUser::create(['survey_id' => $ksa->id, 'user_id' => $pegawai->id]);

        $this->createSt($pegawai, $ubinan, '2026-09-01', '2026-12-31', 4451);

        $this->actingAs($operator);

        Livewire::test(CreateBulkSuratTugas::class)
            ->fillForm([
                'survey_id' => $ksa->id,
                'pegawai_bps_user_ids' => [$pegawai->id],
                'sumber_jabatan' => 'manual',
                'jabatan' => 'Petugas KSA',
                'keperluan' => 'KSA Padi Desember 2026',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-12-21',
                'waktu_mulai' => '2026-12-21',
                'waktu_selesai' => '2026-12-31',
                'nomor_urut_mulai' => 4452,
            ])
            ->call('create')
            ->assertNotified('Perhatian: Terdapat Surat Tugas Beririsan')
            ->assertRedirect();

        $created = SuratTugas::where('survey_id', $ksa->id)->where('user_id', $pegawai->id)->first();
        $this->assertNotNull($created);
        $this->assertNotNull($created->overlap_reason);
        $this->assertStringContainsString('B-4451/33210/KP.650/2026', $created->overlap_reason);
    }

    public function test_ketua_tim_can_bypass_short_overlap_only_with_mandatory_overlap_reason(): void
    {
        $ketuaTim = User::factory()->create(['name' => 'Ketua Tim Produksi']);
        $ketuaTim->assignRole('Ketua Tim');

        $pegawai = User::factory()->create(['name' => 'BUDI']);
        $pegawai->assignRole('Organik');

        $surveiA = Survey::create(['name' => 'Survei A', 'is_active' => true]);
        $surveiB = Survey::create(['name' => 'Survei B', 'is_active' => true]);
        SurveyUser::create(['survey_id' => $surveiB->id, 'user_id' => $pegawai->id]);

        $this->createSt($pegawai, $surveiA, '2026-12-10', '2026-12-15', 100);

        $this->actingAs($ketuaTim);

        // Without overlap_reason when abaikan_validasi=true -> validation error
        Livewire::test(CreateBulkSuratTugas::class)
            ->fillForm([
                'survey_id' => $surveiB->id,
                'pegawai_bps_user_ids' => [$pegawai->id],
                'sumber_jabatan' => 'manual',
                'jabatan' => 'Petugas',
                'keperluan' => 'Survei B',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-12-11',
                'waktu_mulai' => '2026-12-11',
                'waktu_selesai' => '2026-12-14',
                'nomor_urut_mulai' => 101,
                'abaikan_validasi' => true,
                'overlap_reason' => '',
            ])
            ->call('create')
            ->assertHasFormErrors(['overlap_reason']);

        // With overlap_reason -> succeeds, persists overlap_reason & logs in activity log
        Livewire::test(CreateBulkSuratTugas::class)
            ->fillForm([
                'survey_id' => $surveiB->id,
                'pegawai_bps_user_ids' => [$pegawai->id],
                'sumber_jabatan' => 'manual',
                'jabatan' => 'Petugas',
                'keperluan' => 'Survei B',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-12-11',
                'waktu_mulai' => '2026-12-11',
                'waktu_selesai' => '2026-12-14',
                'nomor_urut_mulai' => 101,
                'abaikan_validasi' => true,
                'overlap_reason' => 'Jadwal lapangan berbeda hari dengan Survei A',
            ])
            ->call('create')
            ->assertRedirect();

        $created = SuratTugas::where('survey_id', $surveiB->id)->where('user_id', $pegawai->id)->first();
        $this->assertNotNull($created);
        $this->assertSame('Jadwal lapangan berbeda hari dengan Survei A', $created->overlap_reason);

        $activity = Activity::forSubject($created)->latest('id')->first();
        $this->assertNotNull($activity);
        $this->assertSame(
            'Jadwal lapangan berbeda hari dengan Survei A',
            data_get($activity->properties, 'attributes.overlap_reason')
        );
    }

    public function test_operator_is_still_blocked_on_short_duration_overlap_even_if_spoofing_bypass(): void
    {
        $operator = User::factory()->create(['name' => 'Operator']);
        $operator->assignRole('Operator');

        $pegawai = User::factory()->create(['name' => 'SITI']);
        $pegawai->assignRole('Organik');

        $surveiA = Survey::create(['name' => 'Pelatihan A', 'is_active' => true]);
        $surveiB = Survey::create(['name' => 'Pelatihan B', 'is_active' => true]);
        SurveyUser::create(['survey_id' => $surveiB->id, 'user_id' => $pegawai->id]);

        $this->createSt($pegawai, $surveiA, '2026-12-10', '2026-12-12', 200);

        $this->actingAs($operator);

        Livewire::test(CreateBulkSuratTugas::class)
            ->fillForm([
                'survey_id' => $surveiB->id,
                'pegawai_bps_user_ids' => [$pegawai->id],
                'sumber_jabatan' => 'manual',
                'jabatan' => 'Peserta',
                'keperluan' => 'Pelatihan B',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-12-11',
                'waktu_mulai' => '2026-12-11',
                'waktu_selesai' => '2026-12-13',
                'nomor_urut_mulai' => 201,
            ])
            ->set('data.abaikan_validasi', true)
            ->set('data.overlap_reason', 'Mencoba bypass tanpa hak akses')
            ->call('create')
            ->assertNoRedirect();

        $this->assertDatabaseMissing('surat_tugas', [
            'survey_id' => $surveiB->id,
            'user_id' => $pegawai->id,
        ]);
    }

    public function test_lampiran_soft_overlap_allowed_with_auto_reason_while_short_lampiran_overlap_blocked_for_operator(): void
    {
        $operator = User::factory()->create(['name' => 'Operator Lampiran']);
        $operator->assignRole('Operator');

        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $dummy->assignRole('Mitra');

        $mitraLong = User::factory()->create(['name' => 'Mitra Ubinan']);
        $mitraLong->assignRole('Mitra');

        $mitraShort = User::factory()->create(['name' => 'Mitra Pelatihan']);
        $mitraShort->assignRole('Mitra');

        $ubinan = Survey::create(['name' => 'Ubinan Subround 3', 'is_active' => true]);
        $pelatihan = Survey::create(['name' => 'Pelatihan Singkat', 'is_active' => true]);
        $ksa = Survey::create(['name' => 'KSA Lampiran', 'is_active' => true]);
        $sakernas = Survey::create(['name' => 'Sakernas Lampiran', 'is_active' => true]);

        foreach ([$dummy, $mitraLong, $mitraShort] as $u) {
            SurveyUser::create(['survey_id' => $ksa->id, 'user_id' => $u->id]);
            SurveyUser::create(['survey_id' => $sakernas->id, 'user_id' => $u->id]);
        }

        // Long-duration existing ST (>= 30 days) for mitraLong
        $this->createSt($mitraLong, $ubinan, '2026-09-01', '2026-12-31', 301);
        // Short-duration existing ST (< 30 days) for mitraShort
        $this->createSt($mitraShort, $pelatihan, '2026-12-10', '2026-12-12', 302);

        $this->actingAs($operator);

        // 1. Lampiran with soft overlap (>= 30 days) -> ALLOWED with auto overlap_reason
        Livewire::test(CreateBulkSuratTugas::class)
            ->set('data.survey_id', $ksa->id)
            ->set('data.mitra_user_ids', [$dummy->id])
            ->set('data.lampiran_user_ids', [$mitraLong->id])
            ->set('data.jabatan_lampiran', 'Petugas Lapangan')
            ->set('data.sumber_jabatan', 'manual')
            ->set('data.jabatan', 'Petugas Lapangan')
            ->set('data.keperluan', 'KSA Lampiran')
            ->set('data.tempat_tugas', 'Demak')
            ->set('data.tanggal', '2026-12-21')
            ->set('data.waktu_mulai', '2026-12-21')
            ->set('data.waktu_selesai', '2026-12-31')
            ->set('data.nomor_urut_mulai', 303)
            ->call('create')
            ->assertNotified('Perhatian: Terdapat Surat Tugas Beririsan')
            ->assertRedirect();

        $createdSoft = SuratTugas::where('survey_id', $ksa->id)->where('user_id', $dummy->id)->first();
        $this->assertNotNull($createdSoft);
        $this->assertNotNull($createdSoft->overlap_reason);
        $this->assertStringContainsString('B-0301/33210/KP.650/2026', $createdSoft->overlap_reason);

        // 2. Lampiran with short overlap (< 30 days) -> BLOCKED for Operator
        Livewire::test(CreateBulkSuratTugas::class)
            ->set('data.survey_id', $sakernas->id)
            ->set('data.mitra_user_ids', [$dummy->id])
            ->set('data.lampiran_user_ids', [$mitraShort->id])
            ->set('data.jabatan_lampiran', 'Petugas Lapangan')
            ->set('data.sumber_jabatan', 'manual')
            ->set('data.jabatan', 'Petugas Lapangan')
            ->set('data.keperluan', 'Sakernas Lampiran')
            ->set('data.tempat_tugas', 'Demak')
            ->set('data.tanggal', '2026-12-11')
            ->set('data.waktu_mulai', '2026-12-11')
            ->set('data.waktu_selesai', '2026-12-13')
            ->set('data.nomor_urut_mulai', 304)
            ->call('create')
            ->assertNoRedirect();

        $this->assertDatabaseMissing('surat_tugas', [
            'survey_id' => $sakernas->id,
            'user_id' => $dummy->id,
        ]);
    }

    public function test_list_surat_tugas_shows_beririsan_indicator_and_filter_works(): void
    {
        $kepala = User::factory()->create(['name' => 'Kepala BPS']);
        $kepala->assignRole('Kepala');

        $pegawai = User::factory()->create(['name' => 'Pegawai Uji']);
        $surveyA = Survey::create(['name' => 'Survei Beririsan', 'is_active' => true]);
        $surveyB = Survey::create(['name' => 'Survei Normal', 'is_active' => true]);

        $year = now()->year;
        $stBeririsan = $this->createSt(
            $pegawai,
            $surveyA,
            "{$year}-06-01",
            "{$year}-06-05",
            501,
            'Jadwal lapangan berbeda hari dengan Ubinan',
            "{$year}-06-01"
        );
        $stNormal = $this->createSt(
            $pegawai,
            $surveyB,
            "{$year}-07-01",
            "{$year}-07-05",
            502,
            null,
            "{$year}-07-01"
        );

        $this->actingAs($kepala);

        Livewire::test(ListSuratTugas::class)
            ->assertSuccessful()
            ->assertSee('⚠️ Beririsan')
            ->assertCanSeeTableRecords([$stBeririsan, $stNormal])
            ->filterTable('beririsan')
            ->assertCanSeeTableRecords([$stBeririsan])
            ->assertCanNotSeeTableRecords([$stNormal]);
    }

    public function test_create_surat_tugas_single_form_applies_smart_overlap_and_requires_reason_on_bypass(): void
    {
        $ketuaTim = User::factory()->create(['name' => 'Ketua Tim']);
        $ketuaTim->assignRole('Ketua Tim');

        $pegawai = User::factory()->create(['name' => 'ANDI']);
        $pegawai->assignRole('Organik');

        $ubinan = Survey::create(['name' => 'Ubinan Subround 3', 'is_active' => true]);
        $ksa = Survey::create(['name' => 'KSA Single', 'is_active' => true]);
        $pelatihan = Survey::create(['name' => 'Pelatihan Single', 'is_active' => true]);
        $susenas = Survey::create(['name' => 'Susenas Single', 'is_active' => true]);

        foreach ([$ksa, $susenas] as $s) {
            SurveyUser::create(['survey_id' => $s->id, 'user_id' => $pegawai->id]);
        }

        // Long existing ST (>= 30 days)
        $this->createSt($pegawai, $ubinan, '2026-09-01', '2026-12-31', 601);
        // Short existing ST (< 30 days)
        $this->createSt($pegawai, $pelatihan, '2026-08-10', '2026-08-12', 602);

        $this->actingAs($ketuaTim);

        // Soft overlap auto-allowed and records overlap_reason
        Livewire::test(CreateSuratTugas::class)
            ->fillForm([
                'survey_id' => $ksa->id,
                'user_id' => $pegawai->id,
                'jabatan' => 'Petugas KSA',
                'keperluan' => 'KSA Single',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-12-21',
                'waktu_mulai' => '2026-12-21',
                'waktu_selesai' => '2026-12-31',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $createdSoft = SuratTugas::where('survey_id', $ksa->id)->where('user_id', $pegawai->id)->firstOrFail();
        $this->assertStringContainsString('B-0601/33210/KP.650/2026', (string) $createdSoft->overlap_reason);

        // Short overlap with abaikan_validasi=true but empty overlap_reason -> validation error
        Livewire::test(CreateSuratTugas::class)
            ->fillForm([
                'survey_id' => $susenas->id,
                'user_id' => $pegawai->id,
                'jabatan' => 'Petugas Susenas',
                'keperluan' => 'Susenas Single',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-08-11',
                'waktu_mulai' => '2026-08-11',
                'waktu_selesai' => '2026-08-13',
                'abaikan_validasi' => true,
                'overlap_reason' => '',
            ])
            ->call('create')
            ->assertHasFormErrors(['overlap_reason']);

        // Short overlap with abaikan_validasi=true and valid overlap_reason -> succeeds
        Livewire::test(CreateSuratTugas::class)
            ->fillForm([
                'survey_id' => $susenas->id,
                'user_id' => $pegawai->id,
                'jabatan' => 'Petugas Susenas',
                'keperluan' => 'Susenas Single',
                'tempat_tugas' => 'Demak',
                'tanggal' => '2026-08-11',
                'waktu_mulai' => '2026-08-11',
                'waktu_selesai' => '2026-08-13',
                'abaikan_validasi' => true,
                'overlap_reason' => 'Pelatihan hanya sesi pagi, lapangan sore hari',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $createdBypass = SuratTugas::where('survey_id', $susenas->id)->where('user_id', $pegawai->id)->firstOrFail();
        $this->assertSame('Pelatihan hanya sesi pagi, lapangan sore hari', $createdBypass->overlap_reason);
    }

    public function test_get_overlap_details_computes_exact_intersection_ranges_and_renders_modal(): void
    {
        $kepala = User::factory()->create(['name' => 'Kepala BPS']);
        $kepala->assignRole('Kepala');

        $murian = User::factory()->create(['name' => 'MURIAN']);
        $ubinan = Survey::create(['name' => 'Ubinan Tanaman Pangan SR 3', 'is_active' => true]);
        $palawija = Survey::create(['name' => 'Updating Ubinan Palawija SR 1', 'is_active' => true]);
        $ksa = Survey::create(['name' => 'Survei KSA Padi Desember', 'is_active' => true]);

        $year = now()->year;
        $stUbinan = $this->createSt($murian, $ubinan, "{$year}-09-01", "{$year}-12-31", 701);
        $stPalawija = $this->createSt($murian, $palawija, "{$year}-12-15", "{$year}-12-31", 702);
        $stKsa = $this->createSt(
            $murian,
            $ksa,
            "{$year}-12-21",
            "{$year}-12-31",
            703,
            'Jadwal lapangan KSA berbeda hari dengan Updating Palawija'
        );

        $details = $stKsa->getOverlapDetails();
        $this->assertCount(2, $details);
        $this->assertSame($stUbinan->nomor_surat, $details[0]['nomor_surat']);
        $this->assertSame('Ubinan Tanaman Pangan SR 3', $details[0]['survey_name']);
        $this->assertSame(11, $details[0]['overlap_days']);
        $this->assertTrue($details[0]['is_long_duration']);

        $this->assertSame($stPalawija->nomor_surat, $details[1]['nomor_surat']);
        $this->assertSame('Updating Ubinan Palawija SR 1', $details[1]['survey_name']);
        $this->assertSame(11, $details[1]['overlap_days']);
        $this->assertFalse($details[1]['is_long_duration']);

        // Render modal view directly & via table column action in ListSuratTugas
        $html = view('filament.resources.surat-tugas-resource.overlap-detail-modal', [
            'record' => $stKsa->load(['survey', 'user', 'lampiranUsers']),
            'overlaps' => $details,
        ])->render();

        $this->assertStringContainsString('Survei KSA Padi Desember', $html);
        $this->assertStringContainsString('Ubinan Tanaman Pangan SR 3', $html);
        $this->assertStringContainsString('Updating Ubinan Palawija SR 1', $html);
        $this->assertStringContainsString('11 hari', $html);
        $this->assertStringContainsString('Jadwal lapangan KSA berbeda hari dengan Updating Palawija', $html);

        $this->actingAs($kepala);
        $action = \Filament\Actions\Testing\TestAction::make('viewOverlapDetail')->table($stKsa);

        $test = Livewire::test(ListSuratTugas::class)
            ->assertSee('⚠️ Beririsan (klik detail)')
            ->assertSeeHtml('viewOverlapDetail')
            ->mountAction($action)
            ->assertActionMounted($action);

        $mountedAction = $test->instance()->getMountedAction();
        $this->assertNotNull($mountedAction);
        $this->assertSame('Detail Irisan Jadwal Surat Tugas', (string) $mountedAction->getModalHeading());
        $modalHtml = (string) $mountedAction->getModalContent();
        $this->assertStringContainsString('Ubinan Tanaman Pangan SR 3', $modalHtml);
        $this->assertStringContainsString('Updating Ubinan Palawija SR 1', $modalHtml);
        $this->assertStringContainsString('11 hari', $modalHtml);

        // Non-overlapping record cannot mount the overlap detail modal
        $disabledAction = \Filament\Actions\Testing\TestAction::make('viewOverlapDetail')->table($stUbinan);
        Livewire::test(ListSuratTugas::class)
            ->mountAction($disabledAction)
            ->assertActionNotMounted($disabledAction);
    }
}
