<?php

namespace Tests\Feature;

use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\SurveyUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SuratTugasOverlapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    }

    public function test_get_overlap_checks_across_all_surveys_on_user_id(): void
    {
        $mitra = User::factory()->create(['name' => 'Mitra Reguler']);
        $surveyA = Survey::create(['name' => 'Susenas']);
        $surveyB = Survey::create(['name' => 'Sakernas']);

        $st = SuratTugas::create([
            'user_id' => $mitra->id,
            'survey_id' => $surveyA->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Susenas',
            'tanggal' => '2026-05-01',
            'waktu_mulai' => '2026-05-10',
            'waktu_selesai' => '2026-05-15',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);

        // Cross-survey overlap on user_id
        $overlap = SuratTugas::getOverlap($mitra->id, $surveyB->id, '2026-05-12', '2026-05-14');
        $this->assertNotNull($overlap);
        $this->assertSame($st->id, $overlap->id);

        // Non-overlapping dates return null
        $this->assertNull(SuratTugas::getOverlap($mitra->id, $surveyB->id, '2026-05-16', '2026-05-20'));

        // Excluding itself returns null
        $this->assertNull(SuratTugas::getOverlap($mitra->id, $surveyA->id, '2026-05-10', '2026-05-15', $st->id));
    }

    public function test_get_overlap_checks_across_all_surveys_and_lampiran_members(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $dummyLampiran = User::factory()->create(['name' => 'Petugas Lampiran']);
        $mitraA = User::factory()->create(['name' => 'Mitra A']);
        $mitraB = User::factory()->create(['name' => 'Mitra B']);
        $surveyA = Survey::create(['name' => 'Susenas']);
        $surveyB = Survey::create(['name' => 'Sakernas']);

        $stLampiran = SuratTugas::create([
            'user_id' => $dummy->id,
            'survey_id' => $surveyA->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Susenas',
            'tanggal' => '2026-05-01',
            'waktu_mulai' => '2026-05-10',
            'waktu_selesai' => '2026-05-15',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);
        $stLampiran->syncLampiranUsers([$mitraA->id]);

        // Cross-survey overlap against lampiran member
        $overlap = SuratTugas::getOverlap($mitraA->id, $surveyB->id, '2026-05-12', '2026-05-14');
        $this->assertNotNull($overlap);
        $this->assertSame($stLampiran->id, $overlap->id);

        // Editing same ST excludes itself
        $this->assertNull(SuratTugas::getOverlap($mitraA->id, $surveyA->id, '2026-05-10', '2026-05-15', $stLampiran->id));

        // Non-overlapping dates pass
        $this->assertNull(SuratTugas::getOverlap($mitraA->id, $surveyB->id, '2026-05-16', '2026-05-20'));

        // Terlampir/Lampiran dummy users are never considered overlapping
        $this->assertNull(SuratTugas::getOverlap($dummy->id, $surveyB->id, '2026-05-12', '2026-05-14'));
        $this->assertNull(SuratTugas::getOverlap($dummyLampiran->id, $surveyB->id, '2026-05-12', '2026-05-14'));

        // getFirstLampiranOverlap skips dummy users and finds first conflicting member
        $firstOverlap = SuratTugas::getFirstLampiranOverlap(
            [$dummy->id, $dummyLampiran->id, $mitraB->id, $mitraA->id],
            $surveyB->id,
            '2026-05-12',
            '2026-05-14'
        );
        $this->assertNotNull($firstOverlap);
        $this->assertSame($mitraA->id, $firstOverlap['user']->id);
        $this->assertSame($stLampiran->id, $firstOverlap['overlap']->id);

        // validateLampiranOverlaps skips dummy users when no other members overlap
        SuratTugas::validateLampiranOverlaps([$dummy->id, $dummyLampiran->id, $mitraB->id], $surveyB->id, '2026-05-12', '2026-05-14');

        // validateLampiranOverlaps throws ValidationException on lampiran_user_ids
        try {
            SuratTugas::validateLampiranOverlaps([$mitraB->id, $mitraA->id], $surveyB->id, '2026-05-12', '2026-05-14');
            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lampiran_user_ids', $e->errors());
        }
    }

    public function test_lampiran_participant_options_exclude_dummy_and_already_assigned_users(): void
    {
        $dummy = User::factory()->create(['name' => 'Terlampir']);
        $dummyLampiran = User::factory()->create(['name' => 'Lampiran Kegiatan']);
        $mitra1 = User::factory()->create(['name' => 'Mitra 1']);
        $mitra2 = User::factory()->create(['name' => 'Mitra 2']);
        $mitra3 = User::factory()->create(['name' => 'Mitra 3']);
        $survey = Survey::create(['name' => 'Susenas', 'is_multiple' => false]);

        foreach ([$dummy, $dummyLampiran, $mitra1, $mitra2, $mitra3] as $u) {
            SurveyUser::create(['survey_id' => $survey->id, 'user_id' => $u->id]);
        }

        $st = SuratTugas::create([
            'user_id' => $dummy->id,
            'survey_id' => $survey->id,
            'nomor_surat' => 'B-0001/33210/KP.650/2026',
            'nomor_urut' => 1,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Susenas',
            'tanggal' => '2026-05-01',
            'waktu_mulai' => '2026-05-10',
            'waktu_selesai' => '2026-05-15',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);
        $st->syncLampiranUsers([$mitra1->id]);

        SuratTugas::create([
            'user_id' => $mitra3->id,
            'survey_id' => $survey->id,
            'nomor_surat' => 'B-0002/33210/KP.650/2026',
            'nomor_urut' => 2,
            'kode_klasifikasi' => 'KP.650',
            'jabatan' => 'Petugas Lapangan',
            'keperluan' => 'Susenas',
            'tanggal' => '2026-05-01',
            'waktu_mulai' => '2026-05-10',
            'waktu_selesai' => '2026-05-15',
            'signer_name' => 'Kepala',
            'signer_nip' => '123',
            'signer_title' => 'Kepala BPS',
            'signer_city' => 'Demak',
        ]);

        $options = SuratTugasFormFactory::getLampiranParticipantOptions($survey->id);
        $this->assertArrayNotHasKey($dummy->id, $options);
        $this->assertArrayNotHasKey($dummyLampiran->id, $options);
        $this->assertArrayNotHasKey($mitra1->id, $options);
        $this->assertArrayNotHasKey($mitra3->id, $options);
        $this->assertArrayHasKey($mitra2->id, $options);

        // When editing $st itself, $mitra1 remains selectable while $mitra3 (in another ST) stays excluded
        $editOptions = SuratTugasFormFactory::getLampiranParticipantOptions($survey->id, $st->id);
        $this->assertArrayHasKey($mitra1->id, $editOptions);
        $this->assertArrayHasKey($mitra2->id, $editOptions);
        $this->assertArrayNotHasKey($mitra3->id, $editOptions);

        // Regular survey participant options also exclude lampiran members when !is_multiple
        $regularOptions = SuratTugasFormFactory::getSurveyParticipantOptions($survey->id);
        $this->assertArrayHasKey($dummy->id, $regularOptions);
        $this->assertArrayNotHasKey($mitra1->id, $regularOptions);
        $this->assertArrayNotHasKey($mitra3->id, $regularOptions);
        $this->assertArrayHasKey($mitra2->id, $regularOptions);

        // Without surveyId, getLampiranParticipantOptions excludes Terlampir/Lampiran users
        $generalOptions = SuratTugasFormFactory::getLampiranParticipantOptions(null);
        $this->assertArrayNotHasKey($dummy->id, $generalOptions);
        $this->assertArrayNotHasKey($dummyLampiran->id, $generalOptions);
        $this->assertArrayHasKey($mitra1->id, $generalOptions);
        $this->assertArrayHasKey($mitra2->id, $generalOptions);
    }
}
