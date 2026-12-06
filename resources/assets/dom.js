import { attachmentUrl, safeHttpUrl } from './client.js';
import { voiceTime } from './voice.js';

let nextPanel = 0;
let nextGroupName = 0;
const composerWaveformBars = 104;

export function element(tag, className, ...contents) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    node.append(...contents.filter(content => content !== null && content !== undefined));
    return node;
}

export function setOverlayOpen(node, open) {
    node.toggleAttribute('data-open', open);
    node.inert = !open;
}

export function button(label, className = 'inner-threads-button', action) {
    const node = element('button', className, label);
    node.type = 'button';
    if (action) node.addEventListener('click', action);
    return node;
}

// Lucide 0.468.0 SVGs. See LICENSE-Lucide.txt for the ISC and Feather MIT notices.
const iconShapes = {
    chat: [
        ['path', { d: 'M7.9 20A9 9 0 1 0 4 16.1L2 22Z' }],
    ],
    down: [
        ['path', { d: 'M12 5v14' }],
        ['path', { d: 'm19 12-7 7-7-7' }],
    ],
    download: [
        ['path', { d: 'M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4' }],
        ['polyline', { points: '7 10 12 15 17 10' }],
        ['line', { x1: '12', x2: '12', y1: '15', y2: '3' }],
    ],
    trash: [
        ['path', { d: 'M3 6h18' }],
        ['path', { d: 'M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6' }],
        ['path', { d: 'M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2' }],
        ['line', { x1: '10', x2: '10', y1: '11', y2: '17' }],
        ['line', { x1: '14', x2: '14', y1: '11', y2: '17' }],
    ],
    reply: [
        ['polyline', { points: '9 17 4 12 9 7' }],
        ['path', { d: 'M20 18v-2a4 4 0 0 0-4-4H4' }],
    ],
    info: [
        ['circle', { cx: '12', cy: '12', r: '10' }],
        ['path', { d: 'M12 16v-4' }],
        ['path', { d: 'M12 8h.01' }],
    ],
    image: [
        ['rect', { x: '3', y: '3', width: '18', height: '18', rx: '2' }],
        ['circle', { cx: '8.5', cy: '8.5', r: '1.5' }],
        ['path', { d: 'm21 15-5-5L5 21' }],
    ],
    play: [
        ['path', { d: 'M6 4l14 8-14 8z' }],
    ],
    pause: [
        ['path', { d: 'M9 5v14M15 5v14' }],
    ],
    file: [
        ['path', { d: 'M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z' }],
        ['path', { d: 'M14 2v4a2 2 0 0 0 2 2h4' }],
        ['path', { d: 'M10 9H8' }],
        ['path', { d: 'M16 13H8' }],
        ['path', { d: 'M16 17H8' }],
    ],
    link: [
        ['path', { d: 'M9 17H7A5 5 0 0 1 7 7h2' }],
        ['path', { d: 'M15 7h2a5 5 0 1 1 0 10h-2' }],
        ['line', { x1: '8', x2: '16', y1: '12', y2: '12' }],
    ],
    close: [
        ['path', { d: 'M18 6 6 18' }],
        ['path', { d: 'm6 6 12 12' }],
    ],
    bell: [
        ['path', { d: 'M10.268 21a2 2 0 0 0 3.464 0' }],
        ['path', { d: 'M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326' }],
    ],
    bellOff: [
        ['path', { d: 'M10.268 21a2 2 0 0 0 3.464 0' }],
        ['path', { d: 'M17 17H4a1 1 0 0 1-.74-1.673C4.59 13.956 6 12.499 6 8a6 6 0 0 1 .258-1.742' }],
        ['path', { d: 'm2 2 20 20' }],
        ['path', { d: 'M8.668 3.01A6 6 0 0 1 18 8c0 2.687.77 4.653 1.707 6.05' }],
    ],
    expand: [
        ['path', { d: 'M8 3H5a2 2 0 0 0-2 2v3' }],
        ['path', { d: 'M21 8V5a2 2 0 0 0-2-2h-3' }],
        ['path', { d: 'M3 16v3a2 2 0 0 0 2 2h3' }],
        ['path', { d: 'M16 21h3a2 2 0 0 0 2-2v-3' }],
    ],
    shrink: [
        ['path', { d: 'M8 3v3a2 2 0 0 1-2 2H3' }],
        ['path', { d: 'M21 8h-3a2 2 0 0 1-2-2V3' }],
        ['path', { d: 'M3 16h3a2 2 0 0 1 2 2v3' }],
        ['path', { d: 'M16 21v-3a2 2 0 0 1 2-2h3' }],
    ],
    user: [
        ['circle', { cx: '12', cy: '8', r: '4' }],
        ['path', { d: 'M4 21a8 8 0 0 1 16 0' }],
    ],
    people: [
        ['path', { d: 'M2 21a8 8 0 0 1 13.292-6' }],
        ['circle', { cx: '10', cy: '8', r: '5' }],
        ['path', { d: 'M19 16v6' }],
        ['path', { d: 'M22 19h-6' }],
    ],
    search: [
        ['circle', { cx: '11', cy: '11', r: '8' }],
        ['path', { d: 'm21 21-4.3-4.3' }],
    ],
    archive: [
        ['rect', { width: '20', height: '5', x: '2', y: '3', rx: '1' }],
        ['path', { d: 'M4 8v12a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1V8M10 12h4' }],
    ],
    back: [
        ['path', { d: 'm12 19-7-7 7-7' }],
        ['path', { d: 'M19 12H5' }],
    ],
    menu: [
        ['circle', { cx: '12', cy: '12', r: '1' }],
        ['circle', { cx: '12', cy: '5', r: '1' }],
        ['circle', { cx: '12', cy: '19', r: '1' }],
    ],
    group: [
        ['path', { d: 'M18 21a8 8 0 0 0-16 0' }],
        ['circle', { cx: '10', cy: '8', r: '5' }],
        ['path', { d: 'M22 20c0-3.37-2-6.5-4-8a5 5 0 0 0-.45-8.3' }],
    ],
    star: [
        ['path', { d: 'M11.525 2.295a.53.53 0 0 1 .95 0l2.31 4.679a2.123 2.123 0 0 0 1.595 1.16l5.166.756a.53.53 0 0 1 .294.904l-3.736 3.638a2.123 2.123 0 0 0-.611 1.878l.882 5.14a.53.53 0 0 1-.771.56l-4.618-2.428a2.122 2.122 0 0 0-1.973 0L6.396 21.01a.53.53 0 0 1-.77-.56l.881-5.139a2.122 2.122 0 0 0-.611-1.879L2.16 9.795a.53.53 0 0 1 .294-.906l5.165-.755a2.122 2.122 0 0 0 1.597-1.16z' }],
    ],
    clip: [
        ['path', { d: 'M13.234 20.252 21 12.3' }],
        ['path', { d: 'm16 6-8.414 8.586a2 2 0 0 0 0 2.828 2 2 0 0 0 2.828 0l8.414-8.586a4 4 0 0 0 0-5.656 4 4 0 0 0-5.656 0l-8.415 8.585a6 6 0 1 0 8.486 8.486' }],
    ],
    send: [
        ['path', { d: 'M3.714 3.048a.498.498 0 0 0-.683.627l2.843 7.627a2 2 0 0 1 0 1.396l-2.842 7.627a.498.498 0 0 0 .682.627l18-8.5a.5.5 0 0 0 0-.904z' }],
        ['path', { d: 'M6 12h16' }],
    ],
    mic: [
        ['rect', { x: '9', y: '2', width: '6', height: '12', rx: '3' }],
        ['path', { d: 'M5 10v2a7 7 0 0 0 14 0v-2M12 19v3' }],
    ],
    stop: [
        ['rect', { x: '6', y: '6', width: '12', height: '12', rx: '2' }],
    ],
    check: [
        ['path', { d: 'M20 6 9 17l-5-5' }],
    ],
    doubleCheck: [
        ['path', { d: 'M18 6 7 17l-5-5' }],
        ['path', { d: 'm22 10-7.5 7.5L13 16' }],
    ],
    smile: [
        ['circle', { cx: '12', cy: '12', r: '10' }],
        ['path', { d: 'M8 14s1.5 2 4 2 4-2 4-2' }],
        ['line', { x1: '9', x2: '9.01', y1: '9', y2: '9' }],
        ['line', { x1: '15', x2: '15.01', y1: '9', y2: '9' }],
    ],
    edit: [
        ['path', { d: 'M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z' }],
        ['path', { d: 'm15 5 4 4' }],
    ],
};

