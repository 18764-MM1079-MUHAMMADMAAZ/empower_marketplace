// Replaces the browser's confirm() box for every wire:confirm (Livewire) with a styled dialog.
// Livewire asks with window.confirm() inside the click/submit handler, which can't wait for a
// modal, so: stop the event, ask here, and on OK repeat it once with confirm() answering "yes".

let dialog = null;

function build() {
    const root = document.createElement('div');
    root.hidden = true;
    root.className = 'fixed inset-0 z-[1000] flex items-center justify-center bg-navy-dark/50 p-4';
    root.innerHTML = `
        <div role="alertdialog" aria-modal="true" aria-labelledby="confirm-title" aria-describedby="confirm-message"
            class="w-full max-w-md rounded-2xl bg-white p-6 shadow-[0_24px_60px_rgba(10,32,55,0.28)]">
            <h2 id="confirm-title" class="text-base font-bold text-navy">Please confirm</h2>
            <p id="confirm-message" class="mt-2 text-sm text-empower-muted"></p>
            <div class="mt-5 flex justify-end gap-2">
                <button type="button" data-confirm-cancel class="inline-flex h-10 items-center rounded-lg border border-empower-border bg-white px-4 text-sm font-semibold text-navy hover:bg-page">Cancel</button>
                <button type="button" data-confirm-ok class="inline-flex h-10 items-center rounded-lg bg-navy px-4 text-sm font-semibold text-white hover:opacity-90">Confirm</button>
            </div>
        </div>`;
    document.body.appendChild(root);

    return root;
}

function ask(message) {
    dialog ??= build();
    const previouslyFocused = document.activeElement;
    dialog.querySelector('#confirm-message').textContent = message;
    dialog.hidden = false;
    dialog.querySelector('[data-confirm-ok]').focus();

    return new Promise((resolve) => {
        const finish = (answer) => {
            dialog.hidden = true;
            dialog.onclick = null;
            document.removeEventListener('keydown', onKey, true);
            previouslyFocused?.focus?.();
            resolve(answer);
        };
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                finish(false);
            }
        };
        document.addEventListener('keydown', onKey, true);
        dialog.onclick = (e) => {
            if (e.target.closest('[data-confirm-ok]')) finish(true);
            else if (e.target.closest('[data-confirm-cancel]') || e.target === dialog) finish(false);
        };
    });
}

function guard(event) {
    const el = event.target.closest?.('[wire\\:confirm]');

    // A click on a submit button inside a confirming form is handled by the form's submit event.
    if (!el || (event.type === 'click' && el.tagName === 'FORM') || el.__confirmApproved) {
        return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();

    ask(el.getAttribute('wire:confirm')).then((approved) => {
        if (!approved) return;

        const nativeConfirm = window.confirm;
        el.__confirmApproved = true;
        window.confirm = () => true;
        try {
            el.tagName === 'FORM' ? el.requestSubmit() : el.click();
        } finally {
            window.confirm = nativeConfirm;
            delete el.__confirmApproved;
        }
    });
}

document.addEventListener('click', guard, true);
document.addEventListener('submit', guard, true);
