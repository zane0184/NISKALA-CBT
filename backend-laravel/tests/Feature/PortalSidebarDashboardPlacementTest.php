<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

class PortalSidebarDashboardPlacementTest extends TestCase
{
    public function test_dashboard_links_are_standalone_before_sidebar_accordion_groups(): void
    {
        $layouts = dirname(__DIR__, 2).'/resources/views/layouts';

        $teacher = file_get_contents($layouts.'/teacher.blade.php');
        $teacherNav = substr($teacher, strpos($teacher, '<nav class="flex-1 space-y-1 overflow-y-auto'));
        $this->assertLessThan(
            strpos($teacherNav, '<details class="teacher-sidebar-group"'),
            strpos($teacherNav, "route('teacher.dashboard')")
        );
        $this->assertStringNotContainsString(
            "route('teacher.dashboard')",
            substr($teacherNav, strpos($teacherNav, '<details class="teacher-sidebar-group"'))
        );

        $student = file_get_contents($layouts.'/student.blade.php');
        $studentNav = substr($student, strpos($student, '<nav class="student-nav" id="student-sidebar"'));
        $this->assertLessThan(
            strpos($studentNav, '<details class="student-nav-group"'),
            strpos($studentNav, "route('student.exams.index')")
        );
        $this->assertStringContainsString('student-nav-label">Dashboard</span>', $studentNav);
        $this->assertStringNotContainsString(
            'student-nav-label">Beranda</span>',
            substr($studentNav, strpos($studentNav, '<details class="student-nav-group"'))
        );

        $app = file_get_contents($layouts.'/app.blade.php');
        $appNav = substr($app, strpos($app, '<nav aria-label="Navigasi portal'));
        $this->assertLessThan(
            strpos($appNav, '<details class="sidebar-accordion'),
            strpos($appNav, '<span class="sidebar-link-label">Dashboard Admin</span>')
        );
        $this->assertStringContainsString('<span class="sidebar-link-label">Dashboard Utama</span>', $appNav);
        $this->assertStringContainsString('<span class="sidebar-link-label">Dashboard Guru</span>', $appNav);
    }
}
