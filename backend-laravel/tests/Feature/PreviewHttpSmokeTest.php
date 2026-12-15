<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTeacherPortalAccess;
use Tests\TestCase;

class PreviewHttpSmokeTest extends TestCase
{
    public function test_application_health_endpoint_returns_http_ok(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_exam_preview_rejects_guest_before_exam_data_is_resolved(): void
    {
        $this->get('/guru/exams/00000000-0000-4000-8000-000000000001/preview')
            ->assertRedirect('/login');
    }

    public function test_preview_page_and_media_routes_use_teacher_portal_middleware(): void
    {
        $routes = app('router')->getRoutes();

        $previewPage = $routes->getByName('teacher.exams.preview');
        $previewMedia = $routes->getByName('teacher.exams.media.show');

        $this->assertNotNull($previewPage, 'Teacher exam Preview route must be registered.');
        $this->assertNotNull($previewMedia, 'Exam-bound Preview media route must be registered.');
        $this->assertContains(EnsureTeacherPortalAccess::class, $previewPage->gatherMiddleware());
        $this->assertContains(EnsureTeacherPortalAccess::class, $previewMedia->gatherMiddleware());
    }
}
