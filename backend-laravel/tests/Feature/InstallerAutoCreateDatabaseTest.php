<?php

namespace Tests\Feature;

use App\Services\InstallerService;
use PDO;
use PDOException;
use Tests\TestCase;

class InstallerAutoCreateDatabaseTest extends TestCase
{
    public function test_database_name_validation_rejects_sql_identifier_injection(): void
    {
        $service = $this->installerService();
        foreach (['name with space', 'name;DROP_DATABASE', 'name-name', 'name.dot'] as $database) {
            $result = $service->testDatabaseConnection([
                'host' => '127.0.0.1', 'port' => 3306, 'database' => $database,
                'username' => 'installer', 'password' => '',
            ]);
            $this->assertFalse($result['success']);
            $this->assertStringContainsString('Nama database', $result['message']);
        }
    }

    public function test_database_creation_is_attempted_and_verified(): void
    {
        $service = $this->installerService(
            static function (array $params): void {},
            static function (array $params): PDO { return new PDO('sqlite::memory:'); }
        );
        $result = $service->testDatabaseConnection($this->validParams());
        $this->assertTrue($result['success']);
        $this->assertTrue($result['database_created']);
    }

    public function test_shared_hosting_can_use_an_existing_database_when_creation_is_denied(): void
    {
        $service = $this->installerService(
            static function (array $params): void {
                $exception = new PDOException('CREATE command denied');
                $exception->errorInfo = ['42000', 1044, 'Access denied'];
                throw $exception;
            },
            static function (array $params): PDO { return new PDO('sqlite::memory:'); }
        );
        $result = $service->testDatabaseConnection($this->validParams());

        $this->assertTrue($result['success']);
        $this->assertFalse($result['database_created']);
    }

    public function test_shared_hosting_denial_returns_cpanel_guidance_when_database_is_missing(): void
    {
        $service = $this->installerService(
            static function (array $params): void {
                $exception = new PDOException('CREATE command denied');
                $exception->errorInfo = ['42000', 1044, 'Access denied'];
                throw $exception;
            },
            static function (array $params): PDO { throw new PDOException('Unknown database'); }
        );
        $result = $service->testDatabaseConnection($this->validParams());
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('cPanel', $result['message']);
        $this->assertStringContainsString('MySQL Databases', $result['message']);
    }

    private function installerService(?callable $createDatabase = null, ?callable $connectPdo = null): InstallerService
    {
        return new class(
            app(\App\Services\InstallerStateStore::class),
            app(\App\Services\RolePermissionBootstrapper::class),
            app(\App\Services\TenantAcademicBootstrapper::class),
            $createDatabase, $connectPdo
        ) extends InstallerService {
            public function __construct($state, $roles, $academic, private mixed $createCallback, private mixed $connectCallback)
            { parent::__construct($state, $roles, $academic); }
            protected function createDatabase(array $params): void
            { if ($this->createCallback) { ($this->createCallback)($params); } else { throw new \\RuntimeException('Should not reach network in validation test'); } }
            protected function connectPdo(array $params): PDO
            { if ($this->connectCallback) { return ($this->connectCallback)($params); } throw new \\RuntimeException('Unexpected target connection'); }
            public function inspectDatabase(array $params): array
            { return ['success'=>true,'is_empty'=>true,'objects'=>[],'version'=>'8.0.36','engine'=>'innodb','fingerprint'=>'test-fingerprint']; }
        };
    }

    private function validParams(): array
    { return ['host'=>'127.0.0.1','port'=>3306,'database'=>'niskala_cbt','username'=>'installer','password'=>'']; }
}
