<?php

use Wm\WmPackage\Nova\ErrorDetails;

// I testi del dettaglio degli errori di Nova esistono in tutte le lingue del package e
// arrivano allo script nella lingua dell'operatore (oc:9181).

dataset('package locales', ['it', 'en', 'fr', 'es', 'de']);

it('has an entry for every error details key in every package locale', function (string $locale) {
    $entries = json_decode(file_get_contents(__DIR__."/../../../resources/lang/{$locale}.json"), true);

    foreach (ErrorDetails::KEYS as $key) {
        expect($entries)->toHaveKey($key)
            ->and(trim($entries[$key]))->not->toBe('');
    }
})->with('package locales');

it('translates every italian entry', function () {
    $entries = json_decode(file_get_contents(__DIR__.'/../../../resources/lang/it.json'), true);

    foreach (ErrorDetails::KEYS as $key) {
        expect($entries[$key])->not->toBe($key);
    }
});

it('follows the current locale', function () {
    $italian = json_decode(file_get_contents(__DIR__.'/../../../resources/lang/it.json'), true);
    app()->setLocale('it');

    expect(ErrorDetails::translations())->toBe(
        array_combine(ErrorDetails::KEYS, array_map(fn ($key) => $italian[$key], ErrorDetails::KEYS))
    );
});
