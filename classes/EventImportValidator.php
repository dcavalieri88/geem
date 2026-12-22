<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Validazione import JSON eventi: whitelist, tipi, limiti e riferimenti tenant.
// Le tabelle cliniche/PMA non sono importabili da questo percorso.
class EventImportValidator
{
    private const MAX_ROWS_TOTAL = 2000;
    private const MAX_ROWS_TABLE = 1000;
    private const WHITELIST = [
        'event_volunteers' => ['volunteer_id','intolleranze','is_appiedata','benefici_legge','vehicle_id','radio_id'],
        'event_squads' => ['nome_squadra','tipo_squadra','codice_squadra','referente_id','is_appiedata','vehicle_id','radio_id'],
        'event_structures' => ['nome','tipo','indirizzo','lat','lng','note'],
        'event_logbook' => ['created_at','autore','testo','categoria'],
    ];
    private const REFS = [
        'volunteer_id' => 'volunteers', 'referente_id' => 'volunteers',
        'vehicle_id' => 'mezzi', 'radio_id' => 'radio',
    ];

    public static function validate(PDO $pdo, array $importData, ?int $tenantId, bool $pmaAllowed, array $tipiEvento): array
    {
        $ev = $importData['evento'] ?? null;
        if (!is_array($ev)) throw new RuntimeException('Sezione evento mancante o non valida.');
        $nome = self::str($ev['nome'] ?? null, 'nome evento', 255, true);
        $inizio = self::dateTime($ev['inizio'] ?? null, 'inizio evento');
        $fine = self::dateTime($ev['fine'] ?? null, 'fine evento');
        if ($fine < $inizio) throw new RuntimeException('Fine evento precedente all inizio.');
        $tipo = self::str($ev['tipo_evento'] ?? 'EVENTO GENERICO', 'tipo evento', 100, true);
        if (!in_array($tipo, $tipiEvento, true) && strpos($tipo, 'ALTRO: ') !== 0) {
            throw new RuntimeException('Tipo evento non ammesso: ' . $tipo);
        }
        $stato = self::str($ev['stato'] ?? 'Programmato', 'stato evento', 30, true);
        if (!in_array($stato, ['Programmato','Attivo','Terminato'], true)) {
            throw new RuntimeException('Stato evento non ammesso: ' . $stato);
        }
        $cleanEv = [
            'nome' => $nome, 'inizio' => $inizio, 'fine' => $fine,
            'tipo_evento' => $tipo, 'stato' => $stato,
            // Protezione Civile: flag PMA sempre forzato a 0.
            'is_pma_active' => ($pmaAllowed && self::bool($ev['is_pma_active'] ?? 0, 'is_pma_active')) ? 1 : 0,
            'is_censimento_active' => self::bool($ev['is_censimento_active'] ?? 0, 'is_censimento_active') ? 1 : 0,
            'descrizione' => self::str($ev['descrizione'] ?? '', 'descrizione', 5000, false),
        ];

        $relazioni = $importData['relazioni'] ?? [];
        if (!is_array($relazioni)) throw new RuntimeException('Sezione relazioni non valida.');
        $cleanRel = []; $total = 0; $skipped = [];
        foreach ($relazioni as $tabella => $righe) {
            if (!isset(self::WHITELIST[$tabella])) { $skipped[] = (string)$tabella; continue; }
            if (!is_array($righe)) throw new RuntimeException('Relazioni ' . $tabella . ' non valide.');
            if (count($righe) > self::MAX_ROWS_TABLE) throw new RuntimeException('Troppe righe in ' . $tabella . ' (max ' . self::MAX_ROWS_TABLE . ').');
            $total += count($righe);
            if ($total > self::MAX_ROWS_TOTAL) throw new RuntimeException('Troppe righe totali in import (max ' . self::MAX_ROWS_TOTAL . ').');
            $cleanRel[$tabella] = [];
            foreach ($righe as $i => $riga) {
                if (!is_array($riga)) throw new RuntimeException("Riga $i di $tabella non valida.");
                $clean = [];
                foreach (self::WHITELIST[$tabella] as $col) {
                    if (!array_key_exists($col, $riga) || $riga[$col] === null || $riga[$col] === '') continue;
                    $clean[$col] = self::field($pdo, $tabella, $col, $riga[$col], $tenantId);
                }
                if ($tabella === 'event_volunteers' && empty($clean['volunteer_id'])) {
                    throw new RuntimeException('event_volunteers senza volunteer_id valido.');
                }
                if ($tabella === 'event_squads' && empty($clean['nome_squadra'])) {
                    throw new RuntimeException('event_squads senza nome_squadra.');
                }
                if ($tabella === 'event_logbook' && empty($clean['testo'])) {
                    throw new RuntimeException('event_logbook senza testo.');
                }
                $cleanRel[$tabella][] = $clean;
            }
        }
        return [$cleanEv, $cleanRel, $skipped];
    }

