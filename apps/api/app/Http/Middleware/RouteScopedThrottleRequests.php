<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

class RouteScopedThrottleRequests extends ThrottleRequests
{
    /**
     * Give each actor an independent counter for each named route.
     *
     * @throws \RuntimeException
     */
    protected function resolveRequestSignature($request)
    {
        $route = $request->route();
        $routeScope = $route?->getName()
            ?: implode('|', [implode(',', $route?->methods() ?? []), $route?->uri() ?? $request->path()]);
        $workspaceScope = (string) ($route?->originalParameter('workspace') ?? 'global');

        return hash('sha256', implode('|', [
            parent::resolveRequestSignature($request),
            $route?->getDomain() ?? '',
            $routeScope,
            $workspaceScope,
        ]));
    }
}
