// Dettaglio degli errori nei salvataggi e nelle Action di Nova (oc:9181).
//
// Nova mostra sempre «There was a problem submitting the form.» (o «…executing the action.»),
// qualunque sia la causa, e quel toast è fisso nel vendor. Questo script ne aggiunge un secondo,
// che resta aperto finché l'utente non lo chiude e dice cosa non va: i messaggi di validazione
// di un 422 (anche quelli dei sotto-campi di un Flexible, che Nova non mostra da nessuna parte),
// il codice di riferimento di un 500 (lo scrive nel log `Exceptions\Handler`), una richiesta
// rimasta senza risposta o un altro status.
//
// Perché un wrapper e non un interceptor di axios: `Nova.request()` crea un'istanza nuova a ogni
// chiamata, e quando la risposta non arriva l'interceptor di Nova lancia un TypeError prima di
// un eventuale interceptor nostro, che non saprebbe più URL e metodo. Il wrapper conosce URL e
// metodo prima della chiamata e aggancia la lettura dell'errore alla promise.
//
// Interviene solo sui POST verso /nova-api/ (salvataggi, attach, Action): login, two-factor,
// GET e tool custom su /nova-vendor/ restano come sono. Non deve mai rompere una richiesta:
// restituisce sempre ciò che restituisce l'originale, la promise rifiutata resta rifiutata con
// lo stesso errore, e ogni eccezione interna viene scartata.
Nova.booting(() => {
    const MAX_LINES = 8;
    // FlexibleAttribute::GROUP_SEPARATOR di whitecube/nova-flexible-content: la chiave d'errore
    // di un sotto-campo è `<chiave del gruppo>__<attributo>`.
    const FLEXIBLE_GROUP_SEPARATOR = '__';
    // Status che Nova gestisce già da sé: login (401), pagina 403, modifica concorrente, sessione
    // scaduta. Sul 401 senza `redirect` Nova manda al login e poi rifiuta comunque la promise.
    const HANDLED_BY_NOVA = [401, 403, 409, 419];

    const translate = (key, replacements = {}) => {
        const translations = Nova.config('translations') || {};
        let text = translations[key] ?? key;

        Object.keys(replacements).forEach((name) => {
            text = text.split(`:${name}`).join(String(replacements[name]));
        });

        return text;
    };

    const escapeHtml = (text) =>
        String(text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');

    const isTracked = (method, url) => {
        if (String(method || '').toLowerCase() !== 'post' || !url) {
            return false;
        }

        try {
            return new URL(url, window.location.origin).pathname.startsWith('/nova-api/');
        } catch (e) {
            return false;
        }
    };

    const isCancel = (error) =>
        Boolean(error && (error.__CANCEL__ || error.name === 'CanceledError' || error.code === 'ERR_CANCELED'));

    // Nelle Action con `responseType: 'blob'` il corpo di un errore è un Blob, come in useActions.js.
    const readBody = async (data) => {
        if (typeof Blob !== 'undefined' && data instanceof Blob) {
            try {
                return JSON.parse(await data.text());
            } catch (e) {
                return {};
            }
        }

        return data && typeof data === 'object' ? data : {};
    };

    // Per un sotto-campo di un Flexible antepone il campo e la posizione del blocco, ricavati dal
    // form aperto: il gruppo ha come id la propria chiave (FormGroup.vue). Se non si ricavano, il
    // messaggio del server resta com'è.
    const flexiblePrefix = (key) => {
        const separatorAt = key.indexOf(FLEXIBLE_GROUP_SEPARATOR);

        if (separatorAt <= 0) {
            return '';
        }

        const group = document.getElementById(key.slice(0, separatorAt));

        if (!group || !group.parentElement) {
            return '';
        }

        const position = Array.prototype.indexOf.call(group.parentElement.children, group) + 1;
        const field = group.parentElement.closest('[dusk]');
        const label = field ? field.querySelector('label, h4') : null;
        const fieldName = label && !group.contains(label) ? label.textContent.trim() : '';
        const block = translate('block :position', { position });

        return fieldName ? `${fieldName} › ${block}: ` : `${block}: `;
    };

    const formatErrors = (errors) => {
        const lines = [];

        Object.keys(errors).forEach((key) => {
            const messages = Array.isArray(errors[key]) ? errors[key] : [errors[key]];
            const prefix = flexiblePrefix(key);

            messages.forEach((message) => lines.push(prefix + message));
        });

        if (lines.length > MAX_LINES) {
            const hidden = lines.length - MAX_LINES;

            return [...lines.slice(0, MAX_LINES), translate('…and :count more', { count: hidden })];
        }

        return lines;
    };

    // Icone heroicons (outline), le stesse di Nova. Gli stili sono inline: una classe Tailwind
    // che Nova non usa viene tolta dal purge del suo CSS e non avrebbe effetto.
    const ERROR_ICON =
        '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" ' +
        'aria-hidden="true" style="width:1.25rem;height:1.25rem;flex-shrink:0;margin-top:1px">' +
        '<path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z"/></svg>';
    const CLOSE_ICON =
        '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" ' +
        'aria-hidden="true" style="width:1rem;height:1rem"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18 18 6M6 6l12 12"/></svg>';

    const showDetails = (lines) => {
        if (!lines.length) {
            return;
        }

        const body = lines
            .map((line) => `<div style="font-weight:400;margin-top:0.25rem">${escapeHtml(line)}</div>`)
            .join('');

        // `Close` è una voce delle traduzioni di Nova: serve solo a chi usa uno screen reader.
        const html =
            '<div style="display:flex;align-items:flex-start;gap:0.75rem;padding:0.5rem 0;max-width:32rem">' +
            ERROR_ICON +
            `<div style="flex:1;min-width:0"><div>${escapeHtml(translate('Details of the error'))}</div>${body}</div>` +
            `<button type="button" data-wm-error-details-close aria-label="${escapeHtml(translate('Close'))}" ` +
            'style="flex-shrink:0;padding:0.25rem;margin:-0.25rem -0.5rem 0 0;border-radius:0.25rem;opacity:0.7;cursor:pointer;color:inherit">' +
            CLOSE_ICON +
            '</button></div>';

        const toast = Nova.$toasted.show(html, { type: 'error', duration: null });
        const closeButton = toast && toast.el && toast.el.querySelector('[data-wm-error-details-close]');

        if (closeButton) {
            closeButton.addEventListener('click', () => toast.goAway(0));
        }
    };

    const linesFor = async (error) => {
        const response = error.response;

        if (!response) {
            return [translate('No response from the server: check your connection and try again.')];
        }

        const status = response.status;

        if (HANDLED_BY_NOVA.includes(status)) {
            return [];
        }

        if (status === 422) {
            return formatErrors((await readBody(response.data)).errors || {});
        }

        if (status === 413) {
            return [translate('The uploaded file is too large.')];
        }

        if (status === 429) {
            return [translate('Too many requests: wait a moment and try again.')];
        }

        if (status >= 500) {
            const reference = (await readBody(response.data)).error_reference;

            return reference
                ? [translate('Server error. Reference code: :code', { code: reference })]
                : [translate('Server error (:status). Please try again shortly.', { status })];
        }

        return [translate('The request failed (:status).', { status })];
    };

    const handleFailure = (error) => {
        try {
            if (isCancel(error)) {
                return;
            }

            linesFor(error).then(showDetails).catch(() => {});
        } catch (e) {
            // Il dettaglio è un aiuto: un suo errore non deve mai toccare la richiesta.
        }
    };

    const track = (promise) =>
        promise.catch((error) => {
            handleFailure(error);
            throw error;
        });

    const wrapRequest = (originalRequest) =>
        function (options = null) {
            // Forma delle Action: Nova.request({ method: 'post', url, … }) restituisce la promise.
            if (options) {
                const result = originalRequest(options);

                try {
                    return isTracked(options.method, options.url) ? track(result) : result;
                } catch (e) {
                    return result;
                }
            }

            // Forma dei form: Nova.request().post(url, data, config) sull'istanza restituita.
            const instance = originalRequest();

            try {
                const originalPost = instance.post.bind(instance);

                instance.post = (url, ...args) => {
                    const result = originalPost(url, ...args);

                    return isTracked('post', url) ? track(result) : result;
                };
            } catch (e) {
                // Istanza diversa da quella attesa: la si restituisce com'è.
            }

            return instance;
        };

    Nova.request = wrapRequest(Nova.request.bind(Nova));
});
