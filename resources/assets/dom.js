import { safeHttpUrl } from './client.js';

let nextPanel = 0;

export function element(tag, className, ...contents) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    node.append(...contents.filter(content => content !== null && content !== undefined));
    return node;
}

export function button(label, className = 'u17m-button', action) {
    const node = element('button', className, label);
    node.type = 'button';
    if (action) node.addEventListener('click', action);
    return node;
}

export function iconButton(label, icon, action, extra = '') {
    const node = button('', 'u17m-icon-button ' + extra, action);
    node.setAttribute('aria-label', label);
    node.title = label;
    const glyph = element('span', 'u17m-icon', icon);
    glyph.setAttribute('aria-hidden', 'true');
    node.append(glyph);
    return node;
}

export function input(label, type = 'search') {
    const node = element('input', 'u17m-input');
    node.type = type;
    node.placeholder = label;
    node.setAttribute('aria-label', label);
    return node;
}

export function avatar(name, url, options = {}) {
    const initials = (String(name ?? '').trim().split(/\s+/).slice(0, 2).map(part => Array.from(part)[0] ?? '').join('') || '?').toUpperCase();
    const node = element('span', 'u17m-avatar' + (options.small ? ' u17m-avatar-small' : ''), initials);
    node.dataset.color = String(Array.from(initials).reduce((hash, char) => hash + char.codePointAt(0), 0) % 5);
    node.setAttribute('aria-hidden', 'true');

    const imageUrl = safeHttpUrl(url, document.baseURI);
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

export function timeLabel(value, locale, format) {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    try {
        return new Intl.DateTimeFormat(locale || undefined, format).format(date);
    } catch {
        return new Intl.DateTimeFormat(undefined, format).format(date);
    }
}

export function scaffold(root, t, label) {
    const id = 'u17m-panel-' + (++nextPanel);
    const launcher = button('', 'u17m-launcher');
    const badge = element('span', 'u17m-launch-badge');
    badge.hidden = true;
    launcher.append(element('span', 'u17m-chat-icon'), element('span', '', label), badge);
    launcher.setAttribute('aria-expanded', 'false');
    launcher.setAttribute('aria-controls', id);

    const close = iconButton(t('close'), '×');
    const notifications = iconButton(t('notifications'), '♢');
    notifications.hidden = true;
    const header = element('header', 'u17m-top',
        element('span', 'u17m-brand-icon', element('span', 'u17m-chat-icon')),
        element('h2', 'u17m-brand', label),
        element('div', 'u17m-top-actions', notifications, close),
    );
    const newChat = iconButton(t('new'), '+', null, 'u17m-create');
    const search = input(t('search'));
    search.maxLength = 100;
    search.hidden = true;
    const all = button(t('all'), 'u17m-filter');
    const unreadText = t('unread');
    const unread = button(unreadText.charAt(0).toUpperCase() + unreadText.slice(1), 'u17m-filter');
    all.setAttribute('aria-pressed', 'true');
    unread.setAttribute('aria-pressed', 'false');
    const inbox = element('div', 'u17m-inbox');
    const sidebar = element('nav', 'u17m-sidebar',
        element('div', 'u17m-inbox-header',
            element('div', 'u17m-inbox-heading', element('h3', '', t('inbox')), newChat),
            search,
            element('div', 'u17m-filters', all, unread),
        ),
        inbox,
    );
    sidebar.setAttribute('aria-label', t('conversations'));

    const placeholderButton = button(t('start_conversation'), 'u17m-button u17m-primary');
    const blank = element('div', 'u17m-blank',
        element('div', 'u17m-empty-icon', element('span', 'u17m-chat-icon')),
        element('h3', '', t('choose_thread')),
        element('p', '', t('choose_thread_hint')),
        placeholderButton,
    );
    const back = iconButton(t('back'), '←', null, 'u17m-back');
    const peer = element('div', 'u17m-peer');
    const settings = iconButton(t('settings'), '⋯');
    const threadHeader = element('header', 'u17m-thread-header', back, peer, settings);
    const timeline = element('div', 'u17m-timeline');
    timeline.tabIndex = 0;
    timeline.setAttribute('aria-label', t('messages'));
    const draftMeta = element('div', 'u17m-draft-meta');
    draftMeta.hidden = true;
    const draft = element('textarea', 'u17m-draft');
    draft.placeholder = t('compose');
    draft.setAttribute('aria-label', t('compose'));
    draft.rows = 1;
    const attach = iconButton(t('attach'), '+', null, 'u17m-attach');
    const file = element('input', '');
    file.type = 'file';
    file.multiple = true;
    file.hidden = true;
    const mention = iconButton(t('mention'), '@');
    const send = button(t('send'), 'u17m-button u17m-primary u17m-send');
    send.type = 'submit';
    const form = element('form', 'u17m-compose', draftMeta,
        element('div', 'u17m-composer-row', attach, file, mention, draft, send),
    );
    const thread = element('section', 'u17m-thread', threadHeader, timeline, form);
    thread.hidden = true;
    thread.setAttribute('aria-label', t('messages'));

    const body = element('div', 'u17m-body', sidebar, element('div', 'u17m-main', blank, thread));
    const status = element('div', 'u17m-status');
    status.setAttribute('role', 'status');
    status.hidden = true;
    const dialog = element('dialog', 'u17m-dialog');
    const panel = element('section', 'u17m-panel', header, body, status, dialog);
    panel.id = id;
    panel.hidden = true;
    panel.setAttribute('aria-label', label);
    root.replaceChildren(launcher, panel);

    return {
        launcher, badge, close, notifications, newChat, search, all, unread, inbox, placeholderButton,
        blank, back, peer, settings, timeline, draftMeta, draft, attach, file, mention, send, form, thread,
        status, dialog, panel,
    };
}

export function renderMessage(message, { t, config, client, locale, action }) {
    const row = element('article', 'u17m-message');
    row.dataset.messageId = String(message.id);
    row.dataset.mine = String(message.is_mine);
    const name = message.is_mine ? t('you') : message.sender_name;
    const timestamp = element('time', '', timeLabel(message.created_at, locale, { timeStyle: 'short' }));
    timestamp.dateTime = message.created_at;
    timestamp.title = timeLabel(message.created_at, locale, { dateStyle: 'medium', timeStyle: 'short' });

    const receipts = message.receipts;
    let delivery = null;
    if (receipts && receipts.recipients > 0) {
        const status = receipts.read === receipts.recipients ? 'read' : receipts.delivered === receipts.recipients ? 'delivered' : 'sent';
        delivery = element('span', 'u17m-delivery', t(status));
        if (receipts.recipients > 1) delivery.title = t('read') + ' ' + receipts.read + '/' + receipts.recipients;
    }
    const meta = element('div', 'u17m-message-meta', element('strong', '', name), timestamp,
        message.edited_at && !message.deleted_at ? element('span', '', t('edited')) : null, delivery);

    const bubble = element('div', 'u17m-bubble');
    if (message.deleted_at) {
        bubble.append(element('em', '', t('message_deleted')));
    } else {
        if (message.reply_to) {
            const quote = button('', 'u17m-quote', () => action('jump', message.reply_to));
            quote.title = t('jump_to_message');
            quote.append(element('strong', '', message.reply_to.sender_name), element('span', '', message.reply_to.text));
            bubble.append(quote);
        }
        if (message.text) bubble.append(element('p', 'u17m-message-text', message.text));
        if (message.mentions.includes(config.user.id)) bubble.append(element('span', 'u17m-mentioned', t('you_were_mentioned')));

        for (const attachment of message.attachments) {
            const target = safeHttpUrl(attachment.download_url, client.base, true);
            if (!target) continue;
            const link = element('a', 'u17m-file', element('span', '', attachment.name));
            link.href = target;
            link.download = attachment.name;
            const preview = safeHttpUrl(attachment.preview_url, client.base, true);
            if (preview) {
                const image = element('img', 'u17m-media');
                image.src = preview;
                image.alt = attachment.name;
                image.loading = 'lazy';
                link.prepend(image);
            }
            bubble.append(link);
        }
    }

    const reactions = element('div', 'u17m-reactions');
    for (const reaction of message.reactions) {
        const toggle = button(reaction.emoji + ' ' + reaction.count, 'u17m-reaction', () => action('react', message, reaction.mine ? null : reaction.emoji));
        toggle.setAttribute('aria-pressed', String(reaction.mine));
        reactions.append(toggle);
    }

    const actions = element('details', 'u17m-message-actions');
    const summary = element('summary', 'u17m-icon-button', '⋯');
    summary.title = t('action_menu');
    summary.setAttribute('aria-label', t('action_menu'));
    const menu = element('div', 'u17m-action-items');
    const item = (label, kind) => button(t(label), 'u17m-action', () => {
        actions.open = false;
        action(kind, message);
    });
    if (!message.deleted_at && config.features.reactions && config.reactions.length) {
        const choices = element('div', 'u17m-reaction-options');
        choices.setAttribute('aria-label', t('react'));
        config.reactions.forEach(emoji => {
            const mine = message.reactions.some(reaction => reaction.mine && reaction.emoji === emoji);
            const choose = button(emoji, 'u17m-icon-button', () => {
                actions.open = false;
                action('react', message, mine ? null : emoji);
            });
            choose.title = t('react') + ' ' + emoji;
            choices.append(choose);
        });
        menu.append(choices);
    }
    if (config.features.replies && !message.deleted_at) menu.append(item('reply', 'reply'));
    if (message.can_edit) menu.append(item('edit', 'edit'));
    if (config.features.delete_for_me) menu.append(item('hide', 'hide'));
    if (message.can_delete_for_all) menu.append(item('delete', 'delete'));
    row.append(avatar(name, message.sender_avatar_url, { small: true }),
        element('div', 'u17m-message-content', meta, bubble, reactions));
    if (menu.childElementCount) {
        actions.append(summary, menu);
        actions.addEventListener('toggle', () => {
            if (!actions.open) return;
            const bounds = row.closest('.u17m-timeline')?.getBoundingClientRect();
            if (!bounds) return;
            const anchor = summary.getBoundingClientRect();
            const above = anchor.top - bounds.top;
            const below = bounds.bottom - anchor.bottom;
            actions.dataset.openDown = String(above < menu.offsetHeight && below > above);
            actions.dataset.alignEnd = String(bounds.right - anchor.left < menu.offsetWidth);
        });
        row.append(actions);
    }
    return row;
}
