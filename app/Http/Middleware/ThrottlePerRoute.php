<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * Laravel keys an unnamed `throttle:N,M` by user or IP only, so every throttled route
 * shared one counter: ten loads of one page used up the login limit. Each route gets its own.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        return sha1(parent::resolveRequestSignature($request).'|'.$request->method().' '.$request->route()?->uri());
    }
}
