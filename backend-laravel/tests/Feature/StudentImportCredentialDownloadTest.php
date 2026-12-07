<?php

namespace Tests\\Feature;

use App\\Contexts\\TenantContext;
use App\\Livewire\\Admin\\StudentImport;
use App\\Livewire\\Admin\\UserManagement;
use App\\Models\\Permission;
use App\\Models\\Role;
use App\\Models\\Rombel;
use App\\Models\\Tenant;
use App\\Models\\User;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Illuminate\\Http\\UploadedFile;
use Illuminate\\Support\\Facades\\Cache;
use Illuminate\\Support\\Facades\\Crypt;
use Livewire\\Livewire;
use Tests\\TestCase;

class StudentImportCredentialDownloadTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        TenantContext::resetInstance();
        parent::tearDown();
    }

    public function test_import_persists_encrypted_credentials_and_allows_repeated_downloads(): void
    {
        config(['cache.default' => 'array']);

        $tenant = Tenant::factory()->create();
        $context = new TenantContext();
        $context->setTenantId($tenant->id);
        $this->app->instance(TenantContext::class, $context);

        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $adminRole = Role::create(['name' => 'ADMIN_MADRASAH', 'label' => 'Admin Madrasah']);
        $studentRole = Role::create(['name' => 'SISWA', 'label' => 'Siswa']);
        $permission = Permission::create(['name' => 'user.manage', 'label' => 'Manage Users']);
        $adminRole->permissions()->attach($permission->id);
        $admin->roles()->attach($adminRole->id);
        $rombel = Rombel::factory()->create(['tenant_id' => $tenant->id, 'status' => 'ACTIVE']);

        $import = Livewire::actingAs($admin)
            ->test(StudentImport::class)
            ->set('file', UploadedFile::fake()->createWithContent(
                'siswa.csv',
                "nama,nisn\\nSiswa Uji,0012345678\\n"
            ))
            ->set('selectedRombelId', (string) $rombel->id)
            ->call('import')
            ->assertRedirectContains('/admin/users?credential_batch=');

        $cacheItems = Cache::getStore()->all();
        $batchEntries = array_filter(
            $cacheItems,
            fn ($value, $key): bool => str_starts_with((string) $key, 'student-import-credentials:'),
            ARRAY_FILTER_USE_BOTH
        );
        $this->assertCount(1, $batchEntries, 'Import must persist exactly one credential batch in cache.');

        $encrypted = array_values($batchEntries)[0];
        $this->assertIsString($encrypted);
        $this->assertStringNotContainsString('Siswa Uji', $encrypted);
        $payload = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Siswa Uji', $payload['credentials'][0]['name']);
        $this->assertSame('0012345678', $payload['credentials'][0]['nisn']);
        $this->assertSame($rombel->name, $payload['credentials'][0]['rombel']);
        $this->assertSame('0012345678', $payload['credentials'][0]['username']);
        $this->assertNotEmpty($payload['credentials'][0]['password']);

        $token = substr((string) array_key_first($batchEntries), strlen('student-import-credentials:'));
        $management = Livewire::actingAs($admin)->test(UserManagement::class)
            ->set('importCredentialCacheToken', $token)
            ->assertSee('Unduh CSV (Browser)')
            ->assertSee('Salin Semua')
            ->call('downloadImportCredentialsXlsx')
            ->assertFileDownloaded('kredensial-import-siswa.xlsx')
            ->call('downloadImportCredentialsXlsx')
            ->assertFileDownloaded('kredensial-import-siswa.xlsx');

        $this->assertNotEmpty($management->instance()->importCredentials);
        $this->assertTrue(Cache::has('student-import-credentials:' . $token), 'A download must not consume the cached credential batch.');
    }
}
