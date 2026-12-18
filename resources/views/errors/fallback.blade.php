{{--
    Page d'erreur de secours : utilisée seulement si la page d'erreur normale (Inertia) ne peut pas s'afficher,
    par exemple quand la base de données ou les fichiers compilés sont indisponibles.
    Autonome : aucun fichier Vite, aucune requête, aucun JavaScript. Même illustration et mêmes textes que Pages/Error.vue.
--}}
@php
    $status = (int) ($status ?? 500);
    $pages = [
        404 => ['Erreur 404', 'Il manque', 'une part.', 'La page que vous cherchez n’existe pas ou a été déplacée. Le reste d’Equitab, lui, est bien là.', '404'],
        500 => ['Erreur 500', 'Un petit pépin', 'de notre côté.', 'Ce n’est pas vous, c’est nous. Réessayez dans un instant. Si le problème continue, écrivez-nous à support@equitab.ca.', '500'],
        503 => ['Maintenance', 'On peaufine', 'Equitab.', 'Le site est en maintenance pour quelques minutes. Merci de votre patience.', '500'],
    ];
    [$eyebrow, $title, $accent, $description, $art] = $pages[$status] ?? $pages[500];
    $artFile = resource_path("svg/errors/{$art}.svg");
    $retry = request()->isMethod('GET') ? request()->getRequestUri() : '/';
@endphp
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $eyebrow }} - Equitab</title>
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600&display=swap" rel="stylesheet">
    <style>
        *{box-sizing:border-box;margin:0}
        body{min-height:100vh;display:flex;flex-direction:column;background:#f6f8f6;color:#303b37;font-family:Montserrat,ui-sans-serif,system-ui,sans-serif;-webkit-font-smoothing:antialiased}
        .wrap{width:min(1180px,calc(100% - 48px));margin-inline:auto}
        header{padding-top:28px}
        header a{display:inline-block}
        header img{width:156px;height:auto;display:block}
        main{flex:1;display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.08fr);align-items:center;gap:clamp(32px,6vw,88px);padding-block:40px}
        .eyebrow{display:inline-flex;align-items:center;gap:9px;font-size:11px;font-weight:700;letter-spacing:.15em;text-transform:uppercase;color:#187a57}
        .eyebrow span{width:7px;height:7px;border-radius:50%;background:#35af7f}
        h1{margin-top:18px;font-size:clamp(40px,5.2vw,68px);font-weight:500;letter-spacing:-.055em;line-height:1.08}
        h1 em{display:block;font-family:Georgia,serif;font-weight:400;letter-spacing:-.035em;color:#187a57}
        p.text{max-width:460px;margin-top:22px;font-size:16px;line-height:1.65;color:#686b70}
        .actions{display:flex;flex-wrap:wrap;gap:12px 14px;margin-top:34px}
        .btn{display:inline-flex;align-items:center;justify-content:center;min-height:48px;padding:12px 22px;border-radius:28px;border:1px solid transparent;background:#187a57;color:#fff;font-size:13px;font-weight:600;text-decoration:none}
        .btn:hover{background:#126344}
        .btn.secondary{background:transparent;border-color:#dce5df;color:#303b37}
        .btn.secondary:hover{background:#eaf5ef}
        .btn:focus-visible{outline:2px solid #187a57;outline-offset:3px}
        .art{border-radius:32px;background:#e4ece7;overflow:hidden}
        .art svg{display:block;width:100%;height:auto}
        .art [id$="-bg"]{fill:transparent}
        footer{padding-bottom:28px;font-size:13px;color:#686b70}
        footer a{color:#187a57;font-weight:600}
        @media (prefers-reduced-motion:no-preference){
            .art #e4-float,.art #e5-float{animation:bob 3.2s ease-in-out infinite}
            .art #e4-float2,.art #e5-float2{animation:bob 4.4s ease-in-out -1.2s infinite}
            .art #e5-part-0{animation:bob 3.6s ease-in-out -.6s infinite}
            .art [id$="-spark"] path{transform-box:fill-box;transform-origin:center;animation:twinkle 2.2s ease-in-out infinite}
            .art [id$="-spark"] path:nth-child(2){animation-delay:-.8s}
            .art [id$="-spark"] path:nth-child(3){animation-delay:-1.5s}
        }
        @keyframes bob{0%,100%{transform:translateY(0)}50%{transform:translateY(-9px)}}
        @keyframes twinkle{0%,100%{transform:scale(1)}50%{transform:scale(.5)}}
        @media (max-width:860px){main{grid-template-columns:1fr;gap:28px;padding-block:24px 32px}.art{order:-1;border-radius:24px}.actions .btn{flex:1 1 auto}}
    </style>
</head>
<body>
    <header class="wrap"><a href="/" aria-label="Equitab - accueil"><img src="/Images/EquitabLogo.svg" alt="Equitab" width="1707" height="397"></a></header>
    <main class="wrap">
        <section>
            <p class="eyebrow"><span aria-hidden="true"></span>{{ $eyebrow }}</p>
            <h1>{{ $title }} <em>{{ $accent }}</em></h1>
            <p class="text">{{ $description }}</p>
            <div class="actions">
                @if ($status === 404)
                    <a class="btn" href="/">Retour à l’accueil</a>
                    <a class="btn secondary" href="/services">Voir les services</a>
                @else
                    <a class="btn" href="{{ $retry }}">Réessayer</a>
                    <a class="btn secondary" href="/">Retour à l’accueil</a>
                @endif
            </div>
        </section>
        @if (is_readable($artFile))
            <div class="art" aria-hidden="true">{!! file_get_contents($artFile) !!}</div>
        @endif
    </main>
    <footer class="wrap">Une question ? <a href="mailto:support@equitab.ca">support@equitab.ca</a></footer>
</body>
</html>
