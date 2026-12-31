<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use App\Models\BlockedSuratTugasNumber;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Activitylog\LogOptions;

class SuratTugas extends Model
{
    use HasFactory, LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    protected $table = 'surat_tugas';

    protected $fillable = [
        'user_id',
        'survey_id',
        'nomor_surat',
        'nomor_urut',
        'kode_klasifikasi',
        'jabatan',
        'keperluan',
        'tempat_tugas',
        'tanggal',
        'waktu_mulai',
        'waktu_selesai',
        'signer_name',
        'signer_nip',
        'signer_title',
        'signer_city',
        'signer_signature_path',
        'hash',
        'status',
        'overlap_reason',
        'created_by',
    ];

    public const LONG_DURATION_THRESHOLD_DAYS = 30;

    /** @var array<int, string> */
    public const OVERLAP_BYPASS_ROLES = ['super_admin', 'Kepala', 'Kasubag', 'Ketua Tim'];

    protected $casts = [
        'tanggal' => 'date',
        'waktu_mulai' => 'datetime',
        'waktu_selesai' => 'datetime',
    ];

    /**
     * Alias accessor agar pemanggilan nomor_surat_tugas tetap kompatibel.
     */
    public function getNomorSuratTugasAttribute(): ?string
    {
        return $this->nomor_surat;
    }

    public function sppd(): HasOne
    {
        return $this->hasOne(Sppd::class);
    }

    public function laporanPerjalananDinas(): HasMany
    {
        return $this->hasMany(LaporanPerjalananDinas::class);
    }

    public function dailyActivities(): HasMany
    {
        return $this->hasMany(DailyActivity::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function survey(): BelongsTo
    {
        return $this->belongsTo(Survey::class);
    }

    /**
     * Get the user who created this surat tugas.
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Anggota petugas yang terlampir pada surat tugas ini (urut sesuai urutan).
     */
    public function lampiranUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'surat_tugas_lampiran')
            ->withPivot('urutan')
            ->withTimestamps()
            ->orderBy('surat_tugas_lampiran.urutan')
            ->orderBy('surat_tugas_lampiran.id');
    }

    /**
     * Check whether a User represents a placeholder "Terlampir" / "Lampiran" account.
     */
    public static function isTerlampirUser(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $name = (string) ($user->name ?? '');

        return stripos($name, 'terlampir') !== false || stripos($name, 'lampiran') !== false;
    }

    /**
     * Check whether a user ID refers to a placeholder "Terlampir" / "Lampiran" account.
     */
    public static function isTerlampirUserId(mixed $userId): bool
    {
        if (blank($userId) || ! is_scalar($userId)) {
            return false;
        }

        return self::isTerlampirUser(User::find($userId));
    }

