<?php

namespace App\Livewire\Admin;

use App\Models\SchoolProfile;
use App\Models\Tenant;
use App\Services\AuditService;
use App\Services\LocalInstallationLock;
use App\Services\SchoolProfileResolver;
use App\Services\TenantBrandingService;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithFileUploads;
use RuntimeException;
use Throwable;

class TenantBrandingAssetsManagement extends Component
{
    use WithFileUploads;

    public $appLogoUpload = null;
    public $documentLogoUpload = null;
    public $faviconUpload = null;

    public function mount(): void
    {
        $this->authorizeBrandingManagement();
    }

    public function save(): void
    {
        $this->authorizeBrandingManagement();
        $this->validate([
            'appLogoUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'documentLogoUpload' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'faviconUpload' => ['nullable', 'image', 'mimes:png,webp', 'max:512'],
        ], [
            'appLogoUpload.max' => 'Logo aplikasi maksimal 2 MB.',
            'documentLogoUpload.max' => 'Logo dokumen maksimal 2 MB.',
            'faviconUpload.max' => 'Favicon maksimal 512 KB.',
        ]);

        // Resolve the local licensing identity in a short transaction before
        // staging files. The identity is re-locked and compared in the write transaction.
        $identity = DB::transaction(fn () => app(LocalInstallationLock::class)->lockIdentity());
        $tenantId = (string) $identity->tenant_id;
        $this->assertAdminBoundToLocalInstallation($tenantId);
        $expectedInstallationId = (string) $identity->installation_id;
        $branding = app(TenantBrandingService::class);
        $newPaths = [];
        $oldPaths = [];

        try {
            if ($this->appLogoUpload) {
                $newPaths['logo_path'] = $branding->storeUpload($this->appLogoUpload, $tenantId, 'app-logo');
            }
            if ($this->documentLogoUpload) {
                $newPaths['document_logo_path'] = $branding->storeUpload($this->documentLogoUpload, $tenantId, 'document-logo');
            }
            if ($this->faviconUpload) {
                $newPaths['favicon_path'] = $branding->storeUpload($this->faviconUpload, $tenantId, 'favicon');
            }

            if ($newPaths === []) {
                $this->addError('uploads', 'Pilih setidaknya satu file branding sebelum menyimpan.');
                return;
            }

            DB::transaction(function () use ($tenantId, $expectedInstallationId, $newPaths, &$oldPaths): void {
                // All local profile/branding writers lock the identity first.
                $identity = app(LocalInstallationLock::class)->lockIdentity();
                if (
                    (string) $identity->tenant_id !== $tenantId
                    || (string) $identity->installation_id !== $expectedInstallationId
                ) {
                    throw new RuntimeException('Identitas instalasi berubah selama proses upload; perubahan dibatalkan.');
                }
                $this->assertAdminBoundToLocalInstallation($tenantId);
                $tenant = Tenant::query()->withoutGlobalScopes()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
                abort_unless($tenant->id !== Tenant::SYSTEM_TENANT_ID, 403);
                $profile = $this->lockLocalSchoolProfile($tenant);

                foreach ($newPaths as $column => $path) {
                    $legacyPath = $tenant->getAttribute($column);
                    if ($profile && $profile->getAttribute($column) !== $legacyPath) {
                        throw new RuntimeException('Tenant dan SchoolProfile memiliki referensi branding berbeda; upload dihentikan untuk rekonsiliasi.');
                    }

                    $oldPaths[$column] = $legacyPath;
                    $tenant->setAttribute($column, $path);
                    if ($profile) {
                        $profile->setAttribute($column, $path);
                    }
                }

                $tenant->save();
                if ($profile) {
                    $profile->save();
                }

                app(AuditService::class)->log(
                    'TENANT_BRANDING_ASSETS_UPDATED',
                    'Tenant',
                    $tenant->id,
                    null,
                    ['changed_fields' => array_keys($newPaths)]
                );
            }, 3);
        } catch (Throwable $exception) {
            foreach ($newPaths as $path) {
                try {
                    $branding->deleteManaged($path, $tenantId);
                } catch (Throwable $cleanupException) {
                    // Preserve the original transaction/upload failure. A cleanup
                    // failure is reported for follow-up; it must not mask the cause.
                    report($cleanupException);
                }
            }
            throw $exception;
        }

        foreach ($oldPaths as $oldPath) {
            $branding->deleteManaged($oldPath, $tenantId);
        }

        $this->reset('appLogoUpload', 'documentLogoUpload', 'faviconUpload');
        session()->flash('message', 'File branding berhasil diperbarui.');
        $this->dispatch('notify', ['type' => 'success', 'message' => 'File branding berhasil diperbarui.']);
    }

    public function removeAppLogo(): void
    {
        $this->removeAsset('logo_path', 'TENANT_APP_LOGO_REMOVED');
    }

    public function removeDocumentLogo(): void
    {
        $this->removeAsset('document_logo_path', 'TENANT_DOCUMENT_LOGO_REMOVED');
    }

