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
