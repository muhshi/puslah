<?php

namespace Tests\Feature;

use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasLampiranModelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    public function test_it_identifies_terlampir_and_lampiran_users_case_insensitively(): void
    {
        $terlampir = User::factory()->create(['name' => 'Terlampir']);
        $petugasTerlampir = User::factory()->create(['name' => 'Petugas Terlampir']);
        $lampiran = User::factory()->create(['name' => 'Lampiran']);
        $lampiranSatu = User::factory()->create(['name' => 'lampiran 1']);
        $regular = User::factory()->create(['name' => 'Budi Santoso']);

        $this->assertTrue(SuratTugas::isTerlampirUser($terlampir));
        $this->assertTrue(SuratTugas::isTerlampirUser($petugasTerlampir));
        $this->assertTrue(SuratTugas::isTerlampirUser($lampiran));
        $this->assertTrue(SuratTugas::isTerlampirUser($lampiranSatu));
        $this->assertFalse(SuratTugas::isTerlampirUser($regular));
        $this->assertFalse(SuratTugas::isTerlampirUser(null));

        $this->assertTrue(SuratTugas::isTerlampirUserId($terlampir->id));
        $this->assertTrue(SuratTugas::isTerlampirUserId($lampiranSatu->id));
        $this->assertFalse(SuratTugas::isTerlampirUserId($regular->id));
        $this->assertFalse(SuratTugas::isTerlampirUserId(null));
        $this->assertFalse(SuratTugas::isTerlampirUserId(999999));
    }

    public function test_it_syncs_and_orders_lampiran_users_and_handles_legacy_empty_records(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $dummyLampiran = User::factory()->create(['name' => 'Petugas Lampiran']);
        $u1 = User::factory()->create(['name' => 'Andi']);
        $u2 = User::factory()->create(['name' => 'Budi']);
        $u3 = User::factory()->create(['name' => 'Citra']);
        $survey = Survey::create(['name' => 'Susenas 2026']);

        $surat = SuratTugas::create([
            'user_id' => $dummy->id,
            'survey_id' => $survey->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Susenas 2026',
            'tanggal' => '2026-03-01',
            'waktu_mulai' => '2026-03-01',
            'waktu_selesai' => '2026-03-10',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);

        $this->assertCount(0, $surat->lampiranUsers);

        $surat->syncLampiranUsers([$u3->id, $u1->id, $u2->id, $u1->id, $dummy->id, $dummyLampiran->id, 0, -5]);

        $synced = $surat->fresh()->lampiranUsers;

        $this->assertSame(
            [$u3->id, $u1->id, $u2->id],
            $synced->pluck('id')->all()
        );
        $this->assertSame(
            [1, 2, 3],
            $synced->pluck('pivot.urutan')->map(fn ($value) => (int) $value)->all()
        );
        $this->assertTrue($u1->fresh()->lampiranSuratTugas->contains('id', $surat->id));
    }
}
