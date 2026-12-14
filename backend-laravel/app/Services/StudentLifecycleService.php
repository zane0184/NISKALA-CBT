<?php
namespace App\Services;
use App\Data\Audit\AuditActor;
use App\Models\StudentProfile;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
class StudentLifecycleService {
 private const STATUSES=[StudentProfile::STATUS_ACTIVE,StudentProfile::STATUS_GRADUATED,StudentProfile::STATUS_TRANSFERRED,StudentProfile::STATUS_INACTIVE];
 public function moveStudentsToRombel(array $studentProfileIds,string $targetRombelId,?string $reason=null,?User $actor=null): int {
  $actor=$this->authorizedActor($actor);
  return DB::transaction(function()use($studentProfileIds,$targetRombelId,$reason,$actor):int{
   $this->activeTarget($targetRombelId);$students=$this->lockStudents($studentProfileIds);$this->assertActive($students);$ids=$students->pluck('id')->all();
   DB::table('rombel_student')->whereIn('student_id',$ids)->where('membership_status','ACTIVE')->update(['membership_status'=>'MOVED','ended_at'=>now(),'updated_at'=>now()]);
   $this->insertMemberships($students,$targetRombelId);
   app(AuditService::class)->log('STUDENTS_MOVED_ROMBEL','Rombel',$targetRombelId,['student_count'=>count($ids)],['student_count'=>count($ids),'reason'=>$reason],AuditActor::user($actor));
   return count($ids);
  },3);
 }
 public function promoteStudents(array $studentProfileIds,string $targetRombelId,?User $actor=null): int {
  $actor=$this->authorizedActor($actor);
  return DB::transaction(function()use($studentProfileIds,$targetRombelId,$actor):int{
   $target=$this->activeTarget($targetRombelId);$students=$this->lockStudents($studentProfileIds);$this->assertActive($students);$ids=$students->pluck('id')->all();
   $sameYear=DB::table('rombel_student as rs')->join('rombels as source','source.id','=','rs.rombel_id')->whereIn('rs.student_id',$ids)->where('rs.membership_status','ACTIVE')->where('source.academic_year_id',$target->academic_year_id)->exists();
   if($sameYear)throw ValidationException::withMessages(['targetRombelId'=>'Naik kelas harus menuju tahun ajaran yang berbeda.']);
   DB::table('rombel_student')->whereIn('student_id',$ids)->where('membership_status','ACTIVE')->update(['membership_status'=>'ENDED','ended_at'=>now(),'updated_at'=>now()]);
   $this->insertMemberships($students,$targetRombelId);
   app(AuditService::class)->log('STUDENTS_PROMOTED','Rombel',$targetRombelId,['student_count'=>count($ids)],['student_count'=>count($ids),'academic_year_id'=>$target->academic_year_id],AuditActor::user($actor));
   return count($ids);
  },3);
 }
 public function updateStudentLifecycleStatus(array $studentProfileIds,string $targetStatus,?string $reason=null,?User $actor=null): int {
  $actor=$this->authorizedActor($actor);if(!in_array($targetStatus,self::STATUSES,true))throw ValidationException::withMessages(['targetStatus'=>'Status lifecycle siswa tidak valid.']);
  return DB::transaction(function()use($studentProfileIds,$targetStatus,$reason,$actor):int{
   $students=$this->lockStudents($studentProfileIds);$ids=$students->pluck('id')->all();$userIds=$students->pluck('user_id')->filter()->unique()->values()->all();
   if($targetStatus!==StudentProfile::STATUS_ACTIVE){
    $active=DB::table('exam_attempts as a')->join('exam_participants as p','p.id','=','a.participant_id')->whereIn('p.user_id',$userIds)->whereIn('a.status',['IN_PROGRESS','LOCKED'])->exists();
    if($active)throw ValidationException::withMessages(['studentProfileIds'=>'Status tidak dapat diubah selama ujian IN_PROGRESS atau LOCKED.']);
    DB::table('rombel_student')->whereIn('student_id',$ids)->where('membership_status','ACTIVE')->update(['membership_status'=>'ENDED','ended_at'=>now(),'updated_at'=>now()]);
    DB::table('users')->whereIn('id',$userIds)->update(['is_active'=>false,'remember_token'=>null,'updated_at'=>now()]);
    DB::table('personal_access_tokens')->where('tokenable_type',User::class)->whereIn('tokenable_id',$userIds)->delete();
    DB::table('sessions')->whereIn('user_id',$userIds)->delete();
   } else DB::table('users')->whereIn('id',$userIds)->update(['is_active'=>true,'updated_at'=>now()]);
   DB::table('student_profiles')->whereIn('id',$ids)->update(['status'=>$targetStatus,'status_reason'=>$reason,'status_changed_at'=>now(),'updated_at'=>now()]);
   app(AuditService::class)->log('STUDENT_LIFECYCLE_UPDATED','StudentProfile',count($ids)===1?$ids[0]:null,null,['status'=>$targetStatus,'student_count'=>count($ids),'reason'=>$reason],AuditActor::user($actor));
   return count($ids);
  },3);
 }
 private function authorizedActor(?User $actor): User {
  $actor??=auth()->user();abort_unless($actor instanceof User&&$actor->hasExactRole('ADMIN_MADRASAH')&&$actor->hasPermission('academic.manage'),403);return $actor;
 }
 private function activeTarget(string $id): object {
  $target=DB::table('rombels')->where('id',$id)->where('status','ACTIVE')->whereNull('deleted_at')->first();
  if(!$target)throw ValidationException::withMessages(['targetRombelId'=>'Rombel tujuan tidak ditemukan atau tidak aktif.']);return $target;
 }
 private function lockStudents(array $ids) {
  $ids=array_values(array_unique(array_filter($ids,fn($id)=>is_string($id)&&$id!=='')));
  if(!$ids)throw ValidationException::withMessages(['studentProfileIds'=>'Pilih minimal satu siswa.']);
  $students=DB::table('student_profiles')->whereIn('id',$ids)->whereNull('deleted_at')->lockForUpdate()->get(['id','user_id','tenant_id','status']);
  if($students->count()!==count($ids))throw ValidationException::withMessages(['studentProfileIds'=>'Profil siswa tidak ditemukan.']);return $students;
 }
 private function assertActive($students): void {
  if($students->contains(fn($s)=>($s->status??'ACTIVE')!=='ACTIVE'))throw ValidationException::withMessages(['studentProfileIds'=>'Hanya siswa ACTIVE yang dapat dipindahkan atau naik kelas.']);
 }
 private function insertMemberships($students,string $rombelId): void {
  $now=now();foreach($students as $s)DB::table('rombel_student')->insert(['id'=>(string)Str::uuid(),'tenant_id'=>$s->tenant_id,'rombel_id'=>$rombelId,'student_id'=>$s->id,'membership_status'=>'ACTIVE','ended_at'=>null,'created_at'=>$now,'updated_at'=>$now]);
 }
}
