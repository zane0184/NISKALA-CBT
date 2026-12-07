<?php

namespace App\Traits;

use App\Contexts\TenantContext;
use App\Models\AcademicYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

trait PortalAcademicPeriodVisibility
{
    public static function bootPortalAcademicPeriodVisibility(): void
    {
        static::addGlobalScope('portal_academic_period_visibility', function (Builder $builder): void {
            $user = auth()->user();

            if (!$user || !$user->hasExactlyOneOfRoles(['GURU', 'SISWA'])) {
                return;
            }

            $tenantId = app(TenantContext::class)->getTenantId()
                ?? TenantContext::resolveDefaultTenantId();

            if (!$tenantId) {
                $builder->whereRaw('1 = 0');
                return;
            }

            $activeYear = DB::table('academic_years')
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->first(['id', 'name']);

            $activeYearStart = self::academicYearStart($activeYear->name ?? null);

            if (static::class === AcademicYear::class) {
                if (!$activeYear) {
                    $builder->whereRaw('1 = 0');
                    return;
                }

                $builder->where(function (Builder $query) use ($activeYear, $activeYearStart): void {
                    $query->where('academic_years.id', $activeYear->id);

                    if ($activeYearStart !== null) {
                        $query->orWhereRaw(
                            "CAST(SUBSTRING_INDEX(TRIM(academic_years.name), '/', 1) AS UNSIGNED) < ?",
                            [$activeYearStart]
                        );
                    }
                });

                return;
            }

            $builder->where(function (Builder $query) use ($activeYear, $activeYearStart, $tenantId): void {
                if ($activeYearStart !== null) {
                    $query->whereHas('academicYear', function (Builder $yearQuery) use ($activeYearStart): void {
                        $yearQuery->whereRaw(
                            "CAST(SUBSTRING_INDEX(TRIM(academic_years.name), '/', 1) AS UNSIGNED) < ?",
                            [$activeYearStart]
                        );
                    });
                }

                if (!$activeYear) {
                    if ($activeYearStart === null) {
                        $query->whereRaw('1 = 0');
                    }

                    return;
                }

                $activeTerm = DB::table('semesters')
                    ->where('tenant_id', $tenantId)
                    ->where('academic_year_id', $activeYear->id)
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->orderByDesc('created_at')
                    ->value('term');

                $activeTermOrder = self::semesterTermOrder($activeTerm);

                $query->orWhere(function (Builder $currentYearQuery) use ($activeYear, $activeTermOrder): void {
                    $currentYearQuery->where('semesters.academic_year_id', $activeYear->id);

                    if ($activeTermOrder === null) {
                        $currentYearQuery->where('semesters.is_active', true);
                        return;
                    }

                    $currentYearQuery->where(function (Builder $termQuery) use ($activeTermOrder): void {
                        $termQuery->where('semesters.is_active', true);

                        if ($activeTermOrder > 1) {
                            $termQuery->orWhereRaw(
                                "(CASE
                                    WHEN UPPER(semesters.term) LIKE '%GANJIL%'
                                      OR UPPER(semesters.term) LIKE '%ODD%'
                                      OR TRIM(semesters.term) IN ('1', 'I', 'SEMESTER 1', 'SEMESTER_1') THEN 1
                                    WHEN UPPER(semesters.term) LIKE '%GENAP%'
                                      OR UPPER(semesters.term) LIKE '%EVEN%'
                                      OR TRIM(semesters.term) IN ('2', 'II', 'SEMESTER 2', 'SEMESTER_2') THEN 2
                                    ELSE 99
                                END) < ?",
                                [$activeTermOrder]
                            );
                        }
                    });
                });
            });
        });
    }

    private static function academicYearStart(?string $name): ?int
    {
        if (!is_string($name) || !preg_match('/(\d{4})\s*\/\s*\d{4}/', $name, $matches)) {
            return null;
        }

        return (int) $matches[1];
    }

    private static function semesterTermOrder(?string $term): ?int
    {
        $value = strtoupper(str_replace([' ', '-', '_'], '', trim((string) $term)));

        if ($value === '') {
            return null;
        }

        if (str_contains($value, 'GANJIL') || str_contains($value, 'ODD')
            || in_array($value, ['1', 'I', 'SEMESTER1'], true)) {
            return 1;
        }

        if (str_contains($value, 'GENAP') || str_contains($value, 'EVEN')
            || in_array($value, ['2', 'II', 'SEMESTER2'], true)) {
            return 2;
        }

        return null;
    }
}
