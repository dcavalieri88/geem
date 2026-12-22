# Sicurezza

## Segnalare una vulnerabilita

Non aprire issue pubbliche con dettagli sfruttabili, credenziali o dati reali.
Contatta privatamente i maintainer del repository indicando versione o commit,
pagina coinvolta, impatto e passaggi minimi di riproduzione senza dati personali.

## Installazione sicura

- HTTPS obbligatorio in produzione.
- Credenziali database solo in variabili d'ambiente o `config/local.php`
  escluso da Git, con permessi minimi.
- Allegati di rendicontazione e quarantena upload fuori dalla document
  root, cartelle `0700`, file privati `0600`.
- Solo `assets/image/comitati/` deve essere scrivibile dal server web.
- Backup cifrati, fuori dal server applicativo, con ripristino provato.
- Aggiornamenti regolari di PHP, database, server web e TCPDF.

## Password e autenticazione a due fattori

- Password minimo 12 caratteri, passphrase lunga e unica, niente parole
  prevedibili o username, divieto riuso ultime 5 password.
- Nessuna scadenza periodica. Cambio obbligatorio al primo accesso, dopo
  reset amministratore e quando l'amministratore forza il cambio per
  compromissione o sospetto.
- Reset password esclusivamente manuale: un amministratore autorizzato genera
  da Gestione Utenti un link monouso valido 30 minuti, mostrato una sola volta
  in popup con pulsante copia e consegnato all'utente con un canale sicuro.
  Nel database resta solo l'hash del token; audit registra generazione,
  limitazioni e completamento senza includere link o token. Un nuovo link
  invalida i precedenti, il completamento invalida le sessioni esistenti e la
  2FA eventualmente attiva non viene aggirata. Non sono esposte pagina SMTP,
  invio email o richiesta pubblica di reset. Configura
  `GEEM_PUBLIC_BASE_URL` con la base HTTPS pubblica dell'applicazione.
- TOTP facoltativo compatibile Google Authenticator, Microsoft Authenticator
  e altre app RFC 6238. QR generato localmente, scadenza configurazione
  5 minuti con conto alla rovescia, segreto cifrato a riposo.
- 8 codici di recupero monouso mostrati una sola volta e salvati come hash.
  L'amministratore puo azzerare la 2FA di un altro utente da Gestione Utenti;
  nessuno azzera la propria da quella pagina. Per admin unico o super admin
  senza codici serve procedura di emergenza lato server, senza bypass web.
- Chiave TOTP fuori document root (`GEEM_PRIVATE_DIR` o cartella privata
  predefinita), permessi `0600`, backup cifrato e accesso minimo.

## Upload

- Tutti gli upload utente passano da `classes/UploadSecurity.php`: allegati
  rendicontazione, loghi Comitato/secondario e import CSV/JSON.
- Il file viene spostato in quarantena privata fuori document root con nome
  casuale prima della validazione; solo il file validato/sanitizzato viene
  promosso alla destinazione.
- Controlli: errore upload, dimensione reale e limite, estensione coerente,
  magic bytes, MIME reale e hash SHA-256.
- Immagini JPG/PNG/WEBP: decodifica, limiti dimensioni/pixel e ricodifica con
  GD, rimuovendo metadati/EXIF e correggendo l'orientamento JPG se `exif` e
  disponibile. Loghi nuovi con nome casuale; il vecchio logo viene eliminato
  solo dopo salvataggio riuscito.
- PDF: header, EOF, `startxref` e xref obbligatori; rifiuto di JavaScript,
  OpenAction/azioni automatiche, launch, file incorporati, XFA, RichMedia,
  contenuti multimediali attivi e PDF cifrati, anche negli stream compressi
  con limite anti decompression bomb.
- CSV/JSON: contenuto testuale, massimo 5 MB, limiti righe/colonne/celle CSV
  e profondita JSON; audit di accettazione/rifiuto senza includere contenuti.
- Limite residuo: senza ClamAV o equivalente non e una scansione antivirus
  completa, ma validazione strutturale e sanitizzazione. In ambienti con
  requisiti antimalware, aggiungere scansione in quarantena prima della
  promozione del file.

