<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Helper condiviso: configurazione peer, token e chiamate HTTP di sincronizzazione.
require_once __DIR__ . '/SyncEngine.php';

class SyncPeer
{
    public static function app(): string
    {
        return basename(dirname(__DIR__)) === 'geemt' ? 'geemt' : 'geem';
    }

    public static function privateDir(): string
    {
        $home = dirname(__DIR__, 3);
        return $home . '/' . (self::app() === 'geemt' ? 'geemt-private' : 'geem-private');
    }

    public static function token(): string
    {
        $file = getenv('GEEM_SYNC_TOKEN_FILE') ?: self::privateDir() . '/sync-token.txt';
        return is_file($file) ? trim((string)file_get_contents($file)) : '';
    }

    public static function peerBase(): string
    {
        $env = getenv('GEEM_SYNC_PEER_URL');
        if ($env) return rtrim($env, '/');
        $file = self::privateDir() . '/sync-peer.txt';
        if (is_file($file)) return rtrim(trim((string)file_get_contents($file)), '/');
        // Configurare GEEM_SYNC_PEER_URL oppure sync-peer.txt nella cartella privata.
        return '';
    }

    public static function tenantId(): ?int
    {
        if (self::app() !== 'geemt') return null;
        $file = self::privateDir() . '/sync-tenant.txt';
        if (is_file($file)) return (int)trim((string)file_get_contents($file));
        $name = getenv('GEEM_SYNC_TENANT_NAME') ?: '';
        if ($name === '') return null;
        $st = DB::pdo()->prepare('SELECT id FROM comitati WHERE UPPER(nome) = UPPER(?) LIMIT 1');
        $st->execute([$name]);
        $id = (int)$st->fetchColumn();
        return $id > 0 ? $id : null;
    }

    public static function engine(): SyncEngine
    {
        return new SyncEngine(self::app(), self::tenantId(), self::privateDir());
    }

    public static function callPeer(string $path, array $params = []): array
    {
        $url = self::peerBase() . '/' . $path;
        if ($params) $url .= '?' . http_build_query($params);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['X-Sync-Token: ' . self::token(), 'Accept: application/json'],
        ]);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false || $code !== 200) {
            return ['ok' => false, 'error' => 'Peer HTTP ' . $code . ($err ? ' ' . $err : '')];
        }
        $data = json_decode($body, true);
        return is_array($data) ? $data : ['ok' => false, 'error' => 'Risposta peer non valida'];
    }

    // Importa dal peer in questo lato.
    public static function pull(string $mode, string $trigger): array
    {
        $res = self::callPeer('sync_export.php');
        if (empty($res['ok']) || empty($res['snapshot'])) {
            return ['ok' => false, 'error' => $res['error'] ?? 'Export peer fallito'];
        }
        return self::engine()->import($res['snapshot'], $mode, $trigger);
    }

    // Chiede al peer di importare da questo lato.
    public static function push(string $mode, string $trigger): array
    {
        return self::callPeer('sync_import.php', ['mode' => $mode, 'trigger' => $trigger]);
    }

    // Entrambe le direzioni: prima pull, poi push (cosi' le novita' appena
    // ricevute non vengono rimbalzate come modifiche).
    public static function both(string $mode, string $trigger): array
    {
        $pull = self::pull($mode, $trigger);
        if (empty($pull['ok'])) {
            return ['ok' => false, 'pull' => $pull, 'push' => null];
        }
        $push = self::push($mode, $trigger);
        return ['ok' => !empty($push['ok']), 'pull' => $pull, 'push' => $push];
    }
}
