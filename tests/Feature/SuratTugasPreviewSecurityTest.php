<?php

namespace Tests\Feature;

use App\Models\SuratTugas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasPreviewSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    private function makeSuratTugas(User $owner): SuratTugas
    {
        return SuratTugas::create([
            'user_id' => $owner->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Statistisi',
            'keperluan' => 'Pengawasan',
            'tanggal' => '2026-12-30',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala',
            'signer_city' => 'Demak',
        ]);
    }

    public function test_guest_cannot_access_surat_tugas_preview(): void
    {
        $owner = User::factory()->create();
        $st = $this->makeSuratTugas($owner);

        $this->get(route('surat-tugas.preview', ['id' => $st->id]))
            ->assertRedirect(route('login'));
    }

    public function test_unrelated_user_cannot_preview_others_surat_tugas(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $other->assignRole('Mitra');
        $st = $this->makeSuratTugas($owner);

        $this->actingAs($other)
            ->get(route('surat-tugas.preview', ['id' => $st->id]))
            ->assertForbidden();
    }

    public function test_owner_and_super_admin_can_preview_surat_tugas(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $st = $this->makeSuratTugas($owner);

        $this->actingAs($owner)
            ->get(route('surat-tugas.preview', ['id' => $st->id]))
            ->assertOk();

        $this->actingAs($admin)
            ->get(route('surat-tugas.preview', ['id' => $st->id]))
            ->assertOk();
    }
}
