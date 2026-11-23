<?php

namespace KeypointSolutions\LaravelVox\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use KeypointSolutions\LaravelVox\Support\VoxRuntimeLimits;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dashboard pages read whole translation sets, so they get the same memory and time as Vox writes.
 */
class EnsureVoxRuntimeLimits
{
    public function __construct(private VoxRuntimeLimits $limits) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->limits->ensure();

        return $next($request);
    }
}
