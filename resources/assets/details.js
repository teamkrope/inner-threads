import { attachmentUrl, safeHttpUrl } from './client.js';
import { attachmentDownload, avatar, button, element, fileMetadata, groupNameField, icon, iconButton, messageLinks, receiptIcon, timeLabel } from './dom.js';
import { confirmAction, drawer, isDrawerContent, perform, showMemberPicker } from './dialogs.js';
import { resizePhoto } from './profile.js';

let nextShare = 0;
const dateTime = (value, widget) => timeLabel(value, widget.locale, {
    dateStyle: 'medium', timeStyle: 'short', timeZone: widget.dates.timeZone,
});

function personRow(person, caption) {
    return element('div', 'inner-threads-person-row',
        avatar(person.avatar_url, { small: true }),
        element('div', '', element('strong', '', person.name), caption ? element('span', 'inner-threads-subtle', caption) : null));
}

function downloadLink(file, base, text) {
    const url = attachmentUrl(file, 'download_url', base);
    return url ? attachmentDownload(file, url, 'inner-threads-download', text, text) : null;
}

export function showReactionDetails(widget, message, anchor, update = null) {
    const { t } = widget;
    const caption = count => t(count === 1 ? 'one_reaction' : 'reaction_total').replace(':count', count);
    const title = element('p', 'inner-threads-reaction-title', t('view_reactions'));
    const filters = element('div', 'inner-threads-reaction-filters');
    const list = element('div', 'inner-threads-reaction-people');
    const status = element('p', 'inner-threads-detail-empty', t('loading'));
    status.setAttribute('role', 'status');
    const content = element('section', 'inner-threads-reaction-details', title, filters, list, status);
    widget.openFlyout(anchor, content, 'reaction-details');
    if (widget.flyout?.anchor !== anchor) return;

    const flyout = widget.flyout;
    const active = () => widget.flyout === flyout;
    const removal = async control => {
        control.disabled = true;
        try {
            const next = await widget.changeReaction(message, null);
            if (active()) widget.closeFlyout(true);
            update?.(next);
        } catch (error) {
            if (active()) {
                control.disabled = false;
                widget.fail(error);
            }
        }
    };
    void widget.client.get('conversations/' + message.conversation_id + '/messages/' + message.id + '/reactions').then(({ reactions }) => {
        if (!active()) return;
        title.textContent = caption(reactions.length);
        status.hidden = reactions.length > 0;
        status.textContent = t('no_reactions');
        const counts = new Map();
        for (const { emoji } of reactions) counts.set(emoji, (counts.get(emoji) ?? 0) + 1);
        const tabs = new Map();
        const render = emoji => {
            for (const [key, control] of tabs) control.setAttribute('aria-pressed', String(emoji === key));
            list.replaceChildren(...reactions.filter(item => emoji === null || item.emoji === emoji).map(person => {
                const name = person.is_me ? t('you') : person.name;
                const row = person.is_me
                    ? button('', 'inner-threads-reaction-person', () => void removal(row))
                    : element('div', 'inner-threads-reaction-person');
                row.append(avatar(person.avatar_url, { small: true }),
                    element('span', 'inner-threads-reaction-person-name', name,
                        person.is_me ? element('small', 'inner-threads-subtle', t('remove_reaction')) : null),
                    element('span', 'inner-threads-reaction-person-emoji', person.emoji));
                return row;
            }));
            if (active()) widget.positionFlyout();
        };
        if (reactions.length) {
            for (const [emoji, count] of [[null, reactions.length], ...[...counts].sort((a, b) => b[1] - a[1])]) {
                const tab = button((emoji ?? t('all')) + ' ' + count, 'inner-threads-filter', () => render(emoji));
                tabs.set(emoji, tab);
                filters.append(tab);
            }
        }
        render(null);
        if (document.activeElement === anchor) tabs.get(null)?.focus({ preventScroll: true });
    }).catch(error => {
        if (active()) {
            status.textContent = t('retry');
            widget.fail(error);
        }
    });
}

export function showAttachment(widget, file, back = null, files = [file]) {
    const entries = files.map(attachment => ({
        ...attachment,
        source: attachmentUrl(attachment, 'preview_url', widget.client.base),
        kind: attachment.preview_url ? (attachment.preview_type ?? 'image') : 'file',
    }));
    showAttachmentViewer(widget, entries, files.indexOf(file), back);
}

