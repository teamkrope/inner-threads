@props([
    'mode' => config('inner-threads.widget.mode'),
    'side' => config('inner-threads.widget.side'),
    'theme' => config('inner-threads.widget.theme'),
    'accent' => config('inner-threads.widget.accent'),
    'label' => config('inner-threads.widget.brand'),
    'assets' => null,
    'api' => null,
    'authenticated' => auth()->check(),
])

@if (config('inner-threads.enabled') && $authenticated)
    @php
        $assetBase = rtrim($assets ?? asset(config('inner-threads.widget.asset_path')), '/');
        $apiBase = $api ?? substr(route('inner-threads.bootstrap', [], false), 0, -strlen('/bootstrap'));
        $strings = json_encode(trans('inner-threads::widget'), JSON_THROW_ON_ERROR);
        $accent = is_string($accent) && preg_match('/^#[0-9a-fA-F]{6}$/D', $accent) ? $accent : '#137a66';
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
         data-side="{{ $side }}"
         data-theme="{{ $theme }}"
         data-accent="{{ $accent }}"
         data-label="{{ $label }}"
         data-locale="{{ str_replace('_', '-', app()->getLocale()) }}"
         data-strings="{{ $strings }}"></div>
@endif
