<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use App\Http\Controllers\AuthWebController;
use App\Http\Controllers\WebAuthnPasskeyController;
use App\Http\Controllers\StudentExamController;
use App\Livewire\Teacher\ResultList;
use App\Livewire\Teacher\ResultDetail;
use App\Livewire\Admin\UserManagement;
use App\Livewire\Admin\StudentImport;
use App\Livewire\Admin\TeacherImport;
use App\Livewire\Admin\StudentRombelManagement;
use App\Livewire\Admin\AcademicManagement;
use App\Livewire\Admin\RombelDetail;
use App\Livewire\Admin\TeacherSubjectAssignmentManagement;
use App\Livewire\Admin\CurriculumRegistryManagement;
use App\Livewire\Admin\CurriculumManagement;
use App\Livewire\Admin\ProctorAssignmentManagement;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\StudentAttemptRecovery;
use App\Livewire\Admin\StudentLifecycleManager;
use App\Livewire\Admin\TenantProfileManagement;
use App\Livewire\Admin\TenantBrandingAssetsManagement;
use App\Livewire\Shared\PublicUserProfilePage;
use App\Livewire\Student\StudentMyClassesPage;
use App\Livewire\Student\StudentGradeRecapPage;
use App\Livewire\Kamad\KamadDashboard;

Route::get('/', [AuthWebController::class, 'showLoginForm'])->name('home');
Route::view('/system-status', 'welcome')->name('system-status');

Route::get('/login', [AuthWebController::class, 'showLoginForm'])->name('login');
Route::post('/login', [AuthWebController::class, 'login']);
Route::post('/logout', [AuthWebController::class, 'logout'])->name('logout');
Route::post('/auth/logout', [AuthWebController::class, 'logout']);

Route::middleware(['guest', 'throttle:20,1'])->group(function (): void {
    Route::post('/passkeys/login/options', [WebAuthnPasskeyController::class, 'authenticationOptions'])->name('passkeys.login.options');
    Route::post('/passkeys/login', [WebAuthnPasskeyController::class, 'authenticate'])->name('passkeys.login');
});

Route::middleware(['auth', 'active.user'])->group(function (): void {
    Route::post('/passkeys/register/options', [WebAuthnPasskeyController::class, 'registrationOptions'])->name('passkeys.register.options');
    Route::post('/passkeys/register', [WebAuthnPasskeyController::class, 'register'])->name('passkeys.register');
    Route::delete('/passkeys/{passkey}', [WebAuthnPasskeyController::class, 'destroy'])->name('passkeys.destroy');
});
Route::get('/license/status', \App\Http\Controllers\LicenseStatusController::class)->middleware(['auth', 'active.user', 'tenant'])->name('license.status');
Route::post('/license/refresh', [\App\Http\Controllers\LicenseStatusController::class, 'refresh'])->middleware(['auth', 'active.user', 'tenant', 'throttle:5,1'])->name('license.refresh');

// Web Installer Wizard Routes
Route::middleware(['prevent_reinstall', 'installer_bootstrap'])->prefix('install')->name('installer.')->group(function () {
    Route::get('/authorize', [\App\Http\Controllers\InstallerController::class, 'authorizeForm'])->name('authorize.form');
    Route::post('/authorize', [\App\Http\Controllers\InstallerController::class, 'authorizeBootstrap'])->middleware('throttle:5,1')->name('authorize');
    Route::get('/', [\App\Http\Controllers\InstallerController::class, 'index'])->name('index');
    Route::get('/requirements', [\App\Http\Controllers\InstallerController::class, 'requirements'])->name('requirements');
    Route::get('/database', [\App\Http\Controllers\InstallerController::class, 'database'])->name('database');
    Route::post('/database/test', [\App\Http\Controllers\InstallerController::class, 'testDatabase'])->name('database.test');
    Route::post('/database/save', [\App\Http\Controllers\InstallerController::class, 'saveDatabase'])->name('database.save');
    Route::get('/migrations', [\App\Http\Controllers\InstallerController::class, 'migrations'])->name('migrations');
    Route::post('/migrations/run', [\App\Http\Controllers\InstallerController::class, 'runMigrations'])->name('migrations.run');
    Route::post('/migrations/batch', [\App\Http\Controllers\InstallerController::class, 'migrationBatch'])->middleware('throttle:60,1')->name('migrations.batch');
    Route::get('/admin', [\App\Http\Controllers\InstallerController::class, 'admin'])->name('admin');
    Route::post('/admin/save', [\App\Http\Controllers\InstallerController::class, 'saveAdmin'])->name('admin.save');
    Route::get('/license', [\App\Http\Controllers\InstallerController::class, 'license'])->name('license');
    Route::post('/license/activate', [\App\Http\Controllers\InstallerController::class, 'activateLicense'])->middleware('throttle:5,1')->name('license.activate');
    Route::post('/license/refresh', [\App\Http\Controllers\InstallerController::class, 'refreshLicense'])->middleware('throttle:10,1')->name('license.refresh');
    Route::get('/complete', [\App\Http\Controllers\InstallerController::class, 'complete'])->name('complete');
    Route::post('/finalize', [\App\Http\Controllers\InstallerController::class, 'finalize'])->name('finalize');
});

