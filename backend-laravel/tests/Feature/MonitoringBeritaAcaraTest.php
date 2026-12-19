<?php
namespace Tests\Feature;
use App\Contexts\TenantContext;
use App\Models\Exam;
use App\Models\ExamParticipant;
use App\Models\ExamAttempt;
use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class MonitoringBeritaAcaraTest extends TestCase
{
    use RefreshDatabase;
    protected function setUp(): void { parent::setUp(); config(['license.testing_bypass'=>true,'license.pre_activation_2026'=>false]); }
    protected function tearDown(): void { TenantContext::resetInstance(); parent::tearDown(); }

    public function test_authorized_monitor_can_export_pdf_and_update_mode_and_attendance(): void
    {
        $tenant=$this->createTenant();
        $admin=$this->createUserWithRole($tenant,'ADMIN_MADRASAH',['exam.monitor']);
        $student=User::factory()->create(['name'=>'Siswa Uji Berita Acara']);
        $exam=Exam::factory()->create(['created_by'=>$admin->id,'status'=>'PUBLISHED','locked_at'=>now()->subMinute(),'start_at'=>now()->subHour(),'end_at'=>now()->addHour()]);
        $participant=ExamParticipant::factory()->create(['exam_id'=>$exam->id,'user_id'=>$student->id,'attendance_status'=>'UNMARKED']);
        $this->actingAs($admin,'sanctum');
        \Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory('qr-verifications');
        $this->get('/api/v1/exams/'.$exam->id.'/monitoring/berita-acara/pdf')->assertOk()->assertHeader('content-type','application/pdf');
        $certificates = \Illuminate\Support\Facades\Storage::disk('local')->files('qr-verifications');
        $this->assertCount(2, $certificates);
        $verified = collect($certificates)->map(fn ($path) => json_decode(\Illuminate\Support\Facades\Storage::disk('local')->get($path), true))->values();
        $this->assertEqualsCanonicalizing(['Kepala Madrasah', 'Pengawas / Proktor'], $verified->pluck('role')->all());
        $this->assertSame(['Berita Acara Pelaksanaan Ujian'], $verified->pluck('document_type')->unique()->values()->all());
        $this->assertSame([$exam->title], $verified->pluck('exam_title')->unique()->values()->all());
        $this->assertTrue($verified->every(fn ($certificate) => filled($certificate['school_name'] ?? null) && filled($certificate['timezone_label'] ?? null)));
        foreach ($certificates as $path) {
            $id = basename($path, '.json');
            $certificate = json_decode(\Illuminate\Support\Facades\Storage::disk('local')->get($path), true);
            $this->assertNotNull(\App\Support\DocumentVerificationQr::verify($id.'.'.strtolower($certificate['verification_code'])));
        }
        $this->postJson('/api/v1/exams/'.$exam->id.'/monitoring/participants/'.$participant->id.'/delivery-mode',['delivery_mode_override'=>'ONLINE'])
            ->assertOk()->assertJsonPath('success',true)->assertJsonPath('data.effective_delivery_mode','ONLINE');
        $this->postJson('/api/v1/exams/'.$exam->id.'/monitoring/participants/'.$participant->id.'/attendance',['attendance_status'=>'PRESENT'])
            ->assertOk()->assertJsonPath('success',true)->assertJsonPath('data.attendance_status','PRESENT');
        $this->assertDatabaseHas('exam_participants',['id'=>$participant->id,'delivery_mode_override'=>'ONLINE','attendance_status'=>'PRESENT']);

        $modeAudit = AuditLog::query()->where('entity_type', 'ExamParticipant')
            ->where('entity_id', $participant->id)
            ->where('action', 'PARTICIPANT_DELIVERY_MODE_OVERRIDE_UPDATED')->firstOrFail();
        $this->assertSame(['delivery_mode_override' => null], $modeAudit->old_values);
        $this->assertSame(['delivery_mode_override' => 'ONLINE'], $modeAudit->new_values);

        $attendanceAudit = AuditLog::query()->where('entity_type', 'ExamParticipant')
            ->where('entity_id', $participant->id)
            ->where('action', 'PARTICIPANT_ATTENDANCE_STATUS_UPDATED')->firstOrFail();
        $this->assertSame(['attendance_status' => 'UNMARKED'], $attendanceAudit->old_values);
        $this->assertSame(['attendance_status' => 'PRESENT'], $attendanceAudit->new_values);
        $monitoring = $this->getJson('/api/v1/exams/'.$exam->id.'/monitoring/participants')->assertOk();
        $monitoring->assertJsonPath('data.0.participant_id', $participant->id)
            ->assertJsonPath('data.0.effective_delivery_mode', 'ONLINE')
            ->assertJsonPath('data.0.attendance_status', 'PRESENT');
    }

    public function test_delivery_mode_change_is_rejected_while_attempt_is_in_progress(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', ['exam.monitor']);
        $student = User::factory()->create();
        $exam = Exam::factory()->create(['created_by' => $admin->id, 'status' => 'PUBLISHED', 'locked_at' => now()->subMinute(), 'start_at' => now()->subHour(), 'end_at' => now()->addHour()]);
        $participant = ExamParticipant::factory()->create(['exam_id' => $exam->id, 'user_id' => $student->id]);
        ExamAttempt::factory()->create(['exam_id' => $exam->id, 'participant_id' => $participant->id, 'status' => 'IN_PROGRESS']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/exams/'.$exam->id.'/monitoring/participants/'.$participant->id.'/delivery-mode', ['delivery_mode_override' => 'ONLINE'])
            ->assertUnprocessable()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Mode ujian tidak dapat diubah saat peserta sedang mengerjakan (IN_PROGRESS).');

        $this->assertDatabaseHas('exam_participants', ['id' => $participant->id, 'delivery_mode_override' => null]);
        $this->assertDatabaseMissing('audit_logs', ['entity_type' => 'ExamParticipant', 'entity_id' => $participant->id, 'action' => 'PARTICIPANT_DELIVERY_MODE_OVERRIDE_UPDATED']);
    }

    public function test_berita_acara_dates_are_rendered_in_indonesian_when_app_locale_is_english(): void
    {
        config(['app.locale' => 'en']);
        \Carbon\Carbon::setLocale('en');
        $date = \Carbon\Carbon::parse('2026-12-04 08:00:00', 'Asia/Jakarta');
        $exam = Exam::factory()->create(['start_at' => $date, 'end_at' => $date->copy()->addHours(2)]);

        $html = view('reports.pdf.berita-acara', [
            'exam' => $exam,
            'tenant' => (object) ['name' => 'Madrasah Uji'],
            'logoDataUri' => null,
            'schoolProfile' => null,
            'subjectName' => 'Matematika',
            'participants' => collect(),
            'attendanceStats' => ['registered' => 0, 'present' => 0, 'absent' => 0, 'excused' => 0, 'unmarked' => 0],
            'proctorName' => 'Proktor Uji',
            'rombelNames' => collect(),
            'roomName' => '',
            'notes' => '',
            'printedAt' => $date->copy(),
            'issuedAtText' => '04 Desember 2026',
            'principalQrDataUri' => 'data:image/png;base64,cHJpbmNpcGFs',
            'proctorQrDataUri' => 'data:image/png;base64,cHJvdG9y',
            'proctorNip' => null,
        ])->render();

        $this->assertStringContainsString('Jumat, 04 Desember 2026', $html);
        $this->assertStringContainsString('kop-container', $html);
        $this->assertStringContainsString('@page { margin: 18mm 12mm 20mm; }', $html);
        $this->assertStringContainsString('body { margin:0;', $html);
        $this->assertStringContainsString('margin:8px 0 10px', $html);
        $this->assertStringContainsString('.kop-container { width:100%; margin:0 0 16px; padding:0 0 7px; color:#000000; }', $html);
        $this->assertStringContainsString('.kop-rule { width:100%; margin-top:6px; padding-top:1.5px; height:0; }', $html);
        $this->assertStringNotContainsString('.kop-meta { white-space: nowrap; }', $html);
        $this->assertStringContainsString('data:image/png;base64,cHJpbmNpcGFs', $html);
        $this->assertStringContainsString('data:image/png;base64,cHJvdG9y', $html);
        $this->assertStringContainsString('NIP. -', $html);
        $this->assertStringContainsString('04 Desember 2026', $html);
    }

    public function test_user_without_monitor_permission_is_forbidden(): void
    {
        $tenant=$this->createTenant();
        $admin=$this->createUserWithRole($tenant,'ADMIN_MADRASAH',[]);
        $student=User::factory()->create();
        $exam=Exam::factory()->create(['created_by'=>$admin->id,'status'=>'PUBLISHED','locked_at'=>now()->subMinute(),'start_at'=>now()->subHour(),'end_at'=>now()->addHour()]);
        $participant=ExamParticipant::factory()->create(['exam_id'=>$exam->id,'user_id'=>$student->id]);
        $this->actingAs($admin,'sanctum');
        $this->get('/api/v1/exams/'.$exam->id.'/monitoring/berita-acara/pdf')->assertForbidden();
        $this->postJson('/api/v1/exams/'.$exam->id.'/monitoring/participants/'.$participant->id.'/attendance',['attendance_status'=>'ABSENT'])->assertForbidden();
    }


    public function test_reset_status_filter_returns_reset_attempt_without_hiding_attempt_history(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', ['exam.monitor']);
        $student = User::factory()->create(['name' => 'Peserta Reset']);
        $unstartedStudent = User::factory()->create(['name' => 'Peserta Belum Attempt']);
        $exam = Exam::factory()->create(['created_by' => $admin->id, 'status' => 'PUBLISHED', 'locked_at' => now()->subMinute(), 'start_at' => now()->subHour(), 'end_at' => now()->addHour()]);
        $participant = ExamParticipant::factory()->create(['exam_id' => $exam->id, 'user_id' => $student->id]);
        ExamParticipant::factory()->create(['exam_id' => $exam->id, 'user_id' => $unstartedStudent->id]);
        $attempt = ExamAttempt::factory()->create(['exam_id' => $exam->id, 'participant_id' => $participant->id, 'status' => 'RESET']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/exams/'.$exam->id.'/monitoring/participants?status=RESET')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.participant_id', $participant->id)
            ->assertJsonPath('data.0.attempt.id', $attempt->id)
            ->assertJsonPath('data.0.attempt.status', 'RESET');
    }

    public function test_requires_attention_filter_uses_started_at_when_last_activity_is_null(): void
    {
        $tenant = $this->createTenant();
        $admin = $this->createUserWithRole($tenant, 'ADMIN_MADRASAH', ['exam.monitor']);
        $student = User::factory()->create(['name' => 'Peserta Aktivitas Lama']);
        $exam = Exam::factory()->create(['created_by' => $admin->id, 'status' => 'PUBLISHED', 'locked_at' => now()->subMinute(), 'start_at' => now()->subHour(), 'end_at' => now()->addHour()]);
        $participant = ExamParticipant::factory()->create(['exam_id' => $exam->id, 'user_id' => $student->id]);
        $attempt = ExamAttempt::factory()->create([
            'exam_id' => $exam->id,
            'participant_id' => $participant->id,
            'status' => 'IN_PROGRESS',
            'started_at' => now()->subMinutes(10),
            'last_activity_at' => null,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/exams/'.$exam->id.'/monitoring/participants?requires_attention=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.attempt.id', $attempt->id)
            ->assertJsonPath('data.0.requires_attention', true);
    }

    private function createTenant(): Tenant
    {
        $tenant=Tenant::factory()->create();
        TenantContext::resetInstance();
        $context=new TenantContext(); $context->setTenantId((string)$tenant->id);
        $this->app->instance(TenantContext::class,$context);
        return $tenant;
    }
    private function createUserWithRole(Tenant $tenant,string $roleName,array $permissionNames): User
    {
        app(TenantContext::class)->setTenantId((string)$tenant->id);
        $user=User::factory()->create();
        $role=Role::firstOrCreate(['name'=>$roleName],['label'=>$roleName]);
        $ids=[];
        foreach($permissionNames as $name){$permission=Permission::firstOrCreate(['name'=>$name],['label'=>$name]);$ids[]=$permission->id;}
        $role->permissions()->sync($ids); $user->roles()->attach($role->id);
        return $user;
    }
}
