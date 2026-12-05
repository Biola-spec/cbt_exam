(() => {
    if (window.AppNotifications) return;

    const iconByType = { success: '✓', error: '!', warning: '!', info: 'i' };
    const titleByType = { success: 'Saved', error: 'Something went wrong', warning: 'Please check', info: 'Notice' };
    let toastStack;

    function getToastStack() {
        if (!toastStack) {
            toastStack = document.createElement('div');
            toastStack.className = 'system-toast-stack';
            toastStack.setAttribute('aria-live', 'polite');
            toastStack.setAttribute('aria-relevant', 'additions');
            document.body.appendChild(toastStack);
        }
        return toastStack;
    }

    function removeToast(toast) {
        if (!toast || toast.classList.contains('system-toast--leaving')) return;
        toast.classList.add('system-toast--leaving');
        window.setTimeout(() => toast.remove(), 190);
    }

    function show(message, options = {}) {
        const type = ['success', 'error', 'warning', 'info'].includes(options.type) ? options.type : 'info';
        const toast = document.createElement('section');
        toast.className = `system-toast system-toast--${type}`;
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');

        const icon = document.createElement('span');
        icon.className = 'system-toast__icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = iconByType[type];

        const content = document.createElement('div');
        content.className = 'system-toast__content';
        const title = document.createElement('h2');
        title.className = 'system-toast__title';
        title.textContent = options.title || titleByType[type];
        const body = document.createElement('p');
        body.className = 'system-toast__message';
        body.textContent = message == null ? '' : String(message);
        content.append(title, body);

        const close = document.createElement('button');
        close.className = 'system-toast__close';
        close.type = 'button';
        close.setAttribute('aria-label', 'Dismiss notification');
        close.textContent = '×';
        close.addEventListener('click', () => removeToast(toast));
        toast.append(icon, content, close);
        getToastStack().appendChild(toast);

        const defaultDuration = type === 'error' ? 7500 : type === 'warning' ? 6500 : 5000;
        const duration = Number.isFinite(Number(options.duration)) ? Number(options.duration) : defaultDuration;
        if (duration > 0) window.setTimeout(() => removeToast(toast), duration);
        return toast;
    }

    function confirm(message, options = {}) {
        return new Promise(resolve => {
            const type = options.type || (/delete|remove|deactivate|recall|unpublish|submit/i.test(String(message)) ? 'danger' : 'warning');
            const backdrop = document.createElement('div');
            backdrop.className = 'system-dialog-backdrop';
            const dialog = document.createElement('section');
            dialog.className = `system-dialog system-dialog--${type}`;
            dialog.setAttribute('role', 'alertdialog');
            dialog.setAttribute('aria-modal', 'true');
            dialog.setAttribute('aria-labelledby', 'system-dialog-title');
            dialog.setAttribute('aria-describedby', 'system-dialog-message');
            dialog.tabIndex = -1;

            const icon = document.createElement('div');
            icon.className = 'system-dialog__icon';
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = type === 'danger' ? '!' : type === 'warning' ? '?' : 'i';
            const title = document.createElement('h2');
            title.className = 'system-dialog__title';
            title.id = 'system-dialog-title';
            title.textContent = options.title || (type === 'danger' ? 'Please confirm this action' : 'Are you sure?');
            const body = document.createElement('p');
            body.className = 'system-dialog__message';
            body.id = 'system-dialog-message';
            body.textContent = message == null ? '' : String(message);
            const actions = document.createElement('div');
            actions.className = 'system-dialog__actions';
            const cancel = document.createElement('button');
            cancel.className = 'system-dialog__button system-dialog__button--cancel';
            cancel.type = 'button';
            cancel.textContent = options.cancelText || 'Cancel';
            const accept = document.createElement('button');
            accept.className = 'system-dialog__button system-dialog__button--confirm';
            accept.type = 'button';
            accept.textContent = options.confirmText || (type === 'danger' ? 'Continue' : 'Yes, continue');
            actions.append(cancel, accept);
            dialog.append(icon, title, body, actions);
            backdrop.appendChild(dialog);
            document.body.appendChild(backdrop);

            const previousFocus = document.activeElement;
            let settled = false;
            const finish = accepted => {
                if (settled) return;
                settled = true;
                document.removeEventListener('keydown', onKeydown, true);
                backdrop.remove();
                if (previousFocus && typeof previousFocus.focus === 'function') previousFocus.focus();
                resolve(accepted);
            };
            const onKeydown = event => {
                if (event.key === 'Escape') {
                    event.preventDefault();
                    finish(false);
                } else if (event.key === 'Tab') {
                    event.preventDefault();
                    (document.activeElement === cancel ? accept : cancel).focus();
                }
            };
            cancel.addEventListener('click', () => finish(false));
            accept.addEventListener('click', () => finish(true));
            backdrop.addEventListener('click', event => {
                if (event.target === backdrop) finish(false);
            });
            document.addEventListener('keydown', onKeydown, true);
            accept.focus();
        });
    }

    window.AppNotifications = { show, confirm };

    const nativeAlert = window.alert.bind(window);
    window.alert = message => {
        if (!document.body) return nativeAlert(message);
        const text = message == null ? '' : String(message);
        const type = /error|failed|invalid|could not|unable|undefined/i.test(text)
            ? 'error'
            : /select|choose|must|required|at least|check|pass mark/i.test(text)
                ? 'warning'
                : /success|saved|updated|created|activated|removed|completed/i.test(text)
                    ? 'success'
                    : 'info';
        const title = type === 'error'
            ? 'Action needs attention'
            : type === 'warning'
                ? 'Please check'
                : type === 'success'
                    ? 'Done'
                    : 'Notice';
        show(text, { type, title });
    };

    document.addEventListener('submit', event => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.dataset.notificationConfirmed === 'true') {
            delete form.dataset.notificationConfirmed;
            return;
        }

        const submitter = event.submitter;
        const focusedSubmitter = document.activeElement instanceof HTMLElement
            ? document.activeElement.getAttribute('data-confirm')
            : null;
        const message = submitter?.getAttribute('data-confirm') || focusedSubmitter || form.getAttribute('data-confirm');
        if (!message) return;

        event.preventDefault();
        event.stopImmediatePropagation();
        const dangerous = /delete|remove|deactivate|recall|unpublish/i.test(message);
        confirm(message, {
            type: dangerous ? 'danger' : 'warning',
            title: dangerous ? 'Confirm this change' : 'Please confirm',
            confirmText: dangerous ? 'Yes, continue' : 'Continue',
        }).then(accepted => {
            if (!accepted) return;
            form.dataset.notificationConfirmed = 'true';
            if (submitter && submitter.form === form) form.requestSubmit(submitter);
            else form.requestSubmit();
        });
    }, true);

    document.addEventListener('click', event => {
        const link = event.target.closest('a[data-confirm]');
        if (!link || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        event.stopImmediatePropagation();
        confirm(link.getAttribute('data-confirm'), { type: 'danger', title: 'Confirm this change' }).then(accepted => {
            if (accepted) window.location.assign(link.href);
        });
    }, true);
})();
