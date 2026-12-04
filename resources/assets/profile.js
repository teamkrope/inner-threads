import { avatar, button, element } from './dom.js';
import { drawer, isDrawerContent } from './dialogs.js';

async function resizePhoto(file, byteLimit) {
    const image = await createImageBitmap(file);
    try {
        const canvas = document.createElement('canvas');
        const context = canvas.getContext('2d');
        const crop = Math.min(image.width, image.height);

        for (const size of [256, 192, 128]) {
            canvas.width = canvas.height = size;
            context.fillStyle = '#fff';
            context.fillRect(0, 0, size, size);
            context.drawImage(image, (image.width - crop) / 2, (image.height - crop) / 2, crop, crop, 0, 0, size, size);
            const photo = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', .8));
            if (photo && photo.size <= byteLimit) return photo;
        }
        throw new Error('Could not resize profile photo.');
    } finally {
        image.close();
    }
}

export function showProfile(widget) {
    const { t } = widget;
    const person = element('div', 'inner-threads-profile-photo');
    const name = element('strong', '', widget.config.user.name);
    const input = element('input');
    input.type = 'file';
    input.accept = 'image/jpeg,image/png,image/webp';
    input.hidden = true;
    const choose = button(t('change_profile_photo'), 'inner-threads-button', () => input.click());
    const remove = button(t('remove_profile_photo'), 'inner-threads-button', () => void save(() => widget.removeProfilePhoto()));
    const hero = element('div', 'inner-threads-profile-identity', person, name,
        element('div', 'inner-threads-profile-photo-actions', choose, remove), input);

    const label = element('strong', '', t('mute_all_notifications'));
    const mute = button('', 'inner-threads-profile-switch', () => void save(() => widget.setMuteAll(!widget.config.profile.notifications_muted)));
    mute.setAttribute('role', 'switch');
    mute.setAttribute('aria-label', t('mute_all_notifications'));
    mute.append(element('span'));
    const enable = button(t('enable_browser_notifications'), 'inner-threads-button',
        () => void widget.enableNotifications(enable, mute));
    const notifications = element('section', 'inner-threads-profile-section',
        element('div', 'inner-threads-profile-notifications', label, mute), enable);

    const themeButtons = ['light', 'dark'].map(mode => {
        const control = button(t('theme_' + mode), 'inner-threads-detail-tab',
            () => void save(() => widget.updateProfile({ theme: mode })));
        return [mode, control];
    });
    const themes = element('div', 'inner-threads-detail-tabs inner-threads-profile-themes',
        ...themeButtons.map(([, control]) => control));
    themes.setAttribute('role', 'group');
    themes.setAttribute('aria-label', t('theme'));
    const appearance = element('section', 'inner-threads-profile-section', element('h4', '', t('theme')), themes);
    const body = element('div', 'inner-threads-dialog-body inner-threads-profile', hero, notifications, appearance);
    const parent = drawer(widget, t('your_profile'), body);
    const controls = [choose, remove, mute, ...themeButtons.map(([, control]) => control)];
    let saving = false;

    function drawNotifications() {
        const muted = widget.config.profile.notifications_muted;
        mute.setAttribute('aria-checked', String(muted));
        const permission = widget.notificationPermission;
        enable.hidden = muted || !permission || permission === 'denied' || widget.notificationsEnabled;
        enable.disabled = saving;
    }

    function draw() {
        const { user, profile } = widget.config;
        person.replaceChildren(avatar(user.name, user.avatar_url));
        remove.hidden = !profile.has_photo && !widget.localProfilePhoto;
        drawNotifications();
        const theme = widget.root.dataset.theme;
        const visible = theme === 'auto' ? (matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light') : theme;
        for (const [mode, control] of themeButtons) {
            control.setAttribute('aria-pressed', String(mode === visible));
        }
    }

    async function save(callback) {
        if (saving) return;
        const focus = document.activeElement;
        saving = true;
        widget.status('');
        body.setAttribute('aria-busy', 'true');
        for (const control of [...controls, enable]) control.disabled = true;
        try {
            await callback();
            if (isDrawerContent(widget, body)) draw();
        } catch (error) {
            if (isDrawerContent(widget, body)) widget.fail(error);
        } finally {
            saving = false;
            body.removeAttribute('aria-busy');
            for (const control of [...controls, enable]) control.disabled = false;
            if (document.activeElement === document.body && isDrawerContent(widget, body)) {
                (controls.includes(focus) && !focus.hidden ? focus : choose).focus({ preventScroll: true });
            }
        }
    }

    input.addEventListener('change', () => {
        const [file] = input.files;
        input.value = '';
        if (!file) return;
        void save(async () => {
            let photo;
            try {
                photo = await resizePhoto(file, widget.config.limits.profile_photo_bytes);
            } catch {
                if (isDrawerContent(widget, body)) widget.status(t('profile_photo_invalid'), true);
                return;
            }
            await widget.saveProfilePhoto(photo);
        });
    });
    widget.root.addEventListener('inner-threads:notification-state', drawNotifications);
    parent.addEventListener('close', () => widget.root.removeEventListener('inner-threads:notification-state', drawNotifications), { once: true });
    draw();
}
