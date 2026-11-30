@props([
    'mode' => config('unknown017-messages.widget.mode'),
    'side' => config('unknown017-messages.widget.side'),
    'theme' => config('unknown017-messages.widget.theme'),
    'accent' => config('unknown017-messages.widget.accent'),
    'label' => config('unknown017-messages.widget.brand'),
    'assets' => null,
    'api' => null,
    'authenticated' => auth()->check(),
])

@if (config('unknown017-messages.enabled') && $authenticated)
    @php
        $assetBase = rtrim($assets ?? asset(config('unknown017-messages.widget.asset_path')), '/');
        $apiBase = $api ?? substr(route('unknown017.messages.bootstrap', [], false), 0, -strlen('/bootstrap'));
        $strings = json_encode(trans('unknown017-messages::widget'), JSON_THROW_ON_ERROR);
        $accent = is_string($accent) && preg_match('/^#[0-9a-fA-F]{6}$/D', $accent) ? $accent : '#137a66';
    @endphp

    @once
        <link rel="stylesheet" href="{{ $assetBase }}/messages.css">
        <script type="module" src="{{ $assetBase }}/auto.js"></script>
    @endonce

    <div {{ $attributes->class('u17m') }}
         data-unknown017-messages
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
