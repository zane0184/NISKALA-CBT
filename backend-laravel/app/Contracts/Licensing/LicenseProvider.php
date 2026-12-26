<?php

namespace App\Contracts\Licensing;

/**
 * Stable licensing boundary for standalone installations and future publisher
 * integration. This is a contract only; no publisher endpoint client is bound
 * or implemented by this interface.
 */
interface LicenseProvider
{
    /**
     * Return the configured operating mode: local, staging, or publisher.
     */
    public function mode(): LicenseMode;

    /**
     * Validate the local installation identity and mode-specific entitlement.
     *
     * @return array{
     *   status: string,
     *   allowed: bool,
     *   installation_id?: string|null,
     *   expires_at?: string|null,
     *   reason?: string|null
     * }
     */
    public function verifyInstallation(array $context): array;

    /**
     * Validate whether a release may be applied to this installation.
     *
     * @return array{
     *   status: string,
     *   allowed: bool,
     *   release_id?: string|null,
     *   sha256?: string|null,
     *   reason?: string|null
     * }
     */
    public function verifyUpdate(array $context): array;
}
