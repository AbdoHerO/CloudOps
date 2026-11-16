// CloudOps panel behaviour. Served from the panel's own origin (CSP script-src 'self'), no inline
// script anywhere: pages declare behaviour with data-* attributes. Every page works without it;
// these are enhancements (confirmations, menus, copy buttons, progress).

const $ = (selector, root = document) => root.querySelector(selector);
const $$ = (selector, root = document) => [...root.querySelectorAll(selector)];

// Mobile navigation.
const shell = $('[data-shell]');
$$('[data-nav-toggle]').forEach((button) => {
    button.addEventListener('click', () => {
        const open = shell.toggleAttribute('data-nav-open');
        button.setAttribute('aria-expanded', String(open));
    });
});
document.addEventListener('click', (event) => {
    if (shell?.hasAttribute('data-nav-open') && !event.target.closest('#sidebar, [data-nav-toggle]')) {
        shell.removeAttribute('data-nav-open');
    }
});

// Confirmation before a form is sent: data-confirm="text", optional data-confirm-title,
// data-confirm-label, data-confirm-danger, data-confirm-type="<value to type>".
const dialog = $('[data-confirm-dialog]');
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.dataset.confirm || form.dataset.confirmed === '1' || !dialog) {
        return;
    }
    event.preventDefault();
    const expected = form.dataset.confirmType || '';
    $('[data-confirm-title]', dialog).textContent = form.dataset.confirmTitle || 'Are you sure?';
    $('[data-confirm-text]', dialog).textContent = form.dataset.confirm;
    const ok = $('[data-confirm-ok]', dialog);
    ok.textContent = form.dataset.confirmLabel || 'Confirm';
    ok.className = 'btn ' + (form.dataset.confirmDanger !== undefined ? 'btn-danger' : 'btn-primary');
    const typed = $('[data-confirm-typed]', dialog);
    const input = $('[data-confirm-input]', dialog);
    typed.hidden = expected === '';
    input.value = '';
    $('[data-confirm-expected]', dialog).textContent = expected;
    ok.disabled = expected !== '';
    input.oninput = () => {
        ok.disabled = input.value !== expected;
    };
    dialog.onclose = () => {
        if (dialog.returnValue === 'ok') {
            // A typed confirmation is also sent with the form (the server checks it again).
            const target = form.querySelector('[data-confirm-field]');
            if (target) target.value = input.value;
            form.dataset.confirmed = '1';
            form.requestSubmit(event.submitter || undefined);
        }
    };
    dialog.showModal();
    (expected ? input : ok).focus();
}, true);

// Busy state for buttons that start long work (and no double submission).
document.addEventListener('submit', (event) => {
    if (event.defaultPrevented) return;
    const button = event.submitter;
    if (button instanceof HTMLButtonElement && button.dataset.loading !== undefined) {
        button.disabled = true;
        const spinner = document.createElement('span');
        spinner.className = 'spinner';
        button.prepend(spinner);
        if (button.dataset.loading) button.lastChild.textContent = ' ' + button.dataset.loading;
    }
});

// An invitation link keeps its code after "#" (never sent to a server, so never in a log): copy it
// into the form, then drop it from the address bar.
const invitationCode = $('[data-invitation-code]');
if (invitationCode && location.hash.length > 1) {
    invitationCode.value = decodeURIComponent(location.hash.slice(1));
    history.replaceState(null, '', location.pathname + location.search);
}

// Copy to clipboard: data-copy="text" or data-copy-from="#id".
$$('[data-copy], [data-copy-from]').forEach((button) => {
    button.addEventListener('click', async () => {
        const text = button.dataset.copy ?? $(button.dataset.copyFrom)?.textContent?.trim() ?? '';
        try {
            await navigator.clipboard.writeText(text);
            const label = button.getAttribute('aria-label') || '';
            button.setAttribute('data-copied', '');
            button.setAttribute('aria-label', 'Copied');
            setTimeout(() => {
                button.removeAttribute('data-copied');
                button.setAttribute('aria-label', label);
            }, 1500);
        } catch {
            /* clipboard unavailable: the text stays selectable */
        }
    });
});

