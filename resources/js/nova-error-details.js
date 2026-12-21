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

    const showDetails = (lines) => {
        if (!lines.length) {
            return;
        }

        const body = lines.map((line) => `<div>${escapeHtml(line)}</div>`).join('');

        Nova.$toasted.show(`<div><strong>${escapeHtml(translate('Details of the error'))}</strong>${body}</div>`, {
            type: 'error',
            duration: null,
            action: {
                text: translate('Close'),
                onClick: (event, toast) => toast.goAway(0),
            },
        });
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