export function icon(name) {
    const uri = 'http://www.w3.org/2000/svg';
    const node = document.createElementNS(uri, 'svg');
    node.setAttribute('viewBox', '0 0 24 24');
    node.setAttribute('aria-hidden', 'true');
    node.setAttribute('focusable', 'false');
    node.setAttribute('class', 'inner-threads-symbol');
    for (const [tag, attributes] of iconShapes[name]) {
        const shape = document.createElementNS(uri, tag);
        for (const [attribute, value] of Object.entries(attributes)) shape.setAttribute(attribute, value);
        node.append(shape);
    }
    return node;
}

export function receiptIcon(status) {
    const node = icon(status === 'sent' ? 'check' : 'doubleCheck');
    node.dataset.receipt = status;
    return node;
}

export function iconButton(label, glyph, action, extra = '') {
    const node = button('', 'inner-threads-icon-button ' + extra, action);
    node.setAttribute('aria-label', label);
    node.append(icon(glyph));
    return node;
}

export function input(label, type = 'search') {
    const node = element('input', 'inner-threads-input');
    node.type = type;
    node.placeholder = label;
    node.setAttribute('aria-label', label);
    return node;
}

export function groupNameField(label, limit = 70) {
    const name = element('textarea', 'inner-threads-input');
    name.rows = 1;
    name.required = true;
    name.enterKeyHint = 'done';
    name.placeholder = label;
    name.setAttribute('aria-label', label);
    const measure = element('span', 'inner-threads-group-name-size');
    measure.setAttribute('aria-hidden', 'true');
    const field = element('div', 'inner-threads-group-name-field', measure, name);
    const counter = element('span', 'inner-threads-group-name-count');
    counter.id = 'inner-threads-group-name-count-' + (++nextGroupName);
    name.setAttribute('aria-describedby', counter.id);
    let previous = '';

    function paint() {
        const length = [...name.value].length;
        counter.textContent = length + ' / ' + limit;
        counter.toggleAttribute('data-over-limit', length > limit);
        measure.textContent = name.value + '\u200b';
    }

    function setValue(value) {
        name.value = value.replace(/[\r\n]/g, ' ');
        previous = name.value;
        paint();
    }

    name.addEventListener('input', event => {
        if (!event.isComposing) {
            const value = name.value.replace(/[\r\n]/g, ' ');
            // Existing names above the limit can be shortened without silently cutting their suffix.
            const allowed = Math.max(limit, [...previous].length);
            if ([...value].length > allowed) {
                const end = name.selectionEnd;
                const suffix = [...value.slice(end)].slice(0, allowed);
                const prefix = [...value.slice(0, end)].slice(0, allowed - suffix.length).join('');
                name.value = prefix + suffix.join('');
                name.setSelectionRange(prefix.length, prefix.length);
            } else if (value !== name.value) {
                const { selectionStart, selectionEnd } = name;
                name.value = value;
                name.setSelectionRange(selectionStart, selectionEnd);
            }
            previous = name.value;
        }
        paint();
    });
    name.addEventListener('compositionend', () => name.dispatchEvent(new Event('input', { bubbles: true })));
    setValue('');
    return { name, field, counter, setValue, isValid: () => Boolean(name.value.trim()) && [...name.value].length <= limit };
}

export function avatar(url, options = {}) {
    const node = element('span', 'inner-threads-avatar' + (options.small ? ' inner-threads-avatar-small' : ''),
        icon(options.group ? 'group' : 'user'));
    node.setAttribute('aria-hidden', 'true');

    if (options.group) node.classList.add('inner-threads-avatar-group');

    const imageUrl = url instanceof URL && url.protocol === 'blob:' ? url.href : safeHttpUrl(url, document.baseURI);
    if (imageUrl) {
        const image = element('img', '');
        image.alt = '';
        image.loading = 'lazy';
        image.referrerPolicy = 'no-referrer';
        image.src = imageUrl;
        image.addEventListener('error', () => image.remove(), { once: true });
        node.append(image);
    }

    return node;
}

const timeFormats = new Map();
const millisecondsPerDay = 86_400_000;

function dateFormatter(locale, format) {
    const key = JSON.stringify([locale || null, format]);
    if (!timeFormats.has(key)) {
        if (timeFormats.size >= 32) timeFormats.clear();
        let formatter;
        try {
            formatter = new Intl.DateTimeFormat(locale || undefined, format);
        } catch {
            formatter = new Intl.DateTimeFormat(undefined, format);
        }
        timeFormats.set(key, formatter);
    }
    return timeFormats.get(key);
}

export function timeLabel(value, locale, format) {
    if (!value) return '';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? '' : dateFormatter(locale, format).format(date);
}

