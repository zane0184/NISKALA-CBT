<?php

namespace App\Services;

use App\Services\AccountIdentityUniqueViolationMapper;
use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use App\Models\GradeLevel;
use App\Models\Role;
use App\Models\Rombel;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Import\StudentImportReadFilter;
use App\Services\Import\XlsxPackagePreflight;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

class StudentImportService
{
    private const MAX_ROWS = 5000;

    private const MAX_COLUMNS = 32;

    private const MAX_CELLS = 160000;

    private const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;

    private const MAX_CSV_RECORD_BYTES = 256 * 1024;

    private const MAX_CELL_BYTES = 4096;

    private const OPTIONAL_HEADERS = [
        'jenis_kelamin', 'tempat_lahir', 'tanggal_lahir',
        'nama_orang_tua', 'telepon', 'alamat',
    ];

    public function preview(string $path, string $extension, string $tenantId, ?string $rombelId = null): array
    {
        $this->assertAdminActor($tenantId);
        [$headers, $sourceRows] = $this->readRows($path, strtolower($extension));

        if (count(array_unique($headers)) !== count($headers)) {
            throw ValidationException::withMessages(['file' => 'Nama kolom tidak boleh duplikat.']);
        }

        foreach (['nama', 'nisn'] as $required) {
            if (!in_array($required, $headers, true)) {
                throw ValidationException::withMessages([
                    'file' => "Kolom wajib '{$required}' tidak ditemukan. Gunakan template Import Siswa.",
                ]);
            }
        }

        $classHeaders = ['rombel', 'tahun_pelajaran', 'kelas'];
        $hasClassMetadata = count(array_intersect($classHeaders, $headers)) > 0;
        $targetMeta = null;
        $rombel = null;

        if ($hasClassMetadata) {
            foreach ($classHeaders as $required) {
                if (!in_array($required, $headers, true)) {
                    throw ValidationException::withMessages([
                        'file' => "Template otomatisasi Rombel harus memuat ketiga kolom: rombel, tahun_pelajaran, dan kelas.",
                    ]);
                }
            }

            foreach ($sourceRows as $source) {
                if ($this->isBlankRow($source['values'])) {
                    continue;
                }
                $raw = [];
                foreach ($headers as $index => $header) {
                    $raw[$header] = $source['values'][$index] ?? null;
                }
                $candidate = [
                    'name' => $this->stringValue($raw['rombel'] ?? null),
                    'academic_year' => $this->stringValue($raw['tahun_pelajaran'] ?? null),
                    'grade_level' => $this->stringValue($raw['kelas'] ?? null),
                ];
                if ($candidate['name'] === '' || mb_strlen($candidate['name']) > 100
                    || !preg_match('/^\d{4}\/\d{4}$/', $candidate['academic_year'])
                    || !preg_match('/^[1-6]$/', $candidate['grade_level'])) {
                    throw ValidationException::withMessages([
                        'file' => "Metadata Rombel tidak valid pada baris {$source['row']}. Isi rombel, tahun_pelajaran (YYYY/YYYY), dan kelas (1–6).",
                    ]);
                }
                if ($targetMeta === null) {
                    $targetMeta = $candidate;
                } elseif ($targetMeta !== $candidate) {
                    throw ValidationException::withMessages([
                        'file' => 'Satu file import hanya boleh berisi satu Rombel. Pastikan rombel, tahun_pelajaran, dan kelas sama pada seluruh baris.',
                    ]);
                }
            }

            if ($targetMeta === null) {
                throw ValidationException::withMessages(['file' => 'Tidak ada baris siswa untuk diproses.']);
            }

            $rombel = $this->resolveTemplateRombel($tenantId, $targetMeta, false);
        } else {
            if (!$rombelId) {
                throw ValidationException::withMessages([
                    'selectedRombelId' => 'Pilih Rombel tujuan atau gunakan template yang berisi kolom rombel, tahun_pelajaran, dan kelas.',
                ]);
            }
            $rombel = $this->resolveRombel($tenantId, $rombelId);
        }

        $fileHash = hash_file('sha256', $path);
        $targetKey = $targetMeta
            ? 'AUTO:' . hash('sha256', json_encode($targetMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            : (string) $rombelId;
        $idempotencyKey = $this->idempotencyKey($tenantId, $targetKey, $fileHash);
        $alreadyImported = DB::table('student_import_batches')
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->exists();

        $seen = [];
        $rows = [];
        $valid = 0;

        foreach ($sourceRows as $source) {
            $values = $source['values'];
            if ($this->isBlankRow($values)) {
                continue;
            }

            $data = [];
            foreach ($headers as $index => $header) {
                $data[$header] = $values[$index] ?? null;
            }

            $errors = [];
            $name = $this->stringValue($data['nama'] ?? null);
            if ($name === '' || mb_strlen($name) > 255) {
                $errors[] = 'Nama wajib diisi dan maksimal 255 karakter.';
            }

            $nisnRaw = $data['nisn'] ?? null;
            if (!is_string($nisnRaw)) {
                $errors[] = 'NISN harus disimpan sebagai teks, bukan angka/number cell Excel.';
                $nisn = '';
            } else {
                $nisn = trim($nisnRaw);
                if (!preg_match('/^\d{10}$/', $nisn)) {
                    $errors[] = 'NISN wajib tepat 10 digit dan disimpan sebagai teks.';
                }
            }

            if ($nisn !== '' && preg_match('/^\d{10}$/', $nisn)) {
                if (isset($seen[$nisn])) {
                    $errors[] = 'NISN duplikat di dalam file (baris ' . $seen[$nisn] . ').';
                } else {
                    $seen[$nisn] = $source['row'];
                }

                $exists = DB::table('student_profiles')
                    ->where('nisn', $nisn)
                    ->exists();
                if ($exists) {
                    $errors[] = 'NISN sudah terdaftar pada instalasi/madrasah ini.';
                }
            }

            $gender = strtoupper($this->stringValue($data['jenis_kelamin'] ?? null));
            if ($gender !== '') {
                $gender = match ($gender) {
                    'L', 'LAKI-LAKI', 'LAKI LAKI', 'M' => 'M',
                    'P', 'PEREMPUAN', 'F' => 'F',
                    default => '',
                };
                if ($gender === '') {
                    $errors[] = 'Jenis kelamin harus L atau P.';
                }
            }

            $birthDate = $this->stringValue($data['tanggal_lahir'] ?? null);
            if ($birthDate !== '' && !$this->isIsoDate($birthDate)) {
                $errors[] = 'Tanggal lahir harus berformat YYYY-MM-DD.';
            }

            $optional = [];
            foreach (self::OPTIONAL_HEADERS as $header) {
                $optional[$header] = $this->stringValue($data[$header] ?? null);
            }

            foreach (['tempat_lahir' => 100, 'nama_orang_tua' => 255, 'telepon' => 40, 'alamat' => 2000] as $field => $limit) {
                if (mb_strlen($optional[$field]) > $limit) {
                    $errors[] = "Kolom {$field} melebihi {$limit} karakter.";
                }
            }

            $rows[] = [
                'row' => $source['row'],
                'data' => [
                    'name' => $name,
                    'nisn' => $nisn,
                    'gender' => $gender !== '' ? $gender : null,
                    'birth_place' => $optional['tempat_lahir'] ?: null,
                    'birth_date' => $birthDate ?: null,
                    'parent_name' => $optional['nama_orang_tua'] ?: null,
                    'phone' => $optional['telepon'] ?: null,
                    'address' => $optional['alamat'] ?: null,
                ],
                'errors' => $errors,
            ];

            if ($errors === []) {
                $valid++;
            }
        }

        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages([
                'file' => 'Maksimal 5.000 baris data per proses import.',
            ]);
        }

        if ($alreadyImported) {
            foreach ($rows as &$row) {
                $row['errors'][] = 'File dan Rombel ini sudah pernah berhasil diimpor (idempotency protection).';
            }
            unset($row);
            $valid = 0;
        }

        return [
            'rows' => $rows,
            'total' => count($rows),
            'valid' => $valid,
            'invalid' => count($rows) - $valid,
            'file_sha256' => $fileHash,
            'idempotency_key' => $idempotencyKey,
            'rombel_name' => $targetMeta['name'] ?? $rombel?->name,
            'rombel_will_create' => $targetMeta !== null && $rombel === null,
            'rombel_meta' => $targetMeta,
            'rombel_id' => $rombel?->id,
            'target_key' => $targetKey,
        ];
    }

    public function import(array $preview, string $tenantId, string $actorId, ?string $rombelId = null): array
    {
        $this->assertAdminActor($tenantId, $actorId);

        $attemptId = (string) Str::uuid();
        $failureStage = 'PRE_IMPORT_VALIDATION';
        $context = app(TenantContext::class);
        $previousTenant = $context->getTenantId();
        $contextChanged = false;

        try {
            if (($preview['total'] ?? 0) < 1 || ($preview['invalid'] ?? 0) > 0) {
                throw ValidationException::withMessages([
                    'file' => 'Import dibatalkan. Perbaiki seluruh baris yang memiliki error lalu buat preview kembali.',
                ]);
            }

            $context->setTenantId($tenantId);
            $contextChanged = true;

            $failureStage = 'TRANSACTION';
            return DB::transaction(function () use ($preview, $tenantId, $actorId, $rombelId): array {
                $idempotencyKey = (string) ($preview['idempotency_key'] ?? '');
                $alreadyImported = DB::table('student_import_batches')
                    ->where('tenant_id', $tenantId)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()
                    ->exists();

                if ($alreadyImported) {
                    throw ValidationException::withMessages([
                        'file' => 'File ini sudah pernah berhasil diimpor. Proses ulang ditolak.',
                    ]);
                }

                $rombelMeta = $preview['rombel_meta'] ?? null;
                $rombelCreated = false;
                if (is_array($rombelMeta)) {
                    $rombel = $this->resolveTemplateRombel($tenantId, $rombelMeta, true, $rombelCreated);
                } else {
                    if (!$rombelId) {
                        throw ValidationException::withMessages(['selectedRombelId' => 'Rombel tujuan tidak tersedia.']);
                    }
                    $rombel = $this->resolveRombel($tenantId, $rombelId, true);
                }

                if (!$rombel) {
                    throw ValidationException::withMessages(['file' => 'Rombel tujuan tidak dapat dipastikan. Tidak ada akun Siswa yang disimpan.']);
                }

                $batchId = (string) Str::uuid();
                DB::table('student_import_batches')->insert([
                    'id' => $batchId,
                    'tenant_id' => $tenantId,
                    'rombel_id' => $rombel->id,
                    'uploaded_by' => $actorId,
                    'file_sha256' => $preview['file_sha256'],
                    'idempotency_key' => $idempotencyKey,
                    'total_rows' => $preview['total'],
                    'imported_rows' => 0,
                    'status' => 'PROCESSING',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $studentRole = Role::query()->where('name', 'SISWA')->firstOrFail();
                $imported = 0;
                $credentials = [];

                foreach ($preview['rows'] as $row) {
                    $data = $row['data'];
                    $duplicate = DB::table('student_profiles')
                        ->where('nisn', $data['nisn'])
                        ->lockForUpdate()
                        ->exists();

                    if ($duplicate) {
                        throw ValidationException::withMessages([
                            'file' => "NISN pada baris {$row['row']} baru saja terdaftar. Tidak ada data batch yang disimpan.",
                        ]);
                    }

                    $temporaryPassword = Str::random(8);
                    $user = User::query()->create([
                        'name' => $data['name'],
                        'username' => $data['nisn'],
                        'password' => Hash::make($temporaryPassword),
                    ]);
                    $user->roles()->sync([$studentRole->id]);

                    $profile = StudentProfile::query()->create([
                        'user_id' => $user->id,
                        'nisn' => $data['nisn'],
                        'full_name' => $data['name'],
                        'gender' => $data['gender'],
                        'birth_place' => $data['birth_place'],
                        'birth_date' => $data['birth_date'],
                        'parent_name' => $data['parent_name'],
                        'phone' => $data['phone'],
                        'address' => $data['address'],
                    ]);

                    $rombel->students()->attach($profile->id);
                    $credentials[] = [
                        'name' => $data['name'],
                        'login_identifier' => $data['nisn'],
                        'identifier_type' => 'NISN',
                        'username' => $user->username,
                        'rombel_name' => $rombel->name,
                        'password' => $temporaryPassword,
                    ];
                    $imported++;
                }

                DB::table('student_import_batches')
                    ->where('id', $batchId)
                    ->update([
                        'imported_rows' => $imported,
                        'status' => 'COMPLETED',
                        'updated_at' => now(),
                    ]);

                app(AuditService::class)->log(
                    'STUDENT_IMPORT_BATCH_COMPLETED',
                    'StudentImportBatch',
                    $batchId,
                    null,
                    [
                        'rombel_id' => $rombel->id,
                        'rombel_created' => $rombelCreated,
                        'file_sha256' => $preview['file_sha256'],
                        'total_rows' => $preview['total'],
                        'imported_rows' => $imported,
                    ]
                );

                return [
                    'batch_id' => $batchId,
                    'imported' => $imported,
                    'credentials' => $credentials,
                    'rombel_name' => $rombel->name,
                ];
            }, 3);
        } catch (ValidationException $exception) {
            $this->recordFailedImportAttempt($attemptId, $preview, 'VALIDATION_REJECTED', $failureStage);
            throw $exception;
        } catch (QueryException $exception) {
            $validationException = app(AccountIdentityUniqueViolationMapper::class)->toValidationException($exception);
            if ($validationException !== null) {
                $this->recordFailedImportAttempt($attemptId, $preview, 'VALIDATION_REJECTED', $failureStage);
                throw $validationException;
            }
            $this->recordFailedImportAttempt($attemptId, $preview, 'EXECUTION_FAILED', $failureStage);
            throw $exception;
        } catch (Throwable $exception) {
            $this->recordFailedImportAttempt($attemptId, $preview, 'EXECUTION_FAILED', $failureStage);
            throw $exception;
        } finally {
            if ($contextChanged) {
                $context->setTenantId($previousTenant);
            }
        }
    }

    public function recordPreviewFailure(string $path, string $failureCode): void
    {
        $fileHash = is_file($path) ? strtolower((string) hash_file('sha256', $path)) : '';
        $preview = preg_match('/^[a-f0-9]{64}$/D', $fileHash)
            ? ['file_sha256' => $fileHash]
            : [];

        $this->recordFailedImportAttempt(
            (string) Str::uuid(),
            $preview,
            $failureCode,
            'PREVIEW'
        );
    }

    private function recordFailedImportAttempt(string $attemptId, array $preview, string $failureCode, string $failureStage): void
    {
        $payload = [
            'failure_code' => $failureCode,
            'failure_stage' => $failureStage,
        ];

        $fileHash = strtolower((string) ($preview['file_sha256'] ?? ''));
        if (preg_match('/^[a-f0-9]{64}$/D', $fileHash)) {
            $payload['file_sha256'] = $fileHash;
        }
        if (is_numeric($preview['total'] ?? null)) {
            $payload['total_rows'] = max(0, (int) $preview['total']);
        }
        if (is_numeric($preview['invalid'] ?? null)) {
            $payload['invalid_rows'] = max(0, (int) $preview['invalid']);
        }

        try {
            app(AuditService::class)->log(
                'STUDENT_IMPORT_ATTEMPT_FAILED',
                'StudentImportAttempt',
                $attemptId,
                null,
                $payload
            );
        } catch (Throwable $auditException) {
            logger()->critical('Unable to persist student import failure audit event.', [
                'entity_type' => 'StudentImportAttempt',
                'failure_code' => $failureCode,
                'audit_exception_class' => get_class($auditException),
            ]);
        }
    }

    private function assertAdminActor(string $tenantId, ?string $actorId = null): User
    {
        $authenticatedId = auth()->id();
        if (!$authenticatedId || ($actorId !== null && (string) $authenticatedId !== $actorId)) {
            throw new AuthorizationException('Aktor Import Siswa tidak sesuai dengan sesi autentikasi.');
        }

        $actor = User::withoutGlobalScopes()
            ->whereKey($authenticatedId)
            ->where('tenant_id', $tenantId)
            ->whereNull('deleted_at')
            ->first();

        if (
            !$actor
            || !(bool) $actor->is_active
            || !$actor->hasExactRole('ADMIN_MADRASAH')
            || !$actor->hasPermission('user.manage')
        ) {
            throw new AuthorizationException('Import Siswa hanya dapat dilakukan Admin Madrasah aktif dengan permission user.manage.');
        }

        $contextTenantId = app(TenantContext::class)->getTenantId();
        if ($contextTenantId !== null && $contextTenantId !== $tenantId) {
            throw new AuthorizationException('Tenant context tidak cocok dengan Admin Madrasah yang terautentikasi.');
        }

        return $actor;
    }


    private function resolveTemplateRombel(string $tenantId, array $target, bool $create, ?bool &$created = null): ?Rombel
    {
        if ($created !== null) {
            $created = false;
        }
        $name = trim((string) ($target['name'] ?? ''));
        $academicYearName = trim((string) ($target['academic_year'] ?? ''));
        $gradeNumber = filter_var($target['grade_level'] ?? null, FILTER_VALIDATE_INT);

        if ($name === '' || mb_strlen($name) > 100
            || !preg_match('/^\d{4}\/\d{4}$/', $academicYearName)
            || $gradeNumber === false || $gradeNumber < 1 || $gradeNumber > 6) {
            throw ValidationException::withMessages(['file' => 'Metadata Rombel tidak valid. Periksa nama Rombel, tahun pelajaran, dan kelas 1–6.']);
        }

        $academicYear = AcademicYear::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('name', $academicYearName)
            ->whereNull('deleted_at')
            ->when($create, fn ($query) => $query->lockForUpdate())
            ->first();

        if (!$academicYear) {
            throw ValidationException::withMessages(['file' => "Tahun pelajaran {$academicYearName} belum terdaftar pada madrasah ini. Buat tahun pelajaran terlebih dahulu."]);
        }

        $gradeLevel = GradeLevel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('level', $gradeNumber)
            ->with('phase')
            ->when($create, fn ($query) => $query->lockForUpdate())
            ->first();

        if (!$gradeLevel || !$gradeLevel->phase || (string) $gradeLevel->phase->tenant_id !== $tenantId) {
            throw ValidationException::withMessages(['file' => "Kelas {$gradeNumber} belum tersedia pada data tingkat kelas madrasah ini."]);
        }

        $sameName = Rombel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('academic_year_id', $academicYear->id)
            ->where('name', $name)
            ->whereNull('deleted_at')
            ->when($create, fn ($query) => $query->lockForUpdate())
            ->first();

        if ($sameName && (string) $sameName->grade_level_id !== (string) $gradeLevel->id) {
            throw ValidationException::withMessages(['file' => "Nama Rombel {$name} sudah digunakan untuk tingkat kelas lain pada tahun pelajaran {$academicYearName}."]);
        }

        if ($sameName) {
            if ($sameName->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['file' => "Rombel {$name} ditemukan tetapi berstatus nonaktif. Aktifkan dari Data Akademik sebelum import."]);
            }
            return $sameName;
        }

        if (!$create) {
            return null;
        }

        if ($created !== null) {
            $created = true;
        }

        return Rombel::query()->create([
            'name' => $name,
            'academic_year_id' => $academicYear->id,
            'grade_level_id' => $gradeLevel->id,
            'status' => 'ACTIVE',
        ]);
    }

    private function resolveRombel(string $tenantId, string $rombelId, bool $lock = false): Rombel
    {
        $query = Rombel::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('status', 'ACTIVE')
            ->whereNull('deleted_at')
            ->whereKey($rombelId);

        if ($lock) {
            $query->lockForUpdate();
        }

        $rombel = $query->first();
        if (!$rombel
            || !DB::table('academic_years')->where('id', $rombel->academic_year_id)->where('tenant_id', $tenantId)->exists()
            || !DB::table('grade_levels')->where('id', $rombel->grade_level_id)->where('tenant_id', $tenantId)->exists()) {
            throw ValidationException::withMessages([
                'selectedRombelId' => 'Rombel tidak aktif atau tidak berada dalam instalasi/madrasah ini.',
            ]);
        }

        return $rombel;
    }

    private function readRows(string $path, string $extension): array
    {
        $this->assertRuntimeLimits();
        $this->assertUploadEnvelope($path, $extension);

        if (in_array($extension, ['csv', 'txt'], true)) {
            return $this->readCsv($path);
        }

        if ($extension !== 'xlsx') {
            throw ValidationException::withMessages(['file' => 'Format file harus XLSX atau CSV.']);
        }

        $spreadsheet = null;
        try {
            // Package and worksheet checks must complete before PhpSpreadsheet reads the workbook.
            $sheetName = app(XlsxPackagePreflight::class)->inspect($path);
            $reader = IOFactory::createReader('Xlsx');
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly([$sheetName]);
            $reader->setReadFilter(new StudentImportReadFilter(self::MAX_ROWS + 1, self::MAX_COLUMNS));

            $spreadsheet = $reader->load($path);
            $sheet = $spreadsheet->getSheetByName($sheetName);
            if ($sheet === null) {
                throw ValidationException::withMessages(['file' => 'Worksheet Import Siswa tidak ditemukan.']);
            }

            $lastColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            $lastRow = $sheet->getHighestDataRow();

            // Defense in depth after the pre-load package/dimension gate.
            if ($lastRow > self::MAX_ROWS + 1) {
                throw ValidationException::withMessages(['file' => 'Maksimal 5.000 baris data per proses import.']);
            }
            if ($lastColumn > self::MAX_COLUMNS) {
                throw ValidationException::withMessages(['file' => 'Maksimal 32 kolom per proses import.']);
            }

            $headers = [];
            for ($column = 1; $column <= $lastColumn; $column++) {
                $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . '1');
                $headers[] = $this->normalizeHeader((string) $cell->getValue());
            }

            $rows = [];
            for ($row = 2; $row <= $lastRow; $row++) {
                $values = [];
                for ($column = 1; $column <= $lastColumn; $column++) {
                    $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column) . $row);
                    if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                        throw ValidationException::withMessages([
                            'file' => 'Formula tidak diizinkan pada file Import Siswa; gunakan nilai tetap.',
                        ]);
                    }
                    $value = $cell->getValue();
                    if (is_string($value) && strlen($value) > self::MAX_CELL_BYTES) {
                        throw ValidationException::withMessages(['file' => 'Isi satu cell XLSX melewati batas 4 KiB.']);
                    }
                    $values[] = $value;
                }
                $rows[] = ['row' => $row, 'values' => $values];
            }

