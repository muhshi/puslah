<?php

namespace Tests\Feature;

use App\Filament\Resources\UserProfileResource\Pages\EditUserProfile;
use App\Filament\Resources\UserProfileResource\Pages\ListUserProfiles;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserProfileResourceTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Mitra', 'guard_name' => 'web']);
        Gate::before(fn () => true);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('super_admin');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($this->admin);
    }

    public function test_list_user_profiles_renders_and_can_sync_all_from_sipetra(): void
    {
        Config::set('database.connections.sipetra', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        DB::purge('sipetra');

        Schema::connection('sipetra')->create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('nip')->nullable();
            $table->string('nip_baru')->nullable();
            $table->string('jabatan')->nullable();
            $table->string('golongan')->nullable();
            $table->string('jenis_kelamin')->nullable();
            $table->string('tempat_lahir')->nullable();
            $table->date('tanggal_lahir')->nullable();
            $table->string('alamat')->nullable();
            $table->string('phone')->nullable();
            $table->string('avatar_url')->nullable();
            $table->boolean('is_active')->default(true);
        });

        DB::connection('sipetra')->table('users')->insert([
            'id' => 501,
            'name' => 'Pegawai Tersinkron',
            'email' => 'sync@bps.go.id',
            'nip' => '340088888',
            'nip_baru' => '199401012019021001',
            'jabatan' => 'Statistisi Ahli Pertama',
            'golongan' => 'III/b',
            'jenis_kelamin' => 'L',
            'is_active' => 1,
        ]);

        $target = User::factory()->create([
            'name' => 'Pegawai Awal',
            'email' => 'sync@bps.go.id',
            'sipetra_id' => 501,
        ]);

        Livewire::test(ListUserProfiles::class)
            ->assertSuccessful()
            ->callAction('sync_all_sipetra');

        $target->refresh()->load('profile');
        $this->assertSame('Pegawai Tersinkron', $target->profile->full_name);
        $this->assertSame('199401012019021001', $target->profile->nip);
        $this->assertSame('340088888', $target->profile->old_nip);
    }

    public function test_edit_user_profile_displays_old_nip_and_direct_sipetra_admin_link(): void
    {
        $pegawai = User::factory()->create([
            'name' => 'Rina Kartika',
            'email' => 'rina@bps.go.id',
            'sipetra_id' => 88,
        ]);
        $pegawai->profile()->update([
            'full_name' => 'Rina Kartika, S.ST',
            'nip' => '199502022018022001',
            'old_nip' => '340077777',
            'employment_status' => 'aktif',
        ]);

        Livewire::test(EditUserProfile::class, ['record' => $pegawai->profile->getRouteKey()])
            ->assertSuccessful()
            ->assertFormSet([
                'full_name' => 'Rina Kartika, S.ST',
                'nip' => '199502022018022001',
                'old_nip' => '340077777',
            ])
            ->assertSee('/admin/users/88/edit');
    }
}
