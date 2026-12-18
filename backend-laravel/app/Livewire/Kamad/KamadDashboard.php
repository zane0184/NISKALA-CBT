<?php

namespace App\Livewire\Kamad;

use App\Models\AcademicYear;
use App\Models\Exam;
use App\Models\ExamAttemptScoreCurrent;
use App\Models\ExamParticipant;
use App\Models\Question;
use App\Models\StudentProfile;
use App\Models\Tenant;
use App\Models\SchoolProfile;
use App\Support\DocumentVerificationQr;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\Subject;
use App\Models\TeacherProfile;
use App\Support\SupervisionNotesStore;
use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class KamadDashboard extends Component
{
    public string $portalTitle = 'Kepala Madrasah';

    #[Locked]
    public string $pageName = 'kamad.dashboard';
    public string $noteTeacherId = '';
    public string $note = '';
    public string $followUp = '';
    public string $teacherFilter = '';
    public string $subjectFilter = '';
    public string $statusFilter = '';
    public string $teacherSearch = '';
    public string $teacherSubjectFilter = '';
    public string $performanceFilter = '';
    public string $supervisionStatus = 'Perlu Pembinaan';
    public string $supervisionDraftPreset = 'otomatis';
    public string $followUpDraftPreset = 'otomatis';
    public string $selectedAcademicYearId = '';
    public int $pkgPedagogical = 3;
    public int $pkgPersonality = 3;
    public int $pkgSocial = 3;
    public int $pkgProfessional = 3;
    public string $pkgPriority = '';
    public string $pkgCoachingNote = '';

    public function mount(?string $pageName = null): void
    {
        // Capture the server-resolved portal route once; retain only known portal pages.
        $resolvedPage = request()->route()?->getName() ?? $pageName;
        $this->pageName = in_array($resolvedPage, [
            'kamad.dashboard', 'kamad.teachers', 'kamad.reports',
            'pengawas.dashboard', 'pengawas.teachers', 'pengawas.reports',
        ], true) ? $resolvedPage : 'kamad.dashboard';

        $user = auth()->user();
        abort_unless($user && $user->hasExactlyOneOfRoles(['KAMAD', 'PENGAWAS_MADRASAH']), 403);
        $this->portalTitle = $user->hasExactRole('PENGAWAS_MADRASAH') ? 'Pengawas Madrasah' : 'Kepala Madrasah';
        abort_unless($user->hasPermission('executive.dashboard'), 403);

        $activeAcademicYear = AcademicYear::query()->where('is_active', true)->orderByDesc('created_at')->first();
        $this->selectedAcademicYearId = (string) ($activeAcademicYear?->id ?? '');
    }

    public function updatedSelectedAcademicYearId(): void
    {
        if (! $this->validateSelectedAcademicYear()) {
            return;
        }

        $this->noteTeacherId = '';
        $this->resetPkgAssessmentState();
    }

    private function validateSelectedAcademicYear(): bool
    {
        if ($this->selectedAcademicYearId !== ''
            && ! AcademicYear::query()->whereKey($this->selectedAcademicYearId)->exists()) {
            $this->addError('selectedAcademicYearId', 'Periode akademik yang dipilih tidak tersedia.');

            return false;
        }

        $this->resetValidation('selectedAcademicYearId');

        return true;
    }

    private function resetPkgAssessmentState(): void
    {
        $this->pkgPedagogical = 3;
        $this->pkgPersonality = 3;
        $this->pkgSocial = 3;
        $this->pkgProfessional = 3;
        $this->pkgPriority = '';
        $this->pkgCoachingNote = '';
    }

    private function kamadIdentityData(): array
    {
        $school = SchoolProfile::query()->first();
        $status = trim((string) ($school?->principalEmploymentStatus() ?? ''));
        $nip = trim((string) ($school?->principal_nip ?? ''));
        $validStatus = in_array($status, ['ASN', 'Non-ASN'], true);
        $validNip = $status !== 'ASN' || preg_match('/^\d{18}$/', $nip) === 1;

        return [
            'name' => trim((string) ($school?->principal_name ?? '')),
            'employment_status' => $validStatus ? $status : null,
            'nip' => $status === 'ASN' && $validNip ? $nip : null,
            'nip_label' => $status === 'Non-ASN' && $validStatus ? 'Tidak dipersyaratkan' : ($validNip && $validStatus ? $nip : null),
            'is_valid' => $validStatus && $validNip,
        ];
    }

    private function notesForSelectedPeriod(string $teacherUserId): array
    {
        $notes = SupervisionNotesStore::forTeacher($teacherUserId);

        if ($this->selectedAcademicYearId === '') {
            return $notes;
        }

        return array_values(array_filter($notes, fn (array $entry): bool =>
            (string) ($entry['academic_year_id'] ?? '') === $this->selectedAcademicYearId
        ));
    }

    public function selectTeacher(string $teacherUserId): void
    {
        $this->teacherProfile($teacherUserId);

        if ($this->noteTeacherId !== $teacherUserId) {
            $this->resetPkgAssessmentState();
        }

        $this->noteTeacherId = $teacherUserId;
        $this->note = '';
        $this->followUp = '';
    }

    public function closeTeacherDetails(): void
    {
        $this->noteTeacherId = '';
        $this->note = '';
        $this->followUp = '';
        $this->supervisionDraftPreset = 'otomatis';
        $this->followUpDraftPreset = 'otomatis';
    }

    private function pengawasDraftContext(): array
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->hasExactlyOneOfRoles(['PENGAWAS_MADRASAH']), 403);
        $teacher = $this->teacherProfile($this->noteTeacherId);

        return [$teacher, $this->teacherMetrics($teacher)];
    }

    private function supervisionDraftText(TeacherProfile $teacher, array $metrics, string $preset, bool $followUp): string
    {
        abort_unless(in_array($preset, ['otomatis', 'pemetaan', 'ujian', 'analisis', 'ketuntasan', 'capaian'], true), 422);
        $focus = $preset;
        if ($focus === 'otomatis') {
            $focus = (float) $metrics['mapped_percent'] < 100 ? 'pemetaan'
                : ((int) $metrics['exam_count'] > (int) $metrics['completed_exams'] ? 'ujian'
                : (! $metrics['analysis_available'] ? 'analisis'
                : (is_numeric($metrics['completion_percent']) && (float) $metrics['completion_percent'] < 75 ? 'ketuntasan' : 'capaian')));
        }

        $mapped = number_format((float) $metrics['mapped_percent'], 1, ',', '.');
        $examCount = (int) $metrics['exam_count'];
        $completed = (int) $metrics['completed_exams'];
        $completion = is_numeric($metrics['completion_percent']) ? number_format((float) $metrics['completion_percent'], 1, ',', '.').'%' : 'belum tersedia';
        $analysis = $metrics['analysis_available'] ? 'tersedia' : 'belum tersedia';
        $average = is_numeric($metrics['average_score']) ? number_format((float) $metrics['average_score'], 2, ',', '.') : 'belum tersedia';
        $score = number_format((float) $metrics['performance_score'], 1, ',', '.');
        $recommendations = [
            'pemetaan' => 'lengkapi dan validasi pemetaan setiap butir soal terhadap CP/TP/ATP yang relevan sebelum digunakan pada asesmen berikutnya.',
            'ujian' => 'rapikan perencanaan dan pelaksanaan ujian CBT agar ujian yang telah disusun dapat dituntaskan sesuai jadwal dan terdokumentasi.',
            'analisis' => 'lakukan analisis butir setelah ujian selesai, kemudian gunakan hasilnya untuk memperbaiki kualitas soal dan pembelajaran.',
            'ketuntasan' => 'telaah hasil belajar siswa, identifikasi kompetensi yang belum tuntas, lalu siapkan remedial dan pengayaan berdasarkan hasil asesmen.',
            'capaian' => 'pertahankan praktik CBT yang sudah berjalan dan gunakan hasil analisis sebagai dasar peningkatan mutu asesmen berikutnya.',
        ];
        $actions = [
            'pemetaan' => 'Guru memeriksa bank soal, melengkapi relasi CP/TP/ATP, lalu meninjau kembali butir yang belum terpetakan bersama koordinator kurikulum.',
            'ujian' => 'Guru menyusun jadwal pelaksanaan untuk ujian yang belum terlaksana, memastikan peserta dan perangkat siap, lalu menutup ujian sesuai prosedur.',
            'analisis' => 'Guru mengolah hasil ujian, meninjau kualitas butir dan distribusi nilai, serta mencatat perbaikan soal untuk pelaksanaan berikutnya.',
            'ketuntasan' => 'Guru menyusun daftar siswa yang memerlukan pendampingan, melaksanakan remedial/pengayaan, dan mencatat perubahan ketuntasan pada asesmen berikutnya.',
            'capaian' => 'Pada supervisi berikutnya, bandingkan indikator CBT dengan periode ini dan dokumentasikan peningkatan serta praktik baik yang dapat dipertahankan.',
        ];

        if ($followUp) {
            return 'Tindak lanjut: '.$actions[$focus].' Target pemantauan: pemetaan '.$mapped.'%; ujian '.$completed.'/'.$examCount.'; analisis butir '.$analysis.'; ketuntasan '.$completion.'.';
        }

        return 'Hasil pemantauan CBT '.$teacher->full_name.': bank soal '.(int) $metrics['question_count'].' butir, pemetaan CP/TP '.$mapped.'%, ujian terlaksana '.$completed.'/'.$examCount.', analisis butir '.$analysis.', rata-rata nilai '.$average.', ketuntasan '.$completion.', dan skor kinerja '.$score.'% ('.$metrics['predicate'].'). Rekomendasi supervisi: '.$recommendations[$focus];
    }

    private function appendSupervisionDraft(string $current, string $draft): string
    {
        $current = trim($current);
        return mb_substr($current === '' ? $draft : $current."\n\n".$draft, 0, 5000);
    }

    public function insertSupervisionDraft(): void
    {
        [$teacher, $metrics] = $this->pengawasDraftContext();
        $this->note = $this->appendSupervisionDraft($this->note, $this->supervisionDraftText($teacher, $metrics, $this->supervisionDraftPreset, false));
    }

    public function insertKamadTextPreset(string $field, string $preset): void
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->hasExactlyOneOfRoles(['KAMAD']), 403);

        $presets = [
            'pkgPriority' => [
                'pemetaan' => 'Mengikuti penguatan pemetaan CP, TP, dan ATP serta penyelarasan kisi-kisi dengan tujuan pembelajaran.',
                'analisis' => 'Mengembangkan kompetensi analisis butir soal dan pemanfaatan hasil asesmen untuk perbaikan pembelajaran.',
                'digital' => 'Meningkatkan pemanfaatan asesmen digital yang inklusif, valid, dan berorientasi pada kebutuhan belajar siswa.',
            ],
            'pkgCoachingNote' => [
                'apresiasi' => 'Apresiasi atas pelaksanaan tugas dan praktik baik yang telah ditunjukkan. Pertahankan konsistensi serta dokumentasikan bukti pelaksanaannya.',
                'perencanaan' => 'Perlu penguatan perencanaan pembelajaran dan asesmen agar tujuan, instrumen, serta tindak lanjut belajar saling selaras.',
                'refleksi' => 'Lakukan refleksi berkala terhadap proses dan hasil pembelajaran, kemudian gunakan temuannya untuk menyusun perbaikan yang terukur.',
            ],
            'note' => [
                'apresiasi' => 'Kamad mengapresiasi upaya dan praktik baik yang telah dilaksanakan. Pertahankan konsistensi serta terus tingkatkan mutu pembelajaran.',
                'evaluasi' => 'Hasil pembinaan: perlu dilakukan evaluasi terhadap perencanaan, pelaksanaan, dan asesmen pembelajaran berdasarkan bukti yang tersedia.',
                'pendampingan' => 'Kamad akan melakukan pendampingan untuk membantu mengidentifikasi kendala dan menentukan langkah perbaikan yang realistis.',
            ],
            'followUp' => [
                'monitoring' => 'Guru menyusun langkah perbaikan dan bukti pelaksanaan; Kamad memantau progres pada pertemuan pembinaan berikutnya.',
                'pengembangan' => 'Guru mengikuti kegiatan pengembangan keprofesian yang relevan, menerapkan hasilnya dalam pembelajaran, dan mendokumentasikan praktik baik.',
                'evaluasi' => 'Tinjau hasil tindak lanjut pada periode berikutnya dengan membandingkan bukti awal, capaian, dan aspek yang masih perlu diperbaiki.',
            ],
        ];

        abort_unless(isset($presets[$field][$preset]), 422);

        $current = (string) $this->{$field};
        $limit = $field === 'pkgPriority' ? 2000 : 5000;
        $this->{$field} = mb_substr($this->appendSupervisionDraft($current, $presets[$field][$preset]), 0, $limit);
    }

    public function insertFollowUpDraft(): void
    {
        [$teacher, $metrics] = $this->pengawasDraftContext();
        $this->followUp = $this->appendSupervisionDraft($this->followUp, $this->supervisionDraftText($teacher, $metrics, $this->followUpDraftPreset, true));
    }

    public function saveSupervisionNote(): void
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->hasExactlyOneOfRoles(['KAMAD', 'PENGAWAS_MADRASAH']), 403);
        if (! $this->validateSelectedAcademicYear()) {
            return;
        }

        $teacher = $this->teacherProfile($this->noteTeacherId);
        $data = Validator::make(
            ['note' => $this->note, 'follow_up' => $this->followUp, 'supervision_status' => $this->supervisionStatus],
            [
                'note' => ['required', 'string', 'max:5000'],
                'follow_up' => ['nullable', 'string', 'max:5000'],
                'supervision_status' => ['required', 'in:Memenuhi Standar,Perlu Pembinaan,Tindak Lanjut PKB,Terverifikasi Pengawas'],
            ]
        )->validate();

        $pkgEntry = null;
        if ($actor->hasExactRole('PENGAWAS_MADRASAH')
            && $data['supervision_status'] === 'Terverifikasi Pengawas') {
            $pkgEntry = collect($this->notesForSelectedPeriod((string) $teacher->user_id))
                ->where('entry_type', 'PKG')
                ->filter(fn (array $entry): bool => filled($entry['pkg_id'] ?? null)
                    && is_array($entry['pkg_assessment'] ?? null))
                ->last();

            if (! $pkgEntry) {
                throw ValidationException::withMessages([
                    'supervisionStatus' => 'Guru belum memiliki penilaian PKG dari Kepala Madrasah pada periode akademik yang dipilih. Pilih status supervisi umum untuk menyimpan catatan tanpa verifikasi PKG.',
                ]);
            }
        }

        $entry = SupervisionNotesStore::append(
            (string) $teacher->user_id,
            $actor->hasExactRole('PENGAWAS_MADRASAH') ? 'PENGAWAS_MADRASAH' : 'KAMAD',
            (string) $actor->name,
            $data['note'],
            $data['follow_up'] ?? null,
            $this->selectedAcademicYearId !== '' ? $this->selectedAcademicYearId : null
        );

        if ($actor->hasExactRole('PENGAWAS_MADRASAH')) {
            SupervisionNotesStore::updateEntry(
                (string) $teacher->user_id,
                (string) $entry['id'],
                ['supervision_status' => $data['supervision_status']]
            );

            if ($pkgEntry) {
                $verified = SupervisionNotesStore::verifyPkg(
                    (string) $teacher->user_id,
                    (string) $pkgEntry['pkg_id'],
                    'Terverifikasi Pengawas',
                    (string) $actor->name
                );

                if (! $verified) {
                    throw ValidationException::withMessages([
                        'supervisionStatus' => 'Penilaian PKG yang akan diverifikasi tidak lagi tersedia. Muat ulang halaman dan coba kembali.',
                    ]);
                }
            }
        }

        $this->reset(['note', 'followUp']);
        session()->flash('supervision-status', 'Catatan supervisi berhasil disimpan.');
    }


    public function savePkgAssessment(): void
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->hasExactlyOneOfRoles(['KAMAD']), 403);
        $identity = $this->kamadIdentityData();
        if (! $identity['is_valid']) {
            throw ValidationException::withMessages([
                'noteTeacherId' => 'Identitas Kamad tidak valid. Status harus ASN atau Non-ASN dan NIP 18 digit wajib diisi untuk ASN.',
            ]);
        }
        $this->validateSelectedAcademicYear();
        $teacher = $this->teacherProfile($this->noteTeacherId);
        $data = Validator::make([
            'pedagogical' => $this->pkgPedagogical, 'personality' => $this->pkgPersonality,
            'social' => $this->pkgSocial, 'professional' => $this->pkgProfessional,
            'priority' => $this->pkgPriority, 'coaching_note' => $this->pkgCoachingNote,
        ], [
            'pedagogical' => ['required', 'integer', 'between:1,4'],
            'personality' => ['required', 'integer', 'between:1,4'],
            'social' => ['required', 'integer', 'between:1,4'],
            'professional' => ['required', 'integer', 'between:1,4'],
            'priority' => ['nullable', 'string', 'max:2000'],
            'coaching_note' => ['nullable', 'string', 'max:5000'],
        ])->validate();

        $automaticScore = (float) $this->teacherMetrics($teacher)['performance_score'];
        $observedAverage = array_sum([$data['pedagogical'], $data['personality'], $data['social'], $data['professional']]) / 4;
        $observedScore = (($observedAverage - 1) / 3) * 100;
        $finalScore = round(($observedScore + $automaticScore) / 2, 1);
        $predicate = match (true) {
            $finalScore >= 91 => 'Amat Baik', $finalScore >= 76 => 'Baik',
            $finalScore >= 61 => 'Cukup', $finalScore >= 51 => 'Sedang', default => 'Kurang',
        };
        $assessment = [
            'pedagogical' => (int) $data['pedagogical'], 'personality' => (int) $data['personality'],
            'social' => (int) $data['social'], 'professional' => (int) $data['professional'],
            'competency_7_automatic' => round($automaticScore, 1), 'observed_score' => round($observedScore, 1),
            'final_score' => $finalScore, 'predicate' => $predicate,
            'priority_pkb' => trim((string) ($data['priority'] ?? '')),
            'kamad_coaching_note' => trim((string) ($data['coaching_note'] ?? '')),
            'academic_year_id' => $this->selectedAcademicYearId !== '' ? $this->selectedAcademicYearId : null,
            'assessed_at' => now('Asia/Jakarta')->toIso8601String(),
        ];

        SupervisionNotesStore::appendPkgAssessment(
            (string) $teacher->user_id,
            (string) $actor->name,
            'Penilaian Kinerja Guru (PKG) disimpan. Nilai akhir: '.$finalScore.' — '.$predicate,
            $assessment['kamad_coaching_note'] ?: $assessment['priority_pkb'],
            $assessment,
            $this->selectedAcademicYearId !== '' ? $this->selectedAcademicYearId : null
        );
        $this->resetPkgAssessmentState();
        session()->flash('supervision-status', 'Penilaian PKG berhasil disimpan dan dapat diverifikasi Pengawas.');
    }

    private function teacherProfile(string $teacherUserId): TeacherProfile
    {
        abort_unless($teacherUserId !== '', 404);

        return TeacherProfile::query()
            ->with(['user', 'subjectAssignments.subject'])
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->where('user_id', $teacherUserId)
            ->firstOrFail();
    }

    private function teacherMetrics(TeacherProfile $teacher): array
    {
        $userId = (string) $teacher->user_id;
        $assignments = $teacher->subjectAssignments;
        if ($this->selectedAcademicYearId !== '') {
            $assignments = $assignments->where('academic_year_id', $this->selectedAcademicYearId);
        }
        $assignmentIds = $assignments->pluck('id');
        $subjectIds = $assignments->pluck('subject_id')->filter()->unique()->values();

        $questions = Question::query()->where('owner_user_id', $userId);
        if ($this->selectedAcademicYearId !== '') {
            // Questions have no academic-year column; scope the teacher's bank
            // to subjects assigned in the selected academic year.
            $questions->when($subjectIds->isEmpty(),
                fn ($query) => $query->whereRaw('1 = 0'),
                fn ($query) => $query->whereIn('subject_id', $subjectIds)
            );
        }
        $questionCount = (clone $questions)->count();
        $mappedCount = (clone $questions)->whereHas('currentVersion', function ($query) {
            $query->where(function ($mapped) {
                $mapped->whereNotNull('learning_outcome_id')
                    ->orWhereNotNull('learning_objective_id')
                    ->orWhereHas('curriculumMappings')
                    ->orWhereHas('structureMappings');
            });
        })->count();

        $exams = Exam::query()->where(function ($query) use ($userId, $assignmentIds) {
            $query->where('created_by', $userId);
            if ($assignmentIds->isNotEmpty()) {
                $query->orWhereHas('assessment', fn ($assessment) =>
                    $assessment->whereIn('teacher_subject_assignment_id', $assignmentIds)
                );
            }
        });
        if ($this->selectedAcademicYearId !== '') {
            $exams->whereHas('assessment', function ($assessment) use ($assignmentIds) {
                $assessment->where('academic_year_id', $this->selectedAcademicYearId);
                if ($assignmentIds->isNotEmpty()) {
                    $assessment->orWhereIn('teacher_subject_assignment_id', $assignmentIds);
                }
            });
        }

        $examCount = (clone $exams)->count();
        $completedExams = (clone $exams)->where(function ($query) {
            $query->where('status', 'CLOSED')
                ->orWhere(function ($published) {
                    $published->where('status', 'PUBLISHED')->whereNotNull('end_at')->where('end_at', '<=', now('Asia/Jakarta'));
                });
        })->count();
        $activeExams = (clone $exams)->where('status', 'PUBLISHED')->whereNotNull('start_at')
            ->where('start_at', '<=', now('Asia/Jakarta'))->where('end_at', '>', now('Asia/Jakarta'))->count();

        $examIds = (clone $exams)->pluck('id');
        $notes = $this->notesForSelectedPeriod($userId);
        $latestPkgEntry = collect($notes)->where('entry_type', 'PKG')->last();
        $latestPkg = $latestPkgEntry['pkg_assessment'] ?? null;
        $scores = ExamAttemptScoreCurrent::query()->with(['currentScore', 'attempt'])
            ->whereHas('attempt', fn ($query) => $query->whereIn('exam_id', $examIds))
            ->get()->map(fn ($pointer) => $pointer->currentScore)
            ->filter(fn ($score) => $score && is_numeric($score->percentage));
        $average = $scores->isNotEmpty() ? round((float) $scores->avg('percentage'), 2) : null;
        $passCount = $scores->filter(fn ($score) => in_array(strtoupper((string) $score->grading_status), ['PASS', 'PASSED', 'TUNTAS'], true)
            || (float) $score->percentage >= 75)->count();
        $isVerified = $latestPkgEntry
            && ($latestPkgEntry['verification_status'] ?? null) === 'Terverifikasi Pengawas'
            && (string) ($latestPkgEntry['verified_pkg_id'] ?? '') === (string) ($latestPkgEntry['pkg_id'] ?? '');
        $mappingIndicator = $questionCount > 0 ? ($mappedCount / $questionCount * 100) : 0;
        $examIndicator = $examCount > 0 ? ($completedExams / $examCount * 100) : 0;
        $analysisIndicator = $examCount > 0 && $scores->isNotEmpty() ? 100 : 0;
        $completionIndicator = $scores->isNotEmpty() ? ($passCount / $scores->count() * 100) : 0;
        $performanceScore = round(($mappingIndicator + $examIndicator + $analysisIndicator + $completionIndicator) / 4, 1);

        return [
            'question_count' => $questionCount,
            'mapped_percent' => $questionCount > 0 ? round($mappedCount / $questionCount * 100, 1) : 0,
            'mapped_count' => $mappedCount,
            'exam_count' => $examCount,
            'completed_exams' => $completedExams,
            'active_exams' => $activeExams,
            'analysis_available' => $examCount > 0 && $scores->isNotEmpty(),
            'average_score' => $average,
            'completion_percent' => $scores->isNotEmpty() ? round($passCount / $scores->count() * 100, 1) : null,
            'subjects' => $assignments->pluck('subject.name')->filter()->unique()->values()->all(),
            'notes' => $notes,
            'pkg_assessment' => $latestPkg,
            'pkg_entry' => $latestPkgEntry,
            'pkg_id' => $latestPkgEntry['pkg_id'] ?? null,
            'verification_status' => $isVerified ? 'Terverifikasi Pengawas' : ($latestPkg ? 'Sudah Dinilai Kamad' : 'Belum Dinilai PKG'),
            'verified_by' => $isVerified ? ($latestPkgEntry['verified_by'] ?? null) : null,
            'verified_at' => $isVerified ? ($latestPkgEntry['verified_at'] ?? null) : null,
            'performance_score' => $performanceScore,
            'predicate' => $performanceScore >= 90 ? 'Amat Baik' : ($performanceScore >= 75 ? 'Baik' : ($performanceScore >= 60 ? 'Cukup' : 'Perlu Pembinaan')),
        ];
    }


    private function authorizePengawasReports(): \App\Models\User
    {
        $actor = auth()->user();
        abort_unless($actor && $actor->hasExactlyOneOfRoles(['PENGAWAS_MADRASAH']) && $actor->hasPermission('report.view'), 403);
        return $actor;
    }

    private function reportRows(): array
    {
        $search = mb_strtolower(trim($this->teacherSearch));
        $subject = trim($this->teacherSubjectFilter);
        $predicate = trim($this->performanceFilter);

        return TeacherProfile::query()->with(['user', 'subjectAssignments.subject'])
            ->whereHas('user', fn ($query) => $query->where('is_active', true))
            ->orderBy('full_name')->get()->map(function (TeacherProfile $teacher): array {
                $m = $this->teacherMetrics($teacher);
                return [
                    'user_id' => (string) $teacher->user_id,
                    'name' => (string) ($teacher->full_name ?: $teacher->user?->name ?: '-'),
                    'nip' => (string) ($teacher->nip ?: $teacher->nuptk ?: '-'),
                    'subject' => implode(', ', $m['subjects']) ?: '-',
                    'packages' => (int) $m['question_count'],
                    'curriculum' => (float) $m['mapped_percent'],
                    'completed' => (int) $m['completed_exams'],
                    'analysis' => $m['analysis_available'] ? 'Tersedia' : 'Belum tersedia',
                    'average' => $m['average_score'] === null ? '-' : (float) $m['average_score'],
                    'completion' => $m['completion_percent'] === null ? '-' : (float) $m['completion_percent'],
                    'predicate' => $m['predicate'],
                    'pkg_pedagogical' => data_get($m, 'pkg_assessment.pedagogical', '-'),
                    'pkg_personality' => data_get($m, 'pkg_assessment.personality', '-'),
                    'pkg_social' => data_get($m, 'pkg_assessment.social', '-'),
                    'pkg_professional' => data_get($m, 'pkg_assessment.professional', '-'),
                    'pkg_competency_7' => data_get($m, 'pkg_assessment.competency_7_automatic', '-'),
                    'pkg_observed_score' => data_get($m, 'pkg_assessment.observed_score', '-'),
                    'pkg_indicator_mapping' => (float) $m['mapped_percent'],
                    'pkg_indicator_exam' => $m['exam_count'] > 0 ? round($m['completed_exams'] / $m['exam_count'] * 100, 1) : 0,
                    'pkg_indicator_analysis' => $m['analysis_available'] ? 100 : 0,
                    'pkg_indicator_completion' => $m['completion_percent'] ?? 0,
                    'pkg_final_score' => data_get($m, 'pkg_assessment.final_score', '-'),
                    'pkg_predicate' => data_get($m, 'pkg_assessment.predicate', 'Belum dinilai Kamad'),
                    'priority_pkb' => data_get($m, 'pkg_assessment.priority_pkb', '-'),
                    'kamad_coaching_note' => data_get($m, 'pkg_assessment.kamad_coaching_note', '-'),
                    'pkg_id' => $m['pkg_id'],
                    'supervision' => $m['verification_status'],
                    'coaching_notes' => $m['notes'],
                    'verified_by' => $m['verified_by'],
                    'verified_at' => $m['verified_at'],
                ];
            })->filter(function (array $row) use ($search, $subject, $predicate): bool {
                $matchesSearch = $search === ''
                    || str_contains(mb_strtolower($row['name'].' '.$row['nip']), $search);
                $matchesSubject = $subject === ''
                    || in_array($subject, array_map('trim', explode(',', $row['subject'])), true);
                $matchesPredicate = $predicate === '' || $row['predicate'] === $predicate;

                return $matchesSearch && $matchesSubject && $matchesPredicate;
            })->values()->all();
    }

    private function reportSignatures(string $documentType): array
    {
        $actor = $this->authorizePengawasReports();
        $school = SchoolProfile::query()->first() ?? new SchoolProfile(['name' => config('app.name')]);
        $supervisor = $school->supervisorProfileData((string) $actor->id);
        $supervisorNip = trim((string) ($supervisor['nip'] ?? ''));
        if (! preg_match('/^\d{18}$/', $supervisorNip)) {
            $supervisorNip = '-';
        }
        $base = [
            'school_name' => $school->name,
            'document_type' => $documentType,
            'exam_title' => '-',
            'subject_name' => '-',
            'class_name' => 'Seluruh Guru',
            'issued_at' => now($school->timezone ?: 'Asia/Jakarta')->toIso8601String(),
            'timezone' => $school->timezone ?: 'Asia/Jakarta',
            'timezone_label' => SchoolProfile::timezoneShortLabel($school->timezone ?: 'Asia/Jakarta'),
        ];
        return [
            'school' => $school,
            'principalQr' => DocumentVerificationQr::dataUri(DocumentVerificationQr::signUrl($base + [
                'role' => 'K', 'signer_name' => $school->principal_name ?: '-', 'signer_nip' => $school->principal_nip ?: '-',
            ])),
            'supervisorQr' => DocumentVerificationQr::dataUri(DocumentVerificationQr::signUrl($base + [
                'role' => 'Pengawas Madrasah', 'signer_name' => $actor->name, 'signer_nip' => $supervisorNip,
            ])),
            'supervisorNip' => $supervisorNip,
        ];
    }

    private function signedReportHtml(string $title, array $rows, array $signatures, array $headings = []): string
    {
        $school = $signatures['school'];
        $header = config('reports.pdf.header', []);
        $schoolName = e((string) ($school->name ?: data_get($header, 'institution', config('app.name'))));
        $columns = array_keys($rows[0] ?? []);
        if ($columns === []) {
            $columns = $headings;
        }
        $tableRows = '';
        foreach ($rows as $index => $row) {
            $cells = array_map(fn ($value) => '<td>'.e((string) $value).'</td>', array_values($row));
            $tableRows .= '<tr><td>'.($index + 1).'</td>'.implode('', $cells).'</tr>';
        }
        if ($rows === []) {
            $tableRows = '<tr><td colspan="'.(count($columns) + 1).'">Belum ada data guru yang dapat diekspor.</td></tr>';
        }
        return '<!doctype html><html><head><meta charset="utf-8"><style>
            body{font-family:DejaVu Sans,sans-serif;font-size:9px;color:#172033}h1{text-align:center;font-size:16px;margin:0}
            .kop{text-align:center;border-bottom:3px double #111;padding-bottom:8px;margin-bottom:14px}.kop p{margin:3px}
            table{width:100%;border-collapse:collapse}th,td{border:1px solid #555;padding:4px;text-align:left}th{background:#e9eef5}
            .sign{width:100%;margin-top:26px}.sign td{border:0;text-align:center;width:50%;vertical-align:top}.qr{height:95px}
        </style></head><body><div class="kop"><h1>'.$schoolName.'</h1><p>'.e((string) ($school->address ?: '-')).'</p><p>NSM: '.e((string) ($school->nsm ?: '-')).' · NPSN: '.e((string) ($school->npsn ?: '-')).'</p></div>
        <h1>'.e($title).'</h1><p>Dicetak: '.e(now()->locale('id')->translatedFormat('d F Y H:i')).'</p>
        <table><thead><tr><th>No.</th>'.implode('', array_map(fn ($v) => '<th>'.e((string) $v).'</th>', $columns)).'</tr></thead><tbody>'.$tableRows.'</tbody></table>
        <table class="sign"><tr><td>Kepala Madrasah<br><img class="qr" src="'.$signatures['principalQr'].'"><br><strong>'.e((string) ($school->principal_name ?: '-')).'</strong><br>NIP: '.e((string) ($school->principal_nip ?: '-')).'</td>
        <td>Pengawas Madrasah<br><img class="qr" src="'.$signatures['supervisorQr'].'"><br><strong>'.e((string) auth()->user()->name).'</strong><br>NIP: '.e((string) $signatures['supervisorNip']).'</td></tr></table></body></html>';
    }

    private function applyRequestedAcademicYearFilter(): void
    {
        $requestedId = request()->query('academic_year_id');
        if ($requestedId === null) {
            return;
        }

        $requestedId = trim((string) $requestedId);
        if ($requestedId !== '' && ! AcademicYear::query()->whereKey($requestedId)->exists()) {
            throw ValidationException::withMessages([
                'selectedAcademicYearId' => 'Periode akademik yang diminta tidak tersedia.',
            ]);
        }

        $this->selectedAcademicYearId = $requestedId;
    }

    public function downloadTeacherPerformancePdf()
    {
        $this->applyRequestedAcademicYearFilter();
        $this->authorizePengawasReports();
        $rows = $this->reportRows();
        $signatures = $this->reportSignatures('Rekap Rapor Kinerja Guru');
        $school = $signatures['school'];
        $timezone = $school->timezone ?: 'Asia/Jakarta';
        $issuedAt = now($timezone);

        $logoDataUri = null;
        $logoPath = $school->document_logo_path ?: $school->logo_path;
        if (filled($logoPath) && Storage::disk('public')->exists($logoPath)) {
            $logoMime = Storage::disk('public')->mimeType($logoPath) ?: 'image/png';
            $logoDataUri = 'data:'.$logoMime.';base64,'.base64_encode(Storage::disk('public')->get($logoPath));
        }

        // SchoolProfile is the local operational source of truth. Tenant is
        // supplied only as the legacy header fallback when no profile exists.
        $tenant = $school->exists ? null : Tenant::query()->first();

        $coachingSummaries = array_values(array_map(static function (array $row): array {
            $notes = is_array($row['coaching_notes'] ?? null) ? $row['coaching_notes'] : [];
            $latestNotes = array_slice(array_reverse($notes), 0, 2);
            $pengawasEntry = collect($notes)->reverse()->first(
                static fn (array $entry): bool => ($entry['author_role'] ?? null) === 'PENGAWAS_MADRASAH'
            );

            $compact = static function ($value, int $limit = 220): string {
                if (! filled($value)) {
                    return '-';
                }

                $text = trim(strip_tags((string) $value));
                if (mb_strlen($text) <= $limit) {
                    return $text;
                }

                $excerpt = mb_substr($text, 0, $limit);
                $sentenceLimit = (int) floor($limit * 0.65);
                if (preg_match('/^(.{'.$sentenceLimit.','.$limit.'}[.!?])(?:\\s|$)/us', $text, $matches)) {
                    $excerpt = $matches[1];
                } else {
                    $wordBoundary = mb_strrpos($excerpt, ' ');
                    if ($wordBoundary !== false && $wordBoundary >= $sentenceLimit) {
                        $excerpt = mb_substr($excerpt, 0, $wordBoundary);
                    }
                }

                return rtrim($excerpt, " \\t\\n\\r\\0\\x0B.,;:-").'…';
            };

            return [
                'teacher_name' => $row['name'],
                'status' => $row['supervision'] ?: 'Belum dinilai PKG',
                'priority' => $compact($row['priority_pkb']),
                'kamad_note' => $compact($row['kamad_coaching_note']),
                'pengawas_note' => $compact($pengawasEntry['note'] ?? null),
                'pengawas_follow_up' => $compact($pengawasEntry['follow_up'] ?? null),
                'history' => array_map(static function (array $entry) use ($compact): array {
                    return [
                        'author' => $compact(($entry['author_role'] ?? 'Pembinaan').' · '.($entry['author_name'] ?? '-'), 90),
                        'date' => filled($entry['created_at'] ?? null)
                            ? (static function ($value) use ($compact): string {
                                try {
                                    return \\Illuminate\\Support\\Carbon::parse($value)->locale('id')->translatedFormat('d M Y H:i');
                                } catch (\\Throwable) {
                                    return $compact($value, 40);
                                }
                            })($entry['created_at'])
                            : '-',
                        'note' => $compact($entry['note'] ?? '-', 150),
                        'follow_up' => $compact($entry['follow_up'] ?? '', 150),
                    ];
                }, $latestNotes),
            ];
        }, array_filter($rows, static fn (array $row): bool =>
            ($row['pkg_id'] ?? null) !== null
            || ($row['coaching_notes'] ?? []) !== []
            || filled($row['priority_pkb'] ?? null)
            || filled($row['kamad_coaching_note'] ?? null)
        )));

        $pdfRows = array_map(static function (array $row): array {
            $formatNumber = static fn ($value, int $precision = 1): string => is_numeric($value)
                ? number_format((float) $value, $precision, ',', '.')
                : '-';

            return [
                'name' => $row['name'],
                'nip' => $row['nip'],
                'subject' => $row['subject'],
                'packages' => (int) $row['packages'],
                'curriculum' => $formatNumber($row['curriculum']).'%',
                'completed' => (int) $row['completed'],
                'analysis' => $row['analysis'] === 'Tersedia' ? 'Tersedia' : 'Belum',
                'average' => $formatNumber($row['average'], 2),
                'completion' => is_numeric($row['completion']) ? $formatNumber($row['completion']).'%' : '-',
                'pkg_competency_7' => $formatNumber($row['pkg_competency_7']),
                'pkg_pedagogical' => $row['pkg_pedagogical'],
                'pkg_personality' => $row['pkg_personality'],
                'pkg_social' => $row['pkg_social'],
                'pkg_professional' => $row['pkg_professional'],
                'pkg_observed_score' => $formatNumber($row['pkg_observed_score']),
                'pkg_indicator_mapping' => $formatNumber($row['pkg_indicator_mapping']).'%',
                'pkg_indicator_exam' => $formatNumber($row['pkg_indicator_exam']).'%',
                'pkg_indicator_analysis' => $formatNumber($row['pkg_indicator_analysis']).'%',
                'pkg_indicator_completion' => $formatNumber($row['pkg_indicator_completion']).'%',
                'pkg_final_score' => $formatNumber($row['pkg_final_score']),
                'pkg_predicate' => $row['pkg_predicate'],
                'priority_pkb' => $row['priority_pkb'],
                'kamad_coaching_note' => $row['kamad_coaching_note'],
                'pkg_id' => $row['pkg_id'] ?: '-',
                'verified_by' => $row['verified_by'] ?: '-',
                'verified_at' => $row['verified_at'] ?: '-',
                'supervision' => $row['supervision'],
            ];
        }, $rows);

        $html = view('reports.pdf.teacher-performance', [
            'rows' => $pdfRows,
            'coachingSummaries' => $coachingSummaries,
            'school' => $school,
            'tenant' => $tenant,
            'logoDataUri' => $logoDataUri,
            'signatures' => $signatures,
            'supervisorName' => (string) auth()->user()->name,
            'city' => (string) ($school->city ?: '-'),
            'issuedAtText' => $issuedAt->locale('id')->translatedFormat('d F Y'),
            'printedAt' => $issuedAt->locale('id')->translatedFormat('d F Y H:i'),
        ])->render();

        $binary = Pdf::loadHTML($html)->setPaper('a4', 'landscape')->output();
        DocumentVerificationQr::attachPdfSha256([], $binary);

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="rapor-kinerja-seluruh-guru.pdf"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function downloadTeacherPerformanceExcel()
    {
        $this->applyRequestedAcademicYearFilter();
        $this->authorizePengawasReports();
        $rows = array_map(static fn (array $row): array => [
            $row['name'],
            $row['nip'],
            $row['subject'],
            $row['packages'],
            $row['curriculum'],
            $row['completed'],
            $row['analysis'],
            $row['average'],
            $row['completion'],
            $row['predicate'],
        ], $this->reportRows());
        $export = new class($rows) extends \PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder implements \Maatwebsite\Excel\Concerns\FromArray, \Maatwebsite\Excel\Concerns\WithHeadings, \Maatwebsite\Excel\Concerns\ShouldAutoSize, \Maatwebsite\Excel\Concerns\WithCustomValueBinder, \Maatwebsite\Excel\Concerns\WithStrictNullComparison {
            public function __construct(private array $rows) {}

            public function array(): array
            {
                return $this->rows;
            }

            public function headings(): array
            {
                return ['Nama','NIP/NUPTK','Mata Pelajaran','Paket Soal','Pemetaan CP/TP (%)','Ujian Terlaksana','Analisis Butir','Rata-Rata Nilai','Ketuntasan (%)','Predikat Kinerja CBT'];
            }

            public function bindValue(\PhpOffice\PhpSpreadsheet\Cell\Cell $cell, $value): bool
            {
                if ($cell->getColumn() === 'B' && $cell->getRow() > 1) {
                    $cell->setValueExplicit((string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);

                    return true;
                }

                return parent::bindValue($cell, $value);
            }
        };
        return Excel::download($export, 'rekap-pkg-evaluasi.xlsx');
    }

    public function downloadPkkmEvidenceZipHttp(\Illuminate\Http\Request $request)
    {
        $this->teacherFilter = trim((string) $request->query('teacher_id', ''));
        $this->subjectFilter = trim((string) $request->query('subject', ''));
        $this->statusFilter = trim((string) $request->query('status', ''));
        $this->teacherSearch = mb_substr(trim((string) $request->query('search', '')), 0, 120);

        return $this->downloadPkkmEvidenceZip(true);
    }

    public function downloadPkkmEvidenceZip(bool $nativeHttp = false)
    {
        $this->applyRequestedAcademicYearFilter();
        $this->authorizePengawasReports();
        $exams = Exam::query()->with(['assessment.subject','assessment.teacherSubjectAssignment.teacher', 'participants'])
            ->when($this->selectedAcademicYearId !== '', fn ($query) => $query->whereHas('assessment', fn ($assessment) =>
                $assessment->where('academic_year_id', $this->selectedAcademicYearId)
            ))
            ->where(function ($query) {
                $query->whereHas('participants')
                    ->orWhereIn('status', ['CLOSED', 'COMPLETED'])
                    ->orWhereNotNull('locked_at');
            })
            ->when($this->teacherFilter !== '', fn ($q) => $q->where(function ($sub) {
                $sub->where('created_by', $this->teacherFilter)->orWhereHas('assessment.teacherSubjectAssignment.teacher', fn ($teacher) => $teacher->where('user_id', $this->teacherFilter));
            }))
            ->when($this->subjectFilter !== '', fn ($q) => $q->whereHas('assessment', fn ($sub) => $sub->where('subject_id', $this->subjectFilter)))
            ->when($this->statusFilter !== '', fn ($q) => $q->where('status', $this->statusFilter))
            ->when($this->teacherSearch !== '', fn ($q) => $q->where(function ($search) {
                $search->where('title', 'like', '%'.$this->teacherSearch.'%')
                    ->orWhereHas('assessment.teacherSubjectAssignment.teacher', fn ($teacher) => $teacher->where('full_name', 'like', '%'.$this->teacherSearch.'%'));
            }))
            ->latest()->get();
        $warning = 'Belum ada dokumen laporan ujian yang tersedia untuk dibundel ke ZIP.';
        if ($exams->isEmpty() || ! class_exists(\ZipArchive::class)) {
            if ($nativeHttp) {
                return redirect()->route('pengawas.reports')->with('warning', $warning);
            }

            session()->flash('zip-warning', 'Belum ada dokumen ujian yang tersedia untuk dibundel ke file ZIP.');

            return null;
        }

        $signatures = $this->reportSignatures('Bundel Bukti Fisik PKKM');
        // Generate the selected-period PKG report before creating the archive so
        // a missing/invalid PDF fails closed instead of silently shipping an
        // incomplete PKKM evidence bundle.
        $pkgReportBinary = $this->pdfResponseContents($this->downloadTeacherPerformancePdf());
        if (! str_starts_with($pkgReportBinary, '%PDF-')) {
            throw new \RuntimeException('Rapor PKG Guru Berbasis CBT tidak menghasilkan PDF valid.');
        }

        $temp = tempnam(sys_get_temp_dir(), 'niskala-pkkm-');
        if ($temp === false) {
            return redirect()->route('pengawas.reports')->with('warning', $warning);
        }

        $zip = new \ZipArchive();
        if ($zip->open($temp, \ZipArchive::OVERWRITE) !== true) {
            @unlink($temp);
            return redirect()->route('pengawas.reports')->with('warning', $warning);
        }

        $addedDocuments = 0;
        try {
            if (! $zip->addFromString('Rapor-PKG-Guru-Berbasis-CBT.pdf', $pkgReportBinary)) {
                throw new \RuntimeException('Rapor PKG Guru Berbasis CBT gagal ditambahkan ke bundel ZIP.');
            }
            $addedDocuments++;

            foreach ($exams as $exam) {
                $teacher = $exam->assessment?->teacherSubjectAssignment?->teacher;
                $folder = \Illuminate\Support\Str::slug((string) ($teacher?->full_name ?: 'Guru')) . '/' . \Illuminate\Support\Str::slug((string) $exam->title);
                $reportController = app(\App\Http\Controllers\Api\V1\ReportController::class);
                $analysisBuilder = app(\App\Livewire\Teacher\ItemAnalysis::class);

                $builders = [
                    'Rekap-Hasil' => fn () => $reportController->buildExamResultsPdfForBundle($exam),
                    'Analisis-Butir' => fn () => $analysisBuilder->buildPdfForBundle($exam),
                    'Ringkasan-Ujian' => fn () => $reportController->buildExamSummaryPdfForBundle($exam),
                ];

                foreach ($builders as $kind => $builder) {
                    try {
                        $binary = $builder();
                        if (! is_string($binary) || ! str_starts_with($binary, '%PDF-')) {
                            throw new \RuntimeException('Generator '.$kind.' tidak menghasilkan PDF valid.');
                        }
                        if ($zip->addFromString($folder.'/'.$kind.'.pdf', $binary)) {
                            $addedDocuments++;
                        }
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }

                if ($exam->locked_at !== null && in_array($exam->status, ['PUBLISHED', 'CLOSED'], true)) {
                    try {
                        $minutesRoute = app('router')->getRoutes()->getByName('kamad.exams.minutes.pdf');
                        $minutesHandler = $minutesRoute?->getAction('uses');
                        if (! $minutesHandler instanceof \Closure) {
                            throw new \RuntimeException('Generator Berita Acara resmi tidak tersedia.');
                        }
                        $minutesResponse = $minutesHandler(request(), $exam);
                        $minutesBinary = $this->pdfResponseContents($minutesResponse);
                        if (str_starts_with($minutesBinary, '%PDF-') && $zip->addFromString($folder.'/Berita-Acara.pdf', $minutesBinary)) {
                            $addedDocuments++;
                        }
                    } catch (\Throwable $exception) {
                        report($exception);
                    }
                }
            }
            $closed = $zip->close();
        } catch (\Throwable $exception) {
            $zip->close();
            @unlink($temp);
            report($exception);

            return redirect()->route('pengawas.reports')->with('warning', $warning);
        }

        if (! $closed || $addedDocuments === 0 || ! is_file($temp) || filesize($temp) === 0) {
            @unlink($temp);

            return redirect()->route('pengawas.reports')->with('warning', $warning);
        }

        if (! is_file($temp) || filesize($temp) === 0) {
            @unlink($temp);
            throw new \RuntimeException('Bundel bukti fisik PKKM gagal dibaca setelah dibuat.');
        }

        return response()->download($temp, 'bundel-bukti-fisik-pkkm.zip', [
            'Content-Type' => 'application/zip',
            'X-Content-Type-Options' => 'nosniff',
        ])->deleteFileAfterSend(true);
    }

    private function pdfResponseContents(\Symfony\Component\HttpFoundation\Response $response): string
    {
        $contents = $response->getContent();
        if (is_string($contents) && $contents !== '') {
            return $contents;
        }

        ob_start();
        try {
            $response->sendContent();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function render()
    {
        $page = $this->pageName;
        $this->validateSelectedAcademicYear();
        $now = now('Asia/Jakarta');
        $academicYears = AcademicYear::query()->orderByDesc('is_active')->orderByDesc('name')->get(['id', 'name', 'is_active']);
        $kamadIdentity = auth()->user()?->hasExactRole('KAMAD') ? $this->kamadIdentityData() : null;

        $totalStudents = StudentProfile::query()->active()->whereHas('user', fn ($q) => $q->where('is_active', true))->count();
        $totalTeachers = TeacherProfile::query()->whereHas('user', fn ($q) => $q->where('is_active', true))->count();
        $activeExams = Exam::query()->where('status', 'PUBLISHED')->whereNotNull('start_at')
            ->whereNotNull('end_at')->where('start_at', '<=', $now)->where('end_at', '>', $now)->count();
        $attendanceBase = ExamParticipant::query()->whereIn('attendance_status', [
            ExamParticipant::ATTENDANCE_PRESENT, ExamParticipant::ATTENDANCE_ABSENT, ExamParticipant::ATTENDANCE_EXCUSED,
        ]);
        $attendanceMarked = (clone $attendanceBase)->count();
        $attendancePresent = (clone $attendanceBase)->where('attendance_status', ExamParticipant::ATTENDANCE_PRESENT)->count();
        $attendanceRate = $attendanceMarked > 0 ? round($attendancePresent / $attendanceMarked * 100, 1) : null;
        $currentScores = ExamAttemptScoreCurrent::query()->with('currentScore')->get()
            ->map(fn ($pointer) => $pointer->currentScore?->percentage)->filter(fn ($score) => is_numeric($score));
        $averageExamResult = $currentScores->isNotEmpty() ? round((float) $currentScores->avg(), 2) : null;

        $teachers = collect();
        if (in_array($page, ['kamad.teachers', 'pengawas.teachers'], true)) {
            $teachers = TeacherProfile::query()->with(['user', 'subjectAssignments.subject'])
                ->whereHas('user', fn ($q) => $q->where('is_active', true))->orderBy('full_name')->get()
                ->map(fn ($teacher) => ['profile' => $teacher, 'metrics' => $this->teacherMetrics($teacher)])
                ->filter(function (array $row): bool {
                    $teacher = $row['profile'];
                    $metric = $row['metrics'];
                    $needle = mb_strtolower(trim($this->teacherSearch));
                    $matchesSearch = $needle === '' || str_contains(mb_strtolower((string) ($teacher->full_name ?: $teacher->user?->name)), $needle)
                        || str_contains(mb_strtolower((string) ($teacher->nip ?: $teacher->nuptk)), $needle);
                    $matchesSubject = $this->teacherSubjectFilter === '' || in_array($this->teacherSubjectFilter, $metric['subjects'], true);
                    $matchesPredicate = $this->performanceFilter === '' || $metric['predicate'] === $this->performanceFilter;
                    return $matchesSearch && $matchesSubject && $matchesPredicate;
                })->values();
        }

        if ($page === 'pengawas.teachers' && $this->noteTeacherId !== ''
            && ! $teachers->contains(fn (array $row): bool => (string) $row['profile']->user_id === $this->noteTeacherId)) {
            // Keep the panel attached to a teacher still visible after live filters change.
            // Academic-period validation and its intentional early return remain unchanged.
            $this->closeTeacherDetails();
        }

        $examsQuery = Exam::query()->with(['assessment.subject', 'assessment.teacherSubjectAssignment.teacher.user', 'participants']);
        if ($this->selectedAcademicYearId !== '') {
            $examsQuery->whereHas('assessment', fn ($assessment) =>
                $assessment->where('academic_year_id', $this->selectedAcademicYearId)
            );
        }
        if ($this->teacherFilter !== '') {
            $examsQuery->where(function ($q) {
                $q->where('created_by', $this->teacherFilter)->orWhereHas('assessment.teacherSubjectAssignment.teacher', fn ($teacher) => $teacher->where('user_id', $this->teacherFilter));
            });
        }
        if ($this->subjectFilter !== '') {
            $examsQuery->whereHas('assessment', fn ($q) => $q->where('subject_id', $this->subjectFilter));
        }
        if ($this->statusFilter !== '') {
            $examsQuery->where('status', $this->statusFilter);
        }
        $exams = in_array($page, ['kamad.reports', 'pengawas.reports'], true) ? $examsQuery->latest()->get() : Exam::query()->with('subject')->latest()->take(10)->get();

        $activeTeacherIds = TeacherProfile::query()
            ->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->pluck('user_id');
        $mappedTeacherIds = Question::query()->whereIn('owner_user_id', $activeTeacherIds)
            ->whereHas('currentVersion', function ($query) {
                $query->where(function ($mapped) {
                    $mapped->whereNotNull('learning_outcome_id')
                        ->orWhereNotNull('learning_objective_id')
                        ->orWhereHas('curriculumMappings')
                        ->orWhereHas('structureMappings');
                });
            })->distinct()->pluck('owner_user_id');
        $readiness = [
            'mapped_teacher_count' => $mappedTeacherIds->count(),
            'mapped_teacher_percent' => $activeTeacherIds->isNotEmpty() ? round($mappedTeacherIds->count() / $activeTeacherIds->count() * 100, 1) : 0,
            'completed_exams' => Exam::query()->where('status', 'CLOSED')->count(),
            'minutes_available' => Exam::query()->whereIn('status', ['PUBLISHED', 'CLOSED'])->whereNotNull('locked_at')->count(),
            'analysis_available' => $currentScores->isNotEmpty(),
            'completion_rate' => $currentScores->isNotEmpty() ? round($currentScores->filter(fn ($score) => (float) $score >= 75)->count() / $currentScores->count() * 100, 1) : null,
        ];

        $teacherOptions = TeacherProfile::query()->with('user')->whereHas('user', fn ($q) => $q->where('is_active', true))
            ->orderBy('full_name')->get(['user_id', 'full_name']);
        $subjectOptions = Subject::query()->orderBy('name')->get(['id', 'name']);
        $recentSupervisionNotes = $activeTeacherIds->flatMap(function ($teacherUserId) use ($teacherOptions) {
            return collect($this->notesForSelectedPeriod((string) $teacherUserId))
                ->filter(fn (array $entry) => ($entry['author_role'] ?? null) === 'PENGAWAS_MADRASAH')
                ->map(function (array $entry) use ($teacherOptions, $teacherUserId) {
                $teacher = $teacherOptions->firstWhere('user_id', $teacherUserId);
                $entry['teacher_name'] = $teacher?->full_name ?: $teacher?->user?->name ?: 'Guru';
                return $entry;
            });
        })->sortByDesc('created_at')->take(8)->values();

        $selectedTeacher = $this->noteTeacherId !== '' ? $this->teacherProfile($this->noteTeacherId) : null;
        $selectedNotes = $selectedTeacher ? $this->notesForSelectedPeriod((string) $selectedTeacher->user_id) : [];
        $selectedPkgEntry = collect($selectedNotes)->where('entry_type', 'PKG')->last();

        $pkgTeacherCount = $activeTeacherIds->filter(fn ($id) => collect(SupervisionNotesStore::forTeacher((string) $id))->contains(fn ($entry) => ($entry['entry_type'] ?? null) === 'PKG'))->count();
        $readiness['instrument_analysis'] = $readiness['analysis_available'];
        $readiness['follow_up'] = $readiness['completion_rate'] !== null;
        $readiness['pkkm_components'] = [
            ['name' => 'Pengembangan Madrasah', 'value' => $readiness['mapped_teacher_percent'], 'detail' => 'Guru dengan perangkat CP/TP terpetakan'],
            ['name' => 'Tugas Manajerial', 'value' => $readiness['minutes_available'] > 0 ? 100 : 0, 'detail' => $readiness['minutes_available'].' dokumen ujian terkunci'],
            ['name' => 'Kewirausahaan', 'value' => null, 'detail' => 'Memerlukan asesmen eviden manual madrasah'],
            ['name' => 'Supervisi Akademik Guru & Tendik', 'value' => $totalTeachers > 0 ? round((($pkgTeacherCount / $totalTeachers * 100) + $readiness['mapped_teacher_percent']) / 2, 1) : 0, 'detail' => $pkgTeacherCount.' dari '.$totalTeachers.' guru telah dinilai PKG; perangkat CP/TP: '.$readiness['mapped_teacher_percent'].'%'],
            ['name' => 'Hasil Kinerja Madrasah', 'value' => $readiness['completion_rate'], 'detail' => 'Rata-rata ketuntasan hasil ujian siswa'],
        ];

        return view('livewire.kamad.kamad-dashboard', compact(
            'page', 'totalStudents', 'totalTeachers', 'activeExams', 'attendancePresent',
            'attendanceMarked', 'attendanceRate', 'averageExamResult', 'exams', 'teachers',
            'readiness', 'selectedTeacher', 'selectedNotes', 'selectedPkgEntry', 'teacherOptions', 'subjectOptions',
            'recentSupervisionNotes', 'academicYears', 'kamadIdentity'
        ))->with('portalTitle', $this->portalTitle)->layout('layouts.app');
    }
}