## Sessioni e audit protetto

- Admin e super admin: inattivita massima 30 minuti, sessione massima 8 ore, avviso negli ultimi 5 minuti. Altri ruoli: limiti esistenti invariati.
- Audit append-only da interfaccia/API: nessuna funzione di modifica o eliminazione log. I nuovi record includono `prev_hash` e `record_hash` SHA-256 a catena.
- Esportazione audit JSON firmata HMAC-SHA256; chiave `audit-signing.key` fuori document root (`GEEM_PRIVATE_DIR` o cartella privata predefinita), permessi `0600`. La verifica ricontrolla firma, conteggio, hash finale e catena record.
- Scope: admin Comitato esporta solo il proprio Comitato; super admin in Amministrazione Generale puo esportare lo scope generale o il Comitato selezionato.

## Sincronizzazione bidirezionale

Gli endpoint `sync_export.php` e `sync_import.php` richiedono un token
condiviso conservato fuori dalla document root e confrontato con
`hash_equals`. Lo snapshot contiene dati operativi e allegati del solo
tenant configurato: va trasmesso esclusivamente via HTTPS. Password, segreti
TOTP, token di sessione e token GPS non vengono mai sincronizzati. I
conflitti non vengono risolti automaticamente: restano nel registro
`sync_conflicts` finche' un amministratore non sceglie la versione valida.

## Multi-organizzazione

GEEM Hub supporta profili tenant separati per Croce Rossa (rosso/bianco), Protezione Civile (blu/giallo), ANPAS (arancione/bianco) e Misericordie (celeste/giallo) nello stesso database. Il modulo PMA è attivo per Croce Rossa, ANPAS e Misericordie e bloccato lato server per Protezione Civile. Nel form pubblico il richiedente sceglie username e password amministratore: la password è salvata solo come hash, non è recuperabile e diventa attiva solo dopo approvazione manuale del super admin; in caso di rifiuto o sospensione prima dell'attivazione l'hash viene eliminato. Nessuna email automatica viene inviata. Configura l'indirizzo di supporto della tua installazione prima dell'uso pubblico.
## PWA e cache

La PWA non usa cache per dati sensibili: navigazioni network-first con fallback offline generico, cache limitata ad asset statici pubblici versionati. Login, sessioni, API/PHP, POST, PDF/export e allegati non vengono mai salvati dal service worker.

## PMA Fase 4: braccialetti, allegati e integrazioni predisposte

- Il QR braccialetto contiene solo un token opaco nel fragment URL; in
  database resta solo l'hash SHA-256. Codice pubblico non sequenziale e
  senza dati clinici o identita. Apertura scheda solo dopo login, ruolo
  clinico, tenant/evento corretti e conferma visiva codice/triage/area.
  Ristampa sostitutiva: il nuovo token revoca il precedente.
- Allegati PMA fuori webroot (`geemt-pma-allegati/comitato-{id}`), upload
  con quarantena, magic bytes/MIME, immagini ricodificate senza EXIF, PDF
  attivi rifiutati, hash SHA-256, quote, viewer negato e archiviazione
  append-only senza cancellazione. Download archiviati solo responsabile.
- Export FHIR R4/CSV/XML/PDF richiede finalita e base giuridica/operativa,
  supporta minimizzazione ed e registrato con hash contenuto. Import
  FHIR/CSV/XML solo validazione locale: nessuna scrittura clinica senza
  accordo formale e mapping approvato.
- API PMA solo GET read-only con Bearer token scoped per evento/tenant,
  scope separati aggregato/pazienti/clinico/FHIR, scadenza, revoca, rate
  limit e audit con IP hashato. Token API e log accessi sono locali e non
  vengono sincronizzati. Webhook sempre disattivati in questa fase.
- Nessuna connessione esterna, credenziale o invio automatico verso
  ospedali, AREU o Gaia e incluso. Qualsiasi integrazione reale richiede
  autorizzazione, accordo formale, base giuridica e mapping approvato.
