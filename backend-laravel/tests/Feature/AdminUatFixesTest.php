<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Livewire\Admin\AcademicManagement;
use App\Livewire\Admin\CurriculumRegistryManagement;
use App\Livewire\Admin\UserManagement;
use App\Models\Permission;
use App\Livewire\Admin\TenantProfileManagement;
use App\Models\LocalInstallationIdentity;
use App\Models\SchoolProfile;
use App\Models\StudentProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class AdminUatFixesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['license.testing_bypass' => true]);

        $this->tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId((string) $this->tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $labels = [
            'ADMIN_MADRASAH' => 'Admin Madrasah',
            'KAMAD' => 'Kepala Madrasah',
            'PENGAWAS_MADRASAH' => 'Pengawas Madrasah',
            'GURU' => 'Guru',
            'SISWA' => 'Siswa',
        ];

        foreach ($labels as $name => $label) {
            Role::firstOrCreate(['name' => $name], ['label' => $label]);
        }

        $userPermission = Permission::firstOrCreate(
            ['name' => 'user.manage'],
            ['label' => 'Kelola Akun Pengguna']
        );
        $registryPermission = Permission::firstOrCreate(
            ['name' => 'curriculum.registry.manage'],
            ['label' => 'Kelola Registry Kurikulum']
        );
        $academicPermission = Permission::firstOrCreate(
            ['name' => 'academic.manage'],
            ['label' => 'Kelola Data Akademik']
        );
        $profilePermission = Permission::firstOrCreate(
            ['name' => 'tenant.manage'],
            ['label' => 'Kelola Profil Madrasah']
        );

        $adminRole = Role::query()->where('name', 'ADMIN_MADRASAH')->firstOrFail();
        $adminRole->permissions()->syncWithoutDetaching([$userPermission->id, $registryPermission->id, $profilePermission->id, $academicPermission->id]);

        $this->admin = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->admin->roles()->sync([$adminRole->id]);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_proxy_https_announcement_layout_and_attempt_recovery_navigation_contracts(): void
    {
        $bootstrap = file_get_contents(base_path('bootstrap/app.php'));
        $routes = file_get_contents(base_path('routes/web.php'));
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));

        $this->assertIsString($bootstrap);
        $this->assertStringContainsString('$middleware->trustProxies(', $bootstrap);
        $this->assertStringContainsString("at: '*'", $bootstrap);
        $this->assertStringContainsString('HEADER_X_FORWARDED_PROTO', $bootstrap);
        $this->assertStringContainsString('HEADER_X_FORWARDED_HOST', $bootstrap);

        $this->assertIsString($routes);
        $this->assertStringContainsString("view('announcements.manage'", $routes);
        $this->assertStringContainsString('new HtmlString($content->render())', $routes);
        $this->assertStringContainsString("name('admin.student-attempt-recovery')", $routes);

        $this->assertIsString($layout);
        $this->assertSame(2, substr_count($layout, 'href="/admin/student-attempt-recovery"'));
        $this->assertGreaterThanOrEqual(2, substr_count($layout, "hasPermission('exam.attempt.recover')"));
        $this->assertStringContainsString('Pemulihan Attempt', $layout);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->actingAs($this->admin)
            ->get('/admin/announcements')
            ->assertOk()
            ->assertSee('<!DOCTYPE html>', false)
            ->assertSee('Pengumuman Running Text');
        $this->assertTrue(request()->isSecure(), 'Forwarded HTTPS must be trusted for the current proxy request.');
    }

    public function test_shared_portal_layout_exposes_responsive_sidebar_toggle_and_official_executive_labels(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/app.blade.php'));
        $teacherLayout = file_get_contents(resource_path('views/layouts/teacher.blade.php'));
        $studentLayout = file_get_contents(resource_path('views/layouts/student.blade.php'));

        $this->assertIsString($layout);
        $this->assertIsString($teacherLayout);
        $this->assertIsString($studentLayout);
        $this->assertStringContainsString('id="app-portal-sidebar"', $layout);
        $this->assertStringContainsString('id="app-sidebar-toggle"', $layout);
        $this->assertStringContainsString('niskala-app-sidebar-mini', $layout);
        $this->assertStringContainsString('localStorage.setItem', $layout);
        $this->assertStringContainsString('details.sidebar-accordion', $layout);
        $this->assertStringContainsString('group.addEventListener(\'toggle\'', $layout);
        $this->assertStringContainsString('sidebar-accordion > summary { display: none; }', $layout);
        $this->assertStringContainsString('details.teacher-sidebar-group', $teacherLayout);
        $this->assertStringContainsString('group.addEventListener(\'toggle\'', $teacherLayout);
        $this->assertStringContainsString('teacher-sidebar-group > summary::after { display:none; }', $teacherLayout);
        $this->assertStringContainsString('details.student-nav-group', $studentLayout);
        $this->assertStringContainsString('group.addEventListener(\'toggle\'', $studentLayout);
        $this->assertStringContainsString('student-nav-group>summary{display:none!important}', $studentLayout);
        $this->assertStringContainsString('$isPengawas', $layout);
        $this->assertStringContainsString('Pengawas Madrasah', $layout);
        $this->assertStringContainsString('Kepala Madrasah', $layout);
    }

    public function test_user_management_creates_and_filters_all_five_official_roles_with_public_labels(): void
    {
        $component = Livewire::actingAs($this->admin)->test(UserManagement::class);

        $accounts = [
            ['role' => 'ADMIN_MADRASAH', 'username' => 'uat.admin', 'name' => 'Admin UAT'],
            ['role' => 'KAMAD', 'username' => 'uat.kamad', 'name' => 'Kamad UAT'],
            ['role' => 'PENGAWAS_MADRASAH', 'username' => 'uat.pengawas', 'name' => 'Pengawas UAT'],
            ['role' => 'GURU', 'username' => 'uat.guru', 'name' => 'Guru UAT'],
            ['role' => 'SISWA', 'username' => 'uat.siswa', 'name' => 'Siswa UAT'],
        ];

        foreach ($accounts as $index => $account) {
            $component
                ->set('name', $account['name'])
                ->set('username', $account['username'])
                ->set('email', $account['username'].'@example.test')
                ->set('password', 'Secure-UAT-Password-2026')
                ->set('selectedRole', $account['role']);

            if ($account['role'] === 'GURU') {
                $component
                    ->set('employmentStatus', 'PNS')
                    ->set('nip', '198801012345678'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT));
            }

            if ($account['role'] === 'SISWA') {
                $component->set('nisn', '123456'.str_pad((string) ($index + 1), 4, '0', STR_PAD_LEFT));
            }

            $component->call('createUser')->assertHasNoErrors();
            $this->assertDatabaseHas('users', [
                'tenant_id' => $this->tenant->id,
                'username' => $account['username'],
            ]);
        }

        $component->assertSee('Admin Madrasah')
            ->assertSee('Kepala Madrasah')
            ->assertSee('Pengawas Madrasah')
            ->assertSee('Guru')
            ->assertSee('Siswa');

        foreach (['ADMIN_MADRASAH', 'KAMAD', 'PENGAWAS_MADRASAH', 'GURU', 'SISWA'] as $role) {
            $component->call('setRoleFilter', $role)->assertHasNoErrors()->assertSet('roleFilter', $role);
        }

        $view = file_get_contents(resource_path('views/livewire/admin/user-management.blade.php'));
        foreach ([
            'Admin Madrasah',
            'Kepala Madrasah',
            'Pengawas Madrasah',
            'Guru',
            'Siswa',
        ] as $label) {
            $this->assertStringContainsString($label, $view);
        }
    }

    public function test_admin_can_create_mulok_subject_audit_it_and_reject_duplicate_code_or_name(): void
    {
        $component = Livewire::actingAs($this->admin)->test(CurriculumRegistryManagement::class);

        $migrationCountBefore = count(glob(database_path('migrations/*.php')) ?: []);

        $component
            ->set('localSubjectCode', 'BTH')
            ->set('localSubjectName', 'Bahasa dan Tradisi Daerah')
            ->set('localSubjectShortName', 'BTH')
            ->call('createLocalMulok')
            ->assertHasNoErrors()
            ->assertDispatched('notify');

        $subject = DB::table('subjects')
            ->where('tenant_id', $this->tenant->id)
            ->where('code', 'BTH')
            ->first();

        $this->assertNotNull($subject);
        $this->assertSame('Bahasa dan Tradisi Daerah', $subject->name);
        $this->assertSame('MULOK', $subject->subject_category);
        $this->assertSame('ACTIVE', $subject->status);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'LOCAL_MULOK_SUBJECT_CREATED',
            'entity_type' => 'Subject',
            'entity_id' => $subject->id,
        ]);

        $component
            ->set('localSubjectCode', 'BTH')
            ->set('localSubjectName', 'Bahasa Tradisi Lain')
            ->call('createLocalMulok')
            ->assertHasErrors(['localSubjectCode']);

        $component
            ->set('localSubjectCode', 'BTH2')
            ->set('localSubjectName', 'Bahasa dan Tradisi Daerah')
            ->call('createLocalMulok')
            ->assertHasErrors(['localSubjectCode']);

        $this->assertSame($migrationCountBefore, count(glob(database_path('migrations/*.php')) ?: []));
        $this->assertSame(95, $migrationCountBefore);
        $this->assertSame(1, DB::table('subjects')->where('tenant_id', $this->tenant->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('tenant_id', $this->tenant->id)->count());
    }

    public function test_school_profile_save_persists_every_identity_field_and_reloads_after_component_remount(): void
    {
        LocalInstallationIdentity::create([
            'tenant_id' => $this->tenant->id,
            'installation_id' => (string) \Illuminate\Support\Str::uuid(),
            'key_id' => 'profile-uat-key',
            'public_key' => 'test-public-key',
            'encrypted_private_key' => 'test-private-key',
            'key_fingerprint' => hash('sha256', 'profile-uat-key'),
            'registered_domain' => 'profile-uat.example.test',
            'product_code' => config('license.product_code', 'CBT-MI'),
            'product_version' => '1.0.0',
        ]);
        SchoolProfile::create([
            'name' => 'Nama Awal',
            'level' => 'MI',
            'ownership_status' => 'NEGERI',
            'address' => 'Alamat Awal',
            'status' => 'ACTIVE',
            'migration_source_id' => $this->tenant->id,
        ]);

        $this->actingAs($this->admin);
        $component = Livewire::test(TenantProfileManagement::class)
            ->set('name', 'MI UAT Persisten')
            ->set('shortName', 'MI UAT')
            ->set('nsm', '123456789012')
            ->set('npsn', '12345678')
            ->set('level', 'MI')
            ->set('ownershipStatus', 'SWASTA')
            ->set('address', 'Jalan UAT Nomor 10')
            ->set('village', 'Kelurahan UAT')
            ->set('district', 'Kecamatan UAT')
            ->set('city', 'Kota UAT')
            ->set('province', 'Provinsi UAT')
            ->set('postalCode', '12345')
            ->set('phone', '021123456')
            ->set('email', 'madrasah@example.test')
            ->set('website', 'https://madrasah.example.test')
            ->set('principalName', 'Kepala Madrasah UAT')
            ->set('additionalInfo', 'Catatan UAT')
            ->set('timezone', SchoolProfile::TIMEZONE_WITA)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Profil madrasah berhasil diperbarui.');

        $this->assertDatabaseHas('school_profiles', [
            'name' => 'MI UAT Persisten',
            'short_name' => 'MI UAT',
            'nsm' => '123456789012',
            'npsn' => '12345678',
            'level' => 'MI',
            'ownership_status' => 'SWASTA',
            'address' => 'Jalan UAT Nomor 10',
            'village' => 'Kelurahan UAT',
            'district' => 'Kecamatan UAT',
            'city' => 'Kota UAT',
            'province' => 'Provinsi UAT',
            'postal_code' => '12345',
            'phone' => '021123456',
            'email' => 'madrasah@example.test',
            'website' => 'https://madrasah.example.test',
            'principal_name' => 'Kepala Madrasah UAT',
            'additional_info' => 'Catatan UAT',
            'timezone' => SchoolProfile::TIMEZONE_WITA,
            'status' => 'ACTIVE',
        ]);

        Livewire::test(TenantProfileManagement::class)
            ->assertSet('name', 'MI UAT Persisten')
            ->assertSet('shortName', 'MI UAT')
            ->assertSet('nsm', '123456789012')
            ->assertSet('npsn', '12345678')
            ->assertSet('level', 'MI')
            ->assertSet('ownershipStatus', 'SWASTA')
            ->assertSet('address', 'Jalan UAT Nomor 10')
            ->assertSet('village', 'Kelurahan UAT')
            ->assertSet('district', 'Kecamatan UAT')
            ->assertSet('city', 'Kota UAT')
            ->assertSet('province', 'Provinsi UAT')
            ->assertSet('postalCode', '12345')
            ->assertSet('phone', '021123456')
            ->assertSet('email', 'madrasah@example.test')
            ->assertSet('website', 'https://madrasah.example.test')
            ->assertSet('principalName', 'Kepala Madrasah UAT')
            ->assertSet('additionalInfo', 'Catatan UAT')
            ->assertSet('timezone', SchoolProfile::TIMEZONE_WITA);

        $component->set('nsm', '123')->call('save')
            ->assertHasErrors(['nsm'])
            ->assertSee('NSM harus tepat 12 digit.');
    }

    public function test_student_import_template_routes_return_downloadable_valid_xlsx_and_csv_files(): void
    {
        $this->actingAs($this->admin);

        $xlsx = $this->get(route('admin.students.import.template.xlsx'));
        $xlsx->assertOk()->assertDownload('template-import-siswa.xlsx');
        $this->assertStringStartsWith('PK', $xlsx->streamedContent());

        $csv = $this->get(route('admin.students.import.template.csv'));
        $csv->assertOk()->assertDownload('template-import-siswa.csv');
        $this->assertStringContainsString('nama,nisn,rombel,tahun_pelajaran,kelas', $csv->streamedContent());
    }


    public function test_livewire_v3_assets_and_admin_interactions_work_with_production_configuration(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'livewire.inject_assets' => true,
        ]);

        $livewireConfig = require config_path('livewire.php');
        $this->assertArrayNotHasKey('asset_url', $livewireConfig);
        $this->assertArrayNotHasKey('app_url', $livewireConfig);
        $this->assertTrue($livewireConfig['inject_assets']);

        $layouts = [
            resource_path('views/layouts/app.blade.php'),
            resource_path('views/layouts/teacher.blade.php'),
            resource_path('views/layouts/student.blade.php'),
        ];

        foreach ($layouts as $layoutPath) {
            $layout = file_get_contents($layoutPath);
            $this->assertIsString($layout);
            $this->assertLessThan(strpos($layout, '</head>'), strpos($layout, '@livewireStyles'));
            $this->assertLessThan(strpos($layout, '</body>'), strpos($layout, '@livewireScripts'));
            $this->assertSame(0, preg_match('/<script[^>]+(?:alpine(?:\\.min)?\\.js|alpinejs)/i', $layout), 'Layouts must not load a second external Alpine runtime.');
        }

        $this->actingAs($this->admin);
        $this->get('/admin/academic')
            ->assertOk()
            ->assertSee('Data Akademik & Rombel', false)
            ->assertSee('wire:click="openCreateRombelModal"', false)
            ->assertSee('livewire/livewire.js');
        $this->get('/admin/users')
            ->assertOk()
            ->assertSee('wire:click="openCreateModal"', false)
            ->assertSee('livewire/livewire.js');

        $updateRoute = collect(app('router')->getRoutes())->first(
            static fn ($route) => $route->uri() === 'livewire/update' && in_array('POST', $route->methods(), true)
        );
        $this->assertNotNull($updateRoute, 'Livewire update endpoint must be registered.');
        $this->assertContains('web', $updateRoute->getAction('middleware') ?? []);

        $scriptResponse = $this->get('/livewire/livewire.js');
        $scriptResponse->assertOk();
        $this->assertStringContainsString('javascript', strtolower((string) $scriptResponse->headers->get('content-type')));
        $scriptFile = $scriptResponse->baseResponse->getFile();
        $this->assertFileExists($scriptFile->getPathname());
        $scriptContents = file_get_contents($scriptFile->getPathname());
        $this->assertIsString($scriptContents);
        $this->assertStringContainsString('Livewire', $scriptContents);

        Livewire::test(AcademicManagement::class)
            ->call('openCreateRombelModal')
            ->assertHasNoErrors()
            ->assertSet('showCreateRombelModal', true);

        Livewire::test(UserManagement::class)
            ->call('openCreateModal')
            ->assertHasNoErrors()
            ->assertSet('showCreateModal', true);
    }

    public function test_announcement_page_renders_view_markup_as_html_not_escaped_text(): void
    {
        $this->actingAs($this->admin)
            ->get('/admin/announcements')
            ->assertOk()
            ->assertSee('<div class="mx-auto max-w-5xl space-y-6 p-6 md:p-8">', false)
            ->assertSee('name="message"', false);
    }

    public function test_teacher_exam_activity_presets_and_smart_title_contract_are_available(): void
    {
        $this->assertNotEmpty(\App\Livewire\Admin\ExamManagement::activityPurposeFor('Try Out TKA'));
        $this->assertNotEmpty(\App\Livewire\Admin\ExamManagement::activityPurposeFor('Try Out AM'));

        $component = file_get_contents(app_path('Livewire/Admin/ExamManagement.php'));
        $view = file_get_contents(resource_path('views/livewire/admin/exam-management.blade.php'));

        $this->assertStringContainsString('public function updatedTitle(): void', $component);
        $this->assertStringContainsString('syncAutoExamTitle', $component);
        $this->assertStringContainsString('value="Try Out AM"', $view);
        $this->assertStringContainsString('value="Try Out TKA"', $view);
    }

    public function test_teacher_without_active_assignment_gets_onboarding_instead_of_assignment_403(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/teacher.blade.php'));
        $questionBank = file_get_contents(app_path('Livewire/Admin/QuestionBank.php'));
        $examManagement = file_get_contents(app_path('Livewire/Admin/ExamManagement.php'));

        $this->assertStringContainsString('Langkah 1: Buat Kelas Saya terlebih dahulu', $layout);
        $this->assertStringContainsString("route('teacher.assignments')", $layout);
        $this->assertStringNotContainsString('TeacherAccess::assignedSubjectIds($user) !== []', $questionBank);
        $this->assertStringNotContainsString('TeacherAccess::assignedSubjectIds($user) !== []', $examManagement);
    }

    public function test_question_editor_and_exam_modals_use_high_contrast_and_deduplicate_stem_media(): void
    {
        $questionView = file_get_contents(resource_path('views/livewire/admin/question-bank.blade.php'));
        $examView = file_get_contents(resource_path('views/livewire/admin/exam-management.blade.php'));
        $previewView = file_get_contents(resource_path('views/livewire/teacher/exam-preview.blade.php'));
        $proctorView = file_get_contents(resource_path('views/livewire/proktor/proktor-dashboard.blade.php'));

        $this->assertStringContainsString('text-slate-900">B</button>', $questionView);
        $this->assertStringContainsString('RTL Arab', $questionView);
        $this->assertStringContainsString('!str_contains((string) $q->currentVersion->stem, (string) $media->id)', $questionView);
        $this->assertStringContainsString('bg-white p-6 text-slate-900', $examView);
        $this->assertStringContainsString('border-slate-400 bg-white px-3 py-2 font-semibold text-slate-900', $examView);
        $this->assertStringContainsString('!in_array($mediaId, $inlineIds, true)', $previewView);
        $this->assertStringContainsString('Belum ada penugasan pengawasan', $proctorView);
    }

    public function test_all_portal_layouts_keep_collapsible_single_open_sidebars_and_migration_baseline(): void
    {
        foreach (['app', 'teacher', 'student'] as $layoutName) {
            $layout = file_get_contents(resource_path("views/layouts/{$layoutName}.blade.php"));
            $this->assertStringContainsString('querySelectorAll', $layout);
            $this->assertStringContainsString('sidebar', strtolower($layout));
        }

        $this->assertCount(95, glob(database_path('migrations/*.php')) ?: []);
    }

    public function test_student_exam_runner_contract_uses_web_session_authentication(): void
    {
        $routes = file_get_contents(base_path('routes/api.php'));
        $view = file_get_contents(resource_path('views/student/exams/show.blade.php'));
        $bootstrap = file_get_contents(base_path('bootstrap/app.php'));
        $layout = file_get_contents(resource_path('views/layouts/student.blade.php'));

        $this->assertStringContainsString("->middleware(['web'])", $routes);
        $this->assertStringContainsString("'X-CSRF-TOKEN': csrf", $view);
        $this->assertStringContainsString("credentials: 'same-origin'", $view);
        $this->assertStringContainsString('$middleware->statefulApi()', $bootstrap);
        $this->assertStringContainsString('id="student-sidebar-toggle"', $layout);
        $this->assertStringContainsString('student-nav-label{display:none!important}', $layout);
        $this->assertStringContainsString("group.addEventListener('toggle'", $layout);
        $studentRole = Role::query()->where('name', 'SISWA')->firstOrFail();
        $student = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $student->roles()->sync([$studentRole->id]);
        StudentProfile::forceCreate(['tenant_id' => $this->tenant->id, 'user_id' => $student->id, 'nis' => 'UAT-SISWA-01', 'nisn' => '123456789012', 'full_name' => $student->name, 'status' => 'ACTIVE']);
        $this->actingAs($student)->get('/student/exams')->assertOk()->assertSee('id="student-sidebar-toggle"', false);
        $this->actingAs($student)->get('/student/profile')->assertOk()->assertSee('id="student-sidebar-toggle"', false);
        $this->actingAs($student)->postJson('/api/v1/exams/999999/attempts')->assertNotFound();
    }

}
