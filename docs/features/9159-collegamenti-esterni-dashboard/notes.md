> Ticket: oc:9159
> Overview approvata il 2026-12-16 · impronta `ba57d6d479dd482e9a60e2d2932ed2261078c203`

# Notes — Una card generica di collegamenti

## Modifiche ai requisiti

### 2026-12-16 — l'intestazione della card diventa opzionale
- **Chiede:** dev dello shard, che per la sua card non vuole nessun titolo
- **Cosa si aggiunge a [R1](overview.md#r1):** non basta che il titolo si possa decidere; deve
  potersi anche togliere. Titolo **assente** e titolo **vuoto** ora sono due cose diverse: il primo
  fa ripiegare il componente su «API Links», come prima, il secondo non disegna nessuna
  intestazione (`v-if` nel template). Un test in più tiene i due casi distinti.
- **Perché conta per gli altri shard:** niente cambia per chi non passa il titolo, che è il caso di
  tutte le card esistenti.

## Divergenze dal piano, task per task

Nessuna finora.

## Bug trovati

Nessuno finora.

## Decisioni

### 2026-12-16 — la classe generica nasce accanto, nessun nome cambia
- **Decide:** dev
- **Perché:** `ApiLinksCard` è istanziata direttamente da sei file di forestas, da cinque del
  package e da un numero ignoto di file degli altri shard, che non sono verificabili da qui.
  Rinominare il namespace li romperebbe tutti al primo bump del puntatore, con un `Class not found`
  sulle pagine di dettaglio.
- **Scartato:** rinominare cartella, namespace e componente in `LinksCard` — che era la strada
  consigliata finché si credeva che la card fosse usata solo dalle quattro sottoclassi del package.
  Scartata anche la via di mezzo, cartella rinominata e namespace no, che lascia la mappa PSR-4 a
  puntare a una cartella con un altro nome.
- **Scartato:** rendere configurabile il titolo di `ApiLinksCard` senza creare la generica: cura il
  sintomo e lascia il nome che non corrisponde a quello che la card fa.

## Follow-up

Nessuno finora.
