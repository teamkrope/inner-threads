import { createInnerThreadsClient, echoSubscribe, messageFingerprint, messagePayload, newMessageId } from './client.js';
import { avatar, button, canDeleteForEveryone, createChatDates, element, groupMentionPattern, icon, iconButton, mentionPattern, mentionsEveryone, messageLinks, renderDraftAttachment, renderLinkPreview, renderMessage, scaffold, setOverlayOpen, timeLabel } from './dom.js';
import { showAttachment, showContact, showDraftAttachments, showMessageInfo, showReactionDetails, showStarred } from './details.js';
import { showConversationPicker, showMemberPicker } from './dialogs.js';
import { showProfile } from './profile.js';
import { canRecordVoice, captureVoice, voiceTime } from './voice.js';

const mounted = new WeakMap();
const historyWindow = 240;
const historyEdge = 96;
const goldenAngle = 137.507764;
const inboxFilters = ['all', 'unread', 'groups', 'archived'];
const composerEmoji = [
    '😀', '😁', '😂', '😅', '🤣', '😊', '🙂', '🙃', '😉', '😍', '🥰', '😘',
    '😎', '🤔', '😮', '😬', '😢', '😭', '🥺', '🥹', '😴', '😡', '🫡', '💀',
    '👍', '👎', '👏', '🙌', '🙏', '🤝', '👋', '🤦', '✅', '🔥', '🎉', '✨',
    '❤️', '💜', '💙', '💕', '💐', '👀', '💬', '📌', '🔧', '🚗', '☕',
];
const inboxParams = scope => scope === 'archived' ? { archived: 1 } : scope === 'unread' ? { unread: 1 } : {};

function canRequestNotifications() {
    if (!window.isSecureContext || typeof window.Notification?.requestPermission !== 'function') return false;
    try {
        return window.top.location.origin === window.location.origin;
    } catch {
        return false;
    }
}
const inboxState = () => ({ rows: null, extra: new Map(), cursor: null, request: 0, version: 0, loadingMore: false });
const conversationPath = id => 'conversations/' + id;
const messagesPath = id => conversationPath(id) + '/messages';
const capitalize = text => text.charAt(0).toUpperCase() + text.slice(1);

function dataOptions(value) {
    try {
        const result = JSON.parse(value || '{}');
        return result && typeof result === 'object' && !Array.isArray(result) ? result : {};
    } catch {
        return {};
    }
}

