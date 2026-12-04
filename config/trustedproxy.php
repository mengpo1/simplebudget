<?php

/*
 * Reverse proxies whose X-Forwarded-* headers are believed (scheme, host, client address).
 * None by default: a client that reaches the application directly must not choose the address it is
 * seen under (sign-in throttling), nor its scheme or host. TRUSTED_PROXIES holds the address of the
 * reverse proxy, or the network it is on, separated by commas ("172.18.0.1", "10.0.0.0/8, 127.0.0.1").
 * Read by the framework's TrustProxies middleware.
 */
return [

    'proxies' => env('TRUSTED_PROXIES'),

];
