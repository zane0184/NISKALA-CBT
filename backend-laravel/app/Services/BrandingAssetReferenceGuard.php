<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class BrandingAssetReferenceGuard
{
    private const COLUMNS = ['logo_path', 'document_logo_path', 'favicon_path'];

    /**
     * Return true if any retained school or legacy installation record still
     * references this managed asset path. Soft-deleted rows are intentionally
     * included because deletion is not a retention-policy decision.
     */
    public function isReferenced(string $relativePath): bool
    {
        if ($relativePath === '') {
            return false;
        }

        foreach (['tenants', 'school_profiles'] as $table) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $columns = array_values(array_filter(
                self::COLUMNS,
                static fn (string $column): bool => Schema::hasColumn($table, $column),
            ));

            if ($columns === []) {
                continue;
            }

            $query = DB::table($table)->where(function ($builder) use ($columns, $relativePath): void {
                foreach ($columns as $column) {
                    $builder->orWhere($column, $relativePath);
                }
            });

            if ($query->exists()) {
                return true;
            }
        }

        return false;
    }
}
