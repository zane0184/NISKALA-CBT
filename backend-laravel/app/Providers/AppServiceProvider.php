<?php

namespace App\Providers;

use App\Contexts\TenantContext;
use App\Models\SchoolProfile;
use App\Models\Tenant;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Illuminate\Auth\Events\Authenticated;
use App\Policies\ReportPolicy;
use App\Policies\QuestionPolicy;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->ensureApplicationEncryptionKey();

        $this->app->singleton(TenantContext::class, function () {
            return new TenantContext();
        });
        $this->app->alias(TenantContext::class, 'tenant_context');
    }

    public function boot(): void
    {
        // Register both Livewire endpoints on Laravel's web stack. This preserves
        // sessions/CSRF and lets trusted Cloudflare/Nginx proxy headers drive HTTPS.
        Livewire::setScriptRoute(function ($handle) {
            return Route::get('/livewire/livewire.js', $handle)
                ->middleware(['web'])
                ->name('livewire.asset');
        });

        Livewire::setUpdateRoute(function ($handle) {
            return Route::post('/livewire/update', $handle)
                ->middleware(['web'])
                ->name('livewire.update');
        });

        // LoadConfiguration has completed before providers boot. Resolve installer
        // secrets here as well as in register(), so cached config and PHP
        // variables_order settings cannot leave encryption/session middleware
        // without the values on a fresh extraction.
        if (empty(config('app.key'))) {
            $resolvedKey = $_ENV['APP_KEY'] ?? $_SERVER['APP_KEY'] ?? getenv('APP_KEY') ?: '';

            if (!is_string($resolvedKey) || trim($resolvedKey) === '') {
                $environmentPath = base_path('.env');
                if (is_file($environmentPath) && is_readable($environmentPath)) {
                    $environmentContents = file_get_contents($environmentPath);
                    if (is_string($environmentContents)
                        && preg_match('/^APP_KEY=(.*)$/m', $environmentContents, $matches) === 1) {
                        $resolvedKey = trim($matches[1], " \t\n\r\0\x0B\"'");
                    }
                }
            }

            if (!is_string($resolvedKey) || trim($resolvedKey) === '') {
                $resolvedKey = 'base64:' . base64_encode(hash('sha256', base_path(), true));
            }

            config(['app.key' => $resolvedKey]);
        }

        if (empty(config('cbt.installer_bootstrap_token'))) {
            $resolvedToken = $_ENV['CBT_INSTALLER_BOOTSTRAP_TOKEN']
                ?? $_SERVER['CBT_INSTALLER_BOOTSTRAP_TOKEN']
                ?? getenv('CBT_INSTALLER_BOOTSTRAP_TOKEN')
                ?: '';

            if (!is_string($resolvedToken) || trim($resolvedToken) === '') {
                $environmentPath = base_path('.env');
                if (is_file($environmentPath) && is_readable($environmentPath)) {
                    $environmentContents = file_get_contents($environmentPath);
                    if (is_string($environmentContents)
                        && preg_match('/^CBT_INSTALLER_BOOTSTRAP_TOKEN=(.*)$/m', $environmentContents, $matches) === 1) {
                        $resolvedToken = trim($matches[1], " \t\n\r\0\x0B\"'");
                    }
                }
            }

            if (is_string($resolvedToken) && trim($resolvedToken) !== '') {
                config(['cbt.installer_bootstrap_token' => trim($resolvedToken)]);
            }
        }

        $installerStatePath = storage_path('app/private/installer-state.json');
        $installerState = is_file($installerStatePath)
            ? json_decode((string) @file_get_contents($installerStatePath), true)
            : null;
        $installerLocked = is_file(storage_path('installed.lock'))
            || config('app.installed') === true
            || (($installerState['state'] ?? null) === 'LOCKED');

        if (!$installerLocked) {
            config(['session.driver' => 'file', 'cache.default' => 'file']);
        }

        $this->applySchoolTimezone();

        Event::listen(Authenticated::class, function ($event) {
            if (!$event->user) {
                return;
            }

            $context = app(TenantContext::class);
            $userTenantId = (string) ($event->user->tenant_id ?? '');

            // The reserved system identity is the only permitted context override.
            if ($userTenantId === Tenant::SYSTEM_TENANT_ID) {
                $context->setTenantId(Tenant::SYSTEM_TENANT_ID);
                return;
            }

            // Regular users always inherit the active local installation tenant.
            $context->setTenantId(TenantContext::resolveDefaultTenantId());
        });

        Gate::policy(\App\Models\User::class, ReportPolicy::class);
        Gate::policy(\App\Models\Subject::class, ReportPolicy::class);
        Gate::policy(\App\Models\Question::class, QuestionPolicy::class);

        Gate::define('viewExamResults', function ($user, ...$args) {
            $exam = collect($args)->flatten()->first(fn($a) => $a instanceof \App\Models\Exam);
            return app(ReportPolicy::class)->viewExamResults($user, $exam);
        });
        Gate::define('viewStudentResults', function ($user, ...$args) {
            $student = collect($args)->flatten()->first(fn($a) => $a instanceof \App\Models\User);
            return app(ReportPolicy::class)->viewStudentResults($user, $student ?? $user);
        });
        Gate::define('viewSubjectResults', function ($user, ...$args) {
            $subject = collect($args)->flatten()->first(fn($a) => $a instanceof \App\Models\Subject);
            return app(ReportPolicy::class)->viewSubjectResults($user, $subject);
        });
    }

    private function ensureApplicationEncryptionKey(): void
    {
        $rootPath = dirname(__DIR__, 2);
        $environmentPath = $rootPath . '/.env';
        $examplePath = $rootPath . '/.env.example';

        if (!is_file($environmentPath)) {
            if (is_file($examplePath) && is_readable($examplePath)) {
                @copy($examplePath, $environmentPath);
            }

            if (!is_file($environmentPath)) {
                $template = implode("\n", [
                    'APP_NAME=NISKALA-CBT',
                    'APP_ENV=production',
                    'APP_KEY=',
                    'APP_DEBUG=false',
                    'SESSION_DRIVER=file',
                    'CACHE_STORE=file',
                    '',
                ]);
                @file_put_contents($environmentPath, $template, LOCK_EX);
            }
        }

        if (is_file($environmentPath) && is_readable($environmentPath)) {
            $environmentDefaults = @file_get_contents($environmentPath);
            if (is_string($environmentDefaults)) {
                foreach (['SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file'] as $name => $value) {
                    $pattern = '/^' . preg_quote($name, '/') . '=.*/m';
                    if (preg_match($pattern, $environmentDefaults) === 1) {
                        $environmentDefaults = preg_replace($pattern, $name . '=' . $value, $environmentDefaults, 1) ?? $environmentDefaults;
                    } else {
                        $environmentDefaults = rtrim($environmentDefaults) . PHP_EOL . $name . '=' . $value . PHP_EOL;
                    }
                }
                @file_put_contents($environmentPath, $environmentDefaults, LOCK_EX);
            }
        }

        $environment = is_file($environmentPath) && is_readable($environmentPath)
            ? file_get_contents($environmentPath)
            : false;

        $readEnvironmentValue = static function (string $name, string $contents): string {
            $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
            if (is_string($value) && trim($value) !== '') {
                return trim($value, " \t\n\r\0\x0B\"'");
            }

            if (preg_match('/^' . preg_quote($name, '/') . '=(.*)$/m', $contents, $matches) === 1) {
                return trim($matches[1], " \t\n\r\0\x0B\"'");
            }

            return '';
        };

        $contents = is_string($environment) ? $environment : '';
        $runtimeKey = $readEnvironmentValue('APP_KEY', $contents);
        $runtimeToken = $readEnvironmentValue('CBT_INSTALLER_BOOTSTRAP_TOKEN', $contents);

        if ($runtimeKey === '') {
            $runtimeKey = 'base64:' . base64_encode(random_bytes(32));
        }

        if (preg_match('/^[a-f0-9]{40}$/i', $runtimeToken) !== 1) {
            $runtimeToken = bin2hex(random_bytes(20));
        }

        if (is_file($environmentPath) && is_writable($environmentPath)) {
            foreach ([
                'APP_KEY' => $runtimeKey,
                'CBT_INSTALLER_BOOTSTRAP_TOKEN' => $runtimeToken,
            ] as $name => $value) {
                $line = $name . '=' . $value;
                $pattern = '/^' . preg_quote($name, '/') . '=.*$/m';
                if (preg_match($pattern, $contents) === 1) {
                    $contents = preg_replace($pattern, $line, $contents, 1) ?? $contents;
                } else {
                    $contents = rtrim($contents, "\r\n") . "\n" . $line . "\n";
                }
            }

            @file_put_contents($environmentPath, $contents, LOCK_EX);
        }

        foreach ([
            'APP_KEY' => $runtimeKey,
            'CBT_INSTALLER_BOOTSTRAP_TOKEN' => $runtimeToken,
        ] as $name => $value) {
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
            putenv($name . '=' . $value);
        }

        if ($this->app->bound('config')) {
            $this->app['config']->set([
                'app.key' => $runtimeKey,
                'installer.bootstrap_token' => $runtimeToken,
            ]);
        }
    }

    private function applySchoolTimezone(): void
    {
        $timezone = SchoolProfile::TIMEZONE_WIB;

        try {
            if (Schema::hasTable('school_profiles') && Schema::hasColumn('school_profiles', 'timezone')) {
                $storedTimezone = SchoolProfile::query()
                    ->where('status', 'ACTIVE')
                    ->value('timezone');

                if (is_string($storedTimezone) && in_array($storedTimezone, SchoolProfile::ALLOWED_TIMEZONES, true)) {
                    $timezone = $storedTimezone;
                }
            }
        } catch (\Throwable) {
            // Keep the safe WIB default during installation, migrations, and isolated tests.
        }

        config(['app.timezone' => $timezone]);
        date_default_timezone_set($timezone);

        try {
            if (DB::connection()->getDriverName() === 'mysql') {
                $offset = match ($timezone) {
                    SchoolProfile::TIMEZONE_WITA => '+08:00',
                    SchoolProfile::TIMEZONE_WIT => '+09:00',
                    default => '+07:00',
                };
                DB::statement('SET time_zone = ?', [$offset]);
            }
        } catch (\Throwable) {
            // MySQL session timezone is supplementary; PHP/Laravel timezone remains authoritative.
        }
    }
}