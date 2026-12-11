<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies;

/**
 * Proxy tepercaya dari config('app.trusted_proxies') (env TRUSTED_PROXIES), dibaca per request.
 * Bawaan '*' mempertahankan perilaku sebelumnya (hosting di balik load balancer). Di produksi
 * yang dapat dijangkau langsung oleh klien, isi daftar IP/CIDR proxy agar header X-Forwarded-*
 * (IP klien untuk rate limit, skema HTTPS) tidak dapat dipalsukan.
 */
class TrustConfiguredProxies extends TrustProxies
{
    protected function proxies()
    {
        $value = trim((string) config('app.trusted_proxies', '*'));
        if ($value === '*' || $value === '**') {
            return $value;
        }
        $list = array_values(array_filter(array_map('trim', explode(',', $value))));

        return $list === [] ? null : $list;
    }
}