            return [$headers, $rows];
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw ValidationException::withMessages([
                'file' => 'File XLSX tidak dapat dibaca. Pastikan file tidak rusak dan bukan hasil ekspor yang dilindungi.',
            ]);
        } finally {
            if ($spreadsheet !== null) {
                $spreadsheet->disconnectWorksheets();
            }
        }
    }

    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw ValidationException::withMessages(['file' => 'File CSV tidak dapat dibuka.']);
        }

        try {
            $firstLine = fgets($handle, self::MAX_CSV_RECORD_BYTES + 1);
            if ($firstLine === false || strlen($firstLine) > self::MAX_CSV_RECORD_BYTES || (!str_ends_with($firstLine, "\n") && !feof($handle))) {
                throw ValidationException::withMessages(['file' => 'Header CSV kosong atau melebihi batas ukuran record.']);
            }

            $delimiters = [',', ';', "\t"];
            $delimiter = ',';
            $highestCount = 1;
            foreach ($delimiters as $candidate) {
                $parsedHeader = str_getcsv($firstLine, $candidate, '"', '');
                $count = is_array($parsedHeader) ? count($parsedHeader) : 1;
                if ($count > $highestCount) {
                    $highestCount = $count;
                    $delimiter = $candidate;
                }
            }

            rewind($handle);
            $headerRow = $this->readCsvRecord($handle, $delimiter);
            if (!is_array($headerRow)) {
                throw ValidationException::withMessages(['file' => 'Header CSV tidak dapat dibaca.']);
            }

            if (isset($headerRow[0]) && is_string($headerRow[0])) {
                $headerRow[0] = preg_replace('/^\\xEF\\xBB\\xBF/', '', $headerRow[0]) ?? $headerRow[0];
            }

            $headers = array_map(fn ($value) => $this->normalizeHeader((string) $value), $headerRow);
            $rows = [];
            $recordNumber = 1;
            $dataRowCount = 0;
            $cellCount = count($headerRow);

            while (($values = $this->readCsvRecord($handle, $delimiter)) !== false) {
                $recordNumber++;

                // Blank physical records are ignored and do not consume data-row or cell limits.
                if ($this->isBlankRow($values)) {
                    continue;
                }

                $dataRowCount++;
                if ($dataRowCount > self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'Maksimal 5.000 baris data per proses import.']);
                }

                $cellCount += count($values);
                if ($cellCount > self::MAX_CELLS) {
                    throw ValidationException::withMessages(['file' => 'Jumlah cell CSV melewati batas keamanan.']);
                }
                if (count($values) !== count($headers)) {
                    throw ValidationException::withMessages(['file' => 'Jumlah kolom setiap record CSV harus sama dengan header.']);
                }

                $rows[] = ['row' => $recordNumber, 'values' => $values];
            }

            return [$headers, $rows];
        } finally {
            fclose($handle);
        }
    }

    private function readCsvRecord($handle, string $delimiter): array|false
    {
        $start = ftell($handle);
        $values = fgetcsv($handle, self::MAX_CSV_RECORD_BYTES + 1, $delimiter, '"', '');
        $end = ftell($handle);

        if ($values === false) {
            if (!feof($handle)) {
                throw ValidationException::withMessages(['file' => 'Record CSV malformed atau tidak dapat dibaca.']);
            }

            return false;
        }

        if (!is_int($start) || !is_int($end) || ($end - $start) > self::MAX_CSV_RECORD_BYTES) {
            throw ValidationException::withMessages(['file' => 'Satu record CSV melewati batas 256 KiB.']);
        }
        if (count($values) > self::MAX_COLUMNS) {
            throw ValidationException::withMessages(['file' => 'CSV maksimal 32 kolom per record.']);
        }

        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }
            if (!is_string($value) || strlen($value) > self::MAX_CELL_BYTES) {
                throw ValidationException::withMessages(['file' => 'Isi satu cell CSV melewati batas 4 KiB.']);
            }
            if (!mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                throw ValidationException::withMessages(['file' => 'CSV harus berisi teks UTF-8 valid tanpa NUL byte.']);
            }
        }

        return $values;
    }

    private function assertUploadEnvelope(string $path, string $extension): void
    {
        $size = filesize($path);
        if (!is_int($size) || $size < 1 || $size > self::MAX_UPLOAD_BYTES) {
            throw ValidationException::withMessages(['file' => 'Ukuran file harus lebih dari 0 dan maksimal 10 MiB.']);
        }

        if (in_array($extension, ['csv', 'txt'], true)) {
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
            $allowed = ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'];
            if (!is_string($mime) || !in_array($mime, $allowed, true)) {
                throw ValidationException::withMessages(['file' => 'Konten file tidak dikenali sebagai CSV/text.']);
            }
        }
    }

    private function assertRuntimeLimits(): void
    {
        $memoryLimit = $this->memoryLimitBytes((string) ini_get('memory_limit'));
        if ($memoryLimit !== null && $memoryLimit < (256 * 1024 * 1024)) {
            throw ValidationException::withMessages([
                'file' => 'Import membutuhkan memory_limit PHP minimal 256M. Hubungi Admin teknis.',
            ]);
        }

        $currentExecutionLimit = (int) ini_get('max_execution_time');
        if ($currentExecutionLimit === 0 || $currentExecutionLimit > 30) {
            if (!function_exists('set_time_limit')) {
                throw ValidationException::withMessages([
                    'file' => 'Runtime PHP tidak mengizinkan penerapan batas waktu parsing 30 detik.',
                ]);
            }

            $changed = @set_time_limit(30);
            if (!$changed && (int) ini_get('max_execution_time') > 30) {
                throw ValidationException::withMessages([
                    'file' => 'Batas waktu parsing 30 detik tidak dapat diterapkan pada runtime PHP.',
                ]);
            }
        }
    }

    private function memoryLimitBytes(string $limit): ?int
    {
        $limit = trim($limit);
        if ($limit === '' || $limit === '-1') {
            return null;
        }

        if (!preg_match('/^(\\d+)\\s*([KMG]?)$/i', $limit, $matches)) {
            return null;
        }

        $value = (int) $matches[1];
        $unit = strtoupper($matches[2] ?? '');
        return match ($unit) {
            'G' => $value * 1024 * 1024 * 1024,
            'M' => $value * 1024 * 1024,
            'K' => $value * 1024,
            default => $value,
        };
    }

    private function normalizeHeader(string $header): string
    {
        $header = strtolower(trim($header));
        $header = str_replace([' ', '-'], '_', $header);
        return preg_replace('/[^a-z0-9_]/', '', $header) ?? '';
    }

    private function stringValue(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private function isBlankRow(array $values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function isIsoDate(string $value): bool
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function idempotencyKey(string $tenantId, string $rombelId, string $fileHash): string
    {
        return hash('sha256', 'student-import-v1|' . $tenantId . '|' . $rombelId . '|' . $fileHash);
    }
}
