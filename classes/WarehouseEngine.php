<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/Tenant.php';

class WarehouseEngine {

    public static function creaDDT(PDO $pdo, int $eventId, int $volontarioId, string $destinatario, string $destinazione, string $causale, string $note = '', ?int $comitatoId = null): int {
        if ($comitatoId === null) {
            $comitatoId = Tenant::getCurrentId() ?? 1;
        }
        $numeroDdt = 'DDT-' . date('Ymd-His');
        $stmt = $pdo->prepare("
            INSERT INTO ddt (numero_ddt, event_id, volontario_responsabile_id, destinatario, destinazione, causale_trasporto, data_uscita, stato_ddt, note, comitato_id)
            VALUES (?, ?, ?, ?, ?, ?, NOW(), 'aperto', ?, ?)
        ");
        $stmt->execute([$numeroDdt, $eventId, $volontarioId, $destinatario, $destinazione, $causale, $note, $comitatoId]);
        return (int)$pdo->lastInsertId();
    }

    public static function aggiungiRigaDDT(PDO $pdo, int $ddtId, int $artId, ?int $serId, int $quantita = 1): void {
        if ($quantita <= 0) {
            throw new Exception("La quantità in uscita deve essere maggiore di zero.");
        }
        $stmtDdt = $pdo->prepare("SELECT comitato_id FROM ddt WHERE id = ?");
        $stmtDdt->execute([$ddtId]);
        $ddtComitatoId = $stmtDdt->fetchColumn();
        if ($ddtComitatoId === false) throw new Exception("DDT non trovato a sistema.");
        $ddtComitatoId = (int)$ddtComitatoId;
        if ($serId) {
            $stmtSer = $pdo->prepare("SELECT s.id, s.articolo_id, s.stato, s.numero_seriale FROM articoli_seriali s JOIN articoli a ON a.id = s.articolo_id WHERE s.id = ? AND a.comitato_id = ? FOR UPDATE");
            $stmtSer->execute([$serId, $ddtComitatoId]);
            $ser = $stmtSer->fetch(PDO::FETCH_ASSOC);

            if (!$ser) {
                throw new Exception("Seriale non trovato a sistema.");
            }
            if ((int)$ser['articolo_id'] !== $artId) {
                throw new Exception("Il seriale selezionato non appartiene all'articolo indicato.");
            }
            if (in_array($ser['stato'], ['guasto', 'manutenzione', 'smarrito'], true)) {
                throw new Exception("Il pezzo serializzato " . $ser['numero_seriale'] . " è in stato " . strtoupper($ser['stato']) . " e non può uscire.");
            }
            if ($ser['stato'] === 'in_uso') {
                throw new Exception("Il pezzo serializzato " . $ser['numero_seriale'] . " risulta già in uso.");
            }

            $pdo->prepare("UPDATE articoli_seriali SET stato = 'in_uso' WHERE id = ?")->execute([$serId]);

            $stmtIns = $pdo->prepare("INSERT INTO ddt_righe (ddt_id, articolo_id, seriale_id, quantita_uscita) VALUES (?, ?, ?, 1)");
            $stmtIns->execute([$ddtId, $artId, $serId]);
        } else {
            $stmtArt = $pdo->prepare("SELECT giacenza_attuale, nome, tipo_gestione FROM articoli WHERE id = ? AND comitato_id = ? FOR UPDATE");
            $stmtArt->execute([$artId, $ddtComitatoId]);
            $art = $stmtArt->fetch(PDO::FETCH_ASSOC);

            if (!$art) {
                throw new Exception("Articolo non trovato a sistema.");
            }
            if (($art['tipo_gestione'] ?? '') === 'seriale') {
                throw new Exception("L'articolo '" . $art['nome'] . "' è serializzato: seleziona il singolo pezzo.");
            }
            if ($art['giacenza_attuale'] < $quantita) {
                throw new Exception("Giacenza insufficiente per '" . $art['nome'] . "'. Disponibili: " . $art['giacenza_attuale'] . ", Richiesti: " . $quantita);
            }

            $pdo->prepare("UPDATE articoli SET giacenza_attuale = giacenza_attuale - ? WHERE id = ?")->execute([$quantita, $artId]);

            $stmtIns = $pdo->prepare("INSERT INTO ddt_righe (ddt_id, articolo_id, seriale_id, quantita_uscita) VALUES (?, ?, NULL, ?)");
            $stmtIns->execute([$ddtId, $artId, $quantita]);
        }
    }

    public static function scaricaKitInDDT(PDO $pdo, int $ddtId, int $kitId): void {
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare("SELECT kc.articolo_id, kc.quantita_richiesta FROM kit_composizione kc JOIN kit k ON k.id = kc.kit_id JOIN ddt d ON d.id = ? WHERE kc.kit_id = ? AND k.comitato_id = d.comitato_id");
            $stmt->execute([$ddtId, $kitId]);
            $componenti = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (empty($componenti)) {
                throw new Exception("Il Kit selezionato è vuoto o non esiste.");
            }

            foreach ($componenti as $comp) {
                self::aggiungiRigaDDT($pdo, $ddtId, $comp['articolo_id'], null, $comp['quantita_richiesta']);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}
