<?php

namespace App\Services;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Bootstrap operational roles for a standalone madrasah installation.
 * OPERATOR, PROKTOR and SUPER_ADMIN remain retired identities.
 */
class RolePermissionBootstrapper
{
    private const ROLE_GRANTS = [
        'ADMIN_MADRASAH' => [
            'curriculum.view', 'curriculum.registry.manage', 'curriculum.registry.verify-artifact', 'curriculum.source.manage',
            'assessment.taxonomy.manage', 'academic.manage', 'user.manage', 'tenant.manage', 'exam.proctor.assign', 'exam.attempt.recover',
        ],
        'GURU' => [
            'curriculum.view', 'curriculum.manage', 'question.view', 'question.manage',
            'exam.manage', 'exam.assign', 'exam.monitor', 'exam.token',
            'exam.grade', 'exam.reopen', 'report.view',
        ],
        'SISWA' => [],
        'KAMAD' => ['executive.dashboard', 'report.view'],
        'PENGAWAS_MADRASAH' => ['executive.dashboard', 'report.view'],
    ];

    public function bootstrap(): void
    {
        $roleLabels = [
            'ADMIN_MADRASAH' => 'Admin Madrasah',
            'KAMAD' => 'Kepala Madrasah',
            'PENGAWAS_MADRASAH' => 'Pengawas Madrasah',
            'GURU' => 'Guru / Pengajar',
            'SISWA' => 'Siswa / Peserta Ujian',
        ];

        foreach ($roleLabels as $name => $label) {
            Role::firstOrCreate(['name' => $name], ['label' => $label]);
        }

        $requiredRoleNames = array_keys(self::ROLE_GRANTS);
        $roles = Role::query()->whereIn('name', $requiredRoleNames)->get()->keyBy('name');
        $missing = array_values(array_diff($requiredRoleNames, $roles->keys()->all()));

        if ($missing !== []) {
            throw new RuntimeException('Required operational roles are missing: ' . implode(', ', $missing));
        }

        DB::transaction(function () use ($roles): void {
            $permissions = [
                'curriculum.view' => 'Lihat referensi kurikulum yang diizinkan',
                'curriculum.manage' => 'Guru mengembangkan TP dan ATP sesuai penugasan tanpa mengubah CP induk',
                'curriculum.registry.manage' => 'Kelola registrasi versi dan struktur referensi kurikulum lokal',
                'curriculum.registry.verify-artifact' => 'Verifikasi byte artefak CP resmi dan catat hasil audit',
                'curriculum.source.manage' => 'Kelola metadata dan provenance sumber referensi kurikulum',
                'assessment.taxonomy.manage' => 'Kelola opsi fungsi, cakupan, instrumen, dan mode asesmen',
                'academic.manage' => 'Kelola data akademik dan Rombel',
                'question.view' => 'Lihat Bank Soal sesuai penugasan Guru',
                'question.manage' => 'Kelola Bank Soal sesuai penugasan Guru',
                'user.manage' => 'Kelola akun Guru dan Siswa madrasah',
                'tenant.manage' => 'Kelola identitas madrasah lokal',
                'exam.manage' => 'Guru mengelola asesmen dan ujian sesuai penugasan',
                'exam.attempt.recover' => 'Admin Madrasah memulihkan attempt siswa dengan audit dan pembatasan tenant',
                'exam.assign' => 'Guru mengelola peserta ujian sesuai penugasan',
                'exam.monitor' => 'Monitoring Guru sesuai penugasan aktif',
                'exam.close' => 'Guru menutup ujian sesuai kewenangan dan audit',
                'exam.proctor.assign' => 'Admin menugaskan dan mencabut Guru pengawas sementara',
                'exam.token' => 'Guru mengelola token ujian setelah publikasi',
                'exam.grade' => 'Guru mengoreksi dan memfinalisasi nilai',
                'exam.reopen' => 'Guru mengoreksi hasil final sesuai kewenangan dan audit',
                'report.view' => 'Lihat laporan akademik sesuai penugasan',
                'executive.dashboard' => 'Akses Dashboard Eksekutif',
            ];

            $permissionIds = [];
            foreach ($permissions as $name => $label) {
                $permission = Permission::firstOrCreate(['name' => $name], ['label' => $label]);
                if ($name === 'executive.dashboard' && $permission->label !== $label) {
                    $permission->forceFill(['label' => $label])->save();
                }
                $permissionIds[$name] = $permission->id;
            }

            foreach (self::ROLE_GRANTS as $roleName => $permissionNames) {
                $ids = array_map(fn (string $name) => $permissionIds[$name], $permissionNames);
                $roles->get($roleName)->permissions()->sync($ids);
            }

            // Keep the local role table strictly aligned with the five official
            // madrasah roles. Remove all grants and user assignments before deleting
            // retired/unknown role records; official roles and their user pivots remain.
            Role::query()->whereNotIn('name', array_keys(self::ROLE_GRANTS))->get()->each(
                function (Role $nonOfficialRole): void {
                    $nonOfficialRole->permissions()->detach();
                    $nonOfficialRole->users()->detach();
                    $nonOfficialRole->delete();
                }
            );
        });
    }
}