Route::get('/exams/{exam}/monitoring', function (\App\Models\Exam $exam) {
    abort_unless(auth()->user()->can('monitor', $exam), 403, 'Anda tidak memiliki izin untuk mengakses monitoring ujian ini.');
    return view('monitoring.dashboard', ['examId' => $exam->id]);
})->middleware(['auth', 'active.user', 'license'])->name('exams.monitoring');

Route::middleware(['auth', 'active.user', 'license'])->prefix('student')->name('student.')->group(function () {
    Route::get('/exams', [StudentExamController::class, 'index'])->name('exams.index');
    Route::get('/profile', \App\Livewire\Student\StudentProfilePage::class)->name('profile');
    Route::get('/rekap-nilai', StudentGradeRecapPage::class)->name('grades.index');
    Route::get('/kelas-saya', StudentMyClassesPage::class)->name('classes.index');
    Route::get('/kelas-saya/{subject}', StudentMyClassesPage::class)->name('classes.show');
    Route::get('/pengguna/{user}/profil', PublicUserProfilePage::class)->name('users.public-profile');
    Route::get('/exams/{exam}', [StudentExamController::class, 'show'])->name('exams.show');
    Route::get('/results/{attempt}', [StudentExamController::class, 'result'])->name('results.show');
});

Route::middleware(['auth', 'active.user', 'license'])->group(function () {
    // Dedicated dashboards. Each Livewire component enforces its own exact-role boundary.
    Route::get('/admin/dashboard', Dashboard::class)->name('admin.dashboard');
    Route::get('/kamad/dashboard', KamadDashboard::class)->name('kamad.dashboard');
    Route::get('/admin/student-attempt-recovery', StudentAttemptRecovery::class)->name('admin.student-attempt-recovery');
    Route::get('/admin/student-lifecycle', StudentLifecycleManager::class)->name('admin.student-lifecycle');
    Route::get('/admin/school-profile', TenantProfileManagement::class)->name('admin.school-profile');
    Route::get('/admin/branding-assets', TenantBrandingAssetsManagement::class)->name('admin.branding-assets');

    // Admin Operational Routes
    Route::get('/admin/users', UserManagement::class);
    Route::get('/admin/students/import', StudentImport::class)->name('admin.students.import');
    Route::get('/admin/students/import/template.xlsx', fn () => app(StudentImport::class)->downloadXlsxTemplate())->name('admin.students.import.template.xlsx');
    Route::get('/admin/students/import/template.csv', fn () => app(StudentImport::class)->downloadCsvTemplate())->name('admin.students.import.template.csv');
    Route::get('/admin/teachers/import', TeacherImport::class)->name('admin.teachers.import');
    Route::get('/admin/rombel-students', StudentRombelManagement::class);
    Route::get('/admin/academic', AcademicManagement::class);
    Route::get('/admin/academic/rombels/{rombel}', RombelDetail::class)->name('admin.academic.rombels.show');
    Route::get('/admin/teacher-assignments', TeacherSubjectAssignmentManagement::class)->name('admin.teacher-assignments');
    Route::get('/admin/curriculum', CurriculumManagement::class)->name('admin.curriculum');
    Route::get('/admin/curriculum/registry', CurriculumRegistryManagement::class)->name('admin.curriculum.registry');
    Route::get('/admin/proctor-assignments', ProctorAssignmentManagement::class)->name('admin.proctor-assignments');

    Route::middleware(\App\Http\Middleware\EnsureTeacherPortalAccess::class)
        ->prefix('guru')
        ->name('teacher.')
        ->group(function (): void {
            Route::get('/exams/{exam}/preview', \App\Http\Controllers\Teacher\ExamPreviewController::class)->name('exams.preview');
            Route::get('/exams/{exam}/results', ResultList::class)->name('exams.results');
            Route::get('/exams/{exam}/results/{attempt}', ResultDetail::class)->name('exams.results.detail');
            Route::get('/exams/{exam}/export/excel', [\App\Http\Controllers\Api\V1\ReportController::class, 'exportExcel'])->name('exams.export.excel');
            Route::get('/exams/{exam}/export/pdf', [\App\Http\Controllers\Api\V1\ReportController::class, 'exportPdf'])->name('exams.export.pdf');
            Route::get('/students/{student}/export/pdf', [\App\Http\Controllers\Api\V1\ReportController::class, 'exportStudentPdf'])->name('students.export.pdf');
            Route::get('/exams/{exam}/analytics', \App\Livewire\Teacher\AnalyticsDashboard::class)->name('exams.analytics');
            Route::get('/exams/{exam}/analytics/items', \App\Livewire\Teacher\ItemAnalysis::class)->name('exams.analytics.items');
        });
});


