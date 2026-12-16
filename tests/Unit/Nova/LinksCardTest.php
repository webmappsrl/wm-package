<?php

declare(strict_types=1);

use Wm\WmPackage\Nova\Cards\ApiLinksCard\ApiLinksCard;
use Wm\WmPackage\Nova\Cards\ApiLinksCard\LinksCard;

/**
 * oc:9159 — la card dei collegamenti si separa da quella delle API: il titolo lo decide chi la
 * monta, e `ApiLinksCard` resta con il suo.
 */
it('mostra il titolo che le viene dato', function () {
    $card = new LinksCard([['label' => 'a', 'url' => 'https://example.test']], 'Collegamenti');

    expect($card->jsonSerialize()['heading'])->toBe('Collegamenti');
});

it('senza titolo non ne dichiara nessuno', function () {
    expect((new LinksCard([]))->jsonSerialize()['heading'])->toBeNull();
});

/**
 * Titolo assente e titolo vuoto sono due cose diverse: il primo fa ripiegare il componente su
 * «API Links», il secondo è la scelta di chi monta la card di non avere nessuna intestazione. La
 * stringa vuota deve quindi arrivare al componente tale e quale, senza diventare null (oc:9159).
 */
it('tiene distinto il titolo vuoto dal titolo assente', function () {
    expect((new LinksCard([], ''))->jsonSerialize()['heading'])->toBe('');
});

it('ApiLinksCard porta con sé il suo titolo', function () {
    expect((new ApiLinksCard([]))->jsonSerialize()['heading'])->toBe('API Links');
});

/**
 * Il test del rischio peggiore: con due proprietà `$links` distinte — una promossa nel costruttore
 * della sottoclasse e una dichiarata nella classe madre — le card esistenti si disegnerebbero con
 * il titolo giusto e nessun collegamento, senza errori.
 */
it('ApiLinksCard serializza i link ricevuti dal costruttore e da addLink', function () {
    $card = new ApiLinksCard([['label' => 'uno', 'url' => 'https://example.test/1']]);
    $card->addLink('due', 'https://example.test/2');

    expect(array_column($card->jsonSerialize()['links'], 'label'))->toBe(['uno', 'due']);
});

