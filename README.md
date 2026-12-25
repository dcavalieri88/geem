# GEEM Hub

GEEM Hub e una piattaforma operativa web multitenant, gratuita e open source,
per comitati territoriali di soccorso e assistenza. Ogni Comitato lavora nel
proprio spazio isolato; l'Amministrazione Generale puo gestire l'intera
installazione e selezionare il Comitato su cui operare.

## Funzioni principali

- Dashboard operativa e rubrica urgenze per Comitato.
- Eventi, brogliaccio, squadre, volontari, pasti e pernottamenti.
- Mezzi, radio, tracciamento squadre e mappa.
- Magazzino, seriali, DDT, rientri, manutenzioni e rettifiche.
- Censimento popolazione e strutture di accoglienza.
- Posto Medico Avanzato (PMA), diario clinico e prescrizioni.
- PMA Fase 3: evacuazioni append-only, handover SBAR/radio, logistica con ledger, registro comunicazioni, moduli cartacei numerati con QR non sensibile e trascrizione differita verificata. Nessuna cache browser di dati clinici: offline si usa il pacchetto cartaceo.
- PMA Fase 4: braccialetto paziente con codice pubblico non sequenziale e QR con solo token opaco (hash in database, ristampa sostitutiva, scansione camera/manuale dopo login e conferma triage/area), allegati clinici privati fuori webroot con hash e archiviazione non cancellazione, export controllato FHIR R4/CSV/XML/PDF con minimizzazione e audit, import solo validazione e API read-only con token scoped evento/tenant, scadenza, revoca, rate limit e audit. Integrazioni solo predisposte: nessuna connessione a ospedali, AREU o Gaia, webhook disattivati e nessun invio automatico.
- Rendicontazione ordinaria ed eventi, donazioni, budget, allegati privati,
  grafici ed esportazioni CSV/PDF.
