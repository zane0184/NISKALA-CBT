<?php

namespace App\Traits;

use App\Contexts\TenantContext;
use Illuminate\Database\Eloquent\Builder;

trait TenantScoped
{
    protected static function getTenantIdFromContext(): string
    {
        /** @var TenantContext $context */
        $context = app(TenantContext::class);

        return $context->getTenantId() ?? TenantContext::resolveDefaultTenantId();
    }

    public static function bootTenantScoped(): void
    {
        static::creating(function ($model) {
            $tenantId = static::getTenantIdFromContext();

            // Always bind writes to this installation's local tenant.
            $model->tenant_id = $tenantId;
        });

        static::addGlobalScope('tenant', function (Builder $builder) {
            $tenantId = static::getTenantIdFromContext();

            $builder->where($builder->getQuery()->from . '.tenant_id', $tenantId);
        });
    }
}
