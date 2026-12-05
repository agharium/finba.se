<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class RejectTenantQuery
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->query->has('tenant'), 400);

        // Discard destinations saved before tenant IDs were removed from panel URLs.
        $intended = $request->session()->get('url.intended');
        if (is_string($intended)) {
            parse_str(parse_url($intended, PHP_URL_QUERY) ?: '', $query);
            if (array_key_exists('tenant', $query)) {
                $request->session()->forget('url.intended');
            }
        }

        return $next($request);
    }
}
