@props([
    'mode' => config('inner-threads.widget.mode'),
    'view' => config('inner-threads.widget.view'),
    'side' => config('inner-threads.widget.side'),
    'theme' => config('inner-threads.widget.theme'),
    'accent' => config('inner-threads.widget.accent'),
    'label' => config('inner-threads.widget.brand'),
    'showLauncher' => config('inner-threads.widget.show_launcher', true),
    'showWatermark' => config('inner-threads.widget.show_watermark', true),
    'dates' => null,
    'assets' => null,
    'api' => null,
    'authenticated' => auth()->check(),
])

@if (config('inner-threads.enabled') && $authenticated)
    @php
        $serveAssets = config('inner-threads.widget.serve_assets')
            && config('inner-threads.widget.asset_path') === 'vendor/inner-threads';
        $assetBase = rtrim($assets ?? ($serveAssets
            ? \TeamKrope\InnerThreads\Http\AssetController::baseUrl()
            : asset(config('inner-threads.widget.asset_path'))), '/');
        $apiBase = $api ?? substr(route('inner-threads.bootstrap', [], false), 0, -strlen('/bootstrap'));
        $strings = json_encode(trans('inner-threads::widget'), JSON_THROW_ON_ERROR);
        $dateOptions = json_encode(array_replace(config('inner-threads.widget.dates') ?? [], $dates ?? []), JSON_THROW_ON_ERROR);
        $accent = is_string($accent) && preg_match('/^#[0-9a-fA-F]{6}$/D', $accent) ? $accent : '#29292e';
    @endphp

    @once
        <link rel="stylesheet" href="{{ $assetBase }}/inner-threads.css">
        <script type="module" src="{{ $assetBase }}/auto.js"></script>
    @endonce

    <div {{ $attributes->class('inner-threads') }}
         data-inner-threads
         data-api="{{ $apiBase }}"
         data-csrf="{{ csrf_token() }}"
         data-mode="{{ $mode }}"
         data-view="{{ $view }}"
         data-side="{{ $side }}"
         data-theme="{{ $theme }}"
         data-accent="{{ $accent }}"
         data-label="{{ $label }}"
         data-show-launcher="{{ filter_var($showLauncher, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false' }}"
         data-show-watermark="{{ filter_var($showWatermark, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false' }}"
         data-locale="{{ str_replace('_', '-', app()->getLocale()) }}"
         data-dates="{{ $dateOptions }}"
         data-strings="{{ $strings }}"></div>
@endif
