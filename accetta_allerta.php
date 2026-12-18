<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
header('Content-Type: application/json');
require_once __DIR__ . '/classes/User.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Sessione utente scaduta']);
    exit;
}

$rawInput = file_get_contents('php://input');
$input = json_decode($rawInput, true);

if (!$input) {
    $input = $_POST;
}

$registroId = filter_var($input['registro_id'] ?? $input['registrazione_id'] ?? null, FILTER_VALIDATE_INT);

if (!$registroId) {
    echo json_encode(['success' => false, 'message' => 'ID registro non valido']);
    exit;
}

try {
    $pdo = DB::pdo();
    $userId = (int)$_SESSION['user_id'];

    $stmt = $pdo->prepare("
        UPDATE registrazioni_stato 
        SET letto = 1, data_ora_accettazione = NOW(), accettato_da_user_id = ? 
        WHERE id = ?
    ");
    $stmt->execute([$userId, $registroId]);

    echo json_encode(['success' => true, 'message' => 'Allerta accettata e registrata']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Errore interno. Riprova.']);
}