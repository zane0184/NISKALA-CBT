<?php

namespace App\Services;

use App\Contexts\TenantContext;
use App\Data\School\ResolvedSchoolProfile;
use App\Models\LocalInstallationIdentity;
use App\Models\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

class TenantBrandingService
{
    public function currentTenant(): ?Tenant
    {
        $tenantId = $this->resolveInstallationTenantId();

        return $tenantId ? Tenant::query()->whereKey($tenantId)->first() : null;
    }

    /**
     * Resolve the standalone installation's school profile for read-only
     * presentation (login/layout). This does not use the authenticated user's
     * legacy tenant_id or request TenantContext as a profile selector.
     */
    public function currentSchoolProfile(): ?ResolvedSchoolProfile
    {
        return app(SchoolProfileResolver::class)->resolve();
    }

    public function storeUpload(TemporaryUploadedFile|UploadedFile $file, string $tenantId, string $kind): string
    {
        if (!$file->isValid()) {
            throw new RuntimeException('File branding tidak valid atau gagal diunggah.');
        }

        if (!in_array($kind, ['app-logo', 'document-logo', 'favicon'], true)) {
            throw new RuntimeException('Jenis aset branding tidak didukung.');
        }

        if (!Str::isUuid($tenantId) || $this->resolveInstallationTenantId($tenantId) !== $tenantId) {
            throw new RuntimeException('Identitas instalasi branding tidak sesuai dengan akun atau instalasi aktif.');
        }

        $maxBytes = $kind === 'favicon' ? 512 * 1024 : 2048 * 1024;
        $sourcePath = $file->getRealPath();
        $size = $file->getSize();
        if (!$sourcePath || !is_file($sourcePath) || !is_readable($sourcePath) || !$size || $size > $maxBytes) {
            throw new RuntimeException('Ukuran atau sumber file branding tidak valid.');
        }

        $image = @getimagesize($sourcePath);
        if ($image === false) {
            throw new RuntimeException('Konten file branding bukan gambar raster yang valid.');
        }

        $types = [
            IMAGETYPE_PNG => ['png', 'image/png'],
            IMAGETYPE_JPEG => ['jpg', 'image/jpeg'],
            IMAGETYPE_WEBP => ['webp', 'image/webp'],
        ];
        $detected = $types[$image[2]] ?? null;
        $originalExtension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        $extensionAliases = ['jpeg' => 'jpg'];
        $normalizedOriginalExtension = $extensionAliases[$originalExtension] ?? $originalExtension;

        if (
            !$detected
            || !in_array($originalExtension, ['png', 'jpg', 'jpeg', 'webp'], true)
            || $normalizedOriginalExtension !== $detected[0]
            || (new \finfo(FILEINFO_MIME_TYPE))->file($sourcePath) !== $detected[1]
        ) {
            throw new RuntimeException('Ekstensi dan MIME file branding tidak sesuai dengan konten gambar.');
        }

        [$width, $height] = $image;
        // A compressed image can still expand to an unsafe amount of memory.
        // Keep a generous source-pixel ceiling, then normalize output dimensions.
        if ($width < 1 || $height < 1 || ($width * $height) > 20_000_000) {
            throw new RuntimeException('Dimensi sumber gambar terlalu besar untuk diproses dengan aman (maksimal 20 megapiksel).');
        }

        if (!function_exists('imagecreatefromstring') || !function_exists('imagecopyresampled') || !function_exists('imagepng')) {
            throw new RuntimeException('Pemrosesan dimensi gambar otomatis tidak tersedia. Pastikan ekstensi PHP GD aktif.');
        }

        // All branding assets are normalized to PNG, regardless of accepted source format.
        $extension = 'png';
        $root = $this->preparePublicStorageRoot();
        if (!$root) {
            throw new RuntimeException('Akar storage publik instalasi tidak aman.');
        }

        $tenantsDirectory = $root . DIRECTORY_SEPARATOR . 'tenants';
        $tenantDirectory = $tenantsDirectory . DIRECTORY_SEPARATOR . $tenantId;
        $brandingDirectory = $tenantDirectory . DIRECTORY_SEPARATOR . 'branding';

        if (
            !$this->ensureManagedDirectory($tenantsDirectory, $root)
            || !$this->ensureManagedDirectory($tenantDirectory, $tenantsDirectory)
            || !$this->ensureManagedDirectory($brandingDirectory, $tenantDirectory)
        ) {
            throw new RuntimeException('Direktori branding instalasi tidak aman.');
        }

        $managedRoot = $this->resolveManagedBrandingRoot($root, $tenantId);
        if (!$managedRoot) {
            throw new RuntimeException('Direktori branding instalasi tidak dapat diverifikasi.');
        }

        $filename = sprintf('%s-%s.%s', $kind, (string) Str::uuid(), $extension);
        $relativePath = sprintf('tenants/%s/branding/%s', $tenantId, $filename);
        $absolutePath = $managedRoot . DIRECTORY_SEPARATOR . $filename;

        // Exclusive destination checks prevent following a pre-existing final
        // symlink or overwriting an existing managed asset.
        if (is_link($absolutePath) || file_exists($absolutePath)) {
            throw new RuntimeException('Tujuan file branding sudah ada atau tidak aman.');
        }

        $this->normalizeAndStorePng($sourcePath, $absolutePath, $kind, $width, $height);

        $resolvedTarget = realpath($absolutePath);
        if (
            is_link($absolutePath)
            || !$resolvedTarget
            || dirname($resolvedTarget) !== $managedRoot
            || !str_starts_with($resolvedTarget, $managedRoot . DIRECTORY_SEPARATOR)
        ) {
            if (is_file($absolutePath) && !is_link($absolutePath)) {
                File::delete($absolutePath);
            }
            throw new RuntimeException('File branding keluar dari direktori instalasi yang diizinkan.');
        }

        return $relativePath;
    }