export function showDraftAttachments(widget, attachments, active) {
    showAttachmentViewer(widget, attachments.map(({ file, source, kind }) => ({
        name: file.name, bytes: file.size, source, kind, localFile: file,
    })), attachments.indexOf(active));
}

function showAttachmentViewer(widget, files, active, back = null) {
    if (active < 0 || !files.length) return;
    const { t } = widget;
    const stage = element('div', 'inner-threads-attachment-stage');
    const name = element('strong');
    const metadata = element('small');
    const position = element('span', 'inner-threads-attachment-position');
    position.setAttribute('role', 'status');
    const download = element('div', 'inner-threads-attachment-download');
    const previous = iconButton(t('previous_attachment'), 'back', () => select(active - 1));
    const next = iconButton(t('next_attachment'), 'back', () => select(active + 1), 'inner-threads-attachment-next');
    const navigation = files.length > 1 ? element('div', 'inner-threads-attachment-navigation', previous, position, next) : null;
    const close = iconButton(t('close') + ' ' + t('preview_attachment').toLowerCase(), 'close', () => widget.closeAttachmentPreview());
    const toolbar = element('div', 'inner-threads-attachment-toolbar',
        element('div', 'inner-threads-file-details', name, metadata), download, close);
    const parent = widget.openAttachmentPreview([toolbar, stage, navigation], back);
    const listeners = new AbortController();
    parent.addEventListener('click', event => {
        if (event.target === parent || event.target === stage) widget.closeAttachmentPreview();
    }, { signal: listeners.signal });
    parent.addEventListener('close', () => {
        listeners.abort();
        stage.querySelector('video')?.pause();
    }, { once: true });
    parent.addEventListener('keydown', event => {
        if (files.length < 2 || event.defaultPrevented || event.target.closest('video') || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
        const rtl = getComputedStyle(parent).direction === 'rtl';
        const direction = event.key === (rtl ? 'ArrowLeft' : 'ArrowRight') ? 1 : -1;
        event.preventDefault();
        select(active + direction);
    }, { signal: listeners.signal });

    function showDocument(file, unavailable = false) {
        const placeholder = element('div', 'inner-threads-attachment-document', icon('file'),
            unavailable ? element('p', '', t('attachment_preview_unavailable')) : null);
        stage.replaceChildren(placeholder);
        const local = file.localFile;
        if (local && (local.type === 'text/plain' || (!local.type && /\.txt$/i.test(local.name)))) {
            void local.slice(0, 8192).text().then(text => {
                if (text.trim() && stage.contains(placeholder)) placeholder.replaceWith(element('pre', 'inner-threads-attachment-text', text));
            }, () => {});
        }
    }

    function select(index) {
        active = (index + files.length) % files.length;
        const file = files[active];
        name.textContent = name.title = file.name;
        metadata.textContent = fileMetadata(file);
        position.textContent = (active + 1) + ' / ' + files.length;
        const link = downloadLink(file, widget.client.base, t('download'));
        link?.replaceChildren(icon('download'), element('span', '', t('download')));
        download.replaceChildren(...(link ? [link] : []));
        stage.querySelector('video')?.pause();
        if (!file.source) {
            showDocument(file, file.kind !== 'file');
            return;
        }
        const media = element(file.kind === 'video' ? 'video' : 'img', 'inner-threads-attachment-preview');
        if (file.kind === 'video') Object.assign(media, { controls: true, playsInline: true, preload: 'metadata' });
        else media.alt = file.name;
        media.addEventListener('error', () => {
            if (stage.contains(media)) showDocument(file, true);
        }, { once: true });
        media.src = file.source;
        stage.replaceChildren(media);
    }

    select(active);
    close.focus({ preventScroll: true });
}

function groupPhotoControls(widget, conversation, portrait) {
    const { t, client } = widget;
    const input = element('input');
    input.type = 'file';
    input.accept = 'image/jpeg,image/png,image/webp';
    input.hidden = true;
    const choose = button(t('change_group_photo'), 'inner-threads-button', () => input.click());
    const remove = button(t('remove_group_photo'), 'inner-threads-button', () => void save(remove));
    const controls = element('div', 'inner-threads-profile-photo-actions', choose, remove, input);
    remove.hidden = !conversation.avatar_url;
    const path = 'conversations/' + conversation.id + '/photo';
    let saving = false;

    async function save(control, file = null) {
        if (saving) return;
        saving = true;
        const other = control === choose ? remove : choose;
        other.disabled = true;
        try {
            await perform(widget, control, async () => {
                let payload;
                if (file) {
                    let photo;
                    try {
                        photo = await resizePhoto(file, widget.config.limits.profile_photo_bytes);
                    } catch {
                        if (isDrawerContent(widget, controls)) widget.status(t('profile_photo_invalid'), true);
                        return;
                    }
                    payload = new FormData();
                    payload.append('photo', photo, 'group-photo.jpg');
                }
                const { conversation: updated } = await client.write(file ? 'POST' : 'DELETE', path, payload);
                widget.applyConversation(updated);
                if (isDrawerContent(widget, controls)) {
                    portrait.firstElementChild.replaceWith(avatar(updated.avatar_url, { group: true }));
                    remove.hidden = !updated.avatar_url;
                }
                await widget.refresh();
            });
        } finally {
            saving = other.disabled = false;
        }
    }

    input.addEventListener('change', () => {
        const [file] = input.files;
        input.value = '';
        if (file) void save(choose, file);
    });
    return controls;
}

function contactSummary(widget, conversation, message = null) {
    const { t } = widget;
    const portrait = element('div', 'inner-threads-contact-portrait',
        avatar(conversation.avatar_url, { group: conversation.type === 'group' }));
    const title = element('strong', '', conversation.title);
    const summary = element('div', 'inner-threads-contact-summary', portrait, title, message);
    if (!conversation.can_manage) return summary;

    const { name, field, counter, setValue, isValid } = groupNameField(t('group_name'), widget.config.limits.group_name);
    name.placeholder = '';
    const save = iconButton(t('save'), 'check', null, 'inner-threads-contact-save');
    save.type = 'submit';
    save.title = t('save');
    const editor = element('form', 'inner-threads-contact-editor', field, save, counter);
    const edit = iconButton(t('rename_group'), 'edit', () => setEditing(editor.hidden), 'inner-threads-contact-edit');
    edit.setAttribute('aria-expanded', 'false');
    editor.hidden = true;
    portrait.append(edit);
    summary.append(editor, groupPhotoControls(widget, conversation, portrait));

    function setEditing(editing, restoreFocus = true) {
        setValue(editing ? title.textContent : '');
        editor.hidden = !editing;
        title.hidden = editing;
        edit.setAttribute('aria-expanded', String(editing));
        save.disabled = true;
        if (editing) {
            name.focus({ preventScroll: true });
            name.select();
        } else if (restoreFocus) edit.focus({ preventScroll: true });
    }

    name.addEventListener('input', () => {
        save.disabled = !isValid() || name.value.trim() === title.textContent;
    });
    // Keep the field focused through a pointer click on either edit control.
    save.addEventListener('pointerdown', event => event.preventDefault());
    edit.addEventListener('pointerdown', event => {
        if (!editor.hidden) event.preventDefault();
    });
    editor.addEventListener('focusout', event => {
        if (!editor.hidden && !name.readOnly && !editor.contains(event.relatedTarget)) setEditing(false, false);
    });
    editor.addEventListener('keydown', event => {
        if (event.isComposing || name.readOnly) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            setEditing(false);
        } else if (event.key === 'Enter' && event.target === name) {
            event.preventDefault();
            editor.requestSubmit();
        }
    });
    editor.addEventListener('submit', event => {
        event.preventDefault();
        const value = name.value.trim();
        if (save.disabled || !isValid() || value === title.textContent) return;
        name.readOnly = edit.disabled = true;
        void perform(widget, save, async () => {
            let updated;
            try {
                ({ conversation: updated } = await widget.client.write('PATCH', 'conversations/' + conversation.id, { title: value }));
            } finally {
                name.readOnly = edit.disabled = false;
            }
            widget.applyConversation(updated);
            if (isDrawerContent(widget, editor)) {
                title.textContent = updated.title;
                setEditing(false);
            }
            await widget.refresh();
        });
    });
    return summary;
}

