import { avatar, button, element, groupNameField, icon, iconButton, input } from './dom.js';

let nextDialog = 0;
const pathFor = id => 'conversations/' + id;
export const isDrawerContent = (widget, node) => widget.refs.drawer.hasAttribute('data-open') && widget.refs.drawer.contains(node);

export function drawer(widget, title, body, back = null) {
    const parent = widget.refs.drawer;
    const id = 'inner-threads-drawer-' + (++nextDialog);
    const heading = element('h3', '', title);
    heading.id = id;
    const goBack = iconButton(widget.t('close') + ' ' + title.toLowerCase(), 'back', () => {
        if (back) back();
        else widget.closeDrawer();
    });
    widget.openDrawer();
    parent.setAttribute('aria-labelledby', id);
    parent.replaceChildren(element('header', 'inner-threads-dialog-head', goBack, heading), body);
    goBack.focus({ preventScroll: true });
    return parent;
}

export async function perform(widget, control, callback) {
    if (control.disabled) return;
    const wasFocused = document.activeElement === control;
    control.disabled = true;
    widget.status('');
    try {
        await callback();
    } catch (error) {
        if (isDrawerContent(widget, control)) widget.fail(error);
    } finally {
        control.disabled = false;
        if (wasFocused && document.activeElement === document.body && isDrawerContent(widget, control)) {
            control.focus({ preventScroll: true });
        }
    }
}

export function confirmAction(widget, prompt, label, callback, back = null) {
    const cancel = button(widget.t('cancel'), 'inner-threads-button', () => back ? back() : widget.closeDrawer());
    const confirm = button(widget.t(label), 'inner-threads-button inner-threads-danger');
    const body = element('div', 'inner-threads-dialog-body', element('p', 'inner-threads-confirm-text', widget.t(prompt)),
        element('div', 'inner-threads-dialog-actions', cancel, confirm));
    drawer(widget, widget.t(label), body, back);
    confirm.addEventListener('click', () => void perform(widget, confirm, async () => {
        await callback();
        if (isDrawerContent(widget, body)) {
            if (back) back();
            else widget.closeDrawer();
        }
    }));
    cancel.focus();
}

function watchPeople(widget, parent, search, onResult, { includeGroups = false, onInput } = {}) {
    let timer;
    let pending;
    const find = async () => {
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        let results;
        try {
            results = await widget.client.get('people', {
                q: search.value.trim(),
                ...(includeGroups ? { include_groups: 1 } : {}),
            }, controller.signal);
        } catch (error) {
            if (!controller.signal.aborted && isDrawerContent(widget, search)) widget.fail(error);
        }
        if (!controller.signal.aborted && isDrawerContent(widget, search)) onResult(results);
    };
    parent.addEventListener('close', () => {
        clearTimeout(timer);
        pending?.abort();
    }, { once: true });
    search.addEventListener('input', () => {
        onInput?.();
        clearTimeout(timer);
        pending?.abort();
        timer = setTimeout(() => void find(), 160);
    });
    void find();
}

export function showConversationPicker(widget) {
    const { t } = widget;
    const includeGroups = widget.config.features.groups;
    const search = input(t(includeGroups ? 'find_people_or_groups' : 'find_people'));
    search.maxLength = 100;
    const list = element('div', 'inner-threads-people',
        element('p', 'inner-threads-subtle', t('loading')));
    const body = element('div', 'inner-threads-dialog-body inner-threads-conversation-picker',
        element('div', 'inner-threads-search-field', icon('search'), search), list);
    const parent = drawer(widget, t('new'), body);

    const choice = (key, name, photo, group, action) => {
        const row = button('', 'inner-threads-person', () => void perform(widget, row, action));
        row.dataset.pickerKey = key;
        row.append(avatar(name, photo, { small: true, group }), element('span', 'inner-threads-picker-name', name));
        return row;
    };
    watchPeople(widget, parent, search, (data = {}) => {
        const people = data.people?.filter(person => person.id !== widget.config.user.id) ?? [];
        const self = widget.selfPerson(search.value);
        if (self) people.unshift(self);
        const groups = data.groups ?? [];
        const active = document.activeElement;
        const key = list.contains(active) ? active.dataset.pickerKey : null;
        const groupRows = groups.map(group => choice('group:' + group.id, group.title, null, true, () => {
            widget.resetSearch();
            return widget.openChat(group.id);
        }));
        const personRows = people.map(person => choice('person:' + person.id, person.name, person.avatar_url, false,
            () => widget.startDirect(person.id)));
        const sections = [];
        if (groupRows.length) sections.push(element('h4', 'inner-threads-search-label', t('groups')), ...groupRows);
        if (personRows.length) {
            if (groupRows.length) sections.push(element('h4', 'inner-threads-search-label', t('people')));
            sections.push(...personRows);
        }
        list.replaceChildren(...(sections.length ? sections : [element('p', 'inner-threads-subtle', t('no_results'))]));
        if (key) (sections.find(row => row.dataset.pickerKey === key) ?? search).focus({ preventScroll: true });
    }, { includeGroups });
    search.focus({ preventScroll: true });
}

