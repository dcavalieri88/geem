<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Endpoint di import sincronizzazione. Protetto da token condiviso.
// Uso: sync_import.php?mode=dry|apply&trigger=manual|cron|peer
//      sync_import.php?mode=both-dry|both-apply&trigger=cron (per il cron notturno)
require_once __DIR__ . '/classes/SyncPeer.php';

$expected = SyncPeer::token();
$given = $_SERVER['HTTP_X_SYNC_TOKEN'] ?? '';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
if ($expected === '' || !hash_equals($expected, $given)) {
    http_response_code(403);
    exit(json_encode(['ok' => false, 'error' => 'forbidden']));
}

$mode = $_GET['mode'] ?? 'dry';
$trigger = preg_replace('/[^a-z]/', '', $_GET['trigger'] ?? 'peer');
if (!in_array($trigger, ['manual', 'cron', 'peer'], true)) $trigger = 'peer';

if ($mode === 'both-dry' || $mode === 'both-apply') {
    $result = SyncPeer::both($mode === 'both-apply' ? 'apply' : 'dry', $trigger);
} elseif ($mode === 'dry' || $mode === 'apply') {
    $result = SyncPeer::pull($mode, $trigger);
} else {
    http_response_code(400);
    $result = ['ok' => false, 'error' => 'mode non valido'];
}
echo json_encode($result, JSON_UNESCAPED_UNICODE);
