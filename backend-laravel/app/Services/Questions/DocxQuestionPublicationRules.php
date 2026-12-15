<?php

namespace App\Services\Questions;

/**
 * Pure validation and default-weight rules for DOCX batch publication.
 * The canonical Bank Soal publication action remains the final authority.
 */
class DocxQuestionPublicationRules
{
    /**
     * Return a fail-closed publication reason when the source contains features
     * that were deliberately not extracted or restored (for example unsupported
     * or unresolved DOCX media). Manual review acknowledgement cannot override it.
     */
    public function blockedContentReason(array $richContent): ?string
    {
        $blockedFeatures = $richContent['blocked_features'] ?? [];

        if ($blockedFeatures === null || $blockedFeatures === []) {
            return null;
        }

        if (!is_array($blockedFeatures)) {
            return 'Publikasi ditahan: metadata fitur DOCX yang diblokir tidak valid.';
        }

        $blockedFeatures = array_values(array_unique(array_filter(
            $blockedFeatures,
            static fn ($feature): bool => is_string($feature) && trim($feature) !== ''
        )));

        if ($blockedFeatures === []) {
            return 'Publikasi ditahan: metadata fitur DOCX yang diblokir tidak valid.';
        }

        return 'Publikasi ditahan: media atau fitur DOCX belum berhasil dipulihkan secara aman (' .
            implode(', ', $blockedFeatures) .
            '). Soal tetap DRAFT sampai pemulihan selesai.';
    }

    /** @return list<float> */
    public function distributeDefaultPoints(int $questionCount): array
    {
        if ($questionCount <= 0) {
            return [];
        }

        $totalCents = 10000;
        $base = intdiv($totalCents, $questionCount);
        $remainder = $totalCents % $questionCount;
        $weights = [];

        for ($index = 0; $index < $questionCount; $index++) {
            $weights[] = (($base + ($index < $remainder ? 1 : 0)) / 100);
        }

        return $weights;
    }

    /**
     * Split preview rows into publish, draft, and skipped groups.
     * Missing disposition defaults to PUBLISH for compatibility with existing callers.
     *
     * @return array{publish: array<int, array>, draft: array<int, array>, skip: array<int, array>}
     */
    public function partitionByDisposition(array $questions): array
    {
        $groups = ['publish' => [], 'draft' => [], 'skip' => []];

        foreach ($questions as $question) {
            $disposition = strtoupper(trim((string) ($question['import_action'] ?? 'PUBLISH')));
            if (!in_array($disposition, ['PUBLISH', 'DRAFT', 'SKIP'], true)) {
                throw new \InvalidArgumentException('Tindakan impor per soal tidak valid.');
            }

            $groups[strtolower($disposition)][] = $question;
        }

        return $groups;
    }