function contactControls(widget, conversation) {
    const { t, client } = widget;
    let muted = conversation.muted;
    const mark = element('span', 'inner-threads-contact-control-icon');
    const mute = button('', 'inner-threads-button');
    const section = element('div', 'inner-threads-contact-controls',
        element('div', 'inner-threads-contact-control', mark, element('span', '', t('conversation_notifications')), mute));
    const updateMute = () => {
        const label = muted ? 'unmute' : 'mute';
        mark.replaceChildren(icon(muted ? 'bellOff' : 'bell'));
        mute.textContent = t(label + '_action');
        mute.setAttribute('aria-label', t(label));
    };
    mute.addEventListener('click', () => void perform(widget, mute, async () => {
        const next = !muted;
        await client.write('PUT', 'conversations/' + conversation.id + '/preferences', { muted: next });
        muted = next;
        if (widget.selected?.id === conversation.id) widget.applyConversation({ ...widget.selected, muted });
        updateMute();
        await widget.loadInbox();
    }));
    updateMute();

    let archived = conversation.archived;
    const archive = button('', 'inner-threads-button');
    const updateArchive = () => {
        archive.textContent = t(archived ? 'restore_action' : 'archive_action');
        archive.setAttribute('aria-label', t(archived ? 'restore_chat' : 'archive_chat'));
    };
    archive.addEventListener('click', () => void perform(widget, archive, async () => {
        const current = widget.selected?.id === conversation.id ? widget.selected : null;
        const next = !(current?.archived ?? archived);
        await client.write('PUT', 'conversations/' + conversation.id + '/archive', { archived: next });
        archived = next;
        if (widget.selected?.id === conversation.id) widget.applyConversation({ ...widget.selected, archived });
        updateArchive();
        widget.forgetInboxChat(conversation.id);
        await widget.loadInbox();
    }));
    updateArchive();
    section.append(element('div', 'inner-threads-contact-control',
        element('span', 'inner-threads-contact-control-icon', icon('archive')), element('span', '', t('archive_chat')), archive));

    return section;
}

