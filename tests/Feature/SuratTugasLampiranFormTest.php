<?php

namespace Tests\Feature;

use App\Filament\Resources\SuratTugasResource\Pages\CreateSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\EditSuratTugas;
use App\Filament\Resources\SuratTugasResource\Pages\ListSuratTugas;
use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use App\Models\BlockedSuratTugasNumber;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use App\Settings\SystemSettings;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasLampiranFormTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSettings::fake(SystemSettings::defaults());
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
        Gate::before(fn () => true);

        $this->admin = User::factory()->create(['name' => 'Admin']);
        $this->admin->assignRole('super_admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
    }

    public function test_create_and_edit_surat_tugas_with_lampiran_users_and_overlap_guard(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $mitra1 = User::factory()->create(['name' => 'Mitra Satu']);
        $mitra2 = User::factory()->create(['name' => 'Mitra Dua']);
        $mitra3 = User::factory()->create(['name' => 'Mitra Tiga']);

        $survey1 = Survey::create(['name' => 'Susenas Maret', 'is_active' => true]);
        $survey2 = Survey::create(['name' => 'Sakernas Agustus', 'is_active' => true]);

        foreach ([$dummy, $mitra1, $mitra2, $mitra3] as $u) {
            SurveyUser::create(['survey_id' => $survey1->id, 'user_id' => $u->id]);
            SurveyUser::create(['survey_id' => $survey2->id, 'user_id' => $u->id]);
        }

        // Creating with Terlampir requires at least one lampiran_user_ids
        Livewire::test(CreateSuratTugas::class)
            ->fillForm([
                'survey_id' => $survey1->id,
                'user_id' => $dummy->id,
                'lampiran_user_ids' => [],
                'jabatan' => 'Petugas Lapangan',
                'keperluan' => 'Pemutakhiran Rumah Tangga Susenas',
                'tempat_tugas' => 'Kabupaten Demak',
                'tanggal' => '2026-03-01',
                'waktu_mulai' => '2026-03-01',
                'waktu_selesai' => '2026-03-10',
            ])
            ->call('create')
            ->assertHasFormErrors(['lampiran_user_ids' => 'required']);

        // Create via Livewire CreateSuratTugas
        Livewire::test(CreateSuratTugas::class)
            ->fillForm([
                'survey_id' => $survey1->id,
                'user_id' => $dummy->id,
                'lampiran_user_ids' => [$mitra2->id, $mitra1->id],
                'jabatan' => 'Petugas Lapangan',
                'keperluan' => 'Pemutakhiran Rumah Tangga Susenas',
                'tempat_tugas' => 'Kabupaten Demak',
                'tanggal' => '2026-03-01',
                'waktu_mulai' => '2026-03-01',
                'waktu_selesai' => '2026-03-10',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $st = SuratTugas::where('user_id', $dummy->id)->firstOrFail();
        $this->assertSame([$mitra2->id, $mitra1->id], $st->lampiranUsers->pluck('id')->all());

        // Cross-survey overlap blocked in CreateSuratTugas
        Livewire::test(CreateSuratTugas::class)
            ->fillForm([
                'survey_id' => $survey2->id,
                'user_id' => $dummy->id,
                'lampiran_user_ids' => [$mitra1->id, $mitra3->id],
                'jabatan' => 'Petugas Lapangan',
                'keperluan' => 'Sakernas',
                'tanggal' => '2026-03-05',
                'waktu_mulai' => '2026-03-05',
                'waktu_selesai' => '2026-03-12',
            ])
            ->call('create')
            ->assertHasFormErrors(['lampiran_user_ids']);

        // Edit pre-fills and updates lampiran_user_ids
        Livewire::test(EditSuratTugas::class, ['record' => $st->getRouteKey()])
            ->assertFormSet([
                'lampiran_user_ids' => [$mitra2->id, $mitra1->id],
            ])
            ->fillForm([
                'lampiran_user_ids' => [$mitra1->id, $mitra3->id],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$mitra1->id, $mitra3->id], $st->fresh()->lampiranUsers->pluck('id')->all());

        // ListSuratTugas renders with lampiran count
        Livewire::test(ListSuratTugas::class)
            ->assertSuccessful()
            ->assertSee('2 petugas terlampir');

        // abaikan_validasi = true bypasses lampiran overlap check (with mandatory overlap_reason)
        Livewire::test(CreateSuratTugas::class)
            ->fillForm([
                'survey_id' => $survey2->id,
                'user_id' => $dummy->id,
                'lampiran_user_ids' => [$mitra1->id, $mitra3->id],
                'jabatan' => 'Petugas Lapangan',
                'keperluan' => 'Sakernas Override',
                'tanggal' => '2026-03-05',
                'abaikan_validasi' => true,
                'overlap_reason' => 'Jadwal lapangan berbeda hari',
                'waktu_mulai' => '2026-03-05',
                'waktu_selesai' => '2026-03-12',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $stOverride = SuratTugas::where('keperluan', 'Sakernas Override')->firstOrFail();
        $this->assertSame([$mitra1->id, $mitra3->id], $stOverride->lampiranUsers->pluck('id')->all());

        // Switching user_id to a regular employee clears lampiranUsers
        Livewire::test(EditSuratTugas::class, ['record' => $st->getRouteKey()])
            ->fillForm([
                'user_id' => $mitra2->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertCount(0, $st->fresh()->lampiranUsers);

        // Switching a regular SuratTugas to Terlampir requires lampiran_user_ids
        Livewire::test(EditSuratTugas::class, ['record' => $st->getRouteKey()])
            ->fillForm([
                'user_id' => $dummy->id,
                'lampiran_user_ids' => [],
            ])
            ->call('save')
            ->assertHasFormErrors(['lampiran_user_ids' => 'required']);

        Livewire::test(EditSuratTugas::class, ['record' => $st->getRouteKey()])
            ->fillForm([
                'user_id' => $dummy->id,
                'lampiran_user_ids' => [$mitra2->id],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([$mitra2->id], $st->fresh()->lampiranUsers->pluck('id')->all());
    }

    public function test_legacy_terlampir_without_pivot_can_be_edited_and_blocked_number_supports_lampiran(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $mitra = User::factory()->create(['name' => 'Mitra Empat']);
        $survey = Survey::create(['name' => 'Survey Legacy', 'is_active' => true]);

        $legacySt = SuratTugas::create([
            'user_id' => $dummy->id,
            'survey_id' => $survey->id,
            'nomor_surat' => 'B-0010/33210/KP.650/2026',
            'nomor_urut' => 10,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Lama',
            'tanggal' => '2026-04-01',
            'waktu_mulai' => '2026-04-01',
            'waktu_selesai' => '2026-04-02',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);

        Livewire::test(EditSuratTugas::class, ['record' => $legacySt->getRouteKey()])
            ->fillForm(['keperluan' => 'Diperbarui'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Diperbarui', $legacySt->fresh()->keperluan);

        $blocked = BlockedSuratTugasNumber::create([
            'year' => 2026,
            'nomor_urut' => 11,
            'blocked_by' => $this->admin->id,
        ]);

        $fromBlocked = SuratTugasFormFactory::createSuratTugasFromBlocked($blocked, [
            'user_id' => $dummy->id,
            'survey_id' => $survey->id,
            'lampiran_user_ids' => [$mitra->id],
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Dari Nomor Blokir',
            'tanggal' => '2026-04-10',
            'waktu_mulai' => '2026-04-10',
            'waktu_selesai' => '2026-04-12',
        ]);

        $this->assertSame([$mitra->id], $fromBlocked->lampiranUsers->pluck('id')->all());

        // Overlap check enforced for blocked numbers when user_id is Terlampir
        $blocked2 = BlockedSuratTugasNumber::create([
            'year' => 2026,
            'nomor_urut' => 12,
            'blocked_by' => $this->admin->id,
        ]);

        $survey2 = Survey::create(['name' => 'Survey Bentrok', 'is_active' => true]);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Overlap:');

        SuratTugasFormFactory::createSuratTugasFromBlocked($blocked2, [
            'user_id' => $dummy->id,
            'survey_id' => $survey2->id,
            'lampiran_user_ids' => [$mitra->id],
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Bentrok Nomor Blokir',
            'tanggal' => '2026-04-11',
            'waktu_mulai' => '2026-04-11',
            'waktu_selesai' => '2026-04-15',
        ]);
    }
}
