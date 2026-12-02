<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class SharedWorkReport extends Model
{
    use HasFactory;

    protected $table = 'shared_work_reports';

    protected $fillable = [
        'uuid',
        'user_id',
        'title',
        'tag_slug',
        'description',
        'period_start',
        'period_end',
        'activity_ids',
        'surat_tugas_id',
        'is_active',
        'view_count',
    ];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'activity_ids' => 'array',
        'is_active' => 'boolean',
        'view_count' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
            if (!empty($model->tag_slug)) {
                $model->tag_slug = Str::slug(ltrim($model->tag_slug, '#'));
            }
            if ($model->activity_ids === null) {
                $model->activity_ids = [];
            }
        });

        static::updating(function ($model) {
            if (!empty($model->tag_slug)) {
                $model->tag_slug = Str::slug(ltrim($model->tag_slug, '#'));
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function suratTugas(): BelongsTo
    {
        return $this->belongsTo(SuratTugas::class, 'surat_tugas_id');
    }

    public function dailyActivities(): BelongsToMany
    {
        return $this->belongsToMany(DailyActivity::class, 'daily_activity_shared_work_report');
    }

    /**
     * Query dasar kegiatan yang masuk ke wadah ini (pivot, FK langsung, explicit ID, atau rentang periode).
     */
    public function activitiesQuery(): Builder
    {
        $explicitIds = is_array($this->activity_ids) ? $this->activity_ids : [];

        return DailyActivity::query()->where(function ($q) use ($explicitIds) {
            $q->whereHas('sharedWorkReports', fn ($sq) => $sq->where('shared_work_reports.id', $this->id))
                ->orWhere('shared_work_report_id', $this->id);

            if (! empty($explicitIds)) {
                $q->orWhereIn('id', $explicitIds);
            }

            if ($this->period_start && $this->period_end) {
                $q->orWhere(function ($sub) {
                    $sub->where('user_id', $this->user_id)
                        ->whereBetween('activity_date', [$this->period_start, $this->period_end]);
                });
            }
        });
    }

    /**
     * Hitung total kegiatan secara instan & efisien via SQL count tanpa memuat attachment/relasi.
     */
    public function getActivitiesCountAttribute(): int
    {
        return $this->activitiesQuery()->count();
    }

    /**
     * Ambil daftar tanggal unik (Carbon) secara kronologis untuk kegiatan di wadah ini.
     *
     * @return Collection<int, Carbon>
     */
    public function getActivityDates(): Collection
    {
        return $this->activitiesQuery()
            ->whereNotNull('activity_date')
            ->orderBy('activity_date', 'asc')
            ->pluck('activity_date')
            ->map(fn ($date) => Carbon::parse($date)->locale('id')->startOfDay())
            ->unique(fn (Carbon $date) => $date->toDateString())
            ->values();
    }

    /**
     * Ambil koleksi model DailyActivity yang dibundel, terurut kronologis tanggal kegiatan.
     * Menggabungkan kegiatan yang ditautkan via pivot table, langsung, activity_ids, maupun rentang tanggal.
     */
    public function getActivities(): Collection
    {
        return $this->activitiesQuery()
            ->with(['attachments', 'suratTugas'])
            ->orderBy('activity_date', 'asc')
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * Dapatkan URL publik resmi laporan bukti dukung.
     */
    public function getPublicUrlAttribute(): string
    {
        return route('shared-work-report.show', ['uuid' => $this->uuid]);
    }

    /**
     * Dapatkan URL unduh dokumen Word resmi.
     */
    public function getDownloadWordUrlAttribute(): string
    {
        return route('shared-work-report.download', ['uuid' => $this->uuid]);
    }
}
