<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted Proxies
    |--------------------------------------------------------------------------
    |
    | Comma-separated IP addresses or CIDR ranges of the load balancers or
    | reverse proxies in front of the app. Only requests arriving from these
    | addresses may set the client IP through X-Forwarded-For, which the rate
    | limiters and the audit log rely on. Leave it empty when nothing sits in
    | front of the app, so a client cannot spoof its IP with that header.
    | Laravel Cloud detects its own proxies when this is empty.
    |
    */

    'proxies' => env('TRUSTED_PROXIES') ?: null,

];