export function createChatDates(locale, settings = {}, strings = {}) {
    let timeZone;
    if (settings.time_zone) {
        try {
            timeZone = new Intl.DateTimeFormat(undefined, { timeZone: settings.time_zone }).resolvedOptions().timeZone;
        } catch {
            // Invalid time zones fall back to the viewer's device.
        }
    }

    const fallback = { dateStyle: 'medium', timeZone };
    let absolute = dateFormatter(locale, fallback);
    let inboxDate = dateFormatter(locale, { month: 'short', day: 'numeric', timeZone });
    const format = settings.format;
    if (format && typeof format === 'object' && !Array.isArray(format) && Object.keys(format).length) {
        try {
            absolute = dateFormatter(locale, { ...format, timeZone });
            inboxDate = absolute;
        } catch {
            // Invalid format options fall back to the medium date style.
        }
    }

    const resolvedLocale = absolute.resolvedOptions().locale;
    const relative = new Intl.RelativeTimeFormat(resolvedLocale, { numeric: 'auto' });
    const relativeLabel = (offset, key) => {
        const label = relative.format(offset, 'day');
        return strings[key] ?? label.charAt(0).toLocaleUpperCase(resolvedLocale) + label.slice(1);
    };
    const todayLabel = relativeLabel(0, 'today');
    const yesterdayLabel = relativeLabel(-1, 'yesterday');
    const weekday = dateFormatter(locale, { weekday: 'long', timeZone });
    const clock = dateFormatter(locale, { timeStyle: 'short', timeZone });
    const weekdayDays = Number.isInteger(settings.weekday_days) ? Math.max(0, Math.min(6, settings.weekday_days)) : 6;
    const calendar = dateFormatter('en', { year: 'numeric', month: 'numeric', day: 'numeric', timeZone });

    function day(value) {
        const instant = new Date(value);
        if (value == null || value === '' || Number.isNaN(instant.getTime())) return null;
        const parts = {};
        for (const part of calendar.formatToParts(instant)) {
            if (part.type !== 'literal') parts[part.type] = Number(part.value);
        }
        const midnight = new Date(0);
        midnight.setUTCFullYear(parts.year, parts.month - 1, parts.day);
        return midnight.getTime() / millisecondsPerDay;
    }

    function olderLabel(instant, age, otherwise) {
        if (settings.relative !== false) {
            if (age === 1) return yesterdayLabel;
            if (age >= 2 && age <= weekdayDays) return weekday.format(instant);
        }
        return otherwise.format(instant);
    }

    return {
        timeZone,
        day,
        label(value, date, today) {
            const instant = new Date(value);
            return settings.relative !== false && today === date
                ? todayLabel : olderLabel(instant, today - date, absolute);
        },
        inboxLabel(value, today) {
            const date = day(value);
            if (date === null) return '';
            const instant = new Date(value);
            return settings.relative !== false && today === date
                ? clock.format(instant) : olderLabel(instant, today - date, inboxDate);
        },
    };
}

