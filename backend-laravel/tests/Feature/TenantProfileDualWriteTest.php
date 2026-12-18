<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\TenantProfileManagement;
use App\Models\LocalInstallationIdentity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Illuminate\View\ViewException;
use RuntimeException;
use Tests\TestCase;

class TenantProfileDualWriteTest extends TestCase
{
    use RefreshDatabase;


    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_letterhead_settings_render_government_header_and_full_profile_contact_data(): void
    {
        $tenant = $this->createTenant();
        $profile = SchoolProfile::create([
            'name' => 'Madrasah Negeri Uji',
            'nsm' => '111122223334',
            'npsn' => '12344322',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Jalan Pendidikan',
            'village' => 'Mekar Sari',
            'district' => 'Sukamaju',
            'city' => 'Kota Contoh',
            'province' => 'Jawa Barat',
            'postal_code' => '12345',
            'phone' => '021123456',
            'email' => 'negeri@example.test',
            'website' => 'https://negeri.example.test',
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);
        $this->createIdentity($tenant);
        $this->actingAs($this->createAdmin($tenant));

        Livewire::test(TenantProfileManagement::class)
            ->set('letterheadInstitution', 'KEMENTERIAN UJI')
            ->set('letterheadUnit', 'KANTOR WILAYAH UJI')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Kel. Mekar Sari')
            ->assertDontSee('Kel./Desa');

        $html = mb_strtoupper(view('reports.pdf.header', ['tenant' => null, 'logoDataUri' => null])->render());
        foreach (['KEMENTERIAN UJI', 'KANTOR WILAYAH UJI', 'MADRASAH NEGERI UJI', 'JALAN PENDIDIKAN', 'KEL. MEKAR SARI', 'KEC. SUKAMAJU', '12345', 'NSM: 111122223334', 'NPSN: 12344322', 'WEBSITE: HTTPS://NEGERI.EXAMPLE.TEST'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        $this->assertStringNotContainsString('KEL./DESA', $html);
        $this->assertStringNotContainsString('WEBSITE :', $html);
        $this->assertStringContainsString('NPSN: 12344322 | NSM: 111122223334 | TELP: 021123456 | EMAIL: NEGERI@EXAMPLE.TEST | WEBSITE: HTTPS://NEGERI.EXAMPLE.TEST', $html);
        $this->assertSame('KEMENTERIAN UJI', $profile->fresh()->letterhead_settings['institution']);
        $this->assertStringContainsString('FONT-SIZE:14PT', $html);
        $this->assertStringContainsString('FONT-SIZE:12.5PT', $html);
        $this->assertStringContainsString('FONT-SIZE:11.5PT', $html);
        $this->assertStringContainsString('COLOR:#000000', $html);
        $this->assertStringContainsString('BORDER-TOP:2.5PX SOLID #000000', $html);
    }

    public function test_letterhead_settings_render_private_foundation_without_ministry_header(): void
    {
        $tenant = $this->createTenant();
        SchoolProfile::create([
            'name' => 'Madrasah Swasta Uji',
            'nsm' => '111122223334',
            'npsn' => '12344322',
            'level' => 'MI',
            'ownership_status' => 'SWASTA',
            'address' => 'Jalan Swasta',
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);
        $this->createIdentity($tenant);
        $this->actingAs($this->createAdmin($tenant));

        Livewire::test(TenantProfileManagement::class)
            ->set('ownershipStatus', 'SWASTA')
            ->set('letterheadFoundation', 'YAYASAN PENDIDIKAN UJI')
            ->set('letterheadSubtitle', 'BADAN PENYELENGGARA')
            ->set('letterheadTitleColor', '#1d4ed8')
            ->set('letterheadColorRule', true)
            ->call('save')
            ->assertHasNoErrors();

        $html = mb_strtoupper(view('reports.pdf.header', ['tenant' => null, 'logoDataUri' => null])->render());
        $this->assertStringContainsString('YAYASAN PENDIDIKAN UJI', $html);
        $this->assertStringContainsString('MADRASAH SWASTA UJI', $html);
        $this->assertStringContainsString('BADAN PENYELENGGARA', $html);
        $this->assertStringNotContainsString('KEMENTERIAN AGAMA REPUBLIK INDONESIA', $html);
        $this->assertStringContainsString('STYLE="COLOR:#1D4ED8"', $html);
        $this->assertStringContainsString('BORDER-TOP:2.5PX SOLID #1D4ED8', $html);
        $this->assertStringContainsString('FONT-SIZE:12PT', $html);
        $this->assertStringContainsString('FONT-SIZE:15.5PT', $html);
        $this->assertStringContainsString('FONT-SIZE:9PT', $html);
        $this->assertSame('#1d4ed8', SchoolProfile::query()->first()->letterhead_settings['title_color']);
        $this->assertTrue(SchoolProfile::query()->first()->letterhead_settings['color_rule']);
    }

    public function test_unchecked_letterhead_hides_all_header_markup_and_keeps_preprinted_space(): void
    {
        $tenant = $this->createTenant();
        SchoolProfile::create([
            'name' => 'MADRASAH TANPA KOP',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji',
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);
        $this->createIdentity($tenant);
        $this->actingAs($this->createAdmin($tenant));

        Livewire::test(TenantProfileManagement::class)
            ->set('showLetterhead', false)
            ->call('save')
            ->assertHasNoErrors();

        $html = mb_strtoupper(view('reports.pdf.header', ['tenant' => null, 'logoDataUri' => null])->render());
        $this->assertStringContainsString('KOP-BLANK', $html);
        $this->assertStringNotContainsString('MADRASAH TANPA KOP', $html);
        $this->assertStringNotContainsString('KEMENTERIAN AGAMA REPUBLIK INDONESIA', $html);
        $this->assertStringNotContainsString('CLASS="KOP-RULE"', $html);
        $this->assertStringNotContainsString('ALT="LOGO MADRASAH"', $html);
    }

    public function test_saving_empty_phone_keeps_additional_info_plain_text_across_repeated_saves(): void
    {
        $tenant = $this->createTenant();
        $profile = SchoolProfile::create([
            'name' => 'Madrasah Uji Informasi Tambahan',
            'nsm' => '111122223334',
            'npsn' => '12344322',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Jalan Pengujian',
            'phone' => '021123456',
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);
        $this->createIdentity($tenant);
        $this->actingAs($this->createAdmin($tenant));

        $component = Livewire::test(TenantProfileManagement::class)
            ->set('phone', '')
            ->set('additionalInfo', 'Catatan informasi tambahan biasa')
            ->set('letterheadInstitution', 'KEMENTERIAN UJI')
            ->set('letterheadUnit', 'MADRASAH IBTIDAIYAH UJI')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Catatan informasi tambahan biasa', $component->get('additionalInfo'));
        $this->assertNull($profile->fresh()->phone);
        $this->assertSame('Catatan informasi tambahan biasa', $profile->fresh()->additional_info);

        $component->call('save')->assertHasNoErrors();

        $this->assertSame('Catatan informasi tambahan biasa', $component->get('additionalInfo'));
        $raw = $profile->fresh()->getRawOriginal('additional_info');
        $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, $payload['__niskala_school_profile']);
        $this->assertSame('Catatan informasi tambahan biasa', $payload['text']);
        $this->assertIsArray($payload['letterhead']);
        $this->assertStringNotContainsString('__niskala_school_profile', $payload['text']);
        $this->assertIsArray(json_decode($raw, true));
        $this->assertSame('KEMENTERIAN UJI', $profile->fresh()->letterhead_settings['institution']);
    }

    public function test_nested_profile_envelope_is_unwrapped_before_persisting_additional_info(): void
    {
        $tenant = $this->createTenant();
        $profile = SchoolProfile::create([
            'name' => 'Madrasah Uji Envelope',
            'nsm' => '111122223334',
            'npsn' => '12344322',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Jalan Pengujian',
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);
        $this->createIdentity($tenant);
        $this->actingAs($this->createAdmin($tenant));

        $nested = json_encode([
            '__niskala_school_profile' => 1,
            'text' => json_encode([
                '__niskala_school_profile' => 1,
                'text' => 'Teks terdalam',
            ], JSON_THROW_ON_ERROR),
        ], JSON_THROW_ON_ERROR);

        $component = Livewire::test(TenantProfileManagement::class)
            ->set('additionalInfo', $nested)
            ->set('letterheadInstitution', 'KEMENTERIAN UJI')
            ->call('save')
            ->assertHasNoErrors()
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('Teks terdalam', $component->get('additionalInfo'));
        $raw = $profile->fresh()->getRawOriginal('additional_info');
        $payload = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Teks terdalam', $payload['text']);
        $this->assertStringNotContainsString('__niskala_school_profile', $payload['text']);
    }

    public function test_admin_profile_update_writes_only_the_local_school_profile(): void
    {
        $tenant = $this->createTenant();
        $profile = SchoolProfile::create([
            'name' => 'Nama lokal sebelum',
            'short_name' => 'MI Lokal',
            'nsm' => '111122223334',
            'npsn' => '12344322',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat lokal sebelum',
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);
        $this->createIdentity($tenant);
        $user = $this->createAdmin($tenant);
        $this->actingAs($user);

        Livewire::test(TenantProfileManagement::class)
            ->set('name', 'Nama lokal sesudah')
            ->set('shortName', 'MI Sesudah')
            ->set('nsm', '111122223335')
            ->set('npsn', '12344323')
            ->set('level', 'MI')
            ->set('ownershipStatus', 'NEGERI')
            ->set('address', 'Alamat lokal sesudah')
            ->set('village', 'Kelurahan Baru')
            ->set('district', 'Kecamatan Baru')
            ->set('city', 'Jakarta Selatan')
            ->set('province', 'DKI Jakarta')
            ->set('postalCode', '12345')
            ->set('phone', '021123456')
            ->set('email', 'admin@example.test')
            ->set('website', 'https://madrasah.example.test')
            ->set('principalName', 'Kepala Madrasah Baru')
            ->set('additionalInfo', 'Profil diperbarui')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('school_profiles', [
            'id' => $profile->id,
            'name' => 'Nama lokal sesudah',
            'short_name' => 'MI Sesudah',
            'nsm' => '111122223335',
            'npsn' => '12344323',
            'address' => 'Alamat lokal sesudah',
            'village' => 'Kelurahan Baru',
            'district' => 'Kecamatan Baru',
            'city' => 'Jakarta Selatan',
            'province' => 'DKI Jakarta',
            'postal_code' => '12345',
            'phone' => '021123456',
            'email' => 'admin@example.test',
            'website' => 'https://madrasah.example.test',
            'principal_name' => 'Kepala Madrasah Baru',
        ]);
        $this->assertSame('Profil diperbarui', $profile->fresh()->additional_info);

        // The legacy Tenant row remains untouched; SchoolProfile is authoritative.
        $this->assertDatabaseHas('tenants', [
            'id' => $tenant->id,
            'name' => 'Nama Madrasah Legacy',
            'nsm' => '111122223333',
            'npsn' => '12344321',
            'address' => 'Alamat Madrasah Legacy',
        ]);
    }

    public function test_profile_validation_errors_are_clear_and_invalid_values_are_not_persisted(): void
    {
        $tenant = $this->createTenant();
        $profile = SchoolProfile::create([
            'name' => 'Profil Validasi Awal',
            'nsm' => '111122223334',
            'npsn' => '12344322',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat validasi awal',
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);
        $this->createIdentity($tenant);
        $this->actingAs($this->createAdmin($tenant));

        Livewire::test(TenantProfileManagement::class)
            ->set('name', '')
            ->set('nsm', '123')
            ->set('npsn', 'ABC')
            ->set('level', 'INVALID')
            ->set('ownershipStatus', 'INVALID')
            ->set('address', '')
            ->set('email', 'bukan-email')
            ->set('website', 'bukan-url')
            ->set('letterheadTitleColor', 'red')
            ->call('save')
            ->assertHasErrors(['name', 'nsm', 'npsn', 'level', 'ownershipStatus', 'address', 'email', 'website', 'letterheadTitleColor'])
            ->assertSee('NSM harus tepat 12 digit.')
            ->assertSee('NPSN harus tepat 8 digit.');

        $this->assertDatabaseHas('school_profiles', [
            'id' => $profile->id,
            'name' => 'Profil Validasi Awal',
            'nsm' => '111122223334',
            'npsn' => '12344322',
            'address' => 'Alamat validasi awal',
        ]);
    }

    public function test_profile_writer_fails_closed_when_local_school_profile_is_missing(): void
    {
        $tenant = $this->createTenant();
        $this->createIdentity($tenant);
        $user = $this->createAdmin($tenant);
        $this->actingAs($user);

        try {
            Livewire::test(TenantProfileManagement::class);
            $this->fail('Expected Livewire mount to fail closed when the local SchoolProfile is missing.');
        } catch (ViewException $exception) {
            $this->assertStringContainsString(
                'Diperlukan tepat satu SchoolProfile lokal aktif; ditemukan 0. Jalankan backfill sebelum mengubah profil.',
                $exception->getMessage()
            );
            $this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            $this->assertSame(
                'Diperlukan tepat satu SchoolProfile lokal aktif; ditemukan 0. Jalankan backfill sebelum mengubah profil.',
                $exception->getPrevious()->getMessage()
            );
        }
    }

    public function test_profile_writer_fails_closed_when_multiple_local_profiles_exist(): void
    {
        $tenant = $this->createTenant();
        SchoolProfile::create([
            'name' => 'Profil pertama',
            'nsm' => '111122223334',
            'npsn' => '12344322',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat pertama',
            'status' => 'ACTIVE',
        ]);
        SchoolProfile::create([
            'name' => 'Profil kedua',
            'nsm' => '111122223335',
            'npsn' => '12344323',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat kedua',
            'status' => 'ACTIVE',
        ]);
        $this->createIdentity($tenant);
        $user = $this->createAdmin($tenant);
        $this->actingAs($user);

        try {
            Livewire::test(TenantProfileManagement::class);
            $this->fail('Expected Livewire mount to fail closed when multiple local SchoolProfiles exist.');
        } catch (ViewException $exception) {
            $this->assertStringContainsString(
                'Diperlukan tepat satu SchoolProfile lokal aktif; ditemukan 2. Jalankan backfill sebelum mengubah profil.',
                $exception->getMessage()
            );
            $this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            $this->assertSame(
                'Diperlukan tepat satu SchoolProfile lokal aktif; ditemukan 2. Jalankan backfill sebelum mengubah profil.',
                $exception->getPrevious()->getMessage()
            );
        }
    }

    private function createTenant(): Tenant
    {
        return Tenant::create([
            'name' => 'Nama Madrasah Legacy',
            'code' => 'MI-PROFILE-LOCAL',
            'nsm' => '111122223333',
            'npsn' => '12344321',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Madrasah Legacy',
            'status' => 'ACTIVE',
        ]);
    }

    private function createIdentity(Tenant $tenant): LocalInstallationIdentity
    {
        return LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'profile-local-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'profile-local.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);
    }

    private function createAdmin(Tenant $tenant): User
    {
        app(TenantContext::class)->setTenantId($tenant->id);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'tenant.manage', 'label' => 'Kelola profil madrasah']);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);

        return $user;
    }
}
