<?php

return [
    /*
    | Proxys dont on accepte les en-têtes X-Forwarded-* (IP du visiteur, HTTPS).
    | Vide par défaut : Nginx parle directement à PHP-FPM et transmet la vraie IP.
    | Si un proxy est placé devant Nginx (Cloudflare, répartiteur de charge),
    | listez ses adresses (séparées par des virgules), sinon toutes les limites
    | par IP (connexion, inscription) seraient partagées par tous les visiteurs.
    | Ne mettez « * » que si PHP-FPM n'est joignable que par ce proxy.
    */
    'proxies' => env('TRUSTED_PROXIES') ?: null,
];
