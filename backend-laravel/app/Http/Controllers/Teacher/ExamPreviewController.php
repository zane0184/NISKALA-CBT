<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Models\ExamQuestionSnapshot;
use App\Support\RichQuestionContent;
use App\Services\TeacherExamDocxExporter;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Contracts\View\View;

final class ExamPreviewController extends Controller
{
    public function export(Exam $exam, TeacherExamDocxExporter $exporter): Response
    {
        $user = request()->user();
        abort_unless($user && (string) $user->tenant_id === (string) $exam->tenant_id, 404);
        $this->authorize('preview', $exam);
        $exam->loadMissing([
            'assessment.subject',
            'assessment.academicYear',
            'assessment.semester',
            'assessment.teacherSubjectAssignment.rombel',
            'snapshots' => fn ($query) => $query->orderBy('sequence')->orderBy('id'),
        ]);
        $binary = $exporter->export($exam);
        $assessment = $exam->assessment;
        $activityName = trim((string) ($assessment?->activity_name ?? ''));
        $assessmentType = trim((string) ($assessment?->assessment_type ?? ''));
        $activity = $this->compactActivityName($activityName, $assessmentType);
        $normalizedActivity = Str::lower($activityName.' '.$assessmentType);
        $isManualActivity = str_contains($normalizedActivity, 'lainnya')
            || str_contains($normalizedActivity, 'input manual');
        $isMappedActivity = in_array($activity, ['Harian', 'ASTS', 'ASAS', 'ASAT', 'AM', 'TA.AM'], true);

        if (!$isMappedActivity && !$isManualActivity) {
            // Keep the legacy title-only filename for unclassified/legacy exams.
            // Only recognized assessment activities use the compact schedule format.
            $slug = Str::slug((string) $exam->title) ?: 'ujian';
            $filename = 'Arsip-Soal-'.substr($slug, 0, 40).'.docx';
        } else {
            $subject = $this->compactSubjectName((string) ($assessment?->subject?->name ?? ''));
            $rombel = $this->compactRombelName((string) ($assessment?->teacherSubjectAssignment?->rombel?->name ?? ''));
            $parts = array_filter([
                'Arsip-soal',
                $this->filenameToken(Str::lower($activity)),
                $this->filenameToken($subject),
                $this->filenameToken($rombel),
            ], static fn (string $part): bool => $part !== '');
            $filename = implode('-', $parts).'.docx';
        }

        return response($binary, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Content-Length' => (string) strlen($binary),
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function compactActivityName(string $activityName, string $assessmentType): string
    {
        $activity = trim($activityName !== '' ? $activityName : $assessmentType);
        $normalized = Str::lower($activity.' '.$assessmentType);

        if (str_contains($normalized, 'try out am')) return 'TA.AM';
        if (str_contains($normalized, 'tengah semester') || preg_match('/\\basts\\b/i', $normalized) === 1) return 'ASTS';
        if (str_contains($normalized, 'akhir semester') || preg_match('/\\basas\\b/i', $normalized) === 1) return 'ASAS';
        if (str_contains($normalized, 'akhir tahun') || preg_match('/\\basat\\b/i', $normalized) === 1) return 'ASAT';
        if (str_contains($normalized, 'asesmen madrasah') || preg_match('/\\bam\\b/i', $normalized) === 1) return 'AM';
        if (str_contains($normalized, 'asesmen harian') || str_contains($normalized, 'sumatif lingkup materi')) return 'Harian';

        if (str_contains($normalized, 'lainnya') || str_contains($normalized, 'input manual')) {
            return $activityName !== '' && !str_contains(Str::lower($activityName), 'lainnya')
                && !str_contains(Str::lower($activityName), 'input manual')
                ? $activityName
                : ($assessmentType !== '' && !str_contains(Str::lower($assessmentType), 'lainnya')
                    && !str_contains(Str::lower($assessmentType), 'input manual') ? $assessmentType : $activity);
        }

        return $activity !== '' ? $activity : 'Ujian';
    }

    private function compactSubjectName(string $subject): string
    {
        $normalized = Str::lower(trim($subject));
        $aliases = [
            'ilmu pengetahuan alam dan sosial' => 'IPAS',
            'ipas' => 'IPAS',
            'pendidikan agama islam' => 'PAI',
            'pai' => 'PAI',
            'akidah akhlak' => 'AA',
            'aqidah akhlak' => 'AA',
            'bahasa arab' => 'B-Arab',
            'bahasa indonesia' => 'B-Indo',
            'bahasa inggris' => 'B-Inggris',
            'matematika' => 'MTK',
            'pendidikan pancasila' => 'PKN',
            'pendidikan kewarganegaraan' => 'PKN',
            'pkn' => 'PKN',
            'sejarah kebudayaan islam' => 'SKI',
            'ski' => 'SKI',
            'quran hadits' => 'QH',
            'qur’an hadits' => 'QH',
            'al-qur’an hadits' => 'QH',
            'al-qur\'an hadits' => 'QH',
            'fikih' => 'Fikih',
            'fiqih' => 'Fikih',
            'ilmu pengetahuan alam' => 'IPA',
            'ipa' => 'IPA',
            'ilmu pengetahuan sosial' => 'IPS',
            'ips' => 'IPS',
            'fisika' => 'Fisika',
            'kimia' => 'Kimia',
            'biologi' => 'Biologi',
            'ekonomi' => 'Ekonomi',
            'sosiologi' => 'Sosiologi',
            'geografi' => 'Geografi',
            'sejarah' => 'Sejarah',
            'pjok' => 'PJOK',
            'pendidikan jasmani olahraga dan kesehatan' => 'PJOK',
            'seni budaya dan prakarya' => 'SBdP',
            'seni budaya' => 'SBdP',
            'sbdp' => 'SBdP',
            'informatika' => 'Informatika',
            'prakarya' => 'Prakarya',
            'bahasa jawa' => 'B-Jawa',
            'bahasa daerah' => 'B-Daerah',
        ];

        return $aliases[$normalized] ?? ($subject !== '' ? $subject : 'Mapel');
    }

    private function compactRombelName(string $rombel): string
    {
        if (preg_match('/(?:kelas\\s*)?(\\d{1,2})\\s*([a-z])?/iu', $rombel, $matches) === 1) {
            return strtoupper($matches[1].($matches[2] ?? ''));
        }

        return $rombel;
    }

    private function filenameToken(string $value): string
    {
        $value = Str::ascii(trim($value));
        $value = preg_replace('/[^A-Za-z0-9.]+/', '-', $value) ?? '';
        return trim($value, '-.');
    }

    public function __invoke(Exam $exam, RichQuestionContent $richContent): View
    {
        $user = request()->user();

        abort_unless($user && (string) $user->tenant_id === (string) $exam->tenant_id, 404);
        $this->authorize('preview', $exam);

        $snapshots = ExamQuestionSnapshot::query()
            ->where('tenant_id', $exam->tenant_id)
            ->where('exam_id', $exam->id)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get();

        return view('teacher.exams.preview', [
            'exam' => $exam,
            'snapshots' => $snapshots,
            'richContent' => $richContent,
        ]);
    }
}
