import { mountInnerThreads } from './widget.js';

for (const element of document.querySelectorAll('[data-inner-threads]')) {
    try {
        mountInnerThreads(element);
    } catch (error) {
        console.error('Could not mount Inner Threads.', error);
    }
}
