<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\LocalInstallationIdentity;
use App\Models\Tenant;
use App\Models\User;
use App\Services\UserAvatarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserAvatarAndBioStatusTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'name' => 'MI Avatar Test',
            'code' => 'MI-AVATAR-' . Str::upper(Str::random(6)),
            'nsm' => (string) random_int(100000000000, 999999999999),
            'npsn' => (string) random_int(10000000, 99999999),
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Uji',
            'status' => 'ACTIVE',
        ]);

        app(TenantContext::class)->setTenantId($this->tenant->id);

        LocalInstallationIdentity::create([
            'tenant_id' => $this->tenant->id,
            'installation_id' => (string) Str::uuid(),
            'key_id' => 'avatar-test-' . Str::random(8),
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', Str::random(32)),
            'registered_domain' => 'avatar.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);

        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/public/tenants/' . $this->tenant->id));
        parent::tearDown();
    }

    public function test_large_high_resolution_upload_is_resized_compressed_and_saved_on_user(): void
    {
        $upload = $this->makePngUpload(2400, 1800);

        $path = app(UserAvatarService::class)->storeAvatar($this->user, $upload);

        $this->user->refresh();
        $absolute = storage_path('app/public/' . $path);
        $image = getimagesize($absolute);

        $this->assertSame($path, $this->user->avatar_path);
        $this->assertSame('tenants/' . $this->tenant->id . '/avatars/' . basename($path), $path);
        $this->assertSame(IMAGETYPE_JPEG, $image[2]);
        $this->assertLessThanOrEqual(512, $image[0]);
        $this->assertLessThanOrEqual(512, $image[1]);
        $this->assertLessThanOrEqual(2097152, filesize($absolute));
        $this->assertNotNull($this->user->avatar_url);
    }

    public function test_replacing_avatar_removes_old_file_and_updates_public_url(): void
    {
        $service = app(UserAvatarService::class);
        $oldPath = $service->storeAvatar($this->user, $this->makePngUpload(700, 500));
        $oldUrl = $service->publicUrl($oldPath);

        $newPath = $service->storeAvatar($this->user, $this->makePngUpload(900, 600));

        $this->user->refresh();
        $this->assertNotSame($oldPath, $newPath);
        $this->assertFileDoesNotExist(storage_path('app/public/' . $oldPath));
        $this->assertSame($newPath, $this->user->avatar_path);
        $this->assertNotSame($oldUrl, $this->user->avatar_url);
        $this->assertSame($service->publicUrl($newPath), $this->user->avatar_url);
    }

    public function test_non_image_and_svg_uploads_are_rejected_fail_closed(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'avatar-svg-');
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $upload = new UploadedFile($path, 'fake-image.jpg', 'image/jpeg', null, true);

        try {
            $this->expectException(\RuntimeException::class);
            app(UserAvatarService::class)->storeAvatar($this->user, $upload);
        } finally {
            @unlink($path);
        }
    }

    public function test_bio_status_is_trimmed_stripped_and_limited_to_160_characters(): void
    {
        $this->user->bio_status = '  <b>' . str_repeat('A', 170) . '</b>   status  ';
        $this->user->save();
        $this->user->refresh();

        $this->assertSame(160, mb_strlen($this->user->bio_status));
        $this->assertStringNotContainsString('<b>', $this->user->bio_status);
        $this->assertStringNotContainsString('</b>', $this->user->bio_status);
        $this->assertSame(str_repeat('A', 160), $this->user->bio_status);
    }

    public function test_admin_account_profile_link_is_last_item_in_desktop_sidebar_navigation(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $navStart = strpos($layout, '<nav aria-label="Navigasi portal"');
        $this->assertNotFalse($navStart);
        $navEnd = strpos($layout, '</nav>', $navStart);
        $this->assertNotFalse($navEnd);
        $navigation = substr($layout, $navStart, $navEnd - $navStart);
        $profileLink = strpos($navigation, "route('account.profile')");
        $lastAccordion = strrpos($navigation, '</details>');

        $this->assertNotFalse($profileLink);
        $this->assertNotFalse($lastAccordion);
        $this->assertGreaterThan($lastAccordion, $profileLink, 'Profil Akun Saya harus berada setelah seluruh grup menu.');
    }

    public function test_all_portal_topbars_render_avatar_and_support_live_avatar_refresh(): void
    {
        $layouts = [
            'app' => 'views/layouts/app.blade.php',
            'teacher' => 'views/layouts/teacher.blade.php',
            'student' => 'views/layouts/student.blade.php',
        ];

        foreach ($layouts as $portal => $relativePath) {
            $layout = file_get_contents(resource_path($relativePath));
            $this->assertStringContainsString('data-user-avatar', $layout, "Portal {$portal} harus memiliki kontainer avatar topbar.");
            $this->assertStringContainsString('data-avatar-image', $layout, "Portal {$portal} harus merender elemen foto.");
            $this->assertStringContainsString('data-avatar-fallback', $layout, "Portal {$portal} harus memiliki fallback inisial.");
            $this->assertStringContainsString('avatar_url', $layout, "Portal {$portal} harus menggunakan accessor URL avatar User.");
            $this->assertStringContainsString("user-avatar-updated", $layout, "Portal {$portal} harus mendengarkan pembaruan avatar.");
        }

        $teacherProfile = file_get_contents(app_path('Livewire/Teacher/TeacherProfilePage.php'));
        $studentProfile = file_get_contents(app_path('Livewire/Student/StudentProfilePage.php'));
        $this->assertStringContainsString("dispatch('user-avatar-updated'", $teacherProfile);
        $this->assertStringContainsString("dispatch('user-avatar-updated'", $studentProfile);
    }

    public function test_all_portal_sidebars_have_full_minimize_persistence_and_single_open_accordion(): void
    {
        $contracts = [
            'app' => ['views/layouts/app.blade.php', 'sidebar-mini', 'niskala-app-sidebar-mini', 'sidebar-accordion'],
            'teacher' => ['views/layouts/teacher.blade.php', 'teacher-sidebar-collapsed', 'niskala-teacher-sidebar-collapsed', 'teacher-sidebar-group'],
            'student' => ['views/layouts/student.blade.php', 'student-sidebar-collapsed', 'niskala-student-sidebar-collapsed', 'student-nav-group'],
        ];

        foreach ($contracts as $portal => [$relativePath, $collapsedClass, $storageKey, $accordionClass]) {
            $layout = file_get_contents(resource_path($relativePath));
            $this->assertStringContainsString($collapsedClass, $layout, "Portal {$portal} harus memiliki state full-minimize.");
            $this->assertStringContainsString('5rem', $layout, "Portal {$portal} harus menyediakan lebar icon rail.");
            $this->assertStringContainsString($storageKey, $layout, "Portal {$portal} harus menyimpan preferensi sidebar.");
            $this->assertStringContainsString($accordionClass, $layout);
            $this->assertStringContainsString("addEventListener('toggle'", $layout, "Portal {$portal} harus menerapkan auto-collapse accordion.");
            $this->assertStringContainsString('other.open = false', $layout, "Portal {$portal} harus menutup grup lain ketika satu grup dibuka.");
        }

        $teacher = file_get_contents(resource_path('views/layouts/teacher.blade.php'));
        $this->assertStringContainsString('id="teacher-sidebar-toggle"', $teacher, 'Tombol minimize guru harus terhubung dengan handler JavaScript.');
    }

    private function makePngUpload(int $width, int $height): UploadedFile
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
            $this->markTestSkipped('GD extension is required to generate the high-resolution fixture.');
        }

        $image = imagecreatetruecolor($width, $height);
        $color = imagecolorallocate($image, 40, 100, 180);
        imagefill($image, 0, 0, $color);

        $path = tempnam(sys_get_temp_dir(), 'avatar-image-');
        imagepng($image, $path);
        imagedestroy($image);

        return new UploadedFile($path, 'high-resolution.png', 'image/png', null, true);
    }
}
