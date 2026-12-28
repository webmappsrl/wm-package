<?php

it('new map texts are translated in every package language', function (string $locale) {
    $texts = json_decode((string) file_get_contents(__DIR__."/../../../../resources/lang/{$locale}.json"), true);

    expect($texts)->toHaveKeys([
        'Add EC POI',
        'Cancel adding POI',
        'Click the point on the map. Press Esc to cancel.',
    ]);
})->with(['de', 'en', 'es', 'fr', 'it']);
