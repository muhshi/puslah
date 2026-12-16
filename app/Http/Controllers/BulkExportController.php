<?php

namespace App\Http\Controllers;

use App\Models\BulkExportTask;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BulkExportController extends Controller
{
    /**
     * Download a completed bulk export file if the authenticated user owns it or is a super_admin.
     */
    public function download(BulkExportTask $bulkExport): BinaryFileResponse
    {
        $user = auth()->user();

        if (auth()->id() !== (int) $bulkExport->user_id && ! $user?->hasRole('super_admin')) {
            abort(403);
        }

        if (
            $bulkExport->status !== BulkExportTask::STATUS_COMPLETED
            || ! $bulkExport->file_path
            || ! Storage::disk('public')->exists($bulkExport->file_path)
        ) {
            abort(404);
        }

        return response()->download(
            Storage::disk('public')->path($bulkExport->file_path),
            $bulkExport->file_name ?? basename($bulkExport->file_path),
            ['Cache-Control' => 'no-store, no-cache, must-revalidate']
        );
    }
}