function confirmMemberAction(widget, anchor, { kind, prompt, label }, callback) {
    const confirm = button(label, 'inner-threads-action inner-threads-action-danger', () => {
        widget.closeFlyout(true);
        void perform(widget, anchor, callback);
    });
    confirm.setAttribute('aria-description', prompt);
    const popover = element('div', 'inner-threads-member-confirm', element('p', '', prompt), confirm);
    widget.openFlyout(anchor, popover, kind);
}

function groupMembers(widget, chat, returnTo) {
    const { t, client } = widget;
    const path = 'conversations/' + chat.id + '/members';
    const owner = chat.role === 'owner';
    const add = chat.can_manage ? iconButton(t('add_members'), 'people',
        () => showMemberPicker(widget, widget.selected?.id === chat.id ? widget.selected : chat, { onReturn: returnTo }), 'inner-threads-member-control') : null;
    const list = element('div', 'inner-threads-group-member-list');
    const count = element('h4');
    const section = element('section', 'inner-threads-group-members',
        element('div', 'inner-threads-section-head', count, add), list);

    function updateCount(size) {
        count.textContent = t(size === 1 ? 'member_count_one' : 'member_count').replace(':count', size);
        if (add) {
            add.disabled = size >= widget.config.limits.groups;
            add.title = add.disabled ? t('group_full') : '';
        }
    }
    updateCount(chat.member_count);

    for (const member of chat.members) {
        const name = member.name + (member.is_me ? ' (' + t('you') + ')' : '');
        const title = member.is_me ? element('strong', '', name) : button(name, 'inner-threads-person-link',
            () => showContact(widget, null, { member, back: returnTo }));
        const actions = element('div', 'inner-threads-member-actions');
        const row = element('div', 'inner-threads-group-member', avatar(member.avatar_url, { small: true }),
            element('div', 'inner-threads-group-member-name', title,
                element('span', 'inner-threads-subtle', t(member.role))), actions);
        if (member.is_me || member.can_contact !== false) {
            const label = member.is_me ? t('message_yourself') : t('message_member').replace(':name', () => member.name);
            actions.append(iconButton(label, 'chat',
                () => void widget.startDirect(member.id), 'inner-threads-member-control'));
        }
        if (chat.can_manage && !member.is_me && member.role !== 'owner') {
            if (owner) {
                const menu = element('div', 'inner-threads-action-items');
                const more = iconButton(t('member_actions').replace(':name', () => member.name), 'menu',
                    () => widget.openFlyout(more, menu), 'inner-threads-member-control');
                more.setAttribute('aria-expanded', 'false');
                const role = member.role === 'admin' ? 'member' : 'admin';
                const promote = button(t(role === 'admin' ? 'promote' : 'demote'), 'inner-threads-action');
                promote.addEventListener('click', () => {
                    widget.closeFlyout(true);
                    void perform(widget, more, async () => {
                        const { conversation } = await client.write('PATCH', path, { user_id: member.id, role });
                        widget.applyConversation(conversation);
                        if (isDrawerContent(widget, list)) returnTo(conversation);
                        await widget.refresh();
                    });
                });
                const transfer = button(t('transfer'), 'inner-threads-action', () =>
                    confirmMemberAction(widget, more, {
                        kind: 'member-transfer',
                        prompt: t('transfer_check').replace(':name', () => member.name),
                        label: t('confirm_transfer'),
                    }, async () => {
                        const { conversation } = await client.write('PATCH', path, { user_id: member.id, role: 'owner' });
                        widget.applyConversation(conversation);
                        if (isDrawerContent(widget, list)) returnTo(conversation);
                        await widget.refresh();
                    }));
                menu.append(promote, transfer);
                actions.append(more);
            }
            if (owner || member.role !== 'admin') {
                const remove = iconButton(t('remove') + ' ' + member.name, 'trash', null,
                    'inner-threads-member-control inner-threads-member-remove');
                remove.setAttribute('aria-expanded', 'false');
                remove.addEventListener('click', () =>
                    confirmMemberAction(widget, remove, {
                        kind: 'member-remove',
                        prompt: t('remove_member_prompt').replace(':name', () => member.name),
                        label: t('confirm_remove_member'),
                    }, async () => {
                        await client.write('DELETE', path, { user_id: member.id });
                        const current = widget.selected?.id === chat.id ? widget.selected : chat;
                        const members = current.members.filter(person => person.id !== member.id);
                        widget.applyConversation({ ...current, members, member_count: members.length });
                        if (isDrawerContent(widget, row)) {
                            const focused = document.activeElement;
                            row.remove();
                            updateCount(list.childElementCount);
                            if (focused === document.body || row.contains(focused)) {
                                (add && !add.disabled ? add : widget.refs.drawer.querySelector('header button'))?.focus({ preventScroll: true });
                            }
                        }
                        await widget.refresh();
                    }));
                actions.append(remove);
            }
        }
        list.append(row);
    }
    return section;
}