    /** @return array<int|string, string> */
    public function validateForPublication(array $questions, bool $validateWeightTotal = true): array
    {
        $errors = [];

        foreach (array_values($questions) as $index => $question) {
            $type = $question['question_type'] ?? '';
            $points = $question['default_points'] ?? null;
            if (!is_numeric($points) || (float) $points <= 0) {
                $errors[$index] = 'Bobot nilai harus lebih besar dari nol.';
            }

            if (!empty($question['source_review_required'])) {
                $errors[$index] = 'Soal masih memiliki peninjauan sumber yang belum diselesaikan.';
            }
            $blockedContentReason = $this->blockedContentReason([
                'blocked_features' => $question['blocked_features'] ?? [],
            ]);
            if ($blockedContentReason !== null) {
                $errors[$index] = $blockedContentReason;
            }

            $options = $question['options'] ?? [];
            if (in_array($type, ['MULTIPLE_CHOICE', 'MULTIPLE_RESPONSE', 'TRUE_FALSE'], true)) {
                $count = count($options);
                $correct = count(array_filter($options, static fn (array $option): bool => ($option['is_correct'] ?? false) === true || ($option['is_correct'] ?? null) === 1 || ($option['is_correct'] ?? null) === '1'));
                $valid = match ($type) {
                    'MULTIPLE_CHOICE' => $count >= 2 && $count <= 4 && $correct === 1,
                    'MULTIPLE_RESPONSE' => $count >= 2 && $count <= 4 && $correct >= 1,
                    'TRUE_FALSE' => $count === 2 && $correct === 1,
                    default => false,
                };
                if (!$valid) {
                    $errors[$index] = 'Kunci jawaban pilihan belum lengkap atau tidak sesuai jenis soal.';
                }
            } elseif ($type === 'TRUE_FALSE_GROUP') {
                $statements = $question['statements'] ?? [];
                $valid = count($statements) === 3;
                foreach ($statements as $statement) {
                    $value = $statement['is_true'] ?? null;
                    $valid = $valid && in_array($value, [true, false, 1, 0, '1', '0'], true)
                        && trim((string) ($statement['text'] ?? '')) !== '';
                }
                if (!$valid) {
                    $errors[$index] = 'Ketiga pernyataan Benar/Salah kelompok harus memiliki teks dan kunci Benar atau Salah.';
                }
            } elseif ($type === 'SHORT_ANSWER') {
                $acceptedAnswers = $question['accepted_answers'] ?? [];
                $acceptedAnswers = is_array($acceptedAnswers) ? array_values(array_unique(array_filter(
                    array_map(static fn ($answer): string => is_string($answer) ? trim(strip_tags($answer)) : '', $acceptedAnswers),
                    static fn (string $answer): bool => $answer !== ''
                ))) : [];
                if ($acceptedAnswers === []) {
                    $errors[$index] = 'Isian singkat wajib memiliki minimal satu variasi kunci jawaban.';
                }
            } elseif ($type === 'MATCHING') {
                $pairs = $question['matching_pairs'] ?? [];
                $keys = is_array($pairs) ? array_map(fn (array $pair): string => trim((string) ($pair['key'] ?? '')), $pairs) : [];
                $valid = is_array($pairs) && count($pairs) >= 2
                    && !in_array('', $keys, true)
                    && count(array_unique($keys)) === count($keys)
                    && collect($pairs)->every(fn (array $pair): bool =>
                        trim((string) ($pair['left'] ?? '')) !== '' && trim((string) ($pair['right'] ?? '')) !== ''
                    );
                if (!$valid) {
                    $errors[$index] = 'Menjodohkan wajib memiliki minimal dua pasangan premis dan target yang lengkap serta unik.';
                }
            } elseif ($type === 'ESSAY') {
                if (trim((string) ($question['explanation'] ?? '')) === '') {
                    $errors[$index] = 'Soal uraian wajib memiliki pedoman penskoran/rubrik.';
                }
            } else {
                $errors[$index] = 'Jenis soal tidak didukung untuk publikasi massal.';
            }

            $answerKeyConfirmed = in_array($question['answer_key_confirmed'] ?? false, [true, 1, '1'], true);
            if (!isset($errors[$index]) && !$answerKeyConfirmed) {
                $errors[$index] = 'Guru harus memeriksa dan mengonfirmasi kunci jawaban atau rubrik soal ini.';
            }
        }

        if ($validateWeightTotal) {
            $errors = array_merge($errors, $this->validateTotalWeight($questions));
        }

        return $errors;
    }

    /** @return array<int|string, string> */
    public function validateTotalWeight(array $questions): array
    {
        $errors = [];
        $totalPoints = 0.0;

        foreach (array_values($questions) as $index => $question) {
            $points = $question['default_points'] ?? null;
            if (!is_numeric($points) || (float) $points <= 0) {
                $errors[$index] = 'Bobot nilai harus lebih besar dari nol.';
                continue;
            }
            $totalPoints += (float) $points;
        }

        if (abs($totalPoints - 100.0) > 0.009) {
            $errors['weights'] = 'Total bobot seluruh soal yang disimpan harus tepat 100 poin. Total saat ini: ' . number_format($totalPoints, 2, '.', '') . '.';
        }

        return $errors;
    }
}
