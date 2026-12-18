# NOTICE - dipendenze e servizi di terze parti

GEEM Hub e distribuito con licenza GNU AGPL v3.0 only. Le componenti seguenti
non sono incluse nel repository, salvo dove indicato, e restano soggette alle
rispettive licenze e condizioni.

## Librerie da installare

- **TCPDF** - generazione PDF. Licenza GNU LGPL v3. Da installare in
  `libs/tcpdf/`; vedi `libs/tcpdf/README.md`. Non ridistribuire una copia
  modificata senza rispettare la LGPL e mantenere le note di copyright.

## Librerie caricate da CDN

- **Bootstrap Icons 1.11.3** - icone. Licenza MIT. Caricata da jsDelivr in
  alcune pagine.
- **Leaflet 1.9.4** - mappe interattive. Licenza BSD 2-Clause. Caricata da
  unpkg nelle pagine di tracciamento e mappa.

Chi preferisce un'installazione senza CDN puo scaricare le versioni indicate,
verificarne integrita e licenze, e servirle localmente aggiornando i riferimenti
nelle pagine.

## Servizi e dati esterni

- **OpenStreetMap** - tile cartografiche. Dati © OpenStreetMap contributors,
  licenza ODbL; uso delle tile soggetto alla Tile Usage Policy.
- **Nominatim** - geocoding. Servizio OpenStreetMap soggetto alla relativa
  Usage Policy; per volumi rilevanti usare un'istanza propria o un fornitore
  dedicato.
- **Open-Meteo** - dati meteo in dashboard. Verificare termini e attribuzione
  vigenti prima dell'uso in produzione.
- **Google Maps** e **WhatsApp** - solo link di uscita generati dall'applicazione;
  nessun SDK incluso. Uso soggetto alle condizioni dei rispettivi fornitori.

## Standard e app authenticator

- **TOTP** e uno standard aperto definito da RFC 6238; implementazione nel
  codice GEEM Hub, nessuna licenza o servizio esterno richiesto.
- **Google Authenticator** e **Microsoft Authenticator** sono app gratuite
  dei rispettivi fornitori, collegate solo con link ufficiali di download.
  GEEM Hub non invia loro segreti TOTP e non richiede account Google o
  Microsoft per la verifica dei codici.

## Marchi e loghi

Il logo GEEM predefinito incluso in `assets/image/logo-geem-default.png` fa
parte del progetto. Loghi di Comitati, enti o aziende caricati dagli utenti non
sono inclusi nel repository e restano proprieta dei rispettivi titolari.