- Benefici di legge artt. 39/40 D.Lgs 1/2018: atti di attivazione,
  presenze con contatori indicativi dei limiti di giornate (30/90, 60/180
  con emergenza nazionale o estensione autorizzata, 10/30 per formazione e
  attivita' assimilate), pratiche di rimborso datore di lavoro, lavoratore
  autonomo (tetto giornaliero come parametro datato) e organizzazione,
  spese con categorie e autorizzazioni preventive, allegati privati fuori
  webroot, attestato nominativo PDF, fascicolo pratica ZIP, scadenze e
  collegamento ai movimenti di rendicontazione. I dati lavoro in rubrica
  volontari sono visibili e modificabili solo da responsabili e
  amministratori e restano fuori dalle esportazioni della rubrica. Il modulo
  registra attivazioni e prepara documenti: non dichiara che il beneficio
  spetti.
- Identita Comitato: loghi caricati dall'admin locale, intestazione fiscale e
  PDF personalizzati con i dati del Comitato proprietario.
- Utenti e ruoli: Amministratore, Responsabile emergenze, Operatore e Sola
  lettura. Gli admin Comitato restano bloccati nel proprio Comitato; solo il
  super admin puo cambiare Comitato.
- Audit, archivio recuperabile e ricerca con filtri e paginazione.
- Menu con sottomenu Operativita, Amministrazione e Account.
- Autenticazione a due fattori TOTP facoltativa: QR generato localmente e
  mostrato a video, scadenza configurazione 5 minuti con conto alla rovescia,
  8 codici di recupero monouso, link ufficiali Google/Microsoft Authenticator
  e azzeramento 2FA da Gestione Utenti.
- Reset password manuale: l'amministratore genera da Gestione Utenti un link
  monouso valido 30 minuti, lo copia dal popup e lo consegna all'utente con
  un canale sicuro. Nessuna pagina SMTP, invio email o richiesta pubblica di
  reset e esposta.
- Upload protetti senza antivirus: quarantena privata fuori document root,
  controllo magic bytes/MIME reale ed estensione coerente, immagini
  decodificate e ricodificate senza metadati, PDF con JavaScript/azioni/file
  incorporati rifiutati, CSV/JSON validati e limitati, nomi casuali, hash
  SHA-256 e audit di accettazione/rifiuto.

## Requisiti

- PHP 8.2 o superiore con estensioni `pdo_mysql`, `mbstring`, `fileinfo`,
  `json`, `curl`, `dom`, `zip` e `gd` (necessaria per sanitizzare gli upload immagine); `exif` consigliata per correggere l'orientamento JPG.
- MySQL 8 oppure MariaDB 10.6 o superiore.
- Server web Apache o Nginx con HTTPS. Su Apache e fornito `.htaccess`.
- TCPDF per i PDF: vedi `libs/tcpdf/README.md`.
- Cartella scrivibile `assets/image/comitati/` per i loghi caricati.
- Estensione PHP `sodium` consigliata per cifrare i segreti TOTP; in assenza
  viene usato AES-256-GCM tramite OpenSSL.
- Cartella privata fuori dalla document root per chiave TOTP, quarantena
  upload e allegati di rendicontazione. `GEEM_PRIVATE_DIR`, se impostata,
  contiene chiave TOTP e `upload-quarantine`; altrimenti la quarantena usa
  `geem-hub-upload-quarantine` tre livelli sopra la cartella applicativa.
  Gli allegati usano `geemt-rendicontazione-allegati` tre livelli sopra la
  cartella applicativa. Gli allegati clinici PMA usano
  `geemt-pma-allegati/comitato-{id}` fuori webroot, con nome casuale e hash
  SHA-256 riverificato a ogni anteprima/download. Verificare permessi `0700` e che nessuna cartella
  privata sia raggiungibile via web.

## Installazione

1. Clona o copia il repository nella cartella pubblica dell'applicazione.
2. Crea un database MySQL vuoto e un utente dedicato con permessi solo su quel
   database.
3. Importa lo schema:

   ```bash
   mysql -u geem_hub -p geem_hub < database/schema.sql
   ```

4. Configura le credenziali con variabili d'ambiente:

   ```bash
   export GEEM_DB_HOST=localhost
   export GEEM_DB_PORT=3306
   export GEEM_DB_NAME=geem_hub
   export GEEM_DB_USER=geem_hub
   export GEEM_DB_PASSWORD='password-lunga-e-casuale'
   export GEEM_SALA_TELEFONO='+390000000000' # opzionale, pulsanti chiamata/WhatsApp squadre
   export GEEM_PRIVATE_DIR='/percorso/privato/geem-hub-private' # opzionale, chiave TOTP e quarantena upload fuori document root
   export GEEM_PUBLIC_BASE_URL='https://example.org/geem-hub' # consigliata, base pubblica per i link reset generati dall'admin
   ```

   In alternativa copia `config/local.example.php` in `config/local.php` e
   compilalo sul server. `config/local.php` e escluso da Git e non va mai
   pubblicato.

5. Installa TCPDF in `libs/tcpdf/` come indicato in `libs/tcpdf/README.md`.
6. Rendi scrivibile dal server web solo `assets/image/comitati/` e prepara la
   cartella privata degli allegati fuori dalla document root.
7. Crea il primo super admin da riga di comando:

   ```bash
   GEEM_ADMIN_USERNAME=admin \
   GEEM_ADMIN_PASSWORD='password-lunga-e-casuale' \
   GEEM_ADMIN_NAME='Amministratore' \
   GEEM_ADMIN_SURNAME='Generale' \
   GEEM_ADMIN_EMAIL='admin@example.org' \
   php tools/create-super-admin.php
   ```

8. Accedi da `login.php`, seleziona **Amministrazione Generale (Super Admin)**,
   crea i Comitati e i rispettivi admin. Ogni admin Comitato potra poi caricare
   loghi e intestazione fiscale da **Identita Comitato**.

## Sicurezza

- Servi l'applicazione solo via HTTPS.
- Non committare mai `config/local.php`, dump, log, upload o allegati.
- Tieni database, allegati privati e backup fuori dalla document root.
- Politica password: minimo 12 caratteri, passphrase lunga e unica, divieto
  parole prevedibili/username e riuso ultime 5 password. Nessuna scadenza
  periodica: cambio obbligatorio al primo accesso, dopo reset amministratore
  o in caso di compromissione/sospetto. Blocco tentativi e audit attivi.
- Reset password solo manuale: link casuale monouso di 30 minuti generato da
  un amministratore autorizzato, mostrato una sola volta in popup con pulsante
  copia, salvato nel database solo come hash e registrato in audit senza il
  link. Un nuovo link invalida i precedenti; dopo il reset le sessioni
  esistenti vengono invalidate e la 2FA eventualmente attiva resta richiesta.
  Imposta `GEEM_PUBLIC_BASE_URL` con l'URL HTTPS pubblico dell'applicazione
  per evitare di derivare host e percorso dalla richiesta corrente.
- TOTP facoltativo per ogni utente e fortemente consigliato ad amministratori
  e super admin. Il QR di configurazione scade dopo 5 minuti; i codici di
  recupero sono mostrati una sola volta e salvati come hash. La chiave di
  cifratura TOTP sta in `GEEM_PRIVATE_DIR` o, in assenza, in
  `geem-hub-private/totp.key` tre livelli sopra la cartella applicativa:
  proteggila con permessi `0600`, includila nei backup cifrati e non
  pubblicarla mai. Senza chiave i segreti TOTP esistenti non sono recuperabili.
- Upload: ogni file passa prima in quarantena privata fuori document root
  con nome casuale e permessi restrittivi. Il controllo verifica dimensione
  reale, estensione, magic bytes e MIME; le immagini vengono decodificate e
  ricodificate rimuovendo metadati/EXIF, i PDF devono avere struttura valida
  e non contenere JavaScript, azioni automatiche, file incorporati o
  cifratura, CSV/JSON hanno limiti di dimensione e struttura. Hash SHA-256
  e audit registrano accettazione/rifiuto senza contenuti. Questa e
  validazione strutturale e sanitizzazione, non scansione antivirus: per una
  protezione antimalware completa integra ClamAV o un servizio equivalente.
- Aggiorna PHP, MySQL/MariaDB e TCPDF; fai backup cifrati e prova il ripristino.
- Prima di un uso reale con dati personali o sanitari, completa valutazione
  privacy, ruoli, conservazione, registro trattamenti e procedure di accesso.
  GEEM Hub non sostituisce le procedure dell'organizzazione che lo installa.
- Segnalazioni di sicurezza: vedi `SECURITY.md`.

## Servizi esterni opzionali

Alcune viste caricano librerie e mappe da CDN e servizi pubblici: Bootstrap
Icons, Leaflet, OpenStreetMap/Nominatim, Open-Meteo e link a Google Maps o
WhatsApp. Chi installa GEEM Hub deve verificarne termini, privacy e
disponibilita, oppure sostituirli con copie locali. Vedi `NOTICE.md`.

## Licenza

GEEM Hub e distribuito con licenza **GNU Affero General Public License v3.0
only** (`AGPL-3.0-only`). Il testo completo e in `LICENSE`.

Chi modifica GEEM Hub e lo offre come servizio tramite rete deve offrire agli
utenti remoti il codice sorgente corrispondente della versione modificata,
come richiesto dalla sezione 13 della AGPL.

Dipendenze e servizi di terze parti restano soggetti alle rispettive licenze e
condizioni: vedi `NOTICE.md`.

## Nome, logo e servizi a pagamento

Il codice è distribuito con licenza GNU AGPL v3. Nome e logo GEEM e GEEM Hub
non sono concessi in licenza dalla AGPL: consulta `TRADEMARK.md`.

La AGPL non vieta servizi a pagamento di installazione, hosting, assistenza,
formazione o personalizzazione. Chi offre in rete una versione modificata deve
però rispettare la AGPL, rendere disponibile il codice sorgente corrispondente
e non presentare il proprio servizio come ufficiale o approvato dal progetto
GEEM senza autorizzazione scritta.

- Sessioni amministratore/super admin: timeout inattivita 30 minuti, durata massima 8 ore e avviso visivo negli ultimi 5 minuti; altri ruoli invariati.
- Audit protetto: log non modificabili/eliminabili da interfaccia, hash a catena sui nuovi record, esportazione JSON firmata HMAC-SHA256 con chiave privata fuori document root e verifica firma/catena da Log attivita, con scope Comitato per admin locali.

## Sincronizzazione bidirezionale con GEEM singolo

GEEM Hub puo' allinearsi in entrambe le direzioni con un'installazione GEEM
singola per un tenant configurato, cosi' un accesso effettuato sul sistema
sbagliato non crea divergenze permanenti.

- Identita' stabile per UUID su ogni record operativo, hash canonico con
  riferimenti tradotti per UUID e stato di sincronizzazione per lato.
- Le modifiche simultanee sullo stesso record non vengono sovrascritte:
  finiscono in un registro conflitti risolvibile dal super admin.
- Cancellazioni propagate con tombstone; archiviazioni sincronizzate come
  normale campo. Allegati rendicontazione trasferiti con verifica SHA-256.
- Utenti, password e 2FA non vengono sincronizzati; i riferimenti utente
  viaggiano come username e vengono rimappati localmente.
- Anteprima dry-run senza scritture, backup JSON automatico prima di ogni
  applicazione, registro delle esecuzioni e idempotenza.

Configurazione: token condiviso in `sync-token.txt` nella cartella privata
fuori document root (oppure `GEEM_SYNC_TOKEN_FILE`), URL del peer in
`GEEM_SYNC_PEER_URL` o `sync-peer.txt`, tenant in `sync-tenant.txt` o
`GEEM_SYNC_TENANT_NAME`. Il cron notturno chiama
`sync_import.php?mode=both-apply&trigger=cron` con header `X-Sync-Token`.

## Multi-organizzazione

GEEM Hub supporta profili tenant separati per Croce Rossa (rosso/bianco), Protezione Civile (blu/giallo), ANPAS (arancione/bianco) e Misericordie (celeste/giallo) nello stesso database. Il modulo PMA è attivo per Croce Rossa, ANPAS e Misericordie e bloccato lato server per Protezione Civile. Nel form pubblico il richiedente sceglie username e password amministratore: la password è salvata solo come hash, non è recuperabile e diventa attiva solo dopo approvazione manuale del super admin; in caso di rifiuto o sospensione prima dell'attivazione l'hash viene eliminato. Nessuna email automatica viene inviata. Configura l'indirizzo di supporto della tua installazione prima dell'uso pubblico.
## PWA

GEEM Hub è installabile come PWA separata. Il service worker mette in cache solo asset statici pubblici in allowlist e la pagina offline generica: non salva HTML autenticato, API, POST, export, allegati o dati operativi. Le icone PNG in `assets/pwa/` vanno distribuite con il pacchetto.