function groupExit(widget, chat, returnTo) {
    if (chat.role === 'owner' || !widget.config.features.groups || !widget.config.groups.allow_member_leave) return null;
    return button(widget.t('leave'), 'inner-threads-button inner-threads-danger inner-threads-group-exit', () =>
        confirmAction(widget, 'leave_check', 'leave', async () => {
            await widget.client.write('DELETE', 'conversations/' + chat.id + '/members');
            widget.forgetInboxChat(chat.id);
            if (widget.selected?.id === chat.id) widget.clearSelection();
            await widget.loadInbox();
        }, returnTo));
}

export function showContact(widget, conversation, { member = null, back = null, initialTab = 'links', restore = null } = {}) {
    const { t, client } = widget;
    const heading = t(conversation?.type === 'group' ? 'group_info' : 'contact_info');
    const message = member && member.can_contact !== false ? iconButton(t('message_member').replace(':name', () => member.name), 'chat', null,
        'inner-threads-member-control') : null;
    const profile = conversation ?? { title: member.name, avatar_url: member.avatar_url };
    const body = element('div', 'inner-threads-dialog-body inner-threads-contact', contactSummary(widget, profile, message));
    const parent = drawer(widget, heading, body, back);
    const pending = new AbortController();
    const { signal } = pending;
    parent.addEventListener('close', () => pending.abort(), { once: true });
    if (message) {
        message.addEventListener('click', () => void perform(widget, message, () => widget.startDirect(member.id, signal)));
    }

    const addDetails = chat => renderContactDetails(widget, chat, body, signal, { member, back, initialTab, restore });
    if (conversation) addDetails(conversation);
    else if (message) void loadDirect();

    async function loadDirect() {
        const spinner = element('span', 'inner-threads-history-spinner');
        spinner.setAttribute('aria-hidden', 'true');
        const status = element('p', 'inner-threads-shared-status', spinner, t('loading'));
        status.setAttribute('role', 'status');
        body.append(status);
        try {
            const { conversation: direct } = await client.get('conversations/direct', { user_id: member.id }, signal);
            if (signal.aborted) return;
            status.remove();
            if (direct) addDetails(direct);
        } catch (error) {
            if (signal.aborted) return;
            if (error.status === 422) {
                message.hidden = true;
                status.textContent = t('contact_unavailable');
            } else {
                status.remove();
                widget.fail(error);
            }
        }
    }
}

