> Ticket: oc:9159
> Stato: in approvazione

# Piano — una card generica di collegamenti

**Obiettivo:** separare la card «elenco di collegamenti» da quella «collegamenti alle API», senza
che cambi niente per chi usa la seconda.

**Spec:** [overview.md](overview.md)

## Vincoli che valgono per ogni task

- Nessun nome esistente cambia: cartella `ApiLinksCard/`, namespace
  `Wm\WmPackage\Nova\Cards\ApiLinksCard\`, componente `api-links-card` e le quattro sottoclassi
  restano come sono ([R3](overview.md#r3)).
- Nessun commit durante l'esecuzione: li fa il dev alla chiusura.
- Identificatori in inglese; commenti e docblock in italiano.
- La suite del package gira sul database `wm_package`, non su quello dello shard.

### Task 1: la classe generica `LinksCard`

**File**
- Crea: `src/Nova/Cards/ApiLinksCard/src/LinksCard.php`
- Modifica: `src/Nova/Cards/ApiLinksCard/src/ApiLinksCard.php`
- Test: `tests/Unit/Nova/LinksCardTest.php`

**Interfacce**
- Produce: `LinksCard::__construct(array $links, ?string $heading = null)`,
  `LinksCard::addLink(string $label, string $url): static`, `jsonSerialize()` che restituisce anche
  `links` e `heading`.
- `ApiLinksCard extends LinksCard`, costruttore `__construct(array $links)`, che passa alla
  generica il titolo `'API Links'`.

- [ ] **Passo 1: scrivi i test che falliscono**

```php
it('mostra il titolo che le viene dato', function () {
    $card = new LinksCard([['label' => 'a', 'url' => 'https://example.test']], 'Collegamenti');

    expect($card->jsonSerialize()['heading'])->toBe('Collegamenti');
});

it('senza titolo non ne dichiara nessuno', function () {
    expect((new LinksCard([]))->jsonSerialize()['heading'])->toBeNull();
});

it('ApiLinksCard porta con sé il suo titolo', function () {
    expect((new ApiLinksCard([]))->jsonSerialize()['heading'])->toBe('API Links');
});

it('ApiLinksCard serializza i link ricevuti dal costruttore e da addLink', function () {
    $card = new ApiLinksCard([['label' => 'uno', 'url' => 'https://example.test/1']]);
    $card->addLink('due', 'https://example.test/2');

    expect(array_column($card->jsonSerialize()['links'], 'label'))->toBe(['uno', 'due']);
});
```

L'ultimo è il test di non regressione del rischio «due `$links` invece di una»: è il caso in cui le
card esistenti si disegnerebbero vuote.

- [ ] **Passo 2: lancia i test e verifica che falliscano**

Nel package: `vendor/bin/pest tests/Unit/Nova/LinksCardTest.php`.
Atteso: FAIL, `LinksCard` non esiste.

- [ ] **Passo 3: scrivi `LinksCard`**

Porta `$component`, `$width`, `$onlyOnDetail`, la proprietà `$links` — **dichiarata solo qui** — e
`$heading`. `jsonSerialize()` aggiunge `links` e `heading` a quello della classe madre.

- [ ] **Passo 4: fai estendere `ApiLinksCard`**

Toglie la promozione `private array $links` dal costruttore e passa `'API Links'` come titolo alla
classe madre. Non dichiara nessuna proprietà che la madre già dichiara.

- [ ] **Passo 5: lancia i test e verifica che passino**

`vendor/bin/pest tests/Unit/Nova/LinksCardTest.php tests/Unit/Nova/EcTrackApiLinksCardTest.php`.
Il secondo è il test che c'era già e che legge i link di una sottoclasse: deve continuare a passare
senza essere toccato.

### Task 2: il titolo nel componente Vue

**File**
- Modifica: `src/Nova/Cards/ApiLinksCard/resources/js/components/ApiLinksCard.vue`
- Modifica (rigenerato): `src/Nova/Cards/ApiLinksCard/dist/js/card.js`

- [ ] **Passo 1: il titolo arriva dalla card**

Nel template, al posto del testo fisso: il titolo della card, con `API Links` come ripiego quando
la chiave non c'è. Il ripiego è obbligatorio ([R2](overview.md#r2)): un browser con il compilato
vecchio in cache, o una card serializzata da una versione precedente, non manderebbero la chiave.

- [ ] **Passo 2: ricompila**

```bash
cd src/Nova/Cards/ApiLinksCard && npm run prod
```

- [ ] **Passo 3: verifica che il compilato sia cambiato e contenga ancora il nome del componente**

```bash
git diff --stat src/Nova/Cards/ApiLinksCard/dist/
grep -c 'api-links-card' src/Nova/Cards/ApiLinksCard/dist/js/card.js
```
Atteso: il `dist` risulta modificato, e il nome del componente registrato è ancora `api-links-card`.

- [ ] **Passo 4: prova a schermo**

Apri in Nova la detail view di una traccia: la card deve continuare a intitolarsi «API Links» e a
mostrare i suoi collegamenti. È la verifica che il ripiego funziona davvero nel browser, che nessun
test PHP può dare.
