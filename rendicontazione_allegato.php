<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/Rendicontazione.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
$tenantId = Rendicontazione::tenantId();
if ($tenantId === null) { http_response_code(403); exit('Seleziona un comitato per accedere agli allegati della rendicontazione.'); }
if (!Rendicontazione::canAccess()) { http_response_code(403); exit('Accesso negato.'); }

try {
$pdo = DB::pdo();
Rendicontazione::ensureTables($pdo);
$id = (int)($_GET['id'] ?? 0);
$tipo = (string)($_GET['tipo'] ?? 'movimento');

if ($tipo === 'donazione') {
    $st = $pdo->prepare('SELECT a.*, d.created_by AS parent_created_by, d.comitato_id AS parent_comitato_id FROM rendicontazione_donazioni_allegati a JOIN rendicontazione_donazioni d ON d.id=a.donazione_id AND d.comitato_id=a.comitato_id WHERE a.id=? AND a.comitato_id=? AND d.comitato_id=? AND a.archived_at IS NULL');
    $st->execute([$id, $tenantId, $tenantId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a || (int)$a['comitato_id'] !== $tenantId || (int)$a['parent_comitato_id'] !== $tenantId || !Rendicontazione::canSeeDonation(['created_by' => $a['parent_created_by'], 'comitato_id' => $a['parent_comitato_id']])) { http_response_code(404); exit('Allegato donazione non trovato.'); }
    $auditAction = 'rendicontazione_donazione_allegato_scaricato';
    $auditEntity = 'rendicontazione_donazioni';
    $auditId = $a['donazione_id'];
} else {
    $st = $pdo->prepare('SELECT a.*, m.created_by AS parent_created_by, m.comitato_id AS parent_comitato_id FROM rendicontazione_allegati a JOIN rendicontazione_movimenti m ON m.id=a.movimento_id AND m.comitato_id=a.comitato_id WHERE a.id=? AND a.comitato_id=? AND m.comitato_id=? AND a.archived_at IS NULL');
    $st->execute([$id, $tenantId, $tenantId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a || (int)$a['comitato_id'] !== $tenantId || (int)$a['parent_comitato_id'] !== $tenantId || !Rendicontazione::canSee(['created_by' => $a['parent_created_by'], 'comitato_id' => $a['parent_comitato_id']])) { http_response_code(404); exit('Allegato non trovato.'); }
    $auditAction = 'rendicontazione_allegato_scaricato';
    $auditEntity = 'rendicontazione_movimenti';
    $auditId = $a['movimento_id'];
}

// Il nome archivio è generato dal server; basename impedisce comunque traversal.
$path = Rendicontazione::storageDir() . '/' . basename((string)$a['nome_archivio']);
if (!is_file($path) || !is_readable($path)) { http_response_code(404); exit('File allegato non disponibile.'); }

User::audit($auditAction, $auditEntity, $auditId, 'Allegato #' . $id);
$downloadName = preg_replace('/[\r\n"]+/', '_', basename((string)$a['nome_originale']));
header('Content-Type: ' . $a['mime_type']);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: attachment; filename="' . $downloadName . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Pragma: no-cache');
readfile($path);
} catch (RuntimeException $e) {
    http_response_code(500); exit($e->getMessage());
} catch (Throwable $e) {
    error_log('GEEM Hub rendicontazione allegato errore tecnico ' . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500); exit('Si è verificato un errore tecnico. Riprova più tardi.');
}
