<?php

namespace App\Services;

use App\Models\LocalInstallationIdentity;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use RuntimeException;

class UserAvatarService
{
    private ?string $cachedLocalNamespace = null;
    private const MAX_UPLOAD_BYTES = 10 * 1024 * 1024;
    private const MAX_STORED_BYTES = 2 * 1024 * 1024;
    private const MAX_IMAGE_PIXELS = 20_000_000;
    private const MAX_DIMENSION = 512;

    /**
     * Store a normalized avatar, persist its relative path, then remove the
     * previous managed avatar. A failed database write leaves the old avatar intact.
     */
    public function storeAvatar(User $user, UploadedFile|TemporaryUploadedFile $file): string
    {
        if (!$user->exists || !$user->getKey()) {
            throw new RuntimeException('Avatar hanya dapat disimpan untuk akun pengguna yang sudah tersimpan.');
        }

        $sourcePath = $file->getRealPath();
        $size = $file->getSize();
        if (
            !$file->isValid()
            || !$sourcePath
            || !is_file($sourcePath)
            || !is_readable($sourcePath)
            || !$size
            || $size > self::MAX_UPLOAD_BYTES
        ) {
            throw new RuntimeException('File avatar tidak valid atau melebihi batas unggahan 10 MB.');
        }

        $imageInfo = @getimagesize($sourcePath);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($sourcePath);
        $allowed = [
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_WEBP => 'image/webp',
        ];

        if (
            $imageInfo === false
            || !isset($allowed[$imageInfo[2] ?? 0])
            || $mime !== $allowed[$imageInfo[2]]
            || ($imageInfo[0] * $imageInfo[1]) > self::MAX_IMAGE_PIXELS
        ) {
            throw new RuntimeException('Avatar harus berupa gambar JPEG, PNG, atau WebP yang valid.');
        }

        $namespace = $this->localNamespace();
        $directory = $this->prepareAvatarDirectory($namespace);
        $filename = (string) Str::uuid() . '.jpg';
        $relativePath = sprintf('tenants/%s/avatars/%s', $namespace, $filename);
        $destination = $directory . DIRECTORY_SEPARATOR . $filename;
        $temporary = $destination . '.tmp-' . (string) Str::uuid();

        try {
            $this->normalizeImage($sourcePath, $temporary, $imageInfo[0], $imageInfo[1]);
            clearstatcache(true, $temporary);
            $storedSize = is_file($temporary) ? filesize($temporary) : false;
            if ($storedSize === false || $storedSize < 1 || $storedSize > self::MAX_STORED_BYTES) {
                throw new RuntimeException('Avatar tidak dapat dikompresi hingga batas maksimum 2 MB.');
            }

            if (is_link($destination) || file_exists($destination) || !@rename($temporary, $destination)) {
                throw new RuntimeException('File tujuan avatar sudah ada atau tidak aman.');
            }

            $resolved = realpath($destination);
            if (
                is_link($destination)
                || !$resolved
                || dirname($resolved) !== $directory
                || !str_starts_with($resolved, $directory . DIRECTORY_SEPARATOR)
                || filesize($resolved) > self::MAX_STORED_BYTES
            ) {
                if (is_file($destination) && !is_link($destination)) {
                    File::delete($destination);
                }
                throw new RuntimeException('File avatar gagal melewati pemeriksaan direktori aman.');
            }
        } finally {
            if (is_file($temporary) && !is_link($temporary)) {
                @unlink($temporary);
            }
        }

        $oldPath = $user->avatar_path;
        try {
            $user->avatar_path = $relativePath;
            $user->save();
        } catch (\Throwable $exception) {
            $this->deleteManagedPath($relativePath, $namespace);
            throw $exception;
        }

        if (is_string($oldPath) && $oldPath !== '' && $oldPath !== $relativePath) {
            $this->deleteManagedPath($oldPath, $namespace);
        }

        return $relativePath;
    }

    public function publicUrl(?string $avatarPath): ?string
    {
        $absolutePath = $this->resolveAvatarPath($avatarPath);
        if (!$absolutePath || !is_readable($absolutePath)) {
            return null;
        }

        $info = @getimagesize($absolutePath);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($absolutePath);
        if (
            $info === false
            || !in_array($mime, ['image/jpeg'], true)
            || ($info[2] ?? null) !== IMAGETYPE_JPEG
            || filesize($absolutePath) > self::MAX_STORED_BYTES
        ) {
            return null;
        }

        return asset('storage/' . ltrim((string) $avatarPath, '/'));
    }

    public function deleteAvatar(User $user): void
    {
        $oldPath = $user->avatar_path;
        if (!$oldPath) {
            return;
        }

        $namespace = $this->localNamespace();
        $user->avatar_path = null;
        $user->save();

        $this->deleteManagedPath((string) $oldPath, $namespace);
    }

