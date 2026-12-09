<?php

namespace Tests\Feature\Kena;

use Alkio\Panel\Models\AlkioPageview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** O site público conta visitas no módulo Analytics do Alkio. */
class AlkioAnalyticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_analytics_do_alkio_esta_ligado(): void
    {
        $this->assertTrue((bool) config('alkio.modules.analytics'));
    }

    public function test_visita_do_site_publico_e_registrada_sem_query_string(): void
    {
        $this->postJson('/alkio/api/analytics/pageview', [
            'path' => '/eventos',
            'session' => 'abc123',
            'device' => 'desktop',
        ])->assertNoContent();

        $this->assertSame(1, AlkioPageview::query()->where('path', '/eventos')->count());
    }
}
