<?php

namespace App\Filament\Resources\UserProfileResource\Pages;

use Filament\Schemas\Components\Tabs\Tab;
use App\Filament\Resources\UserProfileResource;
use App\Models\UserProfile;
use App\Services\SipetraProfileSyncService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\Models\Role;

class ListUserProfiles extends ListRecords
{
    protected static string $resource = UserProfileResource::class;

    public function getTabs(): array
    {
        $tabs = [
            'semua' => Tab::make('Semua')->badge(UserProfile::count())
        ];

        $roles = Role::whereNotIn('name', ['super_admin', 'Kepala', 'Kasubag'])->get();
        
        foreach ($roles as $role) {
            $count = UserProfile::whereHas('user.roles', fn ($q) => $q->where('name', $role->name))->count();
            $tabs[$role->name] = Tab::make($role->name)
                ->badge($count)
                ->modifyQueryUsing(fn (Builder $query) => $query->whereHas('user.roles', fn ($q) => $q->where('name', $role->name)));
        }

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sync_all_sipetra')
                ->label('Sync Semua dari SIPETRA')
                ->icon('heroicon-o-arrow-path')
                ->color('info')
                ->requiresConfirmation()
                ->modalHeading('Sinkronisasi Semua Profil dari SIPETRA')
                ->modalDescription('Tarik data terbaru (nama, NIP, jabatan, pangkat, kontak, alamat, foto, dan status aktif) dari database SIPETRA ke seluruh profil DINAMIT.')
                ->action(function (): void {
                    $summary = app(SipetraProfileSyncService::class)->syncAllFromDatabase();

                    Notification::make()
                        ->title('Sinkronisasi SIPETRA Selesai')
                        ->body("{$summary['synced']} disinkronkan, {$summary['skipped']} dilewati, {$summary['errors']} error.")
                        ->status($summary['errors'] > 0 ? 'warning' : 'success')
                        ->send();
                }),
            CreateAction::make(),
        ];
    }
}
