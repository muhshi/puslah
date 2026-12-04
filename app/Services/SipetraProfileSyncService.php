<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserProfile;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class SipetraProfileSyncService
{
    /**
     * Synchronize User and UserProfile from a SIPETRA OAuth /api/user payload.
     *
     * @param  array<string, mixed>  $rawData
     */
    public function syncFromOAuthPayload(User $user, array $rawData, ?string $avatarUrl = null): UserProfile
    {
        $employee = is_array($rawData['employee'] ?? null) ? $rawData['employee'] : [];

        $resolvedAvatar = $avatarUrl
            ?? $rawData['avatar']
            ?? $rawData['avatar_url']
            ?? $rawData['photo']
            ?? $rawData['photo_url']
            ?? $rawData['foto']
            ?? $rawData['profile_photo_url']
            ?? $rawData['avatar_path']
            ?? null;

        return $this->applyNormalizedData($user, [
            'sipetra_id' => $rawData['id'] ?? $user->sipetra_id,
            'name' => $rawData['name'] ?? $user->name,
            'nip_baru' => $rawData['nip_baru'] ?? null,
            'nip' => $rawData['nip'] ?? null,
            'jabatan' => $employee['jabatan'] ?? ($rawData['jabatan'] ?? null),
            'golongan' => $employee['golongan'] ?? ($rawData['golongan'] ?? null),
            'phone' => $rawData['phone_number'] ?? ($rawData['phone'] ?? null),
            'address' => $rawData['address'] ?? ($rawData['alamat'] ?? null),
            'gender' => $rawData['jenis_kelamin'] ?? ($rawData['gender'] ?? null),
            'birth_place' => $rawData['tempat_lahir'] ?? null,
            'birth_date' => $rawData['tanggal_lahir'] ?? null,
            'is_active' => $rawData['is_active'] ?? null,
            'avatar' => $resolvedAvatar,
        ]);
    }

    /**
     * Synchronize a Puslah User and UserProfile from a db_sipetra.users row.
     */
    public function syncFromSipetraRow(User $user, object $sipetraRow): UserProfile
    {
        return $this->applyNormalizedData($user, [
            'sipetra_id' => $sipetraRow->id ?? $user->sipetra_id,
            'name' => $sipetraRow->name ?? $user->name,
            'nip_baru' => $sipetraRow->nip_baru ?? null,
            'nip' => $sipetraRow->nip ?? null,
            'jabatan' => $sipetraRow->jabatan ?? null,
            'golongan' => $sipetraRow->golongan ?? null,
            'phone' => $sipetraRow->phone ?? null,
            'address' => $sipetraRow->alamat ?? null,
            'gender' => $sipetraRow->jenis_kelamin ?? null,
            'birth_place' => $sipetraRow->tempat_lahir ?? null,
            'birth_date' => $sipetraRow->tanggal_lahir ?? null,
            'is_active' => $sipetraRow->is_active ?? null,
            'avatar' => $sipetraRow->avatar_url ?? null,
        ]);
    }

    /**
     * Synchronize a single Puslah user directly from db_sipetra.users.
     */
    public function syncUserFromDatabase(User $user): ?UserProfile
    {
        try {
            $query = DB::connection('sipetra')->table('users');

            if ($user->sipetra_id) {
                $row = $query->where('id', $user->sipetra_id)->first();
            } elseif ($user->email) {
                $row = $query->whereRaw('LOWER(email) = ?', [strtolower($user->email)])->first();
            } else {
                return null;
            }

            if (! $row) {
                return null;
            }

            return $this->syncFromSipetraRow($user, $row);
        } catch (\Throwable $e) {
            Log::warning('SipetraProfileSyncService::syncUserFromDatabase failed: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Batch synchronize Puslah users from db_sipetra.users.
     *
     * @param  array<int, int>|null  $userIds
     * @return array{synced: int, skipped: int, errors: int}
     */
    public function syncAllFromDatabase(?array $userIds = null): array
    {
        $usersQuery = User::with('profile');
        if (! empty($userIds)) {
            $usersQuery->whereIn('id', $userIds);
        }

        /** @var Collection<int, User> $users */
        $users = $usersQuery->get();

        if ($users->isEmpty()) {
            return ['synced' => 0, 'skipped' => 0, 'errors' => 0];
        }

        $sipetraIds = $users->pluck('sipetra_id')->filter()->unique()->values()->all();
        $emails = $users->pluck('email')->filter()->map(fn ($e) => strtolower((string) $e))->unique()->values()->all();

        if (empty($sipetraIds) && empty($emails)) {
            return ['synced' => 0, 'skipped' => $users->count(), 'errors' => 0];
        }

        try {
            $rows = DB::connection('sipetra')
                ->table('users')
                ->select([
                    'id', 'name', 'email', 'nip', 'nip_baru', 'jabatan', 'golongan',
                    'jenis_kelamin', 'tempat_lahir', 'tanggal_lahir', 'alamat',
                    'phone', 'avatar_url', 'is_active',
                ])
                ->where(function ($query) use ($sipetraIds, $emails) {
                    if (! empty($sipetraIds)) {
                        $query->whereIn('id', $sipetraIds);
                    }
                    if (! empty($emails)) {
                        $query->orWhereIn(DB::raw('LOWER(email)'), $emails);
                    }
                })
                ->get();
        } catch (\Throwable $e) {
            Log::warning('SipetraProfileSyncService::syncAllFromDatabase failed: '.$e->getMessage());

            return ['synced' => 0, 'skipped' => 0, 'errors' => $users->count()];
        }

        $byId = $rows->keyBy('id');
        $byEmail = $rows->keyBy(fn ($r) => strtolower((string) ($r->email ?? '')));

        $synced = 0;
        $skipped = 0;

        foreach ($users as $user) {
            $match = null;
            if ($user->sipetra_id && $byId->has($user->sipetra_id)) {
                $match = $byId->get($user->sipetra_id);
            } elseif ($user->email) {
                $match = $byEmail->get(strtolower((string) $user->email));
            }

            if (! $match) {
                $skipped++;

                continue;
            }

            $this->syncFromSipetraRow($user, $match);
            $synced++;
        }

        return ['synced' => $synced, 'skipped' => $skipped, 'errors' => 0];
    }

    /**
     * Normalize SIPETRA gender ('LK'/'PR'/'L'/'P') into 1-char UserProfile gender ('L'/'P').
     */
    public function normalizeGender(?string $gender): ?string
    {
        if ($gender === null) {
            return null;
        }

        return match (strtoupper(trim($gender))) {
            'L', 'LK', 'LAKI-LAKI' => 'L',
            'P', 'PR', 'PEREMPUAN' => 'P',
            default => null,
        };
    }

    /**
     * Apply normalized SSOT attributes to User and UserProfile.
     *
     * @param  array<string, mixed>  $data
     */
    protected function applyNormalizedData(User $user, array $data): UserProfile
    {
        $userUpdates = [];
        if (! empty($data['sipetra_id']) && (int) $user->sipetra_id !== (int) $data['sipetra_id']) {
            $userUpdates['sipetra_id'] = (int) $data['sipetra_id'];
        }
        if (! empty($data['name']) && $user->name !== $data['name']) {
            $userUpdates['name'] = (string) $data['name'];
        }
        if (! empty($userUpdates)) {
            $user->update($userUpdates);
        }

        $profile = $user->profile()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'employment_status' => 'aktif',
                'full_name' => $user->name,
            ]
        );

        $nipBaru = filled($data['nip_baru'] ?? null) ? trim((string) $data['nip_baru']) : null;
        $nipLama = filled($data['nip'] ?? null) ? trim((string) $data['nip']) : null;

        $profileUpdates = [
            'full_name' => filled($data['name'] ?? null) ? trim((string) $data['name']) : $profile->full_name,
        ];

        // Prefer 18-digit nip_baru as primary NIP in DINAMIT; keep 9-digit nip in old_nip
        if ($nipBaru !== null) {
            $profileUpdates['nip'] = $nipBaru;
            if ($nipLama !== null && $nipLama !== $nipBaru) {
                $profileUpdates['old_nip'] = $nipLama;
            }
        } elseif ($nipLama !== null && empty($profile->nip)) {
            $profileUpdates['nip'] = $nipLama;
        }

        $optionalMap = [
            'jabatan' => $data['jabatan'] ?? null,
            'pangkat_golongan' => $data['golongan'] ?? null,
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
            'birth_place' => $data['birth_place'] ?? null,
            'birth_date' => $data['birth_date'] ?? null,
        ];

        foreach ($optionalMap as $column => $value) {
            if (filled($value)) {
                $profileUpdates[$column] = is_string($value) ? trim($value) : $value;
            }
        }

        $normalizedGender = $this->normalizeGender(isset($data['gender']) ? (string) $data['gender'] : null);
        if ($normalizedGender !== null) {
            $profileUpdates['gender'] = $normalizedGender;
        }

        if (isset($data['is_active']) && $data['is_active'] !== null) {
            $profileUpdates['employment_status'] = ((bool) $data['is_active']) ? 'aktif' : 'nonaktif';
        }

        $avatarPath = $this->resolveAvatarPath($user, $profile, $data['avatar'] ?? null);
        if ($avatarPath !== null) {
            $profileUpdates['avatar_path'] = $avatarPath;
        }

        $profile->update($profileUpdates);

        return $profile->fresh();
    }

    protected function resolveAvatarPath(User $user, UserProfile $profile, mixed $rawAvatar): ?string
    {
        if (! is_string($rawAvatar) || trim($rawAvatar) === '') {
            return null;
        }

        $rawAvatar = trim($rawAvatar);
        $fullAvatarUrl = $rawAvatar;

        if (! str_starts_with($rawAvatar, 'http://') && ! str_starts_with($rawAvatar, 'https://')) {
            $sipetraBase = rtrim((string) config('services.sipetra.base_url', 'https://bpsdemak.com'), '/');
            $cleanPath = ltrim($rawAvatar, '/');
            if (! str_starts_with($cleanPath, 'storage/')) {
                $cleanPath = 'storage/'.$cleanPath;
            }
            $fullAvatarUrl = $sipetraBase.'/'.$cleanPath;
        }

        try {
            $avatarResponse = Http::timeout(10)->get($fullAvatarUrl);
            if ($avatarResponse->successful()) {
                $contentType = (string) $avatarResponse->header('Content-Type');
                $ext = match (true) {
                    str_contains($contentType, 'png') => 'png',
                    str_contains($contentType, 'webp') => 'webp',
                    default => 'jpg',
                };

                if (! empty($profile->avatar_path) && ! str_starts_with($profile->avatar_path, 'http')) {
                    Storage::disk('public')->delete($profile->avatar_path);
                }

                $filename = 'avatars/sipetra_'.$user->id.'_'.time().'.'.$ext;
                Storage::disk('public')->put($filename, $avatarResponse->body());

                return $filename;
            }

            return $fullAvatarUrl;
        } catch (Exception $e) {
            Log::warning('Gagal mengunduh avatar SIPETRA: '.$e->getMessage());

            return $fullAvatarUrl;
        }
    }
}
