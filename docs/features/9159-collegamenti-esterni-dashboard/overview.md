> Ticket: oc:9159
> Stato: chiusa il 16/12/2026

# Una card generica di collegamenti, e ApiLinksCard che la estende

## Cosa cambia

Nasce `LinksCard`: una card di Nova che mostra un elenco di collegamenti sotto un titolo deciso da
chi la monta, o senza nessun titolo se chi la monta ne passa uno vuoto. `ApiLinksCard` diventa una sua sottoclasse che fissa il titolo «API Links», e per chi
la usa non cambia niente. Nessun file cambia nome: la classe nuova nasce accanto a quella che c'è,
nella stessa cartella e nello stesso namespace, così nessun `use` va toccato — né qui, né in
forestas, né negli altri shard.

## Perché

Lo shard forestas monta la card sulla dashboard per portare ai sistemi che circondano il catasto —
il Drupal dismesso, la web app, il sito WordPress — che API non sono. Oggi quella card esiste solo
nella forma «collegamenti alle API», con il titolo scritto dentro il componente Vue: il titolo non
si cambia, e il nome della classe dice una cosa diversa da quella che si sta facendo. Rendere
configurabile il titolo di `ApiLinksCard` curerebbe il sintomo e lascerebbe il nome sbagliato; la
cosa generica merita il nome generico, e quella delle API resta, con il suo.

## Punto di partenza

- [ApiLinksCard.php](../../../src/Nova/Cards/ApiLinksCard/src/ApiLinksCard.php) riceve le coppie
  etichetta-indirizzo nel costruttore e le passa al componente in `jsonSerialize()`. Ha
  `$onlyOnDetail = true` e `$width = '1/3'`: proprietà pubbliche, che una sottoclasse sovrascrive.
- [ApiLinksCard.vue](../../../src/Nova/Cards/ApiLinksCard/resources/js/components/ApiLinksCard.vue):4
  ha «API Links» scritto nel template.
- Quattro card la estendono: `AppApiLinksCard`, `EcTrackApiLinksCard`, `LayerApiLinksCard`,
  `FeatureCollectionApiLinksCard`. Nessuna passa un titolo, perché oggi non si può.
- L'asset: cartella `src/Nova/Cards/ApiLinksCard/`, componente registrato come `api-links-card`
  (`CardServiceProvider.php:16`, `Nova::mix(...)`), compilato in `dist/js/card.js`, tracciato, che
  si rigenera con `npm run prod` nella cartella della card, già fornita delle sue dipendenze.

## Requisiti

- <a id="r1"></a>**R1** — Chi monta la card generica le dà un titolo e un elenco di collegamenti, e
  la card mostra quelli: il titolo non è più deciso dal componente. Un titolo vuoto non disegna
  nessuna intestazione; un titolo assente fa ripiegare il componente su «API Links».
  - Verifica: [LinksCardTest.php](../../../tests/Unit/Nova/LinksCardTest.php) › `mostra il titolo che le viene dato`, `senza titolo non ne dichiara nessuno`, `tiene distinto il titolo vuoto dal titolo assente`
- <a id="r2"></a>**R2** — `ApiLinksCard` resta, estende la generica e porta con sé il titolo «API
  Links». Le quattro card che la estendono oggi non cambiano di una riga, né nel codice né a
  schermo.
  - Verifica: [EcTrackApiLinksCardTest.php](../../../tests/Unit/Nova/EcTrackApiLinksCardTest.php) › `test_one_link_per_active_version`
- <a id="r3"></a>**R3** — Nessun nome esistente cambia: cartella, namespace, componente registrato
  in Nova e classi attuali restano quelli di oggi, perché `ApiLinksCard` è istanziata direttamente
  da sei file di forestas, da cinque del package e da un numero ignoto di file degli altri shard.
  - Verifica: [card.js](../../../src/Nova/Cards/ApiLinksCard/dist/js/card.js) › `api-links-card`

## Rischi

- **Due proprietà `$links` invece di una.** Oggi `ApiLinksCard` promuove `private array $links` nel
  costruttore. Se diventa sottoclasse tenendo la promozione, la classe generica serializza il
  proprio `$links`, che resta vuoto: le card si disegnerebbero con il titolo giusto e **nessun
  collegamento**, senza errori. La proprietà va dichiarata una volta sola, nella generica.
- **Compilato e PHP che si dicono cose diverse.** `dist/js/card.js` è tracciato e si rigenera a mano
  con `npm run prod`: se il PHP cambia e il compilato no, il titolo non arriva al componente. Il
  piano lo tratta come un passo con la sua verifica, non come una conseguenza automatica.
- **Le detail view di tutti gli shard passano da questa card.** `ApiLinksCard` è istanziata da cinque
  file del package, da sei di forestas e da un numero ignoto di file degli altri shard: una
  regressione qui non si vede sulla dashboard, si vede sulle pagine di lavoro quotidiano. È la
  ragione per cui [R3](#r3) vieta di cambiare qualunque nome esistente, e per cui [R2](#r2) chiede
  che le card attuali non cambino di una riga.

## Out of scope

- Tradurre il titolo dentro il package: la traduzione la fa chi monta la card, passando una stringa
  già tradotta.
- Cambiare `$onlyOnDetail` e `$width`: chi vuole la card altrove le sovrascrive nella propria
  sottoclasse. I valori di default restano quelli di oggi.

## Moduli toccati

Previsti:

- `src/Nova/Cards/ApiLinksCard/src/LinksCard.php` — la classe generica, nuova
- `src/Nova/Cards/ApiLinksCard/src/ApiLinksCard.php` — diventa sottoclasse e porta il proprio titolo
- `src/Nova/Cards/ApiLinksCard/resources/js/components/ApiLinksCard.vue` — il titolo preso dalla
  card, con «API Links» come ripiego se la chiave non arriva, e l'intestazione disegnata solo
  quando c'è
- `src/Nova/Cards/ApiLinksCard/dist/js/card.js` e `dist/mix-manifest.json` — il compilato,
  rigenerato
- `tests/Unit/Nova/LinksCardTest.php` — i quattro test della card generica