function renderContactDetails(widget, conversation, body, signal, { member, back, initialTab, restore }) {
    const { t, client } = widget;
    const group = conversation.type === 'group';
    const tabs = ['links', 'documents'];
    let active = tabs.includes(initialTab) ? initialTab : tabs[0];
    let cursor = restore?.cursor;
    let busy = false;
    let failed = false;
    const results = restore?.results ?? { links: new Map(), documents: new Map() };
    const cards = new Map();
    const tabsId = 'inner-threads-shared-' + (++nextShare);
    const tablist = element('div', 'inner-threads-detail-tabs');
    tablist.setAttribute('role', 'tablist');
    tablist.setAttribute('aria-label', t('shared_items'));
    const rows = element('div', 'inner-threads-detail-list inner-threads-saved-list');
    const statusText = element('span');
    const spinner = element('span', 'inner-threads-history-spinner');
    spinner.setAttribute('aria-hidden', 'true');
    const status = element('p', 'inner-threads-shared-status', spinner, statusText);
    status.setAttribute('role', 'status');
    const content = element('div', '', rows, status);
    content.id = tabsId;
    content.setAttribute('role', 'tabpanel');
    content.tabIndex = 0;
    const returnTo = (updated = widget.selected, history = null) => {
        showContact(widget, updated?.id === conversation.id ? updated : conversation, { member, back, initialTab: active, restore: history });
    };
    body.append(...[
        group ? groupMembers(widget, conversation, returnTo) : null,
        contactControls(widget, conversation), tablist, content,
        group ? groupExit(widget, conversation, returnTo) : null,
    ].filter(Boolean));
    const buttons = tabs.map((name, index) => {
        const tab = button(t(name), 'inner-threads-detail-tab', () => select(name));
        tab.id = tabsId + '-' + name;
        tab.setAttribute('role', 'tab');
        tab.setAttribute('aria-controls', tabsId);
        tab.addEventListener('keydown', event => {
            const rtl = getComputedStyle(tablist).direction === 'rtl';
            const direction = event.key === 'ArrowLeft' ? (rtl ? 1 : -1) : event.key === 'ArrowRight' ? (rtl ? -1 : 1) : 0;
            const next = event.key === 'Home' ? tabs[0] : event.key === 'End' ? tabs.at(-1)
                : direction ? tabs[(index + direction + tabs.length) % tabs.length] : null;
            if (!next) return;
            event.preventDefault();
            select(next);
        });
        return tab;
    });
    tablist.append(...buttons);

    function paintState() {
        for (const [index, name] of tabs.entries()) {
            const tab = buttons[index];
            tab.setAttribute('aria-selected', String(name === active));
            tab.tabIndex = name === active ? 0 : -1;
        }
        content.setAttribute('aria-labelledby', tabsId + '-' + active);
        rows.hidden = !results[active].size;
        rows.setAttribute('aria-busy', String(busy));
        status.hidden = !busy && !failed && results[active].size > 0;
        spinner.hidden = !busy;
        statusText.textContent = t(busy ? 'loading' : failed ? 'shared_load_failed' : cursor === null ? 'no_' + active : 'scroll_older_shared');
    }

    function select(name) {
        if (active !== name) {
            active = name;
            rows.replaceChildren(...Array.from(results[active].values(), cardFor));
        }
        paintState();
        buttons[tabs.indexOf(active)].focus({ preventScroll: true });
        if (cursor === undefined) void load();
    }

    function cardFor(message) {
        if (!cards.has(message.id)) {
            cards.set(message.id, widget.renderSavedMessage(message, conversation, {
                preview(entry, file) {
                    const history = { cursor, results, scrollTop: body.scrollTop, messageId: entry.id, attachmentId: file.id };
                    showAttachment(widget, file, () => returnTo(widget.selected, history), entry.attachments);
                },
                update(entry) {
                    if (signal.aborted) return;
                    for (const items of Object.values(results)) {
                        if (items.has(entry.id)) items.set(entry.id, entry);
                    }
                    const current = cards.get(entry.id);
                    cards.delete(entry.id);
                    current?.replaceWith(cardFor(entry));
                },
            }));
        }
        return cards.get(message.id);
    }

    async function load() {
        if (cursor === null || busy || signal.aborted) return;
        const before = cursor;
        busy = true;
        failed = false;
        paintState();
        try {
            const history = await client.get('conversations/' + conversation.id + '/messages', { before, limit: 40 }, signal);
            if (signal.aborted) return;
            const added = [];
            for (const message of [...history.messages].reverse()) {
                const matches = {
                    links: messageLinks(message.text, client.base).length > 0,
                    documents: message.attachments.some(file => !file.audio_url && safeHttpUrl(file.download_url, client.base, true)),
                };
                for (const name of tabs) {
                    if (!matches[name] || results[name].has(message.id)) continue;
                    results[name].set(message.id, message);
                    if (name === active) added.push(cardFor(message));
                }
            }
            rows.append(...added);
            cursor = history.next_before === before ? null : history.next_before ?? null;
        } catch (error) {
            failed = true;
            if (!signal.aborted) widget.fail(error);
        } finally {
            busy = false;
            if (!signal.aborted) paintState();
        }
    }

    function nearEnd() {
        const end = content.getBoundingClientRect();
        const viewport = body.getBoundingClientRect();
        return end.top < viewport.bottom && end.bottom - viewport.bottom <= 96;
    }
    const events = { signal };
    if (restore) {
        rows.append(...Array.from(results[active].values(), cardFor));
        paintState();
        body.scrollTop = restore.scrollTop;
        cards.get(restore.messageId)?.querySelector('[data-attachment-id="' + CSS.escape(String(restore.attachmentId)) + '"]')
            ?.focus({ preventScroll: true });
    }
    let previousTop = body.scrollTop;
    body.addEventListener('scroll', () => {
        const top = body.scrollTop;
        if (top > previousTop && nearEnd()) void load();
        previousTop = top;
    }, events);
    body.addEventListener('scroll', () => {
        if (widget.flyout && body.contains(widget.flyout.anchor)) widget.closeFlyout();
    }, { ...events, capture: true });

    // Sparse history can leave the drawer too short to make a scroll event.
    const atBottom = () => body.scrollHeight - body.scrollTop - body.clientHeight < 2;
    let lastWheel = -Infinity;
    body.addEventListener('wheel', event => {
        if (event.deltaY <= 0 || event.target.closest('.inner-threads-group-member-list')) return;
        const newGesture = event.timeStamp - lastWheel > 180;
        lastWheel = event.timeStamp;
        if (newGesture && atBottom() && nearEnd()) void load();
    }, { ...events, passive: true });
    let touch;
    body.addEventListener('touchstart', event => {
        touch = event.touches.length === 1 && !event.target.closest('.inner-threads-group-member-list')
            ? { y: event.touches[0].clientY, cursor } : null;
    }, { ...events, passive: true });
    body.addEventListener('touchend', event => {
        if (touch && touch.cursor === cursor && touch.y - event.changedTouches[0]?.clientY > 28 && atBottom() && nearEnd()) void load();
        touch = null;
    }, { ...events, passive: true });
    content.addEventListener('keydown', event => {
        if (event.target !== content || !['ArrowDown', 'PageDown', 'End', ' '].includes(event.key) || !atBottom() || !nearEnd() || cursor === null) return;
        event.preventDefault();
        void load();
    }, events);
    if (cursor === undefined) void load();
}

