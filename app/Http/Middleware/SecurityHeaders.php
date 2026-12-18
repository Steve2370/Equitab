<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * En-tête de sécurité absent de docker/nginx/default.conf. Nginx pose déjà
 * X-Frame-Options, X-Content-Type-Options, Referrer-Policy et
 * Permissions-Policy avec « always » (et HSTS côté certbot) : les répéter ici
 * les doublerait, et un X-Frame-Options en double est ignoré par les navigateurs.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Personne ne doit pouvoir afficher Equitab dans un cadre d'un autre
        // site (clickjacking). Équivalent moderne de X-Frame-Options.
        if (! $response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', "frame-ancestors 'self'");
        }

        return $response;
    }
}
