<?php

namespace App\Console\Commands;

use App\Services\Preflight\MySqlSchemaIntegrityInspector;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;

class MySqlSchemaIntegrityPreflightCommand extends Command
{
    protected $signature = 'schema:inspect-readonly
        {--database= : Nama koneksi MySQL yang diperiksa}
        {--format=both : Bentuk laporan: both, json, atau table}';

    protected $description = 'Inventaris metadata skema MySQL 8 secara read-only tanpa membaca data operasional.';

    public function handle(MySqlSchemaIntegrityInspector $inspector): int
    {
        $format = strtolower((string) $this->option('format'));
        if (!in_array($format, ['both', 'json', 'table'], true)) {
            $this->error('Format tidak valid. Gunakan both, json, atau table.');
            return self::INVALID;
        }

        try {
            $report = $inspector->inspect(
                $this->option('database') !== null && $this->option('database') !== ''
                    ? (string) $this->option('database')
                    : null
            );
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());
            return self::FAILURE;
        } catch (JsonException $exception) {
            $this->error('Metadata skema tidak dapat diserialisasi sebagai JSON.');
            return self::FAILURE;
        }

        if (in_array($format, ['both', 'table'], true)) {
            $this->table(
                ['Metadata', 'Jumlah'],
                [
                    ['Database', $report['database']],
                    ['MySQL', $report['server_version']],
                    ['Tabel dan view', $report['summary']['tables_and_views']],
                    ['Kolom', $report['summary']['columns']],
                    ['Index', $report['summary']['indexes']],
                    ['Constraint', $report['summary']['constraints']],
                    ['Foreign key', $report['summary']['foreign_keys']],
                    ['Check constraint', $report['summary']['check_constraints']],
                    ['SHA-256 fingerprint', $report['schema_fingerprint_sha256']],
                ]
            );
            $this->info('Inspeksi metadata selesai. Tidak ada data operasional yang dibaca atau diubah.');
        }

        if (in_array($format, ['both', 'json'], true)) {
            $this->line(json_encode(
                $report,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            ));
        }

        return self::SUCCESS;
    }
}
