import { avatar, button, element, iconButton, input } from './dom.js';

let nextDialog = 0;
const pathFor = id => 'conversations/' + id;

function dialog(widget, title, body) {
    const parent = widget.refs.dialog;
    const id = 'inner-threads-dialog-' + (++nextDialog);
    const heading = element('h3', '', title);
    heading.id = id;
    const close = iconButton(widget.t('close'), '×', () => parent.close());
    const status = element('p', 'inner-threads-dialog-status');
    status.hidden = true;
    status.setAttribute('role', 'status');
    widget.dialogStatus = status;

    parent.setAttribute('aria-labelledby', id);
    parent.replaceChildren(element('header', 'inner-threads-dialog-head', heading, close), body, status);
    if (!parent.open) parent.showModal();

    return parent;
}

async function perform(widget, control, callback) {
    if (control.disabled) return;
    control.disabled = true;
    if (widget.dialogStatus) widget.dialogStatus.hidden = true;
    try {
        await callback();
    } catch (error) {
        widget.fail(error);
    } finally {
        control.disabled = false;
    }
}

export function confirmAction(widget, prompt, label, callback) {
    const cancel = button(widget.t('cancel'), 'inner-threads-button', () => widget.refs.dialog.close());
    const confirm = button(widget.t(label), 'inner-threads-button inner-threads-danger');
    const body = element('div', 'inner-threads-dialog-body', element('p', 'inner-threads-confirm-text', widget.t(prompt)),
        element('div', 'inner-threads-dialog-actions', cancel, confirm));
    const parent = dialog(widget, widget.t(label), body);
    confirm.addEventListener('click', () => void perform(widget, confirm, async () => {
        await callback();
        parent.close();
    }));
    cancel.focus();
}

export function showPicker(widget, conversation = null) {
    const { t } = widget;
    const adding = Boolean(conversation);
    let group = adding;
    const selected = new Map();
    const already = new Set(conversation?.members.map(member => member.id) ?? []);
    const search = input(t('find_people'));
    search.maxLength = 100;
    const name = input(t('group_name'), 'text');
    name.maxLength = 100;
    name.hidden = true;
    const list = element('div', 'inner-threads-people');
    const chosen = element('div', 'inner-threads-picker-chips');
    const toggle = button(t('create_group'), 'inner-threads-button');
    toggle.hidden = adding || !widget.config.features.groups;
    const submit = button(t(adding ? 'add_members' : 'create_group'), 'inner-threads-button inner-threads-primary');
    submit.hidden = !group;
    submit.disabled = true;
    const body = element('div', 'inner-threads-dialog-body', search, name, chosen, list,
        element('div', 'inner-threads-dialog-actions', toggle, submit));
    const parent = dialog(widget, t(adding ? 'add_members' : 'new'), body);

    let results = [];
    let loading = true;
    let timer;
    let pending;
    parent.addEventListener('close', () => {
        clearTimeout(timer);
        pending?.abort();
    }, { once: true });

    const paint = () => {
        const personRows = results.filter(person => !already.has(person.id)).map(person => {
            const isSelected = selected.has(person.id);
            const row = button('', 'inner-threads-person', () => {
                if (!group) {
                    void perform(widget, row, () => widget.startDirect(person.id));
                    return;
                }
                if (isSelected) selected.delete(person.id);
                else if (selected.size + (adding ? already.size : 1) < widget.config.limits.groups) selected.set(person.id, person);
                paint();
                const selectedRow = Array.from(list.querySelectorAll('button')).find(node => node.dataset.personId === person.id);
                selectedRow?.focus();
            });
            row.dataset.personId = person.id;
            if (group) row.setAttribute('aria-pressed', String(isSelected));
            row.append(avatar(person.name, person.avatar_url, { small: true }), element('span', '', person.name));
            if (isSelected) {
                const checkmark = element('span', 'inner-threads-checkmark', '✓');
                checkmark.setAttribute('aria-hidden', 'true');
                row.append(checkmark);
            }
            return row;
        });

        list.replaceChildren(...(personRows.length ? personRows : [element('p', 'inner-threads-subtle', t(loading ? 'loading' : 'no_people'))]));
        chosen.replaceChildren(...[...selected.values()].map(person =>
            button(person.name + ' ×', 'inner-threads-choice', () => {
                selected.delete(person.id);
                paint();
            })));
        toggle.textContent = t(group ? 'direct' : 'create_group');
        name.hidden = !group || adding;
        submit.hidden = !group;
        submit.disabled = !selected.size || (!adding && !name.value.trim());
    };

    const find = async () => {
        const controller = new AbortController();
        pending?.abort();
        pending = controller;
        loading = true;
        try {
            const data = await widget.client.get('people', { q: search.value.trim() }, controller.signal);
            if (controller.signal.aborted || !list.isConnected) return;
            results = data.people;
        } catch (error) {
            if (!controller.signal.aborted) widget.fail(error);
        } finally {
            if (!controller.signal.aborted && list.isConnected) {
                loading = false;
                paint();
            }
        }
    };

    search.addEventListener('input', () => {
        clearTimeout(timer);
        pending?.abort();
        timer = setTimeout(() => void find(), 160);
    });
    toggle.addEventListener('click', () => {
        group = !group;
        selected.clear();
        paint();
        (group ? name : search).focus();
    });
    name.addEventListener('input', () => {
        submit.disabled = !selected.size || !name.value.trim();
    });
    submit.addEventListener('click', () => void perform(widget, submit, async () => {
        const ids = [...selected.keys()];
        const response = adding
            ? await widget.client.write('POST', pathFor(conversation.id) + '/members', { user_ids: ids })
            : await widget.client.write('POST', 'conversations/group', { title: name.value.trim(), user_ids: ids });

        parent.close();
        widget.resetSearch();
        if (adding) widget.applyConversation(response.conversation);
        else await widget.openChat(response.conversation.id);
        await widget.loadInbox();
    }));

    paint();
    search.focus();
    void find();
}

