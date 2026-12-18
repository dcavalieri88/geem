<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
header('Content-Type: text/html; charset=utf-8');
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/WarehouseAccess.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
WarehouseAccess::requireManage('modifica anagrafica articolo');

$pdo = DB::pdo();
$tenantScopeId = (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) ? (Tenant::getCurrentId() ?? 0) : null;
$pdo->exec("SET NAMES utf8mb4");

$articoloId = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if ($articoloId <= 0) {
    http_response_code(400);
    exit('Articolo non valido.');
}

$categorie = [
    'Sanitario e Primo Soccorso',
    'Tende e Strutture Campali',
    'Elettrico e Illuminazione',
    'Idraulica e Motopompe',
    'Telecomunicazioni e Radio',
    'DPI e Divise Operative',
    'Logistica e Attrezzatura Meccanica',
    'Cucina e Vettovagliamento',
    'Attrezzatura Generica',
    'Altro',
];

$msg_error = '';

function geem_magazzino_carica_articolo(PDO $pdo, int $id, bool $forUpdate = false): ?array
{
    global $tenantScopeId;
    $params = [$id];
    $tenantWhere = '';
    if ($tenantScopeId !== null) { $tenantWhere = ' AND comitato_id = ?'; $params[] = $tenantScopeId; }
    $sql = "SELECT * FROM articoli WHERE id = ?" . $tenantWhere . ($forUpdate ? " FOR UPDATE" : "");
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nome = trim($_POST['nome'] ?? '');
    $codiceBarre = trim($_POST['codice_barre'] ?? '');
    $categoria = trim($_POST['categoria'] ?? '');
    $provenienza = trim($_POST['provenienza'] ?? '');
    $eConsumabile = isset($_POST['e_consumabile']) ? 1 : 0;
    $numeroDdtIngresso = trim($_POST['numero_ddt_ingresso'] ?? '');
    $dataIngresso = trim($_POST['data_ingresso'] ?? '');
    $volontarioId = (int)($_POST['volontario_inserimento_id'] ?? 0);
    $corsia = trim($_POST['corsia'] ?? '');
    $scaffale = trim($_POST['scaffale'] ?? '');
    $ripiano = trim($_POST['ripiano'] ?? '');
    $cassetta = trim($_POST['cassetta'] ?? '');
    $motivo = trim($_POST['motivo_correzione'] ?? '');
    $serialiPost = is_array($_POST['seriali'] ?? null) ? $_POST['seriali'] : [];

    try {
        if ($nome === '' || mb_strlen($nome) > 255) {
            throw new Exception('Il nome articolo è obbligatorio e deve avere al massimo 255 caratteri.');
        }
        if ($motivo === '' || mb_strlen($motivo) > 300) {
            throw new Exception('Indica il motivo della correzione, massimo 300 caratteri. Resta registrato nell’audit.');
        }
        if (!in_array($provenienza, ['acquisto', 'donazione'], true)) {
            throw new Exception('Provenienza non valida.');
        }
        if ($volontarioId <= 0) {
            throw new Exception('Seleziona il volontario referente del carico.');
        }
        $dataObj = DateTimeImmutable::createFromFormat('Y-m-d', $dataIngresso);
        if (!$dataObj || $dataObj->format('Y-m-d') !== $dataIngresso) {
            throw new Exception('Data di ingresso non valida.');
        }
        if ($dataIngresso > date('Y-m-d')) {
            throw new Exception('La data di ingresso non può essere nel futuro.');
        }
        foreach ([
            'Codice a barre' => [$codiceBarre, 100],
            'Categoria' => [$categoria, 100],
            'Riferimento documento ingresso' => [$numeroDdtIngresso, 100],
            'Corsia' => [$corsia, 50],
            'Scaffale' => [$scaffale, 50],
            'Ripiano' => [$ripiano, 50],
            'Cassetta' => [$cassetta, 50],
        ] as $campo => [$valore, $max]) {
            if (mb_strlen($valore) > $max) {
                throw new Exception($campo . ' troppo lungo, massimo ' . $max . ' caratteri.');
            }
        }
        if ($categoria === '') {
            throw new Exception('Seleziona la categoria.');
        }

        $pdo->beginTransaction();
        $prima = geem_magazzino_carica_articolo($pdo, $articoloId, true);
        if (!$prima) {
            throw new Exception('Articolo non trovato.');
        }
        if (!in_array($categoria, $categorie, true) && $categoria !== (string)($prima['categoria'] ?? '')) {
            throw new Exception('Categoria non valida.');
        }

        $stmtVol = $pdo->prepare("SELECT id FROM volunteers WHERE id = ? AND archived_at IS NULL" . ($tenantScopeId !== null ? " AND comitato_id = ?" : ""));
        $stmtVol->execute($tenantScopeId !== null ? [$volontarioId, $tenantScopeId] : [$volontarioId]);
        if (!$stmtVol->fetchColumn()) {
            throw new Exception('Volontario referente non trovato.');
        }

        if ($codiceBarre !== '') {
            $stmtDup = $pdo->prepare("SELECT id, nome FROM articoli WHERE codice_barre = ? AND id <> ?" . ($tenantScopeId !== null ? " AND comitato_id = ?" : "") . " LIMIT 1");
            $stmtDup->execute($tenantScopeId !== null ? [$codiceBarre, $articoloId, $tenantScopeId] : [$codiceBarre, $articoloId]);
            $dup = $stmtDup->fetch(PDO::FETCH_ASSOC);
            if ($dup) {
                throw new Exception('Codice a barre già usato dall’articolo “' . $dup['nome'] . '”.');
            }
            $stmtDupSer = $pdo->prepare("SELECT s.articolo_id FROM articoli_seriali s JOIN articoli a ON a.id = s.articolo_id WHERE s.codice_barre_seriale = ? AND s.articolo_id <> ?" . ($tenantScopeId !== null ? " AND a.comitato_id = ?" : "") . " LIMIT 1");
            $stmtDupSer->execute($tenantScopeId !== null ? [$codiceBarre, $articoloId, $tenantScopeId] : [$codiceBarre, $articoloId]);
            if ($stmtDupSer->fetchColumn()) {
                throw new Exception('Codice a barre già usato come codice di un seriale di un altro articolo.');
            }
        }

        $stmtMov = $pdo->prepare("SELECT COUNT(*) FROM ddt_righe WHERE articolo_id = ?");
        $stmtMov->execute([$articoloId]);
        $haMovimenti = (int)$stmtMov->fetchColumn() > 0;
        if ($haMovimenti && $eConsumabile !== (int)$prima['e_consumabile']) {
            throw new Exception('Non puoi cambiare “consumabile” dopo che l’articolo ha avuto uscite DDT: altererebbe la chiusura dei rientri.');
        }

        $stmtSer = $pdo->prepare("SELECT id, numero_seriale, stato FROM articoli_seriali WHERE articolo_id = ? ORDER BY id ASC FOR UPDATE");
        $stmtSer->execute([$articoloId]);
        $serialiPrima = $stmtSer->fetchAll(PDO::FETCH_ASSOC);
        $serialiNuovi = [];
        foreach ($serialiPrima as $seriale) {
            $sid = (int)$seriale['id'];
            $nuovo = trim((string)($serialiPost[$sid] ?? $seriale['numero_seriale']));
            if ($nuovo === '' || mb_strlen($nuovo) > 100) {
                throw new Exception('Ogni numero seriale è obbligatorio e deve avere al massimo 100 caratteri.');
            }
            if (in_array(mb_strtolower($nuovo), array_map('mb_strtolower', $serialiNuovi), true)) {
                throw new Exception('Numero seriale duplicato nel modulo: ' . $nuovo);
            }
            $serialiNuovi[$sid] = $nuovo;
            if ($nuovo !== (string)$seriale['numero_seriale']) {
                $stmtDup = $pdo->prepare("SELECT s.id FROM articoli_seriali s JOIN articoli a ON a.id = s.articolo_id WHERE (s.numero_seriale = ? OR s.codice_barre_seriale = ?) AND s.id <> ?" . ($tenantScopeId !== null ? " AND a.comitato_id = ?" : "") . " LIMIT 1");
                $stmtDup->execute($tenantScopeId !== null ? [$nuovo, $nuovo, $sid, $tenantScopeId] : [$nuovo, $nuovo, $sid]);
                if ($stmtDup->fetchColumn()) {
                    throw new Exception('Numero seriale già presente a sistema: ' . $nuovo);
                }
            }
        }

        $dopo = [
            'nome' => $nome,
            'codice_barre' => $codiceBarre !== '' ? $codiceBarre : null,
            'categoria' => $categoria,
            'provenienza' => $provenienza,
            'e_consumabile' => $eConsumabile,
            'numero_ddt_ingresso' => $numeroDdtIngresso !== '' ? $numeroDdtIngresso : null,
            'data_ingresso' => $dataIngresso,
            'volontario_inserimento_id' => $volontarioId,
            'corsia' => $corsia,
            'scaffale' => $scaffale,
            'ripiano' => $ripiano,
            'cassetta' => $cassetta,
        ];

        $cambiamenti = [];
        foreach ($dopo as $campo => $valore) {
            $vecchio = $prima[$campo] ?? null;
            if ((string)($vecchio ?? '') !== (string)($valore ?? '')) {
                $cambiamenti[] = $campo . ': “' . ($vecchio ?? '') . '” → “' . ($valore ?? '') . '”';
            }
        }
        foreach ($serialiPrima as $seriale) {
            $sid = (int)$seriale['id'];
            if ($serialiNuovi[$sid] !== (string)$seriale['numero_seriale']) {
                $cambiamenti[] = 'seriale #' . $sid . ': “' . $seriale['numero_seriale'] . '” → “' . $serialiNuovi[$sid] . '”';
            }
        }
        if (empty($cambiamenti)) {
            throw new Exception('Nessuna modifica da salvare.');
        }

        // Giacenza, tipo gestione e stato seriali non vengono toccati qui:
        // la giacenza si corregge solo con la rettifica tracciata.
        $stmtUp = $pdo->prepare("
            UPDATE articoli SET
                nome = ?, codice_barre = ?, categoria = ?, provenienza = ?,
                e_consumabile = ?, numero_ddt_ingresso = ?, data_ingresso = ?,
                volontario_inserimento_id = ?, corsia = ?, scaffale = ?,
                ripiano = ?, cassetta = ?
            WHERE id = ?" . ($tenantScopeId !== null ? " AND comitato_id = ?" : "") . "
        ");
        $stmtUp->execute([
            $dopo['nome'], $dopo['codice_barre'], $dopo['categoria'], $dopo['provenienza'],
            $dopo['e_consumabile'], $dopo['numero_ddt_ingresso'], $dopo['data_ingresso'],
            $dopo['volontario_inserimento_id'], $dopo['corsia'], $dopo['scaffale'],
            $dopo['ripiano'], $dopo['cassetta'], $articoloId,
        ] + ($tenantScopeId !== null ? [$tenantScopeId] : []));

        $stmtUpSer = $pdo->prepare("UPDATE articoli_seriali SET numero_seriale = ?, codice_barre_seriale = ? WHERE id = ? AND articolo_id = ?");
        foreach ($serialiPrima as $seriale) {
            $sid = (int)$seriale['id'];
            if ($serialiNuovi[$sid] !== (string)$seriale['numero_seriale']) {
                $stmtUpSer->execute([$serialiNuovi[$sid], $serialiNuovi[$sid], $sid, $articoloId]);
            }
        }

        $pdo->commit();
        User::audit(
            'magazzino_articolo_modificato',
            'articoli',
            $articoloId,
            'Motivo: ' . $motivo . ' | ' . implode('; ', $cambiamenti)
        );
        header('Location: magazzino.php?modificato=1');
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $msg_error = $e->getMessage();
    }
}

$articolo = geem_magazzino_carica_articolo($pdo, $articoloId);
if (!$articolo) {
    http_response_code(404);
    exit('Articolo non trovato.');
}
if (!in_array((string)$articolo['categoria'], $categorie, true) && trim((string)$articolo['categoria']) !== '') {
    $categorie[] = (string)$articolo['categoria'];
}
$stmtSer = $pdo->prepare("SELECT id, numero_seriale, stato, note_stato FROM articoli_seriali WHERE articolo_id = ? ORDER BY numero_seriale ASC");
$stmtSer->execute([$articoloId]);
$seriali = $stmtSer->fetchAll(PDO::FETCH_ASSOC);
$stmtMov = $pdo->prepare("SELECT COUNT(*) FROM ddt_righe WHERE articolo_id = ?");
$stmtMov->execute([$articoloId]);
$haMovimenti = (int)$stmtMov->fetchColumn() > 0;
$stmtVolList = $pdo->prepare("SELECT id, nome, cognome FROM volunteers WHERE archived_at IS NULL" . ($tenantScopeId !== null ? " AND comitato_id = ?" : "") . " ORDER BY cognome ASC, nome ASC");
$stmtVolList->execute($tenantScopeId !== null ? [$tenantScopeId] : []);
$volontari = $stmtVolList->fetchAll(PDO::FETCH_ASSOC);
$valorePost = static function (string $campo, $fallback) {
    return $_SERVER['REQUEST_METHOD'] === 'POST' && array_key_exists($campo, $_POST)
        ? (string)$_POST[$campo]
        : (string)($fallback ?? '');
};
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Modifica Articolo • GEEM Hub</title>
        <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <style>
        :root { --geem-red:#E30613; --geem-dark:#b2040f; --bg-base:#f5f5f7; --card-bg:#fff; --text-main:#1d1d1f; --text-muted:#64748b; --border-color:#d2d2d7; }
        * { box-sizing:border-box; margin:0; padding:0; }
        body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif; background:var(--bg-base); color:var(--text-main); padding-bottom:50px; }
        .command-wrapper { max-width:950px; margin:30px auto; padding:0 20px; }
        .page-header-box { background:rgba(255,255,255,.9); border:1px solid rgba(210,210,215,.6); border-radius:24px; padding:24px 30px; box-shadow:0 10px 30px rgba(0,0,0,.05); margin-bottom:25px; }
        .page-header-box h1 { color:var(--geem-red); font-size:1.6rem; }
        .subtitle { color:var(--text-muted); margin-top:4px; }
        .card-panel { background:var(--card-bg); border-radius:16px; box-shadow:0 4px 20px rgba(0,0,0,.03); border:1px solid var(--border-color); padding:25px; margin-bottom:25px; }
        .form-grid { display:grid; grid-template-columns:1fr 1fr; gap:20px; margin-bottom:20px; }
        .form-group label { display:block; font-weight:600; font-size:.82rem; margin-bottom:6px; color:var(--text-muted); text-transform:uppercase; }
        .form-control { width:100%; padding:10px 12px; border:1px solid var(--border-color); border-radius:8px; font-family:inherit; font-size:.95rem; background:#fafafa; }
        .form-control:focus { outline:none; border-color:var(--geem-red); background:#fff; box-shadow:0 0 0 3px rgba(227,6,19,.1); }
        .btn { background:var(--geem-red); color:#fff; border:0; padding:10px 18px; border-radius:8px; font-weight:600; cursor:pointer; text-decoration:none; display:inline-flex; align-items:center; gap:6px; font-size:.9rem; }
        .btn:hover { background:var(--geem-dark); }
        .btn-secondary { background:#4b5563; }
        .section-title { border-bottom:1px solid #eaeaea; padding-bottom:8px; margin:25px 0 15px; color:var(--text-muted); font-size:.8rem; text-transform:uppercase; font-weight:700; letter-spacing:.5px; }
        .err { background:#fef2f2; color:#991b1b; padding:14px 18px; border-radius:10px; margin-bottom:25px; border:1px solid #fecaca; font-weight:500; }
        .notice { background:#fffbeb; color:#92400e; padding:14px 18px; border-radius:10px; margin-bottom:20px; border:1px solid #fde68a; }
        .readonly-box { background:#f8fafc; border:1px solid #e2e8f0; border-radius:10px; padding:14px 18px; margin-bottom:20px; }
        @media (max-width:768px) { .command-wrapper{padding:0 10px;margin:15px auto} .card-panel{padding:15px} .form-grid{grid-template-columns:1fr} .btn{width:100%;justify-content:center} }
    </style>
</head>
<body>
    <?php if (file_exists('nav.php')) { include 'nav.php'; } ?>
    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Modifica Articolo</h1>
            <p class="subtitle">Correzione anagrafica senza carico, scarico o cancellazione. Riservata a Disaster Manager e Amministratore.</p>
        </div>

        <?php if ($msg_error): ?><div class="err"><?= htmlspecialchars($msg_error) ?></div><?php endif; ?>

        <form method="POST" class="card-panel">
            <?= geem_csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)$articolo['id'] ?>">

            <div class="readonly-box">
                <strong>Non modificabili da qui:</strong>
                tipo gestione <strong><?= $articolo['tipo_gestione'] === 'seriale' ? 'Serializzato' : 'A quantità' ?></strong>,
                giacenza attuale <strong><?= (int)$articolo['giacenza_attuale'] ?></strong> e stato dei seriali.
                La giacenza si corregge solo con <a href="magazzino_rettifica.php">Rettifica Giacenza</a>, così resta tracciata.
            </div>
            <?php if ($haMovimenti): ?>
                <div class="notice">Questo articolo ha già movimenti DDT. Puoi correggere nome e anagrafica, ma non il flag consumabile. Il nome corretto comparirà anche ristampando i DDT collegati.</div>
            <?php endif; ?>

            <div class="section-title u-mt-0">1. Dati generali</div>
            <div class="form-grid">
                <div class="form-group">
                    <label>Nome Articolo *</label>
                    <input type="text" name="nome" class="form-control" required maxlength="255" value="<?= htmlspecialchars($valorePost('nome', $articolo['nome'])) ?>">
                </div>
                <div class="form-group">
                    <label>Codice a Barre Generico</label>
                    <input type="text" name="codice_barre" class="form-control" maxlength="100" value="<?= htmlspecialchars($valorePost('codice_barre', $articolo['codice_barre'])) ?>">
                </div>
            </div>
            <div class="form-grid">
                <div class="form-group">
                    <label>Categoria *</label>
                    <select name="categoria" class="form-control" required>
                        <?php foreach ($categorie as $categoria): ?>
                            <option value="<?= htmlspecialchars($categoria) ?>" <?= $valorePost('categoria', $articolo['categoria']) === $categoria ? 'selected' : '' ?>><?= htmlspecialchars($categoria) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Provenienza</label>
                    <select name="provenienza" class="form-control">
                        <option value="acquisto" <?= $valorePost('provenienza', $articolo['provenienza']) === 'acquisto' ? 'selected' : '' ?>>Acquistato (Proprietà Comitato)</option>
                        <option value="donazione" <?= $valorePost('provenienza', $articolo['provenienza']) === 'donazione' ? 'selected' : '' ?>>Donato / Comodato d'Uso</option>
                    </select>
                </div>
            </div>
            <div class="form-group" style="display:flex;align-items:center;gap:10px;margin-bottom:20px;">
                <input type="checkbox" name="e_consumabile" id="e_consumabile" value="1" style="width:20px;height:20px;"
                    <?= (($_SERVER['REQUEST_METHOD'] === 'POST' ? isset($_POST['e_consumabile']) : !empty($articolo['e_consumabile'])) ? 'checked' : '') ?>
                    <?= $haMovimenti ? 'disabled' : '' ?>>
                <label for="e_consumabile" style="margin:0;text-transform:none;color:var(--text-main);"><strong>Articolo consumabile</strong> (non richiede rientro)<?= $haMovimenti ? ' — bloccato dopo i movimenti DDT' : '' ?></label>
            </div>
            <?php if ($haMovimenti && !empty($articolo['e_consumabile'])): ?>
                <input type="hidden" name="e_consumabile" value="1">
            <?php endif; ?>

            <div class="section-title">2. Documento di ingresso</div>
            <div class="form-grid">
                <div class="form-group">
                    <label>Rif. DDT / Fattura Ingresso</label>
                    <input type="text" name="numero_ddt_ingresso" class="form-control" maxlength="100" value="<?= htmlspecialchars($valorePost('numero_ddt_ingresso', $articolo['numero_ddt_ingresso'])) ?>">
                </div>
                <div class="form-group">
                    <label>Data Ingresso *</label>
                    <input type="date" name="data_ingresso" class="form-control" required max="<?= date('Y-m-d') ?>" value="<?= htmlspecialchars($valorePost('data_ingresso', $articolo['data_ingresso'])) ?>">
                </div>
            </div>
            <div class="form-group u-mb-20">
                <label>Volontario Referente Carico *</label>
                <select name="volontario_inserimento_id" class="form-control" required>
                    <option value="">-- Seleziona Operatore --</option>
                    <?php foreach ($volontari as $v): ?>
                        <option value="<?= (int)$v['id'] ?>" <?= (int)$valorePost('volontario_inserimento_id', $articolo['volontario_inserimento_id']) === (int)$v['id'] ? 'selected' : '' ?>><?= htmlspecialchars($v['cognome'] . ' ' . $v['nome']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="section-title">3. Ubicazione</div>
            <div class="form-grid">
                <div class="form-group"><label>Corsia</label><input type="text" name="corsia" class="form-control" maxlength="50" value="<?= htmlspecialchars($valorePost('corsia', $articolo['corsia'])) ?>"></div>
                <div class="form-group"><label>Scaffale</label><input type="text" name="scaffale" class="form-control" maxlength="50" value="<?= htmlspecialchars($valorePost('scaffale', $articolo['scaffale'])) ?>"></div>
            </div>
            <div class="form-grid">
                <div class="form-group"><label>Ripiano</label><input type="text" name="ripiano" class="form-control" maxlength="50" value="<?= htmlspecialchars($valorePost('ripiano', $articolo['ripiano'])) ?>"></div>
                <div class="form-group"><label>Cassetta</label><input type="text" name="cassetta" class="form-control" maxlength="50" value="<?= htmlspecialchars($valorePost('cassetta', $articolo['cassetta'])) ?>"></div>
            </div>

            <?php if (!empty($seriali)): ?>
                <div class="section-title">4. Correzione numeri seriali</div>
                <p style="color:var(--text-muted);margin-bottom:15px;">Correggi solo errori di battitura. Lo stato del pezzo non cambia.</p>
                <?php foreach ($seriali as $seriale): ?>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Seriale #<?= (int)$seriale['id'] ?></label>
                            <input type="text" name="seriali[<?= (int)$seriale['id'] ?>]" class="form-control" required maxlength="100"
                                value="<?= htmlspecialchars($_POST['seriali'][$seriale['id']] ?? $seriale['numero_seriale']) ?>">
                        </div>
                        <div class="form-group">
                            <label>Stato attuale</label>
                            <input type="text" class="form-control" readonly value="<?= htmlspecialchars(strtoupper((string)$seriale['stato'])) ?>">
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>

            <div class="section-title"><?= !empty($seriali) ? '5' : '4' ?>. Tracciabilità</div>
            <div class="form-group u-mb-20">
                <label>Motivo della correzione *</label>
                <input type="text" name="motivo_correzione" class="form-control" required maxlength="300" placeholder="Es. Correzione errore di battitura nel nome" value="<?= htmlspecialchars($valorePost('motivo_correzione', '')) ?>">
                <small style="color:var(--text-muted);display:block;margin-top:5px;">Motivo, valori precedenti e nuovi valori vengono registrati nell’audit con utente, ruolo, data e IP.</small>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <button type="submit" class="btn">Salva Correzione</button>
                <a href="magazzino.php" class="btn btn-secondary">Torna al Magazzino</a>
            </div>
        </form>
    </div>
</body>
</html>
