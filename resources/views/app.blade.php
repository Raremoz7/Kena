<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" >
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        {{-- Equivalente hex de --bg (oklch(0.975 0.006 75)): pinta a barra do navegador no mobile. --}}
        <meta name="theme-color" content="#f9f6f2">

        {{-- Tema claro é o padrão. A paleta escura segue disponível pela classe .dark
             (veja resources/css/app.css). O fundo inline evita flash antes do CSS carregar. --}}
        <style>
            html {
                color-scheme: light;
                background-color: oklch(0.975 0.006 75);
            }
        </style>

        <meta name="description" content="Kena: ingressos para teatro, concertos e espetáculos com assento marcado. Escolha seu lugar no mapa e receba o ingresso no celular.">

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        {{-- LCP da vitrine: o banner do primeiro evento começa a baixar junto com o JS, sem esperar o React montar. --}}
        @php($lcp = data_get($page, 'props.events.data.0'))
        @if (! empty($lcp['bannerThumb']))
            <link rel="preload" as="image" href="{{ $lcp['bannerThumb'] }}" imagesrcset="{{ $lcp['bannerSrcSet'] }}" imagesizes="(min-width: 1152px) 368px, (min-width: 640px) calc(50vw - 2.25rem), calc(100vw - 2rem)" fetchpriority="high">
        @endif

        {{-- Fontes proprias (laravel-vite-plugin/fonts): preload + @font-face. Sem isso, Oswald, Hanken Grotesk e JetBrains Mono nao carregam. --}}
        @fonts

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
