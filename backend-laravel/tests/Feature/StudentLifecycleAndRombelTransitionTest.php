<?php
namespace Tests\Feature;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\StudentLifecycleService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
class StudentLifecycleAndRombelTransitionTest extends TestCase {
 use RefreshDatabase;private User $admin;private string $tenantId;private StudentLifecycleService $service;
 protected function setUp():void {
  parent::setUp();$this->tenantId=(string)Str::uuid();
  DB::table('tenants')->insert(['id'=>$this->tenantId,'name'=>'Madrasah PR37','code'=>'PR37','nsm'=>'777777777777','npsn'=>'77777777','status'=>'ACTIVE','created_at'=>now(),'updated_at'=>now()]);
  $role=Role::firstOrCreate(['name'=>'ADMIN_MADRASAH'],['label'=>'Admin Madrasah','guard_name'=>'web']);$permission=Permission::firstOrCreate(['name'=>'academic.manage'],['label'=>'Kelola Akademik','guard_name'=>'web']);$role->permissions()->syncWithoutDetaching([$permission->id]);
  $id=(string)Str::uuid();DB::table('users')->insert(['id'=>$id,'tenant_id'=>$this->tenantId,'name'=>'Admin','username'=>'admin-pr37','email'=>'admin-pr37@example.test','password'=>bcrypt('secret'),'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
  $this->admin=User::findOrFail($id);$this->admin->roles()->sync([$role->id]);$this->service=app(StudentLifecycleService::class);
 }
 public function test_move_closes_old_membership_and_preserves_history():void {
  [$ids,$old,$target]=$this->fixture(1,false);$this->assertSame(1,$this->service->moveStudentsToRombel($ids,$target,'Mutasi internal',$this->admin));
  $oldMembership=DB::table('rombel_student')->where('student_id',$ids[0])->where('rombel_id',$old)->first();$newMembership=DB::table('rombel_student')->where('student_id',$ids[0])->where('rombel_id',$target)->first();$this->assertNotNull($oldMembership);$this->assertSame('MOVED',$oldMembership->membership_status);$this->assertNotNull($oldMembership->ended_at);$this->assertNotNull($newMembership);$this->assertSame('ACTIVE',$newMembership->membership_status);$this->assertDatabaseHas('audit_logs',['action'=>'STUDENTS_MOVED_ROMBEL']);
 }
 public function test_mass_promotion_ends_old_year_and_adds_new_year_membership():void {
  [$ids,$old,$target]=$this->fixture(2,true);$this->assertSame(2,$this->service->promoteStudents($ids,$target,$this->admin));
  foreach($ids as $id){$this->assertDatabaseHas('rombel_student',['student_id'=>$id,'rombel_id'=>$old,'membership_status'=>'ENDED']);$this->assertDatabaseHas('rombel_student',['student_id'=>$id,'rombel_id'=>$target,'membership_status'=>'ACTIVE']);}
  $this->assertDatabaseHas('audit_logs',['action'=>'STUDENTS_PROMOTED']);
 }
 public function test_graduation_and_transfer_close_membership_disable_account_and_audit():void {
  foreach(['GRADUATED','TRANSFERRED'] as $status){[$ids]=$this->fixture(1,false);$this->service->updateStudentLifecycleStatus($ids,$status,'Selesai',$this->admin);$p=DB::table('student_profiles')->where('id',$ids[0])->first();$this->assertSame($status,$p->status);$this->assertNotNull($p->status_changed_at);$this->assertDatabaseHas('users',['id'=>$p->user_id,'is_active'=>false]);$this->assertDatabaseHas('rombel_student',['student_id'=>$ids[0],'membership_status'=>'ENDED']);}
  $this->assertSame(2,DB::table('audit_logs')->where('action','STUDENT_LIFECYCLE_UPDATED')->count());
 }
 public function test_active_exam_attempt_blocks_lifecycle_transition():void {
  [$ids]=$this->fixture(1,false);$uid=DB::table('student_profiles')->where('id',$ids[0])->value('user_id');$exam=(string)Str::uuid();$participant=(string)Str::uuid();
  $rombelId=DB::table('rombel_student')->where('student_id',$ids[0])->value('rombel_id');$academicYearId=DB::table('rombels')->where('id',$rombelId)->value('academic_year_id');$assessment=(string)Str::uuid();
   DB::table('assessments')->insert(['id'=>$assessment,'tenant_id'=>$this->tenantId,'academic_year_id'=>$academicYearId,'title'=>'Asesmen PR37','assessment_type'=>'SUMMATIVE','created_by'=>$this->admin->id,'created_at'=>now(),'updated_at'=>now()]);
   DB::table('exams')->insert(['id'=>$exam,'tenant_id'=>$this->tenantId,'assessment_id'=>$assessment,'title'=>'Ujian PR37','status'=>'PUBLISHED','duration_seconds'=>3600,'created_by'=>$this->admin->id,'created_at'=>now(),'updated_at'=>now()]);
  DB::table('exam_participants')->insert(['id'=>$participant,'tenant_id'=>$this->tenantId,'exam_id'=>$exam,'user_id'=>$uid,'created_at'=>now(),'updated_at'=>now()]);
  DB::table('exam_attempts')->insert(['id'=>(string)Str::uuid(),'tenant_id'=>$this->tenantId,'exam_id'=>$exam,'participant_id'=>$participant,'attempt_number'=>1,'status'=>'IN_PROGRESS','created_at'=>now(),'updated_at'=>now()]);
  $this->expectException(ValidationException::class);$this->service->updateStudentLifecycleStatus($ids,'GRADUATED',null,$this->admin);
 }
 private function fixture(int $n,bool $nextYear):array {
  $year1=$this->year('2026/2027');$year2=$nextYear?$this->year('2027/2028'):$year1;$cur=(string)Str::uuid();
  DB::table('curricula')->insert(['id'=>$cur,'tenant_id'=>$this->tenantId,'name'=>'Kurikulum','status'=>'ACTIVE','is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);
  $phase=(string)Str::uuid();DB::table('phases')->insert(['id'=>$phase,'tenant_id'=>$this->tenantId,'curriculum_id'=>$cur,'name'=>'Fase A','code'=>'A','status'=>'ACTIVE','created_at'=>now(),'updated_at'=>now()]);
  $grade=(string)Str::uuid();DB::table('grade_levels')->insert(['id'=>$grade,'tenant_id'=>$this->tenantId,'phase_id'=>$phase,'name'=>'Kelas I','code'=>'1','level'=>1,'status'=>'ACTIVE','created_at'=>now(),'updated_at'=>now()]);
  $old=$this->rombel($year1,$grade,'Rombel Lama');$target=$this->rombel($year2,$grade,$nextYear?'Rombel Baru':'Rombel Tujuan');$ids=[];
  for($i=0;$i<$n;$i++){$suffix=Str::lower(Str::random(8));$uid=(string)Str::uuid();DB::table('users')->insert(['id'=>$uid,'tenant_id'=>$this->tenantId,'name'=>'Siswa '.$i,'username'=>'siswa-'.$suffix,'email'=>'siswa-'.$suffix.'@example.test','password'=>bcrypt('secret'),'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);$sid=(string)Str::uuid();DB::table('student_profiles')->insert(['id'=>$sid,'tenant_id'=>$this->tenantId,'user_id'=>$uid,'nisn'=>str_pad((string)random_int(1000000000,9999999999),10,'0',STR_PAD_LEFT),'full_name'=>'Siswa '.$i,'status'=>'ACTIVE','created_at'=>now(),'updated_at'=>now()]);DB::table('rombel_student')->insert(['id'=>(string)Str::uuid(),'tenant_id'=>$this->tenantId,'rombel_id'=>$old,'student_id'=>$sid,'membership_status'=>'ACTIVE','created_at'=>now(),'updated_at'=>now()]);$ids[]=$sid;}
  return [$ids,$old,$target];
 }
 private function year(string $name):string{$id=(string)Str::uuid();DB::table('academic_years')->insert(['id'=>$id,'tenant_id'=>$this->tenantId,'name'=>$name.'-'.Str::lower(Str::random(8)),'is_active'=>true,'created_at'=>now(),'updated_at'=>now()]);return $id;}
 private function rombel(string $year,string $grade,string $name):string{$id=(string)Str::uuid();DB::table('rombels')->insert(['id'=>$id,'tenant_id'=>$this->tenantId,'academic_year_id'=>$year,'grade_level_id'=>$grade,'name'=>$name,'status'=>'ACTIVE','created_at'=>now(),'updated_at'=>now()]);return $id;}
}
