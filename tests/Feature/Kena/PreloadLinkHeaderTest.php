<?php

namespace Tests\Feature\Kena;

use App\Http\Middleware\LimitedPreloadLinkHeaders;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class PreloadLinkHeaderTest extends TestCase
{
    public function test_link_header_respects_size_cap(): void
    {
        $assets = [];
        for ($i = 0; $i < 60; $i++) {
            $assets["https://kena.test/build/assets/chunk-{$i}-abcdef123456.js"] = ['rel="modulepreload"', 'as="script"'];
        }
        Vite::shouldReceive('preloadedAssets')->andReturn($assets);

        $response = (new LimitedPreloadLinkHeaders)->handle(
            Request::create('/'),
            fn (): Response => new Response('ok'),
        );

        $link = (string) $response->headers->get('Link');
        $this->assertNotSame('', $link);
        $this->assertLessThanOrEqual(LimitedPreloadLinkHeaders::MAX_BYTES, strlen($link));
        $this->assertStringStartsWith('<https://kena.test/build/assets/chunk-0-', $link);
    }

    public function test_without_preloaded_assets_no_link_header(): void
    {
        Vite::shouldReceive('preloadedAssets')->andReturn([]);

        $response = (new LimitedPreloadLinkHeaders)->handle(Request::create('/'), fn (): Response => new Response('ok'));

        $this->assertFalse($response->headers->has('Link'));
    }
}
