<?php

namespace App\Contracts\Licensing;

/**
 * Licensing mode contract. Publisher mode is reserved for a future provider;
 * this enum does not create endpoints, credentials, or signing keys.
 */
enum LicenseMode: string
{
    case Local = 'local';
    case Staging = 'staging';
    case Publisher = 'publisher';
}
