<?php

namespace App\Http\Middleware;

use App\Contexts\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class IdentifyTenant
{
    public function __construct(protected TenantContext $tenantContext)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        // Every request in this standalone installation uses its local tenant.
        // Do not require a tenant header, authenticated tenant claim, or role
        // check here; authorization remains the responsibility of its policies.
        $this->tenantContext->setTenantId(TenantContext::resolveDefaultTenantId());

        return $next($request);
    }
}
