<?php

declare(strict_types=1);

namespace Tests\Unit;

use LocalBackupManager;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../scripts/lib/LocalBackupManager.php';

final class LocalBackupManagerTest extends TestCase
{
    private string $root;
    private string $backup;
    private string $key;
    private string $env;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/niskala-backup-test-'.bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
        $this->backup = $this->root.'/backup';
        mkdir($this->backup, 0700);
        $this->key = $this->root.'/external.key';
        file_put_contents($this->key, 'test-only-external-key');
        chmod($this->key, 0600);
        $this->env = $this->root.'/source.env';
        file_put_contents($this->env, "APP_ENV=testing\nDB_DATABASE=cbt_test\n");
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_verifies_complete_private_backup_and_env_decryption(): void
    {
        $directory = $this->makeFixture();

        (new LocalBackupManager())->verifyDirectory($directory, $this->key, $this->env);

        self::assertSame(0700, fileperms($directory) & 0777);
        foreach (['database.sql', 'env.enc', 'storage.tar.gz', 'SHA256SUMS.txt', 'backup-manifest.json'] as $file) {
            self::assertSame(0600, fileperms($directory.'/'.$file) & 0777);
        }
    }

    public function test_rejects_component_checksum_mismatch(): void
    {
        $directory = $this->makeFixture();
        file_put_contents($directory.'/database.sql', 'tampered', FILE_APPEND);

        $this->expectException(RuntimeException::class);
        (new LocalBackupManager())->verifyDirectory($directory, $this->key, $this->env);
    }

    public function test_rejects_backup_directory_with_permissive_mode(): void
    {
        $directory = $this->makeFixture();
        chmod($directory, 0750);

        $this->expectException(RuntimeException::class);
        (new LocalBackupManager())->verifyDirectory($directory, $this->key, $this->env);
    }

    public function test_rejects_backup_root_equal_to_webroot(): void
    {
        $webroot = $this->root.'/webroot';
        mkdir($webroot, 0700);
        file_put_contents($webroot.'/.env', "DB_DATABASE=cbt_test\nDB_USERNAME=test\n");
        mkdir($webroot.'/storage', 0700);

        $this->expectException(RuntimeException::class);
        (new LocalBackupManager())->create($webroot, $webroot, $this->key);
    }

    public function test_rejects_backup_root_symlink_before_realpath(): void
    {
        $webroot = $this->root.'/webroot';
        mkdir($webroot, 0700);
        $target = $this->root.'/backup-target';
        mkdir($target, 0700);
        $link = $this->root.'/backup-link';
        if (!symlink($target, $link)) {
            self::markTestSkipped('Symlinks are not available in this environment.');
        }

        $this->expectException(RuntimeException::class);
        (new LocalBackupManager())->create($webroot, $link, $this->key);
    }

    public function test_rejects_storage_symlink(): void
    {
        $webroot = $this->root.'/webroot';
        mkdir($webroot, 0700);
        file_put_contents($webroot.'/.env', "DB_DATABASE=cbt_test\nDB_USERNAME=test\n");
        $storageTarget = $this->root.'/storage-target';
        mkdir($storageTarget, 0700);
        if (!symlink($storageTarget, $webroot.'/storage')) {
            self::markTestSkipped('Symlinks are not available in this environment.');
        }

        $this->expectException(RuntimeException::class);
        (new LocalBackupManager())->create($webroot, $this->backup, $this->key);
    }

    public function test_installation_lock_is_exclusive_and_non_blocking(): void
    {
        $manager = new LocalBackupManager();
        $method = new \ReflectionMethod($manager, 'acquireInstallationLock');
        $first = $method->invoke($manager, $this->root, $this->backup);
        try {
            $this->expectException(RuntimeException::class);
            $method->invoke($manager, $this->root, $this->backup);
        } finally {
            flock($first, LOCK_UN);
            fclose($first);
        }
    }

