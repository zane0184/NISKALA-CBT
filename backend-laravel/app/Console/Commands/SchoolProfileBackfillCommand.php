<?php

namespace App\Console\Commands;

use App\Services\SchoolProfileBackfillService;
use Illuminate\Console\Command;
use Throwable;

class SchoolProfileBackfillCommand extends Command
{
    protected $signature = 'cbt:school-profile-backfill {--apply : Persist the verified profile copy; default is dry-run}';

    protected $description = 'Backfill the local SchoolProfile from the single legacy Tenant record (dry-run by default).';

    public function handle(SchoolProfileBackfillService $backfill): int
    {
        try {
            $result = $backfill->run((bool) $this->option('apply'));

            $this->table(
                ['Field', 'Value'],
                [
                    ['mode', $result['mode']],
                    ['result', $result['result']],
                    ['source_id', $result['source_id']],
                    ['profile_id', $result['profile_id'] ?? '(not created)'],
                ]
            );

            if ($result['mode'] === 'dry-run' && $result['result'] === 'ready_to_apply') {
                $this->warn('Dry-run only: no data was written. Re-run with --apply after reviewing the source.');
            } elseif ($result['result'] === 'created') {
                $this->info('SchoolProfile created. Legacy Tenant and branding files were not modified.');
            } else {
                $this->info('The same source profile already exists; no write was needed.');
            }

            return self::SUCCESS;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
