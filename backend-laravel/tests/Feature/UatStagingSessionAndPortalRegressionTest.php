<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\ExamAttemptController;
use App\Http\Controllers\Api\V1\MonitoringController;
use App\Models\Exam;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class UatStagingSessionAndPortalRegressionTest extends TestCase
{
    use RefreshDatabase;

    private function useStagingBrowserSession(): void
    {
        config([
            'sanctum.stateful' => array_values(array_unique([
                ...config('sanctum.stateful', []),
                'staging.niskala.test',
            ])),
            'license.testing_bypass' => true,
        ]);
    }

    private function stagingBrowserRequest(): static
    {
        return $this->withServerVariables([
            'HTTP_HOST' => 'staging.niskala.test',
            'HTTP_ORIGIN' => 'https://staging.niskala.test',
            'HTTP_REFERER' => 'https://staging.niskala.test/',
        ]);
    }

    public function test_student_attempt_start_accepts_web_session_from_staging_host(): void
    {
        $this->useStagingBrowserSession();
        $this->withoutMiddleware(['active.user', 'license']);

        $exam = Exam::factory()->create();
        $student = User::factory()->create(['is_active' => true]);
        $controller = \Mockery::mock(ExamAttemptController::class);
        $controller->shouldReceive('store')
            ->once()
            ->andReturn(response()->json(['started' => true], 201));
        $this->app->instance(ExamAttemptController::class, $controller);

        $this->actingAs($student, 'web');
        $this->stagingBrowserRequest()
            ->postJson("/api/v1/exams/{$exam->id}/attempts")
            ->assertCreated()
            ->assertJson(['started' => true]);
    }

    public function test_monitoring_summary_accepts_web_session_from_staging_host(): void
    {
        $this->useStagingBrowserSession();
        $this->withoutMiddleware(['active.user', 'license']);

        $exam = Exam::factory()->create();
        $operator = User::factory()->create(['is_active' => true]);
        $controller = \Mockery::mock(MonitoringController::class);
        $controller->shouldReceive('summary')
            ->once()
            ->andReturn(response()->json(['monitoring' => true]));
        $this->app->instance(MonitoringController::class, $controller);

        $this->actingAs($operator, 'web');
        $this->stagingBrowserRequest()
            ->getJson("/api/v1/exams/{$exam->id}/monitoring")
            ->assertOk()
            ->assertJson(['monitoring' => true]);
    }

    public function test_berita_acara_pdf_route_returns_200_for_browser_session(): void
    {
        $this->useStagingBrowserSession();
        $this->withoutMiddleware(['active.user', 'license']);

        $exam = Exam::factory()->create();
        $operator = User::factory()->create();
        $controller = \Mockery::mock(MonitoringController::class);
        $controller->shouldReceive('exportBeritaAcaraPdf')
            ->once()
            ->andReturn(response('PDF fixture', 200, ['Content-Type' => 'application/pdf']));
        $this->app->instance(MonitoringController::class, $controller);

        $this->actingAs($operator, 'web');
        $this->stagingBrowserRequest()
            ->get("/api/v1/exams/{$exam->id}/monitoring/berita-acara/pdf")
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertSee('PDF fixture');
    }

    public function test_sanctum_stateful_hosts_include_application_and_active_request_hosts(): void
    {
        $config = file_get_contents(config_path('sanctum.php'));

        $this->assertIsString($config);
        $this->assertStringContainsString('Sanctum::currentApplicationUrlWithPort()', $config);
        $this->assertStringContainsString('Sanctum::currentRequestHost()', $config);
        $this->assertStringNotContainsString('sprintf(', $config);
    }

    public function test_student_attempt_start_and_monitoring_browser_routes_accept_web_sessions(): void
    {
        $startRoute = Route::getRoutes()->match(Request::create('/api/v1/exams/00000000-0000-4000-8000-000000000001/attempts', 'POST'));
        $summaryRoute = Route::getRoutes()->match(Request::create('/api/v1/exams/00000000-0000-4000-8000-000000000001/monitoring', 'GET'));

        foreach ([$startRoute, $summaryRoute] as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('web', $middleware);
            $this->assertContains('auth:sanctum,web', $middleware);
        }
    }

    public function test_berita_acara_pdf_route_is_a_browser_session_route(): void
    {
        $route = Route::getRoutes()->match(Request::create('/api/v1/exams/00000000-0000-4000-8000-000000000001/monitoring/berita-acara/pdf', 'GET'));

        $this->assertContains('web', $route->gatherMiddleware());
        $this->assertContains('auth:sanctum,web', $route->gatherMiddleware());

        $policy = file_get_contents(app_path('Policies/ExamPolicy.php'));
        $this->assertStringContainsString("'KAMAD'", $policy);
        $this->assertStringContainsString("'PENGAWAS_MADRASAH'", $policy);
    }

    public function test_teacher_daily_monitoring_is_separate_from_admin_assigned_proctor_duties(): void
    {
        $component = file_get_contents(app_path('Livewire/Proktor/ProktorDashboard.php'));
        $layout = file_get_contents(resource_path('views/layouts/teacher.blade.php'));
        $view = file_get_contents(resource_path('views/livewire/proktor/proktor-dashboard.blade.php'));

        $this->assertStringContainsString("request()->query('scope') === 'assigned'", $component);
        $this->assertStringContainsString('where(\'created_by\', $user->id)', $component);
        $this->assertStringContainsString("route('teacher.proctor', ['scope' => 'assigned'])", $layout);
        $this->assertStringContainsString('Monitoring Ujian Harian', $view);
        $this->assertStringContainsString('Tugas Mengawas (Ujian Serentak)', $view);
    }

    public function test_student_avatar_listener_is_rendered_only_inside_a_script_element(): void
    {
        $layout = file_get_contents(resource_path('views/layouts/student.blade.php'));

        $this->assertIsString($layout);
        preg_match_all('/<script\b[^>]*>(.*?)<\/script>/is', $layout, $scripts);
        $withoutScripts = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $layout);

        $this->assertStringContainsString("window.addEventListener('user-avatar-updated'", implode("\n", $scripts[1] ?? []));
        $this->assertStringNotContainsString("window.addEventListener('user-avatar-updated'", $withoutScripts);
    }

    public function test_student_exam_list_has_an_offline_navigation_guard_for_missing_bundles(): void
    {
        $view = file_get_contents(resource_path('views/student/exams/index.blade.php'));

        $this->assertStringContainsString('navigator.onLine !== false', $view);
        $this->assertStringContainsString('niskala_cbt_offline_db', $view);
        $this->assertStringContainsString('Matikan Mode Pesawat terlebih dahulu sebelum masuk ke ruang ujian agar soal dapat diunduh ke HP.', $view);
    }
}
