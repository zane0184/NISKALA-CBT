<?php

declare(strict_types=1);

/**
 * Creates and verifies a local backup for one standalone NISKALA-CBT install.
 * No remote storage, publisher dependency, schema mutation, or restore is performed.
 */
final class LocalBackupManager
{
    private const BACKUP_FILES = ['database.sql', 'env.enc', 'storage.tar.gz'];

    public function create(string $webroot, string $backupRoot, string $keyFile): string
    {
        if (is_link($backupRoot)) {
            throw new RuntimeException('Backup root must not be a symbolic link.');
        }
        $webroot = realpath($webroot) ?: throw new RuntimeException('Webroot is missing.');
        $backupRoot = realpath($backupRoot) ?: throw new RuntimeException('Backup root must already exist.');
        $keyFile = realpath($keyFile) ?: throw new RuntimeException('External encryption key is missing.');

        if (!is_dir($webroot) || !is_dir($backupRoot) || is_link($backupRoot)) {
            throw new RuntimeException('Webroot and backup root must be real directories.');
        }
        $envFile = $webroot.'/.env';
        $storageInput = $webroot.'/storage';
        if (is_link($storageInput)) {
            throw new RuntimeException('Installation storage directory must not be a symbolic link.');
        }
        $storage = realpath($storageInput) ?: '';
        if (!is_file($envFile) || !is_readable($envFile) || $storage === '' || !is_dir($storage)) {
            throw new RuntimeException('Installation requires a readable .env and storage directory.');
        }
        if (!is_file($keyFile) || !is_readable($keyFile) || ((fileperms($keyFile) ?: 0) & 0077) !== 0) {
            throw new RuntimeException('External encryption key must be readable and have no group/other permissions.');
        }
        if ($this->isWithin($backupRoot, $webroot)) {
            throw new RuntimeException('Backup root must be outside the installation webroot.');
        }
        if ($this->isWithin($keyFile, $backupRoot) || $this->isWithin($keyFile, $webroot)) {
            throw new RuntimeException('Encryption key must remain outside the backup directory and installation webroot.');
        }

        $env = $this->readEnv($envFile);
        foreach (['DB_DATABASE', 'DB_USERNAME'] as $required) {
            if (!isset($env[$required]) || $env[$required] === '') {
                throw new RuntimeException(".env is missing required {$required}.");
            }
        }
        $dbName = $env['DB_DATABASE'];
        if (str_contains($dbName, "\0") || str_contains($dbName, "\n")) {
            throw new RuntimeException('Database name contains invalid characters.');
        }

        $backupId = gmdate('Ymd\THis\Z').'-'.bin2hex(random_bytes(4));
        $stage = $backupRoot.'/.'.$backupId.'.partial';
        $final = $backupRoot.'/'.$backupId;
        if (!mkdir($stage, 0700)) {
            throw new RuntimeException('Unable to create private backup staging directory.');
        }
        chmod($stage, 0700);
        $mysqlConfig = tempnam(sys_get_temp_dir(), 'niskala-mysql-');
        $envCheck = tempnam(sys_get_temp_dir(), 'niskala-env-check-');
        if ($mysqlConfig === false || $envCheck === false) {
            $this->removeTree($stage);
            throw new RuntimeException('Unable to allocate private temporary files.');
        }

        $lockHandle = null;
        try {
            $lockHandle = $this->acquireInstallationLock($webroot, $backupRoot);
            $config = "[client]\n";
            $config .= 'host="'.$this->mysqlOption($env['DB_HOST'] ?? '127.0.0.1')."\"\n";
            $config .= 'port="'.$this->mysqlOption($env['DB_PORT'] ?? '3306')."\"\n";
            $config .= 'user="'.$this->mysqlOption($env['DB_USERNAME'])."\"\n";
            $config .= 'password="'.$this->mysqlOption($env['DB_PASSWORD'] ?? '')."\"\n";
            if (!empty($env['DB_SOCKET'])) {
                $config .= 'socket="'.$this->mysqlOption($env['DB_SOCKET'])."\"\n";
            }
            file_put_contents($mysqlConfig, $config, LOCK_EX);
            chmod($mysqlConfig, 0600);

            $this->run([
                'mysqldump',
                '--defaults-extra-file='.$mysqlConfig,
                '--single-transaction',
                '--quick',
                '--routines',
                '--triggers',
                '--events',
                '--hex-blob',
                '--set-gtid-purged=OFF',
                '--databases',
                $dbName,
            ], $stage.'/database.sql');
            chmod($stage.'/database.sql', 0600);
            if (!is_file($stage.'/database.sql') || filesize($stage.'/database.sql') === 0) {
                throw new RuntimeException('MySQL dump is empty or unreadable.');
            }

            $this->run([
                'openssl', 'enc', '-aes-256-cbc', '-pbkdf2', '-iter', '600000', '-salt',
                '-in', $envFile, '-out', $stage.'/env.enc', '-pass', 'file:'.$keyFile,
            ]);
            chmod($stage.'/env.enc', 0600);
            $this->run([
                'openssl', 'enc', '-d', '-aes-256-cbc', '-pbkdf2', '-iter', '600000', '-in',
                $stage.'/env.enc', '-out', $envCheck, '-pass', 'file:'.$keyFile,
            ]);
            if (!hash_equals(hash_file('sha256', $envFile), hash_file('sha256', $envCheck))) {
                throw new RuntimeException('Encrypted .env round-trip verification failed.');
            }

            $this->run(['tar', '-czf', $stage.'/storage.tar.gz', '-C', dirname($storage), basename($storage)]);
            chmod($stage.'/storage.tar.gz', 0600);
            $this->run(['gzip', '-t', $stage.'/storage.tar.gz']);
            $this->run(['tar', '-tzf', $stage.'/storage.tar.gz']);

            $files = [];
            foreach (self::BACKUP_FILES as $name) {
                $path = $stage.'/'.$name;
                if (!is_file($path) || !is_readable($path)) {
                    throw new RuntimeException("Backup component is missing or unreadable: {$name}");
                }
                $files[$name] = [
                    'sha256' => hash_file('sha256', $path),
                    'size_bytes' => filesize($path),
                ];
            }
            $sumLines = [];
            foreach ($files as $name => $metadata) {
                $sumLines[] = $metadata['sha256'].'  '.$name;
            }
            file_put_contents($stage.'/SHA256SUMS.txt', implode("\n", $sumLines)."\n", LOCK_EX);
            chmod($stage.'/SHA256SUMS.txt', 0600);
            $manifest = [
                'schema_version' => 1,
                'backup_id' => $backupId,
                'created_at_utc' => gmdate('c'),
                'backup_scope' => 'single_standalone_installation',
                'database_dump' => 'database.sql',
                'environment_encryption' => 'AES-256-CBC + PBKDF2-HMAC-SHA256 (600000 iterations); key external',
                'storage_archive' => 'storage.tar.gz',
                'files' => $files,
            ];
            file_put_contents($stage.'/backup-manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n", LOCK_EX);
            chmod($stage.'/backup-manifest.json', 0600);

            $this->verifyDirectory($stage, $keyFile, $envFile);
            if (!rename($stage, $final)) {
                throw new RuntimeException('Unable to atomically publish verified backup directory.');
            }
            chmod($final, 0700);
            $this->verifyDirectory($final, $keyFile, $envFile);

            return $final;
        } catch (Throwable $exception) {
            $this->removeTree($stage);
            throw $exception;
        } finally {
            @unlink($mysqlConfig);
            @unlink($envCheck);
            if (is_resource($lockHandle)) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
    }

    public function verifyDirectory(string $directory, string $keyFile, ?string $originalEnvFile = null): void
    {
        $directory = realpath($directory) ?: throw new RuntimeException('Backup directory is missing.');
        $keyFile = realpath($keyFile) ?: throw new RuntimeException('External encryption key is missing.');
        if (!is_dir($directory) || ((fileperms($directory) ?: 0) & 0777) !== 0700) {
            throw new RuntimeException('Backup directory must have mode 0700.');
        }
        if ($this->isWithin($keyFile, $directory) || !is_file($keyFile)
            || ((fileperms($keyFile) ?: 0) & 0077) !== 0) {
            throw new RuntimeException('Encryption key must be a private file outside the backup directory.');
        }

        $manifestPath = $directory.'/backup-manifest.json';
        $sumsPath = $directory.'/SHA256SUMS.txt';
        foreach ([$manifestPath, $sumsPath] as $metadataPath) {
            if (!is_file($metadataPath) || !is_readable($metadataPath)
                || ((fileperms($metadataPath) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException('Backup manifest and checksum file must be readable mode-0600 files.');
            }
        }
        $manifest = json_decode((string) @file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['schema_version'] ?? null) !== 1
            || ($manifest['backup_scope'] ?? null) !== 'single_standalone_installation'
            || !is_array($manifest['files'] ?? null)) {
            throw new RuntimeException('Backup manifest is invalid.');
        }
        $expectedNames = self::BACKUP_FILES;
        $declared = array_keys($manifest['files']);
        sort($expectedNames);
        sort($declared);
        if ($declared !== $expectedNames) {
            throw new RuntimeException('Backup manifest must describe exactly the three backup components.');
        }

        $sumMap = [];
        foreach (preg_split('/\r?\n/', trim((string) @file_get_contents($sumsPath))) ?: [] as $line) {
            if (!preg_match('/^([a-f0-9]{64})  ([A-Za-z0-9._-]+)$/i', $line, $matches)
                || isset($sumMap[$matches[2]])) {
                throw new RuntimeException('SHA256SUMS.txt contains an invalid or duplicate entry.');
            }
            $sumMap[$matches[2]] = strtolower($matches[1]);
        }
        foreach (self::BACKUP_FILES as $name) {
            $path = $directory.'/'.$name;
            $metadata = $manifest['files'][$name] ?? null;
            if (!is_array($metadata) || !is_file($path) || !is_readable($path)
                || ((fileperms($path) ?: 0) & 0777) !== 0600) {
                throw new RuntimeException("Backup component missing, unreadable, or mode is not 0600: {$name}");
            }
            $digest = hash_file('sha256', $path);
            if (!hash_equals((string) ($metadata['sha256'] ?? ''), $digest)
                || !hash_equals((string) ($sumMap[$name] ?? ''), $digest)
                || (int) ($metadata['size_bytes'] ?? -1) !== filesize($path)) {
                throw new RuntimeException("Backup checksum or size mismatch: {$name}");
            }
        }
        if (count($sumMap) !== count(self::BACKUP_FILES)) {
            throw new RuntimeException('SHA256SUMS.txt must contain exactly three components.');
        }

        $this->run(['gzip', '-t', $directory.'/storage.tar.gz']);
        $this->run(['tar', '-tzf', $directory.'/storage.tar.gz']);
        $temporary = tempnam(sys_get_temp_dir(), 'niskala-env-verify-');
        if ($temporary === false) {
            throw new RuntimeException('Unable to allocate environment verification file.');
        }
        try {
            $this->run([
                'openssl', 'enc', '-d', '-aes-256-cbc', '-pbkdf2', '-iter', '600000', '-in',
                $directory.'/env.enc', '-out', $temporary, '-pass', 'file:'.$keyFile,
            ]);
            if ($originalEnvFile !== null && !hash_equals(hash_file('sha256', $originalEnvFile), hash_file('sha256', $temporary))) {
                throw new RuntimeException('Decrypted .env does not match the source installation file.');
            }
        } finally {
            @unlink($temporary);
        }
        if (filesize($directory.'/database.sql') === 0 || file_get_contents($directory.'/database.sql', false, null, 0, 256) === false) {
            throw new RuntimeException('Database dump is not readable.');
        }
    }

    /** @return array<string,string> */
    private function readEnv(string $path): array
    {
        $values = [];
        $connectionKeys = ['DB_DATABASE', 'DB_HOST', 'DB_PORT', 'DB_SOCKET', 'DB_USERNAME', 'DB_PASSWORD'];
        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (!preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/', $line, $matches)) {
                continue;
            }
            $key = $matches[1];
            $rawValue = trim($matches[2]);

            // Strip comments outside quotes before validating DB values.
            $valueWithoutComment = '';
            $quote = null;
            $length = strlen($rawValue);
            for ($i = 0; $i < $length; $i++) {
                $char = $rawValue[$i];
                $slashes = 0;
                for ($j = $i - 1; $j >= 0 && $rawValue[$j] === '\\'; $j--) {
                    $slashes++;
                }
                $escaped = ($slashes % 2) === 1;
                if ($quote === null && $char === '#' && !$escaped) {
                    break;
                }
                if (($char === '"' || $char === "'") && !$escaped) {
                    if ($quote === null) {
                        $quote = $char;
                    } elseif ($quote === $char) {
                        $quote = null;
                    }
                }
                $valueWithoutComment .= $char;
            }
            if ($quote !== null && in_array($key, $connectionKeys, true)) {
                throw new RuntimeException(".env contains unbalanced quotes for {$key}.");
            }
            $rawValue = trim($valueWithoutComment);

            if (in_array($key, $connectionKeys, true)) {
                $quoted = str_starts_with($rawValue, '"') || str_starts_with($rawValue, "'");
                if ($quoted) {
                    $delimiter = $rawValue[0];
                    if (strlen($rawValue) < 2 || !str_ends_with($rawValue, $delimiter)) {
                        throw new RuntimeException(".env contains unbalanced quotes for {$key}.");
                    }
                    for ($i = 1, $last = strlen($rawValue) - 1; $i < $last; $i++) {
                        if ($rawValue[$i] === '"' || $rawValue[$i] === "'") {
                            $slashes = 0;
                            for ($j = $i - 1; $j >= 0 && $rawValue[$j] === '\\'; $j--) {
                                $slashes++;
                            }
                            if (($slashes % 2) === 0) {
                                throw new RuntimeException(".env contains invalid internal quotes for {$key}.");
                            }
                        }
                    }
                } elseif (str_contains($rawValue, '"') || str_contains($rawValue, "'")) {
                    throw new RuntimeException(".env contains invalid quotes for {$key}.");
                }

                // Odd backslash count escapes a dollar; even count does not.
                $dollar = chr(36);
                $valueLength = strlen($rawValue);
                for ($i = 0; $i < $valueLength; $i++) {
                    if ($rawValue[$i] !== $dollar) {
                        continue;
                    }
                    $slashes = 0;
                    for ($j = $i - 1; $j >= 0 && $rawValue[$j] === '\\'; $j--) {
                        $slashes++;
                    }
                    $next = substr($rawValue, $i);
                    if (($slashes % 2) === 0
                        && preg_match('/^'.preg_quote($dollar, '/').'(?:\{[^}]*\}|[A-Za-z_][A-Za-z0-9_]*)/', $next)) {
                        throw new RuntimeException(".env interpolation is not supported for {$key}.");
                    }
                }
            }

            $value = $rawValue;
            if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"'))
                || ($value[0] === "'" && str_ends_with($value, "'")))) {
                $value = substr($value, 1, -1);
            }
            $values[$key] = stripcslashes($value);
        }
        return $values;
    }