    /**
     * Normalize image dimensions on the server without asking the Admin to crop.
     * Logos are proportionally fitted inside 1600x1200. Favicons are fitted
     * inside a transparent 128x128 canvas, preserving the complete source image.
     * Every stored asset is re-encoded as PNG.
     */
    private function normalizeAndStorePng(string $sourcePath, string $absolutePath, string $kind, int $sourceWidth, int $sourceHeight): void
    {
        $contents = @file_get_contents($sourcePath);
        $source = $contents !== false ? @imagecreatefromstring($contents) : false;
        if (!$source) {
            throw new RuntimeException('Gambar tidak dapat dibaca atau formatnya tidak didukung oleh server.');
        }

        $canvas = null;
        $temporaryPath = $absolutePath . '.tmp-' . (string) Str::uuid();

        try {
            if (!imageistruecolor($source)) {
                imagepalettetotruecolor($source);
            }
            imagealphablending($source, false);
            imagesavealpha($source, true);
            $this->removeWhiteEdgeBackground($source);
            $trimmed = $this->trimTransparentBounds($source, 2);
            if ($trimmed !== $source) {
                imagedestroy($source);
                $source = $trimmed;
            }

            $sourceWidth = imagesx($source);
            $sourceHeight = imagesy($source);

            if ($kind === 'favicon') {
                $canvasSize = 128;
                $fitSize = 112;
                $scale = min($fitSize / $sourceWidth, $fitSize / $sourceHeight);
                $targetWidth = max(1, (int) round($sourceWidth * $scale));
                $targetHeight = max(1, (int) round($sourceHeight * $scale));
                $canvas = imagecreatetruecolor($canvasSize, $canvasSize);
                imagealphablending($canvas, false);
                imagesavealpha($canvas, true);
                $transparent = imagecolorallocatealpha($canvas, 255, 255, 255, 127);
                imagefill($canvas, 0, 0, $transparent);
                $destinationX = intdiv($canvasSize - $targetWidth, 2);
                $destinationY = intdiv($canvasSize - $targetHeight, 2);
            } else {
                $scale = min(1, 1600 / $sourceWidth, 1200 / $sourceHeight);
                $targetWidth = max(1, (int) round($sourceWidth * $scale));
                $targetHeight = max(1, (int) round($sourceHeight * $scale));
                $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
                imagealphablending($canvas, false);
                imagesavealpha($canvas, true);
                $transparent = imagecolorallocatealpha($canvas, 255, 255, 255, 127);
                imagefill($canvas, 0, 0, $transparent);
                $destinationX = 0;
                $destinationY = 0;
            }

            if (!imagecopyresampled(
                $canvas,
                $source,
                $destinationX,
                $destinationY,
                0,
                0,
                $targetWidth,
                $targetHeight,
                $sourceWidth,
                $sourceHeight
            )) {
                throw new RuntimeException('Gambar gagal disesuaikan otomatis oleh server.');
            }

            if (!imagepng($canvas, $temporaryPath, 6)) {
                throw new RuntimeException('Hasil normalisasi gambar gagal disimpan.');
            }

            if (!@rename($temporaryPath, $absolutePath)) {
                throw new RuntimeException('Hasil gambar gagal dipindahkan ke storage branding.');
            }
        } finally {
            if (is_file($temporaryPath) && !is_link($temporaryPath)) {
                @unlink($temporaryPath);
            }
            if ($canvas instanceof \GdImage) {
                imagedestroy($canvas);
            }
            imagedestroy($source);
        }
    }

