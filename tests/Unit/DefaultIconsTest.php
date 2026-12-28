<?php

/**
 * Il set di icone di partenza del package (`resources/defaults/icons.json`), export di IcoMoon in
 * cui nome (`selection`) e disegno (`icons`) si abbinano per posizione.
 *
 * @return array{icons: list<array<string, mixed>>, selection: list<array<string, mixed>>}
 */
function defaultIconSet(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../../resources/defaults/icons.json'), true, flags: JSON_THROW_ON_ERROR);
}

it('contains txn-warning once, with its drawing', function () {
    $set = defaultIconSet();
    $positions = array_keys(array_column($set['selection'], 'name'), 'txn-warning', true);

    expect($positions)->toHaveCount(1)
        ->and($set['icons'][$positions[0]]['paths'])->toHaveCount(3)
        ->and($set['icons'][$positions[0]]['paths'][0])->toStartWith('M484 57.2');
});

it('keeps names and drawings paired', function () {
    $set = defaultIconSet();
    $names = array_column($set['selection'], 'name');

    expect($set['icons'])->toHaveCount(593)
        ->and($set['selection'])->toHaveCount(593)
        ->and(array_unique($names))->toHaveCount(count($names));
});
