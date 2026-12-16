<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class BulkExportTask extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_MERGING = 'merging';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const TYPE_PDF = 'pdf';

    public const TYPE_WORD = 'word';

    protected $fillable = [
        'uuid',
        'user_id',
        'type',
        'status',
        'total_records',
        'processed_records',
        'progress_percent',
        'current_stage',
        'file_path',
        'file_name',
        'file_size',
        'error_message',
        'record_ids',
        'is_dismissed',
        'auto_downloaded_at',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'total_records' => 'integer',
        'processed_records' => 'integer',
        'progress_percent' => 'integer',
        'file_size' => 'integer',
        'record_ids' => 'array',
        'is_dismissed' => 'boolean',
        'auto_downloaded_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $task): void {
            if (empty($task->uuid)) {
                $task->uuid = (string) Str::uuid();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, [
            self::STATUS_QUEUED,
            self::STATUS_PROCESSING,
            self::STATUS_MERGING,
        ], true);
    }

    public function isStalled(int $seconds = 10): bool
    {
        if ($this->status !== self::STATUS_QUEUED || $this->created_at === null) {
            return false;
        }

        return $this->created_at->lte(now()->subSeconds($seconds));
    }

    public function getDownloadUrlAttribute(): ?string
    {
        if (
            $this->status !== self::STATUS_COMPLETED
            || empty($this->file_path)
            || empty($this->uuid)
        ) {
            return null;
        }

        return route('bulk-exports.download', $this->uuid);
    }

    public function getFormattedFileSizeAttribute(): ?string
    {
        if ($this->file_size === null) {
            return null;
        }

        $bytes = (int) $this->file_size;

        if ($bytes < 1024) {
            return "{$bytes} B";
        }

        if ($bytes < 1048576) {
            return round($bytes / 1024, 1).' KB';
        }

        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 2).' MB';
        }

        return round($bytes / 1073741824, 2).' GB';
    }
}