    /**
     * Resolve the installation's public storage root without following a
     * symlinked storage, app, or public directory.
     */
    private function existingPublicStorageRoot(): ?string
    {
        $storagePath = app()->storagePath();
        $appPath = $storagePath . DIRECTORY_SEPARATOR . 'app';
        $publicPath = $appPath . DIRECTORY_SEPARATOR . 'public';

        if (
            is_link($storagePath)
            || is_link($appPath)
            || is_link($publicPath)
            || realpath(dirname($storagePath)) !== dirname($storagePath)
        ) {
            return null;
        }

        $resolvedStorage = realpath($storagePath);
        $resolvedApp = realpath($appPath);
        $resolvedPublic = realpath($publicPath);

        if (
            !$resolvedStorage
            || !$resolvedApp
            || !$resolvedPublic
            || $resolvedStorage !== $storagePath
            || $resolvedApp !== $appPath
            || $resolvedPublic !== $publicPath
            || !is_dir($resolvedPublic)
        ) {
            return null;
        }

        return $resolvedPublic;
    }

    /**
     * Create the local public storage root only after verifying that no path
     * component is a symlink or resolves outside this installation.
     */
    private function preparePublicStorageRoot(): ?string
    {
        $storagePath = app()->storagePath();
        $storageParent = dirname($storagePath);

        if (
            is_link($storagePath)
            || realpath($storageParent) !== $storageParent
        ) {
            return null;
        }

        if (!is_dir($storagePath)) {
            if (file_exists($storagePath) || !@mkdir($storagePath, 0750)) {
                return null;
            }
        }

        $resolvedStorage = realpath($storagePath);
        if (!$resolvedStorage || $resolvedStorage !== $storagePath || !is_dir($resolvedStorage)) {
            return null;
        }

        $appPath = $resolvedStorage . DIRECTORY_SEPARATOR . 'app';
        if (is_link($appPath)) {
            return null;
        }
        if (!is_dir($appPath) && !@mkdir($appPath, 0750)) {
            return null;
        }

        $resolvedApp = realpath($appPath);
        if (!$resolvedApp || $resolvedApp !== $appPath || !is_dir($resolvedApp)) {
            return null;
        }

        $publicPath = $resolvedApp . DIRECTORY_SEPARATOR . 'public';
        if (is_link($publicPath)) {
            return null;
        }
        if (!is_dir($publicPath) && !@mkdir($publicPath, 0750)) {
            return null;
        }

        $resolvedPublic = realpath($publicPath);
        if (!$resolvedPublic || $resolvedPublic !== $publicPath || !is_dir($resolvedPublic)) {
            return null;
        }

        return $resolvedPublic;
    }