    private function normalizeImage(string $source, string $destination, int $width, int $height): void
    {
        if (function_exists('imagecreatefromstring') && function_exists('imagecopyresampled') && function_exists('imagejpeg')) {
            $contents = @file_get_contents($source);
            $input = $contents !== false ? @imagecreatefromstring($contents) : false;
            if (!$input) {
                throw new RuntimeException('Gambar avatar tidak dapat didekode oleh GD.');
            }

            $scale = min(1, self::MAX_DIMENSION / $width, self::MAX_DIMENSION / $height);
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));
            $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
            if (!$canvas) {
                imagedestroy($input);
                throw new RuntimeException('Memori pemrosesan gambar avatar tidak mencukupi.');
            }

            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefill($canvas, 0, 0, $white);

            try {
                if (!imagecopyresampled($canvas, $input, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height)) {
                    throw new RuntimeException('Resize proporsional avatar gagal.');
                }

                $saved = false;
                foreach ([88, 80, 72, 64, 56, 48, 40, 32, 26] as $quality) {
                    if (!imagejpeg($canvas, $destination, $quality)) {
                        throw new RuntimeException('Kompresi JPEG avatar gagal.');
                    }
                    clearstatcache(true, $destination);
                    if (is_file($destination) && filesize($destination) <= self::MAX_STORED_BYTES) {
                        $saved = true;
                        break;
                    }
                }

                if (!$saved) {
                    throw new RuntimeException('Ukuran avatar tetap melebihi 2 MB setelah kompresi.');
                }
            } finally {
                imagedestroy($canvas);
                imagedestroy($input);
            }

