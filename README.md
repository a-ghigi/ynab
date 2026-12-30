# ynab

Importa estratti conto (conto corrente e carta di credito, CSV o XLSX, oppure letti dalla banca con Enable Banking) e li riconcilia con un account [YNAB](https://www.ynab.com) tramite l'[API v1](https://api.ynab.com/v1).

Per ogni movimento del file l'app controlla se è già presente su YNAB. Quelli mancanti vengono proposti per l'inserimento, che avviene solo dopo conferma. Vengono segnalati anche i movimenti presenti su YNAB ma assenti dal file, nello stesso intervallo di date.

Stack: PHP 8.2+, CodeIgniter 4.7, MySQL, PhpSpreadsheet.

## Installazione

```bash
composer install
cp env .env        # poi compilare ynab.token e database.default.*
php spark migrate
php spark auth:create-user tu@example.com   # chiede la password senza mostrarla
php spark serve    # http://localhost:8080
```

Il token si crea in YNAB → *Account Settings* → *Developer Settings* → *Personal Access Token*.

## Uso

1. **Profili**: crea un profilo per ogni formato di file (banca/carta), cioè colonne, formato data, separatori e segno degli importi. Le colonne si indicano per nome d'intestazione, lettera (`A`) o numero (`1`). Con *Prova il profilo su un file* vedi come viene interpretato un file senza toccare YNAB. Con *Ordina e nascondi* scegli l'ordine dei profili nel menu di Importa e nascondi quelli che non usi.
2. **Importa**: scegli profilo, plan (budget) e account YNAB, carica il file e imposta la tolleranza in giorni.
3. **Report**: per ogni movimento vedi se è *già presente*, *mancante* (con checkbox) o *solo su YNAB*. Seleziona i movimenti da inserire, spostare o marcare cleared e approvati e conferma.

### Regole di riconciliazione

- Ogni riga riceve un `import_id` deterministico (`CI4:` + hash). Se un movimento è già stato inserito dall'app, viene riconosciuto in modo esatto. YNAB rifiuta comunque i duplicati con lo stesso `import_id`.
- Altrimenti il match è *stesso importo* + *data entro ± N giorni*. A parità di candidati vince la data più vicina, poi la descrizione più simile. L'abbinamento è 1:1, quindi due movimenti identici nello stesso giorno restano distinti.
- **Account di appoggio** (facoltativo, es. Splitwise): una riga che manca sull'account di destinazione ma corrisponde, con le stesse regole, a una transazione con **flag rosso** dell'account di appoggio non viene creata. Viene proposta per lo *spostamento*: la transazione esistente passa sull'account di destinazione e cambiano solo `account_id` e il flag, che viene tolto (più `cleared` e `approved`, se non lo erano già). Anche i trasferimenti vengono spostati: YNAB li tiene collegati e aggiorna l'altra metà (es. *Da assegnare → Splitwise* diventa *carta → Splitwise*), tranne quelli verso l'account di destinazione stesso. Dopo la conferma l'app verifica nella risposta di YNAB che lo spostamento sia avvenuto.
- **Flag rosso sui movimenti creati** (facoltativo, ricordato per conto bancario e profilo): i movimenti creati ricevono il flag rosso, così un import successivo che usa quell'account come account di appoggio può spostarli. Esempio: PayPal importato nell'account *Da assegnare* con il flag; l'import della carta di credito, con *Da assegnare* come account di appoggio, sposta sulla carta i pagamenti PayPal fatti con la carta, che mantengono beneficiario e categoria. Quelli pagati con il saldo PayPal o con il conto restano in *Da assegnare*.
- **Cleared e approvate**: le transazioni *già presenti* ancora *uncleared* o non approvate su YNAB sono proposte (con checkbox, selezionate di default) per essere marcate *cleared* e approvate, perché l'estratto conto le conferma. Lo stato delle transazioni *reconciled* non viene mai cambiato. Anche qui l'app verifica il nuovo stato nella risposta di YNAB. Per lo stesso motivo i movimenti *creati* nascono già *cleared* e approvati.
- Le righe con data futura non sono inseribili, perché YNAB non le accetta.
- Un movimento mancante con lo stesso importo e una descrizione simile a una transazione non abbinata, datata fino a 7 giorni oltre la tolleranza, è segnalato come *possibile duplicato* e non è selezionato: le carte possono cambiare data e descrizione di una spesa quando la contabilizzano.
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

Sul conto sorgente i movimenti nascono *uncleared* e non approvati, split compresi: li conferma l'import dell'estratto conto di quel conto. Sul conto Splitwise sono *cleared* e approvati, comprese le controparti dei trasferimenti, perché lì l'estratto conto è Splitwise stesso.

Le spese cancellate, quelle che non ti coinvolgono e quelle in una valuta diversa da EUR vengono ignorate. Una spesa risulta *già su YNAB* se una transazione del plan, su qualunque conto, ha `import_id` `SW:{id}` o `Splitwise ({id})` nel memo (anche di uno split). Non c'è match per importo e data, quindi le spese registrate senza l'id Splitwise (a mano o dall'import dell'estratto conto) vengono create di nuovo.

## Banche (Enable Banking)

Legge i movimenti direttamente dal conto (es. Credit Agricole Cariparma) tramite [Enable Banking](https://enablebanking.com), invece di caricare il file.

1. Registra un'applicazione sul Control Panel di Enable Banking e salva la chiave privata `.pem`. In `.env` imposta `enablebanking.appId` e, se la chiave non è `<appId>.pem` nella root del progetto, `enablebanking.keyFile`. L'URL di redirect registrato deve coincidere con `enablebanking.redirectUrl` (default `<baseURL>/banks/callback`).
2. In **Banche** scegli la banca e premi *Collega*: autorizzi l'accesso sul sito della banca (vale fino a 90 giorni) e torni all'app. Se il redirect non raggiunge l'app, incolla l'URL a cui sei stato rimandato in *Il redirect non torna all'app?*. Una sessione già salvata su file (risposta di `POST /sessions`) si carica con `php spark enablebanking:import-session file.json`.
3. In **Importa** scegli *Conto bancario*, il conto, il periodo (default ultimi 90 giorni) e gli account YNAB. Il report e la conferma sono gli stessi dell'import da file. Gli account YNAB scelti diventano i default del conto.

Sono importati solo i movimenti contabilizzati (`BOOK`) in EUR. Data = data contabile (o, se manca, data dell'operazione), con la data valuta come seconda data per il match. Le carte (`CARD`) sono lette un mese di calendario alla volta, una richiesta per mese: Fineco per una carta restituisce solo il mese della data iniziale. La data iniziale proposta per le carte è più vicina (60 giorni), perché i mesi troppo vecchi tornano vuoti. Beneficiario = creditore (uscite) o debitore (entrate), oppure la causale se manca; memo = causale. Quando il consenso scade la pagina Banche lo segnala: basta ricollegare la banca, i conti mantengono le impostazioni.

## API JSON

Gli stessi servizi sono esposti sotto `/api` (pensati per un futuro frontend React):

| Metodo | Path | |
|---|---|---|
| GET | `/api/plans` | plan YNAB |
| GET | `/api/plans/{id}/accounts` | account di un plan |
| GET/POST/PUT/DELETE | `/api/profiles[/{id}]` | profili di import |
| GET | `/api/banks/accounts` | conti collegati con Enable Banking |
| POST | `/api/import/analyze` | multipart: `file`, `profile_id`, `plan_id`, `account_id`, `tolerance`; oppure `bank_account_id`, `date_from`, `date_to`, `plan_id`, `account_id`, `tolerance` |
| GET | `/api/import/{id}` | report di un import |
| POST | `/api/import/{id}/commit` | JSON `{"rows": [index, ...], "move": [index, ...], "clear": [index, ...]}` |
| GET | `/api/runs` | storico |

Le richieste API non-GET devono avere l'header `X-Requested-With: XMLHttpRequest`. Le API non hanno il filtro CSRF e così un sito esterno non può inviarle dal browser.

Le API richiedono l'accesso come le pagine (cookie di sessione o "mantieni l'accesso"); senza rispondono `401`.

## Accesso

Tutte le pagine e le API richiedono l'accesso con email e password. Non c'è una pagina di registrazione: gli utenti si creano dal server.

Tutti gli utenti vedono e modificano gli stessi dati (profili, storico, banche collegate, impostazioni Splitwise) e usano lo stesso account YNAB, Splitwise ed Enable Banking configurato in `.env`. Il login decide solo chi può entrare: crea utenti solo per persone che possono vedere tutto.

```bash
php spark auth:create-user tu@example.com    # nuovo utente
php spark auth:set-password tu@example.com   # nuova password (se l'email non arriva), chiude tutte le sessioni
```

- **Mantieni l'accesso**: un cookie che dura 30 giorni su quel dispositivo. Ad ogni uso il segreto del cookie cambia; se qualcuno usa una copia vecchia del cookie, l'app revoca tutti i cookie di quell'utente.
- **Password dimenticata** (dalla pagina di accesso) e **Account → Inviami il link**: l'app manda per email un link che vale 60 minuti e funziona una volta sola. Dopo il cambio vengono chiuse tutte le sessioni e tutti i "mantieni l'accesso", e arriva un'email di avviso. La risposta è la stessa sia che l'indirizzo esista sia che non esista.
- **Tentativi**: dopo 5 password sbagliate per lo stesso indirizzo dallo stesso IP in 15 minuti, l'accesso è bloccato per il resto dei 15 minuti (20 per IP con qualunque indirizzo, 50 all'ora per indirizzo da qualunque IP). I link di cambio password sono al massimo 3 all'ora per indirizzo.
- Password: almeno 12 caratteri, salvate con Argon2id. Token di sessione, "mantieni l'accesso" e link di reset sono salvati solo come hash.

Limiti, durate e nome dell'app nelle email sono in `app/Config/Auth.php`.

### Email

Le email partono con la configurazione di `Config\Email` (default: la funzione `mail()` di PHP). Mittente: `email.fromEmail`, altrimenti `noreply@` il dominio di `app.baseURL`. Per SMTP:

```ini
email.fromEmail = noreply@example.com
email.protocol = smtp
email.SMTPHost = mail.example.com
email.SMTPUser = noreply@example.com
email.SMTPPass = ...
email.SMTPPort = 465
email.SMTPCrypto = ssl
```

### In produzione

Con HTTPS, in `.env`:

```ini
CI_ENVIRONMENT = production
app.baseURL = 'https://ynab.example.com/'
app.forceGlobalSecureRequests = true   # redirect a HTTPS e header HSTS (1 anno) su ogni risposta
cookie.secure = true                   # cookie di sessione, CSRF e "mantieni l'accesso" solo su HTTPS
```

`app.baseURL` va sempre impostato: i link nelle email sono costruiti da lì, mai dall'header `Host` della richiesta.

## Test

```bash
vendor/bin/phpunit
```
