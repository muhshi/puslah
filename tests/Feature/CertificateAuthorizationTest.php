<?php

namespace Tests\Feature;

use App\Models\Certificate;
use App\Models\CertificateTemplate;
use App\Models\Survey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CertificateAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    private function createCertificateFor(User $owner, string $no, string $templateCode): Certificate
    {
        $survey = Survey::create(['name' => 'Survei Uji', 'is_active' => true]);
        $template = CertificateTemplate::create([
            'name' => 'Default',
            'code' => $templateCode,
            'active' => true,
            'paper' => 'a4',
            'orientation' => 'landscape',
        ]);

        $cert = Certificate::create([
            'user_id' => $owner->id,
            'survey_id' => $survey->id,
            'certificate_no' => $no,
            'issued_at' => now(),
            'file_path' => 'certificates/test.pdf',
            'hash' => hash('sha256', $no),
        ]);
        $cert->forceFill(['certificate_template_id' => $template->id])->saveQuietly();

        return $cert;
    }

    public function test_user_without_roles_gets_403_instead_of_crash_on_others_certificate(): void
    {
        $owner = User::factory()->create();
        $noRoleUser = User::factory()->create();
        $noRoleUser->syncRoles([]);

        $cert = $this->createCertificateFor($owner, 'BPS-DMK/0001/2026', 'TPL-001');

        $this->actingAs($noRoleUser)
            ->get(route('certificates.preview', $cert))
            ->assertForbidden();

        $this->actingAs($noRoleUser)
            ->get(route('certificates.download', $cert))
            ->assertForbidden();
    }

    public function test_super_admin_with_multiple_roles_can_preview_certificate(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create();
        $admin->syncRoles(['Organik', 'super_admin']);

        $cert = $this->createCertificateFor($owner, 'BPS-DMK/0002/2026', 'TPL-002');

        $this->actingAs($admin)
            ->get(route('certificates.preview', $cert))
            ->assertOk();
    }

    public function test_certificate_owner_without_roles_can_preview_own_certificate(): void
    {
        $owner = User::factory()->create();
        $owner->syncRoles([]);

        $cert = $this->createCertificateFor($owner, 'BPS-DMK/0003/2026', 'TPL-003');

        $this->actingAs($owner)
            ->get(route('certificates.preview', $cert))
            ->assertOk();
    }
}
