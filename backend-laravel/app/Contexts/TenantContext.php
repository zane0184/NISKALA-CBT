<?php

namespace App\Contexts;

use App\Models\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class TenantContext
{
    private ?string $tenantId = null;
    private static ?TenantContext $instance = null;

    public function __construct()
    {
        static::$instance = $this;
    }

    public static function getInstance(): ?TenantContext
    {
        return static::$instance;
    }

    public static function resetInstance(): void
    {
        static::$instance = null;
    }

    /**
     * Resolve the active madrasah tenant for this standalone installation.
     *
     * The reserved system tenant is never a local installation tenant. If
     * only that row (or no rows) exists, create a conservative local default.
     * Existing inactive local rows are not silently reactivated or bypassed.
     */
    public static function resolveDefaultTenantId(): string
    {
        if (!Schema::hasTable('tenants')) {
            throw new RuntimeException(
                'The tenants table is not available. Run the installation migrations before resolving the local tenant context.'
            );
        }

        $existingId = static::findActiveLocalTenantId();

        if ($existingId !== null) {
            return $existingId;
        }

        if (static::hasAnyLocalTenant()) {
            throw new RuntimeException(
                'No active local madrasah tenant exists. An inactive local tenant was found; explicit recovery is required.'
            );
        }

        return DB::transaction(function (): string {
            $existingId = static::findActiveLocalTenantId(true);

            if ($existingId !== null) {
                return $existingId;
            }

            if (static::hasAnyLocalTenant(true)) {
                throw new RuntimeException(
                    'No active local madrasah tenant exists. An inactive local tenant was found; explicit recovery is required.'
                );
            }

            $columns = Schema::getColumns('tenants');
            $insert = [];
            $unresolvedRequiredColumns = [];

            foreach ($columns as $column) {
                $name = $column['name'];
                $type = strtolower((string) ($column['type'] ?? ''));
                $nullable = (bool) ($column['nullable'] ?? false);
                $hasDefault = array_key_exists('default', $column) && $column['default'] !== null;
                $autoIncrement = (bool) ($column['auto_increment'] ?? false);

                if ($autoIncrement) {
                    continue;
                }

                if (in_array($name, ['id', 'uuid'], true)) {
                    if (str_contains($type, 'char') || str_contains($type, 'text') || str_contains($type, 'uuid')) {
                        $insert[$name] = (string) Str::uuid();
                    } elseif (!$nullable && !$hasDefault) {
                        $unresolvedRequiredColumns[] = $name;
                    }
                    continue;
                }

                if (in_array($name, ['name', 'display_name'], true)) {
                    $insert[$name] = 'Default Local Madrasah';
                    continue;
                }

                if ($name === 'code') {
                    $insert[$name] = 'DEFAULT_LOCAL';
                    continue;
                }

                if ($name === 'slug') {
                    $insert[$name] = 'default-local-madrasah';
                    continue;
                }

                if ($name === 'status') {
                    $insert[$name] = 'active';
                    continue;
                }

                if ($name === 'is_active') {
                    $insert[$name] = true;
                    continue;
                }

                if (in_array($name, ['created_at', 'updated_at'], true)) {
                    $insert[$name] = now();
                    continue;
                }

                if ($nullable || $hasDefault) {
                    continue;
                }

                $unresolvedRequiredColumns[] = $name;
            }

            if ($unresolvedRequiredColumns !== []) {
                throw new RuntimeException(
                    'Cannot safely create the Default Local Madrasah Tenant; required tenant columns need explicit schema handling: '
                    . implode(', ', $unresolvedRequiredColumns)
                );
            }

            try {
                DB::table('tenants')->insert($insert);
            } catch (QueryException $exception) {
                // A concurrent worker may have created the local tenant.
                $concurrentId = static::findActiveLocalTenantId();

                if ($concurrentId !== null) {
                    return $concurrentId;
                }

                throw $exception;
            }

            $createdId = static::findActiveLocalTenantId();

            if ($createdId === null) {
                throw new RuntimeException('Default Local Madrasah Tenant creation did not produce an active local tenant ID.');
            }

            return $createdId;
        });
    }

    /**
     * Find an active local tenant, excluding the reserved system tenant.
     */
    private static function findActiveLocalTenantId(bool $lockForUpdate = false): ?string
    {
        $query = DB::table('tenants')
            ->where('id', '<>', Tenant::SYSTEM_TENANT_ID);

        if (Schema::hasColumn('tenants', 'is_active')) {
            $query->where('is_active', true);
        }

        if (Schema::hasColumn('tenants', 'status')) {
            $query->whereRaw('LOWER(status) = ?', ['active']);
        }

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $id = $query->orderBy('id')->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * Detect local tenant rows even when they are inactive.
     */
    private static function hasAnyLocalTenant(bool $lockForUpdate = false): bool
    {
        $query = DB::table('tenants')
            ->where('id', '<>', Tenant::SYSTEM_TENANT_ID);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->exists();
    }

    public function setTenantId(?string $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    public function getTenantId(): ?string
    {
        if ($this->tenantId === null) {
            $this->tenantId = static::resolveDefaultTenantId();
        }

        return $this->tenantId;
    }
}
