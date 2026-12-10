<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabeçalho `Link` com os assets do Vite para pré-carregar, como o do Laravel,
 * mas com teto de tamanho. Páginas com muitos módulos (ex.: evento de sessão
 * única, que traz o mapa de lugares) passavam de 3 KB só de `Link`; somado aos
 * cookies, estourava o buffer padrão do nginx ("upstream sent too big header")
 * e a página respondia 502.
 */
class LimitedPreloadLinkHeaders
{
    public const MAX_BYTES = 1800;

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $links = [];
        $size = 0;
        foreach (Vite::preloadedAssets() as $url => $attributes) {
            $link = "<{$url}>; ".implode('; ', $attributes);
            if ($size + strlen($link) + 2 > self::MAX_BYTES) {
                break;
            }
            $links[] = $link;
            $size += strlen($link) + 2;
        }

        if ($links !== []) {
            $response->headers->set('Link', implode(', ', $links), false);
        }

        return $response;
    }
}
