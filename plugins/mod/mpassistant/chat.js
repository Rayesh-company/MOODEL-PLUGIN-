// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

// Enhance the existing Moodle form. The server still owns access, history and citations.
(() => {
    const init = () => {
        const chat = document.querySelector('.mp-dialogue');
        if (!chat) {
            return;
        }
        const bind = () => {
            const form = chat.querySelector('.mp-compose');
            const send = form?.querySelector('[type=submit]');
            if (!send) {
                return;
            }
            const input = form.querySelector('textarea');
            const progress = form.querySelector('.mp-progress');
            const pendingLabel = progress.textContent;
            const starters = chat.querySelector('.mp-starters');
            const update = () => {
                form.querySelector('.mp-count').textContent = input.value.length + ' / ' + input.maxLength;
                send.disabled = !input.value.trim();
                if (starters) {
                    starters.hidden = Boolean(input.value.trim());
                }
            };
            input.addEventListener('input', update);
            update();
            starters?.addEventListener('click', event => {
                const option = event.target.closest('[data-prompt]');
                if (option && !input.value.trim()) {
                    input.value = option.dataset.prompt.slice(0, input.maxLength);
                    update();
                    input.focus();
                }
            });
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (send.disabled || input.readOnly) {
                    return;
                }
                const data = new FormData(form);
                const status = progress;
                send.disabled = true;
                input.readOnly = true;
                status.textContent = pendingLabel;
                status.classList.remove('text-danger');
                status.hidden = false;
                form.setAttribute('aria-busy', 'true');
                const pending = document.createElement('div');
                pending.className = 'mp-question mp-pending';
                pending.dir = 'auto';
                pending.textContent = input.value;
                form.before(pending);
                try {
                    const response = await fetch(form.action, {method: 'POST', body: data});
                    const url = new URL(response.url);
                    if (!response.ok || url.origin !== location.origin || url.pathname !== location.pathname) {
                        throw new Error();
                    }
                    const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
                    const next = doc.querySelector('.mp-dialogue');
                    if (!next) {
                        throw new Error();
                    }
                    const visible = form.getBoundingClientRect().bottom > 0;
                    if (response.redirected) {
                        history.replaceState(history.state, '', url.href);
                    }
                    chat.replaceChildren(...next.childNodes);
                    bind();
                    const target = response.redirected
                        ? chat.querySelector('#latest')?.closest('.mp-turn')
                        : chat.querySelector('.alert-warning');
                    if (visible && target) {
                        target.tabIndex = -1;
                        target.focus({preventScroll: true});
                        target.scrollIntoView({block: 'start'});
                    }
                } catch {
                    pending.remove();
                    form.removeAttribute('aria-busy');
                    status.textContent = form.dataset.error;
                    status.classList.add('text-danger');
                    input.readOnly = false;
                    update();
                }
            });
        };
        bind();
    };
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init, {once: true});
    } else {
        init();
    }
})();