    /**
     * Check whether any ID in the given list belongs to a "Terlampir" / "Lampiran" placeholder user.
     *
     * @param  array<int, mixed>  $userIds
     */
    public static function containsTerlampirUserId(array $userIds): bool
    {
        $cleanIds = collect($userIds)
            ->filter(fn (mixed $id): bool => is_scalar($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($cleanIds->isEmpty()) {
            return false;
        }

        return User::query()
            ->whereIn('id', $cleanIds->all())
            ->get(['id', 'name'])
            ->contains(fn (User $user): bool => self::isTerlampirUser($user));
    }

    /**
     * Resolve display jabatan label for a lampiran member row based on role.
     */
    public static function resolveLampiranMemberJabatan(User $member): string
    {
        $roles = $member->relationLoaded('roles')
            ? $member->roles->pluck('name')
            : $member->roles()->pluck('name');

        if ($roles->contains('Organik')) {
            return 'Pegawai Organik';
        }

        if ($roles->contains('Mitra')) {
            return 'Mitra Statistik';
        }

        return $member->profile?->jabatan ?: '-';
    }

    /**
     * Sync attached lampiran members while preserving order and excluding placeholder users.
     *
     * @param  array<int, mixed>  $userIds
     */
    public function syncLampiranUsers(array $userIds): void
    {
        $cleanIds = collect($userIds)
            ->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($cleanIds->isEmpty()) {
            $this->lampiranUsers()->sync([]);

            return;
        }

        $terlampirIds = User::query()
            ->whereIn('id', $cleanIds->all())
            ->get(['id', 'name'])
            ->filter(fn (User $user): bool => self::isTerlampirUser($user))
            ->pluck('id')
            ->all();

        $syncPayload = $cleanIds
            ->reject(fn (int $id): bool => in_array($id, $terlampirIds, true))
            ->values()
            ->mapWithKeys(fn (int $id, int $index): array => [
                $id => ['urutan' => $index + 1],
            ])
            ->all();

        $this->lampiranUsers()->sync($syncPayload);
    }

    /**
     * Scope records to a specific calendar year using an index-friendly date range.
     */
    public function scopeForYear(\Illuminate\Database\Eloquent\Builder $query, int $year): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereBetween('tanggal', ["{$year}-01-01", "{$year}-12-31"]);
    }

    /**
     * Order Surat Tugas chronologically by year and then sequence number.
     */
    public function scopeOrderByYearAndNumber(\Illuminate\Database\Eloquent\Builder $query, string $direction = 'desc'): \Illuminate\Database\Eloquent\Builder
    {
        $dir = strtolower($direction) === 'asc' ? 'asc' : 'desc';
        $driver = $query->getConnection()->getDriverName();
        $yearExpr = $driver === 'sqlite' ? "CAST(strftime('%Y', tanggal) AS INTEGER)" : 'YEAR(tanggal)';

        return $query->orderByRaw("{$yearExpr} {$dir}")->orderBy('nomor_urut', $dir);
    }

    /**
     * Get skipped/unused nomor_urut for a given year (excludes blocked numbers)
     */
    public static function getSkippedNumbers(int $year): array
    {
        $usedNumbers = self::forYear($year)
            ->pluck('nomor_urut')
            ->filter()
            ->sort()
            ->values()
            ->toArray();

        if (empty($usedNumbers)) {
            return [];
        }

        // Get blocked numbers for this year
        $blockedNumbers = BlockedSuratTugasNumber::getBlockedNumbers($year);

        // All occupied numbers = used + blocked
        $occupiedNumbers = array_unique(array_merge($usedNumbers, $blockedNumbers));
        sort($occupiedNumbers);

        $maxUsed = max($usedNumbers);
        $allNumbers = range(1, $maxUsed);

        // Skipped = numbers not in used AND not in blocked (truly missing)
        return array_values(array_diff($allNumbers, $occupiedNumbers));
    }

    /**
     * Format skipped numbers as readable string (e.g., "5, 8-10, 23")
     */
    public static function formatSkippedNumbers(array $numbers): string
    {
        if (empty($numbers)) {
            return '';
        }

        $ranges = [];
        $start = $numbers[0];
        $end = $numbers[0];

        for ($i = 1; $i < count($numbers); $i++) {
            if ($numbers[$i] == $end + 1) {
                $end = $numbers[$i];
            } else {
                $ranges[] = $start == $end ? (string) $start : "{$start}-{$end}";
                $start = $numbers[$i];
                $end = $numbers[$i];
            }
        }
        $ranges[] = $start == $end ? (string) $start : "{$start}-{$end}";

        return implode(', ', $ranges);
    }

    /**
     * Get next available nomor_urut for a given year (skips blocked numbers)
     */
    public static function getNextNomorUrut(int $year): int
    {
        $maxUsed = self::forYear($year)->max('nomor_urut') ?? 0;
        $maxBlocked = BlockedSuratTugasNumber::where('year', $year)->max('nomor_urut') ?? 0;
        $next = max($maxUsed, $maxBlocked) + 1;

        return $next;
    }

    /**
     * Get next available nomor_urut_sppd for a given year.
     * SPPD has a separate numbering sequence from Surat Tugas.
     */
    public static function getNextNomorUrutSppd(int $year): int
    {
        // Query directly via Sppd model or joined, but it's cleaner to query Sppd table
        $maxUsed = Sppd::whereHas('suratTugas', function ($q) use ($year) {
            $q->forYear($year);
        })->max('nomor_urut_sppd') ?? 0;

        return $maxUsed + 1;
    }


    /**
     * Get all occupied nomor_urut (used + blocked) for a given year, as a flipped array for fast lookup
     */
    public static function getOccupiedNumbers(int $year): array
    {
        $usedNumbers = self::forYear($year)
            ->pluck('nomor_urut')
            ->toArray();

        $blockedNumbers = BlockedSuratTugasNumber::getBlockedNumbers($year);

        $all = array_unique(array_merge($usedNumbers, $blockedNumbers));

        return array_flip($all);
    }

    /**
     * Get skipped numbers grouped by Month name.
     * Logic: A missing number belongs to the month of the *previous* existing number.
     * If missing at start, defaults to January.
     */
    public static function getSkippedNumbersByMonth(int $year): array
    {
        // Get all existing (nomor_urut, month) pairs for the year
        // We select tanggal to know the month
        $existing = self::forYear($year)
            ->select('nomor_urut', 'tanggal')
            ->orderBy('nomor_urut')
            ->get();

        if ($existing->isEmpty()) {
            return [];
        }

        $maxUrut = $existing->last()->nomor_urut;
        $existingMap = $existing->pluck('tanggal', 'nomor_urut'); // [urut => '2023-01-30', ...]

        // Get blocked numbers
        $blockedNumbersFlatten = BlockedSuratTugasNumber::getBlockedNumbers($year);
        $blockedMap = array_flip($blockedNumbersFlatten);

        $missingByMonth = [];
        $currentMonthName = 'Januari'; // Default start

        for ($i = 1; $i <= $maxUrut; $i++) {
            if (isset($existingMap[$i])) {
                // Number exists, update current reference month
                $date = Carbon::parse($existingMap[$i])->locale('id');
                $currentMonthName = $date->translatedFormat('F');
            } elseif (!isset($blockedMap[$i])) {
                // Number missing and not blocked, assign to current reference month
                $missingByMonth[$currentMonthName][] = $i;
            }
        }

        // Format the arrays to be readable ranges
        foreach ($missingByMonth as $month => $numbers) {
            $missingByMonth[$month] = self::formatSkippedNumbers($numbers);
        }

        return self::sortMonthsChronologically($missingByMonth);
    }

    /**
     * Sort month-keyed array in chronological Indonesian month order.
     */
    public static function sortMonthsChronologically(array $byMonth): array
    {
        $monthOrder = [
            'Januari' => 1, 'Februari' => 2, 'Maret' => 3, 'April' => 4,
            'Mei' => 5, 'Juni' => 6, 'Juli' => 7, 'Agustus' => 8,
            'September' => 9, 'Oktober' => 10, 'November' => 11, 'Desember' => 12,
        ];

        uksort($byMonth, fn ($a, $b) => ($monthOrder[$a] ?? 99) <=> ($monthOrder[$b] ?? 99));

        return $byMonth;
    }

    /**
     * Get overlapping Surat Tugas instance across all activities if exists.
     * Checks both direct assignment (`user_id`) and lampiran membership (`lampiranUsers`).
     * Optionally exclude a specific surat_tugas_id (useful for updates).
     */
    public static function getOverlap(int $userId, ?int $surveyId, mixed $waktuMulai, mixed $waktuSelesai, ?int $excludeId = null): ?self
    {
        if (! $waktuMulai || ! $waktuSelesai) {
            return null;
        }

        if (self::isTerlampirUser(User::find($userId))) {
            return null;
        }

        $query = self::with('survey')
            ->where(function ($query) use ($userId) {
                $query->where('user_id', $userId)
                    ->orWhereHas('lampiranUsers', fn ($lq) => $lq->where('users.id', $userId));
            });

        return self::applyOverlapRangeFilter($query, $waktuMulai, $waktuSelesai, $excludeId)->first();
    }

    /**
     * Find the first lampiran member who has an overlapping Surat Tugas.
     *
     * @param  array<int, mixed>  $userIds
     * @return array{user: User, overlap: SuratTugas}|null
     */
    public static function getFirstLampiranOverlap(
        array $userIds,
        ?int $surveyId,
        mixed $waktuMulai,
        mixed $waktuSelesai,
        ?int $excludeId = null
    ): ?array {
        if (! $waktuMulai || ! $waktuSelesai) {
            return null;
        }

        $cleanIds = collect($userIds)
            ->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($cleanIds->isEmpty()) {
            return null;
        }

        $users = User::whereIn('id', $cleanIds->all())->get()->keyBy('id');
        $eligibleIds = $cleanIds
            ->filter(function (int $id) use ($users): bool {
                $user = $users->get($id);

                return $user !== null && ! self::isTerlampirUser($user);
            })
            ->values();

        if ($eligibleIds->isEmpty()) {
            return null;
        }

        $eligibleIdList = $eligibleIds->all();
        $query = self::with([
            'survey',
            'lampiranUsers' => fn ($lq) => $lq->select('users.id'),
        ])->where(function ($q) use ($eligibleIdList) {
            $q->whereIn('user_id', $eligibleIdList)
                ->orWhereHas('lampiranUsers', fn ($lq) => $lq->whereIn('users.id', $eligibleIdList));
        });

        $overlaps = self::applyOverlapRangeFilter($query, $waktuMulai, $waktuSelesai, $excludeId)->get();

        foreach ($eligibleIds as $userId) {
            $overlap = $overlaps->first(fn (self $st): bool => (int) $st->user_id === $userId
                || $st->lampiranUsers->contains('id', $userId));

            if ($overlap) {
                return [
                    'user' => $users->get($userId),
                    'overlap' => $overlap,
                ];
            }
        }

        return null;
    }

    /**
     * Validate that no lampiran members overlap with existing Surat Tugas.
     *
     * @param  array<int, mixed>  $userIds
     *
     * @throws ValidationException
     */
    public static function validateLampiranOverlaps(
        array $userIds,
        ?int $surveyId,
        mixed $waktuMulai,
        mixed $waktuSelesai,
        ?int $excludeId = null
    ): void {
        $conflict = self::getFirstLampiranOverlap($userIds, $surveyId, $waktuMulai, $waktuSelesai, $excludeId);

        if ($conflict) {
            throw ValidationException::withMessages([
                'lampiran_user_ids' => self::formatOverlapMessage($conflict['user']->name, $conflict['overlap']),
            ]);
        }
    }

    private static function applyOverlapRangeFilter($query, mixed $waktuMulai, mixed $waktuSelesai, ?int $excludeId = null)
    {
        $mulai = Carbon::parse($waktuMulai)->startOfDay();
        $selesai = Carbon::parse($waktuSelesai)->endOfDay();

        return $query
            ->when($excludeId, function ($q) use ($excludeId) {
                $q->where('id', '!=', $excludeId);
            })
            ->where(function ($q) use ($mulai, $selesai) {
                // Overlap condition: start <= new_end AND end >= new_start
                $q->where('waktu_mulai', '<=', $selesai)
                    ->where('waktu_selesai', '>=', $mulai);
            });
    }

    /**
     * Check if a given date range overlaps with existing surat tugas for a user in a specific survey.
     * Optionally exclude a specific surat_tugas_id (useful for updates).
     */
    public static function hasOverlap(int $userId, ?int $surveyId, $waktuMulai, $waktuSelesai, ?int $excludeId = null): bool
    {
        return self::getOverlap($userId, $surveyId, $waktuMulai, $waktuSelesai, $excludeId) !== null;
    }

    /**
     * Check whether a user is allowed to bypass blocking date overlaps (with a mandatory reason).
     */
    public static function canBypassOverlap(?User $user): bool
    {
        return $user?->hasAnyRole(self::OVERLAP_BYPASS_ROLES) ?? false;
    }

    /**
     * Check whether the inclusive date span meets or exceeds the long-duration threshold (>= 30 days).
     */
    public static function isDurationLong(mixed $waktuMulai, mixed $waktuSelesai): bool
    {
        if (! $waktuMulai || ! $waktuSelesai) {
            return false;
        }

        $start = Carbon::parse($waktuMulai)->startOfDay();
        $end = Carbon::parse($waktuSelesai)->startOfDay();
        $days = (int) $start->diffInDays($end, true) + 1;

        return $days >= self::LONG_DURATION_THRESHOLD_DAYS;
    }

    public function isLongDuration(): bool
    {
        return self::isDurationLong($this->waktu_mulai, $this->waktu_selesai);
    }

    public function getDurationDays(): int
    {
        if (! $this->waktu_mulai || ! $this->waktu_selesai) {
            return 0;
        }

        $start = Carbon::parse($this->waktu_mulai)->startOfDay();
        $end = Carbon::parse($this->waktu_selesai)->startOfDay();

        return (int) $start->diffInDays($end, true) + 1;
    }

    /**
     * Collect all currently overlapping Surat Tugas for this record with exact intersection date ranges.
     *
     * @return array<int, array{
     *     surat_tugas: self,
     *     nomor_surat: string,
     *     survey_name: string,
     *     status: string,
     *     periode: string,
     *     duration_days: int,
     *     overlap_periode: string,
     *     overlap_days: int,
     *     is_long_duration: bool,
     *     clashing_users: array<int, string>
     * }>
     */
    public function getOverlapDetails(): array
    {
        if (! $this->waktu_mulai || ! $this->waktu_selesai) {
            return [];
        }

        $this->loadMissing(['user', 'lampiranUsers']);

        $targetUsers = collect();
        if (self::isTerlampirUser($this->user)) {
            $targetUsers = $this->lampiranUsers
                ->reject(fn (User $u): bool => self::isTerlampirUser($u))
                ->mapWithKeys(fn (User $u): array => [(int) $u->id => (string) $u->name]);
        } elseif ($this->user_id && $this->user) {
            $targetUsers = collect([(int) $this->user_id => (string) $this->user->name]);
        }

        if ($targetUsers->isEmpty()) {
            return [];
        }

        $targetIds = $targetUsers->keys()->all();

        $query = self::with([
            'survey',
            'user:id,name',
            'lampiranUsers' => fn ($lq) => $lq->select('users.id', 'users.name'),
        ])->where(function ($q) use ($targetIds) {
            $q->whereIn('user_id', $targetIds)
                ->orWhereHas('lampiranUsers', fn ($lq) => $lq->whereIn('users.id', $targetIds));
        });

        $candidates = self::applyOverlapRangeFilter($query, $this->waktu_mulai, $this->waktu_selesai, $this->id)
            ->orderBy('waktu_mulai')
            ->get();

        $myStart = Carbon::parse($this->waktu_mulai)->startOfDay();
        $myEnd = Carbon::parse($this->waktu_selesai)->startOfDay();

        return $candidates->map(function (self $other) use ($myStart, $myEnd, $targetUsers): array {
            $otherStart = Carbon::parse($other->waktu_mulai)->startOfDay();
            $otherEnd = Carbon::parse($other->waktu_selesai)->startOfDay();

            $overlapStart = $myStart->greaterThan($otherStart) ? $myStart : $otherStart;
            $overlapEnd = $myEnd->lessThan($otherEnd) ? $myEnd : $otherEnd;
            $overlapDays = $overlapStart->lte($overlapEnd)
                ? (int) $overlapStart->diffInDays($overlapEnd, true) + 1
                : 0;

            $clashingNames = $targetUsers
                ->filter(fn (string $name, int $id): bool => (int) $other->user_id === $id
                    || $other->lampiranUsers->contains('id', $id))
                ->values()
                ->all();

            return [
                'surat_tugas' => $other,
                'nomor_surat' => (string) ($other->nomor_surat ?: "#{$other->id}"),
                'survey_name' => (string) ($other->survey?->name ?? $other->keperluan ?? 'Kegiatan'),
                'status' => (string) ($other->status ?? 'pending'),
                'periode' => \App\Services\SuratTugasPdfService::formatPeriodeTugas($other->waktu_mulai, $other->waktu_selesai),
                'duration_days' => $other->getDurationDays(),
                'overlap_periode' => $overlapDays > 0
                    ? \App\Services\SuratTugasPdfService::formatPeriodeTugas($overlapStart, $overlapEnd)
                    : '-',
                'overlap_days' => $overlapDays,
                'is_long_duration' => $other->isLongDuration(),
                'clashing_users' => $clashingNames,
            ];
        })->values()->all();
    }

    /**
     * Classify overlapping Surat Tugas into blocking (both < 30 days) vs soft (either >= 30 days).
     *
     * @return array{blocking: ?self, soft: ?self}
     */
    public static function classifyOverlap(
        int $userId,
        ?int $surveyId,
        mixed $waktuMulai,
        mixed $waktuSelesai,
        ?int $excludeId = null
    ): array {
        if (! $waktuMulai || ! $waktuSelesai) {
            return ['blocking' => null, 'soft' => null];
        }

        if (self::isTerlampirUser(User::find($userId))) {
            return ['blocking' => null, 'soft' => null];
        }

        $query = self::with('survey')
            ->where(function ($query) use ($userId) {
                $query->where('user_id', $userId)
                    ->orWhereHas('lampiranUsers', fn ($lq) => $lq->where('users.id', $userId));
            });

        $overlaps = self::applyOverlapRangeFilter($query, $waktuMulai, $waktuSelesai, $excludeId)->get();
        if ($overlaps->isEmpty()) {
            return ['blocking' => null, 'soft' => null];
        }

        $incomingIsLong = self::isDurationLong($waktuMulai, $waktuSelesai);
        $blocking = null;
        $soft = null;

        foreach ($overlaps as $candidate) {
            if ($incomingIsLong || $candidate->isLongDuration()) {
                $soft ??= $candidate;
            } else {
                $blocking ??= $candidate;
            }
        }

        return ['blocking' => $blocking, 'soft' => $soft];
    }

    /**
     * Classify overlapping Surat Tugas across lampiran members.
     *
     * @param  array<int, mixed>  $userIds
     * @return array{blocking: ?array{user: User, overlap: self}, soft: ?array{user: User, overlap: self}}
     */
    public static function classifyLampiranOverlap(
        array $userIds,
        ?int $surveyId,
        mixed $waktuMulai,
        mixed $waktuSelesai,
        ?int $excludeId = null
    ): array {
        if (! $waktuMulai || ! $waktuSelesai) {
            return ['blocking' => null, 'soft' => null];
        }

        $cleanIds = collect($userIds)
            ->filter(fn (mixed $id): bool => is_numeric($id) && (int) $id > 0)
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values();

        if ($cleanIds->isEmpty()) {
            return ['blocking' => null, 'soft' => null];
        }

        $users = User::whereIn('id', $cleanIds->all())->get()->keyBy('id');
        $eligibleIds = $cleanIds
            ->filter(function (int $id) use ($users): bool {
                $user = $users->get($id);

                return $user !== null && ! self::isTerlampirUser($user);
            })
            ->values();

        if ($eligibleIds->isEmpty()) {
            return ['blocking' => null, 'soft' => null];
        }

        $eligibleIdList = $eligibleIds->all();
        $query = self::with([
            'survey',
            'lampiranUsers' => fn ($lq) => $lq->select('users.id'),
        ])->where(function ($q) use ($eligibleIdList) {
            $q->whereIn('user_id', $eligibleIdList)
                ->orWhereHas('lampiranUsers', fn ($lq) => $lq->whereIn('users.id', $eligibleIdList));
        });

        $overlaps = self::applyOverlapRangeFilter($query, $waktuMulai, $waktuSelesai, $excludeId)->get();
        if ($overlaps->isEmpty()) {
            return ['blocking' => null, 'soft' => null];
        }

        $incomingIsLong = self::isDurationLong($waktuMulai, $waktuSelesai);
        $blocking = null;
        $soft = null;

        foreach ($eligibleIds as $userId) {
            $userOverlaps = $overlaps->filter(fn (self $st): bool => (int) $st->user_id === $userId
                || $st->lampiranUsers->contains('id', $userId));

            foreach ($userOverlaps as $candidate) {
                $match = ['user' => $users->get($userId), 'overlap' => $candidate];
                if ($incomingIsLong || $candidate->isLongDuration()) {
                    $soft ??= $match;
                } else {
                    $blocking ??= $match;
                }
            }
        }

        return ['blocking' => $blocking, 'soft' => $soft];
    }

    /**
     * Format an automatic audit trail note when a soft (>= 30-day) overlap occurs.
     */
    public static function formatSoftOverlapNote(self $overlap): string
    {
        $surveyName = $overlap->survey?->name ?? $overlap->keperluan ?? 'Kegiatan';
        $nomor = $overlap->nomor_surat ?: "#{$overlap->id}";
        $tglMulai = $overlap->waktu_mulai ? Carbon::parse($overlap->waktu_mulai)->translatedFormat('d M Y') : '-';
        $tglSelesai = $overlap->waktu_selesai ? Carbon::parse($overlap->waktu_selesai)->translatedFormat('d M Y') : '-';

        return 'Beririsan otomatis (periode panjang >= '.self::LONG_DURATION_THRESHOLD_DAYS." hari) dengan {$nomor} - {$surveyName} ({$tglMulai} s/d {$tglSelesai})";
    }

    /**
     * Helper to format a clear overlap error message showing clashing survey and date range.
     */
    public static function formatOverlapMessage(string $userName, self $overlap): string
    {
        $jenis = $overlap->survey?->is_pelatihan ? 'pelatihan' : 'survei';
        $surveyName = $overlap->survey?->name ?? 'Kegiatan';
        $tglMulai = $overlap->waktu_mulai ? Carbon::parse($overlap->waktu_mulai)->translatedFormat('d F Y') : '-';
        $tglSelesai = $overlap->waktu_selesai ? Carbon::parse($overlap->waktu_selesai)->translatedFormat('d F Y') : '-';
        $rentang = ($tglMulai === $tglSelesai) ? $tglMulai : "{$tglMulai} s/d {$tglSelesai}";
        $nomor = $overlap->nomor_surat ? " ({$overlap->nomor_surat})" : '';

        return "Pegawai {$userName} sudah memiliki Surat Tugas{$nomor} untuk {$jenis} '{$surveyName}' di rentang tanggal {$rentang}.";
    }
}