            return;
        }

        // Imagick is the safe fallback on hosts where GD is not installed.
        // stripImage() removes EXIF and other embedded metadata before writing.
        if (class_exists(\Imagick::class)) {
            $image = new \Imagick();
            try {
                $image->readImage($source);
                $image->setIteratorIndex(0);
                $image->autoOrient();
                $image->thumbnailImage(self::MAX_DIMENSION, self::MAX_DIMENSION, true, true);
                $image->stripImage();
                $image->setImageFormat('jpeg');
                $image->setImageBackgroundColor('white');
                $image->setImageCompression(\Imagick::COMPRESSION_JPEG);

                $saved = false;
                foreach ([88, 80, 72, 64, 56, 48, 40, 32, 26] as $quality) {
                    $image->setImageCompressionQuality($quality);
                    $image->writeImage($destination);
                    clearstatcache(true, $destination);
                    if (is_file($destination) && filesize($destination) <= self::MAX_STORED_BYTES) {
                        $saved = true;
                        break;
                    }
                }

                if (!$saved) {
                    throw new RuntimeException('Ukuran avatar tetap melebihi 2 MB setelah kompresi.');
                }
            } finally {
                $image->clear();
                $image->destroy();
            }

            return;
        }

        // Without an image processor we cannot safely resize or strip metadata.
        // Fail closed rather than publishing an unnormalized upload.
        throw new RuntimeException('Pemrosesan gambar avatar memerlukan ekstensi GD atau Imagick.');
    }

    private function localNamespace(): string
    {
        if ($this->cachedLocalNamespace !== null) {
            return $this->cachedLocalNamespace;
        }

        if (!Schema::hasTable('local_installation_identities')) {
            throw new RuntimeException('Identitas instalasi lokal tidak tersedia untuk penyimpanan avatar.');
        }

        $identities = LocalInstallationIdentity::withoutGlobalScopes()
            ->limit(2)
            ->get(['tenant_id', 'installation_id', 'product_code']);

        if ($identities->count() !== 1) {
            throw new RuntimeException('Namespace avatar tidak dapat ditentukan secara unik.');
        }

        $identity = $identities->first();
        $namespace = (string) ($identity->tenant_id ?? '');
        $installationId = (string) ($identity->installation_id ?? '');
        $productCode = (string) config('license.product_code', 'CBT-MI');

        if (
            !Str::isUuid($namespace)
            || !Str::isUuid($installationId)
            || (string) ($identity->product_code ?? '') !== $productCode
        ) {
            throw new RuntimeException('Identitas instalasi lokal tidak valid untuk penyimpanan avatar.');
        }

        $this->cachedLocalNamespace = $namespace;

        return $namespace;
    }

    private function prepareAvatarDirectory(string $namespace): string
    {
        $root = $this->preparePublicStorageRoot();
        $tenants = $root . DIRECTORY_SEPARATOR . 'tenants';
        $tenant = $tenants . DIRECTORY_SEPARATOR . $namespace;
        $avatars = $tenant . DIRECTORY_SEPARATOR . 'avatars';

        foreach ([[$tenants, $root], [$tenant, $tenants], [$avatars, $tenant]] as [$directory, $parent]) {
            if (is_link($directory) || realpath($parent) !== $parent) {
                throw new RuntimeException('Direktori avatar mengandung path yang tidak aman.');
            }
            if (!is_dir($directory) && (!@mkdir($directory, 0750) || !is_dir($directory))) {
                throw new RuntimeException('Direktori avatar gagal dibuat.');
            }
            $resolved = realpath($directory);
            if (!$resolved || $resolved !== $directory || dirname($resolved) !== $parent) {
                throw new RuntimeException('Direktori avatar keluar dari namespace instalasi.');
            }
        }

        return $avatars;
    }

    private function preparePublicStorageRoot(): string
    {
        $storage = app()->storagePath();
        $parent = dirname($storage);
        if (is_link($storage) || realpath($parent) !== $parent) {
            throw new RuntimeException('Root storage instalasi tidak aman.');
        }

        $app = $storage . DIRECTORY_SEPARATOR . 'app';
        $public = $app . DIRECTORY_SEPARATOR . 'public';
        foreach ([$storage, $app, $public] as $directory) {
            if (is_link($directory)) {
                throw new RuntimeException('Root public storage tidak boleh berupa symlink.');
            }
            if (!is_dir($directory) && (!@mkdir($directory, 0750) || !is_dir($directory))) {
                throw new RuntimeException('Root public storage gagal disiapkan.');
            }
            $resolved = realpath($directory);
            if (!$resolved || $resolved !== $directory) {
                throw new RuntimeException('Root public storage tidak canonical.');
            }
        }

        return $public;
    }

    private function resolveAvatarPath(?string $avatarPath): ?string
    {
        if (
            !$avatarPath
            || str_starts_with($avatarPath, '/')
            || str_contains($avatarPath, '\\')
            || str_contains($avatarPath, "\0")
        ) {
            return null;
        }

        $segments = explode('/', $avatarPath);
        if (
            count($segments) !== 4
            || $segments[0] !== 'tenants'
            || $segments[2] !== 'avatars'
            || in_array('..', $segments, true)
            || in_array('.', $segments, true)
            || !preg_match('/^[a-f0-9-]{36}\.jpg$/i', $segments[3])
        ) {
            return null;
        }

        try {
            $namespace = $this->localNamespace();
            if ($segments[1] !== $namespace) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        $root = $this->existingPublicStorageRoot();
        if (!$root) {
            return null;
        }

        $directory = $root . DIRECTORY_SEPARATOR . 'tenants' . DIRECTORY_SEPARATOR . $namespace . DIRECTORY_SEPARATOR . 'avatars';
        $candidate = $directory . DIRECTORY_SEPARATOR . $segments[3];
        if (is_link($directory) || is_link($candidate)) {
            return null;
        }

        $resolvedDirectory = realpath($directory);
        $resolvedFile = realpath($candidate);
        if (
            !$resolvedDirectory
            || $resolvedDirectory !== $directory
            || !$resolvedFile
            || dirname($resolvedFile) !== $resolvedDirectory
            || !is_file($resolvedFile)
        ) {
            return null;
        }

        return $resolvedFile;
    }

    private function existingPublicStorageRoot(): ?string
    {
        $storage = app()->storagePath();
        $app = $storage . DIRECTORY_SEPARATOR . 'app';
        $public = $app . DIRECTORY_SEPARATOR . 'public';
        if (
            is_link($storage)
            || is_link($app)
            || is_link($public)
            || realpath(dirname($storage)) !== dirname($storage)
        ) {
            return null;
        }

        $resolvedStorage = realpath($storage);
        $resolvedApp = realpath($app);
        $resolvedPublic = realpath($public);
        if (
            !$resolvedStorage || $resolvedStorage !== $storage
            || !$resolvedApp || $resolvedApp !== $app
            || !$resolvedPublic || $resolvedPublic !== $public
            || !is_dir($resolvedPublic)
        ) {
            return null;
        }

        return $resolvedPublic;
    }

    private function deleteManagedPath(string $avatarPath, string $namespace): void
    {
        if (
            !preg_match('#^tenants/' . preg_quote($namespace, '#') . '/avatars/[a-f0-9-]{36}\.jpg$#i', $avatarPath)
            || str_contains($avatarPath, '\\')
            || str_contains($avatarPath, "\0")
        ) {
            return;
        }

        $absolutePath = $this->resolveAvatarPath($avatarPath);
        if ($absolutePath && !is_link($absolutePath)) {
            File::delete($absolutePath);
        }
    }
}