export function mountInnerThreads(root, options = {}) {
    if (!(root instanceof HTMLElement)) throw new TypeError('Inner Threads requires an HTML mount element.');
    if (mounted.has(root)) return mounted.get(root);

    const widget = new InnerThreadsWidget(root, options);
    const handle = {
        open: (id, { focus = true } = {}) => widget.open(id, { focus }),
        close: () => widget.close(),
        refresh: () => widget.refresh(),
        getUnreadCount: () => widget.unreadCount,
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
        this.strings = { ...dataOptions(root.dataset.strings), ...options.strings };
        this.dates = createChatDates(this.locale, { ...dataOptions(root.dataset.dates), ...options.dates }, this.strings);
        this.t = key => this.strings[key] ?? capitalize(key.replaceAll('_', ' '));
        root.classList.add('inner-threads');
        this.defaultExpanded = (options.view ?? root.dataset.view) === 'expanded';
        root.dataset.expanded = 'false';
        root.dataset.thread = 'false';
        root.dataset.mode = (options.mode ?? root.dataset.mode) === 'inline' ? 'inline' : 'floating';
        root.dataset.side = (options.side ?? root.dataset.side) === 'left' ? 'left' : 'right';
        const theme = options.theme ?? root.dataset.theme;
        this.defaultTheme = ['light', 'dark', 'auto'].includes(theme) ? theme : 'light';
        root.dataset.theme = this.defaultTheme;
        const accent = options.accent ?? root.dataset.accent;
        if (typeof accent === 'string' && /^#[0-9a-f]{6}$/i.test(accent)) root.style.setProperty('--inner-threads-accent', accent);

        this.client = options.client ?? createInnerThreadsClient(options.api ?? root.dataset.api, {
            csrf: options.csrf ?? (() => document.querySelector('meta[name="csrf-token"]')?.content || root.dataset.csrf),
            ...options.transport,
        });
        this.subscribe = options.subscribe ?? (globalThis.Echo?.private ? echoSubscribe(globalThis.Echo) : null);
        const showWatermark = options.showWatermark ?? (root.dataset.showWatermark !== 'false');
        this.refs = scaffold(root, this.t, this.label, showWatermark);
        this.inline = root.dataset.mode === 'inline';
        this.showLauncher = options.showLauncher ?? (root.dataset.showLauncher !== 'false');
        this.hostLaunchers = !this.inline && root.id
            ? Array.from(document.querySelectorAll('button[data-inner-threads-trigger]'))
                .filter(trigger => trigger.dataset.innerThreadsTrigger === root.id)
            : [];
        this.unreadCount = null;
        this.isOpen = this.inline;
        this.listeners = new AbortController();
        this.selectionEpoch = 0;
        this.inboxes = { active: inboxState(), unread: inboxState(), archived: inboxState() };
        this.inboxPeople = new Map();
        this.nextPeoplePage = 1;
        this.messages = new Map();
        this.localAttachments = options.localAttachments ?? root.hasAttribute('data-local-attachments');
        this.localMessages = new Map();
        this.localMessageSequence = 0;
        this.deleteSelection = new Map();
        this.senderColors = new Map();
        this.timelineRows = new Map();
        this.timelineDates = new Map();
        this.nextBefore = null;
        this.nextAfter = null;
        this.signals = new Map();
        this.noticeSeen = new Map();
        this.noticeFloor = null;
        this.files = [];
        this.voice = null;
        this.fileDragDepth = 0;
        this.mentions = new Set();
        this.typedMentions = new Map();
        this.deliveredThrough = 0;
        this.readThrough = 0;
        this.inboxFilter = 'all';
        this.ready = null;
        this.localEvents(options);

        if (this.inline) this.showPanel();
        void this.boot();
    }

    localEvents(options) {
        const r = this.refs;
        const on = (node, name, listener, eventOptions) => node.addEventListener(name, listener, { ...eventOptions, signal: this.listeners.signal });
        r.launcher.hidden = this.inline || !this.showLauncher;
        r.close.hidden = this.inline;
        if (typeof ResizeObserver === 'function') {
            const observer = new ResizeObserver(() => {
                const height = Math.max(r.form.offsetHeight, r.selectionBar.offsetHeight);
                r.panel.style.setProperty('--inner-threads-footer-height', height + 'px');
                if (this.flyout) this.positionFlyout();
            });
            observer.observe(r.form, { box: 'border-box' });
            observer.observe(r.selectionBar, { box: 'border-box' });
            observer.observe(r.panel, { box: 'border-box' });
            this.listeners.signal.addEventListener('abort', () => observer.disconnect(), { once: true });
        }
        on(r.statusDismiss, 'click', () => {
            this.status('');
            const target = r.drawer.hasAttribute('data-open') ? r.drawer.querySelector('button')
                : !r.selectionBar.hidden ? r.deleteSelection : r.form.hidden ? r.inboxOptions : r.draft;
            target?.focus({ preventScroll: true });
        });
        on(r.statusRetry, 'click', () => {
            r.statusRetry.disabled = true;
            void this.boot().finally(() => { r.statusRetry.disabled = false; });
        });
        for (const trigger of [r.launcher, ...this.hostLaunchers]) {
            on(trigger, 'click', () => this.isOpen ? this.close(trigger) : void this.open(undefined, { selectLatest: true, trigger }));
        }
        if (this.hostLaunchers.length) {
            this.unreadDescription = element('span', 'inner-threads-sr-only');
            this.unreadDescription.id = r.panel.id + '-unread';
            this.root.append(this.unreadDescription);
            for (const trigger of this.hostLaunchers) {
                trigger.setAttribute('aria-controls', r.panel.id);
                trigger.setAttribute('aria-expanded', 'false');
                const description = trigger.getAttribute('aria-describedby');
                trigger.setAttribute('aria-describedby', [description, this.unreadDescription.id].filter(Boolean).join(' '));
            }
        }
        on(r.close, 'click', () => this.close());
        on(r.browserNotifications, 'click', () => void this.enableNotifications(r.browserNotifications, r.expand));
        on(r.expand, 'click', () => this.setExpanded(this.root.dataset.expanded !== 'true'));
        on(r.inboxOptions, 'click', () => this.config && this.showInboxOptions());
        on(r.placeholderButton, 'click', () => this.config ? showConversationPicker(this) : void this.boot());
        on(r.peer, 'click', () => {
            if (this.selected) showContact(this, this.selected);
        });
        on(r.scrim, 'click', () => this.closeDrawer());
        on(r.back, 'click', () => this.backToInbox());
        for (const name of inboxFilters) on(r[name], 'click', () => this.filterInbox(name));
        on(r.search, 'input', () => this.queueSearch());
        on(r.attach, 'click', () => this.showAttachmentOptions());
        on(r.file, 'change', () => {
            this.addFiles(Array.from(r.file.files));
            r.file.value = '';
        });
        const draggingFiles = event => Array.from(event.dataTransfer?.types ?? []).includes('Files');
        on(r.thread, 'dragenter', event => {
            if (!draggingFiles(event)) return;
            event.preventDefault();
            this.fileDragDepth++;
            r.thread.toggleAttribute('data-file-drag', this.canAddFiles());
        });
        on(r.thread, 'dragover', event => {
            if (!draggingFiles(event)) return;
            event.preventDefault();
            const allowed = this.canAddFiles();
            event.dataTransfer.dropEffect = allowed ? 'copy' : 'none';
            r.thread.toggleAttribute('data-file-drag', allowed);
        });
        on(r.thread, 'dragleave', () => {
            if (this.fileDragDepth > 0) this.fileDragDepth--;
            if (!this.fileDragDepth) this.endFileDrag();
        });
        on(r.thread, 'drop', event => {
            this.endFileDrag();
            if (!draggingFiles(event)) return;
            event.preventDefault();
            this.addFiles(Array.from(event.dataTransfer.files));
        });
        on(r.emoji, 'click', () => this.openFlyout(r.emoji, r.emojis, 'emoji'));
        for (const emoji of composerEmoji) {
            r.emojis.append(button(emoji, 'inner-threads-emoji', () => {
                const { selectionStart, selectionEnd, value, maxLength } = r.draft;
                if (value.length - selectionEnd + selectionStart + emoji.length <= maxLength) {
                    r.draft.setRangeText(emoji, selectionStart, selectionEnd, 'end');
                    this.pruneMentions();
                    this.updateDraft();
                }
                this.closeFlyout();
                r.draft.focus({ preventScroll: true });
            }));
        }
        on(document, 'pointerdown', event => {
            if (this.flyout && !r.flyout.contains(event.target) && !this.flyout.anchor.contains(event.target)) this.closeFlyout();
        });
        on(r.draft, 'input', () => {
            this.pruneMentions();
            this.updateDraft();
            this.suggestMentions();
        });
        on(r.draft, 'keydown', event => {
            if (event.isComposing || this.handleMentionKey(event) || options.enterToSend === false || event.key !== 'Enter' || event.shiftKey) return;
            event.preventDefault();
            if (!r.send.disabled) void this.send();
        });
        on(r.draft, 'click', () => this.suggestMentions());
        on(r.draft, 'focusout', () => {
            if (this.flyout?.kind === 'mention') this.closeFlyout();
        });
        on(r.draft, 'paste', event => {
            const files = Array.from(event.clipboardData?.files ?? []);
            if (!files.length || !this.canAddFiles()) return;
            event.preventDefault();
            const text = event.clipboardData.getData('text/plain');
            if (messageLinks(text, this.client.base).length) {
                const { selectionStart, selectionEnd, value, maxLength } = r.draft;
                const remaining = Math.max(0, maxLength - value.length + selectionEnd - selectionStart);
                r.draft.setRangeText(text.slice(0, remaining), selectionStart, selectionEnd, 'end');
                this.pruneMentions();
            }
            this.addFiles(files);
        });
        on(r.dismissLink, 'click', () => {
            if (!this.linkDraft || this.sending) return;
            this.cancelLinkLookup();
            this.linkDraft.preview = null;
            this.paintLinkDraft();
            r.draft.focus({ preventScroll: true });
        });
        on(r.form, 'submit', event => {
            event.preventDefault();
            void this.send();
        });
        on(r.record, 'click', () => void this.recordVoice());
        on(r.voiceCancel, 'click', () => this.discardVoice());
        on(r.voicePause, 'click', () => this.toggleVoicePause());
        on(r.voiceStop, 'click', () => this.stopVoice(false));
        on(r.panel, 'play', event => {
            if (event.target.matches('.inner-threads-voice-audio')) this.pauseVoicePlayback(event.target);
        }, { capture: true });
        on(window, 'pagehide', () => {
            this.releaseVoice();
            this.pauseVoicePlayback();
            this.updateDraft();
        });
        on(r.cancelSelection, 'click', () => this.cancelDeleteSelection());
        on(r.deleteSelection, 'click', () => this.showDeleteOptions());
        on(r.timeline, 'change', event => {
            if (!event.target.matches('.inner-threads-message-select')) return;
            this.toggleDeleteSelection(Number(event.target.closest('[data-message-id]').dataset.messageId));
        });
        on(r.timeline, 'click', event => {
            if (!this.deleteSelection.size || event.target.matches('.inner-threads-message-select')) return;
            const row = event.target.closest('[data-message-id]');
            if (row) this.toggleDeleteSelection(Number(row.dataset.messageId));
        });
        on(r.timeline, 'scroll', () => {
            if (this.flyout && r.timeline.contains(this.flyout.anchor)) {
                const anchor = this.flyout.anchor.getBoundingClientRect();
                const viewport = r.timeline.getBoundingClientRect();
                if (anchor.bottom <= viewport.top || anchor.top >= viewport.bottom) this.closeFlyout();
                else this.positionFlyout();
            }
            const top = r.timeline.scrollTop;
            const movement = top - this.historyScrollTop;
            this.historyScrollTop = top;
            if (Math.abs(movement) > 1) this.historyAtEdge(movement < 0 ? 'before' : 'after');
            this.updateJump();
            void this.markVisible();
        }, { passive: true });
        on(r.timeline, 'wheel', event => {
            if (event.deltaY < 0 && r.timeline.scrollTop <= 1) this.historyAtEdge('before');
            if (event.deltaY > 0 && this.atBottom()) this.historyAtEdge('after');
        }, { passive: true });
        on(r.older, 'click', () => void this.moreHistory('before'));
        on(r.newer, 'click', () => void this.moreHistory('after'));
        on(r.latest, 'click', () => {
            if (!this.selected || this.deleteSelection.size) return;
            if (this.nextAfter !== null) {
                void this.openChat(this.selected.id);
            } else {
                r.timeline.scrollTop = r.timeline.scrollHeight;
                this.historyScrollTop = r.timeline.scrollTop;
                this.updateJump();
                r.draft.focus({ preventScroll: true });
            }
        });
        on(window, 'resize', () => {
            if (this.flyout) this.positionFlyout();
        });
        on(this.root, 'keydown', event => {
            if (event.key !== 'Escape' || event.defaultPrevented || event.repeat) return;
            if (this.flyout) this.closeFlyout(true);
            else if (r.attachmentPreview.hasAttribute('data-open')) this.closeAttachmentPreview();
            else if (r.drawer.hasAttribute('data-open')) this.closeDrawer();
            else if (this.deleteSelection.size) this.cancelDeleteSelection();
            else if (this.voice && !this.sending) this.discardVoice();
            else if (!this.inline && this.isOpen) {
                if (this.selected || this.openingChat) this.backToInbox();
                else this.close();
            } else if (this.root.dataset.expanded === 'true') this.setExpanded(false);
            else return;
            event.preventDefault();
            event.stopPropagation();
        });
        on(this.root, 'inner-threads:open', event => {
            void this.open(event.detail?.conversationId, { focus: event.detail?.focus !== false });
        });
        on(document, 'visibilitychange', () => {
            if (!document.hidden) void this.refresh();
        });
        on(window, 'focus', () => this.syncNotificationState());
        on(window, 'storage', event => {
            if (this.notificationKey && event.key === this.notificationKey) {
                this.notificationsOptedIn = event.newValue === '1';
                this.syncNotificationState();
            }
        });
        on(window, 'online', () => void this.refresh());
    }

    boot() {
        if (this.ready) return this.ready;
        this.ready = this.client.get('bootstrap').then(async config => {
            if (this.destroyed) return false;
            this.config = config;
            this.config.profile ??= { theme: null, notifications_muted: false, has_photo: false };
            this.directoryAvatar = config.user.avatar_url;
            this.root.dataset.theme = this.config.profile.theme ?? this.defaultTheme;
            this.refs.search.parentElement.hidden = !config.features.search;
            this.refs.search.hidden = !config.features.search;
            this.refs.groups.hidden = !config.features.groups;
            this.refs.draft.maxLength = config.limits.text;
            this.restoreNotifications();
            await Promise.all([this.loadInbox(), this.loadInboxPeople()]);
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
        const { panel } = this.refs;
        if (panel.hidden) {
            this.setExpanded(this.defaultExpanded, false);
            panel.hidden = false;
            if (!this.inline && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
                this.viewAnimation = panel.animate?.([
                    { opacity: 0, transform: 'translateY(5px)' },
                    { opacity: 1, transform: 'none' },
                ], { duration: 130, easing: 'ease-out' });
            }
        }
        this.setLauncherExpanded(true);
    }

    setLauncherExpanded(expanded) {
        for (const launcher of [this.refs.launcher, ...this.hostLaunchers]) {
            launcher.setAttribute('aria-expanded', String(expanded));
        }
    }

    async open(conversationId, { selectLatest = false, focus = true, trigger } = {}) {
        if (this.destroyed) return;
        if (!this.isOpen) this.opener = trigger ?? document.activeElement;
        this.isOpen = true;
        this.showPanel();
        if (!await this.boot() || !this.isOpen) return;
        const latest = this.inboxes[this.inboxScope].rows?.find(chat => !chat.unread_count);
        if (conversationId) await this.openChat(conversationId, null, focus);
        else if (selectLatest && !this.selected && latest && this.refs.panel.clientWidth > 700) {
            await this.openChat(latest.id, null, false);
        } else {
            if (focus) this.refs.inboxOptions.focus();
            await this.refresh();
        }
    }

    close(trigger = this.opener) {
        if (this.inline || !this.isOpen) return;
        this.isOpen = false;
        this.exitVoiceControls();
        this.pauseVoicePlayback();
        this.endFileDrag();
        this.closeAttachmentPreview(false);
        this.closeDrawer(false);
        this.closeFlyout();
        this.cancelDeleteSelection(false);
        this.viewAnimation?.cancel();
        this.refs.panel.hidden = true;
        this.setExpanded(false, false);
        this.setLauncherExpanded(false);
        this.opener = null;
        const focusTarget = trigger instanceof HTMLElement && trigger !== document.body && trigger.getClientRects().length
            ? trigger : this.refs.launcher;
        if (!focusTarget.hidden) focusTarget.focus({ preventScroll: true });
    }

    destroy() {
        this.closeAttachmentPreview(false);
        this.closeDrawer(false);
        this.closeFlyout();
        this.destroyed = true;
        this.viewAnimation?.cancel();
        this.selectionEpoch++;
        this.selectionAbort?.abort();
        this.listeners.abort();
        this.searchAbort?.abort();
        clearTimeout(this.pollTimer);
        clearTimeout(this.searchTimer);
        this.unsubscribe?.();
        this.releaseVoice();
        this.pauseVoicePlayback();
        this.cancelLinkLookup();
        this.clearDraftFiles();
        for (const messages of this.localMessages.values()) {
            for (const message of messages) {
                for (const file of message.attachments) URL.revokeObjectURL(file.download_url);
            }
        }
        this.localMessages.clear();
        for (const trigger of this.hostLaunchers) {
            trigger.removeAttribute('aria-controls');
            trigger.setAttribute('aria-expanded', 'false');
            const descriptions = (trigger.getAttribute('aria-describedby') ?? '').split(/\s+/)
                .filter(id => id && id !== this.unreadDescription.id);
            if (descriptions.length) trigger.setAttribute('aria-describedby', descriptions.join(' '));
            else trigger.removeAttribute('aria-describedby');
            for (const badge of trigger.querySelectorAll('[data-inner-threads-unread]')) badge.hidden = true;
        }
        if (this.localProfilePhoto) URL.revokeObjectURL(this.localProfilePhoto.href);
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
                    if (signal.conversation_id === this.selected?.id) {
                        const ids = signal.message_ids ?? (signal.message_id ? [signal.message_id] : []);
                        for (const id of ids) this.signals.set(id, signal.kind);
                        if (signal.kind === 'receipt') this.receiptsChanged = true;
                    }
                    if (signal.kind === 'group' || signal.kind === 'preferences') {
                        for (const mailbox of Object.values(this.inboxes)) mailbox.extra.delete(signal.conversation_id);
                    }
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
            await Promise.all([this.loadInbox(), this.isOpen ? this.syncThread() : null]);
        } catch (error) {
            if (!this.destroyed) this.fail(error);
        } finally {
            this.refreshing = false;
        }
    }

    get inboxScope() {
        return ['archived', 'unread'].includes(this.inboxFilter) ? this.inboxFilter : 'active';
    }

    async loadInbox() {
        const active = this.loadInboxPage('active');
        if (this.inboxScope !== 'active' && this.isOpen) {
            await Promise.all([active, this.loadInboxPage(this.inboxScope)]);
        } else await active;
    }

    async loadInboxPeople() {
        if (this.loadingPeople || !this.nextPeoplePage) return;
        this.loadingPeople = true;
        try {
            const result = await this.client.get('people', { inbox_page: this.nextPeoplePage }, this.listeners.signal);
            if (this.destroyed) return;
            for (const person of result.people) {
                const id = String(person.id);
                this.inboxPeople.set(id, { ...this.inboxPeople.get(id), ...person });
            }
            this.nextPeoplePage = result.next_inbox_page ?? null;
        } catch {
            // Keep the inbox usable and let the user retry the directory page.
        } finally {
            this.loadingPeople = false;
            if (!this.destroyed) this.renderInbox();
        }
    }

    async loadInboxPage(scope) {
        const mailbox = this.inboxes[scope];
        const request = ++mailbox.request;
        const params = inboxParams(scope);
        if (scope === 'active') params.include_self = 1;
        if (scope !== 'unread' && this.config.features.receipts) params.sync_delivery = 1;
        if (mailbox.extra.size) params.sync_unread = 1;
        if (scope === 'active' && this.notificationsEnabled) {
            params.notifications = 1;
            params.notifications_after = this.noticeFloor;
        }
        const data = await this.client.get('conversations', params);
        if (this.destroyed || request !== mailbox.request) return;
        mailbox.rows = data.conversations;
        if (data.unread_counts) {
            for (const [id, chat] of mailbox.extra) {
                const count = data.unread_counts[id] ?? 0;
                if (chat.unread_count !== count) mailbox.extra.set(id, { ...chat, unread_count: count });
            }
            for (const chat of mailbox.rows) {
                if (mailbox.extra.has(chat.id)) mailbox.extra.set(chat.id, chat);
            }
        }
        if (!mailbox.extra.size) mailbox.cursor = data.next_cursor;
        if (scope === 'active') {
            if ('self_conversation' in data) this.selfChat = data.self_conversation;
            for (const chat of data.conversations) {
                if (chat.latest && chat.peer_id != null) this.inboxPeople.delete(String(chat.peer_id));
            }
            this.notify(data);
        }
        if (this.inboxScope === scope) this.renderInbox();
        if (scope === 'active') this.updateUnreadCount(data.unread_total);
        if (!this.destroyed && data.pending_delivery?.length) {
            try {
                await this.client.write('PUT', 'conversations/delivery', { message_ids: data.pending_delivery }, this.listeners.signal);
            } catch {
                // Failed acknowledgements remain pending for the next inbox refresh.
            }
        }
    }

    updateUnreadCount(count) {
        if (!Number.isSafeInteger(count) || count < 0 || this.unreadCount === count) return;
        this.unreadCount = count;
        const display = count > 99 ? '99+' : String(count);
        this.refs.badge.hidden = count === 0;
        this.refs.badge.textContent = display;
        this.refs.launcher.setAttribute('aria-label', count ? this.label + ' · ' + count + ' ' + this.t('unread') : this.label);
        if (this.unreadDescription) {
            this.unreadDescription.textContent = count
                ? this.t(count === 1 ? 'one_unread_message' : 'unread_messages').replace(':count', count) : '';
            for (const trigger of this.hostLaunchers) {
                for (const badge of trigger.querySelectorAll('[data-inner-threads-unread]')) {
                    badge.setAttribute('aria-hidden', 'true');
                    badge.hidden = count === 0;
                    badge.textContent = display;
                }
            }
        }
        this.root.dispatchEvent(new CustomEvent('inner-threads:unread', { detail: { count } }));
    }

    forgetInboxChat(id) {
        for (const [personId, person] of this.inboxPeople) {
            if (person.conversation_id === id) this.inboxPeople.delete(personId);
        }
        for (const mailbox of Object.values(this.inboxes)) {
            mailbox.request++;
            mailbox.version++;
            if (mailbox.rows) mailbox.rows = mailbox.rows.filter(chat => chat.id !== id);
            mailbox.extra.delete(id);
        }
        this.renderInbox();
    }

    async moreInbox() {
        const scope = this.inboxScope;
        const mailbox = this.inboxes[scope];
        if (!mailbox.cursor || mailbox.loadingMore) return;
        const version = mailbox.version;
        mailbox.loadingMore = true;
        try {
            const data = await this.client.get('conversations', { ...inboxParams(scope), cursor: mailbox.cursor });
            if (this.destroyed || version !== mailbox.version) return;
            data.conversations.forEach(chat => mailbox.extra.set(chat.id, chat));
            mailbox.cursor = data.next_cursor;
            if (this.inboxScope === scope) this.renderInbox();
        } catch (error) {
            this.fail(error);
        } finally {
            mailbox.loadingMore = false;
        }
    }

    setExpanded(expanded, animate = true) {
        if ((this.root.dataset.expanded === 'true') === expanded) return;
        const { panel, expand } = this.refs;
        const shouldAnimate = animate && !panel.hidden && !matchMedia('(prefers-reduced-motion: reduce)').matches;
        const before = shouldAnimate ? panel.getBoundingClientRect() : null;
        this.viewAnimation?.cancel();

        this.root.dataset.expanded = String(expanded);
        expand.setAttribute('aria-pressed', String(expanded));
        expand.setAttribute('aria-label', this.t(expanded ? 'shrink' : 'expand'));
        expand.replaceChildren(icon(expanded ? 'shrink' : 'expand'));

        if (!before?.width || !before.height) return;
        const after = panel.getBoundingClientRect();
        const x = before.left - after.left;
        const y = before.top - after.top;
        const width = before.width / after.width;
        const height = before.height / after.height;
        if (x || y || width !== 1 || height !== 1) {
            this.viewAnimation = panel.animate?.([
                { transform: `translate(${x}px, ${y}px) scale(${width}, ${height})`, transformOrigin: 'top left' },
                { transform: 'none', transformOrigin: 'top left' },
            ], { duration: 190, easing: 'cubic-bezier(.23, .8, .3, 1)' });
        }
    }

    openAttachmentPreview(contents, back) {
        this.exitVoiceControls();
        const { attachmentPreview, stream, form, selectionBar } = this.refs;
        const origin = document.activeElement;
        this.closeAttachmentPreview(false);
        this.closeDrawer(false);
        this.closeFlyout();
        this.endFileDrag();
        this.attachmentPreviewOrigin = origin;
        this.attachmentPreviewBack = back;
        attachmentPreview.replaceChildren(...contents.filter(Boolean));
        setOverlayOpen(attachmentPreview, true);
        stream.inert = form.inert = selectionBar.inert = true;
        return attachmentPreview;
    }

    closeAttachmentPreview(restore = true) {
        const { attachmentPreview, stream, form, selectionBar, thread, peer } = this.refs;
        if (!attachmentPreview.hasAttribute('data-open')) return;
        const { attachmentPreviewOrigin: origin, attachmentPreviewBack: back } = this;
        this.attachmentPreviewOrigin = this.attachmentPreviewBack = null;
        setOverlayOpen(attachmentPreview, false);
        stream.inert = form.inert = selectionBar.inert = false;
        attachmentPreview.dispatchEvent(new Event('close'));
        if (!restore) return;
        const focus = origin?.isConnected && thread.contains(origin) && !attachmentPreview.contains(origin) ? origin : peer;
        focus.focus({ preventScroll: true });
        if (back) back();
    }

    openDrawer() {
        this.exitVoiceControls();
        this.pauseVoicePlayback();
        this.closeAttachmentPreview(false);
        const { drawer, scrim, body, tools, panel } = this.refs;
        if (drawer.hasAttribute('data-open')) {
            drawer.dispatchEvent(new Event('close'));
        } else {
            const focused = document.activeElement;
            this.drawerOrigin = panel.contains(focused) ? focused : this.selected ? this.refs.peer : this.refs.inboxOptions;
        }

        this.closeFlyout();
        setOverlayOpen(drawer, true);
        scrim.hidden = false;
        body.inert = true;
        tools.inert = true;
        panel.dataset.drawer = 'true';
    }

    closeDrawer(restore = true) {
        const { drawer, scrim, body, tools, panel } = this.refs;
        if (!drawer.hasAttribute('data-open')) return;
        this.pauseVoicePlayback();
        if (this.flyout && drawer.contains(this.flyout.anchor)) this.closeFlyout();
        const origin = this.drawerOrigin;
        this.drawerOrigin = null;
        drawer.dispatchEvent(new Event('close'));
        setOverlayOpen(drawer, false);
        scrim.hidden = true;
        body.inert = false;
        tools.inert = false;
        delete panel.dataset.drawer;
        this.status('');
        if (restore) (origin?.isConnected && body.contains(origin) ? origin : this.selected ? this.refs.peer : this.refs.inboxOptions)
            .focus({ preventScroll: true });
    }

    showInboxOptions() {
        const options = element('div', 'inner-threads-action-items');
        const profile = button(this.t('your_profile'), 'inner-threads-action', () => {
            this.closeFlyout(true);
            showProfile(this);
        });
        profile.prepend(icon('user'));
        options.append(profile);
        const self = button(this.t('message_yourself'), 'inner-threads-action', () => {
            this.closeFlyout(true);
            void this.startDirect(this.config.user.id);
        });
        self.prepend(icon('chat'));
        options.append(self);
        if (this.config.features.groups) {
            const group = button(this.t('new_group'), 'inner-threads-action', () => {
                this.closeFlyout(true);
                showMemberPicker(this);
            });
            group.prepend(icon('people'));
            options.append(group);
        }
        const starred = button(this.t('starred_messages'), 'inner-threads-action', () => {
            this.closeFlyout(true);
            showStarred(this);
        });
        starred.prepend(icon('star'));
        options.append(starred);
        this.openFlyout(this.refs.inboxOptions, options, 'inbox');
    }

    showAttachmentOptions() {
        if (this.editing) {
            this.status(this.t('attach_first'), true);
            return;
        }

        const { attach, file } = this.refs;
        const allowedTypes = this.config.limits.mime_types ?? [];
        const unrestricted = allowedTypes.length === 0;
        const media = unrestricted ? ['image/*', 'video/*'] : [];
        const documents = [];
        for (const type of allowedTypes) {
            (/^(image|video)\//.test(type) ? media : documents).push(type);
        }
        const menu = element('div', 'inner-threads-action-items');
        for (const [label, glyph, types] of [['photos_videos', 'image', media], ['documents', 'file', documents]]) {
            const item = button(this.t(label), 'inner-threads-action', () => {
                file.accept = types.join(',');
                this.closeFlyout(true);
                file.click();
            });
            item.prepend(icon(glyph));
            item.disabled = !unrestricted && types.length === 0;
            menu.append(item);
        }
        this.openFlyout(attach, menu, 'attachment');
    }

    openFlyout(anchor, content, kind = 'actions') {
        const { flyout } = this.refs;
        const reactionFromMenu = kind === 'reaction' && this.flyout?.kind === 'actions' && this.flyout.anchor === anchor;
        const toggle = kind !== 'mention' && this.flyout?.anchor === anchor && this.flyout.kind === kind;
        this.closeFlyout();
        if (toggle) return;

        this.flyout = { anchor, kind };
        anchor.setAttribute('aria-expanded', 'true');
        flyout.dataset.kind = kind;
        flyout.replaceChildren(content);
        this.positionFlyout();
        if (!this.flyout) return;
        setOverlayOpen(flyout, true);
        if (reactionFromMenu && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
            this.flyoutAnimation = flyout.animate?.([
                { transform: 'scale(.9)', opacity: .28 },
                { transform: 'none', opacity: 1 },
            ], { duration: 120, easing: 'cubic-bezier(.22, .87, .33, 1)' });
        }
        if (kind !== 'mention') flyout.querySelector('button:not(:disabled)')?.focus({ preventScroll: true });
        const motion = anchor.closest('.inner-threads-message-content')?.getAnimations().filter(animation => animation.playState === 'running');
        if (motion?.length) {
            const current = this.flyout;
            void Promise.allSettled(motion.map(animation => animation.finished)).then(() => {
                if (this.flyout === current) this.positionFlyout();
            });
        }
    }

    positionFlyout() {
        const { flyout, panel } = this.refs;
        const { anchor, kind } = this.flyout;
        if (!anchor.isConnected || !anchor.getClientRects().length) {
            this.closeFlyout();
            return;
        }
        const rect = this.popupAnchor(anchor);
        const width = panel.clientWidth;
        const height = panel.clientHeight;
        flyout.style.maxHeight = Math.max(0, height - 16) + 'px';
        const menuWidth = flyout.offsetWidth;
        const menuHeight = flyout.offsetHeight;
        const rtl = getComputedStyle(this.root).direction === 'rtl';
        const startAligned = kind === 'mention'
            || (kind === 'reaction-details' && anchor.closest('.inner-threads-message')?.dataset.mine !== 'true');
        const alignRight = startAligned ? rtl : !rtl;
        const preferred = alignRight ? rect.right - menuWidth : rect.left;
        const above = rect.top - menuHeight - 8;
        const below = rect.bottom + 8;
        const top = kind === 'inbox' || above < 8 ? below : above;
        flyout.style.left = Math.max(8, Math.min(width - menuWidth - 8, preferred)) + 'px';
        flyout.style.top = Math.max(8, Math.min(height - menuHeight - 8, top)) + 'px';
        this.setPopupOrigin(flyout, anchor, rect);
    }

    popupAnchor(anchor) {
        const { panel } = this.refs;
        const container = panel.getBoundingClientRect();
        const trigger = anchor.getBoundingClientRect();
        const scaleX = container.width / panel.offsetWidth || 1;
        const scaleY = container.height / panel.offsetHeight || 1;
        const left = (trigger.left - container.left) / scaleX - panel.clientLeft;
        const top = (trigger.top - container.top) / scaleY - panel.clientTop;
        return { left, top, right: left + trigger.width / scaleX, bottom: top + trigger.height / scaleY };
    }

    setPopupOrigin(popup, trigger, rect = this.popupAnchor(trigger)) {
        const x = (rect.left + rect.right) / 2 - popup.offsetLeft;
        const y = (rect.top + rect.bottom) / 2 - popup.offsetTop;
        popup.style.transformOrigin = x + 'px ' + y + 'px';
    }

    closeFlyout(restore = false) {
        if (!this.flyout) return;
        const { anchor, kind } = this.flyout;
        this.flyout = null;
        this.flyoutAnimation?.cancel();
        setOverlayOpen(this.refs.flyout, false);
        anchor.setAttribute('aria-expanded', 'false');
        if (kind === 'mention') {
            this.mentionCandidates = null;
            anchor.removeAttribute('aria-activedescendant');
            anchor.removeAttribute('aria-controls');
        }
        if (restore && anchor.isConnected) anchor.focus({ preventScroll: true });
    }

    pruneMentions() {
        const { value } = this.refs.draft;
        if (this.selected?.type === 'group' && this.config?.features.mentions) {
            this.mentionAll = groupMentionPattern(this.t('mention_all')).test(value);
        }
        for (const [id, name] of this.typedMentions) {
            if (!mentionPattern(['@' + name]).test(value)) {
                this.typedMentions.delete(id);
                this.mentions.delete(id);
            }
        }
    }

    suggestMentions() {
        const { draft, panel } = this.refs;
        const couldMention = this.config?.features.mentions && this.selected?.type === 'group';
        const match = couldMention && draft.selectionStart === draft.selectionEnd
            ? draft.value.slice(0, draft.selectionStart).match(/(?:^|[\s(])@([^@\n]{0,60})$/u) : null;
        const query = match && match[1].toLowerCase();
        const candidates = match ? this.selected.members.filter(person => !person.is_me
            && person.name.toLowerCase().startsWith(query)) : [];
        const everyone = this.t('mention_all');
        if (match && (everyone.toLowerCase().startsWith(query) || 'all'.startsWith(query) || 'everyone'.startsWith(query))) {
            candidates.unshift({ id: null, name: everyone });
        }
        if (!candidates.length) {
            if (this.flyout?.kind === 'mention') this.closeFlyout();
            return;
        }

        const start = draft.selectionStart - match[1].length - 1;
        const end = draft.selectionStart;
        const list = element('div', 'inner-threads-mention-suggestions');
        list.id = panel.id + '-mention-options';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', this.t('select_mention'));
        const options = candidates.slice(0, 8).map((person, index) => {
            const choose = () => {
                const text = person.id === null ? '@all ' : '@' + person.name + ' ';
                if (draft.value.length - end + start + text.length > draft.maxLength) return;
                draft.setRangeText(text, start, end, 'end');
                if (person.id === null) {
                    this.mentionAll = true;
                } else {
                    this.mentions.add(person.id);
                    this.typedMentions.set(person.id, person.name);
                }
                this.closeFlyout();
                this.updateDraft();
                draft.focus({ preventScroll: true });
            };
            const option = button('', 'inner-threads-person', choose);
            option.id = list.id + '-' + list.childElementCount;
            option.tabIndex = -1;
            option.setAttribute('role', 'option');
            option.append(avatar(person.avatar_url, { small: true, group: person.id === null }),
                element('span', '', person.name));
            option.addEventListener('mousedown', event => event.preventDefault());
            option.addEventListener('pointerenter', () => {
                if (!this.mentionCandidates) return;
                this.mentionCandidates.index = index;
                this.markMentionCandidate();
            });
            list.append(option);
            return { option, choose };
        });
        this.openFlyout(draft, list, 'mention');
        draft.setAttribute('aria-controls', list.id);
        this.mentionCandidates = { options, index: 0 };
        this.markMentionCandidate();
    }

    markMentionCandidate() {
        const { options, index } = this.mentionCandidates;
        options.forEach(({ option }, position) => option.setAttribute('aria-selected', String(position === index)));
        this.refs.draft.setAttribute('aria-activedescendant', options[index].option.id);
    }

    handleMentionKey(event) {
        if (!this.mentionCandidates || !['ArrowDown', 'ArrowUp', 'Enter', 'Tab'].includes(event.key)) return false;
        if (event.shiftKey) return false;
        const match = this.mentionCandidates;
        event.preventDefault();
        if (['Enter', 'Tab'].includes(event.key)) match.options[match.index].choose();
        else {
            const move = event.key === 'ArrowDown' ? 1 : -1;
            match.index = (match.index + move + match.options.length) % match.options.length;
            this.markMentionCandidate();
        }
        return true;
    }

    filterInbox(name) {
        const previousScope = this.inboxScope;
        this.inboxFilter = name;
        for (const filter of inboxFilters) {
            this.refs[filter].setAttribute('aria-pressed', String(name === filter));
        }
        if (this.refs.search.value) this.resetSearch();
        else this.renderInbox();
        const scope = this.inboxScope;
        if (this.config && (scope !== previousScope || this.inboxes[scope].rows === null)) {
            void this.loadInboxPage(scope).catch(error => {
                if (this.inboxScope === scope && !this.destroyed) this.fail(error);
            });
        }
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
        const { rows, extra, cursor } = this.inboxes[this.inboxScope];
        const entries = new Map(extra);
        rows?.forEach(chat => entries.set(chat.id, chat));
        if (this.inboxFilter === 'all' && rows) {
            const self = this.selfChat ?? [...entries.values()].find(chat => chat.is_self);
            if (self) {
                if (!entries.has(self.id)) entries.set(self.id, self);
            } else {
                const { name, avatar_url } = this.selfPerson('');
                entries.set(0, { id: 0, type: 'direct', title: name, avatar_url, is_self: true, unread_count: 0 });
            }
        }
        const today = this.dates.day(Date.now());
        const chats = [...entries.values()]
            .filter(chat => this.inboxFilter === 'archived' || (!chat.archived
                && (this.inboxFilter === 'all' || (this.inboxFilter === 'unread' && chat.unread_count > 0)
                    || (this.inboxFilter === 'groups' && chat.type === 'group'))));
        const showPeople = this.inboxFilter === 'all';
        const peers = new Set(chats.filter(chat => chat.peer_id != null).map(chat => String(chat.peer_id)));
        const people = showPeople ? [...this.inboxPeople.values()].filter(person => !peers.has(String(person.id))) : [];
        const viewKey = JSON.stringify([chats, this.config.user.avatar_url, this.inboxFilter, this.searchingFor, this.searchHits,
            this.selected?.id ?? this.openingChat?.id, cursor, rows === null, today, people, this.nextPeoplePage]);
        if (this.inboxView === viewKey) return;
        this.inboxView = viewKey;

        if (this.searchingFor?.length >= 2) {
            this.renderSearch();
            return;
        }
        if (!rows) {
            const loading = element('p', 'inner-threads-subtle inner-threads-inbox-empty', this.t('loading'));
            loading.setAttribute('role', 'status');
            this.refs.inbox.replaceChildren(loading);
            return;
        }

        const contacts = people.map(person => ({
            id: person.conversation_id, person_id: person.id, title: person.name,
            avatar_url: person.avatar_url, type: 'direct', unread_count: 0,
        }));
        const selectedId = this.selected?.id ?? this.openingChat?.id;
        const inbox = [...chats, ...contacts].sort((a, b) =>
            (b.latest?.id ?? 0) - (a.latest?.id ?? 0)
            || Number(Boolean(b.is_self)) - Number(Boolean(a.is_self))
            || a.title.localeCompare(b.title)
            || String(a.peer_id ?? a.person_id ?? a.id).localeCompare(String(b.peer_id ?? b.person_id ?? b.id)));
        const items = inbox.map(chat => {
            const item = button('', 'inner-threads-chat-row', () => {
                if (chat.id) void this.openChat(chat.id);
                else void this.startDirect(chat.person_id ?? this.config.user.id);
            });
            if (chat.id) item.dataset.conversationId = String(chat.id);
            item.toggleAttribute('data-unread', chat.unread_count > 0);
            if (chat.id && chat.id === selectedId) item.setAttribute('aria-current', 'true');
            const group = chat.type === 'group';
            const title = element('span', 'inner-threads-chat-title', chat.title);
            title.title = chat.title;
            const members = group
                ? element('span', 'inner-threads-chat-members', chat.member_count + ' ' + this.t('members').toLowerCase()) : null;
            let preview;
            if (chat.latest?.is_voice) {
                const ms = chat.latest.voice_duration_ms;
                const duration = Number.isFinite(ms) && ms > 0 ? voiceTime(ms / 1000) : null;
                const label = this.t('voice_message');
                preview = element('span', 'inner-threads-chat-preview inner-threads-chat-voice-preview',
                    icon('mic'), element('span', 'inner-threads-sr-only', label), duration);
                preview.title = duration ? label + ' · ' + duration : label;
            } else {
                const description = chat.latest?.text || (group ? '' : this.t('direct'));
                preview = description ? element('span', 'inner-threads-chat-preview', description) : null;
                if (preview && chat.latest?.text) preview.title = chat.latest.text;
            }
            const info = element('span', 'inner-threads-chat-info', title, members, preview);
            const count = chat.unread_count > 0 ? element('span', 'inner-threads-count', chat.unread_count > 99 ? '99+' : String(chat.unread_count)) : null;
            if (count) count.setAttribute('aria-hidden', 'true');
            const unreadLabel = count ? element('span', 'inner-threads-sr-only',
                this.t(chat.unread_count === 1 ? 'one_unread_message' : 'unread_messages').replace(':count', chat.unread_count)) : null;
            const stamp = chat.latest?.created_at;
            const time = stamp ? element('time', '', this.dates.inboxLabel(stamp, today)) : null;
            if (time) {
                time.dateTime = stamp;
                time.title = timeLabel(stamp, this.locale, { dateStyle: 'medium', timeStyle: 'short', timeZone: this.dates.timeZone });
            }
            item.append(avatar(chat.is_self ? this.config.user.avatar_url : chat.avatar_url, { group }), info, element('span', 'inner-threads-chat-meta', time, count));
            if (unreadLabel) item.append(unreadLabel);

            return item;
        });
        if (!items.length) {
            const empty = { all: 'no_threads', archived: 'no_archived_chats' };
            items.push(this.chatPlaceholder(empty[this.inboxFilter] ?? 'no_results'));
        }
        if (cursor || (showPeople && this.nextPeoplePage)) {
            items.push(button(this.t('load_more'), 'inner-threads-button inner-threads-load',
                () => void (cursor ? this.moreInbox() : this.loadInboxPeople())));
        }
        const focused = this.refs.inbox.contains(document.activeElement) ? document.activeElement.dataset.conversationId : null;
        this.refs.inbox.replaceChildren(...items);
        if (focused) items.find(item => item.dataset.conversationId === focused)?.focus({ preventScroll: true });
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
        const self = this.selfPerson(this.searchingFor);
        const people = hits.people.filter(person => person.id !== this.config.user.id);
        if (self) people.unshift(self);
        add('people', people, person => {
            const row = button('', 'inner-threads-result', () => void this.startDirect(person.id));
            row.append(avatar(person.avatar_url, { small: true }), element('span', '', person.name));
            return row;
        });
        if (this.config.features.message_search) {
            add('groups', hits.groups, chat => button(chat.title, 'inner-threads-result', () => void this.openChat(chat.id)));
            add('messages', hits.messages, message => button(message.text, 'inner-threads-result', () => void this.openChat(message.conversation_id, message.id)));
            if (hits.message_scan_truncated) sections.push(element('p', 'inner-threads-subtle inner-threads-inbox-empty', this.t('search_recent')));
        }
        if (!sections.length) sections.push(this.chatPlaceholder('no_results'));
        this.refs.inbox.replaceChildren(...sections);
    }

    selfPerson(query) {
        const user = this.config.user;
        const name = this.t('self_title').replace(':name', user.name);
        const term = query.trim().toLocaleLowerCase();
        return !term || [name, this.t('message_yourself')].some(value => value.toLocaleLowerCase().includes(term))
            ? { ...user, name } : null;
    }

    chatPlaceholder(label, className = 'inner-threads-inbox-placeholder') {
        return element('div', className,
            icon('chat'),
            element('p', '', this.t(label)));
    }

    async startDirect(id, signal) {
        const epoch = this.selectionEpoch;
        try {
            const { conversation } = await this.client.write('POST', 'conversations/direct', { user_id: id }, signal);
            if (epoch !== this.selectionEpoch || signal?.aborted) return;
            if (conversation.is_self) this.selfChat = conversation;
            const person = this.inboxPeople.get(String(id));
            if (person) this.inboxPeople.set(String(id), { ...person, conversation_id: conversation.id });
            this.resetSearch();
            await this.openChat(conversation.id);
            await this.loadInbox();
        } catch (error) {
            if (epoch === this.selectionEpoch && !signal?.aborted) this.fail(error);
        }
    }

    resetSearch() {
        if (!this.refs.search.value) return;
        this.refs.search.value = '';
        this.queueSearch();
    }

    async jumpToMessage(conversationId, messageId) {
        this.closeDrawer(false);
        if (this.selected?.id === conversationId && this.highlight(messageId)) {
            this.refs.timeline.focus({ preventScroll: true });
            return;
        }
        await this.openChat(conversationId, messageId);
    }

    async openChat(id, messageId = null, focus = true) {
        const mailbox = this.inboxes[this.inboxScope];
        const preview = mailbox.rows?.find(chat => chat.id === id) ?? mailbox.extra.get(id) ?? (this.selected?.id === id ? this.selected : null);
        const keepDraft = messageId !== null && this.selected?.id === id && !this.sending;
        this.clearSelection({ keepDraft });
        const epoch = this.selectionEpoch;
        this.selectionAbort = new AbortController();
        const { signal } = this.selectionAbort;
        this.openingChat = { id, preview };
        this.status('');
        this.renderHeader();
        this.renderInbox();
        this.showHistoryLoading(true);

        try {
            const params = messageId ? { before: messageId + 1 } : { snapshot: '' };
            const [detail, result] = await Promise.all([
                this.client.get(conversationPath(id), {}, signal),
                this.client.get(messagesPath(id), params, signal),
            ]);
            if (epoch !== this.selectionEpoch || signal.aborted) return;
            this.openingChat = null;
            this.selected = detail.conversation;
            this.readThrough = this.selected.read_through ?? 0;
            this.deliveredThrough = this.selected.delivered_through ?? this.readThrough;
            this.nextBefore = result.next_before ?? null;
            this.nextAfter = messageId ? (result.messages.at(-1)?.id ?? messageId) : null;
            this.snapshot = result.snapshot ?? '';
            this.merge(result.messages);
            this.renderInbox();
            this.renderHeader();
            this.renderTimeline(messageId ? 'top' : 'bottom');
            this.showHistoryLoading(false);
            if (messageId) {
                if (!this.highlight(messageId)) this.status(this.t('message_unavailable'), true);
                if (focus) this.refs.timeline.focus({ preventScroll: true });
            } else {
                if (focus) this.refs.draft.focus({ preventScroll: true });
                void this.markVisible();
            }
        } catch (error) {
            if (epoch !== this.selectionEpoch || signal.aborted) return;
            this.clearSelection();
            this.fail(error);
        }
    }

    backToInbox() {
        this.clearSelection();
        this.refs.sidebar.focus({ preventScroll: true });
    }

    clearSelection({ keepDraft = false } = {}) {
        this.closeAttachmentPreview(false);
        this.closeDrawer(false);
        this.closeFlyout();
        this.pauseVoicePlayback();
        this.selectionEpoch++;
        this.selectionAbort?.abort();
        this.historyRequest = null;
        this.openingChat = null;
        this.selected = null;
        this.nextBefore = null;
        this.nextAfter = null;
        this.snapshot = '';
        this.receiptsChanged = false;
        this.latestIncomingId = null;
        this.historyScrollTop = 0;
        this.signals.clear();
        this.messages.clear();
        this.deleteSelection.clear();
        this.senderColors.clear();
        this.deleting = false;
        this.timelineRows.clear();
        this.timelineDates.clear();
        if (!keepDraft) this.clearDraft();
        else this.exitVoiceControls();
        this.showHistoryLoading(false);
        this.refs.older.disabled = this.refs.newer.disabled = false;
        this.refs.latest.hidden = true;
        this.refs.timeline.replaceChildren();
        this.updateDeleteSelection();
        this.renderHeader();
        this.renderInbox();
    }

    showHistoryLoading(loading) {
        const { timeline, historyLoading } = this.refs;
        historyLoading.hidden = !loading;
        timeline.setAttribute('aria-busy', String(loading));
    }

    applyConversation(conversation) {
        if (conversation.id !== this.selected?.id) return;
        this.selected = conversation;
        this.readThrough = Math.max(this.readThrough, conversation.read_through ?? 0);
        this.deliveredThrough = Math.max(this.deliveredThrough, conversation.delivered_through ?? this.readThrough);
        this.renderHeader();
    }

    renderHeader() {
        const r = this.refs;
        const visible = Boolean(this.selected || this.openingChat);
        const chat = this.selected ?? this.openingChat?.preview;
        this.root.dataset.thread = String(visible);
        r.thread.hidden = !visible;
        r.blank.hidden = visible;
        r.form.hidden = !this.selected || this.deleteSelection.size > 0;
        r.peer.disabled = !this.selected;
        if (!visible) return;
        const description = chat?.type === 'group'
            ? chat.member_count + ' ' + this.t('members').toLowerCase()
            : chat ? this.t(chat.is_self ? 'message_yourself' : 'direct') : '';
        const title = chat?.title ?? this.t('messages');
        const photo = chat?.is_self ? this.config.user.avatar_url : chat?.avatar_url;
        const key = JSON.stringify([title, photo, chat?.type, description]);
        if (this.headerKey !== key) {
            this.headerKey = key;
            r.peer.setAttribute('aria-label', this.t(chat?.type === 'group' ? 'group_info' : 'contact_info') + ' · ' + title);
            r.peer.replaceChildren(chat ? avatar(photo, { group: chat.type === 'group' }) : '',
                element('span', 'inner-threads-peer-info', element('strong', 'inner-threads-peer-title', title),
                    description ? element('span', 'inner-threads-subtle', description) : null));
        }
    }

    async syncThread() {
        if (!this.selected) return;
        if (this.timelineDay !== this.dates.day(Date.now())) this.renderTimeline('preserve');
        const id = this.selected.id;
        const epoch = this.selectionEpoch;
        const { signal } = this.selectionAbort;
        const signals = new Map(this.signals);
        const previous = new Map(this.messages);
        const previousLast = this.ordered().at(-1)?.id;
        const receiptsChanged = this.receiptsChanged;
        this.receiptsChanged = false;
        this.signals.clear();

        try {
            const [detail, page] = await Promise.all([
                this.client.get(conversationPath(id), {}, signal),
                this.nextAfter === null ? this.client.get(messagesPath(id), { snapshot: this.snapshot }, signal) : null,
            ]);
            if (epoch !== this.selectionEpoch || signal.aborted) return;
            this.applyConversation(detail.conversation);
            let updated = false;
            const checked = new Set();

            if (page && !page.unchanged && this.nextAfter === null) {
                const earliest = page.messages[0]?.id;
                const gap = previousLast && earliest > previousLast && page.next_before;
                if (gap && !this.atBottom()) {
                    // Keep the reader’s current window after a long interruption.
                    this.nextAfter = this.ordered().at(-1)?.id ?? null;
                    updated = true;
                } else {
                    if (gap) {
                        const newest = page.messages.at(-1).id;
                        for (const key of this.messages.keys()) {
                            if (key <= newest) this.messages.delete(key);
                        }
                        this.nextBefore = page.next_before;
                    }
                    for (const message of page.messages) checked.add(message.id);
                    if (!gap) {
                        for (const [key, message] of previous) {
                            if ((!page.next_before || key >= earliest) && !checked.has(key) && this.messages.get(key) === message) {
                                this.messages.delete(key);
                                updated = true;
                            }
                        }
                    }
                    updated = this.merge(page.messages.filter(message => !previous.has(message.id)
                        || this.messages.get(message.id) === previous.get(message.id))) || updated;
                    if (!gap && (!previousLast || !page.next_before || this.ordered()[0]?.id >= earliest)) {
                        this.nextBefore = page.next_before ?? null;
                    }
                    this.snapshot = page.snapshot ?? '';
                    this.limitHistory(this.atBottom() ? 'after' : 'before');
                }
            }

            const hidden = [];
            const deleted = [];
            for (const [messageId, kind] of signals) {
                if (kind === 'hide' || kind === 'delete') {
                    (kind === 'hide' ? hidden : deleted).push(messageId);
                    continue;
                }
                if (checked.has(messageId) || !this.messages.has(messageId) || kind === 'message') continue;
                updated = await this.syncOne(id, messageId, epoch) || updated;
                if (epoch !== this.selectionEpoch || signal.aborted) return;
            }

            updated = this.applyDeletedMessages(hidden, 'me') || updated;
            updated = this.applyDeletedMessages(deleted, 'everyone') || updated;
            if (updated) this.renderTimeline();
            if (this.refreshMessageInfo && (updated || receiptsChanged)) void this.refreshMessageInfo();
            await this.markVisible();
        } catch (error) {
            if (epoch !== this.selectionEpoch || signal.aborted) return;
            if (error.status === 404) {
                this.forgetInboxChat(id);
                this.clearSelection();
                this.status(this.t('unavailable'), true);
                return;
            }
            throw error;
        }
    }

    async syncOne(id, messageId, epoch) {
        try {
            const { message } = await this.client.get(messagesPath(id) + '/' + messageId, {}, this.selectionAbort?.signal);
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

    colorForSender(id) {
        if (!this.senderColors.has(id)) {
            const index = this.senderColors.size;
            this.senderColors.set(id, {
                hue: ((22 + index * goldenAngle) % 360).toFixed(3),
                shade: Math.floor(index / 12) % 4,
            });
        }
        return this.senderColors.get(id);
    }

    renderTimeline(move = 'auto') {
        const { timeline, older, newer } = this.refs;
        const keepBottom = move === 'bottom' || (move === 'auto' && this.nextAfter === null && this.atBottom());
        const previousTop = timeline.scrollTop;
        const viewport = timeline.getBoundingClientRect();
        const anchors = keepBottom || move === 'top' ? [] : [...this.timelineRows].flatMap(([id, { node }]) => {
            const rect = node.getBoundingClientRect();
            return rect.bottom > viewport.top && rect.top < viewport.bottom ? [{ id, offset: rect.top - viewport.top }] : [];
        });
        const items = this.nextBefore !== null ? [older] : [];
        const rows = new Map();
        const dates = new Map();
        const members = this.selected?.members ?? [];
        const memberKey = JSON.stringify(members);
        const groupThread = this.selected?.type === 'group';
        const openContact = groupThread ? member => this.openMessageContact(member) : null;
        const openGroup = groupThread ? () => showContact(this, this.selected) : null;
        if (groupThread && members.some(member => !this.senderColors.has(member.id))) {
            for (const id of members.map(member => member.id).sort()) this.colorForSender(id);
        }
        this.latestIncomingId = null;

        const today = this.dates.day(Date.now());
        this.timelineDay = today;
        let lastDay = null;
        const messages = this.ordered();
        const local = this.nextAfter === null ? this.localMessages.get(this.selected?.id) : null;
        if (local?.length) {
            messages.push(...local);
            messages.sort((a, b) => a.created_at.localeCompare(b.created_at));
        }
        for (const message of messages) {
            const old = this.timelineRows.get(message.id);
            const day = old?.message === message ? old.day : this.dates.day(message.created_at);
            if (day !== null && day !== lastDay) {
                lastDay = day;
                const key = message.id + ':' + day;
                const date = this.timelineDates.get(key) ?? element('div', 'inner-threads-date');
                const label = this.dates.label(message.created_at, day, today);
                if (date.textContent !== label) date.textContent = label;
                dates.set(key, date);
                items.push(date);
            }
            const node = old?.message === message && this.timelineMembers === memberKey ? old.node : renderMessage(message, {
                t: this.t, config: this.config, client: this.client, locale: this.locale, timeZone: this.dates.timeZone, members,
                senderColor: groupThread ? this.colorForSender(message.sender_id) : null,
                openContact, openGroup,
                previousReactions: old?.message.reactions,
                action: (kind, entry, value) => this.messageAction(kind, entry, value),
                popover: (anchor, content, kind) => this.openFlyout(anchor, content, kind),
            });
            if (old && node !== old.node) {
                const player = old.node.querySelector('.inner-threads-voice-player');
                const replacement = player && node.querySelector('.inner-threads-voice-player');
                if (replacement && replacement.dataset.source === player.dataset.source) {
                    replacement.replaceWith(player);
                    const clock = old.node.querySelector('.inner-threads-message-meta .inner-threads-voice-clock');
                    if (clock) node.querySelector('.inner-threads-message-meta .inner-threads-voice-clock')?.replaceWith(clock);
                }
            }
            rows.set(message.id, { message, node, day });
            items.push(node);
            if (!message.is_mine && !message.deleted_at && !message.group_event) this.latestIncomingId = message.id;
        }
        if (!rows.size) items.push(this.chatPlaceholder('no_messages', 'inner-threads-no-messages'));
        if (this.nextAfter !== null) items.push(newer);

        const wanted = new Set(items);
        for (const node of [...timeline.children]) {
            if (!wanted.has(node)) node.remove();
        }
        let next = timeline.firstElementChild;
        for (const node of items) {
            if (node === next) next = next.nextElementSibling;
            else timeline.insertBefore(node, next);
        }
        this.timelineRows = rows;
        this.timelineDates = dates;
        this.timelineMembers = memberKey;
        this.updateDeleteSelection();
        if (this.flyout && !this.flyout.anchor.isConnected) this.closeFlyout();

        if (keepBottom) timeline.scrollTop = timeline.scrollHeight;
        else if (move === 'top') timeline.scrollTop = 0;
        else {
            const anchor = anchors.find(entry => rows.has(entry.id));
            if (anchor) {
                const top = rows.get(anchor.id).node.getBoundingClientRect().top;
                timeline.scrollTop += top - viewport.top - anchor.offset;
            } else timeline.scrollTop = previousTop;
        }
        this.historyScrollTop = timeline.scrollTop;
        this.updateJump();
    }

    updateJump() {
        this.refs.latest.hidden = !this.selected || this.deleteSelection.size > 0 || (this.nextAfter === null && this.atBottom());
    }

    historyAtEdge(direction) {
        const { timeline } = this.refs;
        if (direction === 'before' ? timeline.scrollTop <= historyEdge
            : timeline.scrollHeight - timeline.scrollTop - timeline.clientHeight <= historyEdge) {
            void this.moreHistory(direction);
        }
    }

    limitHistory(direction) {
        const excess = this.messages.size - historyWindow;
        if (excess <= 0) return;
        const messages = this.ordered();
        if (direction === 'before') {
            for (const message of messages.slice(historyWindow)) this.messages.delete(message.id);
            this.nextAfter = messages[historyWindow - 1].id;
        } else {
            for (const message of messages.slice(0, excess)) this.messages.delete(message.id);
            this.nextBefore = messages[excess].id;
        }
    }

    async moreHistory(direction) {
        const older = direction === 'before';
        const cursor = older ? this.nextBefore : this.nextAfter;
        if (cursor === null || this.historyRequest || !this.selected || !this.isOpen) return;
        const request = { epoch: this.selectionEpoch, signal: this.selectionAbort.signal };
        this.historyRequest = request;
        const trigger = older ? this.refs.older : this.refs.newer;
        const restoreFocus = document.activeElement === trigger;
        this.showHistoryLoading(true);
        this.refs.older.disabled = this.refs.newer.disabled = true;
        try {
            const data = await this.client.get(messagesPath(this.selected.id), { [direction]: cursor }, request.signal);
            if (request.epoch !== this.selectionEpoch || request.signal.aborted) return;
            this.merge(data.messages);
            if (older) this.nextBefore = data.next_before ?? null;
            else {
                this.nextAfter = data.next_after ?? null;
                if (this.nextAfter === null) this.snapshot = '';
            }
            this.limitHistory(direction);
            this.renderTimeline('preserve');
            void this.markVisible();
        } catch (error) {
            if (request.epoch === this.selectionEpoch && !request.signal.aborted) this.fail(error);
        } finally {
            if (this.historyRequest === request) {
                this.historyRequest = null;
                this.showHistoryLoading(false);
                this.refs.older.disabled = this.refs.newer.disabled = false;
                if (restoreFocus && (document.activeElement === document.body || document.activeElement === trigger)) {
                    (trigger.isConnected ? trigger : this.refs.timeline).focus({ preventScroll: true });
                }
            }
        }
    }

    highlight(id) {
        const message = this.refs.timeline.querySelector('[data-message-id="' + Number(id) + '"]');
        if (!message) return false;
        const timeline = this.refs.timeline;
        timeline.scrollTop += message.getBoundingClientRect().top - timeline.getBoundingClientRect().top
            - (timeline.clientHeight - message.offsetHeight) / 2;
        this.historyScrollTop = timeline.scrollTop;
        message.classList.add('inner-threads-highlight');
        setTimeout(() => message.classList.remove('inner-threads-highlight'), 1700);
        return true;
    }

    async markVisible() {
        if (!this.selected || !this.isOpen || this.nextAfter !== null || document.hidden || this.marking) return;
        const latest = this.latestIncomingId;
        if (!latest) return;
        const read = this.atBottom() && latest > this.readThrough;
        const deliver = this.config.features.receipts && latest > this.deliveredThrough;
        if (!read && !deliver) return;

        const id = this.selected.id;
        const epoch = this.selectionEpoch;
        this.marking = true;
        try {
            const data = await this.client.write('PUT', conversationPath(id) + '/receipt',
                read ? { read_through: latest } : { delivered_through: latest });
            if (epoch === this.selectionEpoch) {
                this.readThrough = data.read_through;
                this.deliveredThrough = data.delivered_through;
            }
            if (read && !this.destroyed) {
                if (Number.isInteger(data.unread_count)) this.updateInboxUnread(id, data);
                await this.loadInbox();
            }
        } catch (error) {
            if (epoch === this.selectionEpoch && error.status !== 404) this.fail(error);
        } finally {
            this.marking = false;
        }
    }

    updateInboxUnread(id, { read_through, unread_count }) {
        const update = chat => chat?.id === id && read_through >= chat.read_through
            ? { ...chat, read_through, unread_count } : chat;
        for (const mailbox of Object.values(this.inboxes)) {
            if (mailbox.rows) mailbox.rows = mailbox.rows.map(update);
            if (mailbox.extra.has(id)) mailbox.extra.set(id, update(mailbox.extra.get(id)));
        }
        this.renderInbox();
    }

    updateDraft() {
        const r = this.refs;
        const voice = this.voice;
        const onAir = voice?.phase === 'recording';
        const paused = voice?.phase === 'paused';
        const capturing = onAir || paused;
        const hasDraft = Boolean(r.draft.value.trim() || this.files.length);
        const canStart = this.config?.features.voice_messages && canRecordVoice() && !this.sending && !this.editing && !hasDraft && !voice;
        r.record.hidden = !canStart;
        r.send.hidden = Boolean(canStart);
        r.send.disabled = this.sending || (voice ? !capturing && voice.phase !== 'ready' : !hasDraft);
        const label = this.t(this.sending ? 'sending' : this.editing ? 'save' : voice ? 'send_voice' : 'send');
        r.send.setAttribute('aria-label', label);
        r.send.title = label;
        r.send.dataset.sending = String(this.sending);
        const sendIcon = this.editing ? 'check' : 'send';
        if (r.send.dataset.icon !== sendIcon) {
            r.send.replaceChildren(icon(sendIcon));
            r.send.dataset.icon = sendIcon;
        }
        r.attach.hidden = Boolean(voice) || !this.config?.features.attachments;
        r.emoji.hidden = r.draft.hidden = Boolean(voice);
        r.voiceCancel.hidden = !voice;
        r.voiceCancel.disabled = Boolean(this.sending);
        r.voicePause.hidden = !capturing;
        r.voiceStop.hidden = !paused;
        r.voicePreview.node.hidden = voice?.phase !== 'ready';
        r.voiceLive.hidden = !voice || voice.phase === 'ready';
        r.voiceClock.hidden = r.voiceWaveform.node.hidden = !capturing;
        r.voiceLive.dataset.phase = voice?.phase ?? '';
        r.voiceLabel.classList.toggle('inner-threads-sr-only', capturing);
        if (capturing) {
            const label = this.t(paused ? 'resume_recording' : 'pause_recording');
            if (r.voicePause.getAttribute('aria-label') !== label) {
                r.voicePause.setAttribute('aria-label', label);
                r.voicePause.replaceChildren(icon(paused ? 'play' : 'pause'));
            }
        }
        if (!r.voiceLive.hidden) {
            const caption = this.t({ recording: 'voice_recording', paused: 'voice_paused',
                requesting: 'voice_waiting', finishing: 'voice_finishing' }[voice.phase]);
            if (r.voiceLabel.textContent !== caption) r.voiceLabel.textContent = caption;
        }
        r.draft.disabled = Boolean(this.sending);
        if (!voice) {
            r.draft.style.height = 'auto';
            r.draft.style.height = r.draft.scrollHeight + 'px';
            r.draft.style.overflowY = r.draft.scrollHeight > r.draft.clientHeight ? 'auto' : 'hidden';
        }

        const chips = [];
        const chip = (label, remove) => element('div', 'inner-threads-chip', element('span', '', label), iconButton(this.t('remove') + ' ' + label, 'close', remove));
        const reply = this.reply && element('div', 'inner-threads-reply-preview',
            icon('reply'),
            element('div', 'inner-threads-reply-copy',
                element('strong', '', this.reply.sender_name),
                element('span', '', this.reply.text || (this.reply.attachments[0]?.audio_url
                    ? this.t('voice_message') : this.reply.attachments[0]?.name || this.t('attachment')))),
            iconButton(this.t('cancel_reply'), 'close', () => {
                this.reply = null;
                this.updateDraft();
                (this.voice ? r.voiceCancel : r.draft).focus({ preventScroll: true });
            }));
        if (this.editing) chips.push(chip(this.t('editing'), () => this.clearDraft()));
        if (this.mentionAll) chips.push(chip('@all', () => {
            r.draft.value = r.draft.value.replace(groupMentionPattern(this.t('mention_all')), '$1');
            this.mentionAll = false;
            this.updateDraft();
        }));
        for (const id of this.mentionAll ? [] : this.mentions) {
            const member = this.selected?.members.find(person => person.id === id);
            if (member) chips.push(chip('@' + member.name, () => {
                this.mentions.delete(id);
                this.typedMentions.delete(id);
                this.updateDraft();
            }));
        }
        r.draftMeta.hidden = !chips.length && !reply;
        r.draftMeta.replaceChildren(...[reply, ...chips].filter(Boolean));
        r.draftFiles.hidden = !this.files.length;
        for (const { removeButton } of this.files) removeButton.disabled = Boolean(this.sending);
        r.dismissLink.disabled = Boolean(this.sending);
        this.updateLinkDraft();
    }

    updateLinkDraft() {
        if (!this.selected || !this.config?.features.link_previews || this.voice) return;
        const urls = messageLinks(this.refs.draft.value, this.client.base)
            .filter(({ label, url }) => label.length <= this.config.limits.link_url && /\.[a-z][a-z\d-]+$/i.test(new URL(url).hostname))
            .map(({ label }) => label);
        const saved = this.editing?.link_preview;
        const oldUrls = this.editing && !saved ? messageLinks(this.editing.text, this.client.base).map(({ label }) => label) : [];
        const url = saved && urls.includes(saved.url) ? saved.url : urls.find(value => !oldUrls.includes(value));
        if (url === this.linkDraft?.url) return;
        this.cancelLinkLookup();
        this.linkDraft = url ? {
            url, conversation: this.selected.id, preview: saved?.url === url ? saved : undefined,
            controller: new AbortController(),
        } : null;
        this.paintLinkDraft();
        const pending = this.linkDraft;
        if (pending && pending.preview === undefined) {
            pending.timer = setTimeout(() => void this.fetchLinkDraft(pending), 420);
        }
    }

    cancelLinkLookup() {
        clearTimeout(this.linkDraft?.timer);
        this.linkDraft?.controller.abort();
    }

    paintLinkDraft() {
        const { draftLink, draftLinkContent, timeline } = this.refs;
        const state = this.linkDraft;
        const render = state && state.preview !== null;
        const stickToBottom = this.selected && this.nextAfter === null && this.atBottom();
        draftLink.hidden = !render;
        draftLinkContent.replaceChildren(...(render ? [renderLinkPreview(state.preview ?? { url: state.url }, this.client, {
            draft: true, loading: state.preview ? '' : this.t('loading_link_preview'),
        })].filter(Boolean) : []));
        if (stickToBottom) timeline.scrollTop = timeline.scrollHeight;
    }

    fetchLinkDraft(state) {
        if (state.request) return state.request;
        clearTimeout(state.timer);
        const { signal } = state.controller;
        const timeout = setTimeout(() => state.controller.abort(), 3500);
        state.request = this.client.write('POST', conversationPath(state.conversation) + '/link-preview', { url: state.url }, signal)
            .then(result => result?.preview?.url === state.url ? result.preview : null, () => null)
            .then(preview => {
                if (this.linkDraft !== state || state.preview === null) return;
                state.preview = preview;
                this.paintLinkDraft();
            })
            .finally(() => clearTimeout(timeout));
        return state.request;
    }

    clearDraft() {
        this.releaseVoice();
        this.cancelLinkLookup();
        this.linkDraft = null;
        this.paintLinkDraft();
        this.refs.draft.value = '';
        if (this.flyout?.kind === 'emoji') this.closeFlyout();
        this.editing = null;
        this.reply = null;
        this.mentions.clear();
        this.typedMentions.clear();
        this.mentionAll = false;
        this.endFileDrag();
        this.clearDraftFiles();
        this.retry = null;
        this.updateDraft();
    }

    canAddFiles() {
        return this.selected && this.config?.features.attachments && !this.editing && !this.sending && !this.voice && !this.deleteSelection.size
            && !this.refs.attachmentPreview.hasAttribute('data-open');
    }

    async recordVoice() {
        if (!this.isOpen || !this.selected || this.refs.record.hidden || this.voice) return;
        const session = { phase: 'requesting', abort: new AbortController(), sendOnStop: false, url: null };
        this.voice = session;
        this.closeFlyout();
        this.pauseVoicePlayback();
        this.endFileDrag();
        this.status('');
        this.refs.voiceClock.textContent = voiceTime(0);
        this.refs.voiceWaveform.clear();
        this.updateDraft();
        this.refs.voiceCancel.focus({ preventScroll: true });
        try {
            const capture = await captureVoice({
                signal: session.abort.signal,
                maxSeconds: this.config.limits.voice_seconds ?? 120,
                maxBytes: this.config.limits.file_bytes,
                onTime: seconds => {
                    const label = voiceTime(seconds);
                    if (this.refs.voiceClock.textContent !== label) this.refs.voiceClock.textContent = label;
                },
                onLevel: peak => this.refs.voiceWaveform.push(peak),
            });
            if (!capture) return;
            if (this.voice !== session) {
                await capture.result;
                return;
            }
            session.capture = capture;
            session.phase = 'recording';
            this.updateDraft();
            const recording = await capture.result;
            if (this.voice !== session || !recording) return;
            Object.assign(session, recording);
            session.phase = 'ready';
            session.url = URL.createObjectURL(recording.file);
            this.refs.voicePreview.setSource(session.url, recording.durationMs, recording.waveform);
            this.updateDraft();
            if (session.sendOnStop) await this.send();
            else if (!this.refs.form.inert) this.refs.voicePreview.node.querySelector('button').focus({ preventScroll: true });
        } catch (error) {
            if (this.voice !== session) return;
            this.discardVoice();
            const reason = ['NotAllowedError', 'SecurityError'].includes(error.name) ? 'voice_permission'
                : error.name === 'NotFoundError' ? 'voice_no_microphone'
                : error instanceof RangeError ? 'voice_too_large' : 'voice_record_failed';
            this.status(this.t(reason), true);
        }
    }

    stopVoice(send) {
        if (!['recording', 'paused'].includes(this.voice?.phase)) return;
        this.voice.phase = 'finishing';
        this.voice.sendOnStop = send;
        this.voice.capture.stop();
        this.updateDraft();
    }

    toggleVoicePause() {
        if (!['recording', 'paused'].includes(this.voice?.phase)) return;
        const phase = this.voice.capture.togglePause();
        if (phase === 'inactive') return;
        this.voice.phase = phase;
        this.updateDraft();
    }

    releaseVoice() {
        const session = this.voice;
        if (!session) return;
        this.voice = null;
        session.abort.abort();
        if (session.url) {
            this.refs.voicePreview.setSource(null);
            URL.revokeObjectURL(session.url);
        }
    }

    exitVoiceControls() {
        if (this.voice?.phase === 'ready') this.refs.voiceAudio.pause();
        else if (this.voice) {
            this.releaseVoice();
            this.updateDraft();
        }
    }

    pauseVoicePlayback(except = null) {
        for (const audio of this.refs.panel.querySelectorAll('.inner-threads-voice-audio')) {
            if (audio !== except && !audio.paused) audio.pause();
        }
    }

    discardVoice() {
        if (!this.voice || this.sending) return;
        this.releaseVoice();
        this.updateDraft();
        (this.refs.record.hidden ? this.refs.draft : this.refs.record).focus({ preventScroll: true });
    }

    endFileDrag() {
        this.fileDragDepth = 0;
        this.refs.thread.removeAttribute('data-file-drag');
    }

    clearDraftFiles() {
        this.refs.draftFiles.replaceChildren();
        for (const attachment of this.files) attachment.release();
        this.files = [];
    }

    removeDraftFile(attachment) {
        const index = this.files.indexOf(attachment);
        if (index < 0) return;
        const restoreFocus = attachment.removeButton.matches(':focus-visible');
        this.files.splice(index, 1);
        attachment.card.remove();
        attachment.release();
        this.updateDraft();
        if (restoreFocus) (this.files[index]?.removeButton ?? this.files.at(-1)?.removeButton ?? this.refs.draft).focus({ preventScroll: true });
    }

    addFiles(files) {
        if (!files.length || !this.canAddFiles()) return;
        const { draftFiles, timeline } = this.refs;
        const pinToLatest = draftFiles.hidden && this.nextAfter === null && this.atBottom();
        let atLimit = false;
        let tooLarge;
        for (const file of files) {
            if (file.size > this.config.limits.file_bytes) {
                tooLarge ??= file.name;
                continue;
            }
            if (this.files.length >= this.config.limits.files) {
                atLimit = true;
                continue;
            }
            const attachment = renderDraftAttachment(file, this.t,
                item => showDraftAttachments(this, this.files, item), item => this.removeDraftFile(item));
            this.files.push(attachment);
            draftFiles.append(attachment.card);
        }
        if (atLimit) this.status(this.t('file_count_limit').replace(':count', this.config.limits.files), true);
        else if (tooLarge) this.status(this.t('file_size_limit').replace(':name', () => tooLarge), true);
        this.updateDraft();
        if (pinToLatest && this.files.length) timeline.scrollTop = timeline.scrollHeight;
    }

    async send() {
        if (!this.selected || this.sending || this.deleteSelection.size || this.refs.send.disabled) return;
        if (['recording', 'paused'].includes(this.voice?.phase)) {
            this.stopVoice(true);
            return;
        }
        const id = this.selected.id;
        const epoch = this.selectionEpoch;
        const editing = this.editing;
        const text = this.refs.draft.value.trim();
        const parts = { text, reply_to_id: this.reply?.id, attachments: this.files.map(({ file }) => file) };
        if (this.voice?.file) {
            parts.voice_message = this.voice.file;
            parts.voice_duration_ms = this.voice.durationMs;
            parts.voice_waveform = this.voice.waveform;
        }
        if (parts.voice_message) this.refs.voiceAudio.pause();
        if (this.config.features.mentions && this.selected.type === 'group') {
            this.pruneMentions();
            parts.mentions = [...this.mentions];
            parts.mention_all = Boolean(this.mentionAll);
            if (parts.mention_all) parts.text = parts.text.replace(groupMentionPattern(this.t('mention_all')), '$1@all');
        }
        this.closeFlyout();
        this.sending = true;
        this.status('');
        this.updateDraft();

        try {
            if (!parts.voice_message && this.config.features.link_previews) {
                const link = this.linkDraft;
                if (link && link.preview === undefined) {
                    await new Promise(resolve => {
                        const timeout = setTimeout(resolve, 800);
                        void this.fetchLinkDraft(link).then(() => {
                            clearTimeout(timeout);
                            resolve();
                        });
                    });
                }
                if (epoch !== this.selectionEpoch) return;
                parts.link_preview_url = link?.preview?.url ?? null;
            }
            if (!editing && this.localAttachments && (parts.voice_message || parts.attachments.length)) {
                this.sendLocalAttachments(id, parts);
                this.clearDraft();
                if (this.nextAfter !== null) await this.openChat(id);
                else this.renderTimeline('bottom');
                return;
            }
            let response;
            if (editing) {
                const update = { text };
                if ('link_preview_url' in parts) update.link_preview_url = parts.link_preview_url;
                if (parts.mentions) Object.assign(update, { mentions: parts.mentions, mention_all: parts.mention_all });
                response = await this.client.write('PATCH', messagesPath(id) + '/' + editing.id, update);
            } else {
                const fingerprint = messageFingerprint(parts);
                if (this.retry?.fingerprint !== fingerprint) this.retry = { fingerprint, id: newMessageId() };
                response = await this.client.write('POST', messagesPath(id), messagePayload({
                    ...parts, client_id: this.retry.id, ...(parts.attachments.length ? { split_attachments: true } : {}),
                }));
            }

            if (epoch !== this.selectionEpoch) return;
            this.clearDraft();
            if (this.nextAfter !== null && !editing) {
                await this.openChat(id);
            } else {
                this.merge(response.messages ?? [response.message]);
                if (!editing) this.limitHistory('after');
                this.renderTimeline(editing ? 'auto' : 'bottom');
            }
            await this.loadInbox();
        } catch (error) {
            if (epoch === this.selectionEpoch) this.fail(error);
        } finally {
            this.sending = false;
            this.updateDraft();
            if (epoch === this.selectionEpoch && this.isOpen) {
                (this.voice ? this.refs.send : this.refs.draft).focus({ preventScroll: true });
            }
        }
    }

    sendLocalAttachments(conversation, parts) {
        const messages = this.localMessages.get(conversation) ?? [];
        const user = this.config.user;
        const created = new Date().toISOString();
        const files = parts.voice_message ? [parts.voice_message] : parts.attachments;
        const attachments = files.map((file, index) => {
            const source = URL.createObjectURL(file);
            const kind = file.type.startsWith('image/') ? 'image' : file.type.startsWith('video/') ? 'video' : null;
            return {
                id: index + 1, name: file.name, bytes: file.size, mime_type: file.type, localFile: file,
                download_url: source, preview_url: kind ? source : null, preview_type: kind,
                ...(parts.voice_message ? {
                    audio_url: source, audio_duration_ms: parts.voice_duration_ms, audio_waveform: parts.voice_waveform,
                } : {}),
            };
        });
        const media = attachments.filter(file => file.preview_type);
        const documents = attachments.filter(file => !file.preview_type);
        const batches = media.length && documents.length ? [media, documents] : [attachments];
        for (const [index, batch] of batches.entries()) {
            messages.push({
                id: 'local-' + ++this.localMessageSequence, conversation_id: conversation, created_at: created,
                local_only: true, is_mine: true, sender_id: user.id, sender_name: user.name, reactions: [],
                attachments: batch, text: index === 0 ? parts.text : null, mentions: index === 0 ? (parts.mentions ?? []) : [],
                mention_all: index === 0 && Boolean(parts.mention_all),
                link_preview: index === 0 ? this.linkDraft?.preview : null,
                reply_to: index === 0 && this.reply ? {
                    id: this.reply.id, sender_name: this.reply.sender_name,
                    text: this.reply.text || this.reply.attachments[0]?.name || this.t('attachment'),
                } : null,
            });
        }
        this.localMessages.set(conversation, messages);
    }

    canSelectMessage(message) {
        return !message.group_event && (this.config.features.delete_for_me || canDeleteForEveryone(message));
    }

    toggleDeleteSelection(id) {
        const message = this.messages.get(id);
        if (!message || this.deleting || this.sending) return;
        const wasSelecting = this.deleteSelection.size > 0;
        if (this.deleteSelection.has(id)) {
            this.deleteSelection.delete(id);
        } else {
            if (!this.canSelectMessage(message)) return;
            const limit = this.config.limits.delete_selection ?? 100;
            if (this.deleteSelection.size >= limit) {
                this.updateDeleteSelection();
                this.status(this.t('delete_limit').replace(':count', limit), true);
                return;
            }
            this.deleteSelection.set(id, message);
            if (!wasSelecting) this.exitVoiceControls();
        }
        this.closeFlyout();
        this.status('');
        if (wasSelecting === (this.deleteSelection.size > 0)) {
            this.updateDeleteSelection();
        } else {
            this.renderSelectionTransition();
            const target = this.deleteSelection.size ? this.timelineRows.get(id)?.node.firstElementChild : this.refs.draft;
            target?.focus({ preventScroll: true });
        }
    }

    renderSelectionTransition() {
        const { timeline, form, selectionBar } = this.refs;
        const active = this.deleteSelection.size > 0;
        const motion = active !== (timeline.dataset.selecting === 'true')
            && this.isOpen && !matchMedia('(prefers-reduced-motion: reduce)').matches;
        const visible = [];
        if (motion) {
            const viewport = timeline.getBoundingClientRect();
            for (const { node } of this.timelineRows.values()) {
                const content = node.lastElementChild;
                const rect = content.getBoundingClientRect();
                if (rect.bottom > viewport.top && rect.top < viewport.bottom) visible.push({ content, rect });
            }
        }

        this.renderTimeline('preserve');
        if (!motion) return;
        const timing = { duration: 160, easing: 'cubic-bezier(.22, .8, .3, 1)' };
        for (const { content, rect } of visible) {
            if (!content.isConnected) continue;
            const next = content.getBoundingClientRect();
            const x = rect.left - next.left;
            const y = rect.top - next.top;
            if (Math.abs(x) < 1 && Math.abs(y) < 1) continue;
            content.animate?.([{ transform: `translate(${x}px, ${y}px)` }, { transform: 'none' }], timing);
        }
        const footer = active ? selectionBar : form;
        footer.animate?.([{ opacity: .35, transform: 'translateY(6px)' }, { opacity: 1, transform: 'none' }], timing);
    }

    updateDeleteSelection() {
        const { timeline, form, selectionBar, selectionCount, cancelSelection, deleteSelection } = this.refs;
        const count = this.deleteSelection.size;
        const active = count > 0;
        const wasSelecting = timeline.dataset.selecting === 'true';
        timeline.dataset.selecting = String(active);
        form.hidden = !this.selected || active;
        if (wasSelecting && !form.hidden) this.updateDraft();
        selectionBar.hidden = !active;
        const label = this.t('selected_count').replace(':count', count);
        if (selectionCount.textContent !== label) selectionCount.textContent = label;
        cancelSelection.disabled = deleteSelection.disabled = Boolean(this.deleting);
        if (!active && !wasSelecting) return;
        for (const [id, { node, message }] of this.timelineRows) {
            if (message.local_only || message.group_event) {
                node.inert = active;
                continue;
            }
            const checked = this.deleteSelection.has(id);
            const checkbox = node.firstElementChild;
            checkbox.hidden = !active || (!checked && !this.canSelectMessage(message));
            checkbox.checked = checked;
            checkbox.disabled = Boolean(this.deleting);
            node.dataset.selected = String(checked);
            node.lastElementChild.inert = active;
        }
    }

    cancelDeleteSelection(focus = true) {
        if (!this.deleteSelection.size || this.deleting) return;
        this.deleteSelection.clear();
        this.closeFlyout();
        this.status('');
        this.renderSelectionTransition();
        if (focus) this.refs.draft.focus({ preventScroll: true });
    }

    canDeleteSelectionForEveryone() {
        return [...this.deleteSelection].every(([id, message]) => canDeleteForEveryone(this.messages.get(id) ?? message));
    }

    showDeleteOptions() {
        const count = this.deleteSelection.size;
        if (!count || this.deleting) return;
        const title = this.t(count === 1 ? 'delete_one' : 'delete_multiple').replace(':count', count);
        const controls = element('div', 'inner-threads-delete-options', element('strong', '', title));
        if (this.canDeleteSelectionForEveryone()) {
            controls.append(button(this.t('delete'), 'inner-threads-button inner-threads-danger', () => void this.deleteMessages('everyone')));
        }
        if (this.config.features.delete_for_me) {
            controls.append(button(this.t('hide'), 'inner-threads-button', () => void this.deleteMessages('me')));
        }
        controls.append(button(this.t('cancel'), 'inner-threads-button', () => this.closeFlyout(true)));
        this.openFlyout(this.refs.deleteSelection, controls, 'selection');
    }

    async deleteMessages(scope) {
        if (!this.selected || this.deleting || !this.deleteSelection.size) return;
        this.closeFlyout(true);
        if (scope === 'everyone' && !this.canDeleteSelectionForEveryone()) {
            this.status(this.t('delete_everyone_unavailable'), true);
            return;
        }

        const id = this.selected.id;
        const epoch = this.selectionEpoch;
        const ids = [...this.deleteSelection.keys()];
        this.deleting = true;
        this.updateDeleteSelection();
        try {
            await this.client.write('DELETE', messagesPath(id), { scope, message_ids: ids });
            if (epoch !== this.selectionEpoch) return;
            this.applyDeletedMessages(ids, scope);
            this.renderSelectionTransition();
            this.status('');
            if (this.isOpen) this.refs.draft.focus({ preventScroll: true });
            await this.loadInbox();
        } catch (error) {
            if (epoch !== this.selectionEpoch) return;
            if (scope === 'everyone' && error.status === 403) this.status(this.t('delete_everyone_unavailable'), true);
            else this.fail(error);
        } finally {
            if (epoch === this.selectionEpoch) {
                this.deleting = false;
                this.updateDeleteSelection();
                if (this.isOpen && this.deleteSelection.size) this.refs.deleteSelection.focus({ preventScroll: true });
            }
        }
    }

    applyDeletedMessages(ids, scope) {
        if (!ids.length) return false;
        const affected = new Set(ids);
        const privateDelete = scope === 'me';
        const deletedAt = new Date().toISOString();
        let changed = false;
        for (const [id, message] of this.messages) {
            if (affected.has(id)) {
                if (privateDelete) {
                    this.messages.delete(id);
                    changed = true;
                    continue;
                }
                if (!message.deleted_at) {
                    this.messages.set(id, { ...message, deleted_at: deletedAt, text: null, mentions: [], reply_to: null,
                        attachments: [], reactions: [], receipts: null, starred: false, can_edit: false,
                        can_delete_for_all: false, delete_for_all_until: null });
                    changed = true;
                }
            } else if (affected.has(message.reply_to?.id)) {
                const reply = privateDelete ? null : { ...message.reply_to, text: this.t('message_deleted') };
                if (privateDelete || message.reply_to.text !== reply.text) {
                    this.messages.set(id, { ...message, reply_to: reply });
                    changed = true;
                }
            }
        }
        for (const id of affected) changed = this.deleteSelection.delete(id) || changed;
        if (this.flyout?.kind === 'selection' && changed) this.closeFlyout();
        if (affected.has(this.editing?.id)) this.clearDraft();
        else if (affected.has(this.reply?.id)) {
            this.reply = null;
            this.updateDraft();
        }
        return changed;
    }

    messageAction(kind, message, value) {
        if (kind === 'reaction-details') {
            showReactionDetails(this, message, value);
            return;
        }
        this.closeFlyout(kind === 'star' && this.refs.flyout.contains(document.activeElement));
        if (kind === 'select-delete') {
            this.toggleDeleteSelection(message.id);
            return;
        }
        if (kind === 'info') {
            showMessageInfo(this, message);
            return;
        }
        if (kind === 'preview') {
            showAttachment(this, value, null, message.attachments);
            return;
        }
        if (kind === 'jump') {
            if (!this.highlight(message.id)) void this.openChat(this.selected.id, message.id);
            return;
        }
        if (kind === 'reply' || kind === 'edit') {
            if (this.sending) return;
            if (kind === 'edit') {
                this.clearDraft();
                this.editing = message;
                this.mentionAll = mentionsEveryone(message, this.t('mention_all'));
                this.mentions = new Set(this.mentionAll ? [] : message.mentions);
                for (const member of this.selected?.members ?? []) {
                    if (this.mentions.has(member.id)) this.typedMentions.set(member.id, member.name);
                }
                this.refs.draft.value = message.text;
            } else {
                if (this.editing) this.clearDraft();
                this.reply = message;
            }
            this.updateDraft();
            this.refs.draft.focus({ preventScroll: true });
            return;
        }

        if (kind === 'star') {
            const restoreFocus = value?.matches(':focus-visible');
            void this.setMessageStar(message).then(() => {
                if (restoreFocus && this.selected?.id === message.conversation_id) {
                    this.timelineRows.get(message.id)?.node.querySelector('.inner-threads-message-more')?.focus({ preventScroll: true });
                }
            }).catch(error => this.fail(error));
        } else if (kind === 'react') {
            void this.changeReaction(message, value).catch(error => this.fail(error));
        }
    }

    async changeReaction(message, emoji) {
        const path = messagesPath(message.conversation_id) + '/' + message.id;
        const { message: updated } = await this.client.write('PUT', path + '/reaction', { emoji });
        if (this.selected?.id === message.conversation_id && this.messages.has(message.id)) {
            this.merge([updated]);
            this.renderTimeline();
        }
        return updated;
    }

    async setMessageStar(message) {
        const path = messagesPath(message.conversation_id) + '/' + message.id;
        const { starred } = await this.client.write('PUT', path + '/star', { starred: !message.starred });
        const current = this.selected?.id === message.conversation_id && this.messages.get(message.id);
        if (current) {
            this.merge([{ ...current, starred }]);
            this.renderTimeline();
        }
        return { ...message, starred };
    }

    openMessageContact(member) {
        if (member.id === this.config.user.id) {
            showProfile(this);
        } else {
            const current = this.selected?.members?.find(person => person.id === member.id);
            showContact(this, null, { member: current ?? member });
        }
    }

    async openMessageGroup(id) {
        try {
            const { conversation } = await this.client.get(conversationPath(id), {}, this.listeners.signal);
            if (this.isOpen && !this.destroyed) showContact(this, conversation);
        } catch (error) {
            if (!this.destroyed) this.fail(error);
        }
    }

    renderSavedMessage(message, conversation, { preview, update, jump }) {
        const members = conversation.members ?? [];
        const group = conversation.type === 'group';
        if (group && members.some(member => !this.senderColors.has(member.id))) {
            for (const id of members.map(member => member.id).sort()) this.colorForSender(id);
        }
        return renderMessage(message, {
            t: this.t, config: this.config, client: this.client, locale: this.locale, timeZone: this.dates.timeZone,
            members, senderColor: group ? this.colorForSender(message.sender_id) : null, saved: true,
            openContact: group ? member => this.openMessageContact(member) : null,
            openGroup: group ? () => void this.openMessageGroup(message.conversation_id) : null,
            action: (kind, entry, value) => {
                if (kind === 'jump') {
                    if (jump) jump(entry.id);
                    else void this.jumpToMessage(message.conversation_id, entry.id);
                }
                if (kind === 'preview') preview(entry, value);
                if (kind === 'reaction-details') showReactionDetails(this, entry, value, update);
                if (kind === 'star') void this.setMessageStar(entry).then(update).catch(error => this.fail(error));
            },
        });
    }

    async updateProfile(changes) {
        const state = await this.client.write('PATCH', 'profile', changes);
        this.applyProfile(state);
    }

    applyProfile({ user, profile }) {
        if (this.destroyed) return;
        this.directoryAvatar = user.avatar_url;
        this.config.user = this.localProfilePhoto ? { ...user, avatar_url: this.localProfilePhoto } : user;
        this.config.profile = profile;
        this.root.dataset.theme = profile.theme ?? this.defaultTheme;
        this.syncNotificationState();
        this.renderInbox();
        if (this.selected?.is_self) this.renderHeader();
    }

    async saveProfilePhoto(photo) {
        if (this.destroyed) return;
        if (this.localAttachments) {
            if (this.localProfilePhoto) URL.revokeObjectURL(this.localProfilePhoto.href);
            this.localProfilePhoto = new URL(URL.createObjectURL(photo));
            this.applyProfile({ user: { ...this.config.user, avatar_url: this.directoryAvatar }, profile: this.config.profile });
            return;
        }
        const data = new FormData();
        data.append('photo', photo, 'profile.jpg');
        this.applyProfile(await this.client.write('POST', 'profile/photo', data));
    }

    async removeProfilePhoto() {
        if (this.localAttachments) {
            if (this.localProfilePhoto) URL.revokeObjectURL(this.localProfilePhoto.href);
            this.localProfilePhoto = null;
            this.applyProfile({ user: { ...this.config.user, avatar_url: this.directoryAvatar }, profile: this.config.profile });
            return;
        }
        this.applyProfile(await this.client.write('DELETE', 'profile/photo'));
    }

    async setMuteAll(muted) {
        await this.updateProfile({ notifications_muted: muted });
        if (!muted && this.notificationPermission === 'granted') this.setNotificationPreference(true);
    }

    restoreNotifications() {
        const available = this.config.features.browser_notifications && canRequestNotifications();
        if (!available) {
            this.notificationKey = null;
            this.syncNotificationState();
            return;
        }
        const path = new URL(this.client.base ?? window.location.href, document.baseURI).pathname;
        this.notificationKey = 'inner-threads-notify:' + path + ':' + this.config.user.id;
        try {
            this.notificationsOptedIn = localStorage.getItem(this.notificationKey) === '1';
        } catch {
            this.notificationsOptedIn = false;
        }
        this.syncNotificationState();
        if (!this.notificationObserver) {
            this.notificationObserver = navigator.permissions?.query({ name: 'notifications' }).then(status => {
                if (!this.destroyed) status.addEventListener('change', () => this.syncNotificationState(), { signal: this.listeners.signal });
            }).catch(() => {}); // Focus and polling also pick up permission changes.
        }
    }

    syncNotificationState() {
        const permission = this.notificationKey ? Notification.permission : null;
        const enabled = permission === 'granted' && Boolean(this.notificationsOptedIn)
            && !this.config.profile.notifications_muted;
        if (this.notificationsEnabled && !enabled) {
            this.noticeFloor = null;
            this.noticeSeen.clear();
        }
        const changed = permission !== this.notificationPermission || enabled !== this.notificationsEnabled;
        this.notificationPermission = permission;
        this.notificationsEnabled = enabled;
        const show = Boolean(permission && permission !== 'granted');
        this.refs.browserNotifications.hidden = !show;
        this.refs.body.toggleAttribute('data-notification-bell', show);
        if (changed) this.root.dispatchEvent(new Event('inner-threads:notification-state'));
    }

    setNotificationPreference(enabled) {
        if (!this.notificationKey || this.destroyed) return;
        this.notificationsOptedIn = enabled;
        try {
            localStorage.setItem(this.notificationKey, enabled ? '1' : '0');
        } catch {
            // The current-page preference still works in privacy mode.
        }
        this.syncNotificationState();
        if (this.notificationsEnabled) {
            void this.loadInboxPage('active').catch(error => {
                if (!this.destroyed) this.fail(error);
            });
        }
    }

    async enableNotifications(control, fallback) {
        this.syncNotificationState();
        if (control.disabled || !this.notificationPermission) return;
        if (this.notificationPermission === 'denied') {
            this.status(this.t('notification_denied'), true);
            return;
        }

        control.disabled = true;
        try {
            const permission = this.notificationPermission === 'granted'
                ? 'granted' : await Notification.requestPermission();
            if (this.destroyed) return;
            if (permission === 'granted') {
                this.setNotificationPreference(true);
            } else {
                this.syncNotificationState();
                if (permission === 'denied') this.status(this.t('notification_denied'), true);
            }
        } catch (error) {
            if (!this.destroyed) this.fail(error);
        } finally {
            control.disabled = false;
            if (!this.destroyed && control.hidden && !document.activeElement?.closest('.inner-threads')) {
                fallback?.focus({ preventScroll: true });
            }
        }
    }

    notify({ notification_cursor, notifications }) {
        this.syncNotificationState();
        if (!this.notificationsEnabled || !Number.isSafeInteger(notification_cursor)) return;
        if (this.noticeFloor === null) this.noticeFloor = notification_cursor;
        for (const { conversation_id: id, message_id: message } of notifications ?? []) {
            if (message <= (this.noticeSeen.get(id) ?? this.noticeFloor)) continue;
            this.noticeSeen.set(id, message);
            if (!document.hidden) continue;
            try {
                const notification = new Notification(this.t('new_message'), { tag: this.notificationKey + ':' + id });
                notification.onclick = () => {
                    window.focus();
                    void this.open(id);
                    notification.close();
                };
            } catch {
                // Some mobile browsers require native push for system notifications.
            }
        }
    }

    status(text, error = false, retry = false) {
        const { status, statusText, statusAnnouncement, statusRetry } = this.refs;
        setOverlayOpen(status, Boolean(text));
        if (statusAnnouncement.textContent !== text) statusAnnouncement.textContent = text;
        if (!text) return;
        status.dataset.error = String(error);
        statusRetry.hidden = !retry;
        statusText.textContent = text;
    }

    errorText(error) {
        if ([401, 419].includes(error.status)) return this.t('session_expired');
        if (error.status === 413) return this.t('upload_request_too_large');
        if (error.status === 422 && error.message) return error.message;
        return this.t('error');
    }

    fail(error) {
        this.status(this.errorText(error), true, !this.ready);
    }
}

export { createInnerThreadsClient, echoSubscribe } from './client.js';
