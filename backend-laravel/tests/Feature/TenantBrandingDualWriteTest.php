<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\TenantBrandingAssetsManagement;
use App\Models\LocalInstallationIdentity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantBrandingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class TenantBrandingDualWriteTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_updates_tenant_and_local_school_profile_in_one_action(): void
    {
        $tenant = $this->prepareAdmin();
        SchoolProfile::create([
            'name' => $tenant->name,
            'nsm' => $tenant->nsm,
            'npsn' => $tenant->npsn,
            'level' => $tenant->level,
            'ownership_status' => $tenant->ownership_status,
            'address' => $tenant->address,
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);

        $newPath = 'tenants/' . $tenant->id . '/branding/app-logo-new.png';
        $branding = Mockery::mock(TenantBrandingService::class)->makePartial();
        $branding->shouldReceive('storeUpload')
            ->once()
            ->withArgs(fn ($file, $tenantId, $kind): bool => $tenantId === $tenant->id && $kind === 'app-logo')
            ->andReturn($newPath);
        $this->app->instance(TenantBrandingService::class, $branding);

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
            true
        );
        $this->assertNotFalse($png);

        Livewire::test(TenantBrandingAssetsManagement::class)
            ->set('appLogoUpload', UploadedFile::fake()->createWithContent('logo.png', $png))
            ->call('save')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'logo_path' => $newPath]);
        $this->assertDatabaseHas('school_profiles', [
            'migration_source_id' => $tenant->id,
            'logo_path' => $newPath,
        ]);
    }

    public function test_remove_app_logo_clears_both_profile_records_and_deletes_unreferenced_file(): void
    {
        $tenant = $this->prepareAdmin();
        $relativePath = 'tenants/' . $tenant->id . '/branding/remove-logo.png';
        $tenant->forceFill(['logo_path' => $relativePath])->save();

        SchoolProfile::create([
            'name' => $tenant->name,
            'logo_path' => $relativePath,
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);

        $absolutePath = storage_path('app/public/' . $relativePath);
        File::ensureDirectoryExists(dirname($absolutePath));
        File::put($absolutePath, 'managed branding file');

        app(TenantBrandingAssetsManagement::class)->removeAppLogo();

        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'logo_path' => null]);
        $this->assertDatabaseHas('school_profiles', [
            'migration_source_id' => $tenant->id,
            'logo_path' => null,
        ]);
        $this->assertFileDoesNotExist($absolutePath);
    }

    public function test_branding_write_fails_closed_for_soft_deleted_school_profile(): void
    {
        $tenant = $this->prepareAdmin();
        $relativePath = 'tenants/' . $tenant->id . '/branding/retained-logo.png';
        $tenant->forceFill(['logo_path' => $relativePath])->save();

        $profile = SchoolProfile::create([
            'name' => $tenant->name,
            'logo_path' => $relativePath,
            'status' => 'ACTIVE',
            'migration_source_id' => $tenant->id,
        ]);
        $profile->delete();

        try {
            app(TenantBrandingAssetsManagement::class)->removeAppLogo();
            $this->fail('Branding write must stop when the local SchoolProfile is soft-deleted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('soft-deleted', $exception->getMessage());
        }

        $this->assertDatabaseHas('tenants', ['id' => $tenant->id, 'logo_path' => $relativePath]);
        $this->assertSoftDeleted('school_profiles', ['id' => $profile->id]);
    }


    public function test_uploaded_logo_removes_edge_white_background_and_keeps_png_alpha(): void
    {
        $tenant = $this->prepareAdmin();
        $source = imagecreatetruecolor(9, 9);
        $white = imagecolorallocate($source, 255, 255, 255);
        $red = imagecolorallocate($source, 180, 20, 30);
        imagefill($source, 0, 0, $white);
        imagefilledrectangle($source, 3, 3, 5, 5, $red);
        $temporary = tempnam(sys_get_temp_dir(), 'school-logo-');
        imagepng($source, $temporary);
        imagedestroy($source);
        $contents = file_get_contents($temporary);
        @unlink($temporary);
        $this->assertNotFalse($contents);

        Livewire::test(TenantBrandingAssetsManagement::class)
            ->set('appLogoUpload', UploadedFile::fake()->createWithContent('logo.png', $contents))
            ->call('save')
            ->assertHasNoErrors();

        $path = (string) Tenant::query()->whereKey($tenant->id)->value('logo_path');
        $absolute = storage_path('app/public/' . $path);
        $this->assertFileExists($absolute);
        $this->assertSame(IMAGETYPE_PNG, getimagesize($absolute)[2]);
        $stored = imagecreatefrompng($absolute);
        $this->assertSame(7, imagesx($stored), 'Transparent horizontal margins must be trimmed with a two-pixel safety margin.');
        $this->assertSame(7, imagesy($stored), 'Transparent vertical margins must be trimmed with a two-pixel safety margin.');
        $corner = imagecolorat($stored, 0, 0);
        $center = imagecolorat($stored, 3, 3);
        $this->assertSame(127, ($corner >> 24) & 0x7F, 'Trimmed corner must retain fully transparent alpha.');
        $this->assertSame(0, ($center >> 24) & 0x7F, 'Opaque emblem pixels must remain opaque.');
        imagedestroy($stored);
        File::delete($absolute);
    }

    public function test_logo_views_enforce_explicit_inline_dimensions_without_white_backgrounds(): void
    {
        $appLayout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $login = file_get_contents(resource_path('views/auth/login.blade.php'));
        $student = file_get_contents(resource_path('views/layouts/student.blade.php'));
        $teacher = file_get_contents(resource_path('views/layouts/teacher.blade.php'));
        $reportHeader = file_get_contents(resource_path('views/reports/pdf/header.blade.php'));

        $logoImageStyle = 'style="width: 38px; height: 38px; max-width: 38px; max-height: 38px; object-fit: contain; background: transparent;"';
        $this->assertSame(2, substr_count($appLayout, '{{ $tenantLogoUrl }}'), 'Admin, Kepala Madrasah, and Pengawas sidebar/topbar must render both logo images.');
        $this->assertSame(2, substr_count($appLayout, $logoImageStyle), 'Admin, Kepala Madrasah, and Pengawas logos must have explicit inline dimensions and transparent backgrounds.');
        $this->assertSame(2, substr_count($teacher, '{{ $teacherLogoUrl }}'), 'Guru sidebar and topbar must render both logo images.');
        $this->assertSame(2, substr_count($teacher, $logoImageStyle), 'Guru logos must have explicit inline dimensions and transparent backgrounds.');
        $this->assertSame(1, substr_count($student, '{{ $studentLogoUrl }}'), 'Siswa layout must render its logo image.');
        $this->assertSame(1, substr_count($student, $logoImageStyle), 'Siswa logo must have explicit inline dimensions and transparent background.');
        $this->assertSame(1, substr_count($login, '{{ $loginLogoUrl }}'), 'Login must render its logo image.');
        $this->assertSame(1, substr_count($login, 'style="width: 84px; height: 84px; max-width: 84px; max-height: 84px; object-fit: contain; background: transparent;"'), 'Login logo must have explicit inline dimensions and transparent background.');
        $this->assertStringContainsString('style="width: 84px; height: 84px; margin: 0 auto;"', $login);
        $wrapperStyle = 'style="width: 38px; height: 38px; background: transparent !important; border: none !important; box-shadow: none !important; padding: 0 !important;"';
        $this->assertSame(2, substr_count($appLayout, $wrapperStyle), 'Admin, Kepala Madrasah, and Pengawas logo wrappers must suppress legacy backgrounds, borders, shadows, and padding.');
        $this->assertSame(2, substr_count($teacher, $wrapperStyle), 'Guru logo wrappers must suppress legacy backgrounds, borders, shadows, and padding.');
        $this->assertSame(1, substr_count($student, $wrapperStyle), 'Siswa logo wrapper must suppress legacy backgrounds, borders, shadows, and padding.');
        $this->assertStringContainsString('.kop-logo img', $reportHeader);
        $this->assertStringNotContainsString('background: #fff', $reportHeader);
    }

    public function test_all_portal_layouts_render_versioned_png_favicon_links(): void
    {
        $layouts = [
            'login' => resource_path('views/auth/login.blade.php'),
            'admin' => resource_path('views/layouts/app.blade.php'),
            'teacher' => resource_path('views/layouts/teacher.blade.php'),
            'student' => resource_path('views/layouts/student.blade.php'),
        ];
        $faviconUrl = route('favicon', ['v' => 'test-version'], false);

        $this->assertSame('/favicon.ico?v=test-version', $faviconUrl);
        $this->get($faviconUrl)->assertOk()->assertHeader('Content-Type', 'image/png');

        foreach ($layouts as $name => $path) {
            $layout = file_get_contents($path);
            $this->assertIsString($layout, "Unable to read {$name} layout.");
            $this->assertStringContainsString('<link rel="icon" type="image/png" href="{{ 
    {
        $response = $this->get('/favicon.ico');

        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertNotEmpty($response->getContent());
        $this->assertSame(hex2bin('89504e470d0a1a0a'), substr($response->getContent(), 0, 8));
        $image = getimagesizefromstring($response->getContent());
        $this->assertNotFalse($image);
        $this->assertSame(IMAGETYPE_PNG, $image[2]);
        $fallbackImage = imagecreatefromstring($response->getContent());
        $this->assertNotFalse($fallbackImage);
        $this->assertSame(127, (imagecolorat($fallbackImage, 0, 0) >> 24) & 0x7F, 'Fallback favicon must preserve full alpha transparency.');
        imagedestroy($fallbackImage);
    }

    private function prepareAdmin(): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Branding Dual Write',
            'code' => 'MI-BRAND-' . Str::upper(Str::random(8)),
            'nsm' => '1111' . random_int(10000000, 99999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji',
            'status' => 'ACTIVE',
        ]);

        app(TenantContext::class)->setTenantId($tenant->id);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'tenant.manage', 'label' => 'Kelola branding madrasah']);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);
        $this->actingAs($user);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'branding-dual-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'madrasah.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        return $tenant;
    }

    public function test_branding_write_rejects_admin_account_bound_to_another_installation(): void
    {
        $localTenant = $this->prepareAdmin();
        SchoolProfile::create([
            'name' => $localTenant->name,
            'nsm' => $localTenant->nsm,
            'npsn' => $localTenant->npsn,
            'level' => $localTenant->level,
            'ownership_status' => $localTenant->ownership_status,
            'address' => $localTenant->address,
            'status' => 'ACTIVE',
            'migration_source_id' => $localTenant->id,
        ]);

        $otherTenant = Tenant::create([
            'name' => 'Madrasah Akun Branding Lain',
            'code' => 'MI-BRAND-OTHER-' . Str::upper(Str::random(6)),
            'nsm' => (string) random_int(100000000000, 999999999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Akun Lain',
            'status' => 'ACTIVE',
        ]);
        app(TenantContext::class)->setTenantId($otherTenant->id);
        $otherUser = User::factory()->create(['tenant_id' => $otherTenant->id]);
        $otherUser->roles()->attach(Role::query()->where('name', 'ADMIN_MADRASAH')->firstOrFail()->id);
        $this->actingAs($otherUser);

        $branding = Mockery::mock(TenantBrandingService::class)->makePartial();
        $branding->shouldNotReceive('storeUpload');
        $this->app->instance(TenantBrandingService::class, $branding);

        try {
            $png = base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
                true
            );
            $this->assertNotFalse($png);

            Livewire::test(TenantBrandingAssetsManagement::class)
                ->set('appLogoUpload', UploadedFile::fake()->createWithContent('logo.png', $png))
                ->call('save');

            $this->fail('Branding upload must stop for an Admin account bound to another installation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('tidak terikat pada identitas instalasi lokal', $exception->getMessage());
        }

        $this->assertDatabaseHas('tenants', ['id' => $localTenant->id, 'logo_path' => null]);
        $this->assertDatabaseHas('school_profiles', [
            'migration_source_id' => $localTenant->id,
            'logo_path' => null,
        ]);
        $this->assertDatabaseHas('tenants', ['id' => $otherTenant->id, 'logo_path' => null]);
    }

}
, $layout, "{$name} layout must render a PNG icon link.");
            $this->assertStringContainsString('<link rel="shortcut icon" type="image/png" href="{{ 
    {
        $response = $this->get('/favicon.ico');

        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertNotEmpty($response->getContent());
        $this->assertSame(hex2bin('89504e470d0a1a0a'), substr($response->getContent(), 0, 8));
        $image = getimagesizefromstring($response->getContent());
        $this->assertNotFalse($image);
        $this->assertSame(IMAGETYPE_PNG, $image[2]);
        $fallbackImage = imagecreatefromstring($response->getContent());
        $this->assertNotFalse($fallbackImage);
        $this->assertSame(127, (imagecolorat($fallbackImage, 0, 0) >> 24) & 0x7F, 'Fallback favicon must preserve full alpha transparency.');
        imagedestroy($fallbackImage);
    }

    private function prepareAdmin(): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Branding Dual Write',
            'code' => 'MI-BRAND-' . Str::upper(Str::random(8)),
            'nsm' => '1111' . random_int(10000000, 99999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji',
            'status' => 'ACTIVE',
        ]);

        app(TenantContext::class)->setTenantId($tenant->id);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'tenant.manage', 'label' => 'Kelola branding madrasah']);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);
        $this->actingAs($user);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'branding-dual-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'madrasah.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        return $tenant;
    }

    public function test_branding_write_rejects_admin_account_bound_to_another_installation(): void
    {
        $localTenant = $this->prepareAdmin();
        SchoolProfile::create([
            'name' => $localTenant->name,
            'nsm' => $localTenant->nsm,
            'npsn' => $localTenant->npsn,
            'level' => $localTenant->level,
            'ownership_status' => $localTenant->ownership_status,
            'address' => $localTenant->address,
            'status' => 'ACTIVE',
            'migration_source_id' => $localTenant->id,
        ]);

        $otherTenant = Tenant::create([
            'name' => 'Madrasah Akun Branding Lain',
            'code' => 'MI-BRAND-OTHER-' . Str::upper(Str::random(6)),
            'nsm' => (string) random_int(100000000000, 999999999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Akun Lain',
            'status' => 'ACTIVE',
        ]);
        app(TenantContext::class)->setTenantId($otherTenant->id);
        $otherUser = User::factory()->create(['tenant_id' => $otherTenant->id]);
        $otherUser->roles()->attach(Role::query()->where('name', 'ADMIN_MADRASAH')->firstOrFail()->id);
        $this->actingAs($otherUser);

        $branding = Mockery::mock(TenantBrandingService::class)->makePartial();
        $branding->shouldNotReceive('storeUpload');
        $this->app->instance(TenantBrandingService::class, $branding);

        try {
            $png = base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
                true
            );
            $this->assertNotFalse($png);

            Livewire::test(TenantBrandingAssetsManagement::class)
                ->set('appLogoUpload', UploadedFile::fake()->createWithContent('logo.png', $png))
                ->call('save');

            $this->fail('Branding upload must stop for an Admin account bound to another installation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('tidak terikat pada identitas instalasi lokal', $exception->getMessage());
        }

        $this->assertDatabaseHas('tenants', ['id' => $localTenant->id, 'logo_path' => null]);
        $this->assertDatabaseHas('school_profiles', [
            'migration_source_id' => $localTenant->id,
            'logo_path' => null,
        ]);
        $this->assertDatabaseHas('tenants', ['id' => $otherTenant->id, 'logo_path' => null]);
    }

}
, $layout, "{$name} layout must render a PNG shortcut icon link.");
            $this->assertStringContainsString("route('favicon', ['v' =>", $layout, "{$name} layout must use the versioned dynamic favicon endpoint.");
        }
    }

    public function test_public_favicon_endpoint_always_returns_a_valid_png(): void
    {
        $response = $this->get('/favicon.ico');

        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertNotEmpty($response->getContent());
        $this->assertSame(hex2bin('89504e470d0a1a0a'), substr($response->getContent(), 0, 8));
        $image = getimagesizefromstring($response->getContent());
        $this->assertNotFalse($image);
        $this->assertSame(IMAGETYPE_PNG, $image[2]);
        $fallbackImage = imagecreatefromstring($response->getContent());
        $this->assertNotFalse($fallbackImage);
        $this->assertSame(127, (imagecolorat($fallbackImage, 0, 0) >> 24) & 0x7F, 'Fallback favicon must preserve full alpha transparency.');
        imagedestroy($fallbackImage);
    }

    private function prepareAdmin(): Tenant
    {
        $tenant = Tenant::create([
            'name' => 'Madrasah Branding Dual Write',
            'code' => 'MI-BRAND-' . Str::upper(Str::random(8)),
            'nsm' => '1111' . random_int(10000000, 99999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji',
            'status' => 'ACTIVE',
        ]);

        app(TenantContext::class)->setTenantId($tenant->id);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $role = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $permission = Permission::create(['name' => 'tenant.manage', 'label' => 'Kelola branding madrasah']);
        $role->permissions()->attach($permission->id);
        $user->roles()->attach($role->id);
        $this->actingAs($user);

        LocalInstallationIdentity::create([
            'tenant_id' => $tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'branding-dual-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'madrasah.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        return $tenant;
    }

    public function test_branding_write_rejects_admin_account_bound_to_another_installation(): void
    {
        $localTenant = $this->prepareAdmin();
        SchoolProfile::create([
            'name' => $localTenant->name,
            'nsm' => $localTenant->nsm,
            'npsn' => $localTenant->npsn,
            'level' => $localTenant->level,
            'ownership_status' => $localTenant->ownership_status,
            'address' => $localTenant->address,
            'status' => 'ACTIVE',
            'migration_source_id' => $localTenant->id,
        ]);

        $otherTenant = Tenant::create([
            'name' => 'Madrasah Akun Branding Lain',
            'code' => 'MI-BRAND-OTHER-' . Str::upper(Str::random(6)),
            'nsm' => (string) random_int(100000000000, 999999999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Akun Lain',
            'status' => 'ACTIVE',
        ]);
        app(TenantContext::class)->setTenantId($otherTenant->id);
        $otherUser = User::factory()->create(['tenant_id' => $otherTenant->id]);
        $otherUser->roles()->attach(Role::query()->where('name', 'ADMIN_MADRASAH')->firstOrFail()->id);
        $this->actingAs($otherUser);

        $branding = Mockery::mock(TenantBrandingService::class)->makePartial();
        $branding->shouldNotReceive('storeUpload');
        $this->app->instance(TenantBrandingService::class, $branding);

        try {
            $png = base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/l9sAAAAASUVORK5CYII=',
                true
            );
            $this->assertNotFalse($png);

            Livewire::test(TenantBrandingAssetsManagement::class)
                ->set('appLogoUpload', UploadedFile::fake()->createWithContent('logo.png', $png))
                ->call('save');

            $this->fail('Branding upload must stop for an Admin account bound to another installation.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('tidak terikat pada identitas instalasi lokal', $exception->getMessage());
        }

        $this->assertDatabaseHas('tenants', ['id' => $localTenant->id, 'logo_path' => null]);
        $this->assertDatabaseHas('school_profiles', [
            'migration_source_id' => $localTenant->id,
            'logo_path' => null,
        ]);
        $this->assertDatabaseHas('tenants', ['id' => $otherTenant->id, 'logo_path' => null]);
    }

}
