<?php

namespace Wm\WmPackage\Nova;

/**
 * Testi del messaggio che `resources/js/nova-error-details.js` mostra quando un salvataggio o
 * un'Action di Nova fallisce (oc:9181).
 *
 * Le traduzioni JSON del package non arrivano da sole al JavaScript di Nova, che legge solo
 * `Nova.config('translations')`: queste voci vanno passate a `Nova::translations()`. Lo script
 * usa esattamente queste chiavi, e i segnaposto `:code`, `:status`, `:count`, `:position` li
 * sostituisce lui.
 */
class ErrorDetails
{
    public const KEYS = [
        'Details of the error',
        'Close',
        'Server error. Reference code: :code',
        'Server error (:status). Please try again shortly.',
        'No response from the server: check your connection and try again.',
        'The uploaded file is too large.',
        'Too many requests: wait a moment and try again.',
        'The request failed (:status).',
        '…and :count more',
        'block :position',
    ];

    /**
     * Le voci nella lingua corrente, con i segnaposto lasciati intatti per lo script.
     *
     * @return array<string, string>
     */
    public static function translations(): array
    {
        // Senza sostituzioni `__()` lascia i segnaposto come sono.
        return array_combine(self::KEYS, array_map(fn (string $key) => __($key), self::KEYS));
    }
}
