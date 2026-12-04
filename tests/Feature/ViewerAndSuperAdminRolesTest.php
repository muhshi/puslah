<?php

use App\Models\SuratTugas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('configure command assigns super_admin to target pegawai and viewer to admin@gmail.com', function () {
    Permission::firstOrCreate(['name' => 'ViewAny:SuratTugas', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'View:SuratTugas', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'Create:SuratTugas', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'Update:SuratTugas', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'Delete:SuratTugas', 'guard_name' => 'web']);

    $superAdmin = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $pegawai = Role::firstOrCreate(['name' => 'Organik', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);

    $legacyAdmin = User::factory()->create(['email' => 'admin@gmail.com']);
    $legacyAdmin->assignRole($superAdmin);

    $muhshi = User::factory()->create(['email' => 'abdul.muhshi@bps.go.id']);
    $muhshi->assignRole([$superAdmin, $pegawai]);

    $adib = User::factory()->create(['email' => 'muammal.adib@bps.go.id']);
    $adib->assignRole($pegawai);

    $this->artisan('app:configure-viewer-and-super-admins')->assertSuccessful();

    expect($legacyAdmin->fresh()->getRoleNames()->all())->toBe(['viewer'])
        ->and($muhshi->fresh()->hasRole('super_admin'))->toBeTrue()
        ->and($adib->fresh()->hasRole('super_admin'))->toBeTrue();

    $this->actingAs($legacyAdmin->fresh());

    expect(Gate::allows('viewAny', SuratTugas::class))->toBeTrue()
        ->and(Gate::allows('create', SuratTugas::class))->toBeFalse()
        ->and(Gate::allows('deleteAny', SuratTugas::class))->toBeFalse();
});