    private function mysqlOption(string $value): string
    {
        if (str_contains($value, "\0") || str_contains($value, "\n") || str_contains($value, "\r")) {
            throw new RuntimeException('MySQL connection option contains a line break.');
        }
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }

    private function isWithin(string $path, string $directory): bool
    {
        $directory = rtrim($directory, DIRECTORY_SEPARATOR);
        return $path === $directory
            || str_starts_with($path, $directory.DIRECTORY_SEPARATOR);
    }

    /** @return resource */
    private function acquireInstallationLock(string $webroot, string $backupRoot)
    {
        $lockDirectory = $backupRoot.'/.niskala-locks';
        // Reject a pre-existing symlink before any directory check can follow it.
        if (is_link($lockDirectory)) {
            throw new RuntimeException('Backup lock directory must not be a symbolic link.');
        }
        if (!file_exists($lockDirectory) && !mkdir($lockDirectory, 0700) && !is_dir($lockDirectory)) {
            throw new RuntimeException('Unable to create private backup lock directory.');
        }
        if (is_link($lockDirectory) || !is_dir($lockDirectory)) {
            throw new RuntimeException('Backup lock directory must be a real directory.');
        }
        chmod($lockDirectory, 0700);
        $lockPath = $lockDirectory.'/'.hash('sha256', $webroot).'.lock';
        // fopen('c') follows symlinks, so fail closed before opening the lock file.
        if (is_link($lockPath)) {
            throw new RuntimeException('Installation backup lock must not be a symbolic link.');
        }
        $handle = fopen($lockPath, 'c');
        if ($handle === false) {
            throw new RuntimeException('Unable to open installation backup lock.');
        }
        chmod($lockPath, 0600);
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('A backup is already running for this installation.');
        }
        return $handle;
    }

    /** @param list<string> $command */
    private function run(array $command, ?string $stdoutFile = null): void
    {
        $stderrFile = tempnam(sys_get_temp_dir(), 'niskala-process-stderr-');
        if ($stderrFile === false) {
            throw new RuntimeException('Unable to allocate private process diagnostics file.');
        }
        chmod($stderrFile, 0600);

        $process = null;
        $startedAt = hrtime(true);
        $exitCode = null;
        $timedOut = false;

        try {
            $process = proc_open($command, [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $stdoutFile ?? '/dev/null', 'w'],
                2 => ['file', $stderrFile, 'a'],
            ], $pipes);

            if (!is_resource($process)) {
                throw new RuntimeException('Unable to start required backup utility: '.basename($command[0]));
            }

            while (true) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }

                if ((hrtime(true) - $startedAt) / 1_000_000_000 >= 1800) {
                    $timedOut = true;
                    proc_terminate($process);
                    $graceDeadline = hrtime(true) + 2_000_000_000;
                    do {
                        usleep(100_000);
                        $status = proc_get_status($process);
                    } while ($status['running'] && hrtime(true) < $graceDeadline);

                    if ($status['running']) {
                        proc_terminate($process, 9);
                        $status = proc_get_status($process);
                    }
                    if (!$status['running']) {
                        $exitCode = $status['exitcode'];
                    }
                    break;
                }

                usleep(100_000);
            }

            $closeCode = proc_close($process);
            $process = null;
            if ($exitCode === null || $exitCode < 0) {
                $exitCode = $closeCode;
            }

            $error = trim((string) file_get_contents($stderrFile));
            $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
            if ($timedOut) {
                throw new RuntimeException(sprintf(
                    'Backup utility timed out after %.1f seconds (%s): %s',
                    $elapsed,
                    basename($command[0]),
                    $error
                ));
            }
            if ($exitCode !== 0) {
                throw new RuntimeException('Backup utility failed ('.basename($command[0]).'): '.$error);
            }
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
            @unlink($stderrFile);
        }
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        foreach (new DirectoryIterator($directory) as $item) {
            if ($item->isDot()) {
                continue;
            }
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }
}
) {
                        continue;
                    }
                    $slashes = 0;
                    for ($j = $i - 1; $j >= 0 && $rawValue[$j] === '\\\\'; $j--) {
                        $slashes++;
                    }
                    $next = substr($rawValue, $i);
                    if (($slashes % 2) === 0
                        && preg_match('/^\\$(?:\\{[^}]*\\}|[A-Za-z_][A-Za-z0-9_]*)/', $next)) {
                        throw new RuntimeException(".env interpolation is not supported for {$key}.");
                    }
                }
            }

            $value = $rawValue;
            if (strlen($value) >= 2 && (($value[0] === '"' && str_ends_with($value, '"'))
                || ($value[0] === "'" && str_ends_with($value, "'")))) {
                $value = substr($value, 1, -1);
            }
            $values[$key] = stripcslashes($value);
        }
        return $values;
    }

    private function mysqlOption(string $value): string
    {
        if (str_contains($value, "\0") || str_contains($value, "\n") || str_contains($value, "\r")) {
            throw new RuntimeException('MySQL connection option contains a line break.');
        }
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }

    private function isWithin(string $path, string $directory): bool
    {
        $directory = rtrim($directory, DIRECTORY_SEPARATOR);
        return $path === $directory
            || str_starts_with($path, $directory.DIRECTORY_SEPARATOR);
    }

    /** @return resource */
    private function acquireInstallationLock(string $webroot, string $backupRoot)
    {
        $lockDirectory = $backupRoot.'/.niskala-locks';
        if (!is_dir($lockDirectory) && !mkdir($lockDirectory, 0700) && !is_dir($lockDirectory)) {
            throw new RuntimeException('Unable to create private backup lock directory.');
        }
        if (is_link($lockDirectory) || !is_dir($lockDirectory)) {
            throw new RuntimeException('Backup lock directory must be a real directory.');
        }
        chmod($lockDirectory, 0700);
        $lockPath = $lockDirectory.'/'.hash('sha256', $webroot).'.lock';
        $handle = fopen($lockPath, 'c');
        if ($handle === false) {
            throw new RuntimeException('Unable to open installation backup lock.');
        }
        chmod($lockPath, 0600);
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new RuntimeException('A backup is already running for this installation.');
        }
        return $handle;
    }

    /** @param list<string> $command */
    private function run(array $command, ?string $stdoutFile = null): void
    {
        $stderrFile = tempnam(sys_get_temp_dir(), 'niskala-process-stderr-');
        if ($stderrFile === false) {
            throw new RuntimeException('Unable to allocate private process diagnostics file.');
        }
        chmod($stderrFile, 0600);

        $process = null;
        $startedAt = hrtime(true);
        $exitCode = null;
        $timedOut = false;

        try {
            $process = proc_open($command, [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $stdoutFile ?? '/dev/null', 'w'],
                2 => ['file', $stderrFile, 'a'],
            ], $pipes);

            if (!is_resource($process)) {
                throw new RuntimeException('Unable to start required backup utility: '.basename($command[0]));
            }

            while (true) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }

                if ((hrtime(true) - $startedAt) / 1_000_000_000 >= 1800) {
                    $timedOut = true;
                    proc_terminate($process);
                    $graceDeadline = hrtime(true) + 2_000_000_000;
                    do {
                        usleep(100_000);
                        $status = proc_get_status($process);
                    } while ($status['running'] && hrtime(true) < $graceDeadline);

                    if ($status['running']) {
                        proc_terminate($process, 9);
                        $status = proc_get_status($process);
                    }
                    if (!$status['running']) {
                        $exitCode = $status['exitcode'];
                    }
                    break;
                }

                usleep(100_000);
            }

            $closeCode = proc_close($process);
            $process = null;
            if ($exitCode === null || $exitCode < 0) {
                $exitCode = $closeCode;
            }

            $error = trim((string) file_get_contents($stderrFile));
            $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
            if ($timedOut) {
                throw new RuntimeException(sprintf(
                    'Backup utility timed out after %.1f seconds (%s): %s',
                    $elapsed,
                    basename($command[0]),
                    $error
                ));
            }
            if ($exitCode !== 0) {
                throw new RuntimeException('Backup utility failed ('.basename($command[0]).'): '.$error);
            }
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
            @unlink($stderrFile);
        }
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }
        foreach (new DirectoryIterator($directory) as $item) {
            if ($item->isDot()) {
                continue;
            }
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                $this->removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($directory);
    }
}
