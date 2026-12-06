<?php

declare(strict_types=1);

namespace TeamKrope\InnerThreads\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use TeamKrope\InnerThreads\Http\AssetController;
use TeamKrope\InnerThreads\Tests\TestCase;

final class WidgetAssetsTest extends TestCase
{
    public function test_the_default_widget_loads_versioned_assets_without_publishing(): void
    {
        $this->actingAs($this->user('Amina'));
        $base = AssetController::baseUrl();
        $html = Blade::render('<x-inner-threads::widget />');

        self::assertStringContainsString('href="'.$base.'/inner-threads.css"', $html);
        self::assertStringContainsString('src="'.$base.'/auto.js"', $html);
        self::assertStringContainsString('data-accent="#29292e"', $html);
        self::assertStringContainsString('data-view="compact"', $html);
        self::assertStringContainsString('data-label="Inner Threads"', $html);
        self::assertStringContainsString('data-show-watermark="true"', $html);
        config(['inner-threads.widget.view' => 'expanded']);
        self::assertStringContainsString('data-view="expanded"', Blade::render('<x-inner-threads::widget />'));
        self::assertStringContainsString('data-view="compact"', Blade::render('<x-inner-threads::widget view="compact" />'));

        $this->get($base.'/inner-threads.css')
            ->assertOk()->assertHeader('Content-Type', 'text/css; charset=utf-8');
        $this->get($base.'/widget.js')
            ->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
        $this->get($base.'/poppins-latin-400.woff2')->assertOk()->assertHeader('Content-Type', 'font/woff2');
        $this->get($base.'/inner-threads-mark.png')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get($base.'/composer.json')->assertNotFound();
        $this->get('/inner-threads/assets/0000000000000000/widget.js')->assertNotFound();
    }

    public function test_the_inbox_title_and_watermark_can_be_configured(): void
    {
        $this->actingAs($this->user('Amina'));
        config(['inner-threads.widget.brand' => 'Staff chat', 'inner-threads.widget.show_watermark' => false]);

        $html = Blade::render('<x-inner-threads::widget />');
        self::assertStringContainsString('data-label="Staff chat"', $html);
        self::assertStringContainsString('data-show-watermark="false"', $html);

        $html = Blade::render('<x-inner-threads::widget :show-watermark="true" label="Support" />');
        self::assertStringContainsString('data-label="Support"', $html);
        self::assertStringContainsString('data-show-watermark="true"', $html);
    }

    public function test_the_builtin_launcher_can_be_disabled_independently(): void
    {
        $this->actingAs($this->user('Amina'));

        self::assertStringContainsString('data-show-launcher="true"', Blade::render('<x-inner-threads::widget />'));
        $html = Blade::render('<x-inner-threads::widget id="staff-chat" :show-launcher="false" />');
        self::assertStringContainsString('id="staff-chat"', $html);
        self::assertStringContainsString('data-show-launcher="false"', $html);
        self::assertStringContainsString('data-mode="floating"', $html);

        config(['inner-threads.widget.show_launcher' => false]);
        self::assertStringContainsString('data-show-launcher="false"', Blade::render('<x-inner-threads::widget />'));
        self::assertStringContainsString('data-show-launcher="true"', Blade::render('<x-inner-threads::widget :show-launcher="true" />'));
    }

    public function test_widget_merges_configured_date_options_and_explicit_blade_overrides(): void
    {
        $this->actingAs($this->user('Amina'));
        config(['inner-threads.widget.dates.time_zone' => 'Asia/Karachi']);
        $rendered = Blade::render(<<<'BLADE'
            <x-inner-threads::widget :dates="['relative' => false, 'format' => ['day' => '2-digit']]" />
        BLADE);
        preg_match('/data-dates="([^"]+)"/', $rendered, $matches);

        self::assertSame([
            'relative' => false,
            'weekday_days' => 6,
            'format' => ['day' => '2-digit'],
            'time_zone' => 'Asia/Karachi',
        ], json_decode(html_entity_decode($matches[1]), true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_a_host_can_use_its_published_or_external_widget_assets(): void
    {
        $this->actingAs($this->user('Amina'));

        $external = Blade::render('<x-inner-threads::widget assets="https://assets.example.test/inbox/" />');
        self::assertStringContainsString('https://assets.example.test/inbox/auto.js', $external);

        config(['inner-threads.widget.serve_assets' => false]);
        $published = Blade::render('<x-inner-threads::widget />');
        self::assertStringContainsString('/vendor/inner-threads/auto.js', $published);
    }
}
