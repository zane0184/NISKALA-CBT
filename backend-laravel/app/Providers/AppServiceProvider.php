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
        $this->app->singleton(TenantContext::class, function () {
            return new TenantContext();
        });
        $this->app->alias(TenantContext::class, 'tenant_context');
    }

    public function boot(): void
    {
        $this->ensureApplicationEncryptionKey();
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
        if (!empty(config('app.key'))) {
            return;
        }

        $environmentPath = base_path('.env');
        $examplePath = base_path('.env.example');

        if (!is_file($environmentPath) && is_file($examplePath) && is_writable(base_path())) {
            @copy($examplePath, $environmentPath);
        }

        $environment = is_file($environmentPath) && is_readable($environmentPath)
            ? file_get_contents($environmentPath)
            : false;

        if (is_string($environment)) {
            if (preg_match('/^APP_KEY=(.*)$/m', $environment, $matches) === 1) {
                $existingKey = trim($matches[1], " \\t\\n\\r\\0\\x0B\\\"'");
                if ($existingKey !== '') {
                    config(['app.key' => $existingKey]);
                    return;
                }
            }

            if (is_writable($environmentPath)) {
                $generatedKey = 'base64:' . base64_encode(random_bytes(32));
                $updatedEnvironment = preg_match('/^APP_KEY=.*$/m', $environment) === 1
                    ? preg_replace('/^APP_KEY=.*$/m', 'APP_KEY=' . $generatedKey, $environment, 1)
                    : rtrim($environment, "\\r\\n") . "\\nAPP_KEY=" . $generatedKey . "\\n";

                if (is_string($updatedEnvironment) && file_put_contents($environmentPath, $updatedEnvironment, LOCK_EX) !== false) {
                    config(['app.key' => $generatedKey]);
                    return;
                }
            }
        }

        // A stable in-memory key lets the installer render on read-only deployments.
        config(['app.key' => 'base64:' . base64_encode(hash('sha256', base_path(), true))]);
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
