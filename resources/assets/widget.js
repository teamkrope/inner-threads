import { createInnerThreadsClient, echoSubscribe, messageFingerprint, messagePayload, newMessageId } from './client.js';
import { avatar, button, element, iconButton, renderMessage, scaffold, timeLabel } from './dom.js';
import { confirmAction, showMentions, showPicker, showSettings } from './dialogs.js';

const mounted = new WeakMap();
const conversationPath = id => 'conversations/' + id;
const messagesPath = id => conversationPath(id) + '/messages';
const capitalize = text => text.charAt(0).toUpperCase() + text.slice(1);

function stringsFrom(root) {
    try {
        const result = JSON.parse(root.dataset.strings || '{}');
        return result && typeof result === 'object' ? result : {};
    } catch {
        return {};
    }
}

export function mountInnerThreads(root, options = {}) {
    if (!(root instanceof HTMLElement)) throw new TypeError('Inner Threads requires an HTML mount element.');
    if (mounted.has(root)) return mounted.get(root);

    const widget = new InnerThreadsWidget(root, options);
    const handle = {
        open: id => widget.open(id),
        close: () => widget.close(),
        refresh: () => widget.refresh(),
        destroy: () => {
            widget.destroy();
            mounted.delete(root);
        },
    };
    mounted.set(root, handle);

    return handle;
}

