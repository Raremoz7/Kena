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

    // Módulos do Alkio (SEO, analytics, blog...) ligados no menu do superadmin.
    // Search Console e Content AI só com as chaves no .env.
    'modules' => [
        'site_settings' => true,
        'blog' => true,
        'portfolio' => true,
        'page_builder' => true,
        'leads' => true,
        'media' => true,
        'analytics' => true,
        'ab_testing' => true,
        'popups' => true,
        'heatmaps' => true,
        'seo_hub' => true,
        'lighthouse' => true,
        'gsc' => env('GSC_SITE_URL') !== null,
        'content_ai' => env('ALKIO_AI_KEY') !== null,
        'geo' => true,
        'audit' => true,
    ],

    // Sem campos de conteúdo por enquanto (o Kena não usa @alkio() ainda).
    'registry' => [],
];