export function showMemberPicker(widget, conversation = null, { onReturn = null } = {}) {
    const { t } = widget;
    const adding = Boolean(conversation);
    const selected = new Map();
    const already = new Set(conversation?.members.map(member => member.id) ?? []);
    const search = input(t('search_members'));
    search.maxLength = 100;
    const { name, field, counter, isValid } = groupNameField(t('group_name'), widget.config.limits.group_name);
    const groupName = element('div', 'inner-threads-picker-group-name', field, counter);
    const list = element('div', 'inner-threads-people');
    list.id = 'inner-threads-picker-people-' + (nextDialog + 1);
    const count = element('span', 'inner-threads-picker-count');
    count.setAttribute('role', 'status');
    const members = element('div', 'inner-threads-section-head inner-threads-picker-members', element('h4', '', t('members')), count);
    const chips = element('div', 'inner-threads-picker-chips');
    const more = button('', 'inner-threads-choice inner-threads-picker-more');
    more.setAttribute('aria-controls', list.id);
    const chosen = element('div', 'inner-threads-picker-chosen', chips, more);
    const controls = element('div', 'inner-threads-picker-controls', groupName, members,
        element('div', 'inner-threads-search-field', icon('search'), search), chosen);
    const submit = button(t(adding ? 'add_members' : 'create_group'), 'inner-threads-button inner-threads-primary');
    submit.disabled = true;
    const body = element('div', 'inner-threads-dialog-body inner-threads-picker', controls, list,
        element('div', 'inner-threads-dialog-actions', submit));
    const back = adding && onReturn ? () => onReturn() : null;
    const parent = drawer(widget, t(adding ? 'add_members' : 'new_group'), body, back);

    let results = [];
    let loading = true;
    let showingSelected = false;
    groupName.hidden = adding;

    const paint = () => {
        const active = document.activeElement;
        const activeList = chips.contains(active) ? chips : list.contains(active) ? list : null;
        const activeIndex = activeList ? Array.from(activeList.children).indexOf(active) : -1;
        const people = [...selected.values()];
        if (!people.length) showingSelected = false;
        const visiblePeople = showingSelected ? people : results.filter(person => !already.has(person.id)
            && person.id !== widget.config.user.id);
        const personRows = visiblePeople.map(person => {
            const isSelected = selected.has(person.id);
            const row = button('', 'inner-threads-person', () => {
                if (isSelected) selected.delete(person.id);
                else if (selected.size + (adding ? already.size : 1) < widget.config.limits.groups) selected.set(person.id, person);
                paint();
            });
            row.dataset.personId = person.id;
            row.setAttribute('aria-pressed', String(isSelected));
            row.append(avatar(person.name, person.avatar_url, { small: true }), element('span', 'inner-threads-picker-name', person.name));
            if (isSelected) {
                row.append(element('span', 'inner-threads-checkmark', icon('check')));
            }
            return row;
        });

        list.replaceChildren(...(personRows.length ? personRows : [element('p', 'inner-threads-subtle', t(loading ? 'loading' : 'no_people'))]));
        const nextCount = t('selected_count').replace(':count', people.length);
        if (count.textContent !== nextCount) count.textContent = nextCount;
        const chipLimit = 2;
        chips.replaceChildren(...people.slice(0, chipLimit).map(person => {
            const remove = button('', 'inner-threads-choice', () => {
                selected.delete(person.id);
                paint();
            });
            remove.dataset.personId = person.id;
            remove.setAttribute('aria-label', t('remove') + ' ' + person.name);
            remove.title = person.name;
            remove.append(element('span', '', person.name), icon('close'));
            return remove;
        }));
        more.hidden = !showingSelected && people.length <= chipLimit;
        more.textContent = showingSelected ? t('done') : '+' + (people.length - chipLimit);
        more.setAttribute('aria-label', showingSelected ? t('done') : t('show_selected_members').replace(':count', people.length));
        more.setAttribute('aria-expanded', String(showingSelected));
        chosen.hidden = !people.length;
        submit.disabled = !selected.size || (!adding && !isValid());

        if (activeList) {
            const buttons = Array.from(activeList.querySelectorAll('button'));
            const target = buttons.find(node => node.dataset.personId === active.dataset.personId)
                ?? buttons[Math.min(activeIndex, buttons.length - 1)];
            (target ?? search).focus({ preventScroll: true });
        } else if (active === more && more.hidden) search.focus({ preventScroll: true });
    };

    more.addEventListener('click', () => {
        showingSelected = !showingSelected;
        list.scrollTop = 0;
        paint();
    });
    name.addEventListener('input', () => {
        submit.disabled = !selected.size || !isValid();
    });
    name.addEventListener('keydown', event => {
        if (event.isComposing || event.key !== 'Enter') return;
        event.preventDefault();
        if (!submit.disabled) submit.click();
    });
    submit.addEventListener('click', () => void perform(widget, submit, async () => {
        const ids = [...selected.keys()];
        const response = adding
            ? await widget.client.write('POST', pathFor(conversation.id) + '/members', { user_ids: ids })
            : await widget.client.write('POST', 'conversations/group', { title: name.value.trim(), user_ids: ids });

        if (adding) {
            if (widget.selected?.id === conversation.id) widget.applyConversation(response.conversation);
            if (isDrawerContent(widget, body)) {
                if (onReturn) onReturn(response.conversation);
                else widget.closeDrawer();
            }
        } else {
            if (!isDrawerContent(widget, body)) return;
            widget.resetSearch();
            await widget.openChat(response.conversation.id);
        }
        await widget.loadInbox();
    }));

    paint();
    (adding ? search : name).focus({ preventScroll: true });
    watchPeople(widget, parent, search, data => {
        if (data) results = data.people;
        loading = false;
        paint();
    }, {
        onInput: () => {
            if (!showingSelected) return;
            showingSelected = false;
            paint();
        },
    });
}