class InnerThreadsWidget {
    constructor(root, options) {
        this.root = root;
        this.label = options.label ?? root.dataset.label ?? 'Inner Threads';
        this.locale = options.locale ?? root.dataset.locale;
        this.strings = { ...stringsFrom(root), ...options.strings };
        this.t = key => this.strings[key] ?? capitalize(key.replaceAll('_', ' '));
        root.classList.add('inner-threads');
        root.dataset.mode = (options.mode ?? root.dataset.mode) === 'inline' ? 'inline' : 'floating';
        root.dataset.side = (options.side ?? root.dataset.side) === 'left' ? 'left' : 'right';
        const theme = options.theme ?? root.dataset.theme;
        root.dataset.theme = ['light', 'dark', 'auto'].includes(theme) ? theme : 'light';
        const accent = options.accent ?? root.dataset.accent;
        if (typeof accent === 'string' && /^#[0-9a-f]{6}$/i.test(accent)) root.style.setProperty('--inner-threads-accent', accent);

        this.client = options.client ?? createInnerThreadsClient(options.api ?? root.dataset.api, {
            csrf: options.csrf ?? (() => document.querySelector('meta[name="csrf-token"]')?.content || root.dataset.csrf),
            ...options.transport,
        });
        this.subscribe = options.subscribe ?? (globalThis.Echo?.private ? echoSubscribe(globalThis.Echo) : null);
        this.refs = scaffold(root, this.t, this.label);
        this.inline = root.dataset.mode === 'inline';
        this.isOpen = this.inline;
        this.listeners = new AbortController();
        this.selectionEpoch = 0;
        this.inbox = [];
        this.extra = new Map();
        this.messages = new Map();
        this.signals = new Map();
        this.noticeSeen = new Map();
        this.files = [];
        this.mentions = new Set();
        this.deliveredThrough = 0;
        this.readThrough = 0;
        this.isUnreadOnly = false;
        this.ready = null;
        this.localEvents(options);

        if (this.inline) this.showPanel();
        void this.boot();
    }

    localEvents(options) {
        const r = this.refs;
        const on = (node, name, listener, eventOptions) => node.addEventListener(name, listener, { ...eventOptions, signal: this.listeners.signal });
        r.launcher.hidden = this.inline;
        r.close.hidden = this.inline;
        on(r.launcher, 'click', () => this.isOpen ? this.close() : void this.open());
        on(r.close, 'click', () => this.close());
        on(r.newChat, 'click', () => this.config && showPicker(this));
        on(r.placeholderButton, 'click', () => this.config ? showPicker(this) : void this.boot());
        on(r.settings, 'click', () => this.selected && showSettings(this, this.selected));
        on(r.back, 'click', () => {
            this.clearSelection();
            r.inbox.querySelector('button')?.focus();
        });
        on(r.all, 'click', () => this.filterUnread(false));
        on(r.unread, 'click', () => this.filterUnread(true));
        on(r.search, 'input', () => this.queueSearch());
        on(r.attach, 'click', () => {
            if (this.editing) this.status(this.t('attach_first'), true);
            else r.file.click();
        });
        on(r.file, 'change', () => {
            this.addFiles(Array.from(r.file.files));
            r.file.value = '';
        });
        on(r.mention, 'click', () => this.selected && showMentions(this, this.selected));
        on(r.draft, 'input', () => this.updateDraft());
        on(r.draft, 'keydown', event => {
            if (options.enterToSend === false || event.isComposing || event.key !== 'Enter' || event.shiftKey) return;
            event.preventDefault();
            if (!r.send.disabled) void this.send();
        });
        on(r.draft, 'paste', event => {
            const files = Array.from(event.clipboardData?.files ?? []);
            if (!files.length || !this.config.features.attachments || this.editing) return;
            event.preventDefault();
            this.addFiles(files);
        });
        on(r.form, 'submit', event => {
            event.preventDefault();
            void this.send();
        });
        on(r.timeline, 'scroll', () => void this.markVisible(), { passive: true });
        on(r.notifications, 'click', () => void this.toggleNotifications());
        on(this.root, 'keydown', event => {
            if (event.key === 'Escape' && !r.dialog.open && this.isOpen && !this.inline && !event.defaultPrevented) this.close();
        });
        on(this.root, 'inner-threads:open', event => void this.open(event.detail?.conversationId));
        on(document, 'visibilitychange', () => {
            if (!document.hidden) void this.refresh();
        });
        on(window, 'online', () => void this.refresh());
    }

    boot() {
        if (this.ready) return this.ready;
        this.status(this.t('loading'));
        this.ready = this.client.get('bootstrap').then(async config => {
            if (this.destroyed) return false;
            this.config = config;
            this.refs.search.hidden = !config.features.search;
            this.refs.draft.maxLength = config.limits.text;
            this.refs.file.accept = config.limits.mime_types.join(',');
            this.restoreNotifications();
            await this.loadInbox();
            if (this.destroyed) return false;
            this.connect();
            this.schedule();
            this.status('');
            return true;
        }).catch(error => {
            this.ready = null;
            if (!this.destroyed) this.fail(error);
            return false;
        });
        return this.ready;
    }

    showPanel() {
        this.refs.panel.hidden = false;
        this.refs.launcher.setAttribute('aria-expanded', 'true');
    }

    async open(conversationId) {
        if (this.destroyed) return;
        this.isOpen = true;
        this.showPanel();
        if (!await this.boot() || !this.isOpen) return;
        if (conversationId) await this.openChat(conversationId);
        else {
            this.refs.newChat.focus();
            await this.refresh();
        }
    }

    close() {
        if (this.inline || !this.isOpen) return;
        this.isOpen = false;
        this.refs.dialog.close();
        this.refs.panel.hidden = true;
        this.refs.launcher.setAttribute('aria-expanded', 'false');
        this.refs.launcher.focus();
    }

    destroy() {
        this.destroyed = true;
        this.selectionEpoch++;
        this.listeners.abort();
        this.searchAbort?.abort();
        clearTimeout(this.pollTimer);
        clearTimeout(this.searchTimer);
        this.unsubscribe?.();
        this.root.replaceChildren();
    }

    connect() {
        const { channel, event } = this.config.realtime;
        if (!channel || !this.subscribe) return;
        try {
            this.unsubscribe = this.subscribe({
                channel, event,
                onSignal: signal => {
                    if (!signal?.conversation_id) return;
                    if (signal.conversation_id === this.selected?.id && signal.message_id) this.signals.set(signal.message_id, signal.kind);
                    if (signal.kind === 'group') this.extra.delete(signal.conversation_id);
                    void this.refresh();
                },
                onStatus: healthy => {
                    this.live = Boolean(healthy);
                    this.schedule();
                },
            });
        } catch {
            this.live = false;
        }
    }

    schedule() {
        clearTimeout(this.pollTimer);
        if (this.destroyed || !this.config) return;
        const { poll_interval_ms, heartbeat_interval_ms } = this.config.realtime;
        this.pollTimer = setTimeout(async () => {
            if (!document.hidden || this.notificationsEnabled) await this.refresh();
            this.schedule();
        }, this.live ? heartbeat_interval_ms : poll_interval_ms);
    }

    async refresh() {
        if (!this.config || this.destroyed || this.refreshing) return;
        this.refreshing = true;
        try {
            await Promise.all([this.loadInbox(), this.isOpen && !this.jumped ? this.syncThread() : null]);
        } catch (error) {
            if (!this.destroyed) this.fail(error);
        } finally {
            this.refreshing = false;
        }
    }

    async loadInbox() {
        const data = await this.client.get('conversations');
        if (this.destroyed) return;
        this.inbox = data.conversations;
        this.firstCursor = data.next_cursor;
        if (!this.extra.size) this.nextCursor = this.firstCursor;
        this.notify(data.conversations);
        this.refs.badge.hidden = data.unread_total === 0;
        this.refs.badge.textContent = data.unread_total > 99 ? '99+' : String(data.unread_total);
        this.refs.launcher.setAttribute('aria-label', data.unread_total ? this.label + ' · ' + data.unread_total + ' ' + this.t('unread') : this.label);
        this.renderInbox();
    }

    async moreInbox() {
        if (!this.nextCursor || this.loadingInbox) return;
        this.loadingInbox = true;
        try {
            const data = await this.client.get('conversations', { cursor: this.nextCursor });
            data.conversations.forEach(chat => this.extra.set(chat.id, chat));
            this.nextCursor = data.next_cursor;
            this.renderInbox();
        } catch (error) {
            this.fail(error);
        } finally {
            this.loadingInbox = false;
        }
    }

    filterUnread(enabled) {
        this.isUnreadOnly = enabled;
        this.refs.all.setAttribute('aria-pressed', String(!enabled));
        this.refs.unread.setAttribute('aria-pressed', String(enabled));
        this.renderInbox();
    }

    queueSearch() {
        clearTimeout(this.searchTimer);
        this.searchAbort?.abort();
        this.searchingFor = this.refs.search.value.trim();
        this.searchHits = null;
        this.renderInbox();
        if (this.searchingFor.length < 2) return;

        this.searchTimer = setTimeout(async () => {
            const query = this.searchingFor;
            const aborter = new AbortController();
            this.searchAbort = aborter;
            try {
                const data = await this.client.get('search', { q: query }, aborter.signal);
                if (this.searchingFor !== query || aborter.signal.aborted) return;
                this.searchHits = data;
                this.renderInbox();
            } catch (error) {
                if (!aborter.signal.aborted) this.fail(error);
            }
        }, 220);
    }

    renderInbox() {
        const entries = new Map(this.extra);
        this.inbox.forEach(chat => entries.set(chat.id, chat));
        const chats = [...entries.values()].sort((a, b) => (b.latest?.id ?? 0) - (a.latest?.id ?? 0) || b.id - a.id)
            .filter(chat => !this.isUnreadOnly || chat.unread_count > 0);
        const viewKey = JSON.stringify([chats, this.searchingFor, this.searchHits, this.selected?.id, this.nextCursor]);
        if (this.inboxView === viewKey) return;
        this.inboxView = viewKey;

        if (this.searchingFor?.length >= 2) {
            this.renderSearch();
            return;
        }

        const items = chats.map(chat => {
            const item = button('', 'inner-threads-chat-row', () => void this.openChat(chat.id));
            item.setAttribute('aria-current', this.selected?.id === chat.id ? 'true' : 'false');
            const description = chat.latest?.text || (chat.type === 'group' ? this.t('group') : this.t('direct'));
            const title = element('span', 'inner-threads-chat-title', chat.title);
            const info = element('span', 'inner-threads-chat-info', title, element('span', 'inner-threads-chat-preview', description));
            const count = chat.unread_count ? element('span', 'inner-threads-count', chat.unread_count > 99 ? '99+' : String(chat.unread_count)) : null;
            const time = chat.latest ? element('span', '', timeLabel(chat.latest.created_at, this.locale, { month: 'short', day: 'numeric' })) : null;
            item.append(avatar(chat.title, chat.avatar_url), info, element('span', 'inner-threads-chat-meta', time, count));

            return item;
        });
        if (!items.length) items.push(element('p', 'inner-threads-subtle inner-threads-inbox-empty', this.t(this.isUnreadOnly ? 'no_results' : 'no_threads')));
        if (this.nextCursor) items.push(button(this.t('load_more'), 'inner-threads-button inner-threads-load', () => void this.moreInbox()));
        this.refs.inbox.replaceChildren(...items);
    }

    renderSearch() {
        const hits = this.searchHits;
        if (!hits) {
            this.refs.inbox.replaceChildren(element('p', 'inner-threads-subtle inner-threads-inbox-empty', this.t('loading')));
            return;
        }

        const sections = [];
        const add = (title, list, make) => {
            if (list.length) sections.push(element('h4', 'inner-threads-search-label', this.t(title)), ...list.map(make));
        };
        add('people', hits.people, person => button(person.name, 'inner-threads-result', () => void this.startDirect(person.id)));
        add('groups', hits.groups, chat => button(chat.title, 'inner-threads-result', () => void this.openChat(chat.id)));
        add('messages', hits.messages, message => button(message.text, 'inner-threads-result', () => void this.openChat(message.conversation_id, message.id)));
        if (!sections.length) sections.push(element('p', 'inner-threads-subtle inner-threads-inbox-empty', this.t('no_results')));
        if (hits.message_scan_truncated) sections.push(element('p', 'inner-threads-subtle inner-threads-inbox-empty', this.t('search_recent')));
        this.refs.inbox.replaceChildren(...sections);
    }

    async startDirect(id) {
        try {
            const { conversation } = await this.client.write('POST', 'conversations/direct', { user_id: id });
            this.refs.dialog.close();
            this.resetSearch();
            await this.openChat(conversation.id);
            await this.loadInbox();
        } catch (error) {
            this.fail(error);
        }
    }

    resetSearch() {
        if (!this.refs.search.value) return;
        this.refs.search.value = '';
        this.queueSearch();
    }

    async openChat(id, messageId = null) {
        const epoch = ++this.selectionEpoch;
        this.selected = null;
        this.jumped = false;
        this.signals.clear();
        this.messages.clear();
        this.clearDraft();
        this.status(this.t('loading'));

        try {
            const [detail, result] = await Promise.all([
                this.client.get(conversationPath(id)),
                this.client.get(messagesPath(id), messageId ? { before: messageId + 1 } : undefined),
            ]);
            if (epoch !== this.selectionEpoch) return;
            this.selected = detail.conversation;
            this.deliveredThrough = this.readThrough = this.selected.read_through;
            this.nextBefore = result.next_before;
            this.jumped = Boolean(messageId);
            this.messages = new Map(result.messages.map(message => [message.id, message]));
            this.renderInbox();
            this.renderHeader();
            this.renderTimeline(messageId ? 'top' : 'bottom');
            this.status('');
            if (messageId) this.highlight(messageId);
            else {
                this.refs.draft.focus({ preventScroll: true });
                void this.markVisible();
            }
        } catch (error) {
            if (epoch !== this.selectionEpoch) return;
            this.clearSelection();
            this.fail(error);
        }
    }

    clearSelection() {
        this.selectionEpoch++;
        this.selected = null;
        this.jumped = false;
        this.messages.clear();
        this.clearDraft();
        this.renderHeader();
        this.renderInbox();
        this.refs.timeline.replaceChildren();
    }

    applyConversation(conversation) {
        if (conversation.id !== this.selected?.id) return;
        this.selected = conversation;
        this.renderHeader();
    }

    renderHeader() {
        const r = this.refs;
        const chat = this.selected;
        this.root.dataset.thread = String(Boolean(chat));
        r.thread.hidden = !chat;
        r.blank.hidden = Boolean(chat);
        if (!chat) return;
        const description = chat.type === 'group'
            ? chat.member_count + ' ' + this.t('members').toLowerCase() : this.t('direct');
        const key = JSON.stringify([chat.title, chat.avatar_url, description]);
        if (this.headerKey !== key) {
            this.headerKey = key;
            r.peer.replaceChildren(avatar(chat.title, chat.avatar_url), element('div', '',
                element('h3', '', chat.title), element('span', 'inner-threads-subtle', description),
            ));
        }
        r.attach.hidden = !this.config.features.attachments;
        r.mention.hidden = !this.config.features.mentions || chat.type !== 'group';
    }

    async syncThread() {
        if (!this.selected) return;
        const id = this.selected.id;
        const epoch = this.selectionEpoch;
        const signals = new Map(this.signals);
        this.signals.clear();

        try {
            const [detail, page] = await Promise.all([
                this.client.get(conversationPath(id)),
                this.client.get(messagesPath(id)),
            ]);
            if (epoch !== this.selectionEpoch) return;
            const latest = page.messages;
            const previousLast = this.ordered().at(-1)?.id;
            const earliestNew = latest[0]?.id;
            const newest = latest.at(-1)?.id;
            if (previousLast && earliestNew > previousLast && page.next_before) {
                const complete = await this.catchUp(id, previousLast, epoch);
                if (epoch !== this.selectionEpoch) return;
                if (!complete) this.nextBefore = page.next_before;
            }

            let updated = false;
            if (!previousLast) this.nextBefore = page.next_before;
            const retained = new Set(latest.map(message => message.id));
            for (const key of this.messages.keys()) {
                const covered = (!page.next_before || key >= earliestNew) && (!newest || key <= newest);
                if (covered && !retained.has(key)) {
                    this.messages.delete(key);
                    updated = true;
                }
            }
            updated = this.merge(latest) || updated;
            for (const [messageId, kind] of signals) {
                if (retained.has(messageId) || !this.messages.has(messageId) || kind === 'message') continue;
                updated = await this.syncOne(id, messageId, epoch) || updated;
                if (epoch !== this.selectionEpoch) return;
            }
            this.applyConversation(detail.conversation);
            if (updated || previousLast !== this.ordered().at(-1)?.id) this.renderTimeline();
            await this.markVisible();
        } catch (error) {
            if (epoch !== this.selectionEpoch) return;
            if (error.status === 404) {
                this.extra.delete(id);
                this.clearSelection();
                this.status(this.t('unavailable'), true);
                return;
            }
            throw error;
        }
    }

    async catchUp(id, cursor, epoch) {
        for (let page = 0; cursor && page < 6; page++) {
            const result = await this.client.get(messagesPath(id), { after: cursor, limit: 100 });
            if (epoch !== this.selectionEpoch) return;
            this.merge(result.messages);
            cursor = result.next_after;
        }
        // Very long offline gaps restart at the latest page. Older pages remain available.
        if (cursor) this.messages.clear();
        return !cursor;
    }

    async syncOne(id, messageId, epoch) {
        try {
            const { message } = await this.client.get(messagesPath(id) + '/' + messageId);
            if (epoch !== this.selectionEpoch) return false;

            return this.merge([message]);
        } catch (error) {
            if (error.status !== 404) throw error;
            return epoch === this.selectionEpoch && this.messages.delete(messageId);
        }
    }

    merge(messages) {
        let changed = false;
        for (const message of messages) {
            const previous = this.messages.get(message.id);
            if (previous && JSON.stringify(previous) === JSON.stringify(message)) continue;
            this.messages.set(message.id, message);
            changed = true;
        }
        return changed;
    }

    ordered() {
        return [...this.messages.values()].sort((left, right) => left.id - right.id);
    }

    atBottom() {
        const timeline = this.refs.timeline;
        return timeline.scrollHeight - timeline.scrollTop - timeline.clientHeight < 70;
    }

    renderTimeline(move = 'auto') {
        const timeline = this.refs.timeline;
        const keepBottom = move === 'bottom' || (move === 'auto' && this.atBottom());
        const previousHeight = timeline.scrollHeight;
        const previousTop = timeline.scrollTop;
        const items = [];
        if (this.jumped) items.push(button(this.t('latest'), 'inner-threads-button inner-threads-load', () => void this.openChat(this.selected.id)));
        if (this.nextBefore) items.push(button(this.t('load_older'), 'inner-threads-button inner-threads-load', () => void this.moreHistory()));

        let day = '';
        const messages = this.ordered();
        for (const message of messages) {
            const label = timeLabel(message.created_at, this.locale, { dateStyle: 'medium' });
            if (day !== label) {
                day = label;
                items.push(element('div', 'inner-threads-date', label));
            }
            items.push(renderMessage(message, {
                t: this.t, config: this.config, client: this.client, locale: this.locale,
                action: (kind, entry, value) => this.messageAction(kind, entry, value),
            }));
        }
        if (!messages.length) items.push(element('p', 'inner-threads-subtle inner-threads-no-messages', this.t('no_messages')));
        timeline.replaceChildren(...items);

        if (keepBottom) timeline.scrollTop = timeline.scrollHeight;
        else if (move === 'prepend') timeline.scrollTop = previousTop + timeline.scrollHeight - previousHeight;
        else timeline.scrollTop = move === 'top' ? 0 : previousTop;
    }

    async moreHistory() {
        if (!this.nextBefore || this.loadingHistory || !this.selected) return;
        const epoch = this.selectionEpoch;
        this.loadingHistory = true;
        try {
            const data = await this.client.get(messagesPath(this.selected.id), { before: this.nextBefore });
            if (epoch !== this.selectionEpoch) return;
            this.merge(data.messages);
            this.nextBefore = data.next_before;
            this.renderTimeline('prepend');
        } catch (error) {
            this.fail(error);
        } finally {
            this.loadingHistory = false;
        }
    }

    highlight(id) {
        const message = this.refs.timeline.querySelector('[data-message-id="' + Number(id) + '"]');
        if (!message) return false;
        message.scrollIntoView({ block: 'center' });
        message.classList.add('inner-threads-highlight');
        setTimeout(() => message.classList.remove('inner-threads-highlight'), 1700);
        return true;
    }

    async markVisible() {
        if (!this.selected || !this.isOpen || this.jumped || document.hidden || this.marking) return;
        const latest = this.ordered().findLast(message => !message.is_mine && !message.deleted_at);
        if (!latest) return;
        const read = this.atBottom() && latest.id > this.readThrough;
        const deliver = this.config.features.receipts && latest.id > this.deliveredThrough;
        if (!read && !deliver) return;

        const epoch = this.selectionEpoch;
        this.marking = true;
        try {
            const data = await this.client.write('PUT', conversationPath(this.selected.id) + '/receipt',
                read ? { read_through: latest.id } : { delivered_through: latest.id });
            if (epoch === this.selectionEpoch) {
                this.readThrough = data.read_through;
                this.deliveredThrough = data.delivered_through;
                if (read) await this.loadInbox();
            }
        } catch (error) {
            if (epoch === this.selectionEpoch && error.status !== 404) this.fail(error);
        } finally {
            this.marking = false;
        }
    }

    updateDraft() {
        const r = this.refs;
        r.send.disabled = Boolean(this.sending) || (!r.draft.value.trim() && !this.files.length);
        r.send.textContent = this.t(this.sending ? 'sending' : this.editing ? 'save' : 'send');
        r.draft.disabled = Boolean(this.sending);
        r.draft.style.height = 'auto';
        r.draft.style.height = Math.min(120, r.draft.scrollHeight) + 'px';

        const chips = [];
        const chip = (label, remove) => element('div', 'inner-threads-chip', element('span', '', label), iconButton(this.t('remove') + ' ' + label, '×', remove));
        if (this.reply) chips.push(chip(this.t('replying') + ' ' + this.reply.sender_name, () => {
            this.reply = null;
            this.updateDraft();
        }));
        if (this.editing) chips.push(chip(this.t('editing'), () => this.clearDraft()));
        if (this.mentionAll) chips.push(chip('@' + this.t('mention_all'), () => {
            this.mentionAll = false;
            this.updateDraft();
        }));
        for (const id of this.mentions) {
            const member = this.selected?.members.find(person => person.id === id);
            if (member) chips.push(chip('@' + member.name, () => {
                this.mentions.delete(id);
                this.updateDraft();
            }));
        }
        this.files.forEach((file, index) => chips.push(chip(file.name, () => {
            this.files.splice(index, 1);
            this.updateDraft();
        })));
        r.draftMeta.hidden = !chips.length;
        r.draftMeta.replaceChildren(...chips);
    }

    clearDraft() {
        this.refs.draft.value = '';
        this.editing = null;
        this.reply = null;
        this.mentions.clear();
        this.mentionAll = false;
        this.files = [];
        this.retry = null;
        this.updateDraft();
    }

    addFiles(files) {
        if (!this.config.features.attachments || this.editing || this.sending) return;
        let rejected = false;
        for (const file of files) {
            if (this.files.length >= this.config.limits.files || file.size > this.config.limits.file_bytes) rejected = true;
            else this.files.push(file);
        }
        if (rejected) this.status(this.t('file_limit'), true);
        this.updateDraft();
    }

    async send() {
        if (!this.selected || this.sending || this.refs.send.disabled) return;
        const id = this.selected.id;
        const epoch = this.selectionEpoch;
        const editing = this.editing;
        const text = this.refs.draft.value.trim();
        const parts = { text, reply_to_id: this.reply?.id, attachments: [...this.files] };
        if (this.config.features.mentions && this.selected.type === 'group') {
            parts.mentions = [...this.mentions];
            parts.mention_all = Boolean(this.mentionAll);
        }
        this.sending = true;
        this.status('');
        this.updateDraft();

        try {
            let response;
            if (editing) {
                const update = { text };
                if (parts.mentions) Object.assign(update, { mentions: parts.mentions, mention_all: parts.mention_all });
                response = await this.client.write('PATCH', messagesPath(id) + '/' + editing.id, update);
            } else {
                const fingerprint = messageFingerprint(parts);
                if (this.retry?.fingerprint !== fingerprint) this.retry = { fingerprint, id: newMessageId() };
                response = await this.client.write('POST', messagesPath(id), messagePayload({ ...parts, client_id: this.retry.id }));
            }

            if (epoch !== this.selectionEpoch) return;
            this.clearDraft();
            if (this.jumped && !editing) {
                await this.openChat(id);
            } else {
                this.merge([response.message]);
                this.renderTimeline(editing ? 'auto' : 'bottom');
            }
            await this.loadInbox();
        } catch (error) {
            if (epoch === this.selectionEpoch) this.fail(error);
        } finally {
            this.sending = false;
            this.updateDraft();
            if (epoch === this.selectionEpoch) this.refs.draft.focus({ preventScroll: true });
        }
    }

    messageAction(kind, message, value) {
        if (kind === 'jump') {
            if (!this.highlight(message.id)) void this.openChat(this.selected.id, message.id);
            return;
        }
        if (kind === 'reply' || kind === 'edit') {
            if (this.sending) return;
            if (kind === 'edit') {
                this.clearDraft();
                this.editing = message;
                this.mentions = new Set(message.mentions);
                this.refs.draft.value = message.text;
            } else {
                if (this.editing) this.clearDraft();
                this.reply = message;
            }
            this.updateDraft();
            this.refs.draft.focus({ preventScroll: true });
            return;
        }

        const id = this.selected.id;
        const epoch = this.selectionEpoch;
        const path = messagesPath(id) + '/' + message.id;
        const run = async () => {
            if (kind === 'react') {
                const { message: updated } = await this.client.write('PUT', path + '/reaction', { emoji: value });
                if (epoch !== this.selectionEpoch) return;
                this.merge([updated]);
            } else {
                await this.client.write('DELETE', path, { scope: kind === 'hide' ? 'me' : 'everyone' });
                if (epoch !== this.selectionEpoch) return;
                if (kind === 'hide') this.messages.delete(message.id);
                else await this.syncOne(id, message.id, epoch);
                if (this.reply?.id === message.id || this.editing?.id === message.id) this.clearDraft();
            }
            if (epoch !== this.selectionEpoch) return;
            this.renderTimeline();
            await this.loadInbox();
        };

        if (kind === 'delete') confirmAction(this, 'delete_check', 'delete', run);
        else void run().catch(error => this.fail(error));
    }

    restoreNotifications() {
        if (!this.config.features.browser_notifications || !('Notification' in window)) return;
        this.refs.notifications.hidden = false;
        this.notificationKey = 'inner-threads-notify:' + new URL(this.client.base).pathname + ':' + this.config.user.id;
        try {
            this.notificationsEnabled = Notification.permission === 'granted' && localStorage.getItem(this.notificationKey) === '1';
        } catch {
            this.notificationsEnabled = false;
        }
        this.updateNotificationButton();
    }

    updateNotificationButton() {
        const label = this.t(this.notificationsEnabled ? 'disable_notifications' : 'notifications');
        this.refs.notifications.title = label;
        this.refs.notifications.setAttribute('aria-label', label);
        this.refs.notifications.setAttribute('aria-pressed', String(Boolean(this.notificationsEnabled)));
    }

    async toggleNotifications() {
        this.notificationsEnabled = !this.notificationsEnabled && (await Notification.requestPermission()) === 'granted';
        if (Notification.permission === 'denied') this.status(this.t('notification_denied'), true);
        try {
            localStorage.setItem(this.notificationKey, this.notificationsEnabled ? '1' : '0');
        } catch {
            // The current-page preference still works in privacy mode.
        }
        this.updateNotificationButton();
    }

    notify(chats) {
        for (const chat of chats) {
            const last = this.noticeSeen.get(chat.id) ?? 0;
            const latest = chat.latest;
            this.noticeSeen.set(chat.id, Math.max(last, latest?.id ?? 0));
            if (!this.noticeReady || !this.notificationsEnabled || !document.hidden || chat.muted
                || !chat.unread_count || !latest || latest.is_mine || latest.id <= last) continue;
            try {
                const notification = new Notification(this.t('new_message'), { tag: this.notificationKey + ':' + chat.id });
                notification.onclick = () => {
                    window.focus();
                    void this.open(chat.id);
                    notification.close();
                };
            } catch {
                // Some mobile browsers require native push for system notifications.
            }
        }
        this.noticeReady = true;
    }

    status(text, error = false) {
        const status = this.refs.status;
        status.hidden = !text;
        status.dataset.error = String(error);
        status.textContent = text;
    }

    errorText(error) {
        if ([401, 419].includes(error.status)) return this.t('session_expired');
        if (error.status === 422 && error.message) return error.message;
        return this.t('error');
    }

    fail(error) {
        const text = this.errorText(error);
        if (this.refs.dialog.open && this.dialogStatus) {
            this.dialogStatus.textContent = text;
            this.dialogStatus.hidden = false;
            return;
        }
        this.status(text, true);
        if (!this.ready) this.refs.status.append(button(this.t('retry'), 'inner-threads-button', () => void this.boot()));
    }
}

export { createInnerThreadsClient, echoSubscribe } from './client.js';
