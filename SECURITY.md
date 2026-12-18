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