    /**
     * Create a managed directory only when its direct parent is canonical and
     * neither the directory entry nor any existing parent is a symlink.
     */
    private function ensureManagedDirectory(string $directory, string $parent): bool
    {
        if (is_link($directory) || realpath($parent) !== $parent) {
            return false;
        }

        if (!is_dir($directory)) {
            if (file_exists($directory) || !@mkdir($directory, 0750)) {
                return false;
            }
        }

        $resolved = realpath($directory);

        return $resolved !== false
            && $resolved === $directory
            && dirname($resolved) === $parent
            && is_dir($resolved);
    }

    /**
     * Resolve only an existing regular file contained inside the public storage root.
     * Reject absolute paths, traversal segments, backslashes and null bytes.
     */
    public function localPath(?string $relativePath, ?string $tenantId = null): ?string
    {
        if (
            !$relativePath
            || str_starts_with($relativePath, '/')
            || str_contains($relativePath, '\\')
            || str_contains($relativePath, "\0")
        ) {
            return null;
        }

        $segments = explode('/', $relativePath);
        if (in_array('..', $segments, true) || in_array('.', $segments, true)) {
            return null;
        }

        $isTenantBrandingPath = ($segments[0] ?? null) === 'tenants';
        $managedTenantId = null;
        if ($isTenantBrandingPath) {
            if (
                count($segments) !== 4
                || ($segments[2] ?? null) !== 'branding'
                || !Str::isUuid((string) ($segments[1] ?? ''))
            ) {
                return null;
            }

            $scopeTenantId = $tenantId === null
                ? $this->resolveLocalInstallationTenantId()
                : $this->resolveInstallationTenantId($tenantId);
            if (!$scopeTenantId || ($segments[1] ?? null) !== $scopeTenantId) {
                return null;
            }
            $managedTenantId = $scopeTenantId;
        }

        $root = $this->existingPublicStorageRoot();
        if (!$root) {
            return null;
        }

        $candidate = $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        $target = realpath($candidate);
        if (!$target || !str_starts_with($target, $root . DIRECTORY_SEPARATOR) || !is_file($target)) {
            return null;
        }

        // A managed path must remain inside its own canonical branding directory,
        // even when its final file entry is a symlink to a path elsewhere in public storage.
        if ($managedTenantId !== null) {
            $managedRoot = $this->resolveManagedBrandingRoot($root, $managedTenantId);
            if (!$managedRoot || !str_starts_with($target, $managedRoot . DIRECTORY_SEPARATOR)) {
                return null;
            }
        }

        // Check the resolved namespace too: a legacy path must not become a
        // symlink-based route into another installation's managed branding.
        $resolvedRelative = substr($target, strlen($root) + 1);
        $resolvedSegments = explode(DIRECTORY_SEPARATOR, $resolvedRelative);
        if (($resolvedSegments[0] ?? null) === 'tenants') {
            if (
                count($resolvedSegments) !== 4
                || ($resolvedSegments[2] ?? null) !== 'branding'
                || !Str::isUuid((string) ($resolvedSegments[1] ?? ''))
            ) {
                return null;
            }

            $scopeTenantId = $tenantId === null
                ? $this->resolveLocalInstallationTenantId()
                : $this->resolveInstallationTenantId($tenantId);
            if (!$scopeTenantId || ($resolvedSegments[1] ?? null) !== $scopeTenantId) {
                return null;
            }

            $managedRoot = $this->resolveManagedBrandingRoot($root, $scopeTenantId);
            if (!$managedRoot || !str_starts_with($target, $managedRoot . DIRECTORY_SEPARATOR)) {
                return null;
            }
        }

        return $target;
    }

