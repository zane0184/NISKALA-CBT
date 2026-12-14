<?php

namespace Tests\Unit;

use App\Services\Questions\DocxQuestionParser;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class DocxQuestionParserAkmtkaNormalizationTest extends TestCase
{
    private function invokeParserMethod(string $method, array $arguments): mixed
    {
        $parser = new DocxQuestionParser();
        $reflection = new ReflectionMethod($parser, $method);
        return $reflection->invokeArgs($parser, $arguments);
    }

    public function test_akm_type_markers_and_expected_selection_count_are_normalized(): void
    {
        foreach ([
            '(PGK. Pilih Dua Jawaban Benar) Pilih jawaban.' => ['MULTIPLE_RESPONSE', 2],
            '(PGK - Pilih 2) Pilih jawaban.' => ['MULTIPLE_RESPONSE', 2],
            '(B/S- 3 Pernyataan) Tentukan benar salah.' => ['TRUE_FALSE_GROUP', null],
            '(B/S - 3 Pernyataan) Tentukan benar salah.' => ['TRUE_FALSE_GROUP', null],
        ] as $source => [$expectedType, $expectedSelections]) {
            $marker = $this->invokeParserMethod('extractQuestionTypeHint', [$source]);
            $this->assertNotNull($marker['hint']);
            $raw = ['hint' => $marker['hint']];
            $resolved = $this->invokeParserMethod('resolveType', [$raw]);
            $this->assertSame($expectedType, $resolved);
            $this->assertSame($expectedSelections, $this->invokeParserMethod('extractExpectedSelections', [$marker['hint']]));
        }
    }

    public function test_stimulus_question_ranges_support_conjunction_dash_and_sampai_dengan(): void
    {
        $this->assertSame([3, 4], $this->invokeParserMethod(
            'extractStimulusQuestionRange',
            ['Bacalah teks berikut untuk menjawab soal nomor 3 dan 4!']
        ));
        $this->assertSame([6, 7, 8], $this->invokeParserMethod(
            'extractStimulusQuestionRange',
            ['Bacalah teks berikut untuk menjawab soal nomor 6-8!']
        ));
        $this->assertSame([6, 7, 8], $this->invokeParserMethod(
            'extractStimulusQuestionRange',
            ['Bacalah teks berikut untuk menjawab soal nomor 6 s.d. 8!']
        ));
    }
}
