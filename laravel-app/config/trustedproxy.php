<?php

/*
|--------------------------------------------------------------------------
| Trusted proxies
|--------------------------------------------------------------------------
|
| Behind a load balancer / ingress every request arrives from the proxy's
| address. Unless the proxy is trusted, $request->ip() is that address for
| every user: per-IP rate limits (login, register) then throttle everyone at
| once, and audit IPs are wrong. Trusted, Laravel reads the client address
| (and https scheme) from X-Forwarded-*.
|
| TRUSTED_PROXIES: comma separated IPs / CIDRs of the proxies directly in front
| of PHP (e.g. the cluster pod CIDR "10.0.0.0/8"), or "*" when PHP-FPM is only
| reachable through the proxy (the case in docker-compose and in the pod,
| where FPM listens on localhost behind the nginx sidecar). Unset = trust none.
|
| Read by Illuminate\Http\Middleware\TrustProxies (config-cache safe).
|
*/

$proxies = trim((string) env('TRUSTED_PROXIES', ''));

return [

    'proxies' => match ($proxies) {
        '' => null,
        '*', '**' => $proxies,
        default => array_values(array_filter(array_map('trim', explode(',', $proxies)))),
    },

];