export function showSettings(widget, chat) {
    const { t } = widget;
    const path = pathFor(chat.id);
    const body = element('div', 'inner-threads-dialog-body');
    const parent = dialog(widget, t('settings'), body);
    const refresh = async () => {
        const { conversation } = await widget.client.get(path);
        widget.applyConversation(conversation);
        if (parent.open) showSettings(widget, conversation);
        await widget.loadInbox();
    };

    const mute = button(t(chat.muted ? 'unmute' : 'mute'));
    mute.addEventListener('click', () => void perform(widget, mute, async () => {
        await widget.client.write('PUT', path + '/preferences', { muted: !chat.muted });
        await refresh();
    }));
    body.append(mute);

    if (chat.type !== 'group') return;
    if (chat.can_manage) {
        const name = input(t('group_name'), 'text');
        name.maxLength = 100;
        name.value = chat.title;
        const rename = button(t('save'), 'inner-threads-button inner-threads-primary');
        rename.addEventListener('click', () => void perform(widget, rename, async () => {
            const { conversation } = await widget.client.write('PATCH', path, { title: name.value.trim() });
            widget.applyConversation(conversation);
            await refresh();
        }));
        body.append(element('div', 'inner-threads-settings-line', name, rename));
    }

    const add = chat.can_manage ? button(t('add_members'), 'inner-threads-button', () => showPicker(widget, chat)) : null;
    body.append(element('div', 'inner-threads-section-head', element('h4', '', t('members')), add));
    const list = element('div', 'inner-threads-settings-members');
    for (const member of chat.members) {
        const row = element('div', 'inner-threads-member',
            avatar(member.name, member.avatar_url, { small: true }),
            element('div', 'inner-threads-member-info', element('strong', '', member.name), element('span', 'inner-threads-subtle', t(member.role))),
        );
        if (chat.can_manage && !member.is_me && member.role !== 'owner') {
            const actions = element('details', 'inner-threads-member-options');
            const summary = element('summary', 'inner-threads-icon-button', '⋯');
            summary.setAttribute('aria-label', t('settings') + ' ' + member.name);
            const menu = element('div', 'inner-threads-action-items');
            if (chat.role === 'owner') {
                const promote = button(t(member.role === 'admin' ? 'demote' : 'promote'), 'inner-threads-action');
                promote.addEventListener('click', () => void perform(widget, promote, async () => {
                    await widget.client.write('PATCH', path + '/members', {
                        user_id: member.id, role: member.role === 'admin' ? 'member' : 'admin',
                    });
                    await refresh();
                }));
                menu.append(promote, button(t('transfer'), 'inner-threads-action', () =>
                    confirmAction(widget, 'transfer_check', 'transfer', async () => {
                        const response = await widget.client.write('PATCH', path + '/members', { user_id: member.id, role: 'owner' });
                        widget.applyConversation(response.conversation);
                        await widget.loadInbox();
                    })));
            }

            if (chat.role === 'owner' || member.role !== 'admin') {
                menu.append(button(t('remove'), 'inner-threads-action', () => confirmAction(widget, 'remove_check', 'remove', async () => {
                    await widget.client.write('DELETE', path + '/members', { user_id: member.id });
                    const result = await widget.client.get(path);
                    widget.applyConversation(result.conversation);
                    await widget.loadInbox();
                })));
            }

            if (menu.childElementCount) {
                actions.append(summary, menu);
                row.append(actions);
            }
        }
        list.append(row);
    }
    body.append(list);

    const removeChat = async (suffix = '') => {
        await widget.client.write('DELETE', path + suffix);
        widget.extra.delete(chat.id);
        widget.clearSelection();
        await widget.loadInbox();
    };
    if (chat.role === 'owner' && chat.can_manage) {
        body.append(button(t('archive'), 'inner-threads-button inner-threads-danger',
            () => confirmAction(widget, 'archive_check', 'archive', () => removeChat())));
    } else if (widget.config.features.groups && widget.config.groups.allow_member_leave) {
        body.append(button(t('leave'), 'inner-threads-button',
            () => confirmAction(widget, 'leave_check', 'leave', () => removeChat('/members'))));
    }
}

export function showMentions(widget, conversation) {
    const { t } = widget;
    const selected = new Set(widget.mentions);
    const list = element('div', 'inner-threads-people');
    const options = [];
    const all = element('input', '');
    all.type = 'checkbox';
    all.checked = Boolean(widget.mentionAll);
    list.append(element('label', 'inner-threads-mention-option', all, t('mention_all')));

    for (const member of conversation.members.filter(member => !member.is_me)) {
        const choice = element('input', '');
        choice.type = 'checkbox';
        choice.checked = selected.has(member.id);
        choice.disabled = all.checked;
        choice.addEventListener('change', () => choice.checked ? selected.add(member.id) : selected.delete(member.id));
        options.push(choice);
        list.append(element('label', 'inner-threads-mention-option', choice, member.name));
    }
    all.addEventListener('change', () => {
        options.forEach(choice => { choice.disabled = all.checked; });
    });

    const done = button(t('done'), 'inner-threads-button inner-threads-primary', () => {
        widget.mentionAll = all.checked;
        widget.mentions = all.checked ? new Set() : selected;
        widget.updateDraft();
        widget.refs.dialog.close();
        widget.refs.draft.focus();
    });
    dialog(widget, t('select_mention'), element('div', 'inner-threads-dialog-body', list,
        element('div', 'inner-threads-dialog-actions', done)));
}
