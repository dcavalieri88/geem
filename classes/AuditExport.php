<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
class AuditExport {
    private static function privateDir(): string {
        $env = getenv('GEEM_PRIVATE_DIR');
        if ($env) return rtrim($env, '/');
        $app = basename(dirname(__DIR__));
        return dirname(__DIR__, 3) . '/' . ($app === 'geemt' ? 'geemt-private' : 'geem-private');
    }
    private static function key(): string {
        $dir = self::privateDir(); $path = $dir . '/audit-signing.key';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (!is_file($path)) {
            $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
            file_put_contents($tmp, base64_encode(random_bytes(32)), LOCK_EX); @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) @unlink($tmp);
        }
        $raw = base64_decode(trim((string)@file_get_contents($path)), true);
        if ($raw === false || strlen($raw) !== 32) throw new RuntimeException('Chiave firma audit non disponibile');
        return $raw;
    }
    public static function canonical($value): string {
        if (is_array($value)) {
            $isList = array_keys($value) === range(0, count($value) - 1);
            if (!$isList) ksort($value);
            foreach ($value as $k => $v) $value[$k] = is_array($v) ? json_decode(self::canonical($v), true) : $v;
        }
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    public static function build(string $app, string $scope, array $filters, array $records, string $exportedBy): array {
        $prev = 'GENESIS'; $out = [];
        foreach ($records as $record) {
            unset($record['prev_hash'], $record['chain_hash']);
            $hash = hash('sha256', $prev . '|' . self::canonical($record));
            $record['prev_hash'] = $prev; $record['chain_hash'] = $hash; $prev = $hash; $out[] = $record;
        }
        $payload = [
            'format' => 'geem-audit-export-v1', 'app' => $app, 'scope' => $scope,
            'exported_at' => date('c'), 'exported_by' => $exportedBy, 'filters' => $filters,
            'count' => count($out), 'chain_algorithm' => 'SHA-256(prev_hash|canonical_record_json)',
            'final_chain_hash' => $prev, 'records' => $out,
        ];
        $payload['signature_algorithm'] = 'HMAC-SHA256';
        $payload['signature'] = hash_hmac('sha256', self::canonical($payload), self::key());
        return $payload;
    }
    public static function verify(array $payload): array {
        $errors = [];
        if (($payload['format'] ?? '') !== 'geem-audit-export-v1') $errors[] = 'Formato non riconosciuto';
        $signature = (string)($payload['signature'] ?? ''); unset($payload['signature']);
        try { $expected = hash_hmac('sha256', self::canonical($payload), self::key()); }
        catch (Throwable $e) { return ['valid' => false, 'errors' => ['Chiave firma non disponibile']]; }
        if (!hash_equals($expected, $signature)) $errors[] = 'Firma HMAC non valida';
        $records = $payload['records'] ?? null;
        if (!is_array($records)) { $errors[] = 'Record mancanti'; $records = []; }
        if ((int)($payload['count'] ?? -1) !== count($records)) $errors[] = 'Conteggio record non coerente';
        $prev = 'GENESIS';
        foreach ($records as $i => $record) {
            if (!is_array($record) || ($record['prev_hash'] ?? '') !== $prev) { $errors[] = 'Catena interrotta al record ' . ($i + 1); break; }
            $copy = $record; unset($copy['prev_hash'], $copy['chain_hash']);
            $hash = hash('sha256', $prev . '|' . self::canonical($copy));
            if (!hash_equals($hash, (string)($record['chain_hash'] ?? ''))) { $errors[] = 'Hash non valido al record ' . ($i + 1); break; }
            $prev = $hash;
        }
        if (($payload['final_chain_hash'] ?? '') !== $prev) $errors[] = 'Hash finale non coerente';
        return ['valid' => !$errors, 'errors' => $errors, 'count' => count($records), 'app' => $payload['app'] ?? '', 'scope' => $payload['scope'] ?? '', 'exported_at' => $payload['exported_at'] ?? ''];
    }
}