export function showMessageInfo(widget, message) {
    const { t, client } = widget;
    const summary = element('div', 'inner-threads-info-preview',
        element('div', 'inner-threads-info-bubble', message.text ||
            message.attachments.map(file => file.audio_url ? t('voice_message') : file.name).join(', ') || t('attachment')),
        element('p', 'inner-threads-subtle', t('sent') + ' ' + dateTime(message.created_at, widget)));
    const list = element('div', 'inner-threads-info-receipts', element('p', 'inner-threads-detail-empty', t('loading')));
    const body = element('div', 'inner-threads-dialog-body inner-threads-message-info', summary, list);
    const parent = drawer(widget, t('message_info'), body);
    const pending = new AbortController();
    let sequence = 0;
    const load = async () => {
        const request = ++sequence;
        try {
            const details = await client.get('conversations/' + message.conversation_id + '/messages/' + message.id + '/receipts', {}, pending.signal);
            if (pending.signal.aborted || request !== sequence) return;
            list.replaceChildren(...[['read', 'read_by'], ['delivered', 'delivered_to']].map(([state, label]) =>
                element('section', 'inner-threads-receipt-card',
                    element('h4', '', receiptIcon(state), t(label)),
                    ...(details[state]?.length ? details[state].map(person => personRow(person, person.recorded_at
                        ? dateTime(person.recorded_at, widget) : t('receipt_time_unavailable')))
                        : [element('p', 'inner-threads-detail-empty', t('no_one_yet'))]))));
        } catch (error) {
            if (!pending.signal.aborted && request === sequence) {
                list.replaceChildren(element('p', 'inner-threads-detail-empty', t('receipt_details_unavailable')));
            }
        }
    };
    widget.refreshMessageInfo = load;
    parent.addEventListener('close', () => {
        pending.abort();
        if (widget.refreshMessageInfo === load) widget.refreshMessageInfo = null;
    }, { once: true });
    void load();
}

