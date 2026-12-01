> Ticket: oc:9063
> Overview approvata il 2026-11-30 · impronta `52bed1f22f4c14cd3da974e3dda73a8b981fdef7`

# Notes — Le cinque fotografie diventano cinque allegati distinti (wm-package)

## Modifiche ai requisiti

Nessuna finora.

## Divergenze dal piano, task per task

### Task 1: Le cinque collection nascono nel model

Il test che pina il rischio irreversibile — «tiene fuori dal sentiero pubblicato ogni allegato
dell istruttoria» — nel piano escludeva dal confronto la sola `original_geometry`. In esecuzione
ha dovuto escludere anche la collection `default`, che il modello base registra e che il test ha
fatto emergere al primo giro rosso: non è un allegato del canale, nessuna chiamata la scrive, e
pretenderla in `COLLECTIONS_NOT_COPIED_ON_APPROVAL` avrebbe messo in quell'elenco un nome che non
c'entra con l'istruttoria. Le due esclusioni sono scritte nel test con il loro motivo.

### Task 3: La lettura e la conferma parlano delle cinque fotografie

Il piano elencava sette file di test; ne è servito un ottavo,
`tests/Feature/TrailRegistry/PatchApplicationRequestTest.php`, che oltre alla riga già prevista
(riga 225, `PHOTOS_COLLECTION` nel validatore) conteneva il test «accetta le cinque collection
ammesse e un file», il cui conteggio è ora nove. Il piano lo aveva citato nel «Punto di partenza»
dell'overview ma non nei file del task.

## Bug trovati

Nessuno finora.

## Decisioni

### 2026-11-30 — Il caricamento degli allegati resta in `StoreAttachmentController`
- **Perché:** il ramo comune del controller fa già quello che serve alle fotografie, e il ticket
  toglie codice invece di aggiungerne.
- **Scartato:** spostare il caricamento nel `TrailRegistryService`, proposto dal dev. Sposterebbe
  la scrittura dove sta il resto della logica del dominio, ma per le sole immagini
  reintrodurrebbe l'asimmetria che [R4](overview.md#r4) toglie, e per tutti e nove gli allegati
  sarebbe un refactor fuori dallo scope.
- **Decide:** dev.

### 2026-11-30 — La forma a cinque collection, invece di una sola con il posto scritto nel file
- **Perché:** su cinque collection a file singolo la sostituzione la fa il meccanismo dei media,
  e il limite di cinque è un fatto della struttura.
- **Scartato:** tenere la collection `photos` e marcare ogni file con il suo posto (1…5),
  proposto dal dev per evitare la dimenticanza in `COLLECTIONS_NOT_COPIED_ON_APPROVAL`. Avrebbe
  lasciato tre pezzi di codice dedicati alle sole fotografie: cancellare il file che occupa quel
  posto prima di scrivere il nuovo, contare i posti occupati per la lettura, validare che il
  numero stia fra 1 e 5.
- **Decide:** dev.

### 2026-11-30 — La conferma pretende `photo_1`, non «una qualsiasi delle cinque»
- **Perché:** tiene le fotografie uguali agli altri allegati, dove una collection obbligatoria lo
  è di per sé, senza regole di gruppo in `missingForConfirmation()`.
- **Scartato:** «almeno una fra le cinque», più fedele alla lettera del campo 70 del Format. Un
  client che riempie le collection in ordine non incontra la differenza; in cambio avrebbe
  richiesto di decidere cosa scrivere in `missing.attachments` quando mancano tutte e cinque.
- **Decide:** dev.

### 2026-11-30 — Nessun messaggio d'errore dedicato al vecchio nome `photos`
- **Perché:** la pagina Scramble è il canale con cui si comunica a Engineering ciò che cambia, e
  lì la riga si legge prima di scrivere la chiamata.
- **Scartato:** una regola su misura che nel `422` nominasse le cinque collection nuove: codice
  nato per una sola release, che nessuno poi toglie.
- **Decide:** dev.

## Follow-up

### Il file vecchio cancellato non torna se la transazione fallisce
Su una collection a file singolo, Spatie cancella il file precedente
(`clearMediaCollectionExcept()` → `$media->delete()`) dentro la transazione di
`StoreAttachmentController`, e `discardStoredFile()` (righe 233-251) sa rimuovere solo il file
nuovo. Se la transazione fallisce dopo la scrittura, il database rimette la riga del vecchio
allegato ma il suo file non c'è più: l'istanza resta con un allegato che risponde 404 e che
`missingForConfirmation()` conta come presente, quindi la conferma passa. È un difetto
preesistente di tutti e nove gli allegati; oc:9063 ne aumenta la frequenza perché rende la
sostituzione il modo normale di correggere una fotografia. Risolverlo significa conservare il file
vecchio fino al commit, cioè toccare come il canale scrive tutti gli allegati.