    /**
     * Remove only opaque near-white pixels connected to an image corner.
     * Interior white details remain untouched because the operation is edge-connected.
     */
    private function removeWhiteEdgeBackground(\GdImage $image): void
    {
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width < 1 || $height < 1) {
            return;
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);
        $transparent = imagecolorallocatealpha($image, 255, 255, 255, 127);
        $queue = new \SplQueue();
        $enqueueIfBackground = function (int $x, int $y) use ($image, $width, $height, $transparent, $queue): void {
            if ($x < 0 || $y < 0 || $x >= $width || $y >= $height) {
                return;
            }
            $pixel = imagecolorat($image, $x, $y);
            $alpha = ($pixel >> 24) & 0x7F;
            $red = ($pixel >> 16) & 0xFF;
            $green = ($pixel >> 8) & 0xFF;
            $blue = $pixel & 0xFF;
            if ($alpha >= 120 || $red < 245 || $green < 245 || $blue < 245) {
                return;
            }
            imagesetpixel($image, $x, $y, $transparent);
            $queue->enqueue($y * $width + $x);
        };

        foreach ([[0, 0], [$width - 1, 0], [0, $height - 1], [$width - 1, $height - 1]] as [$x, $y]) {
            $enqueueIfBackground($x, $y);
        }

        while (!$queue->isEmpty()) {
            $offset = $queue->dequeue();
            $x = $offset % $width;
            $y = intdiv($offset, $width);
            $enqueueIfBackground($x - 1, $y);
            $enqueueIfBackground($x + 1, $y);
            $enqueueIfBackground($x, $y - 1);
            $enqueueIfBackground($x, $y + 1);
        }
    }

    /**
     * Crop fully transparent margins around the visible logo, retaining a small
     * transparent safety margin so antialiased edges are never clipped.
     */
    private function trimTransparentBounds(\\GdImage $image, int $margin = 2): \\GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $minX = $width;
        $minY = $height;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $alpha = (imagecolorat($image, $x, $y) >> 24) & 0x7F;
                if ($alpha < 127) {
                    $minX = min($minX, $x);
                    $minY = min($minY, $y);
                    $maxX = max($maxX, $x);
                    $maxY = max($maxY, $y);
                }
            }
        }

        if ($maxX < $minX || $maxY < $minY) {
            return $image;
        }

        $left = max(0, $minX - max(0, $margin));
        $top = max(0, $minY - max(0, $margin));
        $right = min($width - 1, $maxX + max(0, $margin));
        $bottom = min($height - 1, $maxY + max(0, $margin));
        if ($left === 0 && $top === 0 && $right === $width - 1 && $bottom === $height - 1) {
            return $image;
        }

        $cropped = imagecrop($image, [
            'x' => $left,
            'y' => $top,
            'width' => $right - $left + 1,
            'height' => $bottom - $top + 1,
        ]);
        if (!$cropped instanceof \\GdImage) {
            throw new RuntimeException('Logo gagal dipangkas otomatis.');
        }

        imagealphablending($cropped, false);
        imagesavealpha($cropped, true);

        return $cropped;
    }

    /**
     * Return a favicon URL only when the stored bytes, detected MIME, and
     * extension agree on a supported PNG or WebP image.
     *
     * @return array{url: string, mime: string}|null
     */
    public function faviconAttributes(?string $relativePath, ?string $tenantId = null): ?array
    {
        $absolutePath = $this->localPath($relativePath, $tenantId);
        if (!$absolutePath || !is_readable($absolutePath)) {
            return null;
        }

        $image = @getimagesize($absolutePath);
        if ($image === false) {
            return null;
        }

        $extension = strtolower(pathinfo((string) $relativePath, PATHINFO_EXTENSION));
        $expected = match ($extension) {
            'png' => ['type' => IMAGETYPE_PNG, 'mime' => 'image/png'],
            'webp' => ['type' => IMAGETYPE_WEBP, 'mime' => 'image/webp'],
            default => null,
        };

        if (!$expected || ($image[2] ?? null) !== $expected['type']) {
            return null;
        }

        $detectedMime = (new \finfo(FILEINFO_MIME_TYPE))->file($absolutePath);
        if ($detectedMime !== $expected['mime']) {
            return null;
        }

        return [
            'url' => asset('storage/' . ltrim((string) $relativePath, '/')) . '?v=' . rawurlencode((string) filemtime($absolutePath)),
            'mime' => $expected['mime'],
        ];
    }

    public function publicUrl(?string $relativePath, ?string $tenantId = null): ?string
    {
        if (!$this->localPath($relativePath, $tenantId)) {
            return null;
        }

        return asset('storage/' . ltrim((string) $relativePath, '/'));
    }

    /**
     * Delete only managed assets that are no longer referenced by any branding
     * column. The local installation identity row serializes this check with
     * profile/branding writers before the legacy Tenant compatibility row.
     */
    public function deleteManaged(?string $relativePath, string $tenantId): void
    {
        if (!$relativePath || !Str::isUuid($tenantId)) {
            return;
        }

        $segments = explode('/', $relativePath);
        if (
            count($segments) !== 4
            || ($segments[0] ?? null) !== 'tenants'
            || ($segments[1] ?? null) !== $tenantId
            || ($segments[2] ?? null) !== 'branding'
            || in_array('..', $segments, true)
            || in_array('.', $segments, true)
            || str_contains($relativePath, '\\')
            || str_contains($relativePath, "\0")
        ) {
            return;
        }

        $root = $this->existingPublicStorageRoot();
        if (!$root) {
            return;
        }

        $brandingRoot = $this->resolveManagedBrandingRoot($root, $tenantId);
        $entryPath = $root . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        $parent = realpath(dirname($entryPath));

        if (
            !$brandingRoot
            || !$parent
            || ($parent !== $brandingRoot && !str_starts_with($parent, $brandingRoot . DIRECTORY_SEPARATOR))
        ) {
            return;
        }

        DB::transaction(function () use ($relativePath, $tenantId, $entryPath): void {
            $identity = app(LocalInstallationLock::class)->lockIdentity();
            if ((string) $identity->tenant_id !== $tenantId) {
                return;
            }

            $tenant = Tenant::withTrashed()
                ->withoutGlobalScopes()
                ->whereKey($tenantId)
                ->lockForUpdate()
                ->first();

            if (!$tenant) {
                return;
            }

            // Check both current and soft-deleted school profiles and legacy
            // Tenant rows. A retained reference always blocks deletion.
            if (app(BrandingAssetReferenceGuard::class)->isReferenced($relativePath)) {
                return;
            }

            // unlink() removes a symlink entry, never the file it targets.
            // This also safely removes dangling links after validating the parent.
            if (is_link($entryPath)) {
                @unlink($entryPath);
                return;
            }

            // Use the identity-derived local boundary, not the caller's tenant ID
            // or authenticated account, when resolving the final asset path.
            $target = $this->localPath($relativePath);
            if ($target) {
                File::delete($target);
            }
        }, 3);
    }

    /**
     * Resolve the active installation boundary from the authenticated account
     * or the single local installation identity. Explicit IDs never override
     * an authenticated account or a conflicting installation identity.
     */
    private function resolveManagedBrandingRoot(string $storageRoot, string $tenantId): ?string
    {
        $tenantsDirectory = $storageRoot . DIRECTORY_SEPARATOR . 'tenants';
        $tenantDirectory = $tenantsDirectory . DIRECTORY_SEPARATOR . $tenantId;
        $brandingDirectory = $tenantDirectory . DIRECTORY_SEPARATOR . 'branding';

        // Never follow symlinked namespace directories. Only a final asset file
        // symlink may be resolved, and localPath still confines its target here.
        if (is_link($tenantsDirectory) || is_link($tenantDirectory) || is_link($brandingDirectory)) {
            return null;
        }

        $resolved = realpath($brandingDirectory);
        if (!$resolved || $resolved !== $brandingDirectory || !is_dir($resolved)) {
            return null;
        }

        return $resolved;
    }

    /**
     * Resolve only the single local installation identity for public/read-only
     * branding paths. The legacy tenant UUID remains part of the existing
     * storage namespace, but it is not compared with Auth or TenantContext.
     */
    private function resolveLocalInstallationTenantId(): ?string
    {
        if (!Schema::hasTable('local_installation_identities')) {
            return null;
        }

        $identities = LocalInstallationIdentity::withoutGlobalScopes()
            ->limit(2)
            ->get(['tenant_id', 'installation_id', 'product_code']);

        if ($identities->count() !== 1) {
            return null;
        }

        $identity = $identities->first();
        $tenantId = (string) ($identity->tenant_id ?? '');
        $installationId = (string) ($identity->installation_id ?? '');
        $expectedProductCode = (string) config('license.product_code', 'CBT-MI');

        if (
            !Str::isUuid($tenantId)
            || !Str::isUuid($installationId)
            || (string) ($identity->product_code ?? '') !== $expectedProductCode
        ) {
            return null;
        }

        return $tenantId;
    }

    private function resolveInstallationTenantId(?string $requestedTenantId = null): ?string
    {
        $user = Auth::user() ?? Auth::guard('sanctum')->user();
        $contextTenantId = app(TenantContext::class)->getTenantId();
        $identity = null;

        if (Schema::hasTable('local_installation_identities')) {
            $identities = LocalInstallationIdentity::withoutGlobalScopes()
                ->limit(2)
                ->get(['tenant_id', 'installation_id', 'product_code']);

            // Multiple identities in one local database are an invalid
            // installation state, not a reason to select one arbitrarily.
            if ($identities->count() > 1) {
                return null;
            }

            $identity = $identities->first();
        }

        $expectedProductCode = (string) config('license.product_code', 'CBT-MI');

        if ($user) {
            $authenticatedTenantId = (string) ($user->tenant_id ?? '');
            if ($authenticatedTenantId === '' || !$contextTenantId || $contextTenantId !== $authenticatedTenantId) {
                return null;
            }

            // Once an installation identity exists, it is authoritative for
            // the local madrasah. An authenticated account cannot select a
            // different legacy tenant row inside the same database.
            if ($identity) {
                $identityTenantId = (string) ($identity->tenant_id ?? '');
                $installationId = (string) ($identity->installation_id ?? '');

                if (
                    !Str::isUuid($identityTenantId)
                    || !Str::isUuid($installationId)
                    || $identityTenantId !== $authenticatedTenantId
                    || (string) ($identity->product_code ?? '') !== $expectedProductCode
                ) {
                    return null;
                }
            } elseif (app()->environment('production')) {
                // A production installation without its own identity must
                // fail closed. Non-production retains the legacy fixture path.
                return null;
            }

            if ($requestedTenantId !== null && $requestedTenantId !== $authenticatedTenantId) {
                return null;
            }

            return $authenticatedTenantId;
        }

        // Public/login rendering and supported non-request calls may resolve
        // only the single local installation identity. A null context is
        // acceptable here; a conflicting non-empty context is not.
        if (!$identity) {
            return null;
        }

        $installationTenantId = (string) ($identity->tenant_id ?? '');
        $installationId = (string) ($identity->installation_id ?? '');

        if (
            !Str::isUuid($installationTenantId)
            || !Str::isUuid($installationId)
            || (string) ($identity->product_code ?? '') !== $expectedProductCode
            || ($contextTenantId !== null && $contextTenantId !== $installationTenantId)
        ) {
            return null;
        }

        if ($requestedTenantId !== null && $requestedTenantId !== $installationTenantId) {
            return null;
        }

        return $installationTenantId;
    }

}
