# ynab

Importa estratti conto (conto corrente e carta di credito, CSV o XLSX) e li riconcilia con un account [YNAB](https://www.ynab.com) tramite l'[API v1](https://api.ynab.com/v1).

Per ogni movimento del file l'app controlla se è già presente su YNAB. Quelli mancanti vengono proposti per l'inserimento, che avviene solo dopo conferma. Vengono segnalati anche i movimenti presenti su YNAB ma assenti dal file, nello stesso intervallo di date.

Stack: PHP 8.2+, CodeIgniter 4.7, MySQL, PhpSpreadsheet.

## Installazione

```bash
composer install
cp env .env        # poi compilare ynab.token e database.default.*
php spark migrate
php spark serve    # http://localhost:8080
```

Il token si crea in YNAB → *Account Settings* → *Developer Settings* → *Personal Access Token*.

## Uso

1. **Profili**: crea un profilo per ogni formato di file (banca/carta), cioè colonne, formato data, separatori e segno degli importi. Le colonne si indicano per nome d'intestazione, lettera (`A`) o numero (`1`). Con *Prova il profilo su un file* vedi come viene interpretato un file senza toccare YNAB.
2. **Importa**: scegli profilo, plan (budget) e account YNAB, carica il file e imposta la tolleranza in giorni.
3. **Report**: per ogni movimento vedi se è *già presente*, *mancante* (con checkbox) o *solo su YNAB*. Seleziona i movimenti da inserire, spostare o marcare cleared e approvati e conferma.

### Regole di riconciliazione

- Ogni riga riceve un `import_id` deterministico (`CI4:` + hash). Se un movimento è già stato inserito dall'app, viene riconosciuto in modo esatto. YNAB rifiuta comunque i duplicati con lo stesso `import_id`.
- Altrimenti il match è *stesso importo* + *data entro ± N giorni*. A parità di candidati vince la data più vicina, poi la descrizione più simile. L'abbinamento è 1:1, quindi due movimenti identici nello stesso giorno restano distinti.
- **Account di appoggio** (facoltativo, es. Splitwise): una riga che manca sull'account di destinazione ma corrisponde, con le stesse regole, a una transazione con **flag rosso** dell'account di appoggio non viene creata. Viene proposta per lo *spostamento*: la transazione esistente passa sull'account di destinazione e cambia solo `account_id` (più `cleared` e `approved`, se non lo erano già). I trasferimenti non vengono mai spostati. Dopo la conferma l'app verifica nella risposta di YNAB che lo spostamento sia avvenuto.
- **Cleared e approvate**: le transazioni *già presenti* ancora *uncleared* o non approvate su YNAB sono proposte (con checkbox, selezionate di default) per essere marcate *cleared* e approvate, perché l'estratto conto le conferma. Lo stato delle transazioni *reconciled* non viene mai cambiato. Anche qui l'app verifica il nuovo stato nella risposta di YNAB.
- Le righe con data futura non sono inseribili, perché YNAB non le accetta.
- *Solo su YNAB* elenca le transazioni non abbinate con data tra la prima e l'ultima del file. Sono solo segnalate, l'app non le elimina.

## Splitwise

Importa su YNAB le spese dei gruppi [Splitwise](https://www.splitwise.com) scelti, con le [API v3.0](https://dev.splitwise.com/).

1. Crea un'app su [secure.splitwise.com/apps](https://secure.splitwise.com/apps) e metti la sua API key in `.env` (`splitwise.apiKey = ...`).
2. In **Splitwise → modifica** scegli il plan, il *conto sorgente* (da cui paghi), il *conto Splitwise* (crediti e debiti verso gli altri) e i gruppi.
3. In **Splitwise** scegli da che giorno leggere le spese e analizza. Il giorno si riferisce a quando la spesa è stata inserita o modificata su Splitwise, non alla sua data, così non si perdono le spese inserite in ritardo. Di default è il giorno dell'ultima analisi. Il report mostra le spese *da creare* (con checkbox) e quelle *già su YNAB*. Conferma per crearle.

Ogni spesa diventa uno o più movimenti con data della spesa (fuso Europe/Rome), beneficiario uguale alla descrizione Splitwise, **flag rosso** e memo `Splitwise (id) - Io,Altro - Pagato: io,altri - Dovuto: io,altri`. Il secondo nome è quello dell'altro membro se il gruppo ne ha due, altrimenti `altri`. Con P = quanto ho pagato e Q = la mia quota:

| Caso | Movimenti |
|---|---|
| P = Q | una riga sul conto sorgente, −P |
| P > Q > 0 | una riga sul conto sorgente, −P, divisa in −Q (senza categoria) e −(P−Q) trasferito al conto Splitwise |
| P > Q = 0 | un trasferimento di −P dal conto sorgente al conto Splitwise |
| 0 < P < Q | −P sul conto sorgente e −(Q−P) sul conto Splitwise |
| P = 0 | −Q sul conto Splitwise |
| rimborso | trasferimento fra conto Splitwise e conto sorgente (+ se ricevuto, − se pagato) |

Le spese cancellate, quelle che non ti coinvolgono e quelle in una valuta diversa da EUR vengono ignorate. Una spesa risulta *già su YNAB* se una transazione del plan, su qualunque conto, ha `import_id` `SW:{id}` o `Splitwise ({id})` nel memo (anche di uno split). Non c'è match per importo e data, quindi le spese registrate senza l'id Splitwise (a mano o dall'import dell'estratto conto) vengono create di nuovo.

## API JSON

Gli stessi servizi sono esposti sotto `/api` (pensati per un futuro frontend React):

| Metodo | Path | |
|---|---|---|
| GET | `/api/plans` | plan YNAB |
| GET | `/api/plans/{id}/accounts` | account di un plan |
| GET/POST/PUT/DELETE | `/api/profiles[/{id}]` | profili di import |
| POST | `/api/import/analyze` | multipart: `file`, `profile_id`, `plan_id`, `account_id`, `tolerance` |
| GET | `/api/import/{id}` | report di un import |
| POST | `/api/import/{id}/commit` | JSON `{"rows": [index, ...], "move": [index, ...], "clear": [index, ...]}` |
| GET | `/api/runs` | storico |

Le richieste API non-GET devono avere l'header `X-Requested-With: XMLHttpRequest`. Le API non hanno il filtro CSRF e così un sito esterno non può inviarle dal browser.

L'app non ha login: è pensata per uso personale in locale o in una rete fidata.

## Test

```bash
vendor/bin/phpunit
```