export function scaffold(root, t, label, showWatermark) {
    const id = 'inner-threads-panel-' + (++nextPanel);
    const launcher = button('', 'inner-threads-launcher');
    const badge = element('span', 'inner-threads-launch-badge');
    badge.hidden = true;
    launcher.append(icon('chat'), element('span', '', label), badge);
    launcher.setAttribute('aria-expanded', 'false');
    launcher.setAttribute('aria-controls', id);

    const close = iconButton(t('close'), 'close');
    const browserNotifications = iconButton(t('browser_notifications'), 'bell', null, 'inner-threads-notification');
    browserNotifications.hidden = true;
    const expand = iconButton(t('expand'), 'expand');
    expand.setAttribute('aria-pressed', 'false');
    expand.classList.add('inner-threads-expand');
    const tools = element('div', 'inner-threads-top-actions', browserNotifications, expand, close);
    const inboxOptions = iconButton(t('inbox_options'), 'menu', null, 'inner-threads-create');
    inboxOptions.setAttribute('aria-expanded', 'false');
    const brand = element('div', 'inner-threads-inbox-brand', element('h2', '', label));
    if (showWatermark) {
        const mark = element('img');
        mark.src = new URL('./inner-threads-mark.png', import.meta.url).href;
        mark.alt = '';
        const logo = element('a', 'inner-threads-brand-logo', mark);
        logo.href = 'https://innerthreads.teamkrope.com/';
        logo.target = '_blank';
        logo.rel = 'noopener noreferrer';
        logo.setAttribute('aria-label', t('brand_website'));
        brand.prepend(logo);
    }
    const search = input(t('search'));
    search.maxLength = 100;
    search.hidden = true;
    const all = button(t('all'), 'inner-threads-filter');
    const unreadText = t('unread');
    const unread = button(unreadText.charAt(0).toUpperCase() + unreadText.slice(1), 'inner-threads-filter');
    const groups = button(t('groups'), 'inner-threads-filter');
    const archived = button(t('archived'), 'inner-threads-filter');
    groups.hidden = true;
    groups.setAttribute('aria-pressed', 'false');
    all.setAttribute('aria-pressed', 'true');
    unread.setAttribute('aria-pressed', 'false');
    archived.setAttribute('aria-pressed', 'false');
    const inbox = element('div', 'inner-threads-inbox');
    const sidebar = element('nav', 'inner-threads-sidebar',
        element('div', 'inner-threads-inbox-header',
            element('div', 'inner-threads-inbox-heading', brand, inboxOptions),
            element('div', 'inner-threads-search-field', icon('search'), search),
            element('div', 'inner-threads-filters', all, unread, groups, archived),
        ),
        inbox,
    );
    sidebar.tabIndex = -1;
    sidebar.setAttribute('aria-label', t('conversations'));

    const placeholderButton = button(t('start_conversation'), 'inner-threads-button inner-threads-primary');
    const blank = element('div', 'inner-threads-blank',
        element('div', 'inner-threads-empty-icon', icon('chat')),
        element('h3', '', t('choose_thread')),
        placeholderButton,
    );
    const back = iconButton(t('back'), 'back', null, 'inner-threads-back');
    const peer = button('', 'inner-threads-peer');
    peer.setAttribute('aria-haspopup', 'dialog');
    peer.setAttribute('aria-label', t('contact_info'));
    const threadHeader = element('header', 'inner-threads-thread-header', back, peer);
    const timeline = element('div', 'inner-threads-timeline');
    timeline.tabIndex = 0;
    timeline.setAttribute('aria-label', t('messages'));
    const latest = iconButton(t('latest'), 'down', null, 'inner-threads-jump-latest');
    latest.hidden = true;
    const older = button(t('load_older'), 'inner-threads-button inner-threads-load');
    const newer = button(t('load_newer'), 'inner-threads-button inner-threads-load');
    const historyLoading = element('div', 'inner-threads-history-loading',
        element('span', 'inner-threads-history-spinner'), element('span', '', t('loading')));
    historyLoading.hidden = true;
    historyLoading.setAttribute('role', 'status');
    const dropHint = element('div', 'inner-threads-file-drop', icon('clip'), element('span', '', t('drop_files')));
    dropHint.setAttribute('aria-hidden', 'true');
    const stream = element('div', 'inner-threads-stream', timeline, latest, historyLoading);
    const draftMeta = element('div', 'inner-threads-draft-meta');
    draftMeta.hidden = true;
    const draftFiles = element('div', 'inner-threads-draft-files');
    draftFiles.hidden = true;
    draftFiles.setAttribute('role', 'list');
    draftFiles.setAttribute('aria-label', t('draft_attachments'));
    const draftLinkContent = element('div', 'inner-threads-draft-link-content');
    draftLinkContent.setAttribute('aria-live', 'polite');
    const dismissLink = iconButton(t('dismiss_link_preview'), 'close');
    const draftLink = element('div', 'inner-threads-draft-link', draftLinkContent, dismissLink);
    draftLink.hidden = true;
    const draft = element('textarea', 'inner-threads-draft');
    draft.placeholder = t('compose');
    draft.setAttribute('aria-label', t('compose'));
    draft.rows = 1;
    const attach = iconButton(t('attach'), 'clip', null, 'inner-threads-attach');
    attach.setAttribute('aria-expanded', 'false');
    const emoji = iconButton(t('emoji'), 'smile', null, 'inner-threads-compose-emoji');
    emoji.setAttribute('aria-expanded', 'false');
    const emojis = element('div', 'inner-threads-emoji-tray');
    emojis.setAttribute('role', 'group');
    emojis.setAttribute('aria-label', t('emoji'));
    const file = element('input', '');
    file.type = 'file';
    file.multiple = true;
    file.hidden = true;
    const send = iconButton(t('send'), 'send', null, 'inner-threads-primary inner-threads-send');
    send.type = 'submit';
    const record = iconButton(t('record_voice'), 'mic', null, 'inner-threads-record');
    const voiceCancel = iconButton(t('discard_voice'), 'trash', null, 'inner-threads-danger');
    const voicePause = iconButton(t('pause_recording'), 'pause');
    const voiceStop = iconButton(t('stop_voice'), 'stop');
    const voiceClock = element('span', 'inner-threads-voice-clock');
    voiceClock.setAttribute('role', 'timer');
    const voiceLabel = element('span');
    voiceLabel.setAttribute('role', 'status');
    const voiceWaveform = makeWaveform(composerWaveformBars);
    const voiceLive = element('div', 'inner-threads-voice-live',
        element('span', 'inner-threads-voice-dot'), voiceClock, voiceWaveform.node, voiceLabel);
    const voicePreview = voicePlayer(t, t('preview_voice'), { draft: true });
    for (const control of [record, voiceCancel, voicePause, voiceStop, voiceLive, voicePreview.node]) control.hidden = true;
    const form = element('form', 'inner-threads-compose', dropHint, draftMeta, draftLink, draftFiles,
        element('div', 'inner-threads-composer-row', attach, emoji, draft, file,
            voiceCancel, voiceLive, voicePreview.node, voiceStop, voicePause, record, send),
    );
    const cancelSelection = iconButton(t('cancel_selection'), 'close');
    const deleteSelection = iconButton(t('delete_selected'), 'trash', null, 'inner-threads-danger');
    deleteSelection.setAttribute('aria-expanded', 'false');
    const selectionCount = element('span', 'inner-threads-selection-count');
    selectionCount.setAttribute('role', 'status');
    const selectionBar = element('div', 'inner-threads-selection-bar', cancelSelection, selectionCount, deleteSelection);
    selectionBar.hidden = true;
    const attachmentPreview = element('section', 'inner-threads-attachment-viewer');
    attachmentPreview.setAttribute('role', 'dialog');
    attachmentPreview.setAttribute('aria-label', t('preview_attachment'));
    setOverlayOpen(attachmentPreview, false);
    const thread = element('section', 'inner-threads-thread', threadHeader, stream, form, selectionBar, attachmentPreview);
    thread.hidden = true;
    thread.setAttribute('aria-label', t('messages'));

    const body = element('div', 'inner-threads-body', sidebar, element('div', 'inner-threads-main', blank, thread));
    const statusText = element('span', 'inner-threads-status-text');
    const statusAnnouncement = element('span', 'inner-threads-sr-only');
    statusAnnouncement.setAttribute('role', 'status');
    const statusRetry = button(t('retry'), 'inner-threads-button inner-threads-status-retry');
    statusRetry.hidden = true;
    const statusDismiss = iconButton(t('dismiss_notice'), 'close', null, 'inner-threads-status-dismiss');
    const status = element('div', 'inner-threads-overlay inner-threads-status', icon('info'), statusText, statusRetry, statusDismiss);
    setOverlayOpen(status, false);
    const drawer = element('section', 'inner-threads-overlay inner-threads-drawer');
    drawer.setAttribute('role', 'dialog');
    setOverlayOpen(drawer, false);
    const scrim = button('', 'inner-threads-drawer-scrim');
    scrim.setAttribute('aria-hidden', 'true');
    scrim.tabIndex = -1;
    scrim.hidden = true;
    const flyout = element('div', 'inner-threads-overlay inner-threads-flyout');
    setOverlayOpen(flyout, false);
    const panel = element('section', 'inner-threads-panel', body, tools, status, statusAnnouncement, flyout, scrim, drawer);
    panel.id = id;
    panel.hidden = true;
    panel.setAttribute('aria-label', label);
    root.replaceChildren(launcher, panel);

    return {
        launcher, badge, close, browserNotifications, expand, inboxOptions, search, all, unread, groups, archived, sidebar, inbox, placeholderButton,
        blank, back, peer, stream, timeline, latest, older, newer, historyLoading, draftMeta, draftFiles, draftLink, draftLinkContent, dismissLink,
        draft, attach, file, emoji, emojis, send, form, thread,
        record, voiceCancel, voicePause, voiceStop, voiceLive, voiceClock, voiceLabel, voiceWaveform, voicePreview, voiceAudio: voicePreview.audio,
        attachmentPreview,
        selectionBar, selectionCount, cancelSelection, deleteSelection, status, statusText, statusAnnouncement, statusRetry, statusDismiss,
        drawer, scrim, flyout, panel, body, tools,
    };
}

