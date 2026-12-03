<?php

namespace App\Console\Commands;

use App\Services\Preflight\LocalDataIntegrityPreflightService;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;

class LocalDataIntegrityPreflightCommand extends Command
{
    protected $signature = 'local-data:integrity-preflight
        {--scope=core : Scope pemeriksaan: core atau all}
        {--format=both : Format laporan: both, json, atau table}
        {--database= : Nama koneksi MySQL yang diperiksa}';

    protected $description = 'Preflight integritas data lokal secara read-only sebelum tenant cutover.';

    public function handle(LocalDataIntegrityPreflightService $service): int
    {
        $scope = strtolower((string) $this->option('scope'));
        $format = strtolower((string) $this->option('format'));

        if (!in_array($scope, ['core', 'all'], true)) {
            $this->error('Scope tidak valid. Gunakan core atau all.');
            return self::INVALID;
        }

        if (!in_array($format, ['both', 'json', 'table'], true)) {
            $this->error('Format tidak valid. Gunakan both, json atau table.');
            return self::INVALID;
        }

        try {
            $report = $service->inspect(
                $scope,
                $this->option('database') !== null && $this->option('database') !== ''
                    ? (string) $this->option('database')
                    : null
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        } catch (JsonException) {
            $this->error('Laporan preflight tidak dapat diserialisasi sebagai JSON.');
            return self::FAILURE;
        }

        if (in_array($format, ['both', 'table'], true)) {
            $rows = [];
            foreach ($report['findings'] as $finding) {
                $rows[] = [
                    $finding['domain'],
                    $finding['check'],
                    $finding['status'],
                    $finding['count'] === null ? '-' : $finding['count'],
                    $finding['message'],
                ];
            }

            $this->table(['Domain', 'Pemeriksaan', 'Status', 'Jumlah', 'Keterangan'], $rows);
            $this->line(sprintf(
                'Scope=%s | Blocker=%d | Warning=%d | Not verified=%d | Cutover ready=%s',
                $report['scope'],
                $report['summary']['blockers'],
                $report['summary']['warnings'],
                $report['summary']['not_verified'],
                $report['cutover_ready'] ? 'YES' : 'NO'
            ));
            $this->info('Preflight hanya membaca data; tidak ada perbaikan atau perubahan yang dilakukan.');
        }

        if (in_array($format, ['both', 'json'], true)) {
            $this->line(json_encode(
                $report,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ));
        }

        if ($report['summary']['blockers'] > 0 || $report['summary']['not_verified'] > 0) {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
