<?php

namespace Tests\Feature;

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use App\Models\Role;
use App\Models\Semester;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PortalAcademicPeriodVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private string $tenantId;
    private AcademicYear $pastYear;
    private AcademicYear $activeYear;
    private AcademicYear $futureYear;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantId = (string) Str::uuid();

        DB::table('tenants')->insert([
            'id' => $this->tenantId,
            'name' => 'Madrasah Period Visibility',
            'code' => 'PERIODVIS',
            'nsm' => '888888888888',
            'npsn' => '88888888',
            'status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $context = new TenantContext();
        $context->setTenantId($this->tenantId);
        $this->app->instance(TenantContext::class, $context);

        $this->pastYear = AcademicYear::create([
            'name' => '2025/2026',
            'is_active' => false,
        ]);
        $this->activeYear = AcademicYear::create([
            'name' => '2026/2027',
            'is_active' => true,
        ]);
        $this->futureYear = AcademicYear::create([
            'name' => '2027/2028',
            'is_active' => false,
        ]);

        $this->semester($this->pastYear, 'GANJIL', false);
        $this->semester($this->pastYear, 'GENAP', false);
        $this->semester($this->activeYear, 'GANJIL', true);
        $this->semester($this->activeYear, 'GENAP', false);
        $this->semester($this->futureYear, 'GANJIL', false);
        $this->semester($this->futureYear, 'GENAP', false);
    }

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_admin_madrasah_keeps_future_academic_years_and_semesters_available(): void
    {
        $this->actingAs($this->userWithRole('ADMIN_MADRASAH'));

        $this->assertEqualsCanonicalizing(
            ['2025/2026', '2026/2027', '2027/2028'],
            AcademicYear::query()->pluck('name')->all()
        );
        $this->assertSame(6, Semester::query()->count());
    }

    public function test_teacher_and_student_period_queries_include_only_past_and_active_periods(): void
    {
        foreach (['GURU', 'SISWA'] as $role) {
            $this->actingAs($this->userWithRole($role));

            $this->assertEqualsCanonicalizing(
                ['2025/2026', '2026/2027'],
                AcademicYear::query()->pluck('name')->all(),
                "Role {$role} tidak boleh melihat tahun ajaran mendatang."
            );

            $visibleSemesters = Semester::query()
                ->with('academicYear')
                ->get()
                ->map(fn (Semester $semester): string => $semester->academicYear->name.' '.$semester->term)
                ->all();

            $this->assertEqualsCanonicalizing([
                '2025/2026 GANJIL',
                '2025/2026 GENAP',
                '2026/2027 GANJIL',
            ], $visibleSemesters, "Role {$role} hanya boleh melihat semester yang sudah lewat dan aktif.");
        }
    }

    private function semester(AcademicYear $year, string $term, bool $active): void
    {
        Semester::create([
            'academic_year_id' => $year->id,
            'term' => $term,
            'is_active' => $active,
        ]);
    }

    private function userWithRole(string $roleName): User
    {
        $role = Role::firstOrCreate(['name' => $roleName], ['label' => $roleName]);

        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }
}