export function showStarred(widget, restore = null) {
    const { t } = widget;
    const list = element('div', 'inner-threads-detail-list inner-threads-saved-list');
    const status = element('p', 'inner-threads-detail-empty', t('loading'));
    status.setAttribute('role', 'status');
    const more = button(t('load_more_starred'), 'inner-threads-button inner-threads-more-shared');
    more.hidden = true;
    const body = element('div', 'inner-threads-dialog-body', list, status, more);
    const parent = drawer(widget, t('starred_messages'), body);
    const controller = new AbortController();
    const { signal } = controller;
    parent.addEventListener('close', () => controller.abort(), { once: true });
    body.addEventListener('scroll', () => {
        if (widget.flyout && body.contains(widget.flyout.anchor)) widget.closeFlyout();
    }, { capture: true, signal });

    let before = restore?.before ?? null;
    const entries = restore?.entries ?? new Map();
    const conversations = restore?.conversations ?? {};
    const statusFor = () => {
        more.hidden = !before;
        status.hidden = entries.size > 0;
        status.textContent = t('no_starred_messages');
    };
    function cardFor(message) {
        return widget.renderSavedMessage(message, conversations[message.conversation_id], {
            jump: id => void widget.openChat(message.conversation_id, id),
            preview(entry, file) {
                const history = { entries, conversations, before, scrollTop: body.scrollTop, messageId: entry.id, attachmentId: file.id };
                showAttachment(widget, file, () => showStarred(widget, history), entry.attachments);
            },
            update(entry) {
                if (signal.aborted) return;
                const card = list.querySelector('[data-message-id="' + CSS.escape(String(entry.id)) + '"]');
                if (entry.starred) {
                    entries.set(entry.id, entry);
                    card?.replaceWith(cardFor(entry));
                } else {
                    const focus = card?.contains(document.activeElement);
                    const next = card?.nextElementSibling ?? card?.previousElementSibling;
                    entries.delete(entry.id);
                    card?.remove();
                    if (focus) (next?.querySelector('.inner-threads-jump-time') ?? parent.querySelector('button'))?.focus({ preventScroll: true });
                }
                statusFor();
            },
        });
    }
    async function load() {
        more.disabled = true;
        try {
            const data = await widget.client.get('starred-messages', { before }, signal);
            if (signal.aborted || !body.isConnected) return;
            Object.assign(conversations, data.conversations);
            for (const { message } of data.messages) {
                entries.set(message.id, message);
                list.append(cardFor(message));
            }
            before = data.next_before;
            statusFor();
        } catch (error) {
            if (signal.aborted) return;
            status.hidden = true;
            more.textContent = t('retry');
            more.hidden = false;
            widget.fail(error);
        } finally {
            more.disabled = false;
        }
    }

    more.addEventListener('click', () => {
        more.textContent = t('load_more_starred');
        void load();
    }, { signal });
    if (restore) {
        list.append(...Array.from(entries.values(), cardFor));
        statusFor();
        body.scrollTop = restore.scrollTop;
        list.querySelector('[data-message-id="' + CSS.escape(String(restore.messageId)) + '"] [data-attachment-id="'
            + CSS.escape(String(restore.attachmentId)) + '"]')?.focus({ preventScroll: true });
    } else {
        void load();
    }
}
