<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
header('Content-Type: application/json');

ini_set('display_errors', 0);
error_reporting(E_ALL);

$pdo = null;

if (file_exists(__DIR__ . '/classes/DB.php')) {
    require_once __DIR__ . '/classes/DB.php';
    if (class_exists('DB') && method_exists('DB', 'pdo')) {
        try { $pdo = DB::pdo(); } catch (Throwable $t) {}
    }
}

if (!$pdo && file_exists(__DIR__ . '/classes/User.php')) {
    require_once __DIR__ . '/classes/User.php';
    if (class_exists('DB') && method_exists('DB', 'pdo')) {
        try { $pdo = DB::pdo(); } catch (Throwable $t) {}
    }
}

if (!$pdo && file_exists(__DIR__ . '/config/local.php')) {
    require_once __DIR__ . '/config/local.php';
}

if (!$pdo) {
    echo json_encode(['success' => false, 'message' => 'Errore configurazione database sul server']);
    exit;
}

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);

if (!$input) {
    $input = $_POST;
}

$token = trim($input['token'] ?? '');
$stato = trim($input['stato'] ?? '');
$lat = filter_var($input['latitude'] ?? $input['lat'] ?? null, FILTER_VALIDATE_FLOAT);
$lng = filter_var($input['longitude'] ?? $input['lng'] ?? null, FILTER_VALIDATE_FLOAT);
$acc = filter_var($input['accuracy'] ?? null, FILTER_VALIDATE_FLOAT);

if (empty($token) || empty($stato) || $lat === false || $lng === false || $acc === false) {
    echo json_encode(['success' => false, 'message' => 'Dati GPS o token incompleti']);
    exit;
}


$statiConsentiti = ['POSIZIONE ATTUALE', 'OPERATIVO', 'PARTITO', 'ARRIVATO', 'RIPARTITO', 'RIENTRATO IN SEDE', 'NON OPERATIVO'];
if (!in_array($stato, $statiConsentiti, true)
    || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || $acc < 0 || $acc > 100000) {
    echo json_encode(['success' => false, 'message' => 'Stato o coordinate GPS non validi']);
    exit;
}

$sessionKey = 'auth_pin_' . $token;
if (!isset($_SESSION[$sessionKey]) || $_SESSION[$sessionKey] !== true) {
    echo json_encode(['success' => false, 'message' => 'Sessione scaduta o PIN non inserito']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT sq.id AS squad_id, sq.event_id, st.token_scadenza 
        FROM squad_tokens st 
        JOIN event_squads sq ON st.squad_id = sq.id 
        WHERE st.token = ?
    ");
    $stmt->execute([$token]);
    $operatore = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$operatore) {
        $stmt = $pdo->prepare("SELECT id AS squad_id, NULL as event_id, scadenza AS token_scadenza FROM operatori WHERE token = ?");
        $stmt->execute([$token]);
        $operatore = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$operatore) {
        echo json_encode(['success' => false, 'message' => 'Token non valido nel sistema']);
        exit;
    }

    if (empty($operatore['token_scadenza']) || strtotime($operatore['token_scadenza']) < time()) {
        echo json_encode(['success' => false, 'message' => 'Link di tracciamento scaduto']);
        exit;
    }

    $eventId = $operatore['event_id'] ?? $_SESSION['active_event_id'] ?? 0;

    $insert = $pdo->prepare("
        INSERT INTO registrazioni_stato (event_squad_id, event_id, stato, lat, lng, accuracy, data_ora) 
        VALUES (?, ?, ?, ?, ?, ?, NOW())
    ");
    $insert->execute([$operatore['squad_id'], $eventId, $stato, $lat, $lng, $acc]);

    echo json_encode([
        'success' => true,
        'message' => 'Stato registrato correttamente',
        'orario' => date('H:i:s')
    ]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Errore salvataggio. Riprova o contatta la Sala Operativa.']);
}