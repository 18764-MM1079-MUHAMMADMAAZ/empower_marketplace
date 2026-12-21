// Triggers a browser download of client-generated text (the Dashboard "What's next" checklist's
// sign-off form, training checklist and .ics calendar invite — none of these need a server round
// trip since their content is already rendered server-side into the click handler).
window.empowerDownloadText = function (filename, text, mime) {
    const blob = new Blob([text], { type: mime || 'text/plain' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
};

// Formats a US phone number as it's typed: "7325550148" → "(732) 555-0148". Mirrors
// App\Support\PhoneNumber, which also re-formats and validates it on the server.
// Usage: <input x-on:input="$el.value = formatUsPhone($el.value)" ...>
window.formatUsPhone = function (value) {
    let digits = String(value || '').replace(/\D/g, '');

    if (digits.length === 11 && digits[0] === '1') {
        digits = digits.slice(1);
    }

    digits = digits.slice(0, 10);

    if (digits.length > 6) {
        return `(${digits.slice(0, 3)}) ${digits.slice(3, 6)}-${digits.slice(6)}`;
    }

    if (digits.length > 3) {
        return `(${digits.slice(0, 3)}) ${digits.slice(3)}`;
    }

    return digits.length ? `(${digits}` : '';
};

// Reusable Alpine component for the billing/practice address fields: suggests full street
// addresses as you type (Photon, OpenStreetMap-based) and autofills city/state from a typed
// ZIP (Zippopotam.us). Both are free, keyless public APIs — see workflow-changes.md §5.
//
// Usage: x-data="addressAutocomplete({ address1: 'billingAddress1', city: 'billingCity', state: 'billingState', zip: 'billingZip' })"
// `city`/`state`/`zip` are optional — omit them for a single freeform address field (the wizard's
// practice-address screen), in which case a picked suggestion fills `address1` with the full
// "street, city, state zip" line instead of fanning out into separate fields.
// Clover's secure card fields (CloverPayAPI, clover-payments-plan.md §5.3). The card number, expiry
// and CVV are typed into Clover-hosted iframes, so this page never sees them; createToken() gives a
// one-time "clv_…" token plus display details, which is all the server receives.
//
// Usage: x-data="{ ...cloverCardFields({ sdkUrl, publicKey, merchantId, prefix: 'checkout' }), ... }"
// with four empty containers #<prefix>-number, #<prefix>-date, #<prefix>-cvv, #<prefix>-zip inside a
// wire:ignore element (Livewire must not re-render Clover's iframes away). Call mountCardFields()
// once the containers are visible, then `await cardToken()` on submit: it returns
// { token, brand, last4, first6, expMonth, expYear } or null, with field errors in cardErrors.
let cloverSdkLoading = null;

function loadCloverSdk(url) {
    if (window.Clover) {
        return Promise.resolve();
    }

    cloverSdkLoading ??= new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = url;
        script.async = true;
        script.onload = () => resolve();
        script.onerror = () => {
            cloverSdkLoading = null;
            reject(new Error('The secure card form could not be loaded.'));
        };
        document.head.appendChild(script);
    });

    return cloverSdkLoading;
}

const CLOVER_FIELDS = { number: 'CARD_NUMBER', date: 'CARD_DATE', cvv: 'CARD_CVV', zip: 'CARD_POSTAL_CODE' };

window.cloverCardFields = function (config) {
    return {
        cardFieldsReady: false,
        cardFieldsError: '',
        cardErrors: {},
        cardMounted: false,
        clover: null,

        async mountCardFields() {
            if (this.cardMounted) {
                return;
            }

            this.cardMounted = true;

            try {
                await loadCloverSdk(config.sdkUrl);
                // The SDK keeps one instance per page.
                window.__empowerClover ??= new window.Clover(config.publicKey, { merchantId: config.merchantId });
                this.clover = window.__empowerClover;

                const elements = this.clover.elements();
                // Clover's input fills the frame with a transparent background, so our box (border,
                // tint, error colour) is what shows; text and placeholder match our other inputs.
                const height = config.compact ? '36px' : '42px';
                const styles = {
                    body: { margin: '0', fontFamily: 'Inter, system-ui, sans-serif', fontSize: '14px', backgroundColor: 'transparent' },
                    input: {
                        width: '100%',
                        height,
                        lineHeight: height,
                        margin: '0',
                        padding: config.compact ? '0 12px' : '0 16px',
                        border: 'none',
                        outline: 'none',
                        boxShadow: 'none',
                        boxSizing: 'border-box',
                        backgroundColor: 'transparent',
                        fontFamily: 'Inter, system-ui, sans-serif',
                        fontSize: '14px',
                        color: '#173a59',
                    },
                    'input:focus': { border: 'none', outline: 'none', boxShadow: 'none' },
                    'input::placeholder': { color: '#94a3b8' },
                };

                for (const [key, type] of Object.entries(CLOVER_FIELDS)) {
                    const container = document.getElementById(`${config.prefix}-${key}`);

                    if (!container) {
                        continue;
                    }

                    container.innerHTML = '';
                    const field = elements.create(type, styles);
                    field.mount(`#${config.prefix}-${key}`);
                    field.addEventListener('change', (event) => this.noteCardField(type, event));
                    field.addEventListener('blur', (event) => this.noteCardField(type, event));
                }

                this.cardFieldsReady = true;
            } catch (error) {
                this.cardMounted = false;
                this.cardFieldsError = 'The secure card form could not be loaded. Please refresh the page and try again.';
                console.error(error);
            }
        },

        noteCardField(type, event) {
            const state = event?.[type];

            if (state) {
                this.cardErrors = { ...this.cardErrors, [type]: state.touched && state.error ? state.error : '' };
            }
        },

        async cardToken() {
            this.cardErrors = {};

            if (!this.clover || !this.cardFieldsReady) {
                this.cardFieldsError = 'The secure card form is still loading. Please wait a moment and try again.';

                return null;
            }

            try {
                // If Clover never answers (blocked script, wrong sandbox key, dropped connection) the
                // Pay button would otherwise look dead, so give up after a while and say so.
                const result = await Promise.race([
                    this.clover.createToken(),
                    new Promise((_, reject) => setTimeout(() => reject(new Error('Clover did not respond.')), 20000)),
                ]);

                if (result?.errors && Object.keys(result.errors).length) {
                    this.cardErrors = result.errors;

                    // An error for a field that isn't on the page (e.g. if Clover ever requires a
                    // card ZIP) would otherwise show nowhere.
                    const unshown = Object.entries(result.errors)
                        .filter(([type]) => !Object.entries(CLOVER_FIELDS).some(([key, t]) => t === type && document.getElementById(`${config.prefix}-${key}`)))
                        .map(([, message]) => message)
                        .filter(Boolean);

                    if (unshown.length) {
                        this.cardFieldsError = unshown.join(' ');
                    }

                    return null;
                }

                if (!result?.token) {
                    // Clover answered but gave no token: keep what it said for the console, and show its message if it sent one.
                    console.error('Clover createToken returned no token', result);
                    const detail = [result?.message, result?.error?.message, typeof result?.error === 'string' ? result.error : null].find((m) => typeof m === 'string' && m);
                    this.cardFieldsError = 'Your card could not be checked' + (detail ? ': ' + detail : '. Please try again.');

                    return null;
                }

                const card = result.card || {};

                return {
                    token: result.token,
                    brand: card.brand ?? null,
                    last4: card.last4 ?? null,
                    first6: card.first6 ?? null,
                    expMonth: card.exp_month ?? null,
                    expYear: card.exp_year ?? null,
                };
            } catch (error) {
                console.error(error);
                this.cardFieldsError = /did not respond/.test(error?.message || '')
                    ? 'The secure card service did not respond. Please try again in a moment.'
                    : 'Your card could not be checked. Please try again.';

                return null;
            }
        },
    };
};

document.addEventListener('alpine:init', () => {
    Alpine.data('addressAutocomplete', (fields) => ({
        query: '',
        suggestions: [],
        open: false,
        highlightedIndex: -1,
        loading: false,
        debounceTimer: null,

        init() {
            this.query = this.$wire.get(fields.address1) || '';
        },

        onAddressInput() {
            this.$wire.set(fields.address1, this.query, false);
            clearTimeout(this.debounceTimer);
            const q = this.query.trim();
            if (q.length < 4) {
                this.suggestions = [];
                this.open = false;
                return;
            }
            this.debounceTimer = setTimeout(() => this.fetchSuggestions(q), 250);
        },

        async fetchSuggestions(q) {
            this.loading = true;
            try {
                const url = 'https://photon.komoot.io/api/?q=' + encodeURIComponent(q)
                    + '&limit=8&lang=en&layer=house&layer=street&bbox=-171,18,-66,72';
                const response = await fetch(url);
                const data = await response.json();
                this.suggestions = (data.features || [])
                    .map((feature) => this.toSuggestion(feature.properties || {}))
                    .filter((suggestion) => suggestion.street);
            } catch (error) {
                this.suggestions = [];
            }
            this.loading = false;
            // Only while the address box still has focus: a lookup that finishes after the user moved on
            // must not pop the list open over the fields below (it would cover the Pay button).
            this.open = this.suggestions.length > 0 && document.activeElement?.dataset?.acField === fields.address1;
            this.highlightedIndex = -1;
        },

        toSuggestion(properties) {
            const street = [properties.housenumber, properties.street].filter(Boolean).join(' ');

            return {
                street,
                city: properties.city || properties.town || properties.village || '',
                state: properties.state || '',
                zip: properties.postcode || '',
                label: [street, properties.city, properties.state, properties.postcode].filter(Boolean).join(', '),
            };
        },

        select(suggestion) {
            this.open = false;
            this.suggestions = [];

            if (fields.city) {
                this.query = suggestion.street;
                this.$wire.set(fields.address1, suggestion.street);
                this.flash(fields.address1);
                if (suggestion.city) {
                    this.$wire.set(fields.city, suggestion.city);
                    this.flash(fields.city);
                }
                if (suggestion.state) {
                    this.$wire.set(fields.state, suggestion.state);
                    this.flash(fields.state);
                }
                if (suggestion.zip && fields.zip) {
                    this.$wire.set(fields.zip, suggestion.zip);
                    this.flash(fields.zip);
                }
            } else {
                this.query = suggestion.label;
                this.$wire.set(fields.address1, suggestion.label);
                this.flash(fields.address1);
            }
        },

        async onZipInput(typedValue) {
            if (!fields.zip) {
                return;
            }

            const zip = (typedValue || '').trim();
            if (!/^\d{5}$/.test(zip)) {
                return;
            }

            try {
                const response = await fetch('https://api.zippopotam.us/us/' + zip);
                if (!response.ok) {
                    return;
                }
                const data = await response.json();
                const place = data.places && data.places[0];
                if (!place) {
                    return;
                }
                if (fields.city) {
                    this.$wire.set(fields.city, place['place name']);
                    this.flash(fields.city);
                }
                if (fields.state) {
                    this.$wire.set(fields.state, place['state abbreviation']);
                    this.flash(fields.state);
                }
            } catch (error) {
                // Offline or unreachable — the practice can still type city/state manually.
            }
        },

        flash(fieldName) {
            this.$nextTick(() => {
                const el = (this.$root ?? document).querySelector('[data-ac-field="' + fieldName + '"]');
                if (el) {
                    el.animate(
                        [{ backgroundColor: '#eaf6ff' }, { backgroundColor: '' }],
                        { duration: 900, easing: 'ease-out' },
                    );
                }
            });
        },

        move(delta) {
            if (!this.open || !this.suggestions.length) {
                return;
            }
            const count = this.suggestions.length;
            this.highlightedIndex = (this.highlightedIndex + delta + count) % count;
        },

        chooseHighlighted() {
            if (this.highlightedIndex >= 0 && this.suggestions[this.highlightedIndex]) {
                this.select(this.suggestions[this.highlightedIndex]);
            }
        },

        close() {
            this.open = false;
            this.highlightedIndex = -1;
        },
    }));

    // Persistent offline banner (components/layouts/app.blade.php) — a global store rather than a
    // per-page listener, since it's one banner shared across the whole app, not a per-screen
    // concern. Matches the prototype's own navigator.onLine + online/offline listener approach.
    Alpine.store('connectivity', { online: navigator.onLine });
    window.addEventListener('online', () => { Alpine.store('connectivity').online = true; });
    window.addEventListener('offline', () => { Alpine.store('connectivity').online = false; });
});

import './admin-tour';

import './confirm-dialog';

// ── Page behaviour without inline event handlers ────────────────────────────────────────────
// The content security policy does not allow onclick="..." attributes (a script injected into a
// page could use them), so the few plain-HTML behaviours are declared with data attributes and
// handled here, once, for every page.
//   data-href="url"            the element (a table row) opens that address when clicked
//   data-href-enter            ...and when Enter is pressed on it
//   data-row-stop              a click inside this element does not open the row
//   data-print                 prints the page
//   data-start-tour            starts the admin page tour
//   data-open-contact="topic"  opens the contact dialog on that topic
//   data-img-fallback="hide"   hides an image that fails to load
//   data-img-fallback="text"   replaces a failed image's parent content with data-fallback-text
document.addEventListener('click', (event) => {
    const target = event.target instanceof Element ? event.target : null;

    if (! target) {
        return;
    }

    if (target.closest('[data-print]')) {
        window.print();

        return;
    }

    if (target.closest('[data-start-tour]')) {
        window.startAdminTour?.();

        return;
    }

    const contact = target.closest('[data-open-contact]');

    if (contact) {
        window.dispatchEvent(new CustomEvent('open-contact', { detail: { topic: contact.dataset.openContact } }));

        return;
    }

    const row = target.closest('[data-href]');

    if (row && ! target.closest('[data-row-stop]')) {
        window.location.href = row.dataset.href;
    }
});

document.addEventListener('keydown', (event) => {
    const target = event.target instanceof Element ? event.target : null;

    if (event.key === 'Enter' && target?.matches('[data-href][data-href-enter]')) {
        window.location.href = target.dataset.href;
    }
});

function applyImageFallback(img) {
    if (img.dataset.imgFallback === 'hide') {
        img.style.display = 'none';
    } else if (img.dataset.imgFallback === 'text' && img.parentElement) {
        const span = document.createElement('span');
        span.className = img.dataset.fallbackClass || '';
        span.textContent = img.dataset.fallbackText || '';
        img.parentElement.replaceChildren(span);
    }
}

// "error" does not bubble, so it is caught on the way down. An image that failed before this
// script ran is found by the check below.
document.addEventListener('error', (event) => {
    if (event.target instanceof HTMLImageElement && event.target.dataset.imgFallback) {
        applyImageFallback(event.target);
    }
}, true);

function checkImagesThatAlreadyFailed() {
    document.querySelectorAll('img[data-img-fallback]').forEach((img) => {
        if (img.complete && img.naturalWidth === 0) {
            applyImageFallback(img);
        }
    });
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', checkImagesThatAlreadyFailed);
} else {
    checkImagesThatAlreadyFailed();
}
