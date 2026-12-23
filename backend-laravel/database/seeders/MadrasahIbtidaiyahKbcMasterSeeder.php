<?php

namespace Database\Seeders;

use App\Models\MultiLearningOutcome;
use App\Models\MultiCurriculumStructure;
use App\Models\Subject;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantCurriculumSubjectMapping;
use App\Models\Tenant;
use App\Contexts\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MadrasahIbtidaiyahKbcMasterSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $madrasahTenantId = TenantContext::resolveDefaultTenantId();

            if (!$madrasahTenantId) {
                throw new \RuntimeException('Tenant lokal madrasah belum tersedia untuk registrasi master KBC.');
            }

            $cps = MultiLearningOutcome::query()
                ->where('outcome_type', 'CP')
                ->where('status', 'ACTIVE')
                ->where('is_official', true)
                ->with('structure')
                ->orderBy('multi_curriculum_version_id')
                ->orderBy('code')
                ->get();

            foreach ($cps->groupBy('multi_curriculum_version_id') as $versionId => $versionCps) {
                if ($versionCps->count() !== 103) {
                    throw new \RuntimeException("Versi kurikulum {$versionId} harus memiliki tepat 103 CP aktif; ditemukan {$versionCps->count()}.");
                }

                $phaseSubjectPairs = $versionCps->map(function (MultiLearningOutcome $cp): string {
                    $structure = $cp->structure;
                    $phase = $this->phaseCode($cp->metadata ?? []);
                    $subject = (string) data_get($cp->metadata, 'subject_code', '');

                    if (!$structure || $phase === '' || $subject === '') {
                        throw new \RuntimeException("CP {$cp->code} belum memiliki struktur, fase, atau kode mapel.");
                    }

                    return $subject.'|'.$phase;
                })->unique();

                if ($phaseSubjectPairs->count() !== 37) {
                    throw new \RuntimeException("Versi kurikulum {$versionId} harus memiliki 37 kombinasi mapel-fase; ditemukan ".$phaseSubjectPairs->count().'.');
                }
            }

            // This seeder registers the official curriculum package and resolves
            // subject records only. TP/ATP templates must come from verified,
            // teacher-authored source data; this seeder never fabricates them.
            $registrations = [];

            foreach ($cps as $cp) {
                $structure = $cp->structure;
                $gradeLevels = array_values(array_unique((array) data_get($cp->metadata, 'grade_levels', [])));

                if ($gradeLevels === []) {
                    throw new \RuntimeException("CP {$cp->code} tidak memiliki grade_levels.");
                }

                $versionId = $cp->multi_curriculum_version_id;
                $ownerId = $cp->tenant_id ?: Tenant::SYSTEM_TENANT_ID;

                if (!isset($registrations[$versionId])) {
                    $registrations[$versionId] = TenantCurriculumRegistration::query()->updateOrCreate(
                        [
                            'tenant_id' => $madrasahTenantId,
                            'multi_curriculum_version_id' => $versionId,
                        ],
                        [
                            'curriculum_owner_id' => $ownerId,
                            'status' => 'ACTIVE',
                            'registered_at' => now(),
                        ]
                    );
                }

                $subjectCode = strtoupper(trim((string) data_get($cp->metadata, 'subject_code', '')));
                if ($subjectCode === '') {
                    throw new \RuntimeException("CP {$cp->code} tidak memiliki subject_code untuk resolusi mapel.");
                }

                $mappedSubjectId = TenantCurriculumSubjectMapping::query()
                    ->where('multi_curriculum_version_id', $versionId)
                    ->where('multi_curriculum_structure_id', $structure->id)
                    ->where('status', 'ACTIVE')
                    ->value('subject_id');

                $subject = $mappedSubjectId
                    ? Subject::query()->find($mappedSubjectId)
                    : null;

                $subject ??= Subject::query()
                    ->whereRaw('UPPER(code) = ?', [$subjectCode])
                    ->first();

                if (!$subject) {
                    $subject = Subject::withTrashed()->firstOrCreate(
                        ['code' => $subjectCode],
                        [
                            'name' => $this->subjectName($structure, $subjectCode, $cp->metadata ?? []),
                            'short_name' => $this->subjectShortName($subjectCode),
                            'subject_category' => 'WAJIB',
                            'status' => 'ACTIVE',
                        ]
                    );

                    if ($subject->trashed()) {
                        $subject->restore();
                    }
                }

                if (!$subject->exists || !$subject->id) {
                    throw new \RuntimeException("Mapel {$subjectCode} gagal di-resolve atau dibuat untuk CP {$cp->code}.");
                }



            }
        });
    }

    private function phaseCode(array $metadata): string
    {
        $phase = strtoupper((string) (data_get($metadata, 'phase_code') ?: data_get($metadata, 'phase', '')));
        $phase = preg_replace('/[^A-Z0-9]/', '', $phase) ?? '';
        return preg_replace('/^FASE/', '', $phase) ?? '';
    }

    private function subjectName(MultiCurriculumStructure $structure, string $subjectCode, array $metadata): string
    {
        $metadataName = trim((string) data_get($metadata, 'subject_name', ''));
        if ($metadataName !== '') {
            return $metadataName;
        }

        $current = $structure;
        while ($current) {
            if (in_array(strtoupper((string) $current->node_type), ['SUBJECT', 'MAPEL', 'MATA_PELAJARAN'], true)) {
                $title = trim((string) $current->title);
                if ($title !== '') {
                    return $title;
                }
            }

            $current = $current->parent_id
                ? MultiCurriculumStructure::query()->find($current->parent_id)
                : null;
        }

        $knownNames = [
            'PAI' => 'Pendidikan Agama Islam',
            'PJOK' => 'Pendidikan Jasmani, Olahraga, dan Kesehatan',
            'IPAS' => 'Ilmu Pengetahuan Alam dan Sosial',
            'SKI' => 'Sejarah Kebudayaan Islam',
            'FIKIH' => 'Fikih',
            'AL_QURAN_HADIS' => 'Al-Qur’an Hadis',
            'AKIDAH_AKHLAK' => 'Akidah Akhlak',
        ];

        return $knownNames[$subjectCode] ?? ucwords(strtolower(str_replace('_', ' ', $subjectCode)));
    }

    private function subjectShortName(string $subjectCode): string
    {
        return match ($subjectCode) {
            'AL_QURAN_HADIS' => 'Al-Qur’an Hadis',
            'AKIDAH_AKHLAK' => 'Akidah Akhlak',
            'PENDIDIKAN_PANCASILA' => 'Pendidikan Pancasila',
            default => str_replace('_', ' ', $subjectCode),
        };
    }

}
