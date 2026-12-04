<?php

namespace Database\Seeders;

use App\Models\MultiLearningOutcome;
use App\Models\MultiCurriculumStructure;
use App\Models\Subject;
use App\Models\TenantCurriculumRegistration;
use App\Models\TenantCurriculumSubjectMapping;
use App\Models\TenantLearningOutcome;
use App\Models\Tenant;
use App\Contexts\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MadrasahIbtidaiyahKbcMasterSeeder extends Seeder
{
    private const PANCA_CINTA_PILLARS = [
        'Cinta Allah & Rasul-Nya',
        'Cinta Ilmu',
        'Cinta Diri & Sesama',
        'Cinta Lingkungan',
        'Cinta Tanah Air',
    ];

    private const DEEP_LEARNING_PRINCIPLES = [
        'Berkesadaran (Mindful)',
        'Bermakna (Meaningful)',
        'Menggembirakan (Joyful)',
    ];

    private const LEARNING_STAGES = ['Memahami', 'Mengaplikasi', 'Merefleksi'];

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
                    $phase = (string) data_get($cp->metadata, 'phase', '');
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
                    throw new \\RuntimeException("CP {$cp->code} tidak memiliki subject_code untuk resolusi mapel.");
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
                    throw new \\RuntimeException("Mapel {$subjectCode} gagal di-resolve atau dibuat untuk CP {$cp->code}.");
                }

                $subjectId = $subject->id;

                $cpMetadata = $cp->metadata ?? [];
                $cpMetadata['panca_cinta_pillars'] = self::PANCA_CINTA_PILLARS;
                $cpMetadata['deep_learning_principles'] = self::DEEP_LEARNING_PRINCIPLES;
                $cpMetadata['deep_learning_stages'] = self::LEARNING_STAGES;
                $cpMetadata['kbc_learning_model'] = 'Pembelajaran Mendalam Panca Cinta';
                $cpMetadata['kbc_master_seeded'] = true;
                $cp->metadata = $cpMetadata;
                $cp->save();

                foreach ($gradeLevels as $gradeLevel) {
                    $gradeLevel = str_starts_with((string) $gradeLevel, 'MI_')
                        ? (string) $gradeLevel
                        : 'MI_'.$gradeLevel;
                    $gradeNumber = (int) str_replace('MI_', '', $gradeLevel);
                    if ($gradeNumber < 1 || $gradeNumber > 6) {
                        throw new \RuntimeException("Tingkat kelas {$gradeLevel} pada CP {$cp->code} di luar MI_1 s.d. MI_6.");
                    }

                    $tpCode = 'TP-KBC-'.$cp->code.'-'.$gradeLevel;
                    $tpTitle = 'Tujuan Pembelajaran Panca Cinta — '.$cpMetadata['title'].' ('.$gradeLevel.')';
                    $tpDescription = 'Peserta didik '.$this->gradeVerb($gradeNumber).' '.$cp->description
                        .' melalui pembelajaran '.$this->principlesText().', dengan mengintegrasikan '
                        .$this->pillarsText().'. Tahap belajar: Memahami konsep dan nilai; Mengaplikasi dalam konteks nyata; Merefleksi proses, hasil, dan dampak pembelajaran.';

                    $tp = TenantLearningOutcome::query()->updateOrCreate(
                        [
                            'tenant_curriculum_registration_id' => $registrations[$versionId]->id,
                            'multi_curriculum_version_id' => $versionId,
                            'code' => $tpCode,
                        ],
                        [
                            'tenant_id' => $madrasahTenantId,
                            'curriculum_owner_id' => $ownerId,
                            'subject_id' => $subjectId,
                            'multi_curriculum_structure_id' => $structure->id,
                            'teacher_subject_assignment_id' => null,
                            'academic_year_id' => null,
                            'semester_id' => null,
                            'parent_cp_id' => $cp->id,
                            'parent_tp_id' => null,
                            'outcome_type' => 'TP',
                            'title' => $tpTitle,
                            'description' => $tpDescription,
                            'sequence_number' => 1,
                            'version_code' => 'KBC-PANCA-CINTA-V1',
                            'is_current' => true,
                            'status' => 'PUBLISHED',
                            'author_user_id' => null,
                            'metadata' => [
                                'is_kbc_master' => true,
                                'kbc_model' => 'Pembelajaran Mendalam Panca Cinta',
                                'grade_level' => $gradeLevel,
                                'phase' => data_get($cpMetadata, 'phase'),
                                'subject_code' => $subjectCode,
                                'cp_code' => $cp->code,
                                'panca_cinta_pillars' => self::PANCA_CINTA_PILLARS,
                                'deep_learning_principles' => self::DEEP_LEARNING_PRINCIPLES,
                                'learning_stages' => self::LEARNING_STAGES,
                            ],
                        ]
                    );

                    $atpCode = 'ATP-KBC-'.$cp->code.'-'.$gradeLevel;
                    TenantLearningOutcome::query()->updateOrCreate(
                        [
                            'tenant_curriculum_registration_id' => $registrations[$versionId]->id,
                            'multi_curriculum_version_id' => $versionId,
                            'code' => $atpCode,
                        ],
                        [
                            'tenant_id' => $madrasahTenantId,
                            'curriculum_owner_id' => $ownerId,
                            'subject_id' => $subjectId,
                            'multi_curriculum_structure_id' => $structure->id,
                            'teacher_subject_assignment_id' => null,
                            'academic_year_id' => null,
                            'semester_id' => null,
                            'parent_cp_id' => $cp->id,
                            'parent_tp_id' => $tp->id,
                            'outcome_type' => 'ATP',
                            'title' => 'Alur Tujuan Pembelajaran Panca Cinta — '.$cpMetadata['title'].' ('.$gradeLevel.')',
                            'description' => 'Alur bertahap untuk '.$tpTitle.': Memahami (membangun kesadaran dan pengetahuan), Mengaplikasi (praktik bermakna dan menggembirakan), lalu Merefleksi (menilai proses, hasil, serta kontribusi terhadap lima pilar Panca Cinta). Prinsip mindful, meaningful, dan joyful hadir sepanjang alur.',
                            'sequence_number' => 1,
                            'version_code' => 'KBC-PANCA-CINTA-V1',
                            'is_current' => true,
                            'status' => 'PUBLISHED',
                            'author_user_id' => null,
                            'metadata' => [
                                'is_kbc_master' => true,
                                'kbc_model' => 'Pembelajaran Mendalam Panca Cinta',
                                'grade_level' => $gradeLevel,
                                'phase' => data_get($cpMetadata, 'phase'),
                                'subject_code' => $subjectCode,
                                'cp_code' => $cp->code,
                                'tp_code' => $tpCode,
                                'panca_cinta_pillars' => self::PANCA_CINTA_PILLARS,
                                'deep_learning_principles' => self::DEEP_LEARNING_PRINCIPLES,
                                'learning_stages' => self::LEARNING_STAGES,
                            ],
                        ]
                    );
                }
            }
        });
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

    private function gradeVerb(int $grade): string
    {
        return $grade <= 2
            ? 'mengenali, memahami, dan mempraktikkan dengan bimbingan'
            : ($grade <= 4
                ? 'memahami, menerapkan, dan mengomunikasikan'
                : 'menganalisis, menerapkan, dan merefleksikan secara lebih mandiri');
    }

    private function principlesText(): string
    {
        return implode(', ', self::DEEP_LEARNING_PRINCIPLES);
    }

    private function pillarsText(): string
    {
        return implode('; ', self::PANCA_CINTA_PILLARS);
    }
}
