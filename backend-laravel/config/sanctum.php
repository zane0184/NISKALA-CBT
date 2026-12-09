<?php

use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Laravel\Sanctum\Http\Middleware\AuthenticateSession;
use Laravel\Sanctum\Sanctum;

return [

    /*
    |--------------------------------------------------------------------------
    | Stateful Domains
    |--------------------------------------------------------------------------
    |
    | Requests from the following domains / hosts will receive stateful API
    | authentication cookies. Typically, these should include your local
    | and production domains which access your API via a frontend SPA.
    |
    */

    'stateful' => (static function (): array {
        $officialHosts = [
            'min15jakarta.sch.id', 'niskala.min15jakarta.sch.id',
            'rdmdigital.id', 'portal.rdmdigital.id',
            'localhost', '127.0.0.1', '[::1]',
        ];
        $configured = array_filter(array_map('trim', explode(',', (string) env('SANCTUM_STATEFUL_DOMAINS', ''))));
        $appUrl = trim((string) env('APP_URL', ''));
        $appHost = $appUrl !== '' ? parse_url($appUrl, PHP_URL_HOST) : null;
        $appPort = $appUrl !== '' ? parse_url($appUrl, PHP_URL_PORT) : null;
        $candidates = array_merge($officialHosts, $configured, [
            Sanctum::currentApplicationUrlWithPort(),
            Sanctum::currentRequestHost(),
            $appHost,
            $appHost && $appPort ? $appHost.':'.$appPort : null,
        ]);
        $ports = ['443', '80', '8000', '8080'];
        $validated = [];

        foreach ($candidates as $candidate) {
            if (!is_string($candidate)) continue;
            $candidate = strtolower(trim($candidate));
            $candidate = preg_replace('#^https?://#', '', $candidate);
            $candidate = trim(explode('/', $candidate, 2)[0]);
            if ($candidate === '' || preg_match('/[\\s,\\/@]/', $candidate)) continue;

            $host = parse_url('http://'.$candidate, PHP_URL_HOST);
            $port = parse_url('http://'.$candidate, PHP_URL_PORT);
            if (!is_string($host) || $host === '') continue;

            $isLocal = in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], true);
            $isOfficial = in_array($host, $officialHosts, true);
            $isConfigured = in_array($candidate, $configured, true)
                || $candidate === $appHost
                || ($appHost && $appPort && $candidate === $appHost.':'.$appPort);
            $isIp = filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false;
            if (!$isLocal && !$isOfficial && !$isConfigured && !$isIp) continue;

            $validated[] = $host;
            if ($port !== null) $validated[] = $host.':'.$port;
            foreach ($ports as $standardPort) $validated[] = $host.':'.$standardPort;
        }

        return array_values(array_unique($validated));
    })(),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Guards
    |--------------------------------------------------------------------------
    |
    | This array contains the authentication guards that will be checked when
    | Sanctum is trying to authenticate a request. If none of these guards
    | are able to authenticate the request, Sanctum will use the bearer
    | token that's present on an incoming request for authentication.
    |
    */

    'guard' => ['web'],

    /*
    |--------------------------------------------------------------------------
    | Expiration Minutes
    |--------------------------------------------------------------------------
    |
    | This value controls the number of minutes until an issued token will be
    | considered expired. This will override any values set in the token's
    | "expires_at" attribute, but first-party sessions are not affected.
    |
    */

    'expiration' => null,

    /*
    |--------------------------------------------------------------------------
    | Token Prefix
    |--------------------------------------------------------------------------
    |
    | Sanctum can prefix new tokens in order to take advantage of numerous
    | security scanning initiatives maintained by open source platforms
    | that notify developers if they commit tokens into repositories.
    |
    | See: https://docs.github.com/en/code-security/secret-scanning/about-secret-scanning
    |
    */

    'token_prefix' => env('SANCTUM_TOKEN_PREFIX', ''),

    /*
    |--------------------------------------------------------------------------
    | Sanctum Middleware
    |--------------------------------------------------------------------------
    |
    | When authenticating your first-party SPA with Sanctum you may need to
    | customize some of the middleware Sanctum uses while processing the
    | request. You may change the middleware listed below as required.
    |
    */

    'middleware' => [
        'authenticate_session' => AuthenticateSession::class,
        'encrypt_cookies' => EncryptCookies::class,
        'validate_csrf_token' => ValidateCsrfToken::class,
    ],

];
