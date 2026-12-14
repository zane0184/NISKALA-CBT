<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTeacherPortalAccess;
use Tests\TestCase;

class TeacherExamReportPageConfigurationTest extends TestCase
{
    public function test_teacher_report_and_analytics_routes_use_teacher_portal_middleware(): void
    {
        $routes = app('router')->getRoutes();

        foreach ([
            'guru/exams/{exam}/preview',
            'guru/exams/{exam}/results',
            'guru/exams/{exam}/results/{attempt}',
            'guru/exams/{exam}/export/excel',
            'guru/exams/{exam}/export/pdf',
            'guru/students/{student}/export/pdf',
            'guru/exams/{exam}/analytics',
            'guru/exams/{exam}/analytics/items',
        ] as $uri) {
            $route = collect($routes)->first(fn ($candidate) => $candidate->uri() === $uri);

            $this->assertNotNull($route, "Missing teacher report route: {$uri}");
            $this->assertContains(
                EnsureTeacherPortalAccess::class,
                $route->gatherMiddleware(),
                "Teacher portal middleware missing from {$uri}"
            );
        }
    }

    public function test_all_full_page_teacher_report_components_select_the_existing_teacher_layout(): void
    {
        $components = [
            app_path('Livewire/Teacher/ResultList.php'),
            app_path('Livewire/Teacher/ResultDetail.php'),
            app_path('Livewire/Teacher/AnalyticsDashboard.php'),
            app_path('Livewire/Teacher/ItemAnalysis.php'),
        ];

        $this->assertFileExists(resource_path('views/layouts/teacher.blade.php'));

        foreach ($components as $component) {
            $this->assertFileExists($component);
            $source = file_get_contents($component);

            $this->assertIsString($source);
            $this->assertMatchesRegularExpression(
                "/->layout\\(['\"]layouts\\.teacher['\"]\\)/",
                $source,
                basename($component) . ' must not fall back to the missing Livewire default layout.'
            );
        }
    }
}
