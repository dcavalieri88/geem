-- GEEM Hub - schema di installazione (MySQL 8 / MariaDB 10.6+)
-- SPDX-License-Identifier: AGPL-3.0-only
-- Struttura ricavata dal codice applicativo. Nessun dato operativo incluso.
-- Importare in un database vuoto, poi creare il super admin con
-- tools/create-super-admin.php.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS comitati (
  id INT AUTO_INCREMENT PRIMARY KEY,
  codice VARCHAR(80) NOT NULL UNIQUE,
  nome VARCHAR(255) NOT NULL,
  logo_path VARCHAR(255) NULL,
  attivo TINYINT(1) NOT NULL DEFAULT 1,
  tipo_organizzazione VARCHAR(32) NOT NULL DEFAULT 'CROCE_ROSSA',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_comitati_tipo_attivo (tipo_organizzazione, attivo, nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS richieste_attivazione (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tipo_organizzazione VARCHAR(32) NOT NULL,
  denominazione VARCHAR(255) NOT NULL,
  codice_fiscale VARCHAR(32) NULL,
  partita_iva VARCHAR(32) NULL,
  indirizzo VARCHAR(255) NOT NULL,
  cap VARCHAR(10) NULL,
  comune VARCHAR(120) NOT NULL,
  provincia VARCHAR(10) NOT NULL,
  regione VARCHAR(80) NOT NULL,
  elenco_ufficiale VARCHAR(255) NOT NULL,
  riferimento_elenco VARCHAR(255) NOT NULL,
  presidente VARCHAR(190) NOT NULL,
  referente VARCHAR(190) NOT NULL,
  email VARCHAR(190) NOT NULL,
  telefono VARCHAR(60) NOT NULL,
  sito_web VARCHAR(255) NULL,
  volontari INT NULL,
  mezzi INT NULL,
  radio INT NULL,
  admin_username VARCHAR(64) NULL,
  admin_password_hash VARCHAR(255) NULL,
  dichiarazione_autorizzazione TINYINT(1) NOT NULL DEFAULT 0,
  accettazione_termini TINYINT(1) NOT NULL DEFAULT 0,
  termini_versione VARCHAR(20) NOT NULL,
  stato VARCHAR(20) NOT NULL DEFAULT 'nuova',
  note_admin TEXT NULL,
  tenant_id INT NULL,
  admin_user_id INT NULL,
  reviewed_by INT NULL,
  reviewed_at DATETIME NULL,
  ip_hash CHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_richieste_stato (stato, created_at),
  INDEX idx_richieste_tipo (tipo_organizzazione, stato)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS richieste_attivazione_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip_hash CHAR(64) NOT NULL,
  email_hash CHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_richieste_attempt_ip (ip_hash, created_at),
  INDEX idx_richieste_attempt_email (email_hash, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS roles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(80) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO roles (id, name) VALUES
  (1, 'Administrator'),
  (2, 'DisasterManager'),
  (3, 'Operator'),
  (4, 'Viewer')
ON DUPLICATE KEY UPDATE name = VALUES(name);

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(120) NOT NULL,
  password VARCHAR(255) NOT NULL,
  nome VARCHAR(120) NULL,
  cognome VARCHAR(120) NULL,
  email VARCHAR(190) NULL,
  role_id INT NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  comitato_id INT NULL,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  password_changed_at DATETIME NULL,
  session_version INT NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_users_username_comitato (username, comitato_id),
  INDEX idx_users_comitato (comitato_id),
  INDEX idx_users_email (email),
  CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES roles(id),
  CONSTRAINT fk_users_comitato FOREIGN KEY (comitato_id) REFERENCES comitati(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_password_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_pwd_history_user (user_id, created_at),
  CONSTRAINT fk_pwd_history_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS password_reset_tokens (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  requested_ip VARCHAR(45) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_password_reset_token (token_hash),
  INDEX idx_password_reset_user (user_id, used_at, expires_at),
  INDEX idx_password_reset_created (created_at),
  CONSTRAINT fk_password_reset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS password_reset_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  identifier_hash CHAR(64) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_password_reset_attempt_id (identifier_hash, created_at),
  INDEX idx_password_reset_attempt_ip (ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_totp (
  user_id INT NOT NULL PRIMARY KEY,
  secret_enc TEXT NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 0,
  last_counter BIGINT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  enabled_at DATETIME NULL,
  expires_at DATETIME NULL,
  INDEX idx_user_totp_enabled (enabled),
  CONSTRAINT fk_user_totp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS user_totp_recovery (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  code_hash CHAR(64) NOT NULL,
  used_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_totp_recovery (user_id, code_hash),
  INDEX idx_totp_recovery_user (user_id, used_at),
  CONSTRAINT fk_totp_recovery_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tenant_info (
  comitato_id INT PRIMARY KEY,
  nome_esteso VARCHAR(255) NULL,
  indirizzo VARCHAR(255) NULL,
  cap VARCHAR(10) NULL,
  citta VARCHAR(120) NULL,
  provincia VARCHAR(10) NULL,
  codice_fiscale VARCHAR(32) NULL,
  partita_iva VARCHAR(32) NULL,
  piva_cf VARCHAR(100) NULL,
  sdi VARCHAR(10) NULL,
  pec VARCHAR(190) NULL,
  email VARCHAR(190) NULL,
  telefono VARCHAR(60) NULL,
  sito_web VARCHAR(255) NULL,
  logo_secondario_path VARCHAR(255) NULL,
  updated_at DATETIME NULL,
  CONSTRAINT fk_tenant_info_comitato FOREIGN KEY (comitato_id) REFERENCES comitati(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tenant_contacts (
  comitato_id INT NOT NULL,
  ruolo VARCHAR(50) NOT NULL,
  nome VARCHAR(255) NULL,
  telefono VARCHAR(50) NULL,
  email VARCHAR(255) NULL,
  PRIMARY KEY (comitato_id, ruolo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  role_name VARCHAR(80) NULL,
  action VARCHAR(80) NOT NULL,
  entity VARCHAR(80) NULL,
  entity_id VARCHAR(80) NULL,
  details VARCHAR(500) NULL,
  ip_address VARCHAR(45) NULL,
  comitato_id INT NULL,
  prev_hash CHAR(64) NULL,
  record_hash CHAR(64) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_created (created_at),
  INDEX idx_audit_user (user_id),
  INDEX idx_audit_entity (entity, entity_id),
  INDEX idx_audit_comitato (comitato_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  username_hash CHAR(64) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  success TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_login_attempt_lookup (username_hash, ip_address, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS volunteers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(120) NULL,
  cognome VARCHAR(120) NULL,
  data_nascita DATE NULL,
  codice_fiscale VARCHAR(32) NULL,
  telefono VARCHAR(60) NULL,
  email VARCHAR(190) NULL,
  specializzazione VARCHAR(255) NULL,
  comitato VARCHAR(255) NULL,
  patente VARCHAR(80) NULL,
  matricola VARCHAR(80) NULL,
  tipo_lavoratore VARCHAR(30) NULL,
  datore_denominazione VARCHAR(255) NULL,
  datore_recapito VARCHAR(255) NULL,
  datore_pec VARCHAR(255) NULL,
  partita_iva VARCHAR(20) NULL,
  comitato_id INT NULL,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_volunteers_comitato (comitato_id, archived_at),
  INDEX idx_volunteers_nome (cognome, nome)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(255) NOT NULL,
  inizio DATETIME NULL,
  fine DATETIME NULL,
  tipo_evento VARCHAR(120) NULL,
  stato VARCHAR(80) NULL,
  is_pma_active TINYINT(1) NOT NULL DEFAULT 0,
  is_censimento_active TINYINT(1) NOT NULL DEFAULT 0,
  descrizione TEXT NULL,
  comitato_id INT NULL,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_events_comitato (comitato_id, archived_at, inizio)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS mezzi (
  id INT AUTO_INCREMENT PRIMARY KEY,
  tipo_mezzo VARCHAR(100) NOT NULL,
  sigla_radio VARCHAR(50) NOT NULL,
  targa VARCHAR(20) NULL,
  stato VARCHAR(50) NULL DEFAULT 'Disponibile',
  note TEXT NULL,
  comitato_id INT NULL,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_mezzi_comitato (comitato_id, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS radio (
  id INT AUTO_INCREMENT PRIMARY KEY,
  codice_radio VARCHAR(50) NOT NULL,
  marca VARCHAR(80) NULL,
  modello VARCHAR(80) NULL,
  numero_seriale VARCHAR(120) NULL,
  stato VARCHAR(50) NULL DEFAULT 'Disponibile',
  note TEXT NULL,
  comitato_id INT NULL,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_radio_comitato (comitato_id, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS event_squads (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT NOT NULL,
  nome_squadra VARCHAR(255) NULL,
  tipo_squadra VARCHAR(120) NULL,
  codice_squadra VARCHAR(80) NULL,
  referente_id INT NULL,
  is_appiedata TINYINT(1) NOT NULL DEFAULT 0,
  vehicle_id INT NULL,
  radio_id INT NULL,
  INDEX idx_event_squads_event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS event_squad_members (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_squad_id INT NOT NULL,
  volunteer_id INT NOT NULL,
  UNIQUE KEY uq_squad_member (event_squad_id, volunteer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS event_volunteers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT NOT NULL,
  volunteer_id INT NOT NULL,
  intolleranze TEXT NULL,
  is_appiedata TINYINT(1) NOT NULL DEFAULT 0,
  benefici_legge TINYINT(1) NOT NULL DEFAULT 0,
  vehicle_id INT NULL,
  radio_id INT NULL,
  UNIQUE KEY uq_event_volunteer (event_id, volunteer_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS event_vol_meals (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT NOT NULL,
  volunteer_id INT NOT NULL,
  day_date DATE NOT NULL,
  breakfast TINYINT(1) NOT NULL DEFAULT 0,
  lunch TINYINT(1) NOT NULL DEFAULT 0,
  dinner TINYINT(1) NOT NULL DEFAULT 0,
  overnight TINYINT(1) NOT NULL DEFAULT 0,
  benefici_legge TINYINT(1) NOT NULL DEFAULT 0,
  UNIQUE KEY uq_event_vol_meal (event_id, volunteer_id, day_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Tabelle legacy lette da alcune viste di riepilogo.
CREATE TABLE IF NOT EXISTS event_vehicles (
  id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, vehicle_id INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS event_radio (
  id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, radio_id INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS event_radios (
  id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, radio_id INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS brogliaccio (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT NOT NULL,
  data_evento DATETIME NULL,
  luogo VARCHAR(255) NULL,
  referente_id INT NULL,
  descrizione TEXT NULL,
  note TEXT NULL,
  comitato_id INT NULL,
  created_by_user_id INT NULL,
  created_by_username VARCHAR(100) NULL,
  created_by_name VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_brogliaccio_event (event_id, data_evento),
  INDEX idx_brogliaccio_created_by (created_by_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS interventi (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT NOT NULL,
  titolo_attivita VARCHAR(255) NULL,
  indirizzo VARCHAR(500) NULL,
  contatto_nome VARCHAR(255) NULL,
  contatto_telefono VARCHAR(60) NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_interventi_event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS squad_tokens (
  id INT AUTO_INCREMENT PRIMARY KEY,
  squad_id INT NOT NULL,
  intervento_id INT NULL,
  token VARCHAR(255) NOT NULL,
  pin VARCHAR(20) NULL,
  token_scadenza DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_squad_tokens_token (token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS registrazioni_stato (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  event_squad_id INT NULL,
  event_id INT NULL,
  stato VARCHAR(120) NULL,
  lat DECIMAL(10,7) NULL,
  lng DECIMAL(10,7) NULL,
  accuracy DECIMAL(10,2) NULL,
  data_ora DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_registrazioni_event (event_id, data_ora)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS registrazioni_stato_archivio (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  original_id BIGINT NULL,
  event_squad_id INT NULL,
  event_id INT NULL,
  stato VARCHAR(120) NULL,
  lat DECIMAL(10,7) NULL,
  lng DECIMAL(10,7) NULL,
  accuracy DECIMAL(10,2) NULL,
  data_ora DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS articoli (
  id INT AUTO_INCREMENT PRIMARY KEY,
  codice_barre VARCHAR(120) NULL,
  nome VARCHAR(255) NOT NULL,
  categoria VARCHAR(120) NULL,
  tipo_gestione VARCHAR(80) NULL,
  e_consumabile TINYINT(1) NOT NULL DEFAULT 0,
  provenienza VARCHAR(255) NULL,
  corsia VARCHAR(80) NULL,
  scaffale VARCHAR(80) NULL,
  ripiano VARCHAR(80) NULL,
  cassetta VARCHAR(80) NULL,
  numero_ddt_ingresso VARCHAR(120) NULL,
  data_ingresso DATE NULL,
  volontario_inserimento_id INT NULL,
  giacenza_attuale INT NOT NULL DEFAULT 0,
  comitato_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_articoli_comitato (comitato_id),
  INDEX idx_articoli_barcode (codice_barre)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS articoli_seriali (
  id INT AUTO_INCREMENT PRIMARY KEY,
  articolo_id INT NOT NULL,
  numero_seriale VARCHAR(190) NULL,
  codice_barre_seriale VARCHAR(190) NULL,
  stato VARCHAR(80) NULL DEFAULT 'disponibile',
  note_stato VARCHAR(500) NULL,
  INDEX idx_seriali_articolo (articolo_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS kit (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(255) NULL,
  descrizione TEXT NULL,
  comitato_id INT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS kit_composizione (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kit_id INT NOT NULL,
  articolo_id INT NOT NULL,
  quantita INT NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ddt (
  id INT AUTO_INCREMENT PRIMARY KEY,
  numero_ddt VARCHAR(120) NULL,
  event_id INT NULL,
  volontario_responsabile_id INT NULL,
  destinatario VARCHAR(255) NULL,
  partita_iva VARCHAR(32) NULL,
  codice_fiscale VARCHAR(32) NULL,
  destinazione VARCHAR(500) NULL,
  dest_indirizzo VARCHAR(500) NULL,
  dest_cap VARCHAR(10) NULL,
  dest_comune VARCHAR(160) NULL,
  dest_provincia VARCHAR(10) NULL,
  causale_trasporto VARCHAR(255) NULL,
  data_uscita DATETIME NULL,
  stato_ddt VARCHAR(80) NULL,
  note TEXT NULL,
  comitato_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_ddt_comitato (comitato_id, data_uscita)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ddt_righe (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ddt_id INT NOT NULL,
  articolo_id INT NULL,
  seriale_id INT NULL,
  quantita_uscita INT NOT NULL DEFAULT 0,
  quantita_rientrata INT NOT NULL DEFAULT 0,
  INDEX idx_ddt_righe_ddt (ddt_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rientri (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ddt_id INT NOT NULL,
  volontario_ricevente_id INT NULL,
  data_rientro DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rientri_righe (
  id INT AUTO_INCREMENT PRIMARY KEY,
  rientro_id INT NOT NULL,
  ddt_riga_id INT NULL,
  articolo_id INT NULL,
  seriale_id INT NULL,
  quantita_rientrata INT NOT NULL DEFAULT 0,
  esito_rientro VARCHAR(120) NULL,
  note_danno TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS manutenzioni (
  id INT AUTO_INCREMENT PRIMARY KEY,
  articolo_id INT NULL,
  seriale_id INT NULL,
  volontario_segnalante_id INT NULL,
  descrizione_guasto TEXT NULL,
  stato_riparazione VARCHAR(80) NULL,
  data_apertura DATETIME NULL,
  data_chiusura DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rettifiche_giacenze (
  id INT AUTO_INCREMENT PRIMARY KEY,
  articolo_id INT NOT NULL,
  volontario_id INT NULL,
  giacenza_precedente INT NULL,
  giacenza_nuova INT NULL,
  differenza INT NULL,
  causale VARCHAR(255) NULL,
  note TEXT NULL,
  data_rettifica DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS strutture_accoglienza (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT NOT NULL,
  comitato_id INT NULL,
  nome VARCHAR(150) NOT NULL,
  indirizzo VARCHAR(255) NOT NULL,
  referente_cognome VARCHAR(100) NULL,
  referente_nome VARCHAR(100) NULL,
  referente_telefono VARCHAR(50) NULL,
  capienza_massima INT NOT NULL DEFAULT 0,
  has_generatore TINYINT(1) DEFAULT 0,
  has_accessibilita TINYINT(1) DEFAULT 0,
  accetta_animali TINYINT(1) DEFAULT 0,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_strutture_event (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS nuclei_familiari (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT NOT NULL,
  comitato_id INT NULL,
  codice_nucleo VARCHAR(20) NOT NULL,
  referente_cognome VARCHAR(100) NOT NULL,
  referente_nome VARCHAR(100) NOT NULL,
  referente_telefono VARCHAR(50) NOT NULL,
  num_maggiorenni INT NOT NULL DEFAULT 1,
  num_minori INT NOT NULL DEFAULT 0,
  num_componenti INT NOT NULL DEFAULT 1,
  priorita_triage ENUM('P1','P2','P3') NOT NULL DEFAULT 'P3',
  has_elettromedicali TINYINT(1) DEFAULT 0,
  has_ossigeno TINYINT(1) DEFAULT 0,
  has_disabilita TINYINT(1) DEFAULT 0,
  has_gravidanza TINYINT(1) DEFAULT 0,
  has_neonati TINYINT(1) DEFAULT 0,
  has_animali TINYINT(1) DEFAULT 0,
  stato VARCHAR(40) DEFAULT 'IN ATTESA',
  struttura_id INT NULL,
  note TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_nuclei_event_stato (event_id, stato),
  INDEX idx_nuclei_comitato (comitato_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pma_pazienti (
  id INT AUTO_INCREMENT PRIMARY KEY,
  event_id INT NOT NULL,
  codice_pma VARCHAR(30) NULL,
  cognome VARCHAR(100) NOT NULL DEFAULT 'Ignoto',
  nome VARCHAR(100) NOT NULL DEFAULT 'Ignoto',
  codice_fiscale VARCHAR(16) NULL,
  data_nascita DATE NULL,
  sesso ENUM('M','F','N.D.') DEFAULT 'N.D.',
  eta_presunta INT NULL,
  segni_particolari TEXT NULL,
  is_contaminato TINYINT(1) DEFAULT 0,
  is_decontaminato TINYINT(1) DEFAULT 1,
  codice_triage_ingresso ENUM('P1','P2','P3','P0') NOT NULL DEFAULT 'P3',
  codice_triage_attuale ENUM('P1','P2','P3','P0') NOT NULL DEFAULT 'P3',
  stato_coscienza_avpu ENUM('Alert','Verbal','Pain','Unresponsive') DEFAULT 'Alert',
  mezzo_arrivo VARCHAR(100) NULL,
  stato_paziente VARCHAR(50) DEFAULT 'IN_ATTESA',
  esito_uscita VARCHAR(50) NULL,
  ospedale_destinazione VARCHAR(150) NULL,
  vettore_evacuazione VARCHAR(100) NULL,
  codice_assegnazione VARCHAR(50) NULL,
  codice_scheda_missione VARCHAR(50) NULL,
  codice_colore_missione VARCHAR(20) NULL,
  codice_colore_uscita VARCHAR(20) NULL,
  note_chiusura TEXT NULL,
  ora_ingresso DATETIME DEFAULT CURRENT_TIMESTAMP,
  ora_evacuazione DATETIME NULL,
  medico_responsabile_id INT NULL,
  peso DECIMAL(5,2) NULL,
  altezza INT NULL,
  allergie TEXT NULL,
  patologie_croniche TEXT NULL,
  terapie_corso TEXT NULL,
  sintomi TEXT NULL,
  diagnosi TEXT NULL,
  trattamenti TEXT NULL,
  comitato_id INT NULL,
  identita_stato VARCHAR(20) NOT NULL DEFAULT 'IGNOTA',
  operatore_gate_id INT NULL,
  operatore_gate_nome VARCHAR(150) NULL,
  medico_responsabile_volunteer_id INT NULL,
  chiuso_at DATETIME NULL,
  chiuso_da_user_id INT NULL,
  riaperta_at DATETIME NULL,
  riaperta_da_user_id INT NULL,
  riapertura_motivo TEXT NULL,
  client_request_id CHAR(36) NULL,
  version INT NOT NULL DEFAULT 1,
  pma_area_id BIGINT UNSIGNED NULL,
  pma_postazione_id BIGINT UNSIGNED NULL,
  pma_queue_status VARCHAR(40) NOT NULL DEFAULT 'ATTESA_VALUTAZIONE',
  pma_queue_since DATETIME NULL,
  pma_next_reassessment_at DATETIME NULL,
  pma_ready_evacuation_at DATETIME NULL,
  pma_assigned_volunteer_id INT NULL,
  pma_assigned_nome VARCHAR(150) NULL,
  created_at DATETIME NULL,
  updated_at DATETIME NULL,
  sync_uuid CHAR(36) NULL,
  UNIQUE KEY uq_pma_client_request (client_request_id),
  UNIQUE KEY uq_pma_codice_evento (event_id, codice_pma),
  UNIQUE KEY idx_sync_uuid (sync_uuid),
  INDEX idx_pma_event (event_id, stato_paziente)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pma_diario_clinico (
  id INT AUTO_INCREMENT PRIMARY KEY,
  paziente_id INT NOT NULL,
  codice_triage_momento ENUM('P1','P2','P3','P0') NOT NULL,
  pa_sistolica INT NULL,
  pa_diastolica INT NULL,
  frequenza_cardiaca INT NULL,
  frequenza_respiratoria INT NULL,
  spo2_aria INT NULL,
  spo2_o2 INT NULL,
  gcs INT NULL,
  temperatura DECIMAL(4,1) NULL,
  etco2 DECIMAL(4,1) NULL,
  glicemia INT NULL,
  dolore INT NULL,
  note_evoluzione TEXT NULL,
  operatore_id INT NOT NULL,
  operatore_nome VARCHAR(150) NOT NULL,
  operatore_ruolo VARCHAR(50) NOT NULL,
  client_request_id CHAR(36) NULL,
  recorded_at DATETIME NULL,
  sync_uuid CHAR(36) NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pma_diario_client_request (client_request_id),
  UNIQUE KEY idx_sync_uuid (sync_uuid),
  INDEX idx_pma_diario_paziente (paziente_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pma_prescrizioni (
  id INT AUTO_INCREMENT PRIMARY KEY,
  paziente_id INT NOT NULL,
  farmaco VARCHAR(150) NOT NULL,
  dose_prescritta VARCHAR(100) NULL,
  via_somministrazione VARCHAR(50) NULL,
  medico_id INT NULL,
  medico_nome VARCHAR(150) NULL,
  stato VARCHAR(50) DEFAULT 'da_somministrare',
  somministrata_da_id INT NULL,
  somministrata_da_nome VARCHAR(150) NULL,
  registrato_da_id INT NULL,
  registrato_da_nome VARCHAR(150) NULL,
  data_ora_prescrizione DATETIME DEFAULT CURRENT_TIMESTAMP,
  data_ora_somministrazione DATETIME NULL,
  medico_volunteer_id INT NULL,
  somministrata_da_volunteer_id INT NULL,
  client_request_id CHAR(36) NULL,
  annullata_at DATETIME NULL,
  annullata_da_user_id INT NULL,
  annullamento_motivo TEXT NULL,
  created_at DATETIME NULL,
  updated_at DATETIME NULL,
  sync_uuid CHAR(36) NULL,
  UNIQUE KEY uq_pma_presc_client_request (client_request_id),
  UNIQUE KEY idx_sync_uuid (sync_uuid),
  INDEX idx_pma_prescrizioni_paziente (paziente_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pma_addenda (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sync_uuid CHAR(36) NULL,
  paziente_id INT NOT NULL,
  tipo VARCHAR(30) NOT NULL,
  motivo TEXT NULL,
  payload_json LONGTEXT NULL,
  autore_user_id INT NULL,
  autore_nome VARCHAR(150) NULL,
  autore_ruolo VARCHAR(50) NULL,
  client_request_id CHAR(36) NULL,
  recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pma_addenda_sync_uuid (sync_uuid),
  UNIQUE KEY uq_pma_addenda_client_request (client_request_id),
  INDEX idx_pma_addenda_paziente (paziente_id, recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pma_somministrazioni (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sync_uuid CHAR(36) NULL,
  prescrizione_id BIGINT UNSIGNED NULL,
  paziente_id INT NOT NULL,
  tipo VARCHAR(20) NOT NULL DEFAULT 'SOMMINISTRAZIONE',
  stato VARCHAR(20) NOT NULL DEFAULT 'VALIDA',
  somministrata_da_volunteer_id INT NULL,
  somministrata_da_nome VARCHAR(150) NULL,
  registrato_da_user_id INT NULL,
  registrato_da_nome VARCHAR(150) NULL,
  dose_snapshot VARCHAR(100) NULL,
  via_snapshot VARCHAR(50) NULL,
  data_ora_somministrazione DATETIME NULL,
  correzione_di_uuid CHAR(36) NULL,
  motivo_correzione TEXT NULL,
  legacy_prescrizione_id BIGINT UNSIGNED NULL,
  client_request_id CHAR(36) NULL,
  recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pma_somm_sync_uuid (sync_uuid),
  UNIQUE KEY uq_pma_somm_legacy (legacy_prescrizione_id),
  UNIQUE KEY uq_pma_somm_client_request (client_request_id),
  INDEX idx_pma_somm_prescrizione (prescrizione_id, recorded_at),
  INDEX idx_pma_somm_paziente (paziente_id, recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pma_schema_migrations (
  migration_key VARCHAR(60) PRIMARY KEY,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS pma_config (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sync_uuid CHAR(36) NULL, comitato_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  event_id INT NOT NULL,
  stato_operativo VARCHAR(30) NOT NULL DEFAULT 'PREPARAZIONE',
  capacita_totale INT NOT NULL DEFAULT 30,
  responsabile_volunteer_id INT NULL, responsabile_nome VARCHAR(150) NULL,
  sostituto_volunteer_id INT NULL, sostituto_nome VARCHAR(150) NULL,
  apertura_at DATETIME NULL, chiusura_at DATETIME NULL, note_comando TEXT NULL,
  soglia_attesa_min INT NOT NULL DEFAULT 30,
  soglia_rivalutazione_min INT NOT NULL DEFAULT 15,
  soglia_evacuzione_min INT NOT NULL DEFAULT 30,
  soglia_fermo_min INT NOT NULL DEFAULT 120,
  client_request_id CHAR(36) NULL,
  UNIQUE KEY uq_pma_config_event(event_id),
  UNIQUE KEY uq_pma_config_uuid(sync_uuid),
  UNIQUE KEY uq_pma_config_request(client_request_id),
  INDEX idx_pma_config_tenant(comitato_id,event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_config_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sync_uuid CHAR(36) NULL, comitato_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  event_id INT NOT NULL, config_id BIGINT UNSIGNED NULL,
  tipo VARCHAR(40) NOT NULL, payload_json LONGTEXT NULL,
  autore_user_id INT NULL, autore_nome VARCHAR(150) NULL,
  autore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL,
  recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_pma_cfg_hist_uuid(sync_uuid),
  UNIQUE KEY uq_pma_cfg_hist_request(client_request_id),
  INDEX idx_pma_cfg_hist_event(event_id,recorded_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_aree (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sync_uuid CHAR(36) NULL, comitato_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  event_id INT NOT NULL, codice VARCHAR(40) NOT NULL,
  nome VARCHAR(100) NOT NULL, tipo VARCHAR(40) NOT NULL,
  capacita INT NOT NULL DEFAULT 0, attiva TINYINT(1) NOT NULL DEFAULT 1,
  ordinamento INT NOT NULL DEFAULT 0,
  responsabile_volunteer_id INT NULL, responsabile_nome VARCHAR(150) NULL,
  note VARCHAR(255) NULL, client_request_id CHAR(36) NULL,
  UNIQUE KEY uq_pma_aree_uuid(sync_uuid),
  UNIQUE KEY uq_pma_aree_request(client_request_id),
  UNIQUE KEY uq_pma_aree_event_code(event_id,codice),
  INDEX idx_pma_aree_event(event_id,attiva,ordinamento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_postazioni (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sync_uuid CHAR(36) NULL, comitato_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  event_id INT NOT NULL, area_id BIGINT UNSIGNED NOT NULL,
  codice VARCHAR(40) NOT NULL, nome VARCHAR(100) NOT NULL,
  stato VARCHAR(30) NOT NULL DEFAULT 'LIBERA',
  note VARCHAR(255) NULL, client_request_id CHAR(36) NULL,
  UNIQUE KEY uq_pma_post_uuid(sync_uuid),
  UNIQUE KEY uq_pma_post_request(client_request_id),
  UNIQUE KEY uq_pma_post_event_code(event_id,codice),
  INDEX idx_pma_post_area(area_id,stato)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_assegnazioni (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sync_uuid CHAR(36) NULL, comitato_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  event_id INT NOT NULL, paziente_id INT NOT NULL,
  area_id BIGINT UNSIGNED NOT NULL, postazione_id BIGINT UNSIGNED NULL,
  inizio_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  fine_at DATETIME NULL, motivo VARCHAR(255) NULL,
  operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL,
  client_request_id CHAR(36) NULL,
  active_paziente_id INT GENERATED ALWAYS AS (CASE WHEN fine_at IS NULL THEN paziente_id ELSE NULL END) STORED,
  active_postazione_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN fine_at IS NULL THEN postazione_id ELSE NULL END) STORED,
  UNIQUE KEY uq_pma_ass_uuid(sync_uuid),
  UNIQUE KEY uq_pma_ass_request(client_request_id),
  UNIQUE KEY uq_pma_ass_active_patient(active_paziente_id),
  UNIQUE KEY uq_pma_ass_active_post(active_postazione_id),
  INDEX idx_pma_ass_event(event_id,fine_at),
  INDEX idx_pma_ass_patient(paziente_id,inizio_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_equipe (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  sync_uuid CHAR(36) NULL, comitato_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  event_id INT NOT NULL, volunteer_id INT NOT NULL,
  volunteer_nome VARCHAR(150) NULL, funzione VARCHAR(40) NOT NULL,
  area_id BIGINT UNSIGNED NULL, turno_inizio DATETIME NULL,
  turno_fine DATETIME NULL, stato VARCHAR(30) NOT NULL DEFAULT 'PRESENTE',
  note VARCHAR(255) NULL, client_request_id CHAR(36) NULL,
  UNIQUE KEY uq_pma_equipe_uuid(sync_uuid),
  UNIQUE KEY uq_pma_equipe_request(client_request_id),
  INDEX idx_pma_equipe_event(event_id,stato,funzione),
  INDEX idx_pma_equipe_vol(volunteer_id,event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS rendicontazione_movimenti (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  ambito ENUM('ordinario','evento') NOT NULL DEFAULT 'ordinario',
  event_id INT NULL,
  tipo ENUM('entrata','uscita') NOT NULL,
  data_movimento DATE NOT NULL,
  categoria VARCHAR(80) NOT NULL,
  descrizione VARCHAR(500) NOT NULL,
  importo DECIMAL(12,2) NOT NULL,
  fornitore_beneficiario VARCHAR(255) NULL,
  volontario_anticipante_id INT NULL,
  volontario_anticipante_nome VARCHAR(255) NULL,
  metodo_pagamento VARCHAR(80) NULL,
  tipo_documento VARCHAR(80) NULL,
  riferimento_documento VARCHAR(160) NULL,
  fonte_copertura VARCHAR(160) NULL,
  stato ENUM('bozza','da_approvare','approvata','respinta','pagata','rimborsata') NOT NULL DEFAULT 'bozza',
  note TEXT NULL,
  created_by INT NOT NULL,
  updated_by INT NULL,
  approved_by INT NULL,
  approved_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  INDEX idx_rend_tenant_data (comitato_id, data_movimento)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rendicontazione_allegati (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  movimento_id BIGINT UNSIGNED NOT NULL,
  nome_originale VARCHAR(255) NOT NULL,
  nome_archivio VARCHAR(120) NOT NULL UNIQUE,
  mime_type VARCHAR(100) NOT NULL,
  dimensione BIGINT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  uploaded_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  INDEX idx_rend_all_tenant_movimento (comitato_id, movimento_id, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rendicontazione_donazioni (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  ambito ENUM('ordinario','evento') NOT NULL DEFAULT 'ordinario',
  event_id INT NULL,
  macroarea VARCHAR(80) NOT NULL DEFAULT 'Emergenze',
  tipo ENUM('denaro','beni','servizi') NOT NULL,
  stato ENUM('promessa','in_attesa','consegnata','ricevuta','rifiutata','annullata') NOT NULL DEFAULT 'promessa',
  data_promessa DATE NULL,
  data_ricezione DATE NULL,
  donatore_nome VARCHAR(255) NOT NULL,
  donatore_tipo ENUM('privato','azienda','ente','fondazione','anonimo','altro') NOT NULL DEFAULT 'privato',
  referente VARCHAR(255) NULL,
  email VARCHAR(255) NULL,
  telefono VARCHAR(80) NULL,
  descrizione VARCHAR(1000) NOT NULL,
  quantita DECIMAL(14,3) NULL,
  unita VARCHAR(40) NULL,
  valore_documentato DECIMAL(12,2) NULL,
  valore_stimato DECIMAL(12,2) NULL,
  metodo_pagamento VARCHAR(80) NULL,
  tipo_documento VARCHAR(80) NULL,
  riferimento_documento VARCHAR(160) NULL,
  destinazione_uso VARCHAR(500) NULL,
  ringraziamento_inviato TINYINT(1) NOT NULL DEFAULT 0,
  ringraziamento_data DATE NULL,
  autorizzazione_pubblicita ENUM('non_richiesta','autorizzata','negata','anonimo') NOT NULL DEFAULT 'non_richiesta',
  note TEXT NULL,
  movimento_id BIGINT UNSIGNED NULL UNIQUE,
  created_by INT NOT NULL,
  updated_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  INDEX idx_don_tenant_date (comitato_id, data_promessa, data_ricezione)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rendicontazione_donazioni_allegati (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  donazione_id BIGINT UNSIGNED NOT NULL,
  nome_originale VARCHAR(255) NOT NULL,
  nome_archivio VARCHAR(120) NOT NULL UNIQUE,
  mime_type VARCHAR(100) NOT NULL,
  dimensione BIGINT UNSIGNED NOT NULL,
  sha256 CHAR(64) NOT NULL,
  uploaded_by INT NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  INDEX idx_don_all_tenant_donazione (comitato_id, donazione_id, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rendicontazione_budget (
  comitato_id INT NOT NULL,
  anno SMALLINT UNSIGNED NOT NULL,
  importo DECIMAL(12,2) NOT NULL,
  note VARCHAR(500) NULL,
  updated_by INT NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (comitato_id, anno)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Sincronizzazione bidirezionale con installazione GEEM singola.
-- Le colonne sync_uuid sulle tabelle operative vengono aggiunte dal motore
-- di sincronizzazione alla prima applicazione.
CREATE TABLE IF NOT EXISTS sync_state (
  table_name VARCHAR(80) NOT NULL,
  uuid CHAR(36) NOT NULL,
  local_id VARCHAR(40) NULL,
  last_source_hash CHAR(64) NULL,
  last_local_hash CHAR(64) NULL,
  deleted TINYINT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (table_name, uuid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sync_conflicts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  table_name VARCHAR(80) NOT NULL,
  uuid CHAR(36) NOT NULL,
  kind VARCHAR(40) NOT NULL,
  local_hash CHAR(64) NULL,
  incoming_hash CHAR(64) NULL,
  incoming_json LONGTEXT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'open',
  resolution VARCHAR(20) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  resolved_at DATETIME NULL,
  resolved_by VARCHAR(80) NULL,
  UNIQUE KEY uq_conflict (table_name, uuid, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sync_runs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  direction VARCHAR(40) NOT NULL,
  trigger_src VARCHAR(20) NOT NULL,
  mode VARCHAR(10) NOT NULL,
  status VARCHAR(20) NOT NULL,
  summary_json LONGTEXT NULL,
  backup_path VARCHAR(255) NULL,
  started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- PMA Fase 3: evacuazione, handover SBAR, logistica, comunicazioni,
-- moduli cartacei e trascrizioni (append-only; migrazione runtime idempotente).
CREATE TABLE IF NOT EXISTS pma_evacuazioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            evacuazione_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NOT NULL,
            stato VARCHAR(30) NOT NULL DEFAULT 'RICHIESTA',
            priorita VARCHAR(10) NOT NULL DEFAULT 'ALTRA',
            destinazione_richiesta VARCHAR(255) NULL, destinazione_assegnata VARCHAR(255) NULL,
            destinazione_tipo VARCHAR(30) NULL, destinazione_contatto VARCHAR(180) NULL,
            accettazione_stato VARCHAR(20) NOT NULL DEFAULT 'NON_RICHIESTA',
            accettazione_by VARCHAR(180) NULL, accettazione_at DATETIME NULL, accettazione_note TEXT NULL,
            mezzo_id INT NULL, mezzo_testo VARCHAR(180) NULL, mezzo_targa VARCHAR(30) NULL,
            equipaggio_testo VARCHAR(500) NULL,
            responsabile_volunteer_id INT NULL, responsabile_nome VARCHAR(150) NULL,
            accompagnatore_presente TINYINT(1) NOT NULL DEFAULT 0, accompagnatore_testo VARCHAR(255) NULL,
            documenti_presenti TINYINT(1) NULL, documenti_note TEXT NULL,
            effetti_presenti TINYINT(1) NULL, effetti_note TEXT NULL,
            ossigeno_necessario TINYINT(1) NOT NULL DEFAULT 0, ossigeno_dettagli VARCHAR(500) NULL,
            monitor_necessario TINYINT(1) NOT NULL DEFAULT 0, monitor_dettagli VARCHAR(500) NULL,
            richiesta_at DATETIME NULL, pronto_at DATETIME NULL, mezzo_arrivo_at DATETIME NULL,
            carico_at DATETIME NULL, partenza_at DATETIME NULL, arrivo_at DATETIME NULL,
            consegna_at DATETIME NULL,
            ritardo_motivo TEXT NULL, note TEXT NULL, motivo_transizione TEXT NULL,UNIQUE KEY uq_pma_evac_uuid (sync_uuid), UNIQUE KEY uq_pma_evac_request (client_request_id), INDEX idx_pma_evac_evento (event_id, recorded_at), INDEX idx_pma_evac_tenant (comitato_id, event_id), INDEX idx_pma_evac_uuid (evacuazione_uuid, id),
                INDEX idx_pma_evac_paziente (paziente_id, id),
                INDEX idx_pma_evac_stato (event_id, stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_handover (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            handover_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NOT NULL, evacuazione_uuid CHAR(36) NULL,
            sbar_s TEXT NULL, sbar_b TEXT NULL, sbar_a TEXT NULL, sbar_r TEXT NULL,
            rischi TEXT NULL,
            ricevente_nome VARCHAR(180) NULL, ricevente_ruolo VARCHAR(100) NULL, ricevente_ente VARCHAR(255) NULL,
            canale VARCHAR(20) NOT NULL DEFAULT 'DIRETTA',
            handover_at DATETIME NULL,
            conferma_stato VARCHAR(20) NOT NULL DEFAULT 'IN_ATTESA',
            conferma_by VARCHAR(180) NULL, conferma_at DATETIME NULL,
            copia_breve TEXT NULL, note TEXT NULL,UNIQUE KEY uq_pma_hand_uuid (sync_uuid), UNIQUE KEY uq_pma_hand_request (client_request_id), INDEX idx_pma_hand_evento (event_id, recorded_at), INDEX idx_pma_hand_tenant (comitato_id, event_id), INDEX idx_pma_hand_uuid (handover_uuid, id),
                INDEX idx_pma_hand_paziente (paziente_id, id),
                INDEX idx_pma_hand_evac (evacuazione_uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_logistica_items (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            item_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            categoria VARCHAR(30) NOT NULL, codice VARCHAR(60) NOT NULL, nome VARCHAR(255) NOT NULL,
            unita VARCHAR(30) NOT NULL DEFAULT 'unita',
            soglia_minima DECIMAL(12,3) NULL,
            lotto VARCHAR(80) NULL, scadenza DATE NULL, numero_seriale VARCHAR(120) NULL,
            fonte VARCHAR(40) NOT NULL DEFAULT 'DOTAZIONE_PMA', fonte_dettaglio VARCHAR(500) NULL,
            area_id BIGINT UNSIGNED NULL, postazione_id BIGINT UNSIGNED NULL,
            stato VARCHAR(20) NOT NULL DEFAULT 'DISPONIBILE',
            note TEXT NULL,UNIQUE KEY uq_pma_log_item_uuid (sync_uuid), UNIQUE KEY uq_pma_log_item_request (client_request_id), INDEX idx_pma_log_item_evento (event_id, recorded_at), INDEX idx_pma_log_item_tenant (comitato_id, event_id), INDEX idx_pma_log_item_uuid (item_uuid, id),
                INDEX idx_pma_log_item_codice (event_id, codice),
                INDEX idx_pma_log_item_stato (event_id, stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_logistica_movimenti (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            item_uuid CHAR(36) NOT NULL, item_id BIGINT UNSIGNED NULL,
            tipo VARCHAR(30) NOT NULL,
            quantita DECIMAL(12,3) NOT NULL, delta DECIMAL(12,3) NOT NULL,
            saldo_prima DECIMAL(12,3) NOT NULL, saldo_dopo DECIMAL(12,3) NOT NULL,
            area_id BIGINT UNSIGNED NULL, postazione_id BIGINT UNSIGNED NULL,
            lotto VARCHAR(80) NULL, scadenza DATE NULL,
            documento_ref VARCHAR(180) NULL, motivo TEXT NULL, note TEXT NULL,UNIQUE KEY uq_pma_log_mov_uuid (sync_uuid), UNIQUE KEY uq_pma_log_mov_request (client_request_id), INDEX idx_pma_log_mov_evento (event_id, recorded_at), INDEX idx_pma_log_mov_tenant (comitato_id, event_id), INDEX idx_pma_log_mov_item (item_uuid, id),
                INDEX idx_pma_log_mov_tipo (event_id, tipo)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_comunicazioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            comunicazione_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NULL, evacuazione_uuid CHAR(36) NULL,
            canale VARCHAR(20) NOT NULL, direzione VARCHAR(20) NOT NULL DEFAULT 'IN_USCITA',
            mittente VARCHAR(255) NULL, destinatario VARCHAR(255) NULL,
            oggetto_tipo VARCHAR(30) NOT NULL DEFAULT 'ALTRO',
            messaggio TEXT NULL, esito VARCHAR(255) NULL,
            richiamata_at DATETIME NULL, richiamata_stato VARCHAR(20) NOT NULL DEFAULT 'NON_NECESSARIA',
            template_key VARCHAR(60) NULL, note TEXT NULL,UNIQUE KEY uq_pma_com_uuid (sync_uuid), UNIQUE KEY uq_pma_com_request (client_request_id), INDEX idx_pma_com_evento (event_id, recorded_at), INDEX idx_pma_com_tenant (comitato_id, event_id), INDEX idx_pma_com_uuid (comunicazione_uuid, id),
                INDEX idx_pma_com_paziente (paziente_id, id),
                INDEX idx_pma_com_richiamata (event_id, richiamata_stato, richiamata_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_moduli_cartacei (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            modulo_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            codice VARCHAR(60) NOT NULL, tipo VARCHAR(30) NOT NULL,
            paziente_id INT NULL,
            stato VARCHAR(20) NOT NULL DEFAULT 'PREPARATO',
            issued_to_testo VARCHAR(255) NULL, issued_to_volunteer_id INT NULL, issued_at DATETIME NULL,
            returned_at DATETIME NULL,
            transcribed_by_user_id INT NULL, transcribed_by_nome VARCHAR(150) NULL, transcribed_at DATETIME NULL,
            verified_by_user_id INT NULL, verified_by_nome VARCHAR(150) NULL, verified_at DATETIME NULL,
            clinical_at DATETIME NULL,
            source VARCHAR(60) NOT NULL DEFAULT 'CARTACEO',
            duplicate_note TEXT NULL, conflict_note TEXT NULL, note TEXT NULL,UNIQUE KEY uq_pma_mod_uuid (sync_uuid), UNIQUE KEY uq_pma_mod_request (client_request_id), INDEX idx_pma_mod_evento (event_id, recorded_at), INDEX idx_pma_mod_tenant (comitato_id, event_id), INDEX idx_pma_mod_uuid (modulo_uuid, id),
                INDEX idx_pma_mod_codice (event_id, codice),
                INDEX idx_pma_mod_paziente (paziente_id, id),
                INDEX idx_pma_mod_stato (event_id, stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_trascrizioni_cartacee (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            trascrizione_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            modulo_uuid CHAR(36) NULL, codice_modulo VARCHAR(60) NULL,
            paziente_id INT NOT NULL, tipo_dato VARCHAR(30) NOT NULL,
            clinical_at DATETIME NOT NULL, inserted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            contenuto TEXT NOT NULL, contenuto_hash CHAR(64) NOT NULL,
            trascrittore_user_id INT NULL, trascrittore_nome VARCHAR(150) NULL, trascrittore_username VARCHAR(120) NULL,
            verificatore_user_id INT NULL, verificatore_nome VARCHAR(150) NULL, verificatore_username VARCHAR(120) NULL,
            stato VARCHAR(20) NOT NULL DEFAULT 'DA_VERIFICARE',
            duplicato_di_uuid CHAR(36) NULL, conflitto_note TEXT NULL, verifica_note TEXT NULL,
            diario_id BIGINT UNSIGNED NULL,UNIQUE KEY uq_pma_trascr_uuid (sync_uuid), UNIQUE KEY uq_pma_trascr_request (client_request_id), INDEX idx_pma_trascr_evento (event_id, recorded_at), INDEX idx_pma_trascr_tenant (comitato_id, event_id), INDEX idx_pma_trascr_uuid (trascrizione_uuid, id),
                INDEX idx_pma_trascr_paziente (paziente_id, clinical_at),
                INDEX idx_pma_trascr_modulo (modulo_uuid, tipo_dato, clinical_at),
                INDEX idx_pma_trascr_hash (contenuto_hash),
                INDEX idx_pma_trascr_stato (event_id, stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- PMA Fase 4: braccialetti QR, allegati clinici privati, export/import
-- controllati e API read-only predisposta. Nessuna connessione esterna,
-- webhook disattivati, import solo validazione. Token salvati solo come hash.
CREATE TABLE IF NOT EXISTS pma_braccialetti (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            braccialetto_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NOT NULL, codice_pubblico VARCHAR(24) NOT NULL,
            token_hash CHAR(64) NOT NULL, stato VARCHAR(20) NOT NULL DEFAULT 'ATTIVO',
            motivo TEXT NULL, sostituisce_uuid CHAR(36) NULL, stampa_formato VARCHAR(30) NULL,
            UNIQUE KEY uq_pma_brace_uuid (sync_uuid), UNIQUE KEY uq_pma_brace_request (client_request_id), INDEX idx_pma_brace_evento (event_id, recorded_at), INDEX idx_pma_brace_tenant (comitato_id, event_id), INDEX idx_pma_brace_token (token_hash), INDEX idx_pma_brace_uuid (braccialetto_uuid, id), INDEX idx_pma_brace_paziente (paziente_id, id), INDEX idx_pma_brace_codice (event_id, codice_pubblico)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_braccialetti_scansioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            braccialetto_uuid CHAR(36) NULL, paziente_id INT NULL,
            codice_pubblico VARCHAR(24) NULL, metodo VARCHAR(20) NOT NULL,
            esito VARCHAR(30) NOT NULL, conferma_triage VARCHAR(4) NULL,
            conferma_area VARCHAR(120) NULL, note TEXT NULL,
            UNIQUE KEY uq_pma_brace_scan_uuid (sync_uuid), UNIQUE KEY uq_pma_brace_scan_request (client_request_id), INDEX idx_pma_brace_scan_evento (event_id, recorded_at), INDEX idx_pma_brace_scan_tenant (comitato_id, event_id), INDEX idx_pma_brace_scan_paziente (paziente_id, id), INDEX idx_pma_brace_scan_brace (braccialetto_uuid, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_allegati (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            allegato_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NOT NULL, categoria VARCHAR(30) NOT NULL,
            nome_originale VARCHAR(255) NOT NULL, nome_archivio VARCHAR(255) NOT NULL,
            mime VARCHAR(100) NOT NULL, estensione VARCHAR(10) NOT NULL,
            dimensione BIGINT UNSIGNED NOT NULL, sha256 CHAR(64) NOT NULL,
            larghezza INT NULL, altezza INT NULL, clinical_at DATETIME NULL,
            descrizione TEXT NULL, stato VARCHAR(20) NOT NULL DEFAULT 'ATTIVO',
            motivo_archiviazione TEXT NULL,
            UNIQUE KEY uq_pma_all_uuid (sync_uuid), UNIQUE KEY uq_pma_all_request (client_request_id), INDEX idx_pma_all_evento (event_id, recorded_at), INDEX idx_pma_all_tenant (comitato_id, event_id), INDEX idx_pma_all_uuid (allegato_uuid, id), INDEX idx_pma_all_paziente (paziente_id, id), INDEX idx_pma_all_hash (sha256)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Token API locali all'installazione: mai sincronizzati.
CREATE TABLE IF NOT EXISTS pma_api_tokens (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            token_uuid CHAR(36) NOT NULL, comitato_id INT NULL, event_id INT NOT NULL,
            etichetta VARCHAR(120) NOT NULL, token_hash CHAR(64) NOT NULL,
            scopes_json TEXT NOT NULL, expires_at DATETIME NOT NULL,
            revoked_at DATETIME NULL, revoked_by_user_id INT NULL, revoca_motivo TEXT NULL,
            created_by_user_id INT NULL, created_by_nome VARCHAR(150) NULL,
            last_used_at DATETIME NULL, rate_window_start DATETIME NULL, rate_count INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pma_api_token_uuid (token_uuid), UNIQUE KEY uq_pma_api_token_hash (token_hash),
            INDEX idx_pma_api_token_evento (event_id, expires_at), INDEX idx_pma_api_token_tenant (comitato_id, event_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_api_access_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            token_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NULL,
            resource VARCHAR(60) NOT NULL, esito VARCHAR(30) NOT NULL,
            ip_hash CHAR(64) NULL, user_agent VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pma_api_log_evento (event_id, created_at), INDEX idx_pma_api_log_token (token_uuid, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_integrazioni_config (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            config_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            webhook_enabled TINYINT(1) NOT NULL DEFAULT 0,
            export_minimizzato_default TINYINT(1) NOT NULL DEFAULT 1,
            api_enabled TINYINT(1) NOT NULL DEFAULT 1,
            note TEXT NULL,
            UNIQUE KEY uq_pma_int_cfg_uuid (sync_uuid), UNIQUE KEY uq_pma_int_cfg_request (client_request_id), INDEX idx_pma_int_cfg_evento (event_id, recorded_at), INDEX idx_pma_int_cfg_tenant (comitato_id, event_id), INDEX idx_pma_int_cfg_uuid (config_uuid, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_export_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            export_uuid CHAR(36) NOT NULL, paziente_id INT NULL,
            formato VARCHAR(20) NOT NULL, ambito VARCHAR(20) NOT NULL,
            minimizzato TINYINT(1) NOT NULL DEFAULT 1, base_giuridica VARCHAR(40) NOT NULL,
            finalita VARCHAR(500) NOT NULL, conteggi_json TEXT NULL, contenuto_sha256 CHAR(64) NULL,
            UNIQUE KEY uq_pma_exp_log_uuid (sync_uuid), UNIQUE KEY uq_pma_exp_log_request (client_request_id), INDEX idx_pma_exp_log_evento (event_id, recorded_at), INDEX idx_pma_exp_log_tenant (comitato_id, event_id), INDEX idx_pma_exp_log_uuid (export_uuid, id), INDEX idx_pma_exp_log_paziente (paziente_id, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pma_import_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL, operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            import_uuid CHAR(36) NOT NULL, formato VARCHAR(20) NOT NULL,
            nome_originale VARCHAR(255) NULL, contenuto_sha256 CHAR(64) NOT NULL,
            esito VARCHAR(30) NOT NULL, conteggi_json TEXT NULL, errori_json TEXT NULL,
            applicato TINYINT(1) NOT NULL DEFAULT 0, note TEXT NULL,
            UNIQUE KEY uq_pma_imp_log_uuid (sync_uuid), UNIQUE KEY uq_pma_imp_log_request (client_request_id), INDEX idx_pma_imp_log_evento (event_id, recorded_at), INDEX idx_pma_imp_log_tenant (comitato_id, event_id), INDEX idx_pma_imp_log_uuid (import_uuid, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Benefici di legge artt. 39/40 D.Lgs 1/2018: attivazioni, presenze,
-- pratiche di rimborso, spese, allegati privati, parametri datati e storico
-- stati. Nello schema di installazione comitato_id e' NOT NULL: ogni record
-- appartiene a un tenant. Eccezione: benefici_parametri ammette comitato_id
-- NULL per i seed globali di riferimento inseriti sotto. A runtime
-- BeneficiLegge::ensureTables() crea le stesse tabelle se assenti (su
-- installazioni esistenti comitato_id resta NULL come da DDL runtime) e
-- semina i parametri del tetto autonomo per il tenant corrente alla prima
-- apertura del modulo: i seed globali documentano i valori noti e non
-- sostituiscono i parametri del tenant letti dalle query applicative.
-- sync_uuid e' l'identita' stabile per la sincronizzazione bidirezionale.
CREATE TABLE IF NOT EXISTS benefici_attivazioni (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  event_id INT NULL,
  titolo VARCHAR(255) NOT NULL,
  tipo_attivita VARCHAR(40) NOT NULL,
  autorita_tipo VARCHAR(40) NOT NULL,
  autorita_nome VARCHAR(255) NULL,
  data_comunicazione DATE NULL,
  protocollo VARCHAR(120) NULL,
  data_inizio DATE NULL,
  data_fine DATE NULL,
  emergenza_nazionale TINYINT NOT NULL DEFAULT 0,
  estensione_autorizzata TINYINT NOT NULL DEFAULT 0,
  estensione_riferimento VARCHAR(255) NULL,
  note TEXT NULL,
  created_by INT NULL,
  updated_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  sync_uuid CHAR(36) NULL,
  UNIQUE KEY uq_benefici_attivazioni_sync_uuid (sync_uuid),
  INDEX idx_benefici_attivazioni_tenant (comitato_id, archived_at),
  INDEX idx_benefici_attivazioni_evento (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS benefici_presenze (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  attivazione_id BIGINT NOT NULL,
  volunteer_id INT NOT NULL,
  data DATE NOT NULL,
  fonte VARCHAR(20) NOT NULL DEFAULT 'manuale',
  note VARCHAR(255) NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  sync_uuid CHAR(36) NULL,
  UNIQUE KEY uq_presenza (attivazione_id, volunteer_id, data),
  UNIQUE KEY uq_benefici_presenze_sync_uuid (sync_uuid),
  INDEX idx_benefici_presenze_tenant_data (comitato_id, data),
  INDEX idx_benefici_presenze_volontario_data (volunteer_id, data)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS benefici_pratiche (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  attivazione_id BIGINT NOT NULL,
  tipo VARCHAR(30) NOT NULL,
  volunteer_id INT NULL,
  stato VARCHAR(30) NOT NULL DEFAULT 'bozza',
  importo_richiesto DECIMAL(12,2) NULL,
  importo_approvato DECIMAL(12,2) NULL,
  importo_rimborsato DECIMAL(12,2) NULL,
  anticipazione_importo DECIMAL(12,2) NULL,
  anticipazione_data DATE NULL,
  modalita_rimborso VARCHAR(30) NULL,
  data_presentazione DATE NULL,
  protocollo_presentazione VARCHAR(120) NULL,
  data_scadenza DATE NULL,
  datore_denominazione VARCHAR(255) NULL,
  datore_pec VARCHAR(255) NULL,
  note TEXT NULL,
  created_by INT NULL,
  updated_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  sync_uuid CHAR(36) NULL,
  UNIQUE KEY uq_benefici_pratiche_sync_uuid (sync_uuid),
  INDEX idx_benefici_pratiche_tenant_stato (comitato_id, stato),
  INDEX idx_benefici_pratiche_attivazione (attivazione_id),
  INDEX idx_benefici_pratiche_scadenza (data_scadenza)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS benefici_spese (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  pratica_id BIGINT NOT NULL,
  categoria VARCHAR(60) NOT NULL,
  descrizione VARCHAR(500) NOT NULL,
  data_spesa DATE NULL,
  importo DECIMAL(12,2) NOT NULL,
  importo_ammesso DECIMAL(12,2) NULL,
  autorizzazione_preventiva TINYINT NOT NULL DEFAULT 0,
  autorizzazione_riferimento VARCHAR(255) NULL,
  movimento_id BIGINT NULL,
  movimento_rimborso_id BIGINT NULL,
  fornitore VARCHAR(255) NULL,
  documento_riferimento VARCHAR(160) NULL,
  note TEXT NULL,
  created_by INT NULL,
  updated_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  sync_uuid CHAR(36) NULL,
  UNIQUE KEY uq_benefici_spese_sync_uuid (sync_uuid),
  INDEX idx_benefici_spese_tenant_pratica (comitato_id, pratica_id, archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS benefici_allegati (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  attivazione_id BIGINT NULL,
  pratica_id BIGINT NULL,
  spesa_id BIGINT NULL,
  nome_originale VARCHAR(255) NOT NULL,
  nome_archivio VARCHAR(120) NOT NULL UNIQUE,
  mime_type VARCHAR(100) NOT NULL,
  dimensione BIGINT NOT NULL,
  sha256 CHAR(64) NOT NULL,
  uploaded_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  archived_at DATETIME NULL,
  archived_by INT NULL,
  archive_reason VARCHAR(255) NULL,
  sync_uuid CHAR(36) NULL,
  UNIQUE KEY uq_benefici_allegati_sync_uuid (sync_uuid),
  INDEX idx_benefici_allegati_tenant_attivazione (comitato_id, attivazione_id),
  INDEX idx_benefici_allegati_tenant_pratica (comitato_id, pratica_id),
  INDEX idx_benefici_allegati_tenant_spesa (comitato_id, spesa_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- comitato_id NULL ammesso solo qui, per i seed globali di riferimento.
CREATE TABLE IF NOT EXISTS benefici_parametri (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NULL,
  chiave VARCHAR(60) NOT NULL,
  valore DECIMAL(12,2) NOT NULL,
  data_validita DATE NOT NULL,
  riferimento VARCHAR(255) NULL,
  created_by INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sync_uuid CHAR(36) NULL,
  UNIQUE KEY uq_benefici_parametri_sync_uuid (sync_uuid),
  INDEX idx_benefici_parametri_tenant_chiave (comitato_id, chiave, data_validita)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS benefici_stati_storico (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  comitato_id INT NOT NULL,
  pratica_id BIGINT NOT NULL,
  stato_da VARCHAR(30) NULL,
  stato_a VARCHAR(30) NOT NULL,
  motivo VARCHAR(500) NULL,
  user_id INT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sync_uuid CHAR(36) NULL,
  UNIQUE KEY uq_benefici_stati_storico_sync_uuid (sync_uuid),
  INDEX idx_benefici_stati_storico_tenant_pratica (comitato_id, pratica_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Seed globali di riferimento: tetto giornaliero rimborso lavoratore
-- autonomo, valori datati. A runtime il seed avviene per tenant.
INSERT INTO benefici_parametri (comitato_id, chiave, valore, data_validita, riferimento, created_by, sync_uuid) VALUES
  (NULL, 'tetto_autonomo_giornaliero', 103.30, '2018-02-06', 'D.Lgs 1/2018 art.39 c.5', NULL, NULL),
  (NULL, 'tetto_autonomo_giornaliero', 120.55, '2024-02-17', 'Decreto Capo Dipartimento 22/09/2023, GU 40 del 17/02/2024', NULL, NULL);