const linkPattern = /https?:\/\/[^\s<>"']+/giu;

export function messageLinks(text, base) {
    return [...String(text ?? '').matchAll(linkPattern)].flatMap(match => {
        let label = match[0].replace(/[.,!?;:]+$/, '');
        while (label.endsWith(')') && label.split(')').length > label.split('(').length) label = label.slice(0, -1);
        const url = safeHttpUrl(label, base);
        return url ? [{ url, label, start: match.index }] : [];
    });
}

export function renderLinkPreview(preview, client, { draft = false, loading = '' } = {}) {
    const url = safeHttpUrl(preview?.url, client.base);
    if (!url) return null;

    const host = new URL(url).hostname;
    const visual = element('span', 'inner-threads-link-visual', icon('link'));
    const source = safeHttpUrl(preview.image_url, client.base, true);
    if (source) {
        const image = element('img');
        image.alt = '';
        image.decoding = 'async';
        if (!draft) image.loading = 'lazy';
        image.addEventListener('error', () => { image.hidden = true; });
        image.src = source;
        visual.append(image);
    }
    const title = element('strong', '', preview.title || host);
    title.title = title.textContent;
    title.dir = 'auto';
    const caption = preview.description || loading;
    const description = caption ? element('span', '', caption) : null;
    if (description) description.dir = 'auto';
    const card = element(draft ? 'div' : 'a', 'inner-threads-link-preview', visual,
        element('span', 'inner-threads-link-copy', title, description, element('small', '', host)));
    if (!draft) {
        card.href = url;
        card.target = '_blank';
        card.rel = 'noopener noreferrer';
    }

    return card;
}

export function mentionPattern(names, flags = 'gu') {
    const escaped = [...new Set(names)].sort((a, b) => b.length - a.length).map(name => name.replace(/[-/\\^$*+?.()|[\]{}]/g, '\\$&'));
    return new RegExp('(^|[\\s(])(' + escaped.join('|') + ')(?=$|[\\s.!?,;:)])', flags);
}

const groupMentionNames = label => ['@all', '@' + label.toLowerCase()];

export function groupMentionPattern(label) {
    return mentionPattern(groupMentionNames(label), 'giu');
}

export function mentionsEveryone(message, label) {
    return message.mention_all ?? (message.mentions.length > 0 && groupMentionPattern(label).test(message.text ?? ''));
}

function appendText(target, text, mentions) {
    if (!mentions) {
        target.append(text);
        return;
    }
    let offset = 0;
    for (const match of text.matchAll(mentions.pattern)) {
        const start = match.index + match[1].length;
        const mention = mentions.tags.get(match[2].toLowerCase());
        const label = mention?.label ?? match[2];
        const tag = mention?.open
            ? button(label, 'inner-threads-person-link inner-threads-mention-token', mention.open)
            : element('strong', 'inner-threads-mention-token', label);
        target.append(text.slice(offset, start), tag);
        offset = start + match[2].length;
    }
    target.append(text.slice(offset));
}

function renderText(text, client, members, openContact, openGroup, allLabel) {
    const target = element('p', 'inner-threads-message-text');
    const tags = new Map();
    for (const member of members) {
        const tag = '@' + member.name.toLowerCase();
        tags.set(tag, tags.has(tag) || !openContact ? null : { open: () => openContact(member) });
    }
    if (openGroup) {
        for (const tag of groupMentionNames(allLabel)) tags.set(tag, { label: '@all', open: openGroup });
    }
    const mentions = tags.size ? { pattern: mentionPattern(tags.keys(), 'giu'), tags } : null;
    let offset = 0;
    for (const { url, label, start } of messageLinks(text, client.base)) {
        appendText(target, text.slice(offset, start), mentions);
        const link = element('a', '', label);
        link.href = url;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        target.append(link);
        offset = start + label.length;
    }
    appendText(target, text.slice(offset), mentions);
    return target;
}

export function fileMetadata(attachment) {
    const type = attachment.name.match(/\.([a-z0-9]{1,8})$/i)?.[1].toUpperCase();
    const units = ['B', 'KB', 'MB', 'GB'];
    let size = attachment.bytes;
    let unit = 0;
    while (size >= 1024 && unit < units.length - 1) {
        size /= 1024;
        unit++;
    }
    const amount = Number.isFinite(size) && size >= 0
        ? (Math.round(size * 10) / 10) + ' ' + units[unit] : null;
    return [type, amount].filter(Boolean).join(' · ');
}

export function renderDraftAttachment(file, t, open, remove) {
    const kind = file.type.startsWith('image/') ? 'image' : file.type.startsWith('video/') ? 'video' : 'file';
    const visual = element('span', 'inner-threads-draft-file-visual', icon(kind === 'video' ? 'play' : kind));
    visual.setAttribute('aria-hidden', 'true');
    const metadata = fileMetadata({ name: file.name, bytes: file.size });
    const previewButton = button('', 'inner-threads-draft-file-open', () => open(attachment));
    previewButton.setAttribute('aria-label', t('preview_attachment') + ' ' + file.name);
    previewButton.title = file.name;
    const removeButton = iconButton(t('remove') + ' ' + file.name, 'close', () => remove(attachment));
    const card = element('div', 'inner-threads-draft-file', previewButton, removeButton);
    card.setAttribute('role', 'listitem');
    card.dataset.kind = kind;
    previewButton.append(visual);
    if (kind === 'file') previewButton.append(element('span', 'inner-threads-file-details',
        element('strong', '', file.name), element('small', '', metadata)));

    let source;
    let media;
    if (kind !== 'file' && typeof URL.createObjectURL === 'function') {
        source = URL.createObjectURL(file);
        media = element(kind === 'image' ? 'img' : 'video', 'inner-threads-draft-file-media');
        media.hidden = true;
        if (kind === 'image') media.alt = '';
        else Object.assign(media, { preload: 'metadata', muted: true, playsInline: true });
        media.addEventListener(kind === 'image' ? 'load' : 'loadeddata', () => { media.hidden = false; }, { once: true });
        media.addEventListener('error', () => { media.hidden = true; });
        media.src = source;
        visual.append(media);
        if (kind === 'video') visual.append(element('span', 'inner-threads-draft-video-badge', icon('play')));
    } else if (file.type === 'text/plain' || (!file.type && /\.txt$/i.test(file.name))) {
        void file.slice(0, 640).text().then(text => {
            if (text.trim()) visual.replaceChildren(element('span', 'inner-threads-draft-file-excerpt', text.trim()));
        }, () => {});
    }

    const attachment = { file, kind, source, card, removeButton, release: () => {
        if (!source) return;
        media.removeAttribute('src');
        if (kind === 'video') media.load();
        URL.revokeObjectURL(source);
    } };
    return attachment;
}

export function attachmentDownload(file, target, className, label, ...contents) {
    const link = element('a', className, ...contents);
    link.href = target;
    link.download = file.name;
    link.setAttribute('aria-label', label + ' ' + file.name);
    link.title = link.getAttribute('aria-label');
    return link;
}

function makeWaveform(count) {
    const bars = Array.from({ length: count }, () => element('span'));
    const node = element('span', 'inner-threads-voice-waveform', ...bars);
    node.setAttribute('aria-hidden', 'true');
    node.style.setProperty('--voice-bars', count);
    const history = Array(count).fill(0);
    let played = 0;
    function paint(levels) {
        const scale = Math.max(0, levels.length - 1) / (count - 1);
        for (let index = 0; index < count; index++) {
            const position = index * scale;
            const start = Math.floor(position);
            const low = levels[start] ?? 0;
            const high = levels[start + 1] ?? low;
            const level = low + (high - low) * (position - start);
            const height = Number.isFinite(level) ? Math.min(100, Math.max(0, level)) / 100 : 0;
            bars[index].style.setProperty('--voice-peak', height);
        }
    }
    return {
        node,
        clear() { history.fill(0); paint(history); },
        push(peak) {
            history.copyWithin(0, 1);
            history[count - 1] = peak;
            paint(history);
        },
        paint,
        progress(ratio) {
            const next = Math.round(ratio * bars.length);
            for (let i = Math.min(played, next); i < Math.max(played, next); i++) {
                bars[i].toggleAttribute('data-played', i < next);
            }
            played = next;
        },
    };
}

function voicePlayer(t, label, { draft = false } = {}) {
    const audio = element('audio', 'inner-threads-voice-audio');
    audio.preload = draft ? 'metadata' : 'none';
    audio.hidden = true;
    const toggle = iconButton(t('play_voice'), 'play', null, 'inner-threads-voice-toggle');
    const waveform = makeWaveform(draft ? composerWaveformBars : 64);
    const seek = element('input', 'inner-threads-voice-range');
    Object.assign(seek, { type: 'range', min: '0', max: '1', step: 'any', value: '0', disabled: true });
    seek.setAttribute('aria-label', t('seek_voice'));
    const scrubber = element('div', 'inner-threads-voice-scrubber', waveform.node, seek);
    scrubber.dir = 'ltr';
    const time = element('span', 'inner-threads-voice-clock', voiceTime(0));
    const status = element('span', 'inner-threads-sr-only');
    status.setAttribute('role', 'status');
    const node = element('div', 'inner-threads-voice-player', audio, toggle, scrubber, draft ? time : null, status);
    node.setAttribute('role', 'group');
    node.setAttribute('aria-label', label);
    let hint = 0;
    let pendingSeekRatio = null;
    let buffering = false;
    let failed = false;
    let progressFrame = null;
    const mediaDuration = () => Number.isFinite(audio.duration) && audio.duration > 0 ? audio.duration : 0;

    function updateProgress() {
        const actual = mediaDuration();
        const end = actual || hint || (audio.ended ? audio.currentTime : 0);
        // A recording can first report its actual duration after the initial seek.
        if (actual && pendingSeekRatio !== null) {
            const target = pendingSeekRatio * actual;
            pendingSeekRatio = null;
            if (Math.abs(audio.currentTime - target) > .001) audio.currentTime = target;
        }
        const current = end ? Math.min(audio.currentTime, end) : audio.currentTime;
        const ratio = end ? current / end : 0;
        const disabled = end <= 0;
        const maximum = String(end || 1);
        if (seek.disabled !== disabled) seek.disabled = disabled;
        if (seek.max !== maximum) seek.max = maximum;
        if (seek.valueAsNumber !== current) seek.valueAsNumber = current;
        const elapsed = voiceTime(current);
        const total = voiceTime(end);
        const position = t('voice_position').replace(':elapsed', elapsed).replace(':duration', total);
        if (seek.getAttribute('aria-valuetext') !== position) seek.setAttribute('aria-valuetext', position);
        const text = audio.ended || current === 0 ? total : elapsed;
        if (time.textContent !== text) time.textContent = text;
        waveform.progress(ratio);
    }

    function stopProgress() {
        if (progressFrame === null) return;
        cancelAnimationFrame(progressFrame);
        progressFrame = null;
    }

    function syncProgress() {
        updateProgress();
        if (node.isConnected && !audio.paused && !audio.ended && !audio.seeking && !buffering && !failed && audio.readyState >= 2) {
            progressFrame ??= requestAnimationFrame(advanceProgress);
        } else {
            stopProgress();
        }
    }

    function advanceProgress() {
        progressFrame = null;
        if (node.isConnected) syncProgress();
        else audio.pause();
    }

    function updateToggle() {
        const state = failed ? 'failed' : audio.paused || audio.ended ? 'idle' : buffering ? 'loading' : 'playing';
        if (node.dataset.state === state) return;
        node.dataset.state = state;
        const caption = t({ idle: 'play_voice', playing: 'pause_voice', loading: 'cancel_voice_load', failed: 'retry_voice' }[state]);
        toggle.setAttribute('aria-label', caption);
        status.textContent = state === 'loading' ? t('loading_voice') : state === 'failed' ? t('voice_play_failed') : '';
        toggle.replaceChildren(state === 'loading' ? element('span', 'inner-threads-history-spinner') : icon(state === 'playing' ? 'pause' : 'play'));
    }

    toggle.addEventListener('click', () => {
        if (!audio.paused && !audio.ended) {
            audio.pause();
            return;
        }
        const source = audio.src;
        if (!node.dataset.source) return;
        if (failed) {
            failed = false;
            audio.load();
        }
        buffering = audio.readyState < 3;
        void audio.play().catch(error => {
            if (error.name === 'AbortError' || audio.src !== source || !node.dataset.source) return;
            failed = true;
            syncProgress();
            updateToggle();
        });
        updateToggle();
    });
    seek.addEventListener('input', () => {
        const target = seek.valueAsNumber;
        pendingSeekRatio = !mediaDuration() && hint ? target / hint : null;
        audio.currentTime = target;
        syncProgress();
    });
    audio.addEventListener('timeupdate', () => {
        if (progressFrame === null) syncProgress();
    });
    for (const event of ['durationchange', 'loadedmetadata']) {
        audio.addEventListener(event, syncProgress);
    }
    for (const event of ['play', 'pause', 'playing', 'waiting', 'seeking', 'seeked', 'ended', 'error', 'emptied']) {
        audio.addEventListener(event, () => {
            if (event === 'error') failed = Boolean(node.dataset.source);
            if (event === 'waiting') buffering = true;
            if (event === 'seeking') buffering = audio.readyState < 3;
            if (['playing', 'seeked', 'ended'].includes(event)) buffering = false;
            syncProgress();
            updateToggle();
        });
    }
    updateToggle();

    return {
        node, audio, time,
        setSource(source, durationMs = 0, peaks = []) {
            stopProgress();
            node.dataset.source = source ?? '';
            hint = Number.isFinite(durationMs) && durationMs > 0 ? durationMs / 1000 : 0;
            pendingSeekRatio = null;
            buffering = failed = false;
            waveform.paint(Array.isArray(peaks) ? peaks : []);
            if (source) audio.src = source;
            else {
                audio.pause();
                audio.removeAttribute('src');
                audio.load();
            }
            updateProgress();
            updateToggle();
        },
    };
}

function renderAttachments(message, { t, client, action }) {
    const mediaFiles = [];
    const documents = [];
    let voiceClock = null;
    for (const file of message.attachments) {
        const voice = attachmentUrl(file, 'audio_url', client.base);
        if (voice) {
            const player = voicePlayer(t, t('voice_message'));
            player.setSource(voice, file.audio_duration_ms, file.audio_waveform);
            voiceClock = player.time;
            documents.push(player.node);
            continue;
        }
        const target = attachmentUrl(file, 'download_url', client.base);
        if (!target) continue;
        const preview = attachmentUrl(file, 'preview_url', client.base);
        if (preview) {
            mediaFiles.push({ file, target, preview });
        } else {
            documents.push(attachmentDownload(file, target, 'inner-threads-file', t('download'),
                element('span', 'inner-threads-file-icon', icon('file')),
                element('span', 'inner-threads-file-details', element('strong', '', file.name), element('small', '', fileMetadata(file))),
                element('span', 'inner-threads-file-download', icon('download'))));
        }
    }

    const gallery = element('div', 'inner-threads-media-grid');
    const visible = mediaFiles.slice(0, 4);
    gallery.dataset.count = String(visible.length);
    for (const [index, { file, target, preview }] of visible.entries()) {
        const open = button('', 'inner-threads-media-button', () => action('preview', message, file));
        open.dataset.attachmentId = String(file.id);
        if (file.preview_type === 'video') {
            open.append(element('span', 'inner-threads-video-tile', icon('play'), element('span', '', file.name)));
        } else {
            const image = element('img', 'inner-threads-media');
            image.alt = '';
            image.loading = 'lazy';
            image.addEventListener('error', () => { image.hidden = true; });
            image.src = preview;
            open.append(icon('image'), image);
        }
        let label = t('preview_attachment') + ' ' + file.name;
        if (index === 3 && mediaFiles.length > visible.length) {
            const extra = mediaFiles.length - visible.length;
            open.append(element('span', 'inner-threads-media-more', '+' + extra));
            label += ', ' + t('more_images').replace(':count', extra);
        }
        open.setAttribute('aria-label', label);
        open.title = file.name;
        gallery.append(element('div', 'inner-threads-media-tile', open,
            attachmentDownload(file, target, 'inner-threads-media-download', t('download'), icon('download'))));
    }

    return { gallery: visible.length ? gallery : null, documents, voiceClock };
}

export function canDeleteForEveryone(message) {
    return message.can_delete_for_all && (!message.delete_for_all_until || Date.now() <= Date.parse(message.delete_for_all_until));
}

function renderReactions(message, previous, action, t) {
    const reactions = element('div', 'inner-threads-reactions');
    if (!message.reactions.length) return reactions;

    const total = message.reactions.reduce((sum, reaction) => sum + reaction.count, 0);
    const visible = [...message.reactions].sort((a, b) => b.count - a.count).slice(0, 2);
    const number = element('span', '', String(total));
    const counter = element('span', 'inner-threads-reaction-count', number);
    counter.dir = 'ltr';
    const summary = button('', 'inner-threads-reaction', () => action('reaction-details', message, summary));
    summary.setAttribute('aria-label', t('view_reactions') + ' · ' + t(total === 1 ? 'one_reaction' : 'reaction_total').replace(':count', total));
    summary.setAttribute('aria-expanded', 'false');
    summary.append(...visible.map(({ emoji }) => element('span', 'inner-threads-reaction-emoji', emoji)), counter);
    reactions.append(summary);

    if (!previous || !summary.animate || matchMedia('(prefers-reduced-motion: reduce)').matches) return reactions;
    const before = previous.reduce((sum, reaction) => sum + reaction.count, 0);
    const timing = { duration: 170, easing: 'cubic-bezier(.22, .8, .3, 1)' };
    if (!before) {
        summary.animate([{ opacity: 0, transform: 'translateY(-5px)' }, { opacity: 1, transform: 'none' }], timing);
    } else if (before !== total) {
        const outgoing = element('span', '', String(before));
        outgoing.setAttribute('aria-hidden', 'true');
        counter.append(outgoing);
        number.animate([{ transform: 'translateY(-100%)' }, { transform: 'none' }], timing);
        const animation = outgoing.animate([{ transform: 'none' }, { transform: 'translateY(100%)' }], timing);
        const remove = () => outgoing.remove();
        void animation.finished.then(remove, remove);
    }
    return reactions;
}

function renderBubble(message, { t, config, client, locale, timeZone, senderColor, members, action, openContact, openGroup, saved }) {
    const timestamp = element('time', '', timeLabel(message.created_at, locale, { timeStyle: 'short', timeZone }));
    timestamp.dateTime = message.created_at;
    timestamp.title = timeLabel(message.created_at, locale, { dateStyle: 'medium', timeStyle: 'short', timeZone });

    const receipts = message.receipts;
    let delivery = null;
    if (receipts) {
        const status = receipts.recipients > 0 && receipts.read === receipts.recipients
            ? 'read' : receipts.recipients > 0 && receipts.delivered === receipts.recipients ? 'delivered' : 'sent';
        delivery = saved ? element('span', 'inner-threads-delivery')
            : button('', 'inner-threads-delivery', () => action('info', message));
        delivery.append(receiptIcon(status), element('span', 'inner-threads-sr-only', t(status)));
        delivery.dataset.status = status;
        if (!saved) delivery.setAttribute('aria-label', t('message_info') + ' · ' + t(status));
        delivery.title = receipts.recipients > 1 ? t('read') + ' ' + receipts.read + '/' + receipts.recipients : t(status);
    }
    const starred = message.starred
        ? iconButton(t('unstar_shortcut'), 'star', () => action('star', message, starred), 'inner-threads-starred-marker')
        : null;
    const jumpTime = saved ? button('', 'inner-threads-jump-time', () => action('jump', message)) : null;
    if (jumpTime) {
        jumpTime.setAttribute('aria-label', t('show_shared_message') + ' · ' + timestamp.title);
        jumpTime.append(timestamp);
    }
    const meta = element('div', 'inner-threads-message-meta', jumpTime ?? timestamp,
        message.edited_at && !message.deleted_at ? element('span', '', t('edited')) : null, delivery, starred);
    const bubble = element('div', 'inner-threads-bubble');
    if (senderColor && !message.is_mine) {
        const name = openContact && message.sender_id
            ? button(message.sender_name, 'inner-threads-person-link inner-threads-message-author', () => openContact({
                id: message.sender_id, name: message.sender_name, avatar_url: message.sender_avatar_url,
            })) : element('strong', 'inner-threads-message-author', message.sender_name);
        name.style.setProperty('--inner-threads-author-hue', senderColor.hue);
        name.style.setProperty('--inner-threads-author-shade', senderColor.shade);
        bubble.append(name);
    }

    if (message.deleted_at) {
        bubble.append(element('em', '', t('message_deleted')));
    } else {
        if (message.reply_to) {
            const quote = button('', 'inner-threads-quote', () => action('jump', message.reply_to));
            quote.title = t('jump_to_message');
            quote.append(element('strong', '', message.reply_to.sender_name), element('span', '', message.reply_to.text));
            bubble.append(quote);
        }
        const allLabel = t('mention_all');
        const text = message.text
            ? renderText(message.text, client, members.filter(member => message.mentions.includes(member.id)), openContact,
                mentionsEveryone(message, allLabel) ? openGroup : null, allLabel) : null;
        const linkPreview = config.features.link_previews ? renderLinkPreview(message.link_preview, client) : null;
        const caption = [linkPreview, text].filter(Boolean);
        const { gallery, documents, voiceClock } = message.attachments.length
            ? renderAttachments(message, { t, client, action }) : { gallery: null, documents: [] };
        if (voiceClock) {
            bubble.classList.add('inner-threads-voice-bubble');
            meta.prepend(voiceClock);
        }
        if (!gallery) bubble.append(...caption);
        if (gallery || documents.length) {
            bubble.append(element('div', 'inner-threads-files', gallery,
                gallery && caption.length ? element('div', 'inner-threads-message-caption', ...caption) : null, ...documents));
        }
    }

    bubble.append(meta);
    return { bubble, timestamp };
}

export function renderMessage(message, options) {
    const { t, config, action, popover, saved, previousReactions = null } = options;
    if (message.group_event) {
        const update = element('div', 'inner-threads-group-update', element('p', '', message.text));
        update.dataset.messageId = String(message.id);
        return update;
    }
    const row = element('article', 'inner-threads-message');
    row.dataset.messageId = String(message.id);
    row.dataset.mine = String(message.is_mine);
    const receipts = message.receipts;
    const { bubble, timestamp } = renderBubble(message, options);
    const reactions = renderReactions(message, previousReactions, action, t);
    const wrap = element('div', 'inner-threads-bubble-wrap', bubble);
    const content = element('div', 'inner-threads-message-content', wrap, reactions);
    if (saved || message.local_only) {
        row.append(content);
        return row;
    }

    const actions = element('div', 'inner-threads-message-actions');
    const toolbarLabel = t('action_menu');
    actions.setAttribute('role', 'group');
    actions.setAttribute('aria-label', toolbarLabel);
    const canReact = !message.deleted_at && config.features.reactions && config.reactions.length > 0;
    const canReply = !message.deleted_at && config.features.replies;
    const showReactions = anchor => {
        const choices = element('div', 'inner-threads-reaction-options');
        for (const emoji of config.reactions) {
            const mine = message.reactions.some(item => item.mine && item.emoji === emoji);
            const choice = button(emoji, 'inner-threads-icon-button', () => action('react', message, mine ? null : emoji));
            choice.setAttribute('aria-label', t('react') + ' ' + emoji);
            choice.setAttribute('aria-pressed', String(mine));
            choices.append(choice);
        }
        popover(anchor, choices, 'reaction');
    };

    if (canReact) {
        const reaction = iconButton(t('add_reaction'), 'smile', () => showReactions(reaction),
            'inner-threads-message-quick-action');
        reaction.setAttribute('aria-expanded', 'false');
        actions.append(reaction);
    }
    if (canReply) {
        actions.append(iconButton(t('reply_to_message'), 'reply', () => action('reply', message), 'inner-threads-message-quick-action'));
    }
    const menuItems = [
        ...(canReact ? [['react', 'open-reactions', 'smile']] : []),
        ...(canReply ? [['reply', 'reply', 'reply']] : []),
        ...(receipts ? [['message_info', 'info', 'info']] : []),
        ...(!message.deleted_at ? [[message.starred ? 'unstar_message' : 'star_message', 'star', 'star']] : []),
        ...(message.can_edit ? [['edit', 'edit', 'edit']] : []),
        ...(config.features.delete_for_me || canDeleteForEveryone(message) ? [['delete_action', 'select-delete', 'trash']] : []),
    ];
    if (menuItems.length) {
        const more = iconButton(t('more_message_options'), 'menu', () => {
            const menu = element('div', 'inner-threads-message-menu');
            for (const [label, kind, glyph] of menuItems) {
                if (kind === 'select-delete' && !config.features.delete_for_me && !canDeleteForEveryone(message)) continue;
                const item = button(t(label), 'inner-threads-action' + (kind === 'select-delete' ? ' inner-threads-action-danger' : ''),
                    () => kind === 'open-reactions' ? showReactions(more) : action(kind, message, more));
                item.prepend(icon(glyph));
                menu.append(item);
            }
            popover(more, menu);
        }, 'inner-threads-message-more inner-threads-message-quick-action');
        more.setAttribute('aria-expanded', 'false');
        actions.append(more);
    }
    const checkbox = element('input', 'inner-threads-message-select');
    checkbox.type = 'checkbox';
    checkbox.hidden = true;
    const preview = message.text || (message.attachments[0]?.audio_url ? t('voice_message') : message.attachments[0]?.name);
    checkbox.setAttribute('aria-label', [t('select_message'), message.sender_name, preview?.slice(0, 100), timestamp.title].filter(Boolean).join(' · '));
    wrap.append(actions);
    row.append(checkbox, content);
    return row;
}