    public function removeFavicon(): void
    {
        $this->removeAsset('favicon_path', 'TENANT_FAVICON_REMOVED');
    }

    private function removeAsset(string $column, string $event): void
    {
        $this->authorizeBrandingManagement();
        $identity = DB::transaction(fn () => app(LocalInstallationLock::class)->lockIdentity());
        $tenantId = (string) $identity->tenant_id;
        $expectedInstallationId = (string) $identity->installation_id;
        $this->assertAdminBoundToLocalInstallation($tenantId);

        $oldPath = DB::transaction(function () use ($tenantId, $expectedInstallationId, $column, $event): ?string {
            $identity = app(LocalInstallationLock::class)->lockIdentity();
            if (
                (string) $identity->tenant_id !== $tenantId
                || (string) $identity->installation_id !== $expectedInstallationId
            ) {
                throw new RuntimeException('Identitas instalasi berubah selama proses penghapusan; perubahan dibatalkan.');
            }
            $this->assertAdminBoundToLocalInstallation($tenantId);
            $tenant = Tenant::query()->withoutGlobalScopes()->whereKey($tenantId)->lockForUpdate()->firstOrFail();
            abort_unless($tenant->id !== Tenant::SYSTEM_TENANT_ID, 403);
            $profile = $this->lockLocalSchoolProfile($tenant);

            $oldPath = $tenant->getAttribute($column);
            if ($profile && $profile->getAttribute($column) !== $oldPath) {
                throw new RuntimeException('Tenant dan SchoolProfile memiliki referensi branding berbeda; penghapusan dihentikan untuk rekonsiliasi.');
            }
            if (!$oldPath) {
                return null;
            }

            $tenant->setAttribute($column, null);
            $tenant->save();
            if ($profile) {
                $profile->setAttribute($column, null);
                $profile->save();
            }

            app(AuditService::class)->log($event, 'Tenant', $tenant->id, null, ['changed_fields' => [$column]]);
            return $oldPath;
        }, 3);

        app(TenantBrandingService::class)->deleteManaged($oldPath, $tenantId);
        session()->flash('message', 'File branding berhasil dihapus dari profil.');
    }

    /**
     * Lock and validate the single local SchoolProfile after the local
     * installation identity and legacy compatibility row have been locked.
     */
    private function lockLocalSchoolProfile(Tenant $tenant): ?SchoolProfile
    {
        $profiles = SchoolProfile::withTrashed()
            ->lockForUpdate()
            ->limit(2)
            ->get();

        if ($profiles->count() > 1) {
            throw new RuntimeException('Multiple local SchoolProfile records; branding update halted.');
        }

        /** @var SchoolProfile|null $profile */
        $profile = $profiles->first();
        if ($profile?->trashed()) {
            throw new RuntimeException('Local SchoolProfile is soft-deleted; branding update halted for explicit reconciliation.');
        }
        if ($profile && $profile->migration_source_id !== null && $profile->migration_source_id !== $tenant->id) {
            $provenanceSourceExists = Tenant::withTrashed()
                ->withoutGlobalScopes()
                ->whereKey($profile->migration_source_id)
                ->exists();

            if ($provenanceSourceExists) {
                throw new RuntimeException('Local SchoolProfile provenance points to another retained legacy record; branding update halted for reconciliation.');
            }
        }
        if ($profile && strtoupper((string) $profile->status) !== 'ACTIVE') {
            throw new RuntimeException('Local SchoolProfile is not active; branding update halted.');
        }

        return $profile;
    }

    private function authorizeBrandingManagement(): void
    {
        $user = auth()->user();
        abort_unless($user && $user->hasExactRole('ADMIN_MADRASAH') && $user->hasPermission('tenant.manage'), 403);
    }

    private function currentLocalProfileSource(): SchoolProfile|Tenant
    {
        $resolved = app(SchoolProfileResolver::class)->resolve();
        abort_unless($resolved, 403, 'Profil madrasah lokal belum tersedia atau identitas instalasi tidak valid.');

        if ($resolved->source === 'school_profile') {
            return SchoolProfile::query()->whereKey($resolved->id)->firstOrFail();
        }

        return Tenant::query()->withoutGlobalScopes()->whereKey($resolved->id)->firstOrFail();
    }

    private function assertAdminBoundToLocalInstallation(string $tenantId): void
    {
        if ((string) auth()->user()?->tenant_id !== $tenantId) {
            throw new RuntimeException('Akun Admin tidak terikat pada identitas instalasi lokal; perubahan branding dihentikan.');
        }
    }

    public function render()
    {
        $this->authorizeBrandingManagement();
        $tenant = $this->currentLocalProfileSource();
        $branding = app(TenantBrandingService::class);

        $favicon = $branding->faviconAttributes($tenant->favicon_path);

        return view('livewire.admin.tenant-branding-assets-management', [
            'tenant' => $tenant,
            'appLogoUrl' => $branding->publicUrl($tenant->logo_path),
            'documentLogoUrl' => $branding->publicUrl($tenant->document_logo_path),
            'faviconUrl' => $favicon['url'] ?? null,
        ])->layout('layouts.app');
    }
}
