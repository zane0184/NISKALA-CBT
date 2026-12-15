<?php

use App\Http\Middleware\EnsureTeacherPortalAccess;
use App\Livewire\Teacher\TeacherDashboard;
use App\Livewire\Teacher\TeacherAssignmentsPage;
use App\Livewire\Teacher\TeacherLearning;
use App\Livewire\Teacher\TeacherMaterialManagement;
use App\Livewire\Teacher\TeacherProfilePage;
use App\Livewire\Shared\PublicUserProfilePage;
use App\Livewire\Admin\QuestionBank;
use App\Livewire\Teacher\QuestionDocxImport;
use App\Livewire\Teacher\QuestionDocxImportRepair;
use App\Livewire\Admin\ExamManagement;
use App\Livewire\Proktor\ProktorDashboard;
use App\Http\Controllers\Teacher\TeacherQuestionMediaController;
use App\Http\Controllers\Teacher\DocxImagePreviewController;
use App\Http\Controllers\Api\V1\MediaController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'active.user', 'license', EnsureTeacherPortalAccess::class])
    ->prefix('guru')
    ->name('teacher.')
    ->group(function (): void {
        Route::get('/dashboard', TeacherDashboard::class)->name('dashboard');
        Route::get('/penugasan', TeacherAssignmentsPage::class)->name('assignments');
        Route::get('/pembelajaran', TeacherLearning::class)->name('learning');
        Route::get('/materi', TeacherMaterialManagement::class)->name('materials');
        Route::get('/kurikulum', TeacherLearning::class)->name('curriculum');
        Route::get('/profil', TeacherProfilePage::class)->name('profile');
        Route::get('/pengguna/{user}/profil', PublicUserProfilePage::class)->name('users.public-profile');
        Route::get('/bank-soal', QuestionBank::class)->name('questions.index');
        Route::get('/bank-soal/import-docx', QuestionDocxImport::class)->name('questions.import-docx');
        Route::get('/bank-soal/import-docx/perbaikan', QuestionDocxImportRepair::class)->name('questions.import-docx.repair');
        Route::get('/bank-soal/import-docx/preview/{token}/{file}', [DocxImagePreviewController::class, 'show'])->where(['token' => '[A-Za-z0-9]{64}', 'file' => '[a-z0-9]{32}\\.(jpg|png)'])->name('questions.import-docx.media-preview');
        Route::get('/asesmen', ExamManagement::class)->name('exams.index');
        Route::get('/hasil', ExamManagement::class)->defaults('mode', 'results')->name('results.index');
        Route::get('/analitik', ExamManagement::class)->defaults('mode', 'analytics')->name('analytics.index');
        Route::get('/proktor', ProktorDashboard::class)->name('proctor');
        Route::post('/bank-soal/{question}/versions/{version}/media', [TeacherQuestionMediaController::class, 'storeAndAttach'])->name('questions.media.store');
        Route::delete('/bank-soal/{question}/versions/{version}/media/{media}', [TeacherQuestionMediaController::class, 'detach'])->name('questions.media.detach');
        Route::get('/bank-soal/media/{media}', [MediaController::class, 'show'])->name('questions.media.show');
        Route::get('/exams/{exam}/media/{media}', [MediaController::class, 'showForExamPreview'])->name('exams.media.show');
    });
