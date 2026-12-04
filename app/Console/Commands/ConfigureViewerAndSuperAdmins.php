<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class ConfigureViewerAndSuperAdmins extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:configure-viewer-and-super-admins';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Konfigurasi role viewer untuk admin@gmail.com dan super_admin untuk admin pegawai';

    /**
     * Daftar email pegawai yang dipromosikan menjadi super_admin.
     *
     * @var array<int, string>
     */
    private const SUPER_ADMIN_EMAILS = [
        'abdul.muhshi@bps.go.id',
        'muammal.adib@bps.go.id',
    ];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $superAdminRole = Role::firstOrCreate([
            'name' => 'super_admin',
            'guard_name' => 'web',
        ]);

        $viewerRole = Role::firstOrCreate([
            'name' => 'viewer',
            'guard_name' => 'web',
        ]);

        $viewPermissions = Permission::query()
            ->where('guard_name', 'web')
            ->pluck('name')
            ->filter(fn (string $name): bool => str_starts_with($name, 'View:')
                || str_starts_with($name, 'ViewAny:')
                || str_starts_with($name, 'view_'))
            ->values();

        $viewerRole->syncPermissions($viewPermissions);

        foreach (self::SUPER_ADMIN_EMAILS as $email) {
            $user = User::where('email', $email)->first();

            if (! $user) {
                $this->warn("User {$email} tidak ditemukan, dilewati.");

                continue;
            }

            if (! $user->hasRole($superAdminRole)) {
                $user->assignRole($superAdminRole);
            }

            $this->info("User {$email} ditetapkan memiliki role super_admin.");
        }

        $legacyAdmin = User::where('email', 'admin@gmail.com')->first();

        if ($legacyAdmin) {
            $legacyAdmin->syncRoles([$viewerRole]);
            $this->info('User admin@gmail.com diturunkan menjadi role viewer (read-only).');
        } else {
            $this->line('User admin@gmail.com tidak ditemukan.');
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        return self::SUCCESS;
    }
}
