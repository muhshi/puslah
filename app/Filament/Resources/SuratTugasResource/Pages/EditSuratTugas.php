<?php

namespace App\Filament\Resources\SuratTugasResource\Pages;

use Filament\Actions\DeleteAction;
use App\Models\SuratTugas;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use App\Services\SppdService;
use App\Settings\SystemSettings;
use App\Filament\Resources\SuratTugasResource;
use App\Filament\Resources\SuratTugasResource\Support\SuratTugasFormFactory;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditSuratTugas extends EditRecord
{
    protected static string $resource = SuratTugasResource::class;

    public $is_sppd = false;
    public $sppdData = [];
    public array $lampiranUserIds = [];

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['lampiran_user_ids'] = $this->record->lampiranUsers()->pluck('users.id')->all();

        $sppd = $this->record->sppd;
        $data['is_sppd'] = $sppd !== null;
        if ($sppd) {
            $data['nomor_sppd'] = $sppd->nomor_sppd;
            $data['nomor_urut_sppd'] = $sppd->nomor_urut_sppd;
            $data['kode_klasifikasi_sppd'] = $sppd->kode_klasifikasi_sppd;
            $data['tingkat_perjalanan_dinas'] = $sppd->tingkat_perjalanan_dinas;
            $data['alat_angkutan'] = $sppd->alat_angkutan;
            $data['mak'] = $sppd->mak;
            $data['ppk_name'] = $sppd->ppk_name;
            $data['ppk_nip'] = $sppd->ppk_nip;
            $data['ppk_title'] = $sppd->ppk_title;
            $data['maksud_perjalanan'] = $sppd->maksud_perjalanan;
            $data['tempat_berangkat'] = $sppd->tempat_berangkat;
            $data['tempat_tujuan'] = $sppd->tempat_tujuan;
        }
        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $abaikanValidasi = $data['abaikan_validasi'] ?? false;
        
        if (!$abaikanValidasi && ($overlap = SuratTugas::getOverlap($data['user_id'], $data['survey_id'] ?? null, $data['waktu_mulai'] ?? null, $data['waktu_selesai'] ?? null, $this->record->id))) {
            $user = User::find($data['user_id']);
            $userName = $user ? $user->name : 'Pegawai ini';
            $overlapMsg = SuratTugas::formatOverlapMessage($userName, $overlap);
            throw ValidationException::withMessages([
                'waktu_mulai' => $overlapMsg,
                'waktu_selesai' => $overlapMsg,
            ]);
        }

        if (!$abaikanValidasi && SuratTugas::isTerlampirUserId($data['user_id'])) {
            SuratTugasFormFactory::validateLampiranOverlapsForForm(
                $data['lampiran_user_ids'] ?? [],
                $data['survey_id'] ?? null,
                $data['waktu_mulai'] ?? null,
                $data['waktu_selesai'] ?? null,
                $this->record->id
            );
        }

        $this->lampiranUserIds = $data['lampiran_user_ids'] ?? [];
        $this->is_sppd = $data['is_sppd'] ?? false;
        $existingSppd = $this->record->sppd;
        $nomorSppd = $data['nomor_sppd'] ?? null;
        $nomorUrutSppd = $data['nomor_urut_sppd'] ?? null;

        if ($this->is_sppd) {
            if ($nomorSppd && $nomorSppd !== $existingSppd?->nomor_sppd) {
                if (preg_match('/^(?:[A-Za-z]+-)?0*(\d+)\//', (string) $nomorSppd, $matches)) {
                    $nomorUrutSppd = (int) $matches[1];
                }
            } elseif ($nomorUrutSppd && (int) $nomorUrutSppd !== (int) $existingSppd?->nomor_urut_sppd) {
                $year = isset($data['tanggal']) ? Carbon::parse($data['tanggal'])->year : now()->year;
                $nomorSppd = SppdService::formatNomorSppd(
                    $nomorUrutSppd,
                    $data['kode_klasifikasi_sppd'] ?? 'KP.650',
                    $year
                );
            }
        }

        $this->sppdData = [
            'nomor_sppd' => $nomorSppd,
            'nomor_urut_sppd' => $nomorUrutSppd,
            'kode_klasifikasi_sppd' => $data['kode_klasifikasi_sppd'] ?? null,
            'tingkat_perjalanan_dinas' => $data['tingkat_perjalanan_dinas'] ?? null,
            'alat_angkutan' => $data['alat_angkutan'] ?? null,
            'mak' => $data['mak'] ?? null,
            'ppk_name' => $data['ppk_name'] ?? null,
            'ppk_nip' => $data['ppk_nip'] ?? null,
            'ppk_title' => $data['ppk_title'] ?? null,
            'maksud_perjalanan' => $data['maksud_perjalanan'] ?? null,
            'tempat_berangkat' => $data['tempat_berangkat'] ?? null,
            'tempat_tujuan' => $data['tempat_tujuan'] ?? null,
        ];
        
        unset($data['lampiran_user_ids'], $data['abaikan_validasi'], $data['is_sppd'], $data['nomor_sppd'], $data['nomor_urut_sppd'], $data['kode_klasifikasi_sppd'], $data['tingkat_perjalanan_dinas'], $data['alat_angkutan'], $data['mak'], $data['ppk_name'], $data['ppk_nip'], $data['ppk_title'], $data['maksud_perjalanan'], $data['tempat_berangkat'], $data['tempat_tujuan']);

        return $data;
    }

    protected function afterSave(): void
    {
        if (SuratTugas::isTerlampirUserId($this->record->user_id)) {
            $this->record->syncLampiranUsers($this->lampiranUserIds);
        } else {
            $this->record->syncLampiranUsers([]);
        }

        if ($this->is_sppd) {
            $settings = app(SystemSettings::class);
            $sppdData = $this->sppdData;
            if (empty($sppdData['ppk_name'])) {
                $sppdData['ppk_name'] = $settings->ppk_name;
                $sppdData['ppk_nip'] = $settings->ppk_nip;
                $sppdData['ppk_title'] = $settings->ppk_title;
            }
            $this->record->sppd()->updateOrCreate([], $sppdData);
        } else {
            $this->record->sppd()->delete();
        }
    }
}
