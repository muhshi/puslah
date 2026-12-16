<?php

use App\Filament\Resources\SuratTugasResource\Pages\ListSuratTugas;
use App\Jobs\GenerateBulkSuratTugasZip;
use App\Models\BulkExportTask;
use App\Models\SuratTugas;
use App\Models\Survey;
use App\Models\User;
use App\Settings\SystemSettings;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    SystemSettings::fake(SystemSettings::defaults());
    Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
    $role = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    foreach (['view_any_surat::tugas', 'view_surat::tugas'] as $perm) {
        Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
    }
    $role->syncPermissions(['view_any_surat::tugas', 'view_surat::tugas']);
});

function createSuratTugasForDispatchTest(User $owner, int $urut = 1): SuratTugas
{
    $survey = Survey::create([
        'name' => 'Survei Dispatch',
        'dasar_surat' => 'DIPA 2026',
        'start_date' => '2026-12-16',
        'end_date' => '2026-12-17',
        'is_active' => true,
    ]);

    return SuratTugas::create([
        'survey_id' => $survey->id,
        'user_id' => $owner->id,
        'nomor_surat' => sprintf('B-%04d/33210/KP.650/2026', $urut),
        'nomor_urut' => $urut,
        'kode_klasifikasi' => 'KP.650',
        'jabatan' => 'Petugas',
        'tanggal' => '2026-12-16',
        'waktu_mulai' => '2026-12-16',
        'waktu_selesai' => '2026-12-17',
        'keperluan' => 'Survei',
        'tempat_tugas' => 'Demak',
        'signer_name' => 'Kepala',
        'signer_nip' => '1975',
        'signer_title' => 'Kepala BPS',
        'signer_city' => 'Demak',
        'status' => 'approved',
    ]);
}

it('creates BulkExportTask, queues job with task id, and dispatches bulk-export-started event for PDF bulk download', function () {
    Queue::fake();

    $admin = User::factory()->create();
    $admin->assignRole('super_admin');
    $this->actingAs($admin);

    $st = createSuratTugasForDispatchTest($admin, 1);

    $component = Livewire::test(ListSuratTugas::class)
        ->selectTableRecords([$st->id])
        ->callAction(TestAction::make('downloadPdfBulk')->table()->bulk());

    $task = BulkExportTask::first();
    expect($task)->not->toBeNull();
    $component->assertDispatched('bulk-export-started', taskId: $task->id);
    expect($task->user_id)->toBe($admin->id);
    expect($task->type)->toBe(BulkExportTask::TYPE_PDF);
    expect($task->status)->toBe(BulkExportTask::STATUS_QUEUED);
    expect($task->total_records)->toBe(1);
    expect($task->processed_records)->toBe(0);
    expect($task->progress_percent)->toBe(0);
    expect($task->record_ids)->toBe([$st->id]);

    Queue::assertPushed(GenerateBulkSuratTugasZip::class, function (GenerateBulkSuratTugasZip $job) use ($task, $admin, $st) {
        $ref = new ReflectionClass($job);
        $exportTaskIdProp = $ref->getProperty('exportTaskId');
        $typeProp = $ref->getProperty('type');
        $userIdProp = $ref->getProperty('userId');
        $recordIdsProp = $ref->getProperty('recordIds');

        return $exportTaskIdProp->getValue($job) === $task->id
            && $typeProp->getValue($job) === BulkExportTask::TYPE_PDF
            && $userIdProp->getValue($job) === $admin->id
            && $recordIdsProp->getValue($job) === [$st->id];
    });
});

it('creates BulkExportTask, queues job with task id, and dispatches bulk-export-started event for Word ZIP bulk download when template exists', function () {
    Queue::fake();

    $relativeTemplatePath = 'templates/test-dispatch-template.docx';
    $fullTemplatePath = storage_path('app/public/' . $relativeTemplatePath);
    File::ensureDirectoryExists(dirname($fullTemplatePath));
    file_put_contents($fullTemplatePath, 'fake-docx');

    try {
        SystemSettings::fake(array_merge(SystemSettings::defaults(), [
            'surat_tugas_template_path' => $relativeTemplatePath,
        ]));

        $admin = User::factory()->create();
        $admin->assignRole('super_admin');
        $this->actingAs($admin);

        $st = createSuratTugasForDispatchTest($admin, 2);

        $component = Livewire::test(ListSuratTugas::class)
            ->selectTableRecords([$st->id])
            ->callAction(TestAction::make('downloadBulk')->table()->bulk());

        $task = BulkExportTask::first();
        expect($task)->not->toBeNull();
        $component->assertDispatched('bulk-export-started', taskId: $task->id);
        expect($task->user_id)->toBe($admin->id);
        expect($task->type)->toBe(BulkExportTask::TYPE_WORD);
        expect($task->status)->toBe(BulkExportTask::STATUS_QUEUED);
        expect($task->total_records)->toBe(1);
        expect($task->record_ids)->toBe([$st->id]);

        Queue::assertPushed(GenerateBulkSuratTugasZip::class, function (GenerateBulkSuratTugasZip $job) use ($task) {
            $ref = new ReflectionClass($job);
            $exportTaskIdProp = $ref->getProperty('exportTaskId');
            $typeProp = $ref->getProperty('type');

            return $exportTaskIdProp->getValue($job) === $task->id
                && $typeProp->getValue($job) === BulkExportTask::TYPE_WORD;
        });
    } finally {
        @unlink($fullTemplatePath);
    }
});

it('does not create BulkExportTask or queue job for Word ZIP bulk download when template is missing', function () {
    Queue::fake();

    SystemSettings::fake(array_merge(SystemSettings::defaults(), [
        'surat_tugas_template_path' => null,
    ]));

    $admin = User::factory()->create();
    $admin->assignRole('super_admin');
    $this->actingAs($admin);

    $st = createSuratTugasForDispatchTest($admin, 3);

    Livewire::test(ListSuratTugas::class)
        ->selectTableRecords([$st->id])
        ->callAction(TestAction::make('downloadBulk')->table()->bulk())
        ->assertNotDispatched('bulk-export-started')
        ->assertNotified('Template belum diupload di Pengaturan Sistem');

    expect(BulkExportTask::count())->toBe(0);
    Queue::assertNothingPushed();
});
