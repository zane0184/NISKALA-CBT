<?php

namespace App\Exports;

use App\Models\Exam;
use Illuminate\Support\Collection;

class ExamResultsExport extends FormattedAssessmentExport
{
    public function __construct(Exam $exam, Collection $results)
    {
        parent::__construct($exam, $results, 'exam-results');
    }
}
