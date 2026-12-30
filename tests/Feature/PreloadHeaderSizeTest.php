<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;
use Tests\TestCase;

/** The web server rejects a response whose header exceeds 8 KB with its own 500 page. */
class PreloadHeaderSizeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_page_with_many_assets_keeps_a_small_link_header(): void
    {
        $this->swap(Vite::class, new class extends Vite
        {
            public function __invoke($entrypoints, $buildDirectory = null): HtmlString
            {
                return new HtmlString('');
            }

            /** @return array<string, array<int, string>> */
            public function preloadedAssets(): array
            {
                return collect(range(1, 150))
                    ->mapWithKeys(fn (int $i): array => ["https://nilecenter.store/build/assets/component-{$i}-AbCdEfGh.js" => ['rel="modulepreload"', 'as="script"']])
                    ->all();
            }
        });

        $link = $this->get('/login')->assertOk()->headers->get('Link');

        $this->assertNotEmpty($link);
        $this->assertLessThan(4096, strlen($link));
    }
}
