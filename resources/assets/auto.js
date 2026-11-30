import { mountMessages } from './widget.js';

for (const element of document.querySelectorAll('[data-unknown017-messages]')) {
    try {
        mountMessages(element);
    } catch (error) {
        console.error('Could not mount Unknown017 Messages.', error);
    }
}