$announcementManager = static function (): void {
    $user = auth()->user();
    abort_unless($user && ($user->hasExactRole('ADMIN_MADRASAH') || $user->hasExactRole('KAMAD') || $user->hasExactRole('PENGAWAS_MADRASAH')), 403);
};
$announcementIndex = static function () use ($announcementManager) {
    $announcementManager();
    $content = view('announcements.manage', [
        'announcements' => \App\Models\Announcement::query()->latest()->get(),
        'isKamad' => auth()->user()->hasExactRole('KAMAD'),
        'portalTitle' => auth()->user()->hasExactRole('PENGAWAS_MADRASAH') ? 'Pengawas Madrasah' : 'Kepala Madrasah',
    ]);

    return view('layouts.app', ['slot' => new HtmlString($content->render())]);
};
$announcementStore = static function (\Illuminate\Http\Request $request) use ($announcementManager) {
    $announcementManager();
    $data = $request->validate(['message' => ['required', 'string', 'max:1000'], 'target_audience' => ['required', 'string', 'in:ALL,GURU,SISWA'], 'is_active' => ['nullable', 'boolean']]);
    \App\Models\Announcement::query()->create([
        'message' => trim($data['message']),
        'target_audience' => $data['target_audience'],
        'is_active' => $request->boolean('is_active'),
        'created_by' => auth()->id(),
    ]);
    return redirect()->back()->with('status', 'Pengumuman berhasil ditambahkan.');
};
$announcementUpdate = static function (\Illuminate\Http\Request $request, string $announcement) use ($announcementManager) {
    $announcementManager();
    $data = $request->validate(['message' => ['required', 'string', 'max:1000'], 'target_audience' => ['required', 'string', 'in:ALL,GURU,SISWA']]);
    $item = \App\Models\Announcement::query()->findOrFail($announcement);
    $item->update(['message' => trim($data['message']), 'target_audience' => $data['target_audience']]);
    return redirect()->back()->with('status', 'Pengumuman berhasil diperbarui.');
};
$announcementToggle = static function (string $announcement) use ($announcementManager) {
    $announcementManager();
    $item = \App\Models\Announcement::query()->findOrFail($announcement);
    $item->update(['is_active' => !$item->is_active]);
    return redirect()->back()->with('status', 'Status pengumuman berhasil diperbarui.');
};
$announcementDelete = static function (string $announcement) use ($announcementManager) {
    $announcementManager();
    \App\Models\Announcement::query()->findOrFail($announcement)->delete();
    return redirect()->back()->with('status', 'Pengumuman berhasil dihapus.');
};
foreach (['admin' => 'admin', 'kamad' => 'kamad'] as $portal => $prefix) {
    Route::get('/'.$portal.'/announcements', $announcementIndex)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements');
    Route::post('/'.$portal.'/announcements', $announcementStore)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements.store');
    Route::put('/'.$portal.'/announcements/{announcement}', $announcementUpdate)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements.update');
    Route::post('/'.$portal.'/announcements/{announcement}/toggle', $announcementToggle)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements.toggle');
    Route::delete('/'.$portal.'/announcements/{announcement}', $announcementDelete)->middleware(['auth', 'active.user', 'license'])->name($prefix.'.announcements.delete');
}

require __DIR__.'/teacher.php';
