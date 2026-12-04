<?php

namespace App\Console\Commands;

use App\Services\SipetraProfileSyncService;
use Illuminate\Console\Command;

class SyncProfilesFromSipetra extends Command
{
    protected $signature = 'sipetra:sync-profiles {--user= : Sync only a specific Puslah user ID}';

    protected $description = 'Sinkronkan data profil pegawai & mitra dari database SIPETRA (SSOT) ke DINAMIT';

    public function handle(SipetraProfileSyncService $syncService): int
    {
        $userId = $this->option('user');
        $userIds = filled($userId) ? [(int) $userId] : null;

        $summary = $syncService->syncAllFromDatabase($userIds);

        $this->info("Sinkronisasi SIPETRA selesai: {$summary['synced']} disinkronkan, {$summary['skipped']} dilewati, {$summary['errors']} error.");

        return $summary['errors'] > 0 && $summary['synced'] === 0 ? self::FAILURE : self::SUCCESS;
    }
}
