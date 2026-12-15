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
use App\Models\TeacherProfile;
use App\Services\RolePermissionBootstrapper;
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
        $this->assertStringContainsString("env('TRUSTED_PROXIES', '*')", $bootstrap);
        $this->assertStringContainsString('at: $trustedProxies', $bootstrap);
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

            if ($account['role'] === 'PENGAWAS_MADRASAH') {
                $component->set('nip', '198801012010011205');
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
            'timezone' => SchoolProfile::TIMEZONE_WITA,
            'status' => 'ACTIVE',
        ]);

        $additionalInfo = json_decode(
            (string) DB::table('school_profiles')->value('additional_info'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $this->assertSame('Catatan UAT', $additionalInfo['text'] ?? null);
        $this->assertArrayHasKey('principal_nip', $additionalInfo);
        $this->assertArrayHasKey('letterhead', $additionalInfo);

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
        StudentProfile::forceCreate(['tenant_id' => $this->tenant->id, 'user_id' => $student->id, 'nis' => 'UAT-SISWA-01', 'nisn' => '1234567890', 'full_name' => $student->name, 'status' => 'ACTIVE']);
        $this->actingAs($student)->get('/student/exams')->assertOk()->assertSee('id="student-sidebar-toggle"', false);
        $this->actingAs($student)->get('/student/profile')->assertOk()->assertSee('id="student-sidebar-toggle"', false);
        $this->actingAs($student)->postJson('/api/v1/exams/999999/attempts')->assertNotFound();
    }


    public function test_student_can_start_exam_with_real_assignment_roster_web_session_and_device_binding(): void
    {
        $fixture = $this->createStudentExamFixture();
        $this->actingAs($fixture['student'], 'web')
            ->withSession(['_token' => str_repeat('a', 40)])
            ->withHeader('X-Device-Binding-ID', (string) \Illuminate\Support\Str::uuid())
            ->postJson('/api/v1/exams/'.$fixture['exam']->id.'/attempts')
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'IN_PROGRESS');

        $attempt = \App\Models\ExamAttempt::query()->where('exam_id', $fixture['exam']->id)->firstOrFail();
        $this->assertSame('WEB_SESSION', $attempt->auth_session_type);
        $this->assertNotEmpty($attempt->auth_session_hash);
        $this->assertNotEmpty($attempt->device_fingerprint);
        $this->assertDatabaseHas('device_leases', [
            'tenant_id' => $this->tenant->id,
            'exam_attempt_id' => $attempt->id,
            'status' => 'ACTIVE',
        ]);
    }

    public function test_student_exam_tabs_filter_and_database_pagination_are_available(): void
    {
        $fixture = $this->createStudentExamFixture();
        for ($index = 1; $index <= 10; $index++) {
            $this->createExamForStudent($fixture, 'UAT Ujian Aktif '.$index, 'PUBLISHED');
        }
        $history = $this->createExamForStudent($fixture, 'UAT Riwayat Selesai', 'CLOSED');

        $activePage = $this->actingAs($fixture['student'], 'web')
            ->get('/student/exams')
            ->assertOk()
            ->assertSee('Ujian Aktif &amp; Terjadwal', false)
            ->assertSee('Riwayat &amp; Selesai', false)
            ->assertDontSee('UAT Riwayat Selesai');
        $this->assertSame(10, substr_count($activePage->getContent(), '<article class="student-exam-card">'));

        $secondPage = $this->get('/student/exams?page=2')->assertOk();
        $this->assertSame(1, substr_count($secondPage->getContent(), '<article class="student-exam-card">'));

        $this->get('/student/exams?tab=history')
            ->assertOk()
            ->assertSee('UAT Riwayat Selesai')
            ->assertDontSee('UAT Ujian Aktif 1');

        $this->assertSame(95, count(glob(database_path('migrations/*.php')) ?: []));
        $this->assertDatabaseHas('exam_participants', [
            'exam_id' => $history->id,
            'user_id' => $fixture['student']->id,
        ]);
    }

    public function test_student_exam_banner_and_profile_show_avatar_bio_status_and_contrasted_remove_button(): void
    {
        $fixture = $this->createStudentExamFixture();
        $avatarPath = 'tenants/'.$this->tenant->id.'/avatars/'.\Illuminate\Support\Str::uuid().'.jpg';
        $avatarFile = app()->storagePath('app/public/'.$avatarPath);
        if (!is_dir(dirname($avatarFile))) mkdir(dirname($avatarFile), 0750, true);
        file_put_contents($avatarFile, base64_decode('/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////2wBDAf//////////////////////////////////////////////////////////////////////////////////////wAARCAABAAEDASIAAhEBAxEB/8QAFQABAQAAAAAAAAAAAAAAAAAAAAX/xAAUEAEAAAAAAAAAAAAAAAAAAAAA/8QAFQEBAQAAAAAAAAAAAAAAAAAAAAX/xAAUEQEAAAAAAAAAAAAAAAAAAAAA/9oADAMBAAIRAxEAPwCdABmX/9k='));
        $fixture['student']->forceFill([
            'avatar_path' => $avatarPath,
            'bio_status' => 'Siap mengikuti asesmen hari ini.',
        ])->save();

        $this->actingAs($fixture['student'], 'web')
            ->get('/student/exams')
            ->assertOk()
            ->assertSee('Siap mengikuti asesmen hari ini.')
            ->assertSee($avatarPath);

        $this->get('/student/profile')
            ->assertOk()
            ->assertSee('Siap mengikuti asesmen hari ini.')
            ->assertSee('storage/'.$avatarPath)
            ->assertSee('Hapus foto profil')
            ->assertSee('bg-rose-50 px-3 py-2 text-sm font-semibold text-rose-700 border border-rose-200 hover:bg-rose-100', false);

        @unlink($avatarFile);
        @rmdir(dirname($avatarFile));
        @rmdir(dirname(dirname($avatarFile)));
        @rmdir(dirname(dirname(dirname($avatarFile))));
    }

    /**
     * Complete tenant-local assignment fixture with immutable exam context.
     * Roster membership is a real rombel_student row; no roster mock is used.
     */
    private function createStudentExamFixture(): array
    {
        $studentRole = Role::query()->where('name', 'SISWA')->firstOrFail();
        $student = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $student->roles()->sync([$studentRole->id]);
        \App\Models\LocalInstallationIdentity::create([
            'tenant_id' => $this->tenant->id,
            'installation_id' => (string) \Illuminate\Support\Str::uuid(),
            'key_id' => 'uat-installation-key',
            'public_key' => 'uat-public-key',
            'encrypted_private_key' => 'uat-encrypted-private-key',
            'key_fingerprint' => hash('sha256', 'uat-public-key'),
            'registered_domain' => 'cbt.test',
            'product_code' => (string) config('license.product_code', 'CBT-MADRASAH'),
            'product_version' => 'test',
        ]);

        $studentProfile = StudentProfile::forceCreate([
            'tenant_id' => $this->tenant->id,
            'user_id' => $student->id,
            'nis' => 'UAT-SISWA-'.\Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(5)),
            'nisn' => '1234567890',
            'full_name' => $student->name,
            'status' => 'ACTIVE',
        ]);

        $teacherRole = Role::query()->where('name', 'GURU')->firstOrFail();
        $teacher = User::factory()->create(['tenant_id' => $this->tenant->id, 'is_active' => true]);
        $teacher->roles()->sync([$teacherRole->id]);
        $teacherNik = '317401010190'.str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT);
        $teacherProfile = \App\Models\TeacherProfile::create([
            'user_id' => $teacher->id,
            'employment_status' => 'HONORER',
            'nik' => $teacherNik,
            'employee_identifier' => $teacherNik,
            'full_name' => 'Guru Integrasi UAT',
        ]);

        $curriculum = \App\Models\Curriculum::factory()->create();
        $phase = \App\Models\Phase::factory()->create(['curriculum_id' => $curriculum->id]);
        $grade = \App\Models\GradeLevel::factory()->create(['phase_id' => $phase->id, 'level' => 5]);
        $year = \App\Models\AcademicYear::factory()->create(['name' => '2026/2027']);
        $semester = \App\Models\Semester::create([
            'academic_year_id' => $year->id,
            'term' => 'GANJIL',
            'is_active' => true,
        ]);
        $subject = \App\Models\Subject::factory()->create(['name' => 'Matematika UAT']);
        $rombel = \App\Models\Rombel::factory()->create([
            'academic_year_id' => $year->id,
            'grade_level_id' => $grade->id,
            'name' => 'V-A-UAT-'.\Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(4)),
        ]);
        $assignment = \App\Models\TeacherSubjectAssignment::create([
            'teacher_profile_id' => $teacherProfile->id,
            'subject_id' => $subject->id,
            'rombel_id' => $rombel->id,
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'status' => 'ACTIVE',
            'starts_at' => now()->subDay()->toDateString(),
            'ends_at' => now()->addMonth()->toDateString(),
            'created_by' => $teacher->id,
        ]);

        DB::table('rombel_student')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'rombel_id' => $rombel->id,
            'student_id' => $studentProfile->id,
            'membership_status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $assessment = \App\Models\Assessment::create([
            'academic_year_id' => $year->id,
            'semester_id' => $semester->id,
            'subject_id' => $subject->id,
            'title' => 'Asesmen Integrasi UAT',
            'assessment_type' => 'SUMMATIVE',
            'status' => 'PUBLISHED',
            'created_by' => $teacher->id,
        ]);
        $assignmentSnapshot = [
            'id' => (string) $assignment->id,
            'subject_id' => (string) $subject->id,
            'academic_year_id' => (string) $year->id,
            'semester_id' => (string) $semester->id,
            'rombel_id' => (string) $rombel->id,
            'rombel_name' => $rombel->name,
            'grade' => ['level' => (int) $grade->level],
            'phase' => ['code' => (string) $phase->code],
        ];
        $exam = \App\Models\Exam::create([
            'assessment_id' => $assessment->id,
            'title' => 'UAT Exam '.\Illuminate\Support\Str::upper(\Illuminate\Support\Str::random(6)),
            'instructions' => 'Kerjakan dengan tertib.',
            'status' => 'PUBLISHED',
            'duration_seconds' => 3600,
            'start_at' => now()->subMinutes(5),
            'end_at' => now()->addHour(),
            'timezone' => 'Asia/Jakarta',
            'attempt_limit' => 1,
            'require_token' => false,
            'created_by' => $teacher->id,
            'published_at' => now()->subMinutes(5),
            'locked_at' => now()->subMinutes(5),
            'assessment_context_snapshot' => [
                'assignment' => $assignmentSnapshot,
                'captured_at' => now()->toIso8601String(),
            ],
        ]);
        $participant = \App\Models\ExamParticipant::create([
            'exam_id' => $exam->id,
            'user_id' => $student->id,
            'status' => 'ELIGIBLE',
            'roster_snapshot' => [
                'rombel_id' => (string) $rombel->id,
                'rombel_name' => $rombel->name,
                'academic_year_id' => (string) $year->id,
                'captured_at' => now()->toIso8601String(),
                'source' => 'EXAM_ASSIGNMENT_SNAPSHOT',
            ],
        ]);

        return compact('student', 'studentProfile', 'teacher', 'teacherProfile', 'curriculum', 'phase', 'grade', 'year', 'semester', 'subject', 'rombel', 'assignment', 'assessment', 'exam', 'participant');
    }

    private function createExamForStudent(array $fixture, string $title, string $status): \App\Models\Exam
    {
        $exam = \App\Models\Exam::create([
            'assessment_id' => $fixture['assessment']->id,
            'title' => $title,
            'instructions' => 'Ujian UAT.',
            'status' => $status,
            'duration_seconds' => 1800,
            'start_at' => now()->subMinutes(5),
            'end_at' => $status === 'CLOSED' ? now()->subMinute() : now()->addHour(),
            'timezone' => 'Asia/Jakarta',
            'attempt_limit' => 1,
            'require_token' => false,
            'created_by' => $fixture['teacher']->id,
            'published_at' => now()->subMinutes(5),
            'locked_at' => now()->subMinutes(5),
            'assessment_context_snapshot' => $fixture['exam']->assessment_context_snapshot,
        ]);
        \App\Models\ExamParticipant::create([
            'exam_id' => $exam->id,
            'user_id' => $fixture['student']->id,
            'status' => 'ELIGIBLE',
            'roster_snapshot' => [
                'rombel_id' => (string) $fixture['rombel']->id,
                'rombel_name' => $fixture['rombel']->name,
                'academic_year_id' => (string) $fixture['year']->id,
                'source' => 'EXAM_ASSIGNMENT_SNAPSHOT',
            ],
        ]);

        return $exam;
    }


    public function test_academic_management_bootstraps_default_year_catalog_and_initial_ganjil_period(): void
    {
        Livewire::actingAs($this->admin)->test(AcademicManagement::class)->assertOk();

        $this->assertSame(9, \App\Models\AcademicYear::query()->count());
        $this->assertSame(18, \App\Models\Semester::query()->count());

        $activeYear = \App\Models\AcademicYear::query()->where('is_active', true)->firstOrFail();
        $activeSemester = \App\Models\Semester::query()->where('is_active', true)->firstOrFail();

        $this->assertSame('2026/2027', $activeYear->name);
        $this->assertSame((string) $activeYear->id, (string) $activeSemester->academic_year_id);
        $this->assertSame('GANJIL', $activeSemester->term);
        $this->assertDatabaseHas('academic_years', ['name' => '2034/2035']);
        $this->assertDatabaseHas('semesters', ['academic_year_id' => $activeYear->id, 'term' => 'GENAP']);
    }

    public function test_mass_promotion_target_dropdown_only_lists_the_next_academic_year(): void
    {
        $sourceYear = \App\Models\AcademicYear::create(['name' => '2026/2027', 'is_active' => false]);
        $nextYear = \App\Models\AcademicYear::create(['name' => '2027/2028', 'is_active' => false]);
        $grade = \App\Models\GradeLevel::factory()->create();

        $source = \App\Models\Rombel::factory()->create([
            'name' => 'UAT-SOURCE-2026',
            'academic_year_id' => $sourceYear->id,
            'grade_level_id' => $grade->id,
        ]);
        $sameYearTarget = \App\Models\Rombel::factory()->create([
            'name' => 'UAT-SAME-YEAR-2026',
            'academic_year_id' => $sourceYear->id,
            'grade_level_id' => $grade->id,
        ]);
        $nextYearTarget = \App\Models\Rombel::factory()->create([
            'name' => 'UAT-NEXT-YEAR-2027',
            'academic_year_id' => $nextYear->id,
            'grade_level_id' => $grade->id,
        ]);

        $component = Livewire::actingAs($this->admin)
            ->test(\App\Livewire\Admin\StudentLifecycleManager::class)
            ->call('setTab', 'promote')
            ->set('sourceRombelId', $source->id);

        $html = $component->html();
        $targetStart = strpos($html, 'id="targetRombelId"');
        $this->assertNotFalse($targetStart, 'Promotion target dropdown must be rendered.');

        $targetEnd = strpos($html, '</select>', $targetStart);
        $this->assertNotFalse($targetEnd, 'Promotion target dropdown must be closed.');
        $targetSelect = substr($html, $targetStart, $targetEnd - $targetStart);

        $this->assertStringContainsString('UAT-NEXT-YEAR-2027', $targetSelect);
        $this->assertStringNotContainsString('UAT-SAME-YEAR-2026', $targetSelect);
    }

    public function test_license_status_replaces_example_registered_domain_with_actual_request_host(): void
    {
        $identity = LocalInstallationIdentity::create([
            'tenant_id' => $this->tenant->id,
            'installation_id' => (string) \Illuminate\Support\Str::uuid(),
            'key_id' => 'uat-license-domain-key',
            'public_key' => 'uat-license-domain-public',
            'encrypted_private_key' => 'uat-license-domain-encrypted',
            'key_fingerprint' => hash('sha256', 'uat-license-domain-public'),
            'registered_domain' => 'domain-madrasah-anda.sch.id',
            'product_code' => (string) config('license.product_code', 'CBT-MADRASAH'),
            'product_version' => 'test',
        ]);

        $this->actingAs($this->admin)
            ->get('http://madrasah-uat.example.test/license/status')
            ->assertOk()
            ->assertSee('madrasah-uat.example.test');

        $this->assertDatabaseHas('local_installation_identities', [
            'id' => $identity->id,
            'registered_domain' => 'madrasah-uat.example.test',
        ]);
    }

    public function test_teacher_curriculum_codes_and_statuses_are_normalized_for_teacher_facing_views(): void
    {
        $service = app(\App\Services\TeacherPortal\TeacherCurriculumContextService::class);

        $this->assertSame(
            $service->normalizeOfficialCode('ALQURAN_HADIS'),
            $service->normalizeOfficialCode('AL_QURAN_HADIS')
        );
        $this->assertSame('Kurikulum Terpetakan', $service->statusLabel('READY'));
        $this->assertSame('Menunggu Pemetaan Kurikulum', $service->statusLabel('CP_REGISTRY_PENDING'));

        $learningView = file_get_contents(resource_path('views/livewire/teacher/portal-learning.blade.php'));
        $materialView = file_get_contents(resource_path('views/livewire/teacher/teacher-material-management.blade.php'));

        $this->assertIsString($learningView);
        $this->assertIsString($materialView);
        $this->assertStringNotContainsString('CP_REGISTRY_PENDING', $learningView);
        $this->assertStringNotContainsString('CP_REGISTRY_PENDING', $materialView);
        $this->assertStringContainsString('status_label', $learningView);
        $this->assertStringContainsString('status_label', $materialView);
        $this->assertStringContainsString('bg-white', $learningView);
        $this->assertStringContainsString('text-slate-900', $learningView);
        $this->assertStringContainsString('bg-white', $materialView);
        $this->assertStringContainsString('text-slate-900', $materialView);
    }


    public function test_pengawas_can_download_combined_pkg_pdf_excel_and_pkkm_zip(): void
    {
        $school = SchoolProfile::create([
            'name' => 'Madrasah Pengujian Ekspor',
            'nsm' => '918273645121',
            'npsn' => '91827365',
            'status' => 'ACTIVE',
            'migration_source_id' => (string) \Illuminate\Support\Str::uuid(),
        ]);
        app(RolePermissionBootstrapper::class)->bootstrap();
        $pengawasRole = Role::query()->where('name', 'PENGAWAS_MADRASAH')->firstOrFail();
        $pengawas = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
            'name' => 'Pengawas Ekspor Uji',
        ]);
        $pengawas->roles()->sync([$pengawasRole->id]);
        $school->setSupervisorProfile((string) $pengawas->id, '198801012010011205', 'ASN');
        $school->save();

        $this->actingAs($pengawas)->get('/account/profile')->assertOk()
            ->assertSee('ASN (PNS)')->assertSee('NIP Pengawas (ASN)')
            ->assertDontSee('Non-ASN');
        $dashboard = app(\App\Livewire\Kamad\KamadDashboard::class);
        $dashboard->mount();
        $pdf = $dashboard->downloadTeacherPerformancePdf();
        $this->assertStringContainsString('rapor-kinerja-seluruh-guru.pdf', (string) $pdf->headers->get('content-disposition'));
        $excel = $dashboard->downloadTeacherPerformanceExcel();
        $this->assertStringContainsString('rekap-pkg-evaluasi.xlsx', (string) $excel->headers->get('content-disposition'));
        $emptyZip = $dashboard->downloadPkkmEvidenceZip();
        $this->assertNull($emptyZip, 'Empty PKKM bundles must show a friendly notice instead of HTTP 422.');
        $this->assertSame('Belum ada dokumen ujian yang tersedia untuk dibundel ke file ZIP.', session('zip-warning'));

        \\App\\Models\\Exam::factory()->create(['status' => 'CLOSED', 'locked_at' => now()]);
        $zip = $dashboard->downloadPkkmEvidenceZip();
        $this->assertSame(200, $zip->getStatusCode());
        $this->assertStringContainsString('bundel-bukti-fisik-pkkm.zip', (string) $zip->headers->get('content-disposition'));
    }

    public function test_all_portal_browser_titles_use_madrasah_identity_without_laravel_fallback(): void
    {
        foreach (['app', 'teacher', 'student'] as $portal) {
            $layout = file_get_contents(resource_path('views/layouts/'.$portal.'.blade.php'));
            $this->assertIsString($layout);
            preg_match('/<title>(.*?)<\/title>/s', $layout, $matches);
            $this->assertNotEmpty($matches[1] ?? null, 'Every portal layout must define a browser title.');
            $this->assertStringNotContainsString('Laravel', $matches[1]);
            $this->assertStringContainsString('$title ?? $pageTitle ??', $matches[1]);
            $this->assertStringContainsString('$schoolProfile->school_name ??', $matches[1]);
        }
    }

    public function test_admin_kamad_and_pengawas_can_manage_their_own_account_profile(): void
    {
        foreach (['ADMIN_MADRASAH', 'KAMAD', 'PENGAWAS_MADRASAH'] as $index => $roleName) {
            $role = Role::query()->where('name', $roleName)->firstOrFail();
            $user = User::factory()->create([
                'tenant_id' => $this->tenant->id,
                'is_active' => true,
                'password' => \Illuminate\Support\Facades\Hash::make('Old-Account-Password-2026'),
            ]);
            $user->roles()->sync([$role->id]);

            $profileResponse = $this->actingAs($user)->get('/account/profile')
                ->assertOk()
                ->assertSee('Profil Akun Saya')
                ->assertSee('Nama Lengkap')
                ->assertSee('Status Singkat')
                ->assertSee('Ubah Password');
            if ($roleName === 'PENGAWAS_MADRASAH') {
                $profileResponse->assertSee('ASN (PNS)')->assertSee('NIP Pengawas (ASN)')
                    ->assertDontSee('Non-ASN')->assertDontSee('Opsional — isi jika ASN');
            } elseif ($roleName === 'KAMAD') {
                $profileResponse->assertSee('ASN')->assertSee('Non-ASN')
                    ->assertSee('NIP (Opsional — isi jika ASN)');
            }

            $newName = 'Operator Profil '.$roleName;
            $newEmail = strtolower($roleName).'.profile@example.test';
            $profileUpdate = [
                'name' => $newName,
                'email' => $newEmail,
                'bio_status' => 'Siap melayani madrasah.',
            ];
            if ($roleName === 'PENGAWAS_MADRASAH') {
                $profileUpdate['nip'] = '198801012010011205';
            }
            $this->put('/account/profile', $profileUpdate)->assertRedirect(route('account.profile'));

            $user->refresh();
            $this->assertSame($newName, $user->name);
            $this->assertSame($newEmail, $user->email);
            $this->assertSame('Siap melayani madrasah.', $user->bio_status);

            $this->put('/account/profile/password', [
                'current_password' => 'Old-Account-Password-2026',
                'password' => 'New-Account-Password-2026',
                'password_confirmation' => 'New-Account-Password-2026',
            ])->assertRedirect(route('account.profile'));

            $this->assertTrue(\Illuminate\Support\Facades\Hash::check('New-Account-Password-2026', $user->fresh()->password));
        }
    }

    public function test_curriculum_operator_views_hide_developer_notes_and_raw_statuses_and_teacher_menu_is_not_duplicated(): void
    {
        $curriculumPermission = Permission::firstOrCreate(
            ['name' => 'curriculum.view'],
            ['label' => 'Lihat CP dan TP Kurikulum']
        );
        $this->admin->roles()->where('name', 'ADMIN_MADRASAH')->firstOrFail()
            ->permissions()->syncWithoutDetaching([$curriculumPermission->id]);

        $this->actingAs($this->admin)->get('/admin/curriculum')
            ->assertOk()
            ->assertDontSee('Rekomendasi Struktur Penyimpanan')
            ->assertDontSee('METADATA_VERIFIED')
            ->assertSee('Fase A')
            ->assertSee('Mata Pelajaran');

        $this->get('/admin/curriculum/registry')
            ->assertOk()
            ->assertDontSee('Rekomendasi Struktur Penyimpanan')
            ->assertDontSee('METADATA_VERIFIED')
            ->assertSee('Mapel Muatan Lokal / Mulok')
            ->assertSee('Kurikulum Nasional')
            ->assertSee('Dasar Regulasi');

        $teacherLayout = file_get_contents(resource_path('views/layouts/teacher.blade.php'));
        $this->assertIsString($teacherLayout);
        $this->assertStringContainsString('Perangkat Kurikulum (CP, TP & ATP)', $teacherLayout);
        $this->assertStringContainsString('Materi & Topik Pembelajaran', $teacherLayout);
        $this->assertSame(0, substr_count($teacherLayout, '> Pembelajaran</a>'));
        $this->assertSame(0, substr_count($teacherLayout, 'Kurikulum & Akademik'));
        $this->assertSame(95, count(glob(database_path('migrations/*.php')) ?: []));
    }

}