    public function test_rejects_database_env_interpolation_and_unbalanced_quotes(): void
    {
        $manager = new LocalBackupManager();
        $method = new \ReflectionMethod($manager, 'readEnv');
        foreach ([
            "DB_DATABASE=\${DB_NAME}\n",
            "DB_USERNAME=\$DB_USER\n",
            "DB_PASSWORD=\"unterminated\n",
        ] as $invalidEnv) {
            file_put_contents($this->env, $invalidEnv);
            try {
                $method->invoke($manager, $this->env);
                self::fail('Unsafe database environment value was accepted.');
            } catch (\Throwable $exception) {
                self::assertInstanceOf(RuntimeException::class, $exception);
            }
        }
    }

    private function makeFixture(): string
    {
        $directory = $this->backup.'/fixture';
        mkdir($directory, 0700);
        file_put_contents($directory.'/database.sql', "-- MySQL dump fixture\nCREATE DATABASE cbt_test;\n");
        chmod($directory.'/database.sql', 0600);
        $this->runCommand([
            'openssl', 'enc', '-aes-256-cbc', '-pbkdf2', '-iter', '600000', '-salt',
            '-in', $this->env, '-out', $directory.'/env.enc', '-pass', 'file:'.$this->key,
        ]);
        chmod($directory.'/env.enc', 0600);

        fwrite(STDERR, "[LocalBackupManagerTest] fixture: create storage archive\\n");
        $storage = $this->root.'/storage';
        mkdir($storage, 0700);
        file_put_contents($storage.'/fixture.txt', 'storage fixture');
        $this->runCommand(['tar', '-czf', $directory.'/storage.tar.gz', '-C', $this->root, 'storage']);
        chmod($directory.'/storage.tar.gz', 0600);

        $files = [];
        $sumLines = [];
        foreach (['database.sql', 'env.enc', 'storage.tar.gz'] as $name) {
            $files[$name] = [
                'sha256' => hash_file('sha256', $directory.'/'.$name),
                'size_bytes' => filesize($directory.'/'.$name),
            ];
            $sumLines[] = $files[$name]['sha256'].'  '.$name;
        }
        file_put_contents($directory.'/SHA256SUMS.txt', implode("\n", $sumLines)."\n");
        chmod($directory.'/SHA256SUMS.txt', 0600);
        $manifest = [
            'schema_version' => 1,
            'backup_id' => 'fixture',
            'created_at_utc' => gmdate('c'),
            'backup_scope' => 'single_standalone_installation',
            'database_dump' => 'database.sql',
            'environment_encryption' => 'AES-256-CBC + PBKDF2-HMAC-SHA256 (600000 iterations); key external',
            'storage_archive' => 'storage.tar.gz',
            'files' => $files,
        ];
        file_put_contents($directory.'/backup-manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        chmod($directory.'/backup-manifest.json', 0600);

        return $directory;
    }

    /** @param list<string> $command */
    private function runCommand(array $command, int $timeoutSeconds = 60): void
    {
        $stderrFile = tempnam(sys_get_temp_dir(), 'niskala-test-stderr-');
        self::assertNotFalse($stderrFile);
        chmod($stderrFile, 0600);

        $process = null;
        $startedAt = hrtime(true);
        $exitCode = null;
        $timedOut = false;

        try {
            $process = proc_open($command, [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', '/dev/null', 'w'],
                2 => ['file', $stderrFile, 'a'],
            ], $pipes);
            self::assertIsResource($process);

            while (true) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'];
                    break;
                }

                if ((hrtime(true) - $startedAt) / 1_000_000_000 >= $timeoutSeconds) {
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
            self::assertFalse(
                $timedOut,
                sprintf('Command timed out after %.1f seconds (%s): %s', $elapsed, basename($command[0]), $error)
            );
            self::assertSame(0, $exitCode, basename($command[0]).': '.$error);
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
        if (!is_dir($directory)) {
            return;
        }
        foreach (new \DirectoryIterator($directory) as $item) {
            if ($item->isDot()) {
                continue;
            }
            $path = $item->getPathname();
            if ($item->isDir() && !$item->isLink()) {
                $this->removeTree($path);
            } else {
                unlink($path);
            }
        }
        rmdir($directory);
    }
}
