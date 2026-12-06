<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\RolePermissionBootstrapper;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Production-safe base catalog seeder. Never creates demo tenants or users. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(SystemTenantSeeder::class);

        DB::transaction(function (): void {
            $roles = [
                'ADMIN_MADRASAH' => ['label' => 'Admin Madrasah', 'guard_name' => 'web'],
                'GURU' => ['label' => 'Guru / Pengajar', 'guard_name' => 'web'],
                'SISWA' => ['label' => 'Siswa / Peserta Ujian', 'guard_name' => 'web'],
                'KAMAD' => ['label' => 'Kepala Madrasah', 'guard_name' => 'web'],
            ];

            foreach ($roles as $name => $attributes) {
                Role::updateOrCreate(['name' => $name], $attributes);
            }

            $permissions = [
                ['name' => 'tenant.view', 'label' => 'Lihat Madrasah'],
                ['name' => 'tenant.manage', 'label' => 'Kelola Data Madrasah'],
                ['name' => 'user.view', 'label' => 'Lihat Akun Pengguna'],
                ['name' => 'user.manage', 'label' => 'Kelola Akun Pengguna'],
                ['name' => 'academic.manage', 'label' => 'Kelola Data Akademik dan Rombel'],
                ['name' => 'question.view', 'label' => 'Lihat Bank Soal'],
                ['name' => 'question.manage', 'label' => 'Kelola Bank Soal sesuai penugasan'],
                ['name' => 'exam.manage', 'label' => 'Kelola Ujian'],
                ['name' => 'exam.assign', 'label' => 'Penugasan Peserta Ujian'],
                ['name' => 'exam.monitor', 'label' => 'Monitoring Ujian'],
                ['name' => 'exam.token', 'label' => 'Kelola Token Ujian'],
                ['name' => 'exam.grade', 'label' => 'Koreksi dan Finalisasi Nilai'],
                ['name' => 'exam.reopen', 'label' => 'Buka Kembali Hasil Ujian'],
                ['name' => 'report.view', 'label' => 'Lihat Laporan dan Analisis'],
                ['name' => 'executive.dashboard', 'label' => 'Akses Dashboard Eksekutif'],
            ];

            foreach ($permissions as $permission) {
                Permission::firstOrCreate(['name' => $permission['name']], ['label' => $permission['label']]);
            }

            app(RolePermissionBootstrapper::class)->bootstrap();
        });

        $this->call(CurriculumReferenceSourceSeeder::class);
        $this->call(CurriculumRegistryBootstrapSeeder::class);
        $this->call(MadrasahIbtidaiyahMasterCpSeeder::class);
        $this->call(MadrasahIbtidaiyahKbcMasterSeeder::class);
        $this->call(AssessmentTaxonomySeeder::class);
    }
}
