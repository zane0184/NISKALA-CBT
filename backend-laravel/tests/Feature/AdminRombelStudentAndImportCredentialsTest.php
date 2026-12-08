<?php

namespace Tests\Feature;

use App\Livewire\Admin\RombelDetail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminRombelStudentAndImportCredentialsTest extends TestCase
{
    public function test_admin_rombel_students_action_resolves_to_registered_detail_route(): void
    {
        $route = Route::getRoutes()->getByName('admin.academic.rombels.students');

        $this->assertNotNull($route);
        $this->assertSame('admin/academic/rombels/{rombel}/students', $route->uri());
        $this->assertTrue(str_starts_with($route->getAction('uses'), RombelDetail::class));

        $rombelId = (string) Str::uuid();
        $matched = Route::getRoutes()->match(Request::create(
            '/admin/academic/rombels/'.$rombelId.'/students',
            'GET'
        ));

        $this->assertSame('admin.academic.rombels.students', $matched->getName());

        $academicView = file_get_contents(resource_path('views/livewire/admin/academic-management.blade.php'));
        $detailView = file_get_contents(resource_path('views/livewire/admin/rombel-detail.blade.php'));
        $detailComponent = file_get_contents(app_path('Livewire/Admin/RombelDetail.php'));

        $this->assertStringContainsString("route('admin.academic.rombels.students'", $academicView);
        $this->assertStringContainsString('Daftar Siswa', $detailView);
        $this->assertStringContainsString('Kembali ke Data Akademik', $detailView);
        $this->assertStringContainsString("->students()", $detailComponent);
        $this->assertStringNotContainsString("->where('tenant_id', auth()->user()->tenant_id)", $detailComponent);
    }

    public function test_import_credentials_are_encrypted_and_cached_for_repeat_downloads(): void
    {
        $credentials = [[
            'name' => 'Siswa Uji',
            'login_identifier' => '0001234567',
            'identifier_type' => 'NISN',
            'rombel_name' => 'Kelas 6-A',
            'username' => '0001234567',
            'password' => 'Awal1234',
        ]];
        $key = 'student-import-credentials:test-user:'.Str::random(64);
        $encrypted = Crypt::encryptString(json_encode($credentials, JSON_THROW_ON_ERROR));

        Cache::put($key, $encrypted, now()->addMinutes(30));

        $this->assertNotSame(json_encode($credentials), Cache::get($key));
        $this->assertSame($credentials, json_decode(Crypt::decryptString(Cache::get($key)), true));
        $this->assertSame($encrypted, Cache::get($key), 'Membaca kredensial tidak boleh menghapus batch cache.');

        $importComponent = file_get_contents(app_path('Livewire/Admin/StudentImport.php'));
        $userComponent = file_get_contents(app_path('Livewire/Admin/UserManagement.php'));
        $userView = file_get_contents(resource_path('views/livewire/admin/user-management.blade.php'));

        $this->assertStringContainsString('Crypt::encryptString', $importComponent);
        $this->assertStringContainsString("now()->addMinutes(30)", $importComponent);
        $this->assertStringContainsString('Cache::get($cacheKey)', $userComponent);
        $this->assertStringNotContainsString("session()->pull('import_credentials'", $userComponent);
        $this->assertStringContainsString('download-import-credentials-csv', $userView);
        $this->assertStringContainsString('copy-import-credentials', $userView);
        $this->assertStringContainsString('new Blob([csv]', $userView);
        $this->assertStringContainsString('Salin Semua', $userView);
    }
}
