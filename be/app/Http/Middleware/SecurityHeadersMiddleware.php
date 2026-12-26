<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeadersMiddleware
{
    /**
     * Handle an incoming request and attach enterprise banking security headers.
     * Aligned with OJK POJK No. 11/POJK.03/2022 and Bank Indonesia Cybersecurity standards.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Prevent clickjacking
        $response->headers->set('X-Frame-Options', 'DENY');

        // Prevent MIME-sniffing
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // Disable legacy X-XSS-Protection header per modern OWASP guidance (rely on CSP)
        $response->headers->set('X-XSS-Protection', '0');

        // Content Security Policy (strict for API, safe defaults for web/SPA)
        $csp = $request->is('api/*')
            ? "default-src 'none'; frame-ancestors 'none'; base-uri 'none'"
            : "default-src 'self'; base-uri 'self'; frame-ancestors 'none'; object-src 'none'; form-action 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self'; font-src 'self' data:; connect-src 'self' https:";
        $response->headers->set('Content-Security-Policy', $csp);

        // Referrer policy: minimize referrer leakage across cross-origins
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // Restrict sensitive browser features
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=()');

        // Strict-Transport-Security (HSTS) for SSL
        if ($request->isSecure() || app()->environment('production')) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains; preload');
        }

        // Cache control for authenticated banking screens: prevent browser caching sensitive info
        if ($request->user()) {
            $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
        }

        return $response;
    }
}
