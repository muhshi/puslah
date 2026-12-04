<?php

namespace App\Filament\Resources\UserProfileResource\Pages;

use App\Filament\Resources\UserProfileResource;
use App\Services\SipetraProfileSyncService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditUserProfile extends EditRecord
{
    protected static string $resource = UserProfileResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('sync_from_sipetra')
                ->label('Sync dari SIPETRA')
                ->icon('heroicon-o-arrow-path')
                ->color('success')
                ->action(function (): void {
                    $user = $this->record->user;
                    if (! $user) {
                        return;
                    }

                    $synced = app(SipetraProfileSyncService::class)->syncUserFromDatabase($user);
                    if ($synced) {
                        $this->record->refresh();
                        $this->fillForm();
                        Notification::make()->title('Profil berhasil diperbarui dari SIPETRA')->success()->send();
                    } else {
                        Notification::make()->title('Data tidak ditemukan di SIPETRA atau koneksi tidak tersedia')->warning()->send();
                    }
                }),
            Action::make('edit_in_sipetra')
                ->label('Kelola di SIPETRA (SSOT)')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->color('info')
                ->url(fn (): string => UserProfileResource::getSipetraUserEditUrl($this->record))
                ->openUrlInNewTab(),
            DeleteAction::make(),
        ];
    }
}
