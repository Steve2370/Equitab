<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="description" inertia="description" content="Equitab - Plateforme de partage d'abonnements numériques. Partagez Netflix, Spotify, Disney+ et économisez jusqu'à 75%.">
        <meta name="robots" content="index, follow">
        {{-- Adresse canonique construite depuis APP_URL, pas depuis l'hôte de la
             requête : www.equitab.ca sert les mêmes pages et ne doit pas se
             déclarer canonique. --}}
        @php
            $canonicalUrl = rtrim(config('app.url'), '/').(request()->path() === '/' ? '/' : '/'.request()->path());
        @endphp
        <link rel="canonical" href="{{ $canonicalUrl }}">
        <meta property="og:type" content="website">
        <meta property="og:url" content="{{ $canonicalUrl }}">
        <meta property="og:image" content="{{ rtrim(config('app.url'), '/') }}/media/equitab-story-poster.png">
        <meta property="og:image:width" content="1200">
        <meta property="og:image:height" content="720">
        <meta property="og:site_name" content="Equitab">
        <meta property="og:title" content="Equitab - Partagez vos abonnements au Canada">
        <meta property="og:description" content="Partagez Netflix, Spotify, Disney+ et économisez jusqu'à 75%. Paiements sécurisés par Stripe.">
        <meta property="og:locale" content="fr_CA">
        <meta name="twitter:card" content="summary_large_image">
        <title inertia>Equitab</title>

        <link rel="icon" type="image/x-icon" href="/favicon.ico">
        <link rel="icon" type="image/png" sizes="96x96" href="/favicon-96x96.png">
        <link rel="apple-touch-icon" sizes="180x180" href="/apple-touch-icon.png">
        <link rel="manifest" href="/site.webmanifest">

        <script src="https://js.stripe.com/v3/" defer></script>
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700&display=swap" rel="stylesheet">
        @routes
        @vite(['resources/js/app.ts', "resources/js/Pages/{$page['component']}.vue"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
