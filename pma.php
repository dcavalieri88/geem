<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
User::requirePmaAccess();

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    header('Location: dashboard.php');
    exit;
}

$pdo = DB::pdo();
$eventId = (int)$_SESSION['active_event_id'];
$eventName = $_SESSION['active_event_name'] ?? 'Evento Attivo';
$userId = (int)$_SESSION['user_id'];
$userRole = $_SESSION['role'] ?? 'Volunteer';
$userName = $_SESSION['nome'] ?? 'Operatore';

$message = '';
$error = '';

$canRead = User::canRead();
$isVolunteer = User::isVolunteer();

if (strcasecmp($userRole, 'operator') === 0) {
    $isVolunteer = false;
}

$canCreate = !$isVolunteer && (User::canCreate() || strcasecmp($userRole, 'operator') === 0);
$canModify = !$isVolunteer && (User::canUpdate() || strcasecmp($userRole, 'operator') === 0);

if (!$canRead) {
    header('Location: dashboard.php');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS pma_pazienti (
            id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            codice_pma VARCHAR(30) DEFAULT NULL,
            cognome VARCHAR(100) NOT NULL DEFAULT 'Ignoto',
            nome VARCHAR(100) NOT NULL DEFAULT 'Ignoto',
            codice_fiscale VARCHAR(16) DEFAULT NULL,
            data_nascita DATE DEFAULT NULL,
            sesso ENUM('M', 'F', 'N.D.') DEFAULT 'N.D.',
            eta_presunta INT DEFAULT NULL,
            segni_particolari TEXT DEFAULT NULL,
            is_contaminato TINYINT(1) DEFAULT 0,
            is_decontaminato TINYINT(1) DEFAULT 1,
            codice_triage_ingresso ENUM('P1', 'P2', 'P3', 'P0') NOT NULL DEFAULT 'P3',
            codice_triage_attuale ENUM('P1', 'P2', 'P3', 'P0') NOT NULL DEFAULT 'P3',
            stato_coscienza_avpu ENUM('Alert', 'Verbal', 'Pain', 'Unresponsive') DEFAULT 'Alert',
            mezzo_arrivo VARCHAR(100) DEFAULT NULL,
            stato_paziente VARCHAR(50) DEFAULT 'IN_ATTESA',
            esito_uscita VARCHAR(50) DEFAULT NULL,
            ospedale_destinazione VARCHAR(150) DEFAULT NULL,
            vettore_evacuazione VARCHAR(100) DEFAULT NULL,
            codice_assegnazione VARCHAR(50) DEFAULT NULL,
            codice_scheda_areu VARCHAR(50) DEFAULT NULL,
            codice_colore_missione VARCHAR(20) DEFAULT NULL,
            codice_colore_uscita VARCHAR(20) DEFAULT NULL,
            note_chiusura TEXT DEFAULT NULL,
            ora_ingresso DATETIME DEFAULT CURRENT_TIMESTAMP,
            ora_evacuazione DATETIME DEFAULT NULL,
            medico_responsabile_id INT DEFAULT NULL,
            peso DECIMAL(5,2) DEFAULT NULL,
            altezza INT DEFAULT NULL,
            allergie TEXT DEFAULT NULL,
            patologie_croniche TEXT DEFAULT NULL,
            terapie_corso TEXT DEFAULT NULL,
            sintomi TEXT DEFAULT NULL,
            diagnosi TEXT DEFAULT NULL,
            trattamenti TEXT DEFAULT NULL,
            INDEX idx_pma_event (event_id, stato_paziente)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

        CREATE TABLE IF NOT EXISTS pma_diario_clinico (
            id INT AUTO_INCREMENT PRIMARY KEY,
            paziente_id INT NOT NULL,
            codice_triage_momento ENUM('P1', 'P2', 'P3', 'P0') NOT NULL,
            pa_sistolica INT DEFAULT NULL,
            pa_diastolica INT DEFAULT NULL,
            frequenza_cardiaca INT DEFAULT NULL,
            frequenza_respiratoria INT DEFAULT NULL,
            spo2_aria INT DEFAULT NULL,
            spo2_o2 INT DEFAULT NULL,
            gcs INT DEFAULT NULL,
            temperatura DECIMAL(4,1) DEFAULT NULL,
            etco2 DECIMAL(4,1) DEFAULT NULL,
            glicemia INT DEFAULT NULL,
            dolore INT DEFAULT NULL,
            note_evoluzione TEXT DEFAULT NULL,
            operatore_id INT NOT NULL,
            operatore_nome VARCHAR(150) NOT NULL,
            operatore_ruolo VARCHAR(50) NOT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (paziente_id) REFERENCES pma_pazienti(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

        CREATE TABLE IF NOT EXISTS pma_prescrizioni (
            id INT AUTO_INCREMENT PRIMARY KEY,
            paziente_id INT NOT NULL,
            farmaco VARCHAR(150) NOT NULL,
            dose_prescritta VARCHAR(100) DEFAULT NULL,
            via_somministrazione VARCHAR(50) DEFAULT NULL,
            medico_id INT DEFAULT NULL,
            medico_nome VARCHAR(150) DEFAULT NULL,
            stato VARCHAR(50) DEFAULT 'da_somministrare',
            somministrata_da_id INT DEFAULT NULL,
            somministrata_da_nome VARCHAR(150) DEFAULT NULL,
            registrato_da_id INT DEFAULT NULL,
            registrato_da_nome VARCHAR(150) DEFAULT NULL,
            data_ora_prescrizione DATETIME DEFAULT CURRENT_TIMESTAMP,
            data_ora_somministrazione DATETIME DEFAULT NULL,
            FOREIGN KEY (paziente_id) REFERENCES pma_pazienti(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $columnsToCheck = [
        'esito_uscita' => "VARCHAR(50) DEFAULT NULL",
        'codice_assegnazione' => "VARCHAR(50) DEFAULT NULL",
        'codice_scheda_areu' => "VARCHAR(50) DEFAULT NULL",
        'codice_colore_missione' => "VARCHAR(20) DEFAULT NULL",
        'codice_colore_uscita' => "VARCHAR(20) DEFAULT NULL",
        'note_chiusura' => "TEXT DEFAULT NULL"
    ];
    foreach ($columnsToCheck as $col => $def) {
        $chk = $pdo->query("SHOW COLUMNS FROM pma_pazienti LIKE '$col'");
        if ($chk && $chk->rowCount() === 0) {
            $pdo->exec("ALTER TABLE pma_pazienti ADD COLUMN $col $def");
        }
    }
} catch (Exception $e) {
    $error = "Errore database: " . $e->getMessage();
}

$volList = [];
$mediciList = [];
$infermieriList = [];
try {
    $stmtV = $pdo->prepare("
        SELECT DISTINCT v.id, v.cognome, v.nome, v.specializzazione 
        FROM volunteers v
        JOIN event_volunteers ev ON v.id = ev.volunteer_id
        WHERE ev.event_id = ? 
          AND (
                LOWER(TRIM(v.specializzazione)) LIKE '%medico%' 
             OR LOWER(TRIM(v.specializzazione)) LIKE '%infermier%' 
             OR LOWER(TRIM(v.specializzazione)) LIKE '%soccorritor%' 
             OR LOWER(TRIM(v.specializzazione)) LIKE '%sanitar%'
          )
        ORDER BY v.cognome, v.nome
    ");
    $stmtV->execute([$eventId]);
    $volList = $stmtV->fetchAll(PDO::FETCH_ASSOC);

    if (empty($volList)) {
        $stmtVAll = $pdo->query("
            SELECT id, cognome, nome, specializzazione 
            FROM volunteers 
            WHERE LOWER(TRIM(specializzazione)) LIKE '%medico%' 
               OR LOWER(TRIM(specializzazione)) LIKE '%infermier%' 
               OR LOWER(TRIM(specializzazione)) LIKE '%soccorritor%' 
               OR LOWER(TRIM(specializzazione)) LIKE '%sanitar%'
            ORDER BY cognome, nome
        ");
        $volList = $stmtVAll->fetchAll(PDO::FETCH_ASSOC);
    }

    foreach ($volList as $v) {
        $spec = strtolower($v['specializzazione'] ?? '');
        if (strpos($spec, 'medico') !== false) {
            $mediciList[] = $v;
        }
        if (strpos($spec, 'medico') !== false || strpos($spec, 'infermier') !== false) {
            $infermieriList[] = $v;
        }
    }
} catch (Exception $ex) {
    $volList = [];
}

$squadreList = [];
try {
    $stmtSq = $pdo->prepare("
        SELECT id, nome_squadra, tipo_squadra, codice_squadra 
        FROM event_squads 
        WHERE event_id = ? 
        ORDER BY nome_squadra
    ");
    $stmtSq->execute([$eventId]);
    $squadreList = $stmtSq->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $ex) {
    $squadreList = [];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        $error = "Sessione non valida o richiesta bloccata per sicurezza.";
    } elseif ($isVolunteer) {
        $error = "Accesso negato: il profilo volontario è in sola lettura.";
    } else {
        $postAction = $_POST['action'] ?? '';

        if ($postAction === 'accettazione_gate') {
            if (!$canCreate) {
                $error = "Accesso negato.";
            } else {
                $cognome = trim($_POST['cognome'] ?? 'Ignoto');
                $nome = trim($_POST['nome'] ?? 'Ignoto');
                if ($cognome === '') $cognome = 'Ignoto';
                if ($nome === '') $nome = 'Ignoto';

                $cf = strtoupper(trim($_POST['codice_fiscale'] ?? ''));
                $dataNascita = !empty($_POST['data_nascita']) ? $_POST['data_nascita'] : null;
                $sesso = $_POST['sesso'] ?? 'N.D.';
                $eta = !empty($_POST['eta_presunta']) ? (int)$_POST['eta_presunta'] : null;
                $segni = trim($_POST['segni_particolari'] ?? '');
                $contaminato = isset($_POST['is_contaminato']) ? 1 : 0;
                $triage = $_POST['codice_triage'] ?? 'P3';
                $avpu = $_POST['stato_coscienza_avpu'] ?? 'Alert';
                $mezzo = trim($_POST['mezzo_arrivo'] ?? '');
                $statoOperativo = $_POST['stato_paziente'] ?? 'IN_ATTESA';

                if ($triage === 'P1') {
                    $statoOperativo = 'IN_VISITA';
                }

                if ($cf && !$dataNascita && strlen($cf) >= 11) {
                    $yy = substr($cf, 6, 2);
                    $mChar = $cf[8];
                    $dd = (int)substr($cf, 9, 2);
                    $months = ['A'=>1,'B'=>2,'C'=>3,'D'=>4,'E'=>5,'H'=>6,'L'=>7,'M'=>8,'P'=>9,'R'=>10,'S'=>11,'T'=>12];
                    if (isset($months[$mChar])) {
                        $m = $months[$mChar];
                        if ($dd > 40) $dd -= 40;
                        $y = (int)$yy + ((int)$yy > 30 ? 1900 : 2000);
                        if (checkdate($m, $dd, $y)) {
                            $dataNascita = sprintf('%04d-%02d-%02d', $y, $m, $dd);
                        }
                    }
                }

                $codicePma = 'PMA-' . date('Ymd') . '-' . strtoupper(substr(md5(uniqid()), 0, 5));

                $stmt = $pdo->prepare("
                    INSERT INTO pma_pazienti 
                    (event_id, codice_pma, cognome, nome, codice_fiscale, data_nascita, sesso, eta_presunta, segni_particolari, is_contaminato, is_decontaminato, codice_triage_ingresso, codice_triage_attuale, stato_coscienza_avpu, mezzo_arrivo, stato_paziente, ora_ingresso) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                $stmt->execute([
                    $eventId, $codicePma, $cognome, $nome, $cf ?: null, $dataNascita, $sesso, $eta, $segni ?: null, 
                    $contaminato, $contaminato ? 0 : 1, $triage, $triage, $avpu, $mezzo ?: null, $statoOperativo
                ]);

                $pazienteId = $pdo->lastInsertId();

                $pdo->prepare("
                    INSERT INTO pma_diario_clinico (paziente_id, codice_triage_momento, note_evoluzione, operatore_id, operatore_nome, operatore_ruolo) 
                    VALUES (?, ?, ?, ?, ?, ?)
                ")->execute([$pazienteId, $triage, "Ingresso al Gate PMA e primo triage. Stato operativo iniziale: " . $statoOperativo, $userId, $userName, $userRole]);

                $message = "Paziente registrato con codice " . $codicePma;
            }
        } 
        elseif ($postAction === 'aggiorna_anagrafica_clinica') {
            if ($canModify) {
                $pazId = (int)$_POST['paziente_id'];
                $peso = !empty($_POST['peso']) ? (float)$_POST['peso'] : null;
                $altezza = !empty($_POST['altezza']) ? (int)$_POST['altezza'] : null;
                $allergie = trim($_POST['allergie'] ?? '');
                $patologie = trim($_POST['patologie_croniche'] ?? '');
                $terapie = trim($_POST['terapie_corso'] ?? '');
                $sintomi = trim($_POST['sintomi'] ?? '');
                $diagnosi = trim($_POST['diagnosi'] ?? '');
                $trattamenti = trim($_POST['trattamenti'] ?? '');

                $pdo->prepare("
                    UPDATE pma_pazienti 
                    SET peso = ?, altezza = ?, allergie = ?, patologie_croniche = ?, terapie_corso = ?, sintomi = ?, diagnosi = ?, trattamenti = ? 
                    WHERE id = ? AND event_id = ?
                ")->execute([$peso, $altezza, $allergie ?: null, $patologie ?: null, $terapie ?: null, $sintomi ?: null, $diagnosi ?: null, $trattamenti ?: null, $pazId, $eventId]);
                $message = "Scheda clinica e anagrafica aggiornate.";
            }
        }
        elseif ($postAction === 'aggiorna_stato_e_triage') {
            if ($canModify) {
                $pazId = (int)$_POST['paziente_id'];
                $triageNuovo = $_POST['codice_triage_attuale'] ?? '';
                $nuovoStato = trim($_POST['stato_paziente'] ?? '');
                $motivazione = trim($_POST['motivazione_cambio'] ?? '');
                $statiPermessi = ['IN_ATTESA', 'IN_VISITA', 'ACCERTAMENTI', 'OSSERVAZIONE', 'PRONTO_USCITA', 'CHIUSO'];

                if ($triageNuovo === 'P1') {
                    $nuovoStato = 'IN_VISITA';
                }

                if (in_array($triageNuovo, ['P1', 'P2', 'P3', 'P0']) && in_array($nuovoStato, $statiPermessi)) {
                    $pdo->prepare("
                        UPDATE pma_pazienti 
                        SET codice_triage_attuale = ?, stato_paziente = ?, ora_evacuazione = IF(? = 'CHIUSO', NOW(), ora_evacuazione)
                        WHERE id = ? AND event_id = ?
                    ")->execute([$triageNuovo, $nuovoStato, $nuovoStato, $pazId, $eventId]);

                    $noteDiario = "Aggiornamento stato e triage: Triage " . $triageNuovo . " | Stato " . formatStatoPaziente($nuovoStato) . (!empty($motivazione) ? " - Motivazione: " . $motivazione : "");

                    $pdo->prepare("
                        INSERT INTO pma_diario_clinico 
                        (paziente_id, codice_triage_momento, note_evoluzione, operatore_id, operatore_nome, operatore_ruolo) 
                        VALUES (?, ?, ?, ?, ?, ?)
                    ")->execute([$pazId, $triageNuovo, $noteDiario, $userId, $userName, $userRole]);

                    $message = "Stato operativo e codice di triage aggiornati correttamente.";
                } else {
                    $error = "Dati non validi per l'aggiornamento.";
                }
            }
        }
        elseif ($postAction === 'registra_diario') {
            if ($canCreate || $canModify) {
                $pazId = (int)$_POST['paziente_id'];
                $triageNuovo = $_POST['codice_triage_attuale'];
                $paSist = !empty($_POST['pa_sistolica']) ? (int)$_POST['pa_sistolica'] : null;
                $paDiast = !empty($_POST['pa_diastolica']) ? (int)$_POST['pa_diastolica'] : null;
                $fc = !empty($_POST['frequenza_cardiaca']) ? (int)$_POST['frequenza_cardiaca'] : null;
                $fr = !empty($_POST['frequenza_respiratoria']) ? (int)$_POST['frequenza_respiratoria'] : null;
                $spo2A = !empty($_POST['spo2_aria']) ? (int)$_POST['spo2_aria'] : null;
                $spo2O2 = !empty($_POST['spo2_o2']) ? (int)$_POST['spo2_o2'] : null;
                $gcs = !empty($_POST['gcs']) ? (int)$_POST['gcs'] : null;
                $temp = !empty($_POST['temperatura']) ? (float)$_POST['temperatura'] : null;
                $etco2 = !empty($_POST['etco2']) ? (float)$_POST['etco2'] : null;
                $glicemia = !empty($_POST['glicemia']) ? (int)$_POST['glicemia'] : null;
                $dolore = isset($_POST['dolore']) && $_POST['dolore'] !== '' ? (int)$_POST['dolore'] : null;
                $note = trim($_POST['note_evoluzione'] ?? '');

                $pdo->prepare("
                    INSERT INTO pma_diario_clinico 
                    (paziente_id, codice_triage_momento, pa_sistolica, pa_diastolica, frequenza_cardiaca, frequenza_respiratoria, spo2_aria, spo2_o2, gcs, temperatura, etco2, glicemia, dolore, note_evoluzione, operatore_id, operatore_nome, operatore_ruolo) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([$pazId, $triageNuovo, $paSist, $paDiast, $fc, $fr, $spo2A, $spo2O2, $gcs, $temp, $etco2, $glicemia, $dolore, $note, $userId, $userName, $userRole]);

                $forzaInVisita = ($triageNuovo === 'P1');
                $sqlUpP = "UPDATE pma_pazienti SET codice_triage_attuale = ?";
                $paramsUpP = [$triageNuovo];

                if ($forzaInVisita) {
                    $sqlUpP .= ", stato_paziente = 'IN_VISITA'";
                }

                $sqlUpP .= " WHERE id = ? AND event_id = ?";
                $paramsUpP[] = $pazId;
                $paramsUpP[] = $eventId;

                $pdo->prepare($sqlUpP)->execute($paramsUpP);
                $message = "Rivalutazione clinica registrata correttamente.";
            }
        } 
        elseif ($postAction === 'prescrivi_farmaco') {
            $pazId = (int)$_POST['paziente_id'];
            $farmaco = trim($_POST['farmaco'] ?? '');
            $dose = trim($_POST['dose_prescritta'] ?? '');
            $via = trim($_POST['via_somministrazione'] ?? '');
            $medicoIdInput = (int)($_POST['medico_id'] ?? 0);
            $dataOraPrescrizione = trim($_POST['data_ora_prescrizione'] ?? '');

            if ($farmaco !== '' && $dose !== '' && $medicoIdInput > 0) {
                $medicoNomeTrovato = "Medico Evento";
                foreach ($volList as $v) {
                    if ((int)$v['id'] === $medicoIdInput) {
                        $medicoNomeTrovato = $v['cognome'] . ' ' . $v['nome'];
                        break;
                    }
                }

                $sqlPresc = "INSERT INTO pma_prescrizioni (paziente_id, farmaco, dose_prescritta, via_somministrazione, medico_id, medico_nome, stato";
                $sqlVals = "VALUES (?, ?, ?, ?, ?, ?, 'da_somministrare'";
                $params = [$pazId, $farmaco, $dose, $via, $medicoIdInput, $medicoNomeTrovato];

                if (!empty($dataOraPrescrizione)) {
                    $sqlPresc .= ", data_ora_prescrizione";
                    $sqlVals .= ", ?";
                    $params[] = $dataOraPrescrizione;
                }
                $sqlPresc .= ") ";
                $sqlVals .= ")";

                $pdo->prepare($sqlPresc . $sqlVals)->execute($params);
                $message = "Prescrizione medica registrata.";
            } else {
                $error = "Compila tutti i campi della prescrizione e seleziona il medico prescrittore.";
            }
        } 
        elseif ($postAction === 'somministra_terapia') {
            $prescId = (int)$_POST['prescrizione_id'];
            $somministratoreId = (int)($_POST['somministratore_id'] ?? 0);
            $dataOraSomministrazione = trim($_POST['data_ora_somministrazione'] ?? '');

            if ($somministratoreId > 0) {
                $somministratoreNome = "Sanitario";
                foreach ($volList as $v) {
                    if ((int)$v['id'] === $somministratoreId) {
                        $somministratoreNome = $v['cognome'] . ' ' . $v['nome'];
                        break;
                    }
                }

                $sqlSomm = "UPDATE pma_prescrizioni SET stato = 'somministrato', somministrata_da_id = ?, somministrata_da_nome = ?, registrato_da_id = ?, registrato_da_nome = ?";
                $params = [$somministratoreId, $somministratoreNome, $userId, $userName];

                if (!empty($dataOraSomministrazione)) {
                    $sqlSomm .= ", data_ora_somministrazione = ?";
                    $params[] = $dataOraSomministrazione;
                } else {
                    $sqlSomm .= ", data_ora_somministrazione = NOW()";
                }
                $sqlSomm .= " WHERE id = ?";
                $params[] = $prescId;

                $pdo->prepare($sqlSomm)->execute($params);
                $message = "Somministrazione registrata con successo.";
            } else {
                $error = "Seleziona quale sanitario ha somministrato la terapia.";
            }
        } 
        elseif ($postAction === 'chiudi_scheda_paziente') {
            if ($canModify) {
                $pazId = (int)$_POST['paziente_id'];
                $esitoUscita = trim($_POST['esito_uscita'] ?? '');
                $ospedale = trim($_POST['ospedale_destinazione'] ?? '');
                $vettore = trim($_POST['vettore_evacuazione'] ?? '');
                $codiceAssegnazione = trim($_POST['codice_assegnazione'] ?? '');
                $codiceSchedaAreu = trim($_POST['codice_scheda_areu'] ?? '');
                $codiceColoreMissione = trim($_POST['codice_colore_missione'] ?? '');
                $coloreUscita = trim($_POST['codice_colore_uscita'] ?? '');
                $noteChiusura = trim($_POST['note_chiusura'] ?? '');

                if ($esitoUscita === 'DECEDUTO') {
                    $oraDecesso = trim($_POST['ora_decesso'] ?? '');
                    $autorita = trim($_POST['autorita_avvisate'] ?? '');
                    $noteDecesso = trim($_POST['note_decesso'] ?? '');
                    $medicoAccId = (int)($_POST['decesso_medico_id'] ?? 0);
                    $medicoEsterno = trim($_POST['decesso_medico_esterno'] ?? '');
                    $codiceMissDecesso = trim($_POST['decesso_codice_missione'] ?? '');

                    $medicoStr = '';
                    if ($medicoAccId > 0) {
                        foreach ($mediciList as $m) {
                            if ((int)$m['id'] === $medicoAccId) {
                                $medicoStr = 'Dott. ' . $m['cognome'] . ' ' . $m['nome'] . ' (Medico Evento)';
                                break;
                            }
                        }
                    }
                    if (empty($medicoStr) && !empty($medicoEsterno)) {
                        $medicoStr = 'Dott. ' . $medicoEsterno . ' (Esterno / AREU)';
                    }
                    if (empty($medicoStr)) {
                        $medicoStr = 'Non specificato';
                    }

                    if (!empty($codiceMissDecesso)) {
                        $codiceAssegnazione = $codiceMissDecesso;
                    }
                    
                    $noteChiusura = trim("DECEDUTO IN LOCO (CODICE NERO). Ora accertamento: " . ($oraDecesso ?: 'N.D.') . 
                                         " | Medico Accertatore: " . $medicoStr . 
                                         (!empty($codiceMissDecesso) ? " | Codice Missione: " . $codiceMissDecesso : "") .
                                         " | Autorità: " . ($autorita ?: 'N.D.') . 
                                         ($noteDecesso ? " | Note: " . $noteDecesso : "") . 
                                         ($noteChiusura ? " | " . $noteChiusura : ""));
                }

                if ($esitoUscita !== '') {
                    $stmtClose = $pdo->prepare("
                        UPDATE pma_pazienti 
                        SET stato_paziente = 'CHIUSO', 
                            codice_triage_attuale = IF(? = 'DECEDUTO', 'P0', codice_triage_attuale),
                            esito_uscita = ?, 
                            ospedale_destinazione = ?, 
                            vettore_evacuazione = ?, 
                            codice_assegnazione = ?, 
                            codice_scheda_areu = ?, 
                            codice_colore_missione = ?, 
                            codice_colore_uscita = ?, 
                            note_chiusura = ?, 
                            ora_evacuazione = NOW() 
                        WHERE id = ? AND event_id = ?
                    ");
                    $stmtClose->execute([
                        $esitoUscita,
                        $esitoUscita,
                        $ospedale ?: null,
                        $vettore ?: null,
                        $codiceAssegnazione ?: null,
                        $codiceSchedaAreu ?: null,
                        $codiceColoreMissione ?: null,
                        $coloreUscita ?: null,
                        $noteChiusura ?: null,
                        $pazId,
                        $eventId
                    ]);
                    $message = "Scheda paziente chiusa con esito.";
                } else {
                    $error = "Seleziona l'esito di chiusura della scheda.";
                }
            }
        }
    }
}

$pazienti = [];
$counts = ['P1' => 0, 'P2' => 0, 'P3' => 0, 'P0' => 0, 'TOT' => 0, 'ATTIVI' => 0, 'CHIUSI' => 0];
$selectedId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$selectedPaziente = null;
$diarioClinico = [];
$prescrizioni = [];

try {
    $stmtP = $pdo->prepare("SELECT * FROM pma_pazienti WHERE event_id = ? ORDER BY FIELD(codice_triage_attuale, 'P1', 'P2', 'P3', 'P0'), id DESC");
    $stmtP->execute([$eventId]);
    $pazienti = $stmtP->fetchAll(PDO::FETCH_ASSOC);

    $counts['TOT'] = count($pazienti);
    foreach ($pazienti as $p) {
        $isChiuso = (($p['stato_paziente'] ?? '') === 'CHIUSO');
        if ($isChiuso) {
            $counts['CHIUSI']++;
        } else {
            $counts['ATTIVI']++;
        }
        // P1/P2/P3 indicano i pazienti ancora in carico. P0 resta il totale dei deceduti,
        // anche quando la scheda e' stata chiusa, cosi' il dato non sparisce dal riepilogo.
        if (($p['codice_triage_attuale'] ?? '') === 'P0') {
            $counts['P0']++;
        } elseif (!$isChiuso && isset($counts[$p['codice_triage_attuale']])) {
            $counts[$p['codice_triage_attuale']]++;
        }
    }

    if ($selectedId > 0) {
        $stSel = $pdo->prepare("SELECT * FROM pma_pazienti WHERE id = ? AND event_id = ?");
        $stSel->execute([$selectedId, $eventId]);
        $selectedPaziente = $stSel->fetch(PDO::FETCH_ASSOC);

        if ($selectedPaziente) {
            $stD = $pdo->prepare("SELECT * FROM pma_diario_clinico WHERE paziente_id = ? ORDER BY created_at DESC");
            $stD->execute([$selectedId]);
            $diarioClinico = $stD->fetchAll(PDO::FETCH_ASSOC);

            $stPr = $pdo->prepare("SELECT * FROM pma_prescrizioni WHERE paziente_id = ? ORDER BY id DESC");
            $stPr->execute([$selectedId]);
            $prescrizioni = $stPr->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Exception $ex) {
    // Ignorato
}
$isClosed = ($selectedPaziente && $selectedPaziente['stato_paziente'] === 'CHIUSO');

function formatStatoPaziente($stato) {
    switch ($stato) {
        case 'IN_ATTESA': return 'In Attesa';
        case 'IN_VISITA': return 'In Visita';
        case 'ACCERTAMENTI': return 'Accertamenti in Corso';
        case 'OSSERVAZIONE': return 'In Osservazione';
        case 'PRONTO_USCITA': return 'Pronto per Uscita';
        case 'CHIUSO': return 'Chiuso';
        default: return htmlspecialchars($stato);
    }
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Posto Medico Avanzato • <?= htmlspecialchars($eventName) ?></title>
        <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <style>
        :root {
            --cri-red: #E30613;
            --cri-dark: #b2040f;
            --bg-base: #f5f5f7;
            --card-bg: #ffffff;
            --text-main: #1d1d1f;
            --text-muted: #64748b;
            --border-color: #d2d2d7;
            --p1-color: #dc2626;
            --p2-color: #d97706;
            --p3-color: #166534;
            --p0-color: #111827;
        }

        

        

        .command-wrapper { 
            max-width: 1400px; 
            margin: 15px auto; 
            padding: 0 10px; 
        }

        .page-header-box { 
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border: 1px solid rgba(210, 210, 215, 0.6);
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            margin-bottom: 20px; 
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .page-header-box h1 { 
            color: var(--cri-red); 
            font-size: 1.4rem; 
            font-weight: 700;
            letter-spacing: -0.5px;
            margin: 0; 
        }

        .subtitle { 
            color: var(--text-muted); 
            font-size: 0.9rem; 
            margin-top: 4px; 
        }

        .header-actions {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }

        .triage-summary-bar { 
            display: grid; 
            grid-template-columns: repeat(3, 1fr);
            gap: 10px; 
            width: 100%; 
            margin-top: 15px; 
        }
        @media (max-width: 600px) {
            .triage-summary-bar {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        .triage-card-count { 
            padding: 10px 8px; 
            border-radius: 10px; 
            color: white; 
            text-align: center; 
            font-weight: 600;
            font-size: 0.8rem;
            box-shadow: 0 4px 12px rgba(0,0,0,0.05);
        }

        .bg-p1 { background: var(--p1-color); }
        .bg-p2 { background: var(--p2-color); }
        .bg-p3 { background: var(--p3-color); }
        .bg-p0 { background: var(--p0-color); }

        .card-panel { 
            background: var(--card-bg); 
            border-radius: 14px; 
            border: 1px solid var(--border-color); 
            padding: 20px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
            margin-bottom: 20px;
        }

        .search-box { 
            width: 100%; 
            padding: 12px; 
            border: 1px solid var(--border-color); 
            border-radius: 10px; 
            margin-bottom: 15px; 
            box-sizing: border-box; 
            font-size: 1rem; 
            background: #fafafa; 
        }
        

        .table-responsive {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        .table-custom { 
            width: 100%; 
            border-collapse: collapse; 
            font-size: 0.88rem; 
            white-space: nowrap;
        }
        .table-custom th, .table-custom td { 
            padding: 12px 10px; 
            border-bottom: 1px solid #eaeaea; 
            text-align: left; 
            vertical-align: middle; 
        }
        .table-custom th { 
            background: #fafafa; 
            color: var(--text-main); 
            font-size: 0.72rem; 
            text-transform: uppercase; 
            font-weight: 600; 
            letter-spacing: 0.5px;
            position: sticky;
            top: 0;
            z-index: 2;
        }

        .badge-triage { 
            padding: 4px 8px; 
            border-radius: 20px; 
            color: white; 
            font-weight: 600; 
            font-size: 0.7rem; 
            display: inline-block; 
        }

        .btn { 
            background: var(--cri-red); 
            color: white; 
            border: 0; 
            padding: 8px 16px; 
            border-radius: 8px; 
            font-weight: 600; 
            cursor: pointer; 
            text-decoration: none; 
            display: inline-flex; 
            align-items: center; 
            justify-content: center;
            gap: 6px; 
            font-size: 0.85rem;
            transition: background 0.2s;
            width: auto;
            text-align: center;
        }
        
        
        
        
        
        
        .btn-small { 
            padding: 6px 12px; 
            font-size: 0.8rem; 
            border-radius: 6px; 
        }

        .pma-tabs-nav {
            display: flex;
            gap: 6px;
            border-bottom: 2px solid var(--border-color);
            margin-bottom: 15px;
            padding-bottom: 5px;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        .pma-tab-btn {
            flex: 0 0 auto;
            background: #f1f1f3;
            border: none;
            padding: 10px 14px;
            font-size: 0.8rem;
            font-weight: 600;
            color: var(--text-muted);
            border-radius: 8px;
            cursor: pointer;
            text-align: center;
            white-space: nowrap;
            transition: all 0.2s;
        }
        .pma-tab-btn:hover {
            background: #e4e4e7;
            color: var(--text-main);
        }
        .pma-tab-btn.active {
            background: var(--cri-red);
            color: white;
        }
        .pma-tab-pane {
            display: none;
        }
        .pma-tab-pane.active {
            display: block;
        }

        .form-grid { 
            display: grid; 
            grid-template-columns: 1fr; 
            gap: 12px; 
            margin-bottom: 12px; 
        }
        @media(min-width: 600px) {
            .form-grid { grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); }
        }

        .form-group label { 
            display: block; 
            font-weight: 600; 
            font-size: 0.75rem; 
            margin-bottom: 6px; 
            color: var(--text-muted); 
            text-transform: uppercase; 
            letter-spacing: 0.5px;
        }
        .form-control { 
            width: 100%; 
            padding: 10px 12px; 
            border: 1px solid var(--border-color); 
            border-radius: 8px; 
            font-size: 0.95rem; 
            background: #fafafa; 
            font-family: inherit;
        }
        
        .form-control[readonly], .form-control:disabled { background: #f0f0f2; color: #555; }

        .msg { background: #f0fdf4; color: #166534; padding: 12px 15px; border-radius: 10px; margin-bottom: 15px; border: 1px solid #bbf7d0; font-weight: 500; font-size: 0.9rem; }
        .err { background: #fef2f2; color: #991b1b; padding: 12px 15px; border-radius: 10px; margin-bottom: 15px; border: 1px solid #fecaca; font-weight: 500; font-size: 0.9rem; }

        .modal-overlay { 
            display: none; 
            position: fixed; 
            top: 0; 
            left: 0; 
            width: 100%; 
            height: 100%; 
            background: rgba(0,0,0,0.5); 
            backdrop-filter: blur(4px); 
            z-index: 1000; 
            justify-content: center; 
            align-items: flex-end; 
            padding: 0;
        }
        @media(min-width: 768px) {
            .modal-overlay { align-items: center; padding: 15px; }
        }
        
        .modal-content { 
            background: white; 
            width: 100%; 
            max-width: 700px; 
            padding: 20px; 
            border-radius: 20px 20px 0 0; 
            max-height: 90vh; 
            overflow-y: auto; 
            border: 1px solid var(--border-color); 
            box-shadow: 0 15px 35px rgba(0,0,0,0.15);
            position: relative;
        }
        @media(min-width: 768px) {
            .modal-content { border-radius: 16px; padding: 30px; }
        }
        .modal-close { 
            position: absolute; 
            top: 15px; 
            right: 15px; 
            background: none; 
            border: none; 
            font-size: 1.8rem; 
            cursor: pointer; 
            color: var(--text-muted); 
            line-height: 1;
        }

        .timeline-card { 
            background: #ffffff; 
            border: 1px solid var(--border-color); 
            border-left: 4px solid var(--cri-red); 
            border-radius: 10px; 
            padding: 12px; 
            margin-bottom: 12px; 
            box-shadow: 0 2px 8px rgba(0,0,0,0.02); 
        }

        .vitals-grid { 
            display: grid; 
            grid-template-columns: repeat(3, 1fr); 
            gap: 6px; 
            background: #f8f9fa; 
            padding: 8px; 
            border-radius: 8px; 
            margin: 8px 0; 
            font-size: 0.75rem; 
            text-align: center; 
        }
        @media (min-width: 600px) {
            .vitals-grid { grid-template-columns: repeat(6, 1fr); }
        }
        .vital-item span { display: block; color: var(--text-muted); font-size: 0.62rem; text-transform: uppercase; }
        .vital-item strong { color: var(--text-main); font-size: 0.8rem; }

        .clinical-section-box { 
            background: #fcfcfc; 
            border: 1px solid var(--border-color); 
            border-radius: 10px; 
            padding: 15px; 
            margin-bottom: 15px; 
        }
        .clinical-row { display: grid; grid-template-columns: 1fr; gap: 12px; margin-bottom: 10px; }
        @media (min-width: 600px) { .clinical-row { grid-template-columns: 1fr 1fr; } }
        
        .section-title { 
            border-bottom: 1px solid #eaeaea; 
            padding-bottom: 6px; 
            margin: 15px 0 12px 0; 
            color: var(--text-muted); 
            font-size: 0.75rem; 
            text-transform: uppercase; 
            font-weight: 700; 
            letter-spacing: 0.5px; 
        }
    </style>
    <script>
        function openModal(modalId) {
            document.getElementById(modalId).classList.add('active');
        }
        function closeModal(modalId) {
            document.getElementById(modalId).classList.remove('active');
        }
        function extractBirthDateFromCF(cf) {
            if (!cf || cf.length < 11) return;
            cf = cf.toUpperCase();
            const yy = cf.substring(6, 8);
            const mChar = cf.substring(8, 9);
            let dd = parseInt(cf.substring(9, 11), 10);
            const months = {'A':1, 'B':2, 'C':3, 'D':4, 'E':5, 'H':6, 'L':7, 'M':8, 'P':9, 'R':10, 'S':11, 'T':12};
            if (!(mChar in months)) return;
            let m = months[mChar];
            if (dd > 40) dd -= 40;
            let y = parseInt(yy, 10);
            const currentYearShort = new Date().getFullYear() % 100;
            y += (y > currentYearShort ? 1900 : 2000);
            const dobInput = document.getElementById('data_nascita_gate');
            if (dobInput && !dobInput.value) {
                const mStr = String(m).padStart(2, '0');
                const dStr = String(dd).padStart(2, '0');
                dobInput.value = `${y}-${mStr}-${dStr}`;
                calcAge(dobInput.value);
            }
        }
        function calcAge(val) {
            if (!val) return;
            const dob = new Date(val);
            const diff = Date.now() - dob.getTime();
            const age = new Date(diff).getUTCFullYear() - 1970;
            const etaInput = document.getElementById('eta_input_gate');
            if (etaInput && age >= 0 && age <= 130) {
                etaInput.value = age;
            }
        }
        function toggleEsitoFields(val) {
            document.getElementById('ospedaleContainer').style.display = (val === 'TRASFERIMENTO_OSPEDALE') ? 'block' : 'none';
            document.getElementById('coloreContainer').style.display = (val === 'DIMESSO_DOMICILIO') ? 'block' : 'none';
            document.getElementById('decessoContainer').style.display = (val === 'DECEDUTO') ? 'block' : 'none';
        }
        function switchTab(tabId) {
            document.querySelectorAll('.pma-tab-pane').forEach(pane => pane.classList.remove('active'));
            document.querySelectorAll('.pma-tab-btn').forEach(btn => btn.classList.remove('active'));
            document.getElementById(tabId).classList.add('active');
            event.currentTarget.classList.add('active');
        }
        function handleUnifiedTriageChange(selectEl) {
            const form = selectEl.closest('form');
            if (form) {
                const statoSelect = form.querySelector('#unifiedStatoSelect');
                if (statoSelect) {
                    if (selectEl.value === 'P1') {
                        statoSelect.value = 'IN_VISITA';
                        statoSelect.disabled = true;
                        let hiddenStato = form.querySelector('input[name="stato_paziente"][type="hidden"]');
                        if (!hiddenStato) {
                            hiddenStato = document.createElement('input');
                            hiddenStato.type = 'hidden';
                            hiddenStato.name = 'stato_paziente';
                            form.appendChild(hiddenStato);
                        }
                        hiddenStato.value = 'IN_VISITA';
                    } else {
                        statoSelect.disabled = false;
                        let hiddenStato = form.querySelector('input[name="stato_paziente"][type="hidden"]');
                        if (hiddenStato) hiddenStato.remove();
                    }
                }
            }
        }
    </script>
</head>
<body>
    <?php include 'nav.php'; ?>
    <div class="command-wrapper">
        <div class="page-header-box">
            <div>
                <h1>Posto Medico Avanzato (PMA)</h1>
                <p class="subtitle">Evento: <strong><?= htmlspecialchars($eventName) ?></strong> • Gestione Operativa e Clinica.</p>
            </div>
            <div class="header-actions">
                <a href="pma_monitor.php" target="_blank" class="btn" style="background:#0284c7;">Monitor</a>
                <a href="pma_report_pdf.php?type=registro" target="_blank" rel="noopener" data-no-loading class="btn btn-secondary">Anteprima Registro PDF</a> <a href="pma_report_pdf.php?type=registro&download=1" download data-no-loading class="btn btn-secondary">Scarica Registro PDF</a>
                <?php if ($canCreate && !$isVolunteer): ?>
                    <button type="button" class="btn" onclick="openModal('gateModal')">+ Gate Inizio Triage</button>
                <?php endif; ?>
            </div>
            <div class="triage-summary-bar">
                <div class="triage-card-count" style="background:#334155;">In carico: <?= $counts['ATTIVI'] ?? 0 ?></div>
                <div class="triage-card-count bg-p1">P1 Rossi in carico: <?= $counts['P1'] ?? 0 ?></div>
                <div class="triage-card-count bg-p2">P2 Gialli in carico: <?= $counts['P2'] ?? 0 ?></div>
                <div class="triage-card-count bg-p3">P3 Verdi in carico: <?= $counts['P3'] ?? 0 ?></div>
                <div class="triage-card-count bg-p0">P0 Deceduti totali: <?= $counts['P0'] ?? 0 ?></div>
                <div class="triage-card-count" style="background:#64748b;">Schede chiuse: <?= $counts['CHIUSI'] ?? 0 ?></div>
            </div>
        </div>

        <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php if (!$selectedPaziente): ?>
            <!-- LISTA PAZIENTI -->
            <div class="card-panel">
                <h2 style="font-size: 1.05rem; margin-bottom: 12px; font-weight: 700;">Pazienti dell'evento (in carico: <?= $counts['ATTIVI'] ?? 0 ?>, chiusi: <?= $counts['CHIUSI'] ?? 0 ?>)</h2>
                <input type="text" id="searchPazienti" class="search-box" placeholder="Cerca per codice, cognome, stato...">
                <div class="table-responsive">
                    <table class="table-custom" id="tablePazienti">
                        <thead>
                            <tr>
                                <th>Codice</th>
                                <th>Anagrafica</th>
                                <th>Triage</th>
                                <th>Stato</th>
                                <th>Azione</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($pazienti)): ?>
                                <tr><td colspan="5" style="text-align: center; color: var(--text-muted); padding: 25px;">Nessun paziente presente.</td></tr>
                            <?php else: ?>
                                <?php foreach ($pazienti as $p): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($p['codice_pma']) ?></strong></td>
                                        <td><?= htmlspecialchars(($p['cognome'] ?? '') . ' ' . ($p['nome'] ?? '')) ?></td>
                                        <td><span class="badge-triage bg-<?= strtolower(htmlspecialchars($p['codice_triage_attuale'])) ?>"><?= htmlspecialchars($p['codice_triage_attuale']) ?></span></td>
                                        <td>
                                            <?php if ($p['stato_paziente'] === 'CHIUSO'): ?>
                                                <span style="font-size:0.7rem; font-weight:bold; color:#4b5563;">CHIUSO (<?= htmlspecialchars($p['esito_uscita'] ?? '') ?>)</span>
                                            <?php else: ?>
                                                <span style="font-size:0.75rem; font-weight:600; color:#1d4ed8; background:#eff6ff; padding:3px 6px; border-radius:6px; display:inline-block;"><?= formatStatoPaziente($p['stato_paziente']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><a href="pma.php?id=<?= (int)$p['id'] ?>" class="btn btn-small" style="background:#0284c7;">Apri</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php else: ?>
            <!-- SCHEDA SINGOLO PAZIENTE -->
            <div class="card-panel">
                <a href="pma.php" class="btn btn-secondary" style="margin-bottom: 15px;">Torna alla lista pazienti</a>

                <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 15px; border-bottom: 1px solid #eee; padding-bottom: 12px; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <h2 style="font-size: 1.15rem; color: var(--text-main); margin: 0; font-weight: 700; word-break: break-all;"><?= htmlspecialchars($selectedPaziente['codice_pma']) ?> - <?= htmlspecialchars(($selectedPaziente['cognome'] ?? '') . ' ' . ($selectedPaziente['nome'] ?? '')) ?></h2>
                        <p style="font-size: 0.82rem; color: var(--text-muted); margin-top: 4px;">Ingresso: <?= date('d/m/Y H:i', strtotime($selectedPaziente['ora_ingresso'])) ?> • Stato: <strong style="color:#2563eb;"><?= formatStatoPaziente($selectedPaziente['stato_paziente']) ?></strong> • Triage: <span class="badge-triage bg-<?= strtolower(htmlspecialchars($selectedPaziente['codice_triage_attuale'])) ?>"><?= htmlspecialchars($selectedPaziente['codice_triage_attuale']) ?></span></p>
                    </div>
                    <a href="pma_report_pdf.php?type=paziente&id=<?= (int)$selectedPaziente['id'] ?>" target="_blank" rel="noopener" data-no-loading class="btn btn-small btn-success">Anteprima Scheda PDF</a> <a href="pma_report_pdf.php?type=paziente&id=<?= (int)$selectedPaziente['id'] ?>&download=1" download data-no-loading class="btn btn-small btn-success">Scarica Scheda PDF</a>
                </div>

                <!-- MODULO UNIFICATO STATO OPERATIVO E TRIAGE -->
                <?php if (!$isClosed && !$isVolunteer && $canModify): ?>
                    <form method="POST" style="background:#eff6ff; padding:15px; border-radius:12px; border:1px solid #bfdbfe; margin-bottom:15px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="action" value="aggiorna_stato_e_triage">
                        <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                        <div style="font-weight:700; font-size:0.8rem; text-transform:uppercase; color:#1d4ed8; margin-bottom:10px; letter-spacing:0.5px;">Gestione Congiunta Triage e Stato</div>
                        
                        <div style="display:grid; grid-template-columns: 1fr 1fr 2fr auto; gap:10px; align-items:center;">
                            <div class="form-group u-m-0">
                                <label style="font-size:0.7rem; color:#1d4ed8; font-weight:700;">Codice Triage</label>
                                <select name="codice_triage_attuale" class="form-control" onchange="handleUnifiedTriageChange(this)" required>
                                    <option value="P1" <?= $selectedPaziente['codice_triage_attuale'] === 'P1' ? 'selected' : '' ?>>P1 - Rosso</option>
                                    <option value="P2" <?= $selectedPaziente['codice_triage_attuale'] === 'P2' ? 'selected' : '' ?>>P2 - Giallo</option>
                                    <option value="P3" <?= $selectedPaziente['codice_triage_attuale'] === 'P3' ? 'selected' : '' ?>>P3 - Verde</option>
                                    <option value="P0" <?= $selectedPaziente['codice_triage_attuale'] === 'P0' ? 'selected' : '' ?>>P0 - Nero</option>
                                </select>
                            </div>

                            <div class="form-group u-m-0">
                                <label style="font-size:0.7rem; color:#1d4ed8; font-weight:700;">Stato Operativo</label>
                                <select name="stato_paziente" id="unifiedStatoSelect" class="form-control" <?= $selectedPaziente['codice_triage_attuale'] === 'P1' ? 'disabled' : '' ?> required>
                                    <option value="IN_ATTESA" <?= $selectedPaziente['stato_paziente'] === 'IN_ATTESA' ? 'selected' : '' ?>>In Attesa</option>
                                    <option value="IN_VISITA" <?= ($selectedPaziente['stato_paziente'] === 'IN_VISITA' || $selectedPaziente['codice_triage_attuale'] === 'P1') ? 'selected' : '' ?>>In Visita</option>
                                    <option value="ACCERTAMENTI" <?= $selectedPaziente['stato_paziente'] === 'ACCERTAMENTI' ? 'selected' : '' ?>>Accertamenti in Corso</option>
                                    <option value="OSSERVAZIONE" <?= $selectedPaziente['stato_paziente'] === 'OSSERVAZIONE' ? 'selected' : '' ?>>In Osservazione</option>
                                    <option value="PRONTO_USCITA" <?= $selectedPaziente['stato_paziente'] === 'PRONTO_USCITA' ? 'selected' : '' ?>>Pronto per Uscita</option>
                                </select>
                                <?php if ($selectedPaziente['codice_triage_attuale'] === 'P1'): ?>
                                    <input type="hidden" name="stato_paziente" value="IN_VISITA">
                                <?php endif; ?>
                            </div>

                            <div class="form-group u-m-0">
                                <label style="font-size:0.7rem; color:#1d4ed8; font-weight:700;">Motivazione / Note</label>
                                <input type="text" name="motivazione_cambio" class="form-control" placeholder="Inserisci motivazione..." required>
                            </div>

                            <div style="align-self:end;">
                                <button type="submit" class="btn" style="background:#1d4ed8; height:38px;">Salva</button>
                            </div>
                        </div>
                    </form>
                <?php endif; ?>

                <div class="pma-tabs-nav">
                    <button class="pma-tab-btn active" onclick="switchTab('tabClinica')">Clinica & Diario</button>
                    <button class="pma-tab-btn" onclick="switchTab('tabTerapie')">Terapie</button>
                    <button class="pma-tab-btn" onclick="switchTab('tabUscita')">Chiusura</button>
                </div>

                <!-- TAB 1: CLINICA E DIARIO -->
                <div id="tabClinica" class="pma-tab-pane active">
                    <div class="clinical-section-box">
                        <div style="font-weight:700; font-size:0.8rem; text-transform:uppercase; margin-bottom:10px; color:var(--text-main); letter-spacing:0.5px;">Clinica & Anamnesi</div>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="aggiorna_anagrafica_clinica">
                            <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">

                            <div class="form-grid" style="grid-template-columns: repeat(4, 1fr); margin-bottom: 10px;">
                                <div class="form-group"><label>Peso (kg)</label><input type="number" step="0.1" name="peso" class="form-control" value="<?= htmlspecialchars($selectedPaziente['peso'] ?? '') ?>" <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>></div>
                                <div class="form-group"><label>Altezza (cm)</label><input type="number" name="altezza" class="form-control" value="<?= htmlspecialchars($selectedPaziente['altezza'] ?? '') ?>" <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>></div>
                                <div class="form-group"><label>Sesso</label><input type="text" class="form-control" readonly value="<?= htmlspecialchars($selectedPaziente['sesso'] ?? '') ?>"></div>
                                <div class="form-group"><label>Età</label><input type="text" class="form-control" readonly value="<?= htmlspecialchars($selectedPaziente['eta_presunta'] ?? '') ?>"></div>
                            </div>

                            <div class="clinical-row">
                                <div class="form-group"><label>Sintomi</label><textarea name="sintomi" class="form-control" rows="2" placeholder="Sintomi..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['sintomi'] ?? '') ?></textarea></div>
                                <div class="form-group"><label>Diagnosi</label><textarea name="diagnosi" class="form-control" rows="2" placeholder="Diagnosi..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['diagnosi'] ?? '') ?></textarea></div>
                            </div>

                            <div class="clinical-row">
                                <div class="form-group"><label>Trattamenti</label><textarea name="trattamenti" class="form-control" rows="2" placeholder="Trattamenti..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['trattamenti'] ?? '') ?></textarea></div>
                                <div class="form-group"><label>Allergie</label><textarea name="allergie" class="form-control" rows="2" placeholder="Allergie..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['allergie'] ?? '') ?></textarea></div>
                            </div>

                            <div class="clinical-row">
                                <div class="form-group"><label>Patologie Croniche</label><textarea name="patologie_croniche" class="form-control" rows="2" placeholder="Patologie..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['patologie_croniche'] ?? '') ?></textarea></div>
                                <div class="form-group"><label>Terapie in Corso</label><textarea name="terapie_corso" class="form-control" rows="2" placeholder="Terapie..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['terapie_corso'] ?? '') ?></textarea></div>
                            </div>

                            <?php if ($canModify && !$isClosed && !$isVolunteer): ?>
                                <button type="submit" class="btn btn-small btn-secondary" style="margin-top:5px;">Salva Anamnesi</button>
                            <?php endif; ?>
                        </form>
                    </div>

                    <?php if (!$isClosed && !$isVolunteer): ?>
                        <form method="POST" style="background: #fafafa; padding: 12px; border-radius: 12px; border: 1px solid var(--border-color); margin-bottom: 15px;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="registra_diario">
                            <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                            <div style="font-weight:700; font-size:0.75rem; text-transform:uppercase; margin-bottom:10px; color:var(--text-muted); letter-spacing:0.5px;">Nuova Rivalutazione & Parametri</div>
                            
                            <div class="form-grid" style="grid-template-columns: repeat(6, 1fr);">
                                <div class="form-group"><label>Triage</label>
                                    <select name="codice_triage_attuale" class="form-control">
                                        <option value="P1" <?= ($selectedPaziente['codice_triage_attuale'] ?? '') === 'P1' ? 'selected' : '' ?>>P1</option>
                                        <option value="P2" <?= ($selectedPaziente['codice_triage_attuale'] ?? '') === 'P2' ? 'selected' : '' ?>>P2</option>
                                        <option value="P3" <?= ($selectedPaziente['codice_triage_attuale'] ?? '') === 'P3' ? 'selected' : '' ?>>P3</option>
                                        <option value="P0" <?= ($selectedPaziente['codice_triage_attuale'] ?? '') === 'P0' ? 'selected' : '' ?>>P0</option>
                                    </select>
                                </div>
                                <div class="form-group"><label>PA Sist.</label><input type="number" name="pa_sistolica" class="form-control" placeholder="mmHg"></div>
                                <div class="form-group"><label>PA Diast.</label><input type="number" name="pa_diastolica" class="form-control" placeholder="mmHg"></div>
                                <div class="form-group"><label>FC</label><input type="number" name="frequenza_cardiaca" class="form-control" placeholder="bpm"></div>
                                <div class="form-group"><label>FR</label><input type="number" name="frequenza_respiratoria" class="form-control" placeholder="atti/m"></div>
                                <div class="form-group"><label>Temp (°C)</label><input type="number" step="0.1" name="temperatura" class="form-control" placeholder="°C"></div>
                            </div>

                            <div class="form-grid" style="grid-template-columns: repeat(6, 1fr); margin-top:8px;">
                                <div class="form-group"><label>SpO₂ (A)</label><input type="number" name="spo2_aria" class="form-control" placeholder="%"></div>
                                <div class="form-group"><label>SpO₂ (O₂)</label><input type="number" name="spo2_o2" class="form-control" placeholder="%"></div>
                                <div class="form-group"><label>GCS</label><input type="number" name="gcs" class="form-control" placeholder="3-15"></div>
                                <div class="form-group"><label>EtCO₂</label><input type="number" step="0.1" name="etco2" class="form-control" placeholder="mmHg"></div>
                                <div class="form-group"><label>Glicemia</label><input type="number" name="glicemia" class="form-control" placeholder="mg/dl"></div>
                                <div class="form-group"><label>Dolore</label><input type="number" min="0" max="10" name="dolore" class="form-control" placeholder="0-10"></div>
                            </div>

                            <div class="form-group" style="margin-top: 10px; margin-bottom: 10px;">
                                <label>Note Evoluzione / Trattamento *</label>
                                <input type="text" name="note_evoluzione" class="form-control" required placeholder="Descrivi quadro clinico...">
                            </div>
                            <button type="submit" class="btn btn-small">Registra nel Diario</button>
                        </form>
                    <?php endif; ?>

                    <div style="margin-top: 15px;">
                        <div class="section-title">Cronologia Diario Clinico</div>
                        <div>
                            <?php if (empty($diarioClinico)): ?>
                                <p style="color:var(--text-muted); font-size:0.85rem;">Nessuna rivalutazione registrata.</p>
                            <?php else: ?>
                                <?php foreach ($diarioClinico as $dc): ?>
                                    <div class="timeline-card">
                                        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom: 1px solid #eee; padding-bottom: 6px; margin-bottom: 6px;">
                                            <div>
                                                <span style="font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase; font-weight: 700;">Triage:</span>
                                                <span class="badge-triage bg-<?= strtolower(htmlspecialchars($dc['codice_triage_momento'])) ?>"><?= htmlspecialchars($dc['codice_triage_momento']) ?></span>
                                            </div>
                                            <div style="font-size:0.75rem; color:var(--text-muted);">
                                                <?= date('d/m • H:i', strtotime($dc['created_at'])) ?>
                                            </div>
                                        </div>

                                        <div class="vitals-grid">
                                            <div class="vital-item"><span>PA</span><strong><?= htmlspecialchars($dc['pa_sistolica'] ?? '-') ?>/<?= htmlspecialchars($dc['pa_diastolica'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>FC</span><strong><?= htmlspecialchars($dc['frequenza_cardiaca'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>FR</span><strong><?= htmlspecialchars($dc['frequenza_respiratoria'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>SpO₂ A</span><strong><?= htmlspecialchars($dc['spo2_aria'] ?? '-') ?>%</strong></div>
                                            <div class="vital-item"><span>SpO₂ O₂</span><strong><?= htmlspecialchars($dc['spo2_o2'] ?? '-') ?>%</strong></div>
                                            <div class="vital-item"><span>Temp</span><strong><?= htmlspecialchars($dc['temperatura'] ?? '-') ?>°C</strong></div>
                                            <div class="vital-item"><span>GCS</span><strong><?= htmlspecialchars($dc['gcs'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>EtCO₂</span><strong><?= htmlspecialchars($dc['etco2'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>Glic.</span><strong><?= htmlspecialchars($dc['glicemia'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>Dolore</span><strong><?= htmlspecialchars($dc['dolore'] ?? '-') ?></strong></div>
                                        </div>

                                        <p style="margin: 6px 0; font-size: 0.85rem; color: var(--text-main); line-height: 1.4; word-break: break-word;"><?= nl2br(htmlspecialchars($dc['note_evoluzione'])) ?></p>
                                        
                                        <div style="font-size: 0.7rem; color: var(--text-muted); text-align: right; border-top: 1px dashed #f0f0f0; padding-top: 4px; margin-top: 4px;">
                                            Operatore: <strong><?= htmlspecialchars($dc['operatore_nome']) ?></strong>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- TAB 2: TERAPIE E PRESCRIZIONI -->
                <div id="tabTerapie" class="pma-tab-pane">
                    <div style="margin-bottom: 15px;">
                        <div class="section-title u-mt-0">Prescrizioni Farmacologiche</div>
                        
                        <?php if (!$isClosed && !$isVolunteer): ?>
                            <form method="POST" style="background:#f0fdf4; padding:12px; border-radius:12px; border:1px solid #bbf7d0; margin-bottom:12px;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                <input type="hidden" name="action" value="prescrivi_farmaco">
                                <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                                <div style="font-weight:700; font-size:0.75rem; text-transform:uppercase; color:#166534; margin-bottom:8px; letter-spacing:0.5px;">Nuova Prescrizione</div>
                                <div style="display:grid; grid-template-columns: 2fr 1fr 1fr; gap:8px; margin-bottom:8px;">
                                    <input type="text" name="farmaco" placeholder="Farmaco *" class="form-control" required>
                                    <input type="text" name="dose_prescritta" placeholder="Dosaggio *" class="form-control" required>
                                    <input type="text" name="via_somministrazione" placeholder="Via *" class="form-control" required>
                                </div>
                                <div style="display:grid; grid-template-columns: 2fr 1fr auto; gap:8px; align-items:center;">
                                    <select name="medico_id" class="form-control" required>
                                        <option value="">-- Seleziona Medico --</option>
                                        <?php foreach ($mediciList as $m): ?>
                                            <option value="<?= (int)$m['id'] ?>">Dott. <?= htmlspecialchars(($m['cognome'] ?? '') . ' ' . ($m['nome'] ?? '')) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="datetime-local" name="data_ora_prescrizione" class="form-control" value="<?= date('Y-m-d\TH:i') ?>">
                                    <button type="submit" class="btn btn-small" style="background:#2563eb;">Prescrivi</button>
                                </div>
                            </form>
                        <?php endif; ?>

                        <div>
                            <ul style="list-style:none; font-size:0.85rem;">
                                <?php if (empty($prescrizioni)): ?>
                                    <li style="color:var(--text-muted); text-align:center; padding:15px;">Nessuna prescrizione registrata.</li>
                                <?php else: ?>
                                    <?php foreach ($prescrizioni as $pr): ?>
                                        <li style="padding: 10px; border: 1px solid var(--border-color); background:#fff; border-radius:10px; margin-bottom:8px;">
                                            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; flex-wrap:wrap;">
                                                <div>
                                                    <strong><?= htmlspecialchars($pr['farmaco']) ?></strong> (<?= htmlspecialchars($pr['dose_prescritta']) ?> - <?= htmlspecialchars($pr['via_somministrazione']) ?>)
                                                    <br><span style="color:var(--text-muted); font-size:0.7rem;">Prescritto da: <strong><?= htmlspecialchars($pr['medico_nome']) ?></strong></span>
                                                </div>
                                                <div>
                                                    <?php if (($pr['stato'] ?? '') === 'da_somministrare' && !$isClosed && !$isVolunteer): ?>
                                                        <form method="POST" style="background:#fffbeb; padding:8px; border-radius:8px; border:1px solid #fde68a;">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                            <input type="hidden" name="action" value="somministra_terapia">
                                                            <input type="hidden" name="prescrizione_id" value="<?= (int)$pr['id'] ?>">
                                                            <select name="somministratore_id" class="form-control" style="font-size:0.8rem; margin-bottom:6px;" required>
                                                                <option value="">-- Chi ha somministrato? --</option>
                                                                <?php foreach ($infermieriList as $inf): ?>
                                                                    <option value="<?= (int)$inf['id'] ?>"><?= htmlspecialchars(($inf['cognome'] ?? '') . ' ' . ($inf['nome'] ?? '')) ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                            <input type="datetime-local" name="data_ora_somministrazione" class="form-control" style="font-size:0.8rem; margin-bottom:6px;" value="<?= date('Y-m-d\TH:i') ?>">
                                                            <button type="submit" class="btn btn-small btn-success" style="width:100%;">Conferma</button>
                                                        </form>
                                                    <?php else: ?>
                                                        <div style="text-align:right;">
                                                            <span style="color:#166534; font-weight:bold; font-size:0.75rem;">Somministrato</span>
                                                            <br><span style="font-size:0.7rem; color:var(--text-muted);"><?= htmlspecialchars($pr['somministrata_da_nome'] ?? '') ?></span>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </li>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </ul>
                        </div>
                    </div>
                </div>

                <!-- TAB 3: CHIUSURA ED ESITO -->
                <div id="tabUscita" class="pma-tab-pane">
                    <?php if ($isClosed): ?>
                        <div style="background:#f3f4f6; padding:15px; border-radius:12px; border:1px solid #d1d5db;">
                            <div style="font-weight:700; font-size:0.9rem; text-transform:uppercase; color:#374151; margin-bottom:8px; letter-spacing:0.5px;">Scheda Paziente Chiusa</div>
                            <p style="font-size:0.85rem; margin-bottom:4px;"><strong>Esito:</strong> <?= htmlspecialchars(str_replace('_', ' ', $selectedPaziente['esito_uscita'] ?? 'N.D.')) ?></p>
                            <?php if (!empty($selectedPaziente['ospedale_destinazione'])): ?>
                                <p style="font-size:0.85rem; margin-bottom:4px;"><strong>Ospedale:</strong> <?= htmlspecialchars($selectedPaziente['ospedale_destinazione']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($selectedPaziente['vettore_evacuazione'])): ?>
                                <p style="font-size:0.85rem; margin-bottom:4px;"><strong>Mezzo:</strong> <?= htmlspecialchars($selectedPaziente['vettore_evacuazione']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($selectedPaziente['note_chiusura'])): ?>
                                <p style="font-size:0.85rem; margin-bottom:4px;"><strong>Note:</strong> <?= htmlspecialchars($selectedPaziente['note_chiusura']) ?></p>
                            <?php endif; ?>
                            <p style="font-size:0.75rem; color:var(--text-muted); margin-top:8px;">Chiusura: <?= date('d/m/Y H:i', strtotime($selectedPaziente['ora_evacuazione'])) ?></p>
                        </div>
                    <?php elseif ($canModify && !$isVolunteer): ?>
                        <form method="POST" style="background:#fef2f2; padding:15px; border-radius:12px; border:1px solid #fecaca;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                            <input type="hidden" name="action" value="chiudi_scheda_paziente">
                            <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                            <div style="font-weight:700; font-size:0.85rem; text-transform:uppercase; color:#991b1b; margin-bottom:10px; letter-spacing:0.5px;">Chiusura Scheda & Uscita</div>
                            
                            <div class="form-group" style="margin-bottom:12px;">
                                <label>Esito / Modalità di Uscita *</label>
                                <select name="esito_uscita" class="form-control" id="esitoSelect" onchange="toggleEsitoFields(this.value)" required>
                                    <option value="">-- Seleziona esito --</option>
                                    <option value="TRASFERIMENTO_OSPEDALE">Trasferimento in Ospedale</option>
                                    <option value="DIMESSO_DOMICILIO">Dimesso a Domicilio</option>
                                    <option value="RIFIUTO_TRATTAMENTO">Rifiuto Visita / Allontanamento</option>
                                    <option value="DECEDUTO">Codice Nero / Decesso in Loco</option>
                                </select>
                            </div>

                            <div id="ospedaleContainer" style="display:none; background:#fff; padding:12px; border-radius:10px; border:1px solid #fecaca; margin-bottom:12px;">
                                <div style="font-weight:bold; font-size:0.75rem; color:#991b1b; text-transform:uppercase; margin-bottom:8px;">Dettagli Trasferimento</div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr; margin-bottom:8px;">
                                    <div class="form-group"><label>Ospedale Ricevente *</label><input type="text" name="ospedale_destinazione" class="form-control" placeholder="Es. Ospedale Niguarda"></div>
                                    <div class="form-group">
                                        <label>Mezzo / Vettore *</label>
                                        <select name="vettore_evacuazione" class="form-control">
                                            <option value="">-- Seleziona --</option>
                                            <?php foreach ($squadreList as $sq): ?>
                                                <option value="<?= htmlspecialchars(($sq['nome_squadra'] ?? '') . ' (' . ($sq['tipo_squadra'] ?? '') . ')') ?>">
                                                    <?= htmlspecialchars(($sq['nome_squadra'] ?? '') . ' (' . ($sq['tipo_squadra'] ?? '') . ')') ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr 1fr;">
                                    <div class="form-group">
                                        <label>Colore Missione *</label>
                                        <select name="codice_colore_missione" class="form-control">
                                            <option value="">-- Seleziona --</option>
                                            <option value="ROSSO">Rosso</option>
                                            <option value="GIALLO">Giallo</option>
                                            <option value="VERDE">Verde</option>
                                            <option value="BIANCO">Bianco</option>
                                        </select>
                                    </div>
                                    <div class="form-group"><label>Codice Missione</label><input type="text" name="codice_assegnazione" class="form-control" placeholder="Es. MISS-001"></div>
                                    <div class="form-group"><label>Scheda AREU</label><input type="text" name="codice_scheda_areu" class="form-control" placeholder="Es. AREU-123"></div>
                                </div>
                            </div>

                            <div id="coloreContainer" style="display:none; background:#fff; padding:12px; border-radius:10px; border:1px solid #fecaca; margin-bottom:12px;">
                                <div style="font-weight:bold; font-size:0.75rem; color:#991b1b; text-transform:uppercase; margin-bottom:8px;">Dimissione in Loco</div>
                                <div class="form-group">
                                    <label>Codice Colore Esito (PS) *</label>
                                    <select name="codice_colore_uscita" class="form-control">
                                        <option value="">-- Seleziona --</option>
                                        <option value="BIANCO">Codice Bianco</option>
                                        <option value="VERDE">Codice Verde</option>
                                        <option value="GIALLO">Codice Giallo</option>
                                    </select>
                                </div>
                            </div>

                            <div id="decessoContainer" style="display:none; background:#fff; padding:12px; border-radius:10px; border:1px solid #fecaca; margin-bottom:12px;">
                                <div style="font-weight:bold; font-size:0.75rem; color:#991b1b; text-transform:uppercase; margin-bottom:8px;">Codice Nero / Decesso</div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr; margin-bottom:8px;">
                                    <div class="form-group"><label>Ora Accertamento</label><input type="time" name="ora_decesso" class="form-control"></div>
                                    <div class="form-group"><label>Codice Missione AREU</label><input type="text" name="decesso_codice_missione" class="form-control" placeholder="Es. MISS-AREU"></div>
                                </div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr; margin-bottom:8px;">
                                    <div class="form-group">
                                        <label>Medico Accertatore</label>
                                        <select name="decesso_medico_id" class="form-control">
                                            <option value="">-- Seleziona --</option>
                                            <?php foreach ($mediciList as $med): ?>
                                                <option value="<?= (int)$med['id'] ?>">Dott. <?= htmlspecialchars(($med['cognome'] ?? '') . ' ' . ($med['nome'] ?? '')) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="form-group"><label>Medico Esterno</label><input type="text" name="decesso_medico_esterno" class="form-control" placeholder="Nome / Matricola"></div>
                                </div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr;">
                                    <div class="form-group"><label>Autorità Avvisate</label><input type="text" name="autorita_avvisate" class="form-control" placeholder="Carabinieri / 118"></div>
                                    <div class="form-group"><label>Note Medico-Legali</label><input type="text" name="note_decesso" class="form-control" placeholder="Dettagli..."></div>
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom:12px;">
                                <label>Note / Verbale di Uscita</label>
                                <textarea name="note_chiusura" class="form-control" rows="2" placeholder="Annotazioni..."></textarea>
                            </div>

                            <button type="submit" class="btn btn-small" style="background:#991b1b;">Conferma Chiusura</button>
                        </form>
                    <?php endif; ?>
                </div>

            </div>
        <?php endif; ?>
    </div>

    <!-- MODALE GATE -->
    <?php if (!$isVolunteer && $canCreate): ?>
    <div id="gateModal" class="modal-overlay">
        <div class="modal-content">
            <button type="button" class="modal-close" onclick="closeModal('gateModal')">&times;</button>
            <h2 style="color:var(--cri-red); font-size:1.15rem; margin-bottom:15px; font-weight:700;">Gate PMA • Triage d'Ingresso</h2>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="accettazione_gate">

                <div class="form-group" style="margin-bottom:12px;">
                    <label>Operatore di Gate *</label>
                    <select name="operatore_gate_id" class="form-control" required>
                        <option value="">-- Seleziona operatore --</option>
                        <?php foreach ($volList as $v): ?>
                            <option value="<?= (int)$v['id'] ?>"><?= htmlspecialchars(($v['cognome'] ?? '') . ' ' . ($v['nome'] ?? '') . ' (' . ($v['specializzazione'] ?? 'Sanitario') . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-grid">
                    <div class="form-group"><label>Triage Iniziale *</label>
                        <select name="codice_triage" class="form-control" onchange="handleUnifiedTriageChange(this)" required>
                            <option value="P3" selected>P3 - Verde</option>
                            <option value="P2">P2 - Giallo</option>
                            <option value="P1">P1 - Rosso</option>
                            <option value="P0">P0 - Nero</option>
                        </select>
                    </div>
                    <div class="form-group"><label>Stato Iniziale *</label>
                        <select name="stato_paziente" id="unifiedStatoSelect" class="form-control" required>
                            <option value="IN_ATTESA" selected>In Attesa</option>
                            <option value="IN_VISITA">In Visita</option>
                            <option value="ACCERTAMENTI">Accertamenti in Corso</option>
                            <option value="OSSERVAZIONE">In Osservazione</option>
                            <option value="PRONTO_USCITA">Pronto per Uscita</option>
                        </select>
                    </div>
                    <div class="form-group"><label>Stato AVPU *</label>
                        <select name="stato_coscienza_avpu" class="form-control">
                            <option value="Alert">Alert</option>
                            <option value="Verbal">Verbal</option>
                            <option value="Pain">Pain</option>
                            <option value="Unresponsive">Unresponsive</option>
                        </select>
                    </div>
                </div>

                <div class="form-grid" style="grid-template-columns: 1fr 1fr;">
                    <div class="form-group"><label>Cognome</label><input type="text" name="cognome" class="form-control"></div>
                    <div class="form-group"><label>Nome</label><input type="text" name="nome" class="form-control"></div>
                </div>

                <div class="form-grid" style="grid-template-columns: 1fr;">
                    <div class="form-group">
                        <label>Codice Fiscale</label>
                        <input type="text" name="codice_fiscale" class="form-control" maxlength="16" placeholder="RSSMRA..." oninput="extractBirthDateFromCF(this.value)" style="text-transform: uppercase;">
                    </div>
                </div>

                <div class="form-grid" style="grid-template-columns: repeat(3, 1fr);">
                    <div class="form-group">
                        <label>Data Nascita</label>
                        <input type="date" name="data_nascita" id="data_nascita_gate" class="form-control" onchange="calcAge(this.value)">
                    </div>
                    <div class="form-group">
                        <label>Età</label>
                        <input type="number" name="eta_presunta" id="eta_input_gate" class="form-control">
                    </div>
                    <div class="form-group"><label>Sesso</label>
                        <select name="sesso" class="form-control">
                            <option value="N.D.">N.D.</option>
                            <option value="M">M</option>
                            <option value="F">F</option>
                        </select>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom:12px;">
                    <label>Segni Particolari / Abbigliamento</label>
                    <input type="text" name="segni_particolari" class="form-control" placeholder="Es. Giacca blu">
                </div>

                <div class="form-group" style="margin-bottom:15px;">
                    <label>Squadra di Arrivo / Arrivo da</label>
                    <select name="mezzo_arrivo" class="form-control">
                        <option value="">-- Seleziona squadra --</option>
                        <?php foreach ($squadreList as $sq): ?>
                            <option value="<?= htmlspecialchars(($sq['nome_squadra'] ?? '') . ' (' . ($sq['tipo_squadra'] ?? '') . ')') ?>">
                                <?= htmlspecialchars(($sq['nome_squadra'] ?? '') . ' (' . ($sq['tipo_squadra'] ?? '') . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group" style="display:flex; align-items:center; gap:10px; margin-bottom:20px;">
                    <input type="checkbox" name="is_contaminato" value="1" id="cCheck" style="width:20px; height:20px;">
                    <label for="cCheck" style="margin:0; text-transform:none; color:var(--cri-red); font-weight:700;">Paziente Contaminato</label>
                </div>

                <div style="display:flex; gap:10px;">
                    <button type="submit" class="btn">Registra Paziente</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('gateModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
        const searchInput = document.getElementById('searchPazienti');
        if (searchInput) {
            searchInput.addEventListener('input', function() {
                let filter = this.value.toLowerCase();
                let rows = document.querySelectorAll('#tablePazienti tbody tr');
                rows.forEach(row => {
                    let text = row.innerText.toLowerCase();
                    row.style.display = text.includes(filter) ? '' : 'none';
                });
            });
        }
    </script>
</body>
</html>