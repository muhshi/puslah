<?php

namespace App\Http\Controllers;

use App\Models\LaporanLembur;
use App\Models\LaporanPerjalananDinas;
use App\Services\LemburExportService;
use App\Services\LpdExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class FileDownloadController extends Controller
{
    /** @var array<int, string> */
    private const ALLOWED_PUBLIC_PREFIXES = [
        'laporan-foto/',
        'lembur_photos/',
    ];

    /**
     * Download whitelisted public storage file with strict containment checks.
     */
    public function downloadStorageFile(Request $request): BinaryFileResponse
    {
        $disk = (string) $request->query('disk', 'public');
        if ($disk !== 'public') {
            abort(403, 'Akses disk tidak diizinkan.');
        }

        $rawPath = (string) $request->query('path', '');
        $name = $request->query('name');

        if ($rawPath === '' || str_contains($rawPath, "\0")) {
            abort(400, 'Path file tidak valid.');
        }

        // Normalize and decode repeatedly until stable to defeat double-encoding
        $decoded = $rawPath;
        for ($i = 0; $i < 3; $i++) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }

        $cleanPath = str_replace('\\', '/', $decoded);
        $cleanPath = ltrim($cleanPath, '/');

        if (str_starts_with($cleanPath, 'storage/')) {
            $cleanPath = substr($cleanPath, 8);
        }
        if (str_starts_with($cleanPath, 'public/')) {
            $cleanPath = substr($cleanPath, 7);
        }
        $cleanPath = ltrim($cleanPath, '/');

        if ($cleanPath === '' || str_contains($cleanPath, '..') || str_contains($cleanPath, "\0")) {
            abort(400, 'Path file tidak valid.');
        }

        $allowed = false;
        foreach (self::ALLOWED_PUBLIC_PREFIXES as $prefix) {
            if (str_starts_with($cleanPath, $prefix)) {
                $allowed = true;
                break;
            }
        }

        if (! $allowed) {
            abort(403, 'Direktori file tidak diizinkan.');
        }

        $storage = Storage::disk('public');
        if (! $storage->exists($cleanPath)) {
            abort(404, 'File tidak ditemukan di server.');
        }

        $baseRoot = realpath($storage->path(''));
        $fullPath = realpath($storage->path($cleanPath));

        if (! $baseRoot || ! $fullPath || ! str_starts_with($fullPath, $baseRoot . DIRECTORY_SEPARATOR)) {
            abort(403, 'Akses file ditolak.');
        }

        $filename = $name ? basename((string) $name) : basename($cleanPath);

        return response()->download($fullPath, $filename);
    }

    /**
     * Download all photos for a Laporan Perjalanan Dinas as ZIP.
     */
    public function downloadLpdPhotosZip(LaporanPerjalananDinas $record, LpdExportService $service): BinaryFileResponse
    {
        $user = auth()->user();
        $isPrivileged = $user?->hasAnyRole(['super_admin', 'Kasubag', 'Kepala', 'Operator', 'Ketua Tim', 'viewer']) ?? false;
        $record->loadMissing('suratTugas');
        $isOwner = $record->suratTugas && (int) $record->suratTugas->user_id === (int) $user?->id;

        if (! $isPrivileged && ! $isOwner) {
            abort(403, 'Anda tidak memiliki akses ke foto laporan perjalanan dinas ini.');
        }

        $response = $service->downloadPhotosZip($record);
        if (! $response) {
            abort(404, 'Tidak ada foto yang dapat didownload.');
        }

        return $response;
    }

    /**
     * Download all photos for a Laporan Lembur as ZIP.
     */
    public function downloadLemburPhotosZip(LaporanLembur $record, LemburExportService $service): BinaryFileResponse
    {
        $user = auth()->user();
        $isPrivileged = $user?->hasAnyRole(['super_admin', 'Kasubag', 'Kepala']) ?? false;
        $isOwner = (int) $record->user_id === (int) $user?->id;

        if (! $isPrivileged && ! $isOwner) {
            abort(403, 'Anda tidak memiliki akses ke foto laporan lembur ini.');
        }

        $response = $service->downloadPhotosZip($record);
        if (! $response) {
            abort(404, 'Tidak ada foto yang dapat didownload.');
        }

        return $response;
    }
}
