<?php

use App\Alkio;

/*
| Alkio (painel da Somo) no Kena: é o superadmin da plataforma, em /alkio.
|
| Só as chaves que o Kena muda ficam aqui; o resto vem do pacote
| (vendor/alkio/panel/packages/laravel/config/alkio.php). Atenção: o merge é
| raso, então 'auth', 'modules' e 'public_seo' precisam estar completos.
*/
return [
    'mount' => '/alkio',
    'locale' => 'pt',

    // Login próprio do Alkio com o guard do superadmin (PlatformAdmin).
    'auth' => [
        'guard' => 'admin',
        'gates' => [
            'access' => 'alkio.access',
            'editor' => 'alkio.editor',
            'admin' => 'alkio.admin',
        ],
        'login' => 'builtin',
        'login_url' => '/alkio/login',
        'gate' => null,
        'open_when_unconfigured' => false,
        'logout_url' => '/alkio/logout',
        'logout_method' => 'post',
    ],

    // Telas do Kena dentro do Alkio (menu lateral).
    'pages' => [
        Alkio\OverviewPage::class,
        Alkio\OrganizationsPage::class,
        Alkio\EventsPage::class,
        Alkio\OrdersPage::class,
        Alkio\AuditPage::class,
        Alkio\SettingsPage::class,
    ],
    'home_page' => 'visao-geral',

    // O Kena serve o próprio robots.txt e ainda não tem sitemap pelo Alkio.
    'public_seo' => [
        'robots' => false,
        'sitemap' => false,
    ],

    // Módulos do Alkio (SEO, analytics, blog...): desligados até o site
    // ser ligado a eles. Ligar um aqui faz ele aparecer no menu.
    'modules' => [
        'site_settings' => false,
        'blog' => false,
        'portfolio' => false,
        'page_builder' => false,
        'leads' => false,
        'media' => false,
        'analytics' => false,
        'ab_testing' => false,
        'popups' => false,
        'heatmaps' => false,
        'seo_hub' => false,
        'lighthouse' => false,
        'gsc' => false,
        'content_ai' => false,
        'geo' => false,
        'audit' => false,
    ],

    // Sem campos de conteúdo por enquanto (o Kena não usa @alkio() ainda).
    'registry' => [],
];
