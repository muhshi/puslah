<?php

namespace Tests\Feature;

use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use App\Models\BlockedSuratTugasNumber;
use App\Models\SuratTugas;
use App\Models\User;
use App\Settings\SystemSettings;
use Exception;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugas2027RolloverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        SystemSettings::fake(SystemSettings::defaults());
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    private function createSt(User $user, int $urut, string $tanggal, string $status = 'approved'): SuratTugas
    {
        $year = (int) substr($tanggal, 0, 4);
        $pad = str_pad((string) $urut, 4, '0', STR_PAD_LEFT);

        return SuratTugas::create([
            'user_id' => $user->id,
            'nomor_surat' => "B-{$pad}/33210/KP.650/{$year}",
            'nomor_urut' => $urut,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Statistisi',
            'keperluan' => 'Tugas',
            'tanggal' => $tanggal,
            'status' => $status,
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala',
            'signer_city' => 'Demak',
        ]);
    }

    public function test_next_nomor_urut_resets_to_1_in_2027_and_keeps_2026_accessible(): void
    {
        $user = User::factory()->create();
        $st2026 = $this->createSt($user, 950, '2026-12-30');

        $this->assertSame(1, SuratTugas::getNextNomorUrut(2027));
        $this->assertSame(951, SuratTugas::getNextNomorUrut(2026));

        $st2027 = $this->createSt($user, 1, '2027-01-02');
        $this->assertSame(2, SuratTugas::getNextNomorUrut(2027));
        $this->assertNotNull(SuratTugas::find($st2026->id));
        $this->assertNotNull(SuratTugas::find($st2027->id));
    }

    public function test_order_by_year_and_number_places_2027_0001_above_2026_0950(): void
    {
        $user = User::factory()->create();
        $st2026 = $this->createSt($user, 950, '2026-12-30');
        $st2027First = $this->createSt($user, 1, '2027-01-02');
        $st2027Second = $this->createSt($user, 2, '2027-01-02');

        $orderedIds = SuratTugas::query()
            ->orderByYearAndNumber('desc')
            ->pluck('id')
            ->all();

        $this->assertSame([$st2027Second->id, $st2027First->id, $st2026->id], $orderedIds);
    }

    public function test_blocked_number_from_2026_rejects_2027_tanggal_to_prevent_sequence_corruption(): void
    {
        $user = User::factory()->create();
        $blocked = BlockedSuratTugasNumber::create([
            'nomor_urut' => 850,
            'year' => 2026,
            'keterangan' => 'Sisa 2026',
            'blocked_by' => $user->id,
        ]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Tahun tanggal surat');

        SuratTugasFormFactory::createSuratTugasFromBlocked($blocked, [
            'user_id' => $user->id,
            'jabatan' => 'Statistisi',
            'keperluan' => 'Tes',
            'tanggal' => '2027-01-02',
            'waktu_mulai' => '2027-01-02',
            'waktu_selesai' => '2027-01-02',
        ]);
    }
}