    private static function field(PDO $pdo, string $tabella, string $col, $val, ?int $tenantId)
    {
        if (isset(self::REFS[$col])) {
            $id = self::posInt($val, "$tabella.$col");
            self::assertRef($pdo, self::REFS[$col], $id, $tenantId, "$tabella.$col");
            return $id;
        }
        if (in_array($col, ['is_appiedata','benefici_legge'], true)) return self::bool($val, "$tabella.$col") ? 1 : 0;
        if ($col === 'lat' || $col === 'lng') {
            if (!is_numeric($val)) throw new RuntimeException("$tabella.$col non numerico.");
            $n = (float)$val; $max = $col === 'lat' ? 90 : 180;
            if ($n < -$max || $n > $max) throw new RuntimeException("$tabella.$col fuori intervallo.");
            return $n;
        }
        if ($col === 'created_at') return self::dateTime($val, "$tabella.created_at", true);
        $max = $col === 'testo' ? 10000 : ($col === 'note' || $col === 'intolleranze' ? 2000 : 255);
        return self::str($val, "$tabella.$col", $max, false);
    }

    private static function assertRef(PDO $pdo, string $table, int $id, ?int $tenantId, string $label): void
    {
        static $colsCache = [];
        if (!isset($colsCache[$table])) {
            $colsCache[$table] = [];
            $st = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
            $st->execute([$table]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $c) $colsCache[$table][$c] = true;
        }
        if (empty($colsCache[$table])) throw new RuntimeException("Tabella riferimenti $table non disponibile.");
        $sql = "SELECT COUNT(*) FROM `$table` WHERE id=?";
        $params = [$id];
        if ($tenantId !== null && isset($colsCache[$table]['comitato_id'])) { $sql .= " AND comitato_id=?"; $params[] = $tenantId; }
        if (isset($colsCache[$table]['archived_at'])) $sql .= " AND archived_at IS NULL";
        $st = $pdo->prepare($sql); $st->execute($params);
        if ((int)$st->fetchColumn() !== 1) {
            throw new RuntimeException("Riferimento $label=$id non esistente, archiviato o di altra organizzazione.");
        }
    }

    private static function str($val, string $label, int $max, bool $required): string
    {
        if (is_array($val) || is_object($val) || is_bool($val)) throw new RuntimeException("$label non valido.");
        $s = trim((string)($val ?? ''));
        if ($required && $s === '') throw new RuntimeException("$label obbligatorio.");
        if (mb_strlen($s) > $max) throw new RuntimeException("$label troppo lungo (max $max).");
        return $s;
    }
    private static function bool($val, string $label): bool
    {
        if (is_bool($val)) return $val;
        if (in_array($val, [0,1,'0','1'], true)) return (bool)(int)$val;
        throw new RuntimeException("$label deve essere 0 o 1.");
    }
    private static function posInt($val, string $label): int
    {
        if (is_bool($val) || !preg_match('/^[1-9][0-9]{0,9}$/', trim((string)$val))) {
            throw new RuntimeException("$label deve essere un intero positivo.");
        }
        return (int)$val;
    }
    private static function dateTime($val, string $label, bool $notFuture = false): string
    {
        $s = trim((string)($val ?? ''));
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $s)
            ?: DateTimeImmutable::createFromFormat('Y-m-d H:i', $s)
            ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s', $s)
            ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $s)
            ?: DateTimeImmutable::createFromFormat('Y-m-d', $s);
        if (!$dt) throw new RuntimeException("$label non e una data valida.");
        $y = (int)$dt->format('Y');
        if ($y < 2000 || $y > 2100) throw new RuntimeException("$label fuori intervallo ragionevole.");
        if ($notFuture && $dt > new DateTimeImmutable('+1 day')) throw new RuntimeException("$label nel futuro.");
        return $dt->format('Y-m-d H:i:s');
    }
}
