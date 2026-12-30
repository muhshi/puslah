<?php

use App\Livewire\Presensi;
use App\Models\Certificate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/login', function () {
    return redirect('admin/login');
})->name('login');

Route::get('/admin/profile-me', function () {
    $sipetraUrl = rtrim(config('services.sipetra.base_url', 'https://bpsdemak.com'), '/') . '/account';
    return redirect()->away($sipetraUrl);
})->middleware(['auth']);

Route::get('/auth/sipetra/redirect', [\App\Http\Controllers\Auth\SsoController::class, 'redirect'])->name('sipetra.login');
Route::get('/auth/sipetra/callback', [\App\Http\Controllers\Auth\SsoController::class, 'callback']);

Route::group(['middleware' => 'auth'], function () {
    Route::get('presensi', Presensi::class)->name('presensi');
});

Route::get('/certificates/{certificate}/preview', [\App\Http\Controllers\CertificateController::class, 'preview'])
    ->name('certificates.preview')
    ->middleware(['auth']);

Route::get('/certificates/{certificate}/download', [\App\Http\Controllers\CertificateController::class, 'download'])
    ->name('certificates.download')
    ->middleware(['auth']);

// Route::get('/certificates/{certificate}/download', function (Certificate $certificate) {
//     $user = Auth::user();
//     if (!($user->roles[0]->name == 'super_admin' || $certificate->user_id === $user->id)) {
//         abort(403);
//     }

//     abort_if(!Storage::exists($certificate->file_path), 404);
//     return response()->file(storage_path('app/' . $certificate->file_path));
// })->name('certificates.download')->middleware(['auth']);


Route::get('/verify', function () {
    $no = request('no');
    $cert = Certificate::with(['user.profile', 'survey', 'template'])->where('certificate_no', $no)->first();
    if (!$cert || $cert->revoked) {
        return view('certificates.verify', ['ok' => false, 'no' => $no]);
    }
    return view('certificates.verify', ['ok' => true, 'cert' => $cert]);
})->name('certificates.verify');

Route::get('/surat-tugas/verify/{hash}', function ($hash) {
    $surat = \App\Models\SuratTugas::with(['user.profile', 'survey', 'lampiranUsers.profile', 'lampiranUsers.roles'])->where('hash', $hash)->first();
    if (!$surat) {
        return view('surat-tugas.verify', ['ok' => false]);
    }
    return view('surat-tugas.verify', ['ok' => true, 'surat' => $surat]);
})->name('surat-tugas.verify');

// Stream PDF inline for verified surat tugas
Route::get('/surat-tugas/verify/{hash}/pdf', function ($hash) {
    $surat = \App\Models\SuratTugas::with('user.profile', 'survey')->where('hash', $hash)->firstOrFail();
    $pdf = app(\App\Services\SuratTugasPdfService::class)->renderPdf($surat);

    return $pdf->stream('Surat_Tugas_' . str_replace(['/', '\\'], '_', $surat->nomor_surat) . '.pdf');
})->name('surat-tugas.verify.pdf');

// Preview route for authorized users only
Route::get('/surat-tugas/preview/{id?}', function ($id = null) {
    $user = Auth::user();
    $isPrivileged = $user?->hasAnyRole(['super_admin', 'Kasubag', 'Kepala', 'Operator', 'Ketua Tim', 'viewer']) ?? false;

    $query = \App\Models\SuratTugas::with(['user.profile', 'survey', 'lampiranUsers.profile', 'lampiranUsers.roles']);

    if ($id) {
        $surat = $query->findOrFail($id);
    } else {
        abort_unless($isPrivileged, 403);
        $surat = $query->latest()->first();
        if (! $surat) {
            return 'No Surat Tugas found. Create one first.';
        }
    }

    $isOwner = (int) $surat->user_id === (int) $user?->id
        || $surat->lampiranUsers->contains('id', $user?->id);

    abort_unless($isPrivileged || $isOwner, 403);

    $viewData = app(\App\Services\SuratTugasPdfService::class)->buildViewData($surat, true);

    return view('surat-tugas.pdf_table_layout', $viewData);
})->middleware(['auth'])->name('surat-tugas.preview');

Route::get('/templates/download/employee', function () {
    return \Maatwebsite\Excel\Facades\Excel::download(new \App\Exports\EmployeeTemplateExport, 'employee_import_template.xlsx');
})->name('download.employee.template');

Route::middleware(['auth'])->group(function () {
    Route::get('/download/file', [\App\Http\Controllers\FileDownloadController::class, 'downloadStorageFile'])->name('storage.download-file');
    Route::get('/storage/download-file', [\App\Http\Controllers\FileDownloadController::class, 'downloadStorageFile']);
    Route::get('/laporan-perjalanan-dinas/{record}/download-photos', [\App\Http\Controllers\FileDownloadController::class, 'downloadLpdPhotosZip'])->name('lpd.download-photos-zip');
    Route::get('/laporan-lembur/{record}/download-photos', [\App\Http\Controllers\FileDownloadController::class, 'downloadLemburPhotosZip'])->name('laporan-lembur.download-photos-zip');
    Route::get('/bulk-exports/{bulkExport:uuid}/download', [\App\Http\Controllers\BulkExportController::class, 'download'])->name('bulk-exports.download');

    // Manajemen Wadah KIPAPP dari Modal
    Route::post('/bukti-dukung/wadah', [\App\Http\Controllers\SharedWorkReportController::class, 'store'])->name('shared-work-report.store');
    Route::post('/bukti-dukung/wadah/{id}/update', [\App\Http\Controllers\SharedWorkReportController::class, 'update'])->name('shared-work-report.update');
    Route::post('/bukti-dukung/wadah/{id}/delete', [\App\Http\Controllers\SharedWorkReportController::class, 'destroy'])->name('shared-work-report.destroy');
    Route::post('/bukti-dukung/wadah/{id}/ai-summary', [\App\Http\Controllers\SharedWorkReportController::class, 'generateAiSummary'])->name('shared-work-report.ai-summary');
});

// Berkas Publik Bukti Dukung Multi-Hari (Akses Pemeriksa E-Kinerja Tanpa Login)
Route::get('/bukti-dukung/share/{uuid}', [\App\Http\Controllers\SharedWorkReportController::class, 'show'])->name('shared-work-report.show');
Route::get('/bukti-dukung/share/{uuid}/download', [\App\Http\Controllers\SharedWorkReportController::class, 'downloadDocx'])->name('shared-work-report.download');
Route::get('/bukti-dukung/share/{uuid}/pdf', [\App\Http\Controllers\SharedWorkReportController::class, 'downloadPdf'])->name('shared-work-report.download-pdf');


