> Ticket: oc:9062
> Overview approvata il 2026-11-30 · impronta `300d832ac85277c349d30f3e94245ace75d17461`

# Notes — Annullamento dell'istanza dal canale SUS (package)

## Modifiche ai requisiti

Nessuna finora.

## Divergenze dal piano, task per task

### Task 5: Cosa dicono i rifiuti su una domanda annullata

I tre test dei messaggi sono finiti in `CancelApplicationEndpointTest` invece che nei file delle
rispettive chiamate: per arrivare a una domanda annullata serve la rotta di annullamento, e
registrarla in tre file in più sarebbe stato peggio che tenerli insieme.

Il piano prevedeva inoltre di sostituire un testo. In realtà la guardia della patch restituisce un
esito, `['closed', false]`, che solo più tardi diventa il messaggio: è stato aggiunto un esito
`'cancelled'` accanto a quello esistente, in entrambe le guardie, e un ramo che lo traduce in
risposta. Era previsto nel «Punto di partenza» dell'overview, non nei passi del task.

### Task 7: Nova e la lettura dello stato

Il test del campo Nova è stato scritto dopo la modifica, non prima. Per non lasciarlo senza prova,
il RED è stato verificato a posteriori: rimesso il `canSee` legato al solo `Rejected`, il test
fallisce; ripristinata la versione nuova, passa.

## Bug trovati

Nessuno finora.

## Decisioni

### 2026-11-30 — La lettura di una domanda annullata risponde `200`, non `404`
- **Perché:** il 19/11/2026 Alessio Piccioli aveva comunicato a Engineering che un identificatore
  annullato «risponderà 404 come se non esistesse». Il dev ha deciso diversamente: il `404` serve a
  non rivelare l'esistenza di una risorsa a chi non ha diritto di saperlo, e il SUS quell'id lo
  conosce già perché gliel'ha dato il Catasto. La lettura è inoltre l'unico strumento di
  riconciliazione del SUS dopo un timeout.
- **Scartato:** `404` in lettura, e `410 Gone` come via di mezzo — porta il significato giusto ma
  non lo stato, quindi non serve a riconciliare.
- **Da fare:** la differenza va comunicata a Engineering nella pagina delle API; è a loro
  vantaggio, non una restrizione.

### 2026-11-30 — La motivazione di chiusura è una colonna sola, `closure_reason`
- **Perché:** proposta del dev. `rejected` e `cancelled` non possono mai coesistere, e chi ha
  deciso lo dice già lo stato: due colonne sarebbero una sola con un nome sbagliato.
- **Scartato:** una colonna `cancellation_reason` accanto a `rejection_reason`; e la variante
  «colonna rinominata in DB, chiave vecchia nell'API», che avrebbe dato due nomi allo stesso dato.
- **Conseguenza:** il lavoro tocca anche il rigetto, che oggi funziona. Per questo [R7](overview.md#r7)
  è un requisito a sé e non un dettaglio dell'annullamento.

### 2026-11-30 — L'allineamento dei database esistenti si fa a mano
- **Perché:** lo stub della create esce subito su un database che ha già la tabella
  (`Schema::hasTable`), e forestas ne ha una copia pubblicata identica. È la stessa situazione di
  oc:8567, e la procedura del repo è l'`ALTER` a mano. Il dev lo segnala nel tag come passo da
  fare.
- **Scartato:** una migration di `ALTER` nel package — resterebbe a girare a vuoto su ogni shard, e
  va contro la regola «niente migration aggiuntive, si modifica la create».

### 2026-11-30 — Il nome dello stato e la forma della rotta
- **Perché:** `cancelled` copre i tre casi del SUS (ritiro, non procedibilità, esito negativo
  dell'istruttoria) senza mentire su nessuno, ed è la parola che Engineering ha già usato nei propri
  quesiti. La rotta è `POST /trail-applications/{application}/cancel`, stesso schema della conferma.
- **Scartato:** `withdrawn` (copre solo il ritiro) e `closed` (non distingue da `approved` e
  `rejected`); `DELETE /trail-applications/{id}`, già escluso in call il 19/11 perché la risorsa
  non viene cancellata.

## Follow-up

- **Chiedere a Engineering se riusano il `reference`** quando una pratica ritirata viene
  ripresentata. Se sì, la scelta di tenerlo occupato va rivista prima del go-live, e non esiste un
  rimedio applicativo: il vincolo `unique` è nel database.
- **La conservazione dei dati di una pratica annullata** resta una decisione di Forestas, rimandata
  in call il 19/11/2026 e mai ripresa. Il dev, il 30/11, ha confermato che per ora va bene così.
