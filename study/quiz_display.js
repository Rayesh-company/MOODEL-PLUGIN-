import {quizWording} from './quiz_wording.js';

// Keep native question versions, response controls and math markup intact.
for (const block of document.querySelectorAll('#region-main .que .qtext, #region-main .que .generalfeedback')) {
    const walker = document.createTreeWalker(block, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
        const node = walker.currentNode;
        if (!node.data.trim() || node.parentElement.closest('script, style, .nolink, mjx-container')) continue;
        const original = node.data.trim();
        const clean = quizWording(original);
        if (clean !== original) node.data = node.data.replace(original, () => clean);
    }
}
