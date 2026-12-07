<?php

namespace App\Services;

use App\Contexts\TenantContext;
use App\Data\Audit\AuditActor;
use App\Models\AcademicYear;
use App\Models\GradeLevel;
use App\Models\Semester;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use PDO;
use RuntimeException;
use Throwable;

class InstallerService
{
    private string $lastFinalizationFailureCode = 'INSTALL_FINALIZATION_FAILED';

    public function __construct(
        protected InstallerStateStore $stateStore,
        protected RolePermissionBootstrapper $permissionBootstrapper,
        protected TenantAcademicBootstrapper $tenantAcademicBootstrapper
    ) {
    }

    /** Prepare a fresh release before installer authorization/session configuration is used. */
    public function bootstrapEnvironment(): array
    {
        try {
            $environmentPath = base_path('.env');
            $examplePath = base_path('.env.example');
            if (is_link($environmentPath)) {
                return ['success' => false, 'message' => 'File .env berupa symbolic link sehingga installer tidak dapat mengamankannya. Gunakan file .env biasa.'];
            }
            if (!is_file($environmentPath)) {
                if (!is_file($examplePath) || !is_readable($examplePath)) {
                    return ['success' => false, 'message' => 'File .env belum tersedia dan .env.example tidak dapat dibaca. Ekstrak ulang paket rilis yang lengkap.'];
                }
                if (!is_writable(base_path())) {
                    return ['success' => false, 'message' => 'Direktori aplikasi tidak dapat ditulis oleh PHP. Jalankan chown -R www:www pada direktori aplikasi dan pastikan user PHP-FPM aaPanel memiliki permission tulis.'];
                }
                if (!@copy($examplePath, $environmentPath)) {
                    return ['success' => false, 'message' => 'Gagal membuat .env dari .env.example. Periksa kepemilikan dan permission direktori aplikasi untuk user www.'];
                }
                @chmod($environmentPath, 0640);
            }
            if (!is_file($environmentPath) || !is_readable($environmentPath)) {
                return ['success' => false, 'message' => 'File .env tidak dapat dibaca. Periksa permission dan kepemilikan user www.'];
            }
            $contents = @file_get_contents($environmentPath);
            if (!is_string($contents)) {
                return ['success' => false, 'message' => 'File .env gagal dibaca. Periksa permission file untuk user www.'];
            }

            $changed = false;
            $setValue = static function (string $source, string $key, string $value, bool &$wasChanged): string {
                $pattern = '/^([ \\t]*' . preg_quote($key, '/') . '[ \\t]*=[ \\t]*).*$/m';
                if (preg_match($pattern, $source) === 1) {
                    $updated = preg_replace_callback($pattern, static fn (array $match): string => $match[1] . $value, $source, 1, $count);
                    $wasChanged = $wasChanged || ($count ?? 0) > 0;
                    return is_string($updated) ? $updated : $source;
                }
                $wasChanged = true;
                return rtrim($source) . PHP_EOL . $key . '=' . $value . PHP_EOL;
            };
            foreach (['APP_ENV' => 'production', 'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file'] as $key => $value) {
                $contents = $setValue($contents, $key, $value, $changed);
            }

            $keyValue = '';
            if (preg_match('/^APP_KEY[ \\t]*=[ \\t]*(.*)$/m', $contents, $keyMatch) === 1) {
                $keyValue = trim($keyMatch[1]);
                $keyValue = trim($keyValue, chr(32) . chr(9) . chr(13) . chr(10) . chr(34) . chr(39));
            }
            if ($keyValue === '') {
                $keyValue = 'base64:' . base64_encode(random_bytes(32));
                $contents = $setValue($contents, 'APP_KEY', $keyValue, $changed);
            }

            if ($changed) {
                if (!is_writable(dirname($environmentPath))) {
                    return ['success' => false, 'message' => 'Direktori root aplikasi tidak writable sehingga .env tidak dapat diperbarui. Jalankan chown -R www:www pada direktori aplikasi.'];
                }
                if (!is_writable($environmentPath)) {
                    return ['success' => false, 'message' => 'File .env tidak writable. Jalankan chown www:www .env lalu chmod 640 .env.'];
                }
                $permissions = ((int) @fileperms($environmentPath) & 0777);
                $this->writeAtomicFile($environmentPath, $contents, $permissions > 0 ? $permissions : 0640);
            }

            foreach ([storage_path(), storage_path('app/private'), storage_path('framework'), storage_path('framework/cache/data'), storage_path('framework/sessions'), storage_path('framework/views'), storage_path('logs'), base_path('bootstrap/cache')] as $directory) {
                if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
                    return ['success' => false, 'message' => 'Direktori runtime Laravel tidak dapat dibuat. Jalankan chown -R www:www storage bootstrap/cache.'];
                }
                if (!is_writable($directory)) {
                    return ['success' => false, 'message' => 'Direktori runtime Laravel tidak writable. Jalankan chown -R www:www storage bootstrap/cache lalu chmod -R ug+rwX storage bootstrap/cache.'];
                }
            }

            if (is_file(base_path('bootstrap/cache/config.php')) && Artisan::call('config:clear') !== 0) {
                return ['success' => false, 'message' => 'Cache konfigurasi Laravel tidak dapat dibersihkan. Periksa permission bootstrap/cache.'];
            }
            config(['app.env' => 'production', 'app.key' => $keyValue, 'session.driver' => 'file', 'cache.default' => 'file']);
            return ['success' => true, 'message' => 'Bootstrap environment installer siap.'];
        } catch (Throwable $exception) {
            Log::error('CBT installer environment bootstrap failed.', ['exception' => get_class($exception)]);
            return ['success' => false, 'message' => 'Bootstrap environment gagal. Periksa permission direktori aplikasi, storage, dan bootstrap/cache untuk user www.'];
        }
    }

    public function isInstalled(): bool
    {
        if (File::exists(storage_path('installed.lock')) || config('app.installed') === true) {
            return true;
        }

        try {
            return $this->stateStore->read()['state'] === 'LOCKED';
        } catch (Throwable $exception) {
            // A corrupt state file must never reopen the installer.
            Log::critical('CBT installer state is unreadable; installer access is blocked.');
            return true;
        }
    }

    public function checkRequirements(): array
    {
        $minPhpVersion = '8.3.0';
        $currentPhpVersion = PHP_VERSION;
        $phpSatisfied = version_compare($currentPhpVersion, $minPhpVersion, '>=');

        // Laravel 13 runtime requirements plus extensions used by this CBT application.
        // Keep this gate aligned with the documented deployment/runtime contract.
        $requiredExtensions = [
            'bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'filter', 'gd', 'hash',
            'json', 'mbstring', 'openssl', 'pcre', 'pdo', 'pdo_mysql', 'session',
            'tokenizer', 'xml', 'xmlwriter', 'zip', 'sodium',
        ];

        $extensionResults = [];
        $allExtensionsSatisfied = true;
        foreach ($requiredExtensions as $extension) {
            $loaded = extension_loaded($extension);
            $extensionResults[$extension] = $loaded;
            $allExtensionsSatisfied = $allExtensionsSatisfied && $loaded;
        }

        $directories = [
            'storage' => storage_path(),
            'storage/framework' => storage_path('framework'),
            'storage/logs' => storage_path('logs'),
            'storage/app/private' => storage_path('app/private'),
            'bootstrap/cache' => base_path('bootstrap/cache'),
        ];

        $permissionResults = [];
        $allPermissionsSatisfied = true;
        foreach ($directories as $name => $path) {
            $writable = is_dir($path) ? is_writable($path) : is_writable(dirname($path));
            $permissionResults[$name] = ['path' => $path, 'writable' => $writable];
            $allPermissionsSatisfied = $allPermissionsSatisfied && $writable;
        }

        $isHttps = request()->secure();
        $appKeyConfigured = is_string(config('app.key')) && strlen((string) config('app.key')) >= 32;
        $isReady = $phpSatisfied && $allExtensionsSatisfied && $allPermissionsSatisfied && $isHttps && $appKeyConfigured;
        $hostingCompatibility = $this->hostingCompatibilityDiagnostics();

        return [
            'is_ready' => $isReady,
            'redis_status' => $hostingCompatibility['redis_status'],
            'symlink_status' => $hostingCompatibility['symlink_status'],
            'hosting_profile' => $hostingCompatibility['hosting_profile'],
            'recommended_cache_store' => $hostingCompatibility['recommended_cache_store'],
            'recommended_queue_connection' => $hostingCompatibility['recommended_queue_connection'],
            'hosting_compatibility' => $hostingCompatibility,
            'php' => ['current' => $currentPhpVersion, 'required' => $minPhpVersion, 'satisfied' => $phpSatisfied],
            'extensions' => ['list' => $extensionResults, 'satisfied' => $allExtensionsSatisfied],
            'permissions' => ['list' => $permissionResults, 'satisfied' => $allPermissionsSatisfied],
            'app_key' => ['configured' => $appKeyConfigured],
            'environment' => [
                'https' => $isHttps,
                'upload_max' => ini_get('upload_max_filesize'),
                'post_max' => ini_get('post_max_size'),
                'memory_limit' => ini_get('memory_limit'),
            ],
        ];
    }

    private function hostingCompatibilityDiagnostics(): array
    {
        $redisStatus = !extension_loaded('redis')
            ? 'NOT_INSTALLED'
            : ($this->redisServerResponds() ? 'READY' : 'UNREACHABLE');

        $disabledFunctions = array_filter(array_map(
            static fn (string $function): string => strtolower(trim($function)),
            explode(',', (string) ini_get('disable_functions'))
        ));
        $symlinkAvailable = function_exists('symlink')
            && !in_array('symlink', $disabledFunctions, true);
        $symlinkStatus = $symlinkAvailable ? 'AVAILABLE' : 'DISABLED';

        $isDedicated = $redisStatus === 'READY';
        $hostingProfile = [
            'profile' => $isDedicated ? 'VPS_DEDICATED' : 'SHARED_HOSTING',
            'recommended_cache_store' => $isDedicated ? 'redis' : 'file',
            'recommended_queue_connection' => $isDedicated ? 'redis' : 'database',
            'operational_recommendation' => $isDedicated
                ? null
                : 'Disarankan menggunakan Mode Ujian SEMI_ONLINE agar lebih ringan dan tahan gangguan jaringan pada lingkungan Shared Hosting.',
        ];

        return [
            'redis_status' => $redisStatus,
            'symlink_status' => $symlinkStatus,
            'hosting_profile' => $hostingProfile,
            'recommended_cache_store' => $hostingProfile['recommended_cache_store'],
            'recommended_queue_connection' => $hostingProfile['recommended_queue_connection'],
        ];
    }

    private function redisServerResponds(): bool
    {
        $redis = config('database.redis.default', []);
        $host = trim((string) ($redis['host'] ?? '127.0.0.1'));
        $port = (int) ($redis['port'] ?? 6379);
        if ($host === '' || $port < 1 || $port > 65535) {
            return false;
        }

        $errno = 0;
        $error = '';
        $address = 'tcp://' . (str_contains($host, ':') ? '[' . trim($host, '[]') . ']' : $host) . ':' . $port;
        $socket = @stream_socket_client($address, $errno, $error, 1.0, STREAM_CLIENT_CONNECT);
        if (!is_resource($socket)) {
            return false;
        }

        try {
            stream_set_timeout($socket, 1);
            $password = (string) ($redis['password'] ?? '');
            if ($password !== '') {
                $username = trim((string) ($redis['username'] ?? ''));
                $authParts = $username !== '' ? ['AUTH', $username, $password] : ['AUTH', $password];
                if (!$this->writeRedisCommand($socket, $authParts)) {
                    return false;
                }
                $authResponse = fgets($socket, 512);
                if (!is_string($authResponse) || !str_starts_with($authResponse, '+OK')) {
                    return false;
                }
            }

            if (!$this->writeRedisCommand($socket, ['PING'])) {
                return false;
            }

            $response = fgets($socket, 512);
            return is_string($response) && trim($response) === '+PONG';
        } catch (Throwable) {
            return false;
        } finally {
            fclose($socket);
        }
    }

    private function writeRedisCommand($socket, array $parts): bool
    {
        $payload = '*' . count($parts) . "\r\n";
        foreach ($parts as $part) {
            $part = (string) $part;
            $payload .= '$' . strlen($part) . "\r\n" . $part . "\r\n";
        }

        return @fwrite($socket, $payload) === strlen($payload);
    }

    private function applySharedHostingEnvironmentFallback(array $compatibility): void
    {
        if (($compatibility['redis_status'] ?? 'NOT_INSTALLED') === 'READY') {
            return;
        }

        $environmentPath = base_path('.env');
        if (is_link($environmentPath)) {
            throw new RuntimeException('INSTALLER_ENV_FILE_SYMLINK_BLOCKED');
        }

        $contents = is_file($environmentPath) ? @file_get_contents($environmentPath) : '';
        if (!is_string($contents)) {
            throw new RuntimeException('INSTALLER_ENV_READ_FAILED');
        }

        $settings = ['CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'database'];
        $effective = [];
        $changed = false;

        foreach ($settings as $key => $fallback) {
            $pattern = '/^([ \\t]*' . preg_quote($key, '/') . '[ \\t]*=[ \\t]*)(.*)$/m';
            if (preg_match($pattern, $contents, $matches) === 1) {
                $rawValue = trim($matches[2]);
                $value = trim($rawValue, " \\t\\n\\r\\0\\x0B\\\"'");
                $value = preg_replace('/[ \\t]+#.*$/', '', $value) ?? $value;
                if ($value === '' || strtolower($value) === 'redis') {
                    $replacements = 0;
                    $contents = preg_replace($pattern, '${1}' . $fallback, $contents, 1, $replacements) ?? $contents;
                    $changed = $changed || $replacements > 0;
                    $effective[$key] = $fallback;
                } else {
                    $effective[$key] = $value;
                }
            } else {
                $contents = rtrim($contents) . PHP_EOL . $key . '=' . $fallback . PHP_EOL;
                $changed = true;
                $effective[$key] = $fallback;
            }
        }

        if ($changed) {
            if (is_file($environmentPath) && !is_writable($environmentPath)) {
                throw new RuntimeException('INSTALLER_ENV_FILE_NOT_WRITABLE');
            }
            if (!is_file($environmentPath) && !is_writable(dirname($environmentPath))) {
                throw new RuntimeException('INSTALLER_ENV_DIRECTORY_NOT_WRITABLE');
            }

            $filePermissions = is_file($environmentPath) ? @fileperms($environmentPath) : false;
            $permissions = is_int($filePermissions) ? ($filePermissions & 0777) : 0600;
            $this->writeAtomicFile($environmentPath, $contents, $permissions > 0 ? $permissions : 0600);
            if (is_file(base_path('bootstrap/cache/config.php')) && Artisan::call('config:clear') !== 0) {
                throw new RuntimeException('INSTALLER_CONFIG_CACHE_CLEAR_FAILED');
            }
        }

        config([
            'cache.default' => $effective['CACHE_STORE'],
            'queue.default' => $effective['QUEUE_CONNECTION'],
        ]);
    }

    /** Connection check is read-only and never stores database credentials in installer state. */
    public function testDatabaseConnection(array $params): array
    {
        $databaseSetup = $this->ensureDatabaseExists($params);
        if (!$databaseSetup['success']) {
            return $databaseSetup;
        }

        $inspection = $this->inspectDatabase($params);
        if (!$inspection['success']) {
            return $inspection;
        }

        return [
            'success' => true,
            'message' => $inspection['is_empty']
                ? 'Koneksi database berhasil; database target terdeteksi kosong.'
                : 'Koneksi berhasil, tetapi database target sudah memiliki objek database dan tidak aman untuk instalasi baru.',
            'version' => $inspection['version'],
            'engine' => $inspection['engine'] ?? null,
            'database_empty' => $inspection['is_empty'],
            'database_created' => $databaseSetup['database_created'],
            'object_count' => count($inspection['objects']),
        ];
    }

    protected function ensureDatabaseExists(array $params): array
    {
        try {
            $normalized = $this->normalizeDatabaseParams($params);
        } catch (Throwable) {
            return [
                'success' => false,
                'database_created' => false,
                'message' => 'Nama database tidak valid. Gunakan 1–64 karakter yang hanya berisi huruf, angka, dan garis bawah (_). Periksa juga host, port, dan kelengkapan parameter.',
            ];
        }

        try {
            $this->createDatabase($normalized);
            $this->connectPdo($normalized);

            return ['success' => true, 'database_created' => true];
        } catch (Throwable $creationException) {
            $errorInfo = $creationException instanceof \PDOException ? ($creationException->errorInfo ?? []) : [];
            $driverCode = (int) ($errorInfo[1] ?? 0);
            $sqlState = (string) $creationException->getCode();

            if ($driverCode === 1045) {
                return [
                    'success' => false,
                    'database_created' => false,
                    'message' => 'Login MySQL gagal: username atau password ditolak oleh server. Periksa kredensial user MySQL dan pastikan user tersebut terhubung ke database tujuan.',
                ];
            }

            if (in_array($driverCode, [2002, 2003, 2005], true)) {
                return [
                    'success' => false,
                    'database_created' => false,
                    'message' => 'Server MySQL tidak dapat dijangkau. Periksa hostname, port, dan status layanan MySQL pada hosting.',
                ];
            }

            if ($sqlState === '42000' || in_array($driverCode, [1044, 1142], true)) {
                try {
                    $this->connectPdo($normalized);

                    return [
                        'success' => true,
                        'database_created' => false,
                        'message' => 'Database yang sudah ada berhasil diakses. User ini tidak memiliki hak CREATE DATABASE sehingga database baru harus dibuat melalui panel hosting.',
                    ];
                } catch (Throwable $connectionException) {
                    $connectionInfo = $connectionException instanceof \PDOException ? ($connectionException->errorInfo ?? []) : [];
                    $connectionCode = (int) ($connectionInfo[1] ?? 0);

                    if ($connectionCode === 1045) {
                        return [
                            'success' => false,
                            'database_created' => false,
                            'message' => 'Login MySQL gagal: username atau password ditolak. User MySQL dengan hak CREATE DATABASE (atau root pada server yang mengizinkannya) dapat membuat database otomatis; jika tidak, buat database melalui panel hosting dan berikan hak akses kepada user.',
                        ];
                    }

                    return [
                        'success' => false,
                        'database_created' => false,
                        'message' => 'User MySQL tidak memiliki hak CREATE DATABASE dan database tujuan belum dapat diakses. Gunakan user root atau user yang memiliki hak CREATE DATABASE agar installer membuat database otomatis; pada shared hosting, buat database kosong melalui cPanel → MySQL Databases, lalu hubungkan user dengan hak akses penuh.',
                    ];
                }
            }

            return [
                'success' => false,
                'database_created' => false,
                'message' => 'Koneksi/login MySQL gagal atau server menolak operasi database. Periksa hostname, port, username, password, dan hak akses user MySQL. User root atau user dengan hak CREATE DATABASE dapat membuat database baru secara otomatis.',
            ];
        }
    }

    protected function createDatabase(array $params): void
    {
        $server = $this->connectServerPdo($params);
        $server->exec(sprintf(
            'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            $params['database']
        ));
    }

    protected function connectServerPdo(array $params): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $params['host'], $params['port']);

        return new PDO($dsn, $params['username'], $params['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    /** Fail-closed database inspection: any table/view or inspection error is unsafe. */
    public function inspectDatabase(array $params): array
    {
        try {
            $normalized = $this->normalizeDatabaseParams($params);
            $pdo = $this->connectPdo($normalized);
            $version = (string) ($pdo->query('SELECT VERSION()')->fetchColumn() ?: 'unknown');
            $numericVersion = preg_match('/(\d+\.\d+(?:\.\d+)?)/', $version, $versionMatch) ? $versionMatch[1] : '0.0.0';
            if (stripos($version, 'mariadb') !== false || version_compare($numericVersion, '8.0.0', '<')) {
                return [
                    'success' => false,
                    'is_empty' => false,
                    'objects' => [],
                    'version' => $version,
                    'engine' => null,
                    'fingerprint' => null,
                    'message' => 'CBT Madrasah mensyaratkan MySQL 8.0+; server database yang terdeteksi tidak memenuhi persyaratan.',
                ];
            }
            $engine = strtolower((string) $pdo->query('SELECT @@default_storage_engine')->fetchColumn());
            if ($engine !== 'innodb') {
                return [
                    'success' => false,
                    'is_empty' => false,
                    'objects' => [],
                    'version' => $version,
                    'engine' => $engine,
                    'fingerprint' => null,
                    'message' => 'Storage engine default database harus InnoDB. Instalasi diblokir sampai konfigurasi MySQL diperbaiki.',
                ];
            }
            $objects = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
            $names = array_values(array_map(static fn (array $row) => (string) $row[0], $objects));
            sort($names, SORT_STRING);

            return [
                'success' => true,
                'is_empty' => $names === [],
                'objects' => $names,
                'version' => $version,
                'engine' => $engine,
                'fingerprint' => $this->databaseFingerprint($normalized),
            ];
        } catch (Throwable $exception) {
            return [
                'success' => false,
                'is_empty' => false,
                'objects' => [],
                'version' => null,
                'engine' => null,
                'fingerprint' => null,
                'message' => 'Database tidak dapat diverifikasi. Periksa koneksi dan hak inspeksi database; instalasi ditolak demi keamanan.',
            ];
        }
    }

    public function inspectCurrentDatabase(): array
    {
        $connection = config('database.connections.mysql', []);
        $inspection = $this->inspectDatabase([
            'host' => $connection['host'] ?? '',
            'port' => $connection['port'] ?? 3306,
            'database' => $connection['database'] ?? '',
            'username' => $connection['username'] ?? '',
            'password' => $connection['password'] ?? '',
        ]);

        $state = $this->safeReadState();
        $retryableState = $state !== null
            && in_array($state['state'], ['SCHEMA_FAILED', 'SCHEMA_MIGRATING'], true);
        $stateMatches = $state !== null
            && in_array($state['state'], ['DB_CONFIG_VERIFIED', 'SCHEMA_FAILED', 'SCHEMA_MIGRATING'], true)
            && hash_equals((string) ($state['db_fingerprint'] ?? ''), (string) ($inspection['fingerprint'] ?? ''));

        return [
            'success' => $inspection['success'],
            'has_tables' => !$inspection['success'] || (!$retryableState && !$inspection['is_empty']),
            'safe_to_migrate' => $inspection['success'] && $stateMatches,
            'state' => $state['state'] ?? 'UNKNOWN',
            'message' => $inspection['message'] ?? ($retryableState && $stateMatches
                ? 'Percobaan migrasi sebelumnya terhenti. Database parsial terikat pada fingerprint yang sama dan akan dibersihkan otomatis sebelum migrasi ulang.'
                : ($stateMatches
                    ? 'Database target telah diverifikasi untuk instalasi baru.'
                    : 'Konfigurasi database belum diverifikasi pada sesi installer ini.')),
        ];
    }

    /** Backward-compatible fail-closed predicate used by older views/tests. */
    public function checkExistingTables(array $params = []): bool
    {
        if ($params === []) {
            $connection = config('database.connections.mysql', []);
            $params = [
                'host' => $connection['host'] ?? '',
                'port' => $connection['port'] ?? 3306,
                'database' => $connection['database'] ?? '',
                'username' => $connection['username'] ?? '',
                'password' => $connection['password'] ?? '',
            ];
        }

        $inspection = $this->inspectDatabase($params);
        return !$inspection['success'] || !$inspection['is_empty'];
    }

    /** Save a verified empty MySQL target into private runtime storage using atomic replacement. */
    public function saveDatabaseConfig(array $params): array
    {
        $requirements = $this->checkRequirements();
        if (!$requirements['is_ready']) {
            return ['success' => false, 'message' => 'Persyaratan server belum terpenuhi. Selesaikan pemeriksaan PHP, ekstensi, dan permission sebelum konfigurasi database.'];
        }

        $databaseSetup = $this->ensureDatabaseExists($params);
        if (!$databaseSetup['success']) {
            return ['success' => false, 'message' => $databaseSetup['message']];
        }

        $inspection = $this->inspectDatabase($params);
        if (!$inspection['success']) {
            return ['success' => false, 'message' => $inspection['message']];
        }
        if (!$inspection['is_empty']) {
            return [
                'success' => false,
                'message' => 'Database target tidak kosong. Installer hanya menerima database baru yang benar-benar kosong; tidak ada tabel yang akan dihapus.',
            ];
        }

        try {
            $normalized = $this->normalizeDatabaseParams($params);
            return $this->stateStore->synchronized(function (array $state) use ($normalized, $inspection, $requirements, $databaseSetup): array {
                if (!in_array($state['state'], ['UNINITIALIZED', 'DB_CONFIG_VERIFIED'], true)) {
                    return ['success' => false, 'message' => 'Konfigurasi database tidak dapat diubah setelah migrasi dimulai.'];
                }

                $this->writeDatabaseEnvironment($normalized);
                $this->applySharedHostingEnvironmentFallback($requirements['hosting_compatibility']);
                config([
                    'database.default' => 'mysql',
                    'database.connections.mysql.host' => $normalized['host'],
                    'database.connections.mysql.port' => $normalized['port'],
                    'database.connections.mysql.database' => $normalized['database'],
                    'database.connections.mysql.username' => $normalized['username'],
                    'database.connections.mysql.password' => $normalized['password'],
                ]);
                DB::purge('mysql');

                $this->stateStore->write([
                    'state' => 'DB_CONFIG_VERIFIED',
                    'db_fingerprint' => $inspection['fingerprint'],
                    'database' => $normalized['database'],
                    'host' => $normalized['host'],
                    'port' => $normalized['port'],
                    'username' => $normalized['username'],
                ]);

                return ['success' => true, 'message' => $databaseSetup['database_created']
                    ? 'Database berhasil dibuat atau sudah tersedia; konfigurasi disimpan dan target kosong terverifikasi.'
                    : 'Database yang telah dibuat melalui cPanel berhasil diverifikasi; konfigurasi disimpan dan target kosong terverifikasi.'];
            });
        } catch (Throwable $exception) {
            Log::error('CBT installer failed to save database configuration.', [
                'exception' => get_class($exception),
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
            return ['success' => false, 'message' => 'Konfigurasi database gagal disimpan: ' . $exception->getMessage()];
        }
    }

    /**
     * Execute one bounded installer request. Each migration batch and each seeder
     * is committed independently so reverse proxies never wait for the full install.
     */
    public function runMigrationBatch(int $batch): array
    {
        if ($batch < 0 || !$this->checkRequirements()['is_ready']) {
            return ['success' => false, 'message' => 'Persyaratan server belum terpenuhi atau nomor batch tidak valid.'];
        }

        try {
            return $this->stateStore->synchronized(function (array $state) use ($batch): array {
                if (!in_array($state['state'], ['DB_CONFIG_VERIFIED', 'SCHEMA_FAILED', 'SCHEMA_MIGRATING', 'SCHEMA_READY'], true)) {
                    return ['success' => false, 'message' => 'Tahap instalasi tidak mengizinkan batch migrasi.'];
                }
                if ($state['state'] === 'SCHEMA_READY' && $batch === (int) ($state['migration_batch'] ?? -1)) {
                    return [
                        'success' => true,
                        'completed' => true,
                        'message' => 'Migrasi dan seeding sudah selesai.',
                        'processed_count' => 95,
                        'total_count' => 95,
                        'percentage' => 100,
                        'next_batch' => null,
                        'redirect_url' => route('installer.admin'),
                    ];
                }
                if ($this->isInstalled()) {
                    return ['success' => false, 'message' => 'Installer sudah dikunci permanen.'];
                }

                $fingerprint = $this->databaseFingerprint($this->currentDatabaseParams());
                if (!hash_equals((string) ($state['db_fingerprint'] ?? ''), $fingerprint)) {
                    return ['success' => false, 'message' => 'Fingerprint database berubah. Verifikasi ulang database diperlukan.'];
                }

                $lastBatch = (int) ($state['migration_batch'] ?? -1);
                if ($state['state'] === 'SCHEMA_MIGRATING' && $batch <= $lastBatch) {
                    return $this->migrationBatchProgress($state);
                }
                if ($batch !== $lastBatch + 1 && !($batch === 0 && in_array($state['state'], ['DB_CONFIG_VERIFIED', 'SCHEMA_FAILED'], true))) {
                    return ['success' => false, 'message' => 'Urutan batch tidak sesuai checkpoint installer.', 'next_batch' => $lastBatch + 1];
                }

                try {
                    if ($batch === 0 && $state['state'] !== 'SCHEMA_MIGRATING') {
                        $inspection = $this->inspectDatabase($this->currentDatabaseParams());
                        if (!$inspection['success']) {
                            return ['success' => false, 'message' => $inspection['message'] ?? 'Database tidak dapat diverifikasi.'];
                        }
                        if (!$inspection['is_empty'] && $state['state'] !== 'SCHEMA_FAILED') {
                            return ['success' => false, 'message' => 'Database tidak lagi kosong setelah verifikasi. Operasi clean reset diblokir demi keamanan.'];
                        }
                        $wipe = Artisan::call('db:wipe', ['--force' => true, '--drop-views' => true]);
                        if ($wipe !== 0) {
                            throw new RuntimeException('DATABASE_WIPE_EXIT_' . $wipe);
                        }
                        $state = array_merge($state, [
                            'state' => 'SCHEMA_MIGRATING',
                            'migration_batch' => 0,
                            'migration_seed_index' => 0,
                            'migration_total_count' => count(glob(database_path('migrations/*.php')) ?: []),
                            'migration_completed_count' => 0,
                            'last_error_code' => null,
                        ]);
                        $this->stateStore->write($state);

                        return $this->migrationBatchProgress($state, 'Database siap. Memulai migrasi skema.');
                    }

                    $migrationFiles = glob(database_path('migrations/*.php')) ?: [];
                    sort($migrationFiles, SORT_STRING);
                    $total = count($migrationFiles);
                    if ($total !== 95) {
                        throw new RuntimeException('MIGRATION_FILE_COUNT_INVALID');
                    }

                    $applied = DB::getSchemaBuilder()->hasTable('migrations')
                        ? DB::table('migrations')->pluck('migration')->map(fn ($name) => (string) $name)->all()
                        : [];
                    $pending = array_values(array_filter($migrationFiles, static function (string $path) use ($applied): bool {
                        return !in_array(pathinfo($path, PATHINFO_FILENAME), $applied, true);
                    }));

                    if ($pending !== []) {
                        $paths = array_slice($pending, 0, 5);
                        $batchDirectory = storage_path('app/private/installer-migrations/batch-' . $batch);
                        File::deleteDirectory($batchDirectory);
                        File::ensureDirectoryExists($batchDirectory, 0700, true);
                        foreach ($paths as $migrationPath) {
                            if (!File::copy($migrationPath, $batchDirectory . DIRECTORY_SEPARATOR . basename($migrationPath))) {
                                throw new RuntimeException('MIGRATION_BATCH_STAGING_FAILED');
                            }
                        }

                        try {
                            $exitCode = Artisan::call('migrate', [
                                '--force' => true,
                                '--path' => [$batchDirectory],
                                '--realpath' => true,
                            ]);
                        } finally {
                            File::deleteDirectory($batchDirectory);
                        }
                        if ($exitCode !== 0) {
                            throw new RuntimeException('MIGRATION_BATCH_EXIT_' . $exitCode);
                        }

                        $state = array_merge($state, [
                            'migration_batch' => $batch,
                            'migration_completed_count' => (int) DB::table('migrations')->count(),
                            'migration_total_count' => $total,
                        ]);
                        $this->stateStore->write($state);

                        return $this->migrationBatchProgress($state, 'Migrasi skema berjalan.');
                    }

                    $seeders = [
                        'Database\\Seeders\\SystemTenantSeeder',
                        'Database\\Seeders\\CurriculumReferenceSourceSeeder',
                        'Database\\Seeders\\CurriculumRegistryBootstrapSeeder',
                        'Database\\Seeders\\MadrasahIbtidaiyahMasterCpSeeder',
                        'Database\\Seeders\\MadrasahIbtidaiyahKbcMasterSeeder',
                        'Database\\Seeders\\AssessmentTaxonomySeeder',
                    ];
                    $seedIndex = (int) ($state['migration_seed_index'] ?? 0);
                    if ($seedIndex < count($seeders)) {
                        DB::transaction(function () use ($seeders, $seedIndex): void {
                            $exitCode = Artisan::call('db:seed', [
                                '--class' => $seeders[$seedIndex],
                                '--force' => true,
                            ]);
                            if ($exitCode !== 0) {
                                throw new RuntimeException('REFERENCE_SEED_EXIT_' . $seedIndex);
                            }
                            if ($seedIndex === 0) {
                                $this->permissionBootstrapper->bootstrap();
                                foreach ([
                                    'tenant.view' => 'Lihat Madrasah',
                                    'user.view' => 'Lihat Akun Pengguna',
                                    'exam.close' => 'Guru menutup ujian sesuai kewenangan dan audit',
                                ] as $name => $label) {
                                    \App\Models\Permission::firstOrCreate(['name' => $name], ['label' => $label]);
                                }
                            }
                        });
                        $state = array_merge($state, [
                            'migration_batch' => $batch,
                            'migration_seed_index' => $seedIndex + 1,
                            'migration_completed_count' => $total,
                            'migration_total_count' => $total,
                        ]);
                        $this->stateStore->write($state);

                        return $this->migrationBatchProgress($state, 'Menyusun data awal (' . ($seedIndex + 1) . '/' . count($seeders) . ').');
                    }

                    DB::transaction(function (): void {
                        $this->permissionBootstrapper->bootstrap();
                    });
                    $migrationCheck = $this->verifyMigrationLedger();
                    if (!$migrationCheck['success'] || $migrationCheck['applied_count'] !== 95) {
                        throw new RuntimeException('MIGRATION_LEDGER_INCOMPLETE');
                    }

                    $readyState = array_merge($state, [
                        'state' => 'SCHEMA_READY',
                        'migration_batch' => $batch,
                        'migration_completed_count' => 95,
                        'migration_total_count' => 95,
                        'migration_count' => $migrationCheck['applied_count'],
                        'schema_fingerprint' => $this->schemaFingerprint(),
                        'last_error_code' => null,
                    ]);
                    $this->stateStore->write($readyState);

                    return [
                        'success' => true,
                        'completed' => true,
                        'message' => 'Migrasi dan seeding selesai. Ledger 95 migration serta lima role resmi telah diverifikasi.',
                        'processed_count' => 95,
                        'total_count' => 95,
                        'percentage' => 100,
                        'next_batch' => null,
                        'redirect_url' => route('installer.admin'),
                    ];
                } catch (Throwable $exception) {
                    $code = $exception instanceof RuntimeException ? $exception->getMessage() : 'MIGRATION_BATCH_EXCEPTION';
                    $this->stateStore->write(array_merge($state, [
                        'state' => 'SCHEMA_FAILED',
                        'last_valid_state' => 'DB_CONFIG_VERIFIED',
                        'last_error_code' => $code,
                        'last_error_at' => date(DATE_ATOM),
                    ]));
                    Log::error('CBT installer chunked migration failed.', [
                        'exception' => get_class($exception),
                        'code' => $code,
                        'batch' => $batch,
                        'artisan_output_tail' => substr(Artisan::output(), -3000),
                    ]);

                    return ['success' => false, 'message' => 'Batch migrasi gagal. Database ditandai untuk recovery; jalankan ulang siklus instalasi dari batch awal.', 'error_code' => $code];
                }
            });
        } catch (Throwable $exception) {
            Log::error('CBT installer batch lock failed.', ['exception' => get_class($exception)]);
            return ['success' => false, 'message' => 'Batch tidak dapat memperoleh penguncian installer. Coba kembali.'];
        }
    }

    private function migrationBatchProgress(array $state, string $message = 'Migrasi skema berjalan.'): array
    {
        $total = max(1, (int) ($state['migration_total_count'] ?? 95));
        $processed = min($total, (int) ($state['migration_completed_count'] ?? 0));
        $seedIndex = (int) ($state['migration_seed_index'] ?? 0);
        $percentage = min(95, (int) floor(($processed / $total) * 85) + (int) floor(($seedIndex / 6) * 10));

        return [
            'success' => true,
            'completed' => false,
            'message' => $message,
            'processed_count' => $processed,
            'total_count' => $total,
            'percentage' => $percentage,
            'next_batch' => ((int) ($state['migration_batch'] ?? 0)) + 1,
        ];
    }

    /** Run migrations once, under an exclusive lock, and verify the migration ledger. */
    public function runMigrations(): array
    {
        // Migrations and reference seeding may exceed PHP/FPM's normal request limit.
        // Keep the exclusive installer lock and request alive until the state transition completes.
        @ini_set('max_execution_time', '0');
        @set_time_limit(0);
        @ignore_user_abort(true);

        if (!$this->checkRequirements()['is_ready']) {
            return ['success' => false, 'message' => 'Persyaratan server belum terpenuhi. Migrasi diblokir.'];
        }

        try {
            return $this->stateStore->synchronized(function (array $state): array {
                if (!in_array($state['state'], ['DB_CONFIG_VERIFIED', 'SCHEMA_FAILED', 'SCHEMA_MIGRATING'], true)) {
                    return ['success' => false, 'message' => 'Tahap konfigurasi database belum terverifikasi atau installer sudah melewati tahap migrasi.'];
                }

                $params = $this->currentDatabaseParams();
                $fingerprint = $this->databaseFingerprint($params);
                if (!hash_equals((string) ($state['db_fingerprint'] ?? ''), $fingerprint)) {
                    return ['success' => false, 'message' => 'Konfigurasi database berubah setelah verifikasi. Ulangi verifikasi database sebelum migrasi.'];
                }

                if ($this->isInstalled()) {
                    return ['success' => false, 'message' => 'Installer sudah dikunci permanen. Operasi reset database ditolak.'];
                }
                $inspection = $this->inspectDatabase($params);
                if (!$inspection['success']) {
                    return ['success' => false, 'message' => $inspection['message'] ?? 'Database target tidak dapat diverifikasi.'];
                }

                $this->stateStore->write(array_merge($state, ['state' => 'SCHEMA_MIGRATING', 'last_error_code' => null]));
                $exitCode = null;
                $diagnosticOutput = '';
                try {
                    $wipeExitCode = Artisan::call('db:wipe', ['--force' => true, '--drop-views' => true]);
                    $diagnosticOutput .= Artisan::output();
                    if ($wipeExitCode !== 0) {
                        throw new RuntimeException('DATABASE_WIPE_EXIT_' . $wipeExitCode);
                    }
                    $exitCode = Artisan::call('migrate', ['--force' => true]);
                    $output = Artisan::output();
                    $diagnosticOutput .= $output;
                    if ($exitCode !== 0) {
                        throw new RuntimeException('MIGRATION_EXIT_' . $exitCode);
                    }

                    // Bootstrap only the production-safe reference catalogs. DatabaseSeeder
                    // creates the reserved System Tenant and official metadata registries;
                    // it does not create demo madrasahs, users, or CP content.
                    DB::transaction(function (): void {
                        $seedExitCode = Artisan::call('db:seed', ['--force' => true]);
                        if ($seedExitCode !== 0) {
                            throw new RuntimeException('REFERENCE_CATALOG_SEED_EXIT_' . $seedExitCode);
                        }
                    });
                    $diagnosticOutput .= "\n" . Artisan::output();

                    $migrationCheck = $this->verifyMigrationLedger();
                    if (!$migrationCheck['success']) {
                        throw new RuntimeException('MIGRATION_LEDGER_INCOMPLETE');
                    }

                    $schemaFingerprint = $this->schemaFingerprint();
                    $this->stateStore->write(array_merge($state, [
                        'state' => 'SCHEMA_READY',
                        'migration_count' => $migrationCheck['applied_count'],
                        'schema_fingerprint' => $schemaFingerprint,
                        'last_error_code' => null,
                    ]));

                    return [
                        'success' => true,
                        'message' => 'Migrasi selesai dan ledger seluruh migration telah diverifikasi.',
                        'migration_count' => $migrationCheck['applied_count'],
                    ];
                } catch (Throwable $exception) {
                    $code = $exception instanceof RuntimeException ? $exception->getMessage() : 'MIGRATION_EXCEPTION';
                    $this->stateStore->write(array_merge($state, [
                        'state' => 'SCHEMA_FAILED',
                        'last_valid_state' => 'DB_CONFIG_VERIFIED',
                        'last_error_code' => $code,
                        'last_error_at' => date(DATE_ATOM),
                    ]));
                    Log::error('CBT installer migration failed; manual recovery required.', [
                        'exception' => get_class($exception),
                        'exception_code' => $exception->getCode(),
                        'exit_code' => $exitCode,
                        'artisan_output_tail' => substr($diagnosticOutput, -4000),
                    ]);
                    return ['success' => false, 'message' => 'Migrasi gagal atau terhenti. Database parsial ditandai untuk pemulihan; ulangi langkah migrasi agar database target dibersihkan dan migrasi dijalankan dari awal.'];
                }
            });
        } catch (Throwable $exception) {
            Log::error('CBT installer migration lock failed.', ['exception' => get_class($exception)]);
            return ['success' => false, 'message' => 'Proses migrasi tidak dapat memperoleh penguncian installer. Coba kembali setelah memastikan tidak ada proses instalasi lain.'];
        }
    }

    /** Create a new tenant and a new Admin Madrasah account only.
     *
     * If the database transaction committed but the filesystem checkpoint did not,
     * a retry may reconcile the exact tenant/admin pair created by the prior attempt.
     * Any partial or mismatched pair fails closed and is never modified.
     */
    public function createInitialDataAndAdmin(array $data): array
    {
        $madrasahName = trim((string) ($data['madrasah_name'] ?? ''));
        $requestedCode = strtoupper(trim((string) ($data['madrasah_code'] ?? '')));
        $adminName = trim((string) ($data['admin_name'] ?? ''));
        $adminUsername = strtolower(trim((string) ($data['admin_username'] ?? '')));
        $adminEmail = strtolower(trim((string) ($data['admin_email'] ?? '')));
        $adminPassword = (string) ($data['admin_password'] ?? '');

        if ($madrasahName === '' || $adminName === '' || $adminUsername === '' || $adminPassword === '') {
            return ['success' => false, 'message' => 'Nama madrasah, nama Admin, username, dan password wajib diisi.'];
        }
        if (strlen($madrasahName) > 255 || strlen($adminName) > 255
            || ($requestedCode !== '' && ! preg_match('/^[A-Z0-9_-]{1,50}$/', $requestedCode))
            || ! preg_match('/^[a-z0-9._-]{3,80}$/', $adminUsername)
            || ($adminEmail !== '' && ! filter_var($adminEmail, FILTER_VALIDATE_EMAIL))
            || strlen($adminPassword) < 8) {
            return ['success' => false, 'message' => 'Format nama, username, email, atau panjang password tidak memenuhi ketentuan.'];
        }

        try {
            return $this->stateStore->synchronized(function (array $state) use ($madrasahName, $requestedCode, $adminName, $adminUsername, $adminEmail, $adminPassword): array {
                if (! in_array($state['state'], ['SCHEMA_READY', 'TENANT_CREATED'], true)) {
                    return ['success' => false, 'message' => 'Database belum mencapai tahap SCHEMA_READY. Pembuatan tenant dan Admin Madrasah diblokir.'];
                }
                if (! hash_equals((string) ($state['db_fingerprint'] ?? ''), $this->databaseFingerprint($this->currentDatabaseParams()))) {
                    return ['success' => false, 'message' => 'Database aktif berbeda dari database yang telah dimigrasikan.'];
                }
                $migrationCheck = $this->verifyMigrationLedger();
                if (! $migrationCheck['success']) {
                    return ['success' => false, 'message' => 'Migration ledger tidak lengkap. Pembuatan tenant/admin diblokir.'];
                }

                $madrasahCode = (string) ($state['tenant_code'] ?? $state['pending_tenant_code'] ?? $requestedCode);
                if ($madrasahCode === '') $madrasahCode = 'MD'.strtoupper(substr(bin2hex(random_bytes(8)), 0, 10));
                $madrasahCode = strtoupper($madrasahCode);
                if (! preg_match('/^[A-Z0-9_-]{1,50}$/', $madrasahCode)) return ['success' => false, 'message' => 'Kode instalasi internal tidak valid.'];

                foreach ([
                    'pending_tenant_code' => $madrasahCode,
                    'pending_madrasah_name' => $madrasahName,
                    'pending_admin_name' => $adminName,
                    'pending_admin_username' => $adminUsername,
                    'pending_admin_email' => $adminEmail,
                ] as $key => $value) {
                    if (isset($state[$key]) && (string) $state[$key] !== (string) $value) {
                        return ['success' => false, 'message' => 'Data installer berbeda dari percobaan yang belum selesai. Gunakan data yang sama atau lakukan audit pemulihan manual.'];
                    }
                }
                $pendingState = array_merge($state, [
                    'pending_tenant_code' => $madrasahCode,
                    'pending_madrasah_name' => $madrasahName,
                    'pending_admin_name' => $adminName,
                    'pending_admin_username' => $adminUsername,
                    'pending_admin_email' => $adminEmail,
                ]);
                $this->stateStore->write($pendingState);

                $tenantId = null;
                $adminId = null;
                $recovered = false;

                try {
                    DB::transaction(function () use ($pendingState, $madrasahName, $madrasahCode, $adminName, $adminUsername, $adminEmail, $adminPassword, &$tenantId, &$adminId, &$recovered): void {
                        // Serialize standalone tenant provisioning on the reserved System Tenant row.
                        // The System Tenant is reference-only and does not consume the one-madrasah slot.
                        $systemTenant = Tenant::withoutGlobalScopes()
                            ->whereKey(Tenant::SYSTEM_TENANT_ID)
                            ->lockForUpdate()
                            ->first();
                        if (! $systemTenant || $systemTenant->code !== Tenant::SYSTEM_TENANT_CODE) {
                            throw new RuntimeException('INSTALL_SYSTEM_TENANT_MISSING_OR_INVALID');
                        }

                        $existingTenant = Tenant::withoutGlobalScopes()->where('code', $madrasahCode)->lockForUpdate()->first();
                        $existingUserQuery = User::withoutGlobalScopes()->where('username', $adminUsername)->lockForUpdate();
                        $existingUser = $existingUserQuery->first();
                        $existingEmailUser = $adminEmail !== ''
                            ? User::withoutGlobalScopes()->where('email', $adminEmail)->lockForUpdate()->first()
                            : null;

                        if ($existingTenant || $existingUser || $existingEmailUser) {
                            if (! $existingTenant || ! $existingUser || ($existingEmailUser && (string) $existingEmailUser->id !== (string) $existingUser->id)
                                || $existingTenant->name !== $madrasahName || $existingUser->name !== $adminName
                                || strtolower((string) $existingUser->username) !== $adminUsername
                                || ($adminEmail !== '' && strtolower((string) $existingUser->email) !== $adminEmail)
                                || (string) $existingUser->tenant_id !== (string) $existingTenant->id
                                || ! Hash::check($adminPassword, (string) $existingUser->password)) {
                                throw new RuntimeException('INSTALL_RECOVERY_CONFLICT');
                            }
                            if (($pendingState['state'] ?? null) === 'TENANT_CREATED'
                                && ((string) ($pendingState['tenant_id'] ?? '') !== (string) $existingTenant->id
                                    || ($pendingState['tenant_code'] ?? null) !== $madrasahCode)) throw new RuntimeException('INSTALL_RECOVERY_CONFLICT');
                            $existingRoleNames = $existingUser->roles()->pluck('name')->sort()->values()->all();
                            if ($existingRoleNames !== ['ADMIN_MADRASAH']) throw new RuntimeException('INSTALL_RECOVERY_CONFLICT');
                            // Reconcile the local school profile in the same transaction. This is
                            // idempotent and preserves every legacy profile/branding field.
                            app(SchoolProfileBackfillService::class)->run(true);
                            $tenantId = $existingTenant->id; $adminId = $existingUser->id; $recovered = true;
                            return;
                        }

                        if (($pendingState['state'] ?? null) === 'TENANT_CREATED') throw new RuntimeException('INSTALL_RECOVERY_CONFLICT');

                        // A pristine installer placeholder may exist in a newly migrated standalone
                        // database. Reuse its UUID (preserving any legacy references) only when it is
                        // the exact reserved placeholder and has no users or local school profile.
                        $placeholder = Tenant::withoutGlobalScopes()
                            ->where('code', 'DEFAULT_LOCAL')
                            ->where('name', 'Default Local Madrasah')
                            ->whereNull('deleted_at')
                            ->lockForUpdate()
                            ->first();

                        if ($placeholder) {
                            $nonSystemTenantCount = Tenant::withoutGlobalScopes()
                                ->where('id', '!=', Tenant::SYSTEM_TENANT_ID)
                                ->count();
                            if ($nonSystemTenantCount !== 1) {
                                throw new RuntimeException('INSTALL_SINGLE_MADRASAH_LIMIT');
                            }

                            $placeholderHasUsers = User::withoutGlobalScopes()
                                ->where('tenant_id', $placeholder->id)
                                ->exists();
                            $placeholderHasProfile = \App\Models\SchoolProfile::withTrashed()
                                ->where('migration_source_id', $placeholder->id)
                                ->exists();

                            if ($placeholderHasUsers || $placeholderHasProfile) {
                                throw new RuntimeException('INSTALL_SINGLE_MADRASAH_LIMIT');
                            }

                            $placeholder->name = $madrasahName;
                            $placeholder->code = $madrasahCode;
                            $placeholder->save();
                            $tenant = $placeholder;
                        } else {
                            // Fail closed if any non-system madrasah tenant already exists.
                            // Count soft-deleted rows too, preventing tenant replacement.
                            $madrasahTenantCount = Tenant::withoutGlobalScopes()
                                ->where('id', '!=', Tenant::SYSTEM_TENANT_ID)
                                ->count();
                            if ($madrasahTenantCount !== 0) {
                                throw new RuntimeException('INSTALL_SINGLE_MADRASAH_LIMIT');
                            }

                            $tenant = Tenant::create(['name' => $madrasahName, 'code' => $madrasahCode]);
                        }
                        $tenantId = $tenant->id;
                        // Create the standalone local SchoolProfile before the installer
                        // commits. Legacy Tenant remains a temporary compatibility source.
                        app(SchoolProfileBackfillService::class)->run(true);
                        app(TenantContext::class)->setTenantId($tenant->id);
                        $this->tenantAcademicBootstrapper->bootstrap($tenant->id);
                        // Only the three operational portal roles are created for a new installation.
                        // Proktor is an assignment/menu capability inside the Guru portal, not a role.
                        $roleDefinitions = [
                            'ADMIN_MADRASAH' => 'Admin Madrasah',
                            'GURU' => 'Guru / Pengajar',
                            'SISWA' => 'Siswa / Peserta Ujian',
                        ];
                        $roles = [];
                        foreach ($roleDefinitions as $name => $label) $roles[$name] = Role::firstOrCreate(['name' => $name], ['label' => $label]);
                        $this->permissionBootstrapper->bootstrap();
                        $admin = User::forceCreate([
                            'tenant_id' => $tenant->id, 'name' => $adminName, 'username' => $adminUsername,
                            'email' => $adminEmail !== '' ? $adminEmail : null, 'password' => Hash::make($adminPassword),
                        ]);
                        $admin->roles()->sync([$roles['ADMIN_MADRASAH']->id]);
                        $adminId = $admin->id;
                    });
                } finally {
                    app(TenantContext::class)->setTenantId(null);
                }

                $this->stateStore->write(array_merge($pendingState, [
                    'state' => 'ADMIN_CREATED', 'tenant_id' => $tenantId, 'tenant_code' => $madrasahCode,
                    'admin_id' => $adminId, 'admin_username' => $adminUsername,
                    'last_error_code' => null, 'last_error_at' => null,
                ]));

                return [
                    'success' => true,
                    'message' => $recovered ? 'Data tenant dan Admin Madrasah dari transaksi sebelumnya berhasil diverifikasi.' : 'Profil madrasah dan akun Admin Madrasah berhasil dibuat.',
                    'admin_id' => $adminId, 'tenant_id' => $tenantId, 'recovered' => $recovered,
                ];
            });
        } catch (Throwable $exception) {
            $message = match ($exception instanceof RuntimeException ? $exception->getMessage() : '') {
                'INSTALL_RECOVERY_CONFLICT' => 'Data tenant/admin tidak cocok atau tidak lengkap. Installer dihentikan; tidak ada data existing yang diubah. Audit database diperlukan.',
                'INSTALL_SINGLE_MADRASAH_LIMIT' => 'Database instalasi sudah memiliki tenant madrasah. Satu instalasi mandiri hanya boleh memiliki satu tenant madrasah.',
                'INSTALL_SYSTEM_TENANT_MISSING_OR_INVALID' => 'System Tenant referensi tidak ditemukan atau identitasnya tidak valid. Instalasi dihentikan.',
                default => 'Gagal membuat tenant dan Admin Madrasah. Tidak ada akun existing yang akan diperbarui.',
            };
            Log::error('CBT installer tenant/admin creation failed.', [
                'exception' => get_class($exception),
                'diagnostic_code' => $this->safeInstallerDiagnosticCode($exception),
            ]);
            return ['success' => false, 'message' => $message];
        }
    }

    /**
     * Return only allowlisted diagnostic identifiers. Exception messages and
     * request/database data are deliberately excluded from installer logs.
     */
    private function safeInstallerDiagnosticCode(Throwable $exception): string
    {
        if (! ($exception instanceof RuntimeException)) {
            return 'UNCLASSIFIED';
        }

        return match ($exception->getMessage()) {
            'Verified KMA 1503/2025 phase registry is unavailable.' => 'ACADEMIC_REGISTRY_VERSION_MISSING',
            'KMA 1503/2025 phase registry is incomplete or ambiguous.' => 'ACADEMIC_REGISTRY_PHASES_INVALID',
            'KMA 1503/2025 MI grade registry is incomplete or ambiguous.' => 'ACADEMIC_REGISTRY_GRADES_INVALID',
            'Tenant context mismatch during academic bootstrap.' => 'TENANT_CONTEXT_MISMATCH',
            default => 'UNCLASSIFIED',
        };
    }

    public function currentState(): string
    {
        try {
            return $this->stateStore->read()['state'];
        } catch (Throwable $exception) {
            return 'UNKNOWN';
        }
    }

    public function completionStatus(): array
    {
        try {
            $state = $this->stateStore->read();
            return [
                'state' => $state['state'],
                'can_finalize' => in_array($state['state'], ['LICENSE_ACTIVATED', 'INSTALL_VERIFIED'], true) || (config('license.pre_activation_2026') && $state['state'] === 'PRE_ACTIVATION_READY'),
                'message' => in_array($state['state'], ['LICENSE_ACTIVATED', 'INSTALL_VERIFIED'], true) || (config('license.pre_activation_2026') && $state['state'] === 'PRE_ACTIVATION_READY')
                    ? 'Data instalasi telah dibuat. Lakukan verifikasi akhir dan penguncian installer.'
                    : 'Instalasi belum memenuhi seluruh prasyarat finalisasi.',
            ];
        } catch (Throwable $exception) {
            return ['state' => 'UNKNOWN', 'can_finalize' => false, 'message' => 'Status instalasi tidak dapat diverifikasi.'];
        }
    }

    /** Finalize only after postconditions have been verified. */
    public function lockInstaller(): bool
    {
        try {
            return $this->stateStore->synchronized(function (array $state): bool {
                $isPreActivation = config('license.pre_activation_2026')
                    && ($state['license_mode'] ?? null) === 'PRE_ACTIVATION_2026';
                $allowedStates = $isPreActivation
                    ? ['PRE_ACTIVATION_READY', 'INSTALL_VERIFIED']
                    : ['LICENSE_ACTIVATED', 'INSTALL_VERIFIED'];
                if (!in_array($state['state'], $allowedStates, true)) {
                    $this->recordFinalizationDiagnostic('INSTALL_STATE_NOT_FINALIZABLE');
                    return false;
                }

                // Step 5 is retry-safe: reconcile the local role catalog before
                // checking postconditions, including PRE_ACTIVATION_READY retries.
                try {
                    $this->permissionBootstrapper->bootstrap();
                } catch (Throwable $exception) {
                    $this->recordFinalizationDiagnostic('INSTALL_ROLE_BOOTSTRAP_FAILED', ['exception' => get_class($exception)]);
                    return false;
                }

                $verification = $this->verifyInstallationPostconditions($state);
                if (!$verification['success']) {
                    $code = (string) ($verification['failure_code'] ?? 'INSTALL_POSTCONDITION_FAILED');
                    $this->lastFinalizationFailureCode = preg_match('/^[A-Z0-9_]{3,80}$/', $code) ? $code : 'INSTALL_POSTCONDITION_FAILED';
                    $this->recordFinalizationDiagnostic($this->lastFinalizationFailureCode);
                    return false;
                }

                $verifiedState = array_merge($state, [
                    'state' => 'INSTALL_VERIFIED',
                    'migration_count' => $verification['migration_count'],
                    'schema_fingerprint' => $verification['schema_fingerprint'],
                ]);
                $this->stateStore->write($verifiedState);

                $runtimeConfigPath = storage_path('app/private/installer-runtime.php');
                $runtimeConfigExisted = is_file($runtimeConfigPath);
                $originalRuntimeConfig = $runtimeConfigExisted ? file_get_contents($runtimeConfigPath) : null;
                $originalBootstrapToken = config('installer.bootstrap_token');
                $lockPath = storage_path('installed.lock');
                $lockContent = json_encode([
                    'installed_at' => date(DATE_ATOM),
                    'version' => config('app.version', '1.0.0'),
                    'tenant_id' => $state['tenant_id'],
                    'admin_id' => $state['admin_id'],
                    'installation_identity_id' => $state['installation_identity_id'] ?? null,
                    'license_id' => $state['license_id'] ?? null,
                    'license_revision' => $state['license_revision'] ?? null,
                    'license_mode' => $isPreActivation ? 'PRE_ACTIVATION_2026' : 'PUBLISHER',
                    'pre_activation_issued_at' => $isPreActivation ? ($state['pre_activation_issued_at'] ?? null) : null,
                    'pre_activation_expires_at' => $isPreActivation ? ($state['pre_activation_expires_at'] ?? null) : null,
                    'schema_fingerprint' => $verification['schema_fingerprint'],
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;

                try {
                    // Disable the bootstrap token in a private writable runtime override; .env remains read-only.
                    $runtimeConfig = ['bootstrap_token' => null];
                    $runtimeContents = "<?php\n\nreturn " . var_export($runtimeConfig, true) . ";\n";
                    $this->writeAtomicFile($runtimeConfigPath, $runtimeContents, 0600);
                    config(['installer.bootstrap_token' => null]);
                    $configClearExit = Artisan::call('config:clear');
                    if ($configClearExit !== 0) {
                        throw new RuntimeException('INSTALLER_CONFIG_CACHE_CLEAR_FAILED');
                    }
                    $this->writeAtomicFile($lockPath, $lockContent, 0600);
                    $lockedState = array_merge($verifiedState, ['state' => 'LOCKED']);
                    $this->stateStore->write($lockedState);
                    config(['app.installed' => true]);

                    if (($lockedState['license_mode'] ?? null) === 'PRE_ACTIVATION_2026') {
                        $initiator = User::withoutGlobalScopes()
                            ->whereKey($lockedState['admin_id'] ?? null)
                            ->first();

                        app(AuditService::class)->log(
                            'PRE_ACTIVATION_FINALIZED',
                            'installation',
                            (string) $lockedState['installation_identity_id'],
                            [
                                'state' => (string) ($state['state'] ?? 'PRE_ACTIVATION_READY'),
                            ],
                            [
                                'state' => 'LOCKED',
                                'license_mode' => 'PRE_ACTIVATION_2026',
                                'schema_fingerprint' => $verification['schema_fingerprint'],
                                'pre_activation_issued_at' => $lockedState['pre_activation_issued_at'] ?? null,
                                'pre_activation_expires_at' => $lockedState['pre_activation_expires_at'] ?? null,
                                'migration_count' => $verification['migration_count'],
                            ],
                            AuditActor::installer('CBT Installer', $initiator)
                        );
                    }
                    return true;
                } catch (Throwable $exception) {
                    if (is_file($lockPath)) {
                        @unlink($lockPath);
                    }
                    // A failed audit write must not leave a half-finalized installation state.
                    try {
                        $this->stateStore->write($verifiedState);
                    } catch (Throwable) {
                        Log::critical('CBT installer state rollback failed after finalization error.');
                    }
                    if ($runtimeConfigExisted && $originalRuntimeConfig !== null) {
                        $this->writeAtomicFile($runtimeConfigPath, $originalRuntimeConfig, 0600);
                    } elseif (is_file($runtimeConfigPath)) {
                        @unlink($runtimeConfigPath);
                    }
                    try {
                        Artisan::call('config:clear');
                    } catch (Throwable) {
                        Log::warning('CBT installer config cache cleanup failed during finalization rollback.');
                    }
                    config([
                        'app.installed' => false,
                        'installer.bootstrap_token' => $originalBootstrapToken,
                    ]);
                    $this->recordFinalizationDiagnostic('INSTALL_FINALIZATION_EXCEPTION', ['exception' => get_class($exception)]);
                    Log::error('CBT installer final lock failed; install remains unfinalized.', ['exception' => get_class($exception)]);
                    return false;
                }
            });
        } catch (Throwable $exception) {
            $this->recordFinalizationDiagnostic('INSTALL_FINALIZATION_EXCEPTION', ['exception' => get_class($exception)]);
            Log::error('CBT installer finalization lock failed.', ['exception' => get_class($exception)]);
            return false;
        }
    }

    public function lastFinalizationFailureCode(): string
    {
        return $this->lastFinalizationFailureCode;
    }

    /** Write a credential-free installer diagnostic even when Laravel logging is unavailable. */
    private function recordFinalizationDiagnostic(string $code, array $context = []): void
    {
        $this->lastFinalizationFailureCode = $code;
        $directory = storage_path('app/private');
        $record = json_encode([
            'timestamp' => date(DATE_ATOM),
            'event' => 'INSTALL_FINALIZATION_REJECTED',
            'code' => $code,
            'context' => array_intersect_key($context, array_flip(['exception'])),
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        try {
            if (!is_dir($directory)) {
                @mkdir($directory, 0700, true);
            }
            $path = $directory . '/installer-diagnostics.log';
            if (is_dir($directory) && (is_file($path) || is_writable($directory))) {
                @file_put_contents($path, $record . PHP_EOL, FILE_APPEND | LOCK_EX);
                @chmod($path, 0600);
                return;
            }
        } catch (Throwable) {
            // Fall through to PHP's configured error log.
        }

        error_log('[NISKALA-CBT] ' . $record);
    }

    public function verifyInstallationPostconditions(array $state): array
    {
        try {
            if (!hash_equals((string) ($state['db_fingerprint'] ?? ''), $this->databaseFingerprint($this->currentDatabaseParams()))) {
                return ['success' => false, 'failure_code' => 'INSTALL_DATABASE_FINGERPRINT_MISMATCH', 'message' => 'Database fingerprint mismatch.'];
            }

            $migrationCheck = $this->verifyMigrationLedger();
            if (!$migrationCheck['success']) {
                return ['success' => false, 'failure_code' => 'INSTALL_MIGRATION_LEDGER_INCOMPLETE', 'message' => 'Migration ledger incomplete.'];
            }

            if (empty(config('app.key'))) {
                return ['success' => false, 'failure_code' => 'INSTALL_APP_KEY_MISSING', 'message' => 'APP_KEY is not configured.'];
            }

            $tenant = Tenant::withoutGlobalScopes()->whereKey($state['tenant_id'] ?? null)->first();
            $admin = User::withoutGlobalScopes()->with('roles.permissions')->whereKey($state['admin_id'] ?? null)->first();
            if (!$tenant || !$admin || $admin->tenant_id !== $tenant->id || $tenant->code !== ($state['tenant_code'] ?? null) || $admin->username !== ($state['admin_username'] ?? null)) {
                return ['success' => false, 'failure_code' => 'INSTALL_TENANT_ADMIN_MISMATCH', 'message' => 'Tenant/admin postcondition failed.'];
            }

            $identity = \App\Models\LocalInstallationIdentity::withoutGlobalScopes()->where('tenant_id', $tenant->id)->first();
            if (!$identity || (string) $identity->tenant_id !== (string) $tenant->id) return ['success' => false, 'failure_code' => 'INSTALL_IDENTITY_INVALID', 'message' => 'Identitas instalasi lokal tidak valid.'];
            $isPreActivation = ($state['license_mode'] ?? null) === 'PRE_ACTIVATION_2026';
            if ($isPreActivation) {
                if (!config('license.pre_activation_2026')
                    || !in_array(($state['state'] ?? null), ['PRE_ACTIVATION_READY', 'INSTALL_VERIFIED'], true)) {
                    return ['success' => false, 'failure_code' => 'INSTALL_PREACTIVATION_MODE_INVALID', 'message' => 'Mode pra-aktivasi tidak diizinkan oleh konfigurasi server atau state installer.'];
                }
                if ((string) ($state['installation_identity_id'] ?? '') !== (string) $identity->getKey()) {
                    return ['success' => false, 'failure_code' => 'INSTALL_IDENTITY_STATE_MISMATCH', 'message' => 'ID identitas instalasi tidak cocok dengan state installer.'];
                }
                if (!empty($state['license_id']) || !empty($state['license_revision'])) {
                    return ['success' => false, 'failure_code' => 'INSTALL_PREACTIVATION_LICENSE_CLAIM', 'message' => 'State pra-aktivasi tidak boleh memuat klaim lisensi aktif.'];
                }
                $issuedRaw = $state['pre_activation_issued_at'] ?? null;
                $expiresRaw = $state['pre_activation_expires_at'] ?? null;
                $deadlineRaw = config('license.pre_activation_issue_deadline');
                foreach ([$issuedRaw, $expiresRaw, $deadlineRaw] as $timestamp) {
                    if (!is_string($timestamp) || trim($timestamp) === '') {
                        return ['success' => false, 'failure_code' => 'INSTALL_PREACTIVATION_DATES_MISSING', 'message' => 'Tanggal penerbitan atau kedaluwarsa pilot tidak tersedia.'];
                    }
                }
                try {
                    $issuedAt = \Illuminate\Support\Carbon::parse($issuedRaw)->utc();
                    $expiresAt = \Illuminate\Support\Carbon::parse($expiresRaw)->utc();
                    $issueDeadline = \Illuminate\Support\Carbon::parse($deadlineRaw)->utc();
                } catch (Throwable) {
                    return ['success' => false, 'failure_code' => 'INSTALL_PREACTIVATION_DATES_INVALID', 'message' => 'Jadwal pra-aktivasi tidak valid.'];
                }
                $maxDays = max(1, (int) config('license.pre_activation_duration_days', 180));
                $now = \Illuminate\Support\Carbon::now('UTC');
                if ($issuedAt->greaterThan($issueDeadline)
                    || $issuedAt->greaterThan($now->copy()->addMinutes(5))
                    || $expiresAt->lessThanOrEqualTo($now)
                    || $expiresAt->lessThanOrEqualTo($issuedAt)
                    || $expiresAt->greaterThan($issuedAt->copy()->addDays($maxDays)->addMinutes(5))) {
                    return ['success' => false, 'failure_code' => 'INSTALL_PREACTIVATION_PERIOD_INVALID', 'message' => 'Masa berlaku pra-aktivasi tidak memenuhi batas pilot 2026.'];
                }
            } else {
                $licenseState = \App\Models\LocalLicenseState::query()->with('installation')->where('installation_identity_id', $identity->id)->first();
                if (!$licenseState || $licenseState->status !== 'ACTIVE' || (string) $licenseState->license_id !== (string) ($state['license_id'] ?? '') || $licenseState->lease_expires_at?->isPast()) return ['success' => false, 'failure_code' => 'INSTALL_PUBLISHER_LICENSE_INVALID', 'message' => 'Lisensi Publisher belum aktif atau lease telah kedaluwarsa.'];
                app(\App\Services\Licensing\LicenseArtifactVerifier::class)->assertOperational($licenseState);
            }

            $roleNames = $admin->roles->pluck('name')->sort()->values()->all();
            if ($roleNames !== ['ADMIN_MADRASAH']) {
                return ['success' => false, 'failure_code' => 'INSTALL_ADMIN_ROLE_BOUNDARY_FAILED', 'message' => 'Admin role boundary failed.'];
            }

            // Verify the complete five-role madrasah contract. KAMAD and
            // PENGAWAS_MADRASAH are official roles; only non-catalog roles are retired.
            $officialRoleNames = ['ADMIN_MADRASAH', 'KAMAD', 'PENGAWAS_MADRASAH', 'GURU', 'SISWA'];
            $roles = Role::with('permissions')
                ->whereIn('name', $officialRoleNames)
                ->get()
                ->keyBy('name');

            if ($roles->keys()->sort()->values()->all() !== collect($officialRoleNames)->sort()->values()->all()) {
                return ['success' => false, 'failure_code' => 'INSTALL_REQUIRED_ROLES_MISSING', 'message' => 'Required five-role madrasah bootstrap is incomplete.'];
            }

            $adminRole = $roles->get('ADMIN_MADRASAH');
            $guruRole = $roles->get('GURU');
            $siswaRole = $roles->get('SISWA');

            $requiredAdminPermissions = [
                'curriculum.view', 'curriculum.registry.manage', 'curriculum.source.manage',
                'assessment.taxonomy.manage', 'academic.manage', 'user.manage',
                'tenant.manage', 'exam.proctor.assign',
            ];
            foreach ($requiredAdminPermissions as $permission) {
                if (!$adminRole->permissions->contains('name', $permission)) {
                    return ['success' => false, 'failure_code' => 'INSTALL_ADMIN_PERMISSION_MISSING', 'message' => 'Admin Madrasah permission bootstrap is incomplete.'];
                }
            }

            $forbiddenAdminPermissions = [
                'curriculum.manage', 'question.manage', 'exam.manage', 'exam.assign',
                'exam.monitor', 'exam.token', 'exam.grade', 'exam.reopen', 'report.view',
            ];
            foreach ($forbiddenAdminPermissions as $permission) {
                if ($adminRole->permissions->contains('name', $permission)) {
                    return ['success' => false, 'failure_code' => 'INSTALL_ADMIN_GURU_PERMISSION_BOUNDARY_FAILED', 'message' => 'Admin/Guru permission boundary failed.'];
                }
            }

            $requiredGuruPermissions = [
                'curriculum.view', 'curriculum.manage', 'question.view', 'question.manage',
                'exam.manage', 'exam.assign', 'exam.monitor', 'exam.token',
                'exam.grade', 'exam.reopen', 'report.view',
            ];
            foreach ($requiredGuruPermissions as $permission) {
                if (!$guruRole->permissions->contains('name', $permission)) {
                    return ['success' => false, 'failure_code' => 'INSTALL_GURU_PERMISSION_MISSING', 'message' => 'Guru permission bootstrap is incomplete.'];
                }
            }

            $forbiddenGuruPermissions = [
                'curriculum.registry.manage', 'curriculum.source.manage', 'academic.manage',
                'user.manage', 'tenant.manage', 'exam.proctor.assign',
            ];
            foreach ($forbiddenGuruPermissions as $permission) {
                if ($guruRole->permissions->contains('name', $permission)) {
                    return ['success' => false, 'failure_code' => 'INSTALL_GURU_ADMIN_PERMISSION_BOUNDARY_FAILED', 'message' => 'Guru/Admin permission boundary failed.'];
                }
            }

            if ($siswaRole->permissions->isNotEmpty()) {
                return ['success' => false, 'failure_code' => 'INSTALL_SISWA_PERMISSION_BOUNDARY_FAILED', 'message' => 'Siswa role must not receive administrative or authoring permissions.'];
            }

            // No role outside the official five-role catalog may survive
            // finalization, regardless of whether it still has permission grants.
            if (Role::query()->whereNotIn('name', $officialRoleNames)->exists()) {
                return ['success' => false, 'failure_code' => 'INSTALL_RETIRED_ROLE_GRANTS_PRESENT', 'message' => 'Non-official role records or grants remain after role reconciliation.'];
            }

            return [
                'success' => true,
                'migration_count' => $migrationCheck['applied_count'],
                'schema_fingerprint' => $this->schemaFingerprint(),
            ];
        } catch (Throwable $exception) {
            Log::error('CBT installer postcondition verification failed.', ['exception' => get_class($exception)]);
            return ['success' => false, 'failure_code' => 'INSTALL_POSTCONDITION_EXCEPTION', 'message' => 'Postcondition instalasi tidak dapat diverifikasi.'];
        }
    }

    private function verifyMigrationLedger(): array
    {
        try {
            if (!DB::getSchemaBuilder()->hasTable('migrations')) {
                return ['success' => false, 'applied_count' => 0, 'missing' => []];
            }

            $expected = array_map(
                static fn ($file) => pathinfo($file->getFilename(), PATHINFO_FILENAME),
                File::allFiles(database_path('migrations'))
            );
            $applied = DB::table('migrations')->pluck('migration')->all();
            $missing = array_values(array_diff($expected, $applied));
            $unexpected = array_values(array_diff($applied, $expected));

            return [
                'success' => $expected !== [] && $missing === [] && $unexpected === [] && count($applied) === count($expected),
                'applied_count' => count($applied),
                'missing' => $missing,
                'unexpected' => $unexpected,
            ];
        } catch (Throwable $exception) {
            return ['success' => false, 'applied_count' => 0, 'missing' => ['LEDGER_UNREADABLE']];
        }
    }

    private function schemaFingerprint(): string
    {
        $connection = $this->currentDatabaseParams();
        $pdo = $this->connectPdo($connection);
        $objects = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
        $names = array_values(array_map(static fn (array $row) => (string) $row[0], $objects));
        sort($names, SORT_STRING);
        return hash('sha256', json_encode($names, JSON_THROW_ON_ERROR));
    }

    private function currentDatabaseParams(): array
    {
        $connection = config('database.connections.mysql', []);
        return $this->normalizeDatabaseParams([
            'host' => $connection['host'] ?? '',
            'port' => $connection['port'] ?? 3306,
            'database' => $connection['database'] ?? '',
            'username' => $connection['username'] ?? '',
            'password' => $connection['password'] ?? '',
        ]);
    }

    private function normalizeDatabaseParams(array $params): array
    {
        $values = [
            'host' => trim((string) ($params['host'] ?? '127.0.0.1')),
            'port' => (int) ($params['port'] ?? 3306),
            'database' => trim((string) ($params['database'] ?? '')),
            'username' => (string) ($params['username'] ?? ''),
            'password' => (string) ($params['password'] ?? ''),
        ];

        foreach ($values as $value) {
            if (preg_match('/[\r\n\0]/', $value)) {
                throw new RuntimeException('Database parameter contains an invalid control character.');
            }
        }

        if ($values['host'] === '' || $values['database'] === '' || $values['username'] === '' || $values['port'] < 1 || $values['port'] > 65535) {
            throw new RuntimeException('Database parameters are incomplete.');
        }
        if (!preg_match('/^[A-Za-z0-9._:\[\]-]{1,255}$/', $values['host'])) {
            throw new RuntimeException('Database host contains unsupported characters.');
        }
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $values['database'])) {
            throw new RuntimeException('Database name contains unsupported characters.');
        }
        if (strlen($values['username']) > 128 || strlen($values['password']) > 1024) {
            throw new RuntimeException('Database credentials exceed the supported length.');
        }

        return $values;
    }

    protected function connectPdo(array $params): PDO
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $params['host'], $params['port'], $params['database']);
        return new PDO($dsn, $params['username'], $params['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    private function databaseFingerprint(array $params): string
    {
        return hash('sha256', json_encode([
            'host' => $params['host'],
            'port' => $params['port'],
            'database' => $params['database'],
            'username' => $params['username'],
        ], JSON_THROW_ON_ERROR));
    }

    private function writeDatabaseEnvironment(array $params): void
    {
        $privateDirectory = storage_path('app/private');
        if (!is_dir($privateDirectory)) { @mkdir($privateDirectory, 0775, true); }
        if (!is_dir($privateDirectory)) {
            throw new RuntimeException('Private installer directory cannot be created.');
        }

        $configPath = $privateDirectory . '/installer-database.php';
        $backupDirectory = $privateDirectory . '/installer-backups';
        if (!is_dir($backupDirectory)) { @mkdir($backupDirectory, 0775, true); }
        if (!is_dir($backupDirectory)) {
            throw new RuntimeException('Private installer backup directory cannot be created.');
        }

        // Preserve a prior installer config before replacing it. Credentials never enter .env or installer state.
        if (is_file($configPath)) {
            $backupPath = $backupDirectory . '/database-config-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.bak';
            if (!@copy($configPath, $backupPath)) {
                throw new RuntimeException('Existing private database configuration backup failed.');
            }
            @chmod($backupPath, 0600);
        }

        $privateConfig = [
            'default' => 'mysql',
            'mysql' => [
                'driver' => 'mysql',
                'url' => null,
                'host' => $params['host'],
                'port' => (string) $params['port'],
                'database' => $params['database'],
                'username' => $params['username'],
                'password' => $params['password'],
            ],
        ];
        $contents = "<?php\n\nreturn " . var_export($privateConfig, true) . ";\n";
        $this->writeAtomicFile($configPath, $contents, 0600);

        // A cached config would otherwise hide the newly persisted private override on the next request.
        $configCache = base_path('bootstrap/cache/config.php');
        if (is_file($configCache)) {
            $cacheBackup = $backupDirectory . '/config-cache-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.bak';
            if (!@copy($configCache, $cacheBackup)) {
                throw new RuntimeException('Existing configuration cache backup failed.');
            }
            @chmod($cacheBackup, 0600);
            if (Artisan::call('config:clear') !== 0) {
                throw new RuntimeException('CONFIG_CACHE_CLEAR_FAILED');
            }
        }

        // The APP_KEY is provisioned before authorization; never rewrite the read-only application root.
        if (!is_string(config('app.key')) || strlen((string) config('app.key')) < 32) {
            throw new RuntimeException('APP_KEY must be configured before saving database settings.');
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => array_replace(config('database.connections.mysql', []), $privateConfig['mysql']),
        ]);
    }

    private function writeAtomicFile(string $path, string $contents, int $mode = 0600): void
    {
        $directory = dirname($path);
        if (!is_dir($directory)) { @mkdir($directory, 0775, true); }
        if (!is_dir($directory)) {
            throw new RuntimeException('Target directory cannot be created.');
        }

        $temporary = $directory . '/.tmp-' . bin2hex(random_bytes(8));
        try {
            if (@file_put_contents($temporary, $contents, LOCK_EX) === false) {
                throw new RuntimeException('Temporary file write failed.');
            }
            @chmod($temporary, $mode);

            if (!@rename($temporary, $path)) {
                if (!@copy($temporary, $path)) {
                    throw new RuntimeException('File replacement failed.');
                }
                @unlink($temporary);
            }

            @chmod($path, $mode);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function safeReadState(): ?array
    {
        try {
            return $this->stateStore->read();
        } catch (Throwable $exception) {
            return null;
        }
    }
}