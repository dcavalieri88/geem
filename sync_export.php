<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Endpoint di export per la sincronizzazione GEEM <-> GEEM Hub.
// Protetto da token condiviso in cartella privata fuori dalla webroot.
require_once __DIR__ . '/classes/SyncEngine.php';

$app = basename(__DIR__) === 'geemt' ? 'geemt' : 'geem';
$home = dirname(__DIR__, 2);
$privateDir = $home . '/' . ($app === 'geemt' ? 'geemt-private' : 'geem-private');
$tokenFile = getenv('GEEM_SYNC_TOKEN_FILE') ?: $privateDir . '/sync-token.txt';
$expected = is_file($tokenFile) ? trim((string)file_get_contents($tokenFile)) : '';
$given = $_SERVER['HTTP_X_SYNC_TOKEN'] ?? '';
if ($expected === '' || !hash_equals($expected, $given)) {
    http_response_code(403);
    header('Content-Type: application/json');
    exit(json_encode(['ok' => false, 'error' => 'forbidden']));
}

$tenantId = null;
if ($app === 'geemt') {
    $tenantFile = $privateDir . '/sync-tenant.txt';
    if (is_file($tenantFile)) {
        $tenantId = (int)trim((string)file_get_contents($tenantFile));
    } else {
        $name = getenv('GEEM_SYNC_TENANT_NAME') ?: '';
        $st = DB::pdo()->prepare('SELECT id FROM comitati WHERE UPPER(nome) = UPPER(?) LIMIT 1');
        $st->execute([$name]);
        $tenantId = (int)$st->fetchColumn();
    }
    if ($tenantId <= 0) {
        http_response_code(500);
        header('Content-Type: application/json');
        exit(json_encode(['ok' => false, 'error' => 'tenant non configurato']));
    }
}

$engine = new SyncEngine($app, $tenantId, $privateDir);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: private, no-store');
echo json_encode(['ok' => true, 'snapshot' => $engine->exportSnapshot()], JSON_UNESCAPED_UNICODE);
