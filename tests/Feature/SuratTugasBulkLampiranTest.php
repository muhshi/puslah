<?php

namespace Tests\Feature;

use App\Filament\Resources\SuratTugasResource\Pages\CreateBulkSuratTugas;
use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use App\Settings\SystemSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasBulkLampiranTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSettings::fake(SystemSettings::defaults());
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);
        Gate::before(fn () => true);

        $this->admin = User::factory()->create(['name' => 'Admin']);
        $this->admin->assignRole('super_admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
    }

    public function test_selecting_terlampir_in_create_bulk_auto_opens_modal_and_creates_lampiran_surat_tugas(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $dummy->assignRole(['Mitra', 'Organik']);
        $dummy->profile->update(['jabatan' => 'Terlampir']);

        $mitra1 = User::factory()->create(['name' => 'Mitra Satu']);
        $mitra1->assignRole('Mitra');
        $mitra1->profile->update(['jabatan' => 'Mitra Statistik']);

        $mitra2 = User::factory()->create(['name' => 'Mitra Dua']);
        $mitra2->assignRole('Mitra');
        $mitra2->profile->update(['jabatan' => 'Mitra Statistik']);

        $organik = User::factory()->create(['name' => 'Organik Satu']);
        $organik->assignRole('Organik');
        $organik->profile->update(['jabatan' => 'Statistisi Ahli Pertama']);

        $survey = Survey::create([
            'name' => 'Coba Lampiran',
            'start_date' => '2026-12-10',
            'end_date' => '2026-12-12',
            'is_active' => true,
        ]);

        foreach ([$dummy, $mitra1, $mitra2, $organik] as $user) {
            SurveyUser::create(['survey_id' => $survey->id, 'user_id' => $user->id]);
        }

        Livewire::test(CreateBulkSuratTugas::class)
            ->set('data.survey_id', $survey->id)
            ->set('data.mitra_user_ids', [$dummy->id])
            ->assertActionMounted('selectLampiranUsers')
            ->setActionData([
                'lampiran_mitra_user_ids' => [$mitra2->id, $mitra1->id],
                'lampiran_organik_user_ids' => [],
                'jabatan_lampiran' => 'Petugas Lapangan',
            ])
            ->callMountedAction()
            ->assertSet('data.lampiran_user_ids', [$mitra2->id, $mitra1->id])
            ->assertSet('data.jabatan_lampiran', 'Petugas Lapangan')
            // Re-opening via the "Ubah Daftar Lampiran" button mounts its own modal directly and updates Organik + Mitra
            ->callAction(TestAction::make('editLampiranUsers')->schemaComponent(true), data: [
                'lampiran_mitra_user_ids' => [$mitra2->id, $mitra1->id],
                'lampiran_organik_user_ids' => [],
                'jabatan_lampiran' => 'Petugas Lapangan',
            ])
            // Even if Terlampir is also checked in Organik alongside Organik Satu, Terlampir only creates 1 ST
            ->set('data.pegawai_bps_user_ids', [$dummy->id, $organik->id])
            ->set('data.keperluan', 'Coba Lampiran')
            ->set('data.tanggal', '2026-12-10')
            ->set('data.waktu_mulai', '2026-12-10')
            ->set('data.waktu_selesai', '2026-12-12')
            ->call('create')
            ->assertHasNoErrors();

        $this->assertSame(2, SuratTugas::count());

        $terlampirSt = SuratTugas::where('user_id', $dummy->id)->firstOrFail();
        $this->assertSame('Petugas Lapangan', $terlampirSt->jabatan);
        $this->assertSame([$mitra2->id, $mitra1->id], $terlampirSt->lampiranUsers->pluck('id')->all());

        $organikSt = SuratTugas::where('user_id', $organik->id)->firstOrFail();
        $this->assertSame('Statistisi Ahli Pertama', $organikSt->jabatan);
        $this->assertCount(0, $organikSt->lampiranUsers);
    }

    public function test_create_bulk_requires_lampiran_members_and_blocks_overlaps(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $dummy->assignRole('Mitra');

        $mitra1 = User::factory()->create(['name' => 'Mitra Satu']);
        $mitra1->assignRole('Mitra');

        $survey1 = Survey::create(['name' => 'Susenas', 'is_active' => true]);
        $survey2 = Survey::create(['name' => 'Sakernas', 'is_active' => true]);

        foreach ([$dummy, $mitra1] as $u) {
            SurveyUser::create(['survey_id' => $survey1->id, 'user_id' => $u->id]);
            SurveyUser::create(['survey_id' => $survey2->id, 'user_id' => $u->id]);
        }

        // 1. Fails modal validation when both Mitra and Organik lists are empty, and create() blocks empty lampiran
        Livewire::test(CreateBulkSuratTugas::class)
            ->set('data.survey_id', $survey1->id)
            ->set('data.mitra_user_ids', [$dummy->id])
            ->assertActionMounted('selectLampiranUsers')
            ->setActionData([
                'lampiran_mitra_user_ids' => [],
                'lampiran_organik_user_ids' => [],
                'jabatan_lampiran' => 'Petugas Lapangan',
            ])
            ->callMountedAction()
            ->assertHasActionErrors(['lampiran_mitra_user_ids'])
            ->unmountAction()
            ->set('data.lampiran_user_ids', [])
            ->set('data.keperluan', 'Susenas')
            ->set('data.tanggal', '2026-12-10')
            ->set('data.waktu_mulai', '2026-12-10')
            ->set('data.waktu_selesai', '2026-12-12')
            ->call('create');

        $this->assertSame(0, SuratTugas::count());

        // Create valid ST in survey1 for mitra1
        SuratTugas::create([
            'user_id' => $mitra1->id,
            'survey_id' => $survey1->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Mitra Statistik',
            'keperluan' => 'Susenas',
            'tanggal' => '2026-12-10',
            'waktu_mulai' => '2026-12-10',
            'waktu_selesai' => '2026-12-12',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);

        // 2. Blocks cross-survey overlap when mitra1 chosen in lampiran on survey2
        Livewire::test(CreateBulkSuratTugas::class)
            ->set('data.survey_id', $survey2->id)
            ->set('data.mitra_user_ids', [$dummy->id])
            ->set('data.lampiran_user_ids', [$mitra1->id])
            ->set('data.jabatan_lampiran', 'Petugas Lapangan')
            ->set('data.keperluan', 'Sakernas')
            ->set('data.tanggal', '2026-12-11')
            ->set('data.waktu_mulai', '2026-12-11')
            ->set('data.waktu_selesai', '2026-12-13')
            ->call('create');

        $this->assertSame(1, SuratTugas::count());

        // 3. Same-batch conflict (mitra1 both individual and in lampiran) blocked unless abaikan_validasi
        Livewire::test(CreateBulkSuratTugas::class)
            ->set('data.survey_id', $survey2->id)
            ->set('data.mitra_user_ids', [$dummy->id, $mitra1->id])
            ->set('data.lampiran_user_ids', [$mitra1->id])
            ->set('data.jabatan_lampiran', 'Petugas Lapangan')
            ->set('data.keperluan', 'Sakernas')
            ->set('data.tanggal', '2026-12-20')
            ->set('data.waktu_mulai', '2026-12-20')
            ->set('data.waktu_selesai', '2026-12-22')
            ->call('create');

        $this->assertSame(1, SuratTugas::count());
    }

    public function test_get_active_survey_options_excludes_exhausted_survey_with_lampiran(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $mitra = User::factory()->create(['name' => 'Mitra Satu']);
        $survey = Survey::create([
            'name' => 'Selesai Lampiran',
            'is_active' => true,
            'is_multiple' => false,
        ]);

        SurveyUser::create(['survey_id' => $survey->id, 'user_id' => $dummy->id]);
        SurveyUser::create(['survey_id' => $survey->id, 'user_id' => $mitra->id]);

        $st = SuratTugas::create([
            'user_id' => $dummy->id,
            'survey_id' => $survey->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Selesai Lampiran',
            'tanggal' => '2026-12-10',
            'waktu_mulai' => '2026-12-10',
            'waktu_selesai' => '2026-12-12',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);
        $st->syncLampiranUsers([$mitra->id]);

        $options = SuratTugasFormFactory::getActiveSurveyOptions(onlyWithRemainingParticipants: true);
        $this->assertArrayNotHasKey($survey->id, $options);
    }
}
