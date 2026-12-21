> Ticket: oc:9180
> Overview approvata il 2026-12-18 · impronta `bdc5ad596671aedcac890a810d9f1f607b7cef02`

# Notes — Denominazione non modificabile in istanza

## Modifiche ai requisiti

## Divergenze dal piano, task per task

## Bug trovati

### 2026-12-18 — Il vendor del package nel container non ha `outl1ne/nova-multiselect-field`
Lanciando tutta `tests/Feature/TrailRegistry` (653 verdi), i 19 test di
`ApproveTrailApplicationFieldsTest` falliscono con `Class "Outl1ne\MultiselectField\Multiselect" not
found`: `composer.json` lo richiede, ma `wm-package/vendor` è di aprile 2026 e non lo contiene. Non
dipende da questo lavoro, che non tocca quell'Action; la CI del package installa le dipendenze da
zero. Non ho lanciato `composer install` nel package.

## Decisioni

### 2026-12-18 — Solo le istanze d'ufficio
- **Decide:** dev
- La Denominazione diventa modificabile in Nova solo sulle istanze `office`.
- **Scartato:** anche le istanze `api` in istruttoria: il nome lo consegna lo sportello e fa parte
  della sua pratica; correggerlo da Nova farebbe divergere i due fascicoli. Un'istanza `api` con il
  nome sbagliato in istruttoria si corregge dopo l'approvazione, sull'EcTrack.

### 2026-12-18 — Niente storico del nome
- **Decide:** dev
- Il nome si modifica come gli altri campi del form, senza conservare il valore precedente né
  l'autore.
- **Scartato:** uno storico delle modifiche: oggi non esiste per nessun campo dell'istanza, e
  introdurlo per un bug sarebbe un'infrastruttura nuova.

### 2026-12-18 — Geometria fuori
- **Decide:** dev
- **Scartato:** geometria modificabile in istruttoria: cambierebbe settore e prefisso del codice
  riservato (oc:8571); se servirà, è un ticket a sé.

### 2026-12-18 — Verifica con test e prova a mano su forestas.dev
- **Decide:** dev
- La prova a mano lascia un'istanza «TEST oc:9180» respinta e un codice nel registro di dev:
  accettato.

### 2026-12-18 — Test HTTP verificati togliendo il Field
I test del Task 2 sono stati scritti dopo il Task 1 e sono passati subito: per vedere che
misurano davvero la modifica, ho tolto per un momento la Denominazione da `fieldsForUpdate()` e
i tre test sulle istanze d'ufficio sono falliti; poi il file è stato ripristinato.

## Follow-up

- Aggiornare `wm-package/vendor` nel container `php-forestas` (`composer install` nel package), così
  la cartella `tests/Feature/TrailRegistry` gira tutta in locale.
- Task 4: il commit del puntatore di `wm-package` in forestas e la prova a mano su forestas.dev
  vengono dopo il merge del package.
