<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void {
  if (!Schema::hasIndex('rombel_student','rombel_student_rombel_id_student_id_unique')) throw new RuntimeException('Expected legacy rombel membership unique index is missing.');
  Schema::table('student_profiles',function(Blueprint $t){$t->string('status',24)->default('ACTIVE')->after('address');$t->string('status_reason',255)->nullable()->after('status');$t->timestamp('status_changed_at')->nullable()->after('status_reason');$t->index(['status'],'student_profiles_status_index');});
  Schema::table('rombel_student',function(Blueprint $t){$t->dropUnique('rombel_student_rombel_id_student_id_unique');$t->string('membership_status',24)->default('ACTIVE')->after('student_id');$t->timestamp('ended_at')->nullable()->after('membership_status');$t->index(['rombel_id','membership_status'],'rombel_student_rombel_membership_status_index');});
 }
 public function down(): void {
  $dupes=DB::table('rombel_student')->select('rombel_id','student_id')->groupBy('rombel_id','student_id')->havingRaw('COUNT(*) > 1')->exists();
  if($dupes) throw new RuntimeException('PR37 rollback blocked: duplicate rombel history exists; restore history before rollback.');
  if(Schema::hasIndex('student_profiles','student_profiles_status_index')) Schema::table('student_profiles',fn(Blueprint $t)=>$t->dropIndex('student_profiles_status_index'));
  if(Schema::hasIndex('rombel_student','rombel_student_rombel_membership_status_index')) Schema::table('rombel_student',fn(Blueprint $t)=>$t->dropIndex('rombel_student_rombel_membership_status_index'));
  Schema::table('student_profiles',function(Blueprint $t){foreach(['status_changed_at','status_reason','status'] as $c) if(Schema::hasColumn('student_profiles',$c)) $t->dropColumn($c);});
  Schema::table('rombel_student',function(Blueprint $t){foreach(['ended_at','membership_status'] as $c) if(Schema::hasColumn('rombel_student',$c)) $t->dropColumn($c);if(!Schema::hasIndex('rombel_student','rombel_student_rombel_id_student_id_unique')) $t->unique(['rombel_id','student_id'],'rombel_student_rombel_id_student_id_unique');});
 }
};
