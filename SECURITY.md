# Sicurezza

## Segnalare una vulnerabilita

Non aprire issue pubbliche con dettagli sfruttabili, credenziali o dati reali.
Contatta privatamente i maintainer del repository indicando versione o commit,
pagina coinvolta, impatto e passaggi minimi di riproduzione senza dati personali.

## Installazione sicura

- HTTPS obbligatorio in produzione.
- Credenziali database solo in variabili d'ambiente o `config/local.php`
  escluso da Git, con permessi minimi.
- Allegati di rendicontazione fuori dalla document root, cartelle `0700`.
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
