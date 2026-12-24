<?php

namespace Database\Seeders;

use App\Models\MultiCurriculumStructure;
use App\Models\MultiCurriculumVersion;
use App\Models\MultiLearningOutcome;
use App\Models\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class MadrasahIbtidaiyahMasterCpSeeder extends Seeder
{
    /**
     * Elemen diringkas/parafrase dari CP resmi MI. Teks ini bukan pengganti
     * dokumen regulasi atau ATP operasional yang disusun oleh madrasah.
     */
    private const SUBJECT_ELEMENTS = [
        'ALQURAN_HADIS' => [
            ['TAJWID', 'Tajwid', 'huruf hijaiyah, tanda baca, makharijul huruf, dan kaidah bacaan sesuai tahap perkembangan fase'],
            ['AL_QURAN_HADIS', 'Al-Qur’an dan Hadis', 'membaca, menghafal, memahami pesan surah pilihan dan hadis tematik, serta membiasakan pengamalannya'],
        ],
        'AKIDAH_AKHLAK' => [
            ['AKIDAH', 'Akidah', 'kalimat syahadat, rukun iman, sifat-sifat Allah, dan al-Asma’ al-Husna sesuai cakupan fase'],
            ['AKHLAK_ADAB', 'Akhlak dan Adab', 'kalimah tayyibah, kebersihan, kejujuran, kasih sayang, adab kepada Allah, diri sendiri, keluarga, dan sesama'],
            ['KISAH_KETELADANAN', 'Kisah Keteladanan', 'kisah nabi, rasul, dan tokoh teladan serta nilai yang dapat diterapkan dalam kehidupan'],
        ],
        'FIKIH' => [
            ['IBADAH', 'Ibadah', 'bersuci, salat, puasa, zakat, dan ibadah harian sesuai kompetensi fase'],
            ['MUAMALAH_DAN_ADAB', 'Muamalah dan Adab', 'ketentuan dasar hubungan antarmanusia, tanggung jawab, kepedulian, dan perilaku sesuai tuntunan fikih'],
        ],
        'SEJARAH_KEBUDAYAAN_ISLAM' => [
            ['SEJARAH_ISLAM', 'Sejarah Kebudayaan Islam', 'peristiwa dan perkembangan sejarah Islam sesuai lingkup materi MI pada fase'],
            ['KETELADANAN_TOKOH', 'Keteladanan Tokoh Islam', 'keteladanan Rasulullah, keluarga, sahabat, dan tokoh Islam serta penerapannya dalam kehidupan'],
        ],
        'BAHASA_ARAB' => [
            ['MENYIMAK_BERBICARA', 'Menyimak dan Berbicara', 'memahami kosakata, ungkapan, dan informasi lisan serta menggunakannya dalam interaksi sederhana sesuai topik fase'],
            ['MEMBACA_MENULIS', 'Membaca dan Menulis', 'mengenali unsur bahasa, membaca teks sederhana, memahami makna, dan menulis ungkapan sesuai topik fase'],
        ],
        'PENDIDIKAN_PANCASILA' => [
            ['PANCASILA', 'Pancasila', 'simbol dan nilai Pancasila serta penerapannya dalam kehidupan sehari-hari'],
            ['UUD_1945', 'Undang-Undang Dasar Negara Republik Indonesia Tahun 1945', 'aturan, hak, kewajiban, dan kesepakatan dalam lingkungan keluarga, madrasah, dan masyarakat'],
            ['BHINNEKA_TUNGGAL_IKA', 'Bhinneka Tunggal Ika', 'identitas, keberagaman, sikap saling menghargai, dan hidup rukun'],
            ['NKRI', 'Negara Kesatuan Republik Indonesia', 'lingkungan, wilayah, persatuan, kerja sama, dan tanggung jawab sebagai warga negara'],
        ],
        'BAHASA_INDONESIA' => [
            ['MENYIMAK', 'Menyimak', 'memahami informasi, instruksi, percakapan, dan teks lisan sesuai konteks'],
            ['MEMBACA_MEMIRSA', 'Membaca dan Memirsa', 'membaca lancar, memahami informasi tersurat dan tersirat, serta memaknai teks visual dan multimodal'],
            ['BERBICARA_MEMPRESENTASIKAN', 'Berbicara dan Mempresentasikan', 'menyampaikan gagasan, tanggapan, dan informasi secara santun, runtut, dan sesuai tujuan'],
            ['MENULIS', 'Menulis', 'menyampaikan gagasan dan informasi dalam tulisan dengan kosakata, struktur, dan kaidah kebahasaan sesuai fase'],
        ],
        'MATEMATIKA' => [
            ['BILANGAN', 'Bilangan', 'pemahaman bilangan, nilai tempat, operasi hitung, dan pemecahan masalah kontekstual'],
            ['ALJABAR', 'Aljabar', 'pola, relasi, kalimat matematika, dan penalaran tentang kuantitas sesuai fase'],
            ['PENGUKURAN_GEOMETRI', 'Pengukuran dan Geometri', 'pengukuran besaran, bangun datar dan ruang, posisi, serta hubungan keruangan'],
            ['ANALISIS_DATA', 'Analisis Data dan Peluang', 'mengumpulkan, mengelompokkan, menyajikan, dan menafsirkan data serta peluang sederhana'],
        ],
        'IPAS' => [
            ['PEMAHAMAN_IPAS', 'Pemahaman IPAS', 'fenomena alam dan sosial, makhluk hidup dan lingkungannya, materi, energi, bumi, masyarakat, serta keterkaitan ruang dan waktu'],
            ['KETERAMPILAN_PROSES', 'Keterampilan Proses', 'mengamati, mempertanyakan, memprediksi, menyelidiki, mengolah bukti, menyimpulkan, dan mengomunikasikan hasil'],
        ],
        'PJOK' => [
            ['TERAMPIL_BERGERAK', 'Terampil Bergerak', 'keterampilan gerak fundamental dan penerapannya dalam berbagai aktivitas jasmani'],
            ['BELAJAR_MELALUI_GERAK', 'Belajar melalui Gerak', 'aturan, strategi, kolaborasi, tanggung jawab, dan fair play dalam aktivitas jasmani'],
            ['GAYA_HIDUP_AKTIF', 'Bergaya Hidup Aktif', 'partisipasi dalam aktivitas jasmani dan pemahaman manfaat aktivitas fisik'],
            ['HIDUP_SEHAT', 'Memilih Hidup yang Menyehatkan', 'kebugaran, kebersihan, gizi seimbang, keselamatan, dan perilaku hidup sehat'],
        ],
        'SENI_BUDAYA' => [
            ['MENGALAMI_MEREFLEKSIKAN', 'Mengalami dan Merefleksikan', 'mengamati, mengeksplorasi, merespons, dan merefleksikan pengalaman serta karya seni'],
            ['BERKARYA_DAN_BERDAMPAK', 'Berpikir Artistik, Mencipta, dan Berdampak', 'mengembangkan gagasan, menggunakan media dan teknik seni, menciptakan karya, serta mengaitkannya dengan lingkungan'],
        ],
        'MUATAN_LOKAL' => [
            ['PENGETAHUAN_LOKAL', 'Pengetahuan dan Kearifan Lokal', 'mengenali bahasa, budaya, lingkungan, potensi, dan kearifan lokal yang ditetapkan oleh madrasah'],
            ['PRAKTIK_LOKAL', 'Praktik Kontekstual', 'menerapkan pengetahuan dan keterampilan lokal melalui karya, praktik, atau pemecahan masalah di lingkungan sekitar'],
        ],
        'BAHASA_INGGRIS' => [
            ['MENYIMAK_BERBICARA', 'Menyimak dan Berbicara', 'memahami dan menggunakan ungkapan lisan sederhana untuk berinteraksi sesuai konteks dan topik fase'],
            ['MEMBACA_MEMIRSA_MENULIS', 'Membaca, Memirsa, dan Menulis', 'memahami teks sederhana serta menyampaikan informasi melalui kata, frasa, dan kalimat sesuai perkembangan fase'],
        ],
        'KODING_AI' => [
            ['BERPIKIR_KOMPUTASIONAL', 'Berpikir Komputasional', 'memecahkan masalah sederhana secara sistematis dan menyusun instruksi logis serta terstruktur'],
            ['LITERASI_DIGITAL', 'Literasi Digital', 'memahami perangkat dan teknologi digital, menggunakan internet, serta menjaga keamanan informasi pribadi'],
            ['LITERASI_ETIKA_AI', 'Literasi dan Etika Kecerdasan Artifisial', 'memahami konsep, manfaat, keterbatasan, dampak, dan etika penggunaan kecerdasan artifisial'],
            ['PEMANFAATAN_AI', 'Pemanfaatan dan Pengembangan Kecerdasan Artifisial', 'mengeksplorasi pola, klasifikasi, dan simulasi sederhana serta memahami pengaruh data masukan terhadap hasil sistem'],
        ],
    ];

    private const EXPECTED_SUBJECTS_BY_PHASE = [
        'A' => ['ALQURAN_HADIS', 'AKIDAH_AKHLAK', 'FIKIH', 'BAHASA_ARAB', 'PENDIDIKAN_PANCASILA', 'BAHASA_INDONESIA', 'MATEMATIKA', 'PJOK', 'SENI_BUDAYA', 'MUATAN_LOKAL'],
        'B' => ['ALQURAN_HADIS', 'AKIDAH_AKHLAK', 'FIKIH', 'SEJARAH_KEBUDAYAAN_ISLAM', 'BAHASA_ARAB', 'PENDIDIKAN_PANCASILA', 'BAHASA_INDONESIA', 'MATEMATIKA', 'IPAS', 'PJOK', 'SENI_BUDAYA', 'BAHASA_INGGRIS', 'MUATAN_LOKAL'],
        'C' => ['ALQURAN_HADIS', 'AKIDAH_AKHLAK', 'FIKIH', 'SEJARAH_KEBUDAYAAN_ISLAM', 'BAHASA_ARAB', 'PENDIDIKAN_PANCASILA', 'BAHASA_INDONESIA', 'MATEMATIKA', 'IPAS', 'PJOK', 'SENI_BUDAYA', 'BAHASA_INGGRIS', 'KODING_AI', 'MUATAN_LOKAL'],
    ];

    private const KBC_SUBJECTS = [
        'ALQURAN_HADIS',
        'AKIDAH_AKHLAK',
        'FIKIH',
        'SEJARAH_KEBUDAYAAN_ISLAM',
        'BAHASA_ARAB',
    ];

    private const PANCA_CINTA = [
        'CINTA_ALLAH_RASUL',
        'CINTA_ILMU',
        'CINTA_LINGKUNGAN',
        'CINTA_DIRI_SESAMA',
        'CINTA_TANAH_AIR',
    ];

    private const PHASE_VERBS = [
        'A' => 'mengenali, memahami dasar, dan mempraktikkan dengan bimbingan',
        'B' => 'memahami, menerapkan, dan menjelaskan dalam situasi yang beragam',
        'C' => 'menganalisis, mengaitkan, menerapkan, dan mengomunikasikan secara lebih mandiri',
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            // This seeder owns only the explicitly versioned KMA 1503/2025
            // catalogue. Never populate unrelated curriculum versions.
            $phaseNodesByVersion = MultiCurriculumStructure::query()
                ->join('multi_curriculum_versions as versions', 'versions.id', '=', 'multi_curriculum_structures.multi_curriculum_version_id')
                ->where('versions.tenant_id', Tenant::SYSTEM_TENANT_ID)
                ->where('versions.version_code', 'KMA-1503-2025')
                ->where('multi_curriculum_structures.node_type', 'PHASE')
                ->whereIn('multi_curriculum_structures.code', ['FASE_A', 'FASE_B', 'FASE_C'])
                ->where('multi_curriculum_structures.status', 'ACTIVE')
                ->select('multi_curriculum_structures.*')
                ->get()
                ->groupBy('multi_curriculum_version_id');

            if ($phaseNodesByVersion->isEmpty()) {
                throw new \RuntimeException(
                    'Master CP MI membutuhkan node FASE_A, FASE_B, dan FASE_C. Jalankan CurriculumRegistryBootstrapSeeder terlebih dahulu.'
                );
            }

            $processedVersions = [];

            foreach ($phaseNodesByVersion as $versionId => $versionPhaseNodes) {
                $phaseNodes = $versionPhaseNodes->keyBy(
                    fn (MultiCurriculumStructure $node): string => substr($node->code, -1)
                );

                if ($phaseNodes->count() !== 3) {
                    throw new \RuntimeException(
                        "Versi kurikulum {$versionId} harus memiliki node FASE_A, FASE_B, dan FASE_C."
                    );
                }

                foreach ($phaseNodes as $phaseCode => $phaseNode) {
                    $subjects = MultiCurriculumStructure::query()
                        ->where('node_type', 'SUBJECT')
                        ->where('parent_id', $phaseNode->id)
                        ->where('multi_curriculum_version_id', $versionId)
                        ->where('status', 'ACTIVE')
                        ->where('is_official', true)
                        ->orderBy('sort_order')
                        ->get();

                    $actualSubjectCodes = $subjects->map(fn (MultiCurriculumStructure $node): string => strtoupper((string) (
                        data_get($node->metadata, 'subject_code')
                        ?: preg_replace('/^FASE_[ABC]_/', '', $node->code)
                    )))->all();
                    $expectedSubjectCodes = self::EXPECTED_SUBJECTS_BY_PHASE[$phaseCode];
                    sort($actualSubjectCodes);
                    sort($expectedSubjectCodes);

                    if ($actualSubjectCodes !== $expectedSubjectCodes) {
                        throw new \RuntimeException(
                            "Daftar mapel Fase {$phaseCode} pada versi {$versionId} tidak lengkap atau tidak sesuai registry MI."
                        );
                    }

                    foreach ($subjects as $subjectNode) {
                        $subjectCode = strtoupper((string) (
                            data_get($subjectNode->metadata, 'subject_code')
                            ?: preg_replace('/^FASE_[ABC]_/', '', $subjectNode->code)
                        ));

                        $elements = self::SUBJECT_ELEMENTS[$subjectCode] ?? null;

                        if (!$elements) {
                            throw new \RuntimeException(
                                "Belum ada definisi elemen CP untuk mapel {$subjectCode} pada Fase {$phaseCode}."
                            );
                        }

                        $gradeNumbers = data_get($subjectNode->metadata, 'applicable_grades', []);
                        if (!is_array($gradeNumbers) || $gradeNumbers === []) {
                            $gradeNumbers = data_get($phaseNode->metadata, 'grades', []);
                        }

                        $gradeLevels = array_values(array_map(
                            static fn ($grade): string => str_starts_with((string) $grade, 'MI_')
                                ? (string) $grade
                                : 'MI_' . $grade,
                            $gradeNumbers
                        ));

                        foreach ($elements as $index => [$elementCode, $elementTitle, $focus]) {
                            $code = 'CP-' . $subjectCode . '-' . $phaseCode . '-' . $elementCode;
                            $title = $elementTitle . ' — ' . $subjectNode->title . ' Fase ' . $phaseCode;
                            $description = 'Pada akhir Fase ' . $phaseCode . ' (kelas '
                                . implode(' dan ', array_map(
                                    static fn (string $grade): string => str_replace('MI_', '', $grade),
                                    $gradeLevels
                                ))
                                . ' MI), peserta didik mampu '
                                . self::PHASE_VERBS[$phaseCode] . ' '
                                . $focus . '.';

                            $metadata = [
                                'title' => $title,
                                'element' => $elementTitle,
                                'phase' => 'FASE_' . $phaseCode,
                                'grade_levels' => $gradeLevels,
                                'subject_code' => $subjectCode,
                                'sort_order' => $index + 1,
                                // Editable teacher-review candidates, not official CP
                                // transcriptions. No regulatory source/checksum is asserted.
                                'candidate_origin' => 'GENERATED_MI_FRAMEWORK_TEMPLATE',
                                'candidate_version' => 'KMA-1503-2025',
                                'verification_status' => 'PENDING',
                                'requires_teacher_review' => true,
                                'official_source_attached' => false,
                                'content_note' => $subjectCode === 'MUATAN_LOKAL'
                                    ? 'Kandidat muatan lokal. Madrasah wajib mengganti atau melengkapi rumusan berdasarkan kurikulum lokal yang disahkan.'
                                    : 'Kandidat elemen untuk telaah guru; bukan redaksi CP resmi dan tidak boleh diperlakukan sebagai CP terverifikasi.',
                            ];

                            if (in_array($subjectCode, self::KBC_SUBJECTS, true)) {
                                $metadata['kbc_values'] = self::PANCA_CINTA;
                                $metadata['kbc_integration'] = 'Penguatan nilai Panca Cinta dilakukan melalui keteladanan, kasih sayang, adab, kepedulian, dan praktik pembelajaran; tidak mengubah substansi kompetensi CP.';
                            }

                            if ($subjectCode === 'MUATAN_LOKAL') {
                                $metadata['requires_local_adaptation'] = true;
                            }

                            $candidate = MultiLearningOutcome::query()->firstOrNew([
                                'multi_curriculum_version_id' => $subjectNode->multi_curriculum_version_id,
                                'code' => $code,
                            ]);

                            if ($candidate->exists && (
                                (string) $candidate->tenant_id !== (string) $subjectNode->tenant_id
                                || (string) $candidate->multi_curriculum_structure_id !== (string) $subjectNode->id
                                || $candidate->outcome_type !== 'CP'
                            )) {
                                throw new \RuntimeException("Curriculum candidate identity conflict for {$code}.");
                            }

                            // Preserve a genuine verified artifact import. This
                            // template seeder must never downgrade or rewrite it.
                            if ($candidate->exists
                                && $candidate->is_official
                                && !$candidate->is_editable
                                && $candidate->source_id
                                && preg_match('/^[a-f0-9]{64}$/i', (string) $candidate->source_checksum) === 1
                                && $candidate->verification_status === 'ARTIFACT_CHECKSUM_VERIFIED') {
                                continue;
                            }

                            // Do not overwrite a teacher-edited candidate on reseed.
                            if ($candidate->exists
                                && !$candidate->is_official
                                && $candidate->is_editable
                                && data_get($candidate->metadata, 'candidate_origin') === 'GENERATED_MI_FRAMEWORK_TEMPLATE') {
                                continue;
                            }

                            $candidate->forceFill([
                                'tenant_id' => $subjectNode->tenant_id,
                                'multi_curriculum_structure_id' => $subjectNode->id,
                                'code' => $code,
                                'outcome_type' => 'CP',
                                'description' => $description,
                                'status' => 'DRAFT',
                                'is_official' => false,
                                'is_editable' => true,
                                'source_id' => null,
                                'source_locator' => 'KANDIDAT_GURU:KMA-1503-2025',
                                'source_checksum' => null,
                                'verification_status' => 'PENDING',
                                'verified_at' => null,
                                'metadata' => $metadata,
                            ])->save();
                        }

                        if ($subjectCode === 'MUATAN_LOKAL') {
                            // PLBJ is a separately selectable local-content candidate,
                            // not an alias for the whole MUATAN_LOKAL subject.
                            $plbjCode = 'FASE_' . $phaseCode . '_MULOK_PLBJ';
                            $plbj = MultiCurriculumStructure::query()->firstOrNew([
                                'multi_curriculum_version_id' => $versionId,
                                'code' => $plbjCode,
                            ]);
                            if ($plbj->exists && (
                                (string) $plbj->tenant_id !== (string) $subjectNode->tenant_id
                                || $plbj->node_type !== 'LOCAL_CONTENT_CATEGORY'
                                || (string) $plbj->parent_id !== (string) $subjectNode->id
                            )) {
                                throw new \RuntimeException("Local-content identity conflict for {$plbjCode}.");
                            }
                            if ($plbj->exists
                                && data_get($plbj->metadata, 'local_subject_code') === 'PLBJ'
                                && data_get($plbj->metadata, 'requires_teacher_review') === true) {
                                continue;
                            }

                            $plbj->forceFill([
                                'tenant_id' => $subjectNode->tenant_id,
                                'multi_curriculum_version_id' => $versionId,
                                'parent_id' => $subjectNode->id,
                                'node_type' => 'LOCAL_CONTENT_CATEGORY',
                                'code' => $plbjCode,
                                'title' => 'Pendidikan Lingkungan dan Budaya Jakarta (PLBJ)',
                                'sort_order' => 90,
                                'status' => 'ACTIVE',
                                'is_official' => false,
                                'is_editable' => true,
                                'source_id' => null,
                                'source_locator' => 'KANDIDAT_GURU:PLBJ',
                                'source_checksum' => null,
                                'verification_status' => 'PENDING',
                                'verified_at' => null,
                                'metadata' => [
                                    'local_subject_code' => 'PLBJ',
                                    'local_content_parent' => 'MUATAN_LOKAL',
                                    'requires_teacher_review' => true,
                                    'requires_local_adaptation' => true,
                                ],
                            ])->save();
                        }

                        $processedVersions[$subjectNode->multi_curriculum_version_id] = true;
                    }
                }
            }

            foreach (array_keys($processedVersions) as $versionId) {
                $version = MultiCurriculumVersion::query()->findOrFail($versionId);
                $metadata = $version->metadata ?? [];
                $metadata['cp_candidate_templates_seeded'] = true;
                $metadata['cp_candidate_templates_seeded_at'] ??= now()->toIso8601String();
                // Do not alter the official artifact-import flag here. The registry
                // bootstrap owns that field; these rows are only teacher candidates.
                $version->metadata = $metadata;
                $version->save();
            }
        });
    }
}
