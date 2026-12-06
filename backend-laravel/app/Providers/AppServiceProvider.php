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
        $environmentPath = base_path('.env');
        $examplePath = base_path('.env.example');

        if (!is_file($environmentPath) && is_file($examplePath) && is_writable(base_path())) {
            @copy($examplePath, $environmentPath);
        }

        $environment = is_file($environmentPath) && is_readable($environmentPath)
            ? file_get_contents($environmentPath)
            : false;

        $runtimeKey = is_string(config('app.key')) ? (string) config('app.key') : '';
        $runtimeToken = is_string(config('installer.bootstrap_token'))
            ? trim((string) config('installer.bootstrap_token'))
            : '';

        if (is_string($environment)) {
            if (preg_match('/^APP_KEY=(.*)$/m', $environment, $matches) === 1) {
                $fileKey = trim($matches[1], " \\t\\n\\r\\0\\x0B\\\"'");
                if ($runtimeKey === '' && $fileKey !== '') {
                    $runtimeKey = $fileKey;
                }
            }

            if (preg_match('/^CBT_INSTALLER_BOOTSTRAP_TOKEN=(.*)$/m', $environment, $matches) === 1) {
                $fileToken = trim($matches[1], " \\t\\n\\r\\0\\x0B\\\"'");
                if ($runtimeToken === '' && preg_match('/^[a-f0-9]{40}$/i', $fileToken) === 1) {
                    $runtimeToken = $fileToken;
                }
            }

            if (is_writable($environmentPath)) {
                $runtimeKey = $runtimeKey !== '' ? $runtimeKey : 'base64:' . base64_encode(random_bytes(32));
                $runtimeToken = preg_match('/^[a-f0-9]{40}$/i', $runtimeToken) === 1
                    ? $runtimeToken
                    : bin2hex(random_bytes(20));

                $updatedEnvironment = $environment;
                foreach ([
                    'APP_KEY' => $runtimeKey,
                    'CBT_INSTALLER_BOOTSTRAP_TOKEN' => $runtimeToken,
                ] as $name => $value) {
                    $line = $name . '=' . $value;
                    if (preg_match('/^' . preg_quote($name, '/') . '=.*$/m', $updatedEnvironment) === 1) {
                        $updatedEnvironment = preg_replace('/^' . preg_quote($name, '/') . '=.*$/m', $line, $updatedEnvironment, 1) ?? $updatedEnvironment;
                    } else {
                        $updatedEnvironment = rtrim($updatedEnvironment, "\\r\\n") . "\\n" . $line . "\\n";
                    }
                }

                if (file_put_contents($environmentPath, $updatedEnvironment, LOCK_EX) !== false) {
                    config([
                        'app.key' => $runtimeKey,
                        'installer.bootstrap_token' => $runtimeToken,
                    ]);
                    return;
                }
            }
        }

        if ($runtimeKey === '') {
            $runtimeKey = 'base64:' . base64_encode(hash('sha256', base_path(), true));
        }
        if (preg_match('/^[a-f0-9]{40}$/i', $runtimeToken) !== 1) {
            $runtimeToken = bin2hex(random_bytes(20));
        }

        config([
            'app.key' => $runtimeKey,
            'installer.bootstrap_token' => $runtimeToken,
        ]);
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
        } catch (\\Throwable) {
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
        } catch (\\Throwable) {
            // MySQL session timezone is supplementary; PHP/Laravel timezone remains authoritative.
        }
    }
}