// Step-by-step forms: [data-wizard] holds [data-wizard-step] sections. Without this script all the
// steps show at once and the form works the same; with it one step shows at a time and Continue
// checks the step's fields first. data-wizard-start opens the step holding a server-side error.
$$('[data-wizard]').forEach((form) => {
    const steps = $$('[data-wizard-step]', form);
    const nav = $$('[data-wizard-go]', form);
    let current = 0;
    let reached = 0;
    const show = (index, scroll = true) => {
        current = Math.max(0, Math.min(index, steps.length - 1));
        reached = Math.max(reached, current);
        steps.forEach((step, i) => step.toggleAttribute('data-active', i === current));
        nav.forEach((button, i) => {
            button.disabled = i > reached;
            button.toggleAttribute('data-done', i < current);
            if (i === current) button.setAttribute('aria-current', 'step');
            else button.removeAttribute('aria-current');
        });
        refresh();
        if (!scroll) return;
        form.scrollIntoView({ block: 'start', behavior: 'smooth' });
        const first = $('input:not([type=hidden]):not([type=radio]), select, textarea', steps[current]);
        if (first) first.focus({ preventScroll: true });
    };
    const valid = (index) => $$('input, select, textarea', steps[index]).every((field) => field.reportValidity());
    $$('[data-wizard-next]', form).forEach((b) => b.addEventListener('click', () => valid(current) && show(current + 1)));
    $$('[data-wizard-back]', form).forEach((b) => b.addEventListener('click', () => show(current - 1)));
    nav.forEach((b, i) => b.addEventListener('click', () => show(i)));
    form.addEventListener('submit', (event) => {
        for (let i = 0; i < steps.length; i++) {
            if (!$$('input, select, textarea', steps[i]).every((f) => f.checkValidity())) {
                event.preventDefault();
                event.stopImmediatePropagation();
                show(i);
                valid(i);
                return;
            }
        }
    });
    // Enter in a text field moves to the next step instead of submitting early.
    form.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && event.target.matches('input') && current < steps.length - 1) {
            event.preventDefault();
            if (valid(current)) show(current + 1);
        }
    });

    // The review lists what was entered; parts for one website type follow the chosen type.
    function refresh() {
        // data-show-for-type="static nextjs": shown for these types only. The fields of a hidden
        // part are disabled too, so a field another type also has (the public folder) is sent once.
        const type = $('[name="type"]:checked', form)?.value;
        $$('[data-show-for-type]', form).forEach((el) => {
            el.hidden = type !== undefined && !el.dataset.showForType.split(' ').includes(type);
            $$('input, select, textarea', el).forEach((f) => {
                f.disabled = el.hidden;
            });
        });
        $$('[data-summary]', form).forEach((out) => {
            const name = out.dataset.summary;
            const fields = $$(`[name="${name}"]`, form);
            let text = '';
            for (const f of fields) {
                if (f.disabled || ((f.type === 'radio' || f.type === 'checkbox') && !f.checked)) continue;
                text = f.dataset.summaryLabel || (f.tagName === 'SELECT' ? f.selectedOptions[0]?.textContent : f.value) || '';
            }
            out.textContent = text.trim() || out.dataset.summaryEmpty || '—';
        });
        $$('[data-fill-preview]', form).forEach((el) => {
            el.textContent = $('#slug', form)?.value || 'my-site';
        });
    }
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);

    form.setAttribute('data-wizard-ready', '');
    reached = Number(form.dataset.wizardStart || 0);
    show(reached, false);
});

// An identifier suggested from a name until it is edited by hand: data-slug-source="#target".
$$('[data-slug-source]').forEach((source) => {
    const target = $(source.dataset.slugSource);
    if (!target) return;
    let manual = target.value !== '';
    target.addEventListener('input', () => {
        manual = target.value !== '';
    });
    source.addEventListener('input', () => {
        if (manual) return;
        target.value = source.value
            .normalize('NFKD')
            .replace(/[̀-ͯ]/g, '')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^[^a-z]+/, '')
            .slice(0, 26)
            .replace(/-+$/, '');
        target.dispatchEvent(new Event('change', { bubbles: true }));
    });
});

// Buttons that fill a field from a template: data-fill="#field" data-fill-template="{slug}.example.com".
$$('[data-fill]').forEach((button) => {
    button.addEventListener('click', () => {
        const field = $(button.dataset.fill);
        if (!field) return;
        field.value = button.dataset.fillTemplate.replace('{slug}', $('#slug')?.value || 'my-site');
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.focus();
    });
});

// A running job's page follows it live: stage and progress from /jobs/{id}/status, then a reload
// once it has finished (the page then shows the result and its details).
const jobBox = $('[data-job-status-url]');
if (jobBox) {
    const stage = $('[data-job-stage]');
    const bar = $('[data-job-progress]');
    const poll = async () => {
        try {
            const res = await fetch(jobBox.dataset.jobStatusUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (res.ok) {
                const job = await res.json();
                if (job.finished) {
                    window.location.reload();
                    return;
                }
                if (stage && job.stage) stage.textContent = job.stage;
                if (bar && job.progress !== null) bar.value = job.progress;
            }
        } catch {
            /* a missed poll is retried */
        }
        setTimeout(poll, 1500);
    };
    setTimeout(poll, 1000);
}

// The "running" indicator in the top bar stays current while operations run. It polls only
// while something runs, so an idle page never keeps the session alive by itself.
const busy = $('[data-busy]');
if (busy && !busy.hidden) {
    const count = $('[data-busy-count]', busy);
    const refreshBusy = async () => {
        try {
            const res = await fetch(busy.dataset.busyUrl, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (res.ok) {
                const data = await res.json();
                count.textContent = data.count;
                busy.hidden = data.count === 0;
                if (busy.hidden) return;
            }
        } catch {
            /* ignored: the next refresh tries again */
        }
        setTimeout(refreshBusy, 5000);
    };
    setTimeout(refreshBusy, 5000);
}

// Status messages fade after a while.
$$('[data-dismiss-after]').forEach((el) => {
    setTimeout(() => el.remove(), Number(el.dataset.dismissAfter) * 1000);
});

// Pages that follow running work reload themselves while nothing is being typed.
const reload = Number(document.body.dataset.autoreload || 0);
if (reload > 0) {
    setInterval(() => {
        const active = document.activeElement;
        const typing = active && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName);
        if (!typing && !dialog?.open) window.location.reload();
    }, reload * 1000);
}

// Video guide: a chapter in the list moves the player to it.
const guideVideo = $('[data-guide-video]');
if (guideVideo) {
    $$('[data-guide-seek]').forEach((button) => button.addEventListener('click', () => {
        guideVideo.currentTime = Number(button.dataset.guideSeek) || 0;
        guideVideo.play().catch(() => {});
    }));
}

export { $, $$ };
