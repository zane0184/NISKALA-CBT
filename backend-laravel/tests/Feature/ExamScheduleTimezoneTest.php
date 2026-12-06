<?php

namespace Tests\Feature;

use App\Models\Exam;
use Tests\TestCase;

class ExamScheduleTimezoneTest extends TestCase
{
    public function test_application_clock_is_fixed_to_jakarta_wib(): void
    {
        $this->assertSame('Asia/Jakarta', config('app.timezone'));
    }

    public function test_mysql_session_timezone_is_fixed_to_plus_seven(): void
    {
        $this->assertSame('+07:00', config('database.connections.mysql.timezone'));
    }

    public function test_local_datetime_input_is_kept_as_jakarta_wall_clock_time(): void
    {
        $exam = new Exam();
        $exam->start_at = '2026-12-01T08:30';
        $exam->end_at = '2026-12-01T10:00';

        $this->assertSame('2026-12-01 08:30:00', $exam->getAttributes()['start_at']);
        $this->assertSame('2026-12-01 10:00:00', $exam->getAttributes()['end_at']);
    }

    public function test_offset_datetime_is_converted_to_the_equivalent_jakarta_time(): void
    {
        $exam = new Exam();
        $exam->start_at = '2026-12-01T01:30:00Z';

        $this->assertSame('2026-12-01 08:30:00', $exam->getAttributes()['start_at']);
    }

    public function test_exam_timezone_cannot_be_overridden_by_client_input(): void
    {
        $exam = new Exam();
        $exam->timezone = 'UTC';

        $this->assertSame('Asia/Jakarta', $exam->getAttributes()['timezone']);
    }
}
