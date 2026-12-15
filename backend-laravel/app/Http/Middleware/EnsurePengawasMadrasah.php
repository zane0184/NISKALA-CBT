<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePengawasMadrasah
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(
            $request->user()?->hasExactlyOneOfRoles(['PENGAWAS_MADRASAH']),
            403
        );

        return $next($request);
    }
}
