> Ticket: oc:9159
> Overview approvata il 2026-12-16 · impronta `ba57d6d479dd482e9a60e2d2932ed2261078c203`

# Notes — Una card generica di collegamenti

## Modifiche ai requisiti

### 2026-12-16 — il titolo si può anche togliere
- **Requisito:** [R1](overview.md#r1)
- **Effetto:** modificato
- **Decide:** dev dello shard, che per la sua card non vuole nessun titolo
- **Testo nuovo:**
  > Chi monta la card generica le dà un titolo e un elenco di collegamenti, e la card mostra
  > quelli: il titolo non è più deciso dal componente. Un titolo vuoto non disegna nessuna
  > intestazione; un titolo assente fa ripiegare il componente su «API Links».

  Non basta che il titolo si possa decidere: deve potersi anche togliere. Titolo assente e titolo
  vuoto diventano due casi distinti, con l'intestazione disegnata solo quando c'è (`v-if`). Per chi
  il titolo non lo passa — tutte le card esistenti — non cambia niente.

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
