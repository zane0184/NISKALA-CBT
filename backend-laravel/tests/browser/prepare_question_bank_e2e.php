<?php

declare(strict_types=1);

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use App\Models\Curriculum;
use App\Models\GradeLevel;
use App\Models\LocalInstallationIdentity;
use App\Models\MultiCurriculum;
use App\Models\MultiCurriculumVersion;
use App\Models\Permission;
use App\Models\Phase;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionVersion;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\Semester;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Models\TeacherSubjectAssignment;
use App\Models\Tenant;
use App\Models\TenantCurriculumRegistration;
use App\Models\User;
use App\Services\LoginIdentityResolver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $exception): void {
    fwrite(STDERR, (string) $exception . PHP_EOL);
    exit(1);
});

if (LocalInstallationIdentity::query()->exists()) {
    throw new RuntimeException('Question Bank E2E expects an empty disposable installation identity table.');
}

$localTenants = Tenant::withoutGlobalScopes()
    ->where('id', '<>', Tenant::SYSTEM_TENANT_ID)
    ->whereNull('deleted_at')
    ->get();

if ($localTenants->count() > 1) {
    throw new RuntimeException('Question Bank E2E requires exactly one local madrasah installation.');
}

$tenant = $localTenants->first() ?? Tenant::factory()->create();
TenantContext::resetInstance();
$tenantContext = new TenantContext();
$tenantContext->setTenantId((string) $tenant->id);
$app->instance(TenantContext::class, $tenantContext);

LocalInstallationIdentity::create([
    'tenant_id' => $tenant->id,
    'installation_id' => (string) Str::uuid(),
    'key_id' => 'ci-' . Str::lower(Str::random(16)),
    'public_key' => 'question-bank-e2e-public-key',
    'encrypted_private_key' => 'question-bank-e2e-encrypted-key',
    'key_fingerprint' => hash('sha256', 'question-bank-e2e-public-key'),
    'registered_domain' => 'localhost',
    'product_code' => (string) config('license.product_code', 'CBT-MI'),
    'product_version' => 'ci-e2e',
]);

$user = User::factory()->create([
    'name' => 'Guru E2E Bank Soal',
    'is_active' => true,
]);
$role = Role::query()->firstOrCreate(['name' => 'GURU'], ['label' => 'Guru']);
$permissions = collect([
    ['question.view', 'Lihat Bank Soal'],
    ['question.manage', 'Kelola Bank Soal'],
])->map(fn (array $permission) => Permission::query()->firstOrCreate(
    ['name' => $permission[0]],
    ['label' => $permission[1]],
));
$role->permissions()->syncWithoutDetaching($permissions->pluck('id')->all());
$user->roles()->attach($role->id);

$nik = '3174010101900091';
TeacherProfile::create([
    'user_id' => $user->id,
    'employment_status' => 'HONORER',
    'nik' => $nik,
    'employee_identifier' => $nik,
    'full_name' => $user->name,
]);

$curriculum = Curriculum::factory()->create();
$phase = Phase::factory()->create(['curriculum_id' => $curriculum->id]);
$grade = GradeLevel::factory()->create([
    'phase_id' => $phase->id,
    'name' => 'Kelas 4',
    'level' => 4,
]);
$academicYear = AcademicYear::factory()->create([
    'name' => '2026/2027',
    'is_active' => true,
]);
$semester = Semester::create([
    'academic_year_id' => $academicYear->id,
    'term' => 'GANJIL',
    'is_active' => true,
]);
$subject = Subject::factory()->create([
    'name' => 'Matematika E2E',
    'code' => 'MAT-E2E-' . Str::upper(Str::random(6)),
]);

$multiCurriculum = MultiCurriculum::create([
    'tenant_id' => $tenant->id,
    'code' => 'E2E-' . Str::upper(Str::random(6)),
    'name' => 'Kurikulum E2E Bank Soal',
    'status' => 'ACTIVE',
]);
$multiVersion = MultiCurriculumVersion::create([
    'tenant_id' => $tenant->id,
    'multi_curriculum_id' => $multiCurriculum->id,
    'version_code' => 'E2E-1',
    'title' => 'Kurikulum E2E V1',
    'status' => 'ACTIVE',
]);
$registration = TenantCurriculumRegistration::create([
    'tenant_id' => $tenant->id,
    'multi_curriculum_version_id' => $multiVersion->id,
    'curriculum_owner_id' => $tenant->id,
    'status' => 'ACTIVE',
    'registered_at' => now(),
]);

$makeAssignment = function (string $name) use ($grade, $academicYear, $semester, $subject, $tenant, $registration, $multiVersion, $user): TeacherSubjectAssignment {
    $rombel = Rombel::factory()->create([
        'academic_year_id' => $academicYear->id,
        'grade_level_id' => $grade->id,
        'name' => $name,
    ]);

    return TeacherSubjectAssignment::create([
        'teacher_profile_id' => $user->teacherProfile()->value('id'),
        'subject_id' => $subject->id,
        'rombel_id' => $rombel->id,
        'academic_year_id' => $academicYear->id,
        'semester_id' => $semester->id,
        'status' => 'ACTIVE',
        'starts_at' => now()->subDay()->toDateString(),
        'ends_at' => now()->addMonth()->toDateString(),
        'created_by' => $user->id,
        'tenant_curriculum_registration_id' => $registration->id,
        'multi_curriculum_version_id' => $multiVersion->id,
        'curriculum_owner_id' => $tenant->id,
    ]);
};

$sourceAssignment = $makeAssignment('IV-A');
$makeAssignment('IV-B');

$question = Question::create([
    'owner_type' => 'SUBJECT',
    'question_code' => 'E2E-SOURCE-' . Str::upper(Str::random(6)),
    'status' => 'DRAFT',
    'visibility' => 'PRIVATE',
    'curriculum_id' => $curriculum->id,
    'subject_id' => $subject->id,
    'phase_id' => $phase->id,
    'grade_level_id' => $grade->id,
    'created_by' => $user->id,
    'updated_by' => $user->id,
]);
$version = QuestionVersion::create([
    'question_id' => $question->id,
    'major_version' => 1,
    'minor_version' => 0,
    'question_type' => 'MULTIPLE_CHOICE',
    'stem' => 'Berapakah 1 + 1?',
    'explanation' => 'Dua adalah hasil penjumlahan satu dan satu.',
    'default_points' => 2.86,
    'metadata' => [
        'curriculum_mapping' => [
            'teacher_subject_assignment_id' => $sourceAssignment->id,
        ],
    ],
    'status' => 'DRAFT',
    'is_current' => true,
    'created_by' => $user->id,
]);
QuestionOption::create([
    'question_version_id' => $version->id,
    'option_key' => 'A',
    'content' => 'Dua',
    'is_correct' => true,
    'sequence' => 1,
    'score_weight' => 1,
]);
QuestionOption::create([
    'question_version_id' => $version->id,
    'option_key' => 'B',
    'content' => 'Tiga',
    'is_correct' => false,
    'sequence' => 2,
    'score_weight' => 0,
]);

$resolvedTeacher = app(LoginIdentityResolver::class)->resolve($nik);
if (!$resolvedTeacher || (string) $resolvedTeacher->id !== (string) $user->id) {
    throw new RuntimeException('Question Bank E2E fixture could not resolve the seeded Guru through the real login identity resolver.');
}
if (!Hash::check('password', (string) $user->password)) {
    throw new RuntimeException('Question Bank E2E fixture password hash does not match the browser login credential.');
}

fwrite(STDOUT, "Question Bank E2E fixture ready; teacher NIK={$nik}; source={$question->id}; points=2.86\n");
