<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Modulo Benefici di legge artt. 39/40 D.Lgs 1/2018.
 * Pagina identica nelle due applicazioni: l'adattamento tenant avviene
 * tramite BeneficiLegge (in Hub richiede Tenant.php, in single no).
 * Il modulo registra attivazioni e prepara documenti: non dichiara
 * che il beneficio spetti.
 */
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
if (is_file(__DIR__ . '/classes/Tenant.php')) {
    require_once __DIR__ . '/classes/Tenant.php';
}
require_once __DIR__ . '/classes/BeneficiLegge.php';
require_once __DIR__ . '/classes/Rendicontazione.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$blManager = BeneficiLegge::isManager();
$blOperator = !$blManager && BeneficiLegge::isOperator();
$blAdmin = BeneficiLegge::isAdmin();
$blUserId = (int)($_SESSION['user_id'] ?? 0);

/* ---- Gate tenant Hub: senza comitato attivo nessun dato viene letto. ---- */
if (BeneficiLegge::isHub() && BeneficiLegge::tenantId() === null) {
    $isGeneralAdmin = method_exists('User', 'isGeneralAdmin') && User::isGeneralAdmin();
    ?>
<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Benefici di legge • GEEM Hub</title><link rel="stylesheet" href="assets/geem.css">
<style>.bl-gate{max-width:760px;margin:40px auto;padding:20px}.bl-gate-card{background:#fff;border:1px solid #d2d2d7;border-radius:20px;padding:28px}.bl-gate-card h1{margin-top:0}.bl-gate-card p{line-height:1.55;color:#475569}.bl-gate-form{display:flex;gap:10px;flex-wrap:wrap;margin-top:20px}.bl-gate-form select{min-height:46px;flex:1 1 280px}.bl-gate-form button{min-height:46px;padding:10px 20px}</style>
</head><body>
<?php include __DIR__ . '/nav.php'; ?>
<main class="bl-gate"><section class="bl-gate-card">
<h1>Benefici di legge</h1>
<?php if ($isGeneralAdmin): ?>
<p>Seleziona il comitato da gestire. Attivazioni, presenze, pratiche, spese, allegati ed export sono separati per comitato e non vengono mai mostrati insieme.</p>
<form method="POST" action="switch_comitato.php" class="bl-gate-form"><?= geem_csrf_field() ?>
<label for="bl-comitato" style="position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)">Comitato</label>
<select id="bl-comitato" name="comitato_id" class="form-control" required>
<option value="">— Seleziona comitato —</option>
<?php foreach (Tenant::getAll() as $comitato): ?><option value="<?= (int)$comitato['id'] ?>"><?= htmlspecialchars((string)$comitato['nome'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
</select>
<button type="submit" class="btn">Apri benefici di legge</button>
</form>
<?php else: ?>
<p>Il tuo account non ha un comitato attivo associato. Contatta l'amministratore: senza comitato non è possibile accedere ai benefici di legge.</p>
<?php endif; ?>
</section></main></body></html>
    <?php
    exit;
}

if (!BeneficiLegge::canViewAggregates()) { http_response_code(403); exit('Accesso negato.'); }

$pdo = DB::pdo();
BeneficiLegge::ensureTables($pdo);
Rendicontazione::ensureTables($pdo);
$blTenantId = BeneficiLegge::tenantId();

$message = '';
$error = '';
if (!empty($_SESSION['bl_flash'])) { $message = (string)$_SESSION['bl_flash']; unset($_SESSION['bl_flash']); }

/* ============================ Helper ============================ */

function bl_h($v): string { return BeneficiLegge::h($v); }
function bl_money($v): string { return BeneficiLegge::money((float)($v ?? 0)); }
function bl_data($v): string {
    $v = trim((string)($v ?? ''));
    if ($v === '' || $v === '0000-00-00') return '—';
    return BeneficiLegge::dataIt($v);
}
function bl_text(array $src, string $key, int $max): ?string {
    $v = mb_substr(trim((string)($src[$key] ?? '')), 0, $max);
    return $v === '' ? null : $v;
}
function bl_date_or_null(array $src, string $key, string $label): ?string {
    $v = trim((string)($src[$key] ?? ''));
    if ($v === '') return null;
    $d = DateTimeImmutable::createFromFormat('Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) throw new RuntimeException('Data non valida: ' . $label . '.');
    return $v;
}
function bl_decimal_or_null(array $src, string $key, string $label): ?string {
    $v = trim((string)($src[$key] ?? ''));
    if ($v === '') return null;
    $v = str_replace([' ', '€'], '', $v);
    if (str_contains($v, ',') && str_contains($v, '.')) $v = str_replace('.', '', $v);
    $v = str_replace(',', '.', $v);
    if (!is_numeric($v) || (float)$v < 0) throw new RuntimeException('Importo non valido: ' . $label . '.');
    return number_format((float)$v, 2, '.', '');
}
function bl_decimal_required(array $src, string $key, string $label): string {
    $v = bl_decimal_or_null($src, $key, $label);
    if ($v === null || (float)$v <= 0) throw new RuntimeException('Inserisci un importo maggiore di zero: ' . $label . '.');
    return $v;
}
function bl_like(string $q): string {
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
}
/** Scope tenant per tabelle benefici_* tramite la classe. Ritorna [sql, params]. */
function bl_scope(string $alias): array { return BeneficiLegge::scopeSql($alias); }
/** Scope tenant per tabelle condivise (volunteers, events, movimenti): colonna solo in Hub. */
function bl_tenant_sql(string $alias): array {
    if (!BeneficiLegge::isHub()) return ['1=1', []];
    return [$alias . '.comitato_id = ?', [BeneficiLegge::tenantId()]];
}
function bl_require_manager(): void {
    if (!BeneficiLegge::isManager()) throw new RuntimeException('Operazione riservata a Disaster Manager e Amministratore.');
}
function bl_label(array $map, $key): string {
    $key = (string)($key ?? '');
    return isset($map[$key]) ? (string)$map[$key] : $key;
}
function bl_tipo_pratica_label(string $tipo): string {
    return BeneficiLegge::TIPI_PRATICA[$tipo] ?? $tipo;
}
function bl_categoria_spesa(string $codice): array {
    $c = BeneficiLegge::CATEGORIE_SPESA[$codice] ?? null;
    if (!is_array($c)) return [$codice, false, ''];
    return [(string)($c[0] ?? $codice), !empty($c[1]), (string)($c[2] ?? '')];
}
/** Mappa transizioni dalla classe (costante TRANSIZIONI). */
function bl_transizioni(): array {
    return BeneficiLegge::TRANSIZIONI;
}
function bl_csv_cell($value) {
    if (!is_string($value)) return $value;
    if (preg_match('/^[+-]?\d+(?:[.,]\d+)?%?$/', trim($value))) return $value;
    $probe = ltrim($value, " \t\r\n");
    if ($probe !== '' && str_contains("=+-@\t\r", $probe[0])) return "'" . $value;
    return $value;
}
function bl_fputcsv($stream, array $row): void {
    fputcsv($stream, array_map('bl_csv_cell', $row), ';');
}
function bl_csv_string(array $header, array $rows): string {
    $out = fopen('php://temp', 'r+');
    fwrite($out, "\xEF\xBB\xBF");
    bl_fputcsv($out, $header);
    foreach ($rows as $r) bl_fputcsv($out, $r);
    rewind($out);
    $csv = stream_get_contents($out);
    fclose($out);
    return (string)$csv;
}
function bl_safe_name(string $name, string $fallback): string {
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', trim($name));
    $name = trim((string)$name, '._-');
    return $name !== '' ? mb_substr($name, 0, 90) : $fallback;
}
function bl_download_headers(string $contentType, string $filename, bool $inline = false): void {
    header('Cache-Control: private, no-store');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: ' . $contentType);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '_', $filename) . '"');
}
function bl_redirect(string $url, string $flash): void {
    $_SESSION['bl_flash'] = $flash;
    header('Location: ' . $url, true, 303);
    exit;
}
/** URL corrente ripulito (solo parametri noti) per redirect post-azione. */
function bl_current_url(array $override = []): string {
    $params = [];
    foreach (['vista', 'attivazione', 'pratica', 'q', 'stato', 'tipo', 'archiviate', 'nuova', 'nuova_pratica'] as $k) {
        if (isset($_GET[$k]) && (string)$_GET[$k] !== '') $params[$k] = (string)$_GET[$k];
    }
    foreach ($override as $k => $v) {
        if ($v === null) unset($params[$k]); else $params[$k] = $v;
    }
    return 'benefici_legge.php' . ($params ? '?' . http_build_query($params) : '');
}

/* ============================ Letture scoped ============================ */

function bl_get_attivazione(PDO $pdo, int $id): ?array {
    [$scope, $sp] = bl_scope('a');
    [$evScope, $evParams] = bl_tenant_sql('e');
    $st = $pdo->prepare("SELECT a.*, e.nome AS evento_nome FROM benefici_attivazioni a
        LEFT JOIN events e ON e.id = a.event_id AND $evScope
        WHERE a.id = ? AND $scope");
    $st->execute(array_merge($evParams, [$id], $sp));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
function bl_get_pratica(PDO $pdo, int $id): ?array {
    [$scope, $sp] = bl_scope('p');
    [$aScope, $aParams] = bl_scope('a');
    [$vScope, $vParams] = bl_tenant_sql('v');
    $st = $pdo->prepare("SELECT p.*, a.titolo AS attivazione_titolo, a.event_id AS attivazione_event_id,
            a.protocollo AS attivazione_protocollo, a.data_comunicazione AS attivazione_data_comunicazione,
            a.autorita_tipo AS attivazione_autorita_tipo, a.autorita_nome AS attivazione_autorita_nome,
            v.nome AS volontario_nome, v.cognome AS volontario_cognome
        FROM benefici_pratiche p
        JOIN benefici_attivazioni a ON a.id = p.attivazione_id AND $aScope
        LEFT JOIN volunteers v ON v.id = p.volunteer_id AND $vScope
        WHERE p.id = ? AND $scope");
    $st->execute(array_merge($aParams, $vParams, [$id], $sp));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
function bl_get_spesa(PDO $pdo, int $id): ?array {
    [$scope, $sp] = bl_scope('s');
    [$pScope, $pParams] = bl_scope('p');
    $st = $pdo->prepare("SELECT s.*, p.tipo AS pratica_tipo, p.attivazione_id AS pratica_attivazione_id, p.stato AS pratica_stato
        FROM benefici_spese s
        JOIN benefici_pratiche p ON p.id = s.pratica_id AND $pScope
        WHERE s.id = ? AND $scope");
    $st->execute(array_merge($pParams, [$id], $sp));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
function bl_get_volontario(PDO $pdo, int $id): ?array {
    [$scope, $sp] = bl_tenant_sql('v');
    $st = $pdo->prepare("SELECT v.* FROM volunteers v WHERE v.id = ? AND v.archived_at IS NULL AND $scope");
    $st->execute(array_merge([$id], $sp));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
function bl_get_evento(PDO $pdo, int $id): ?array {
    [$scope, $sp] = bl_tenant_sql('e');
    $st = $pdo->prepare("SELECT e.* FROM events e WHERE e.id = ? AND e.archived_at IS NULL AND $scope");
    $st->execute(array_merge([$id], $sp));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
function bl_get_movimento(PDO $pdo, int $id): ?array {
    [$scope, $sp] = bl_tenant_sql('m');
    $st = $pdo->prepare("SELECT m.* FROM rendicontazione_movimenti m WHERE m.id = ? AND m.archived_at IS NULL AND $scope");
    $st->execute(array_merge([$id], $sp));
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}
function bl_volontari(PDO $pdo): array {
    [$scope, $sp] = bl_tenant_sql('v');
    $st = $pdo->prepare("SELECT v.id, v.nome, v.cognome FROM volunteers v
        WHERE v.archived_at IS NULL AND $scope ORDER BY v.cognome, v.nome LIMIT 1000");
    $st->execute($sp);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function bl_eventi(PDO $pdo): array {
    [$scope, $sp] = bl_tenant_sql('e');
    $st = $pdo->prepare("SELECT e.id, e.nome, e.inizio FROM events e
        WHERE e.archived_at IS NULL AND $scope ORDER BY e.inizio DESC LIMIT 300");
    $st->execute($sp);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function bl_allegati(PDO $pdo, string $colonna, int $id): array {
    if (!in_array($colonna, ['attivazione_id', 'pratica_id', 'spesa_id'], true)) return [];
    [$scope, $sp] = bl_scope('al');
    $st = $pdo->prepare("SELECT al.* FROM benefici_allegati al
        WHERE al.$colonna = ? AND al.archived_at IS NULL AND $scope ORDER BY al.id");
    $st->execute(array_merge([$id], $sp));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function bl_presenze_attivazione(PDO $pdo, int $attivazioneId): array {
    [$scope, $sp] = bl_scope('pr');
    [$vScope, $vParams] = bl_tenant_sql('v');
    $st = $pdo->prepare("SELECT pr.*, v.nome AS volontario_nome, v.cognome AS volontario_cognome
        FROM benefici_presenze pr
        JOIN volunteers v ON v.id = pr.volunteer_id AND $vScope
        WHERE pr.attivazione_id = ? AND pr.archived_at IS NULL AND $scope
        ORDER BY pr.data, v.cognome, v.nome LIMIT 1000");
    $st->execute(array_merge($vParams, [$attivazioneId], $sp));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function bl_spese_pratica(PDO $pdo, int $praticaId, bool $soloProprie, int $userId): array {
    [$scope, $sp] = bl_scope('s');
    $where = 's.pratica_id = ? AND s.archived_at IS NULL AND ' . $scope;
    $params = array_merge([$praticaId], $sp);
    if ($soloProprie) { $where .= ' AND s.created_by = ?'; $params[] = $userId; }
    $st = $pdo->prepare("SELECT s.* FROM benefici_spese s WHERE $where ORDER BY s.data_spesa, s.id LIMIT 500");
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function bl_movimenti_uscita(PDO $pdo): array {
    [$scope, $sp] = bl_tenant_sql('m');
    $st = $pdo->prepare("SELECT m.id, m.data_movimento, m.descrizione, m.importo, m.ambito
        FROM rendicontazione_movimenti m
        WHERE m.tipo = 'uscita' AND m.archived_at IS NULL AND $scope
        ORDER BY m.data_movimento DESC, m.id DESC LIMIT 100");
    $st->execute($sp);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function bl_attivazione_incompleta(array $a): bool {
    return trim((string)($a['protocollo'] ?? '')) === '' || empty($a['data_comunicazione']);
}
function bl_storico_pratica(PDO $pdo, int $praticaId): array {
    [$scope, $sp] = bl_scope('st');
    $st = $pdo->prepare("SELECT st.* FROM benefici_stati_storico st
        WHERE st.pratica_id = ? AND $scope ORDER BY st.id");
    $st->execute(array_merge([$praticaId], $sp));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function bl_registra_storico(PDO $pdo, int $praticaId, ?string $da, string $a, ?string $motivo, int $userId): void {
    $pdo->prepare('INSERT INTO benefici_stati_storico (comitato_id, pratica_id, stato_da, stato_a, motivo, user_id, sync_uuid) VALUES (?,?,?,?,?,?,?)')
        ->execute([BeneficiLegge::tenantId(), $praticaId, $da, $a, $motivo, $userId, BeneficiLegge::uuid()]);
}

/* ============================ PDF ============================ */

/** Giornate attive del volontario in una attivazione. */
function bl_giornate_volontario(PDO $pdo, int $attivazioneId, int $volunteerId): array {
    [$scope, $sp] = bl_scope('pr');
    $st = $pdo->prepare("SELECT pr.data FROM benefici_presenze pr
        WHERE pr.attivazione_id = ? AND pr.volunteer_id = ? AND pr.archived_at IS NULL AND $scope
        ORDER BY pr.data");
    $st->execute(array_merge([$attivazioneId, $volunteerId], $sp));
    return array_column($st->fetchAll(PDO::FETCH_ASSOC), 'data');
}

function bl_attestato_pdf(array $attivazione, array $volontario, array $giornate): string {
    require_once __DIR__ . '/classes/GeemPdf.php';
    $pdf = new GeemPdf('P', 'Attestato di partecipazione', ['footer' => 'Benefici di legge artt. 39/40']);
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 11);
    $nome = trim((string)($volontario['cognome'] ?? '') . ' ' . (string)($volontario['nome'] ?? ''));
    $autorita = bl_label(BeneficiLegge::AUTORITA, $attivazione['autorita_tipo'] ?? '');
    if (!empty($attivazione['autorita_nome'])) $autorita .= ' — ' . $attivazione['autorita_nome'];
    $html = '<p>Si attesta che il volontario <strong>' . bl_h($nome) . '</strong>'
        . (!empty($volontario['codice_fiscale']) ? ' (codice fiscale ' . bl_h($volontario['codice_fiscale']) . ')' : '')
        . ' ha partecipato all\'attività <strong>' . bl_h($attivazione['titolo']) . '</strong>'
        . ' (' . bl_h(bl_label(BeneficiLegge::TIPI_ATTIVITA, $attivazione['tipo_attivita'] ?? '')) . ')'
        . (!empty($attivazione['evento_nome']) ? ', evento ' . bl_h($attivazione['evento_nome']) : '')
        . '.</p>';
    $html .= '<p>Atto di attivazione: autorità competente <strong>' . bl_h($autorita) . '</strong>'
        . (!empty($attivazione['protocollo']) ? ', protocollo ' . bl_h($attivazione['protocollo']) : '')
        . (!empty($attivazione['data_comunicazione']) ? ', comunicazione del ' . bl_data($attivazione['data_comunicazione']) : '')
        . '.</p>';
    $html .= '<p>Giornate di partecipazione (' . count($giornate) . '):</p><ul>';
    foreach ($giornate as $g) $html .= '<li>' . bl_data($g) . '</li>';
    $html .= '</ul>';
    $html .= '<p>Il presente attestato è rilasciato ai fini di cui agli articoli 39 e 40 del '
        . 'D.Lgs 1/2018 (Codice della protezione civile), per la richiesta dei benefici di legge '
        . 'da parte del datore di lavoro o del volontario lavoratore autonomo. '
        . 'L\'attestato registra la partecipazione e non dichiara che il beneficio spetti.</p>';
    $html .= '<br><br><p>Luogo e data: ____________________</p><br><br>'
        . '<p>Firma del legale rappresentante / responsabile</p><br><br>'
        . '<p>___________________________________</p>';
    $pdf->writeHTML($html, true, false, true, false, '');
    return $pdf->Output('attestato.pdf', 'S');
}

function bl_riepilogo_pratica_pdf(PDO $pdo, array $pratica, array $spese): string {
    require_once __DIR__ . '/classes/GeemPdf.php';
    $pdf = new GeemPdf('P', 'Riepilogo pratica benefici di legge', ['footer' => 'Benefici di legge artt. 39/40']);
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 10);
    $vol = trim((string)($pratica['volontario_cognome'] ?? '') . ' ' . (string)($pratica['volontario_nome'] ?? ''));
    $righe = [
        ['Pratica', '#' . (int)$pratica['id'] . ' — ' . bl_tipo_pratica_label((string)$pratica['tipo'])],
        ['Stato', bl_label(BeneficiLegge::STATI_PRATICA, $pratica['stato'])],
        ['Attivazione', (string)$pratica['attivazione_titolo']],
        ['Volontario', $vol !== '' ? $vol : '—'],
        ['Datore', (string)($pratica['datore_denominazione'] ?? '—')],
        ['Importo richiesto', $pratica['importo_richiesto'] !== null ? bl_money($pratica['importo_richiesto']) : '—'],
        ['Importo approvato', $pratica['importo_approvato'] !== null ? bl_money($pratica['importo_approvato']) : '—'],
        ['Importo rimborsato', $pratica['importo_rimborsato'] !== null ? bl_money($pratica['importo_rimborsato']) : '—'],
        ['Anticipazione', $pratica['anticipazione_importo'] !== null ? bl_money($pratica['anticipazione_importo']) . ' del ' . bl_data($pratica['anticipazione_data']) : '—'],
        ['Modalità rimborso', (string)($pratica['modalita_rimborso'] ?? '—')],
        ['Presentazione', bl_data($pratica['data_presentazione']) . (!empty($pratica['protocollo_presentazione']) ? ' prot. ' . $pratica['protocollo_presentazione'] : '')],
        ['Scadenza', bl_data($pratica['data_scadenza'])],
        ['Note', (string)($pratica['note'] ?? '')],
    ];
    $html = '<table border="1" cellpadding="4">';
    foreach ($righe as $r) {
        $html .= '<tr><td width="32%"><strong>' . bl_h($r[0]) . '</strong></td><td width="68%">' . bl_h($r[1]) . '</td></tr>';
    }
    $html .= '</table>';
    if ($spese) {
        $html .= '<h3>Spese</h3><table border="1" cellpadding="4"><tr style="background-color:#f5f5f7;font-weight:bold;">'
            . '<th width="14%">Data</th><th width="30%">Categoria</th><th width="34%">Descrizione</th><th width="22%">Importo</th></tr>';
        $tot = 0.0;
        foreach ($spese as $s) {
            [$catLabel] = bl_categoria_spesa((string)$s['categoria']);
            $tot += (float)$s['importo'];
            $html .= '<tr><td>' . bl_data($s['data_spesa']) . '</td><td>' . bl_h($catLabel) . '</td><td>'
                . bl_h($s['descrizione']) . '</td><td align="right">' . bl_money($s['importo']) . '</td></tr>';
        }
        $html .= '<tr><td colspan="3" align="right"><strong>Totale spese</strong></td><td align="right"><strong>' . bl_money($tot) . '</strong></td></tr></table>';
    }
    $html .= '<p>Documento di riepilogo interno: non dichiara che il beneficio spetti. '
        . 'Servono atto di attivazione dell\'autorità competente e attestato nominativo.</p>';
    $pdf->writeHTML($html, true, false, true, false, '');
    return $pdf->Output('riepilogo_pratica.pdf', 'S');
}

/* ============================ Parsing form ============================ */

function bl_parse_attivazione(PDO $pdo): array {
    $titolo = bl_text($_POST, 'titolo', 255);
    if ($titolo === null) throw new RuntimeException('Il titolo dell\'attivazione è obbligatorio.');
    $tipo = (string)($_POST['tipo_attivita'] ?? '');
    if (!isset(BeneficiLegge::TIPI_ATTIVITA[$tipo])) throw new RuntimeException('Tipo attività non valido.');
    $autorita = (string)($_POST['autorita_tipo'] ?? '');
    if (!isset(BeneficiLegge::AUTORITA[$autorita])) throw new RuntimeException('Autorità non valida.');
    $eventId = (int)($_POST['event_id'] ?? 0);
    if ($eventId > 0 && !bl_get_evento($pdo, $eventId)) throw new RuntimeException('Evento non trovato o non accessibile.');
    $inizio = bl_date_or_null($_POST, 'data_inizio', 'data inizio');
    $fine = bl_date_or_null($_POST, 'data_fine', 'data fine');
    if ($inizio && $fine && $fine < $inizio) throw new RuntimeException('La data fine precede la data inizio.');
    $estensione = !empty($_POST['estensione_autorizzata']) ? 1 : 0;
    $estRif = bl_text($_POST, 'estensione_riferimento', 255);
    if ($estensione && $estRif === null) throw new RuntimeException('Indica il riferimento dell\'autorizzazione all\'estensione.');
    return [
        'event_id' => $eventId > 0 ? $eventId : null,
        'titolo' => $titolo,
        'tipo_attivita' => $tipo,
        'autorita_tipo' => $autorita,
        'autorita_nome' => bl_text($_POST, 'autorita_nome', 255),
        'data_comunicazione' => bl_date_or_null($_POST, 'data_comunicazione', 'data comunicazione'),
        'protocollo' => bl_text($_POST, 'protocollo', 120),
        'data_inizio' => $inizio,
        'data_fine' => $fine,
        'emergenza_nazionale' => !empty($_POST['emergenza_nazionale']) ? 1 : 0,
        'estensione_autorizzata' => $estensione,
        'estensione_riferimento' => $estensione ? $estRif : null,
        'note' => bl_text($_POST, 'note', 5000),
    ];
}

function bl_parse_pratica(PDO $pdo): array {
    $attivazioneId = (int)($_POST['attivazione_id'] ?? 0);
    $attivazione = $attivazioneId > 0 ? bl_get_attivazione($pdo, $attivazioneId) : null;
    if (!$attivazione) throw new RuntimeException('Attivazione non trovata o non accessibile.');
    if (!empty($attivazione['archived_at'])) throw new RuntimeException('Attivazione archiviata: non è possibile collegare nuove pratiche.');
    $tipo = (string)($_POST['tipo'] ?? '');
    if (!in_array($tipo, ['datore', 'autonomo', 'organizzazione'], true)) throw new RuntimeException('Tipo pratica non valido.');
    $volunteerId = (int)($_POST['volunteer_id'] ?? 0);
    $volontario = null;
    if ($volunteerId > 0) {
        $volontario = bl_get_volontario($pdo, $volunteerId);
        if (!$volontario) throw new RuntimeException('Volontario non trovato o non accessibile.');
    }
    if (in_array($tipo, ['datore', 'autonomo'], true) && !$volontario) {
        throw new RuntimeException('Per pratiche datore/autonomo il volontario è obbligatorio.');
    }
    $modalita = bl_text($_POST, 'modalita_rimborso', 30);
    if ($tipo !== 'datore') $modalita = null;
    elseif ($modalita !== null && !in_array($modalita, ['pagamento', 'credito_imposta'], true)) {
        throw new RuntimeException('Modalità rimborso non valida.');
    }
    $antImporto = bl_decimal_or_null($_POST, 'anticipazione_importo', 'anticipazione');
    $antData = bl_date_or_null($_POST, 'anticipazione_data', 'data anticipazione');
    if (($antImporto === null) !== ($antData === null)) {
        throw new RuntimeException('Anticipazione: indica sia importo sia data, oppure nessuno dei due.');
    }
    // Snapshot datore: form se compilato, altrimenti rubrica del volontario.
    $datoreNome = bl_text($_POST, 'datore_denominazione', 255);
    $datorePec = bl_text($_POST, 'datore_pec', 255);
    if ($volontario) {
        if ($datoreNome === null) $datoreNome = bl_text($volontario, 'datore_denominazione', 255);
        if ($datorePec === null) $datorePec = bl_text($volontario, 'datore_pec', 255);
    }
    if ($tipo === 'organizzazione') { $datoreNome = null; $datorePec = null; }
    return [
        'attivazione' => $attivazione,
        'data' => [
            'attivazione_id' => $attivazioneId,
            'tipo' => $tipo,
            'volunteer_id' => $volontario ? $volunteerId : null,
            'importo_richiesto' => bl_decimal_or_null($_POST, 'importo_richiesto', 'importo richiesto'),
            'importo_approvato' => bl_decimal_or_null($_POST, 'importo_approvato', 'importo approvato'),
            'importo_rimborsato' => bl_decimal_or_null($_POST, 'importo_rimborsato', 'importo rimborsato'),
            'anticipazione_importo' => $antImporto,
            'anticipazione_data' => $antData,
            'modalita_rimborso' => $modalita,
            'data_presentazione' => bl_date_or_null($_POST, 'data_presentazione', 'data presentazione'),
            'protocollo_presentazione' => bl_text($_POST, 'protocollo_presentazione', 120),
            'data_scadenza' => BeneficiLegge::scadenzaPratica($attivazione),
            'datore_denominazione' => $datoreNome,
            'datore_pec' => $datorePec,
            'note' => bl_text($_POST, 'note', 5000),
        ],
    ];
}

function bl_parse_spesa(): array {
    $categoria = (string)($_POST['categoria'] ?? '');
    if (!isset(BeneficiLegge::CATEGORIE_SPESA[$categoria])) throw new RuntimeException('Categoria spesa non valida.');
    [, $richiedeAuth] = bl_categoria_spesa($categoria);
    $descrizione = bl_text($_POST, 'descrizione', 500);
    if ($descrizione === null) throw new RuntimeException('La descrizione della spesa è obbligatoria.');
    $importo = bl_decimal_required($_POST, 'importo', 'importo spesa');
    $ammesso = bl_decimal_or_null($_POST, 'importo_ammesso', 'importo ammesso');
    if ($ammesso !== null && (float)$ammesso > (float)$importo) {
        throw new RuntimeException('L\'importo ammesso non può superare l\'importo della spesa.');
    }
    $auth = !empty($_POST['autorizzazione_preventiva']) ? 1 : 0;
    $authRif = bl_text($_POST, 'autorizzazione_riferimento', 255);
    if ($richiedeAuth && (!$auth || $authRif === null)) {
        throw new RuntimeException('Questa categoria richiede autorizzazione preventiva: spunta la casella e indica il riferimento.');
    }
    return [
        'categoria' => $categoria,
        'descrizione' => $descrizione,
        'data_spesa' => bl_date_or_null($_POST, 'data_spesa', 'data spesa'),
        'importo' => $importo,
        'importo_ammesso' => $ammesso,
        'autorizzazione_preventiva' => $auth,
        'autorizzazione_riferimento' => $authRif,
        'fornitore' => bl_text($_POST, 'fornitore', 255),
        'documento_riferimento' => bl_text($_POST, 'documento_riferimento', 160),
        'note' => bl_text($_POST, 'note', 5000),
    ];
}

/** Categoria Rendicontazione corrispondente a una categoria spesa benefici. */
function bl_categoria_movimento(string $categoriaSpesa): string {
    $map = [
        'ORG_CARBURANTE_MEZZI' => 'Carburante',
        'ORG_CARBURANTE_MEZZI_SPECIALI' => 'Carburante',
        'ORG_PEDAGGI' => 'Trasporti',
        'ORG_TRASPORTO_TRENO' => 'Trasporti',
        'ORG_TRASPORTO_AUTOLINEE_NAVE' => 'Trasporti',
        'ORG_TRASPORTO_URBANO' => 'Trasporti',
        'ORG_MEZZO_PRIVATO' => 'Trasporti',
        'ORG_VOLO' => 'Trasporti',
        'ORG_RIPARAZIONE_REINTEGRO' => 'Manutenzione attrezzature',
        'ORG_RICAMBI_CONSUMO' => 'Manutenzione mezzi',
        'ORG_NOLEGGIO_MEZZI' => 'Trasporti',
        'ORG_NOLEGGIO_ATTREZZATURE' => 'Attrezzature',
        'ORG_VITTO_VIAGGIO' => 'Vitto',
        'ORG_VITTO_ATTIVITA' => 'Vitto',
        'ORG_DERRATE_CUCINA' => 'Vitto',
        'ORG_PERNOTTAMENTO' => 'Alloggio',
    ];
    return $map[$categoriaSpesa] ?? 'Altro';
}

/** Crea un movimento Rendicontazione (uscita spesa o entrata rimborso). Ritorna id. */
function bl_crea_movimento(PDO $pdo, array $attivazione, string $tipo, string $data, string $categoria,
                           string $descrizione, string $importo, ?string $controparte,
                           ?string $documento, string $fonte, string $note, int $userId): int {
    $eventId = !empty($attivazione['event_id']) ? (int)$attivazione['event_id'] : null;
    $ambito = $eventId ? 'evento' : 'ordinario';
    if (BeneficiLegge::isHub()) {
        $pdo->prepare('INSERT INTO rendicontazione_movimenti
            (comitato_id, ambito, event_id, tipo, data_movimento, categoria, descrizione, importo,
             fornitore_beneficiario, tipo_documento, riferimento_documento, fonte_copertura, stato, note,
             created_by, updated_by, approved_by, approved_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())')
            ->execute([BeneficiLegge::tenantId(), $ambito, $eventId, $tipo, $data, $categoria,
                mb_substr($descrizione, 0, 500), $importo, $controparte,
                $documento !== null ? 'Altro' : null, $documento, $fonte, 'approvata', $note,
                $userId, $userId, $userId]);
    } else {
        $pdo->prepare('INSERT INTO rendicontazione_movimenti
            (ambito, event_id, tipo, data_movimento, categoria, descrizione, importo,
             fornitore_beneficiario, tipo_documento, riferimento_documento, fonte_copertura, stato, note,
             created_by, updated_by, approved_by, approved_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())')
            ->execute([$ambito, $eventId, $tipo, $data, $categoria,
                mb_substr($descrizione, 0, 500), $importo, $controparte,
                $documento !== null ? 'Altro' : null, $documento, $fonte, 'approvata', $note,
                $userId, $userId, $userId]);
    }
    return (int)$pdo->lastInsertId();
}

/** Verifica che un movimento uscita non sia già collegato a un'altra spesa attiva. */
function bl_movimento_libero(PDO $pdo, int $movimentoId, int $escludiSpesaId = 0): bool {
    [$scope, $sp] = bl_scope('s');
    $st = $pdo->prepare("SELECT COUNT(*) FROM benefici_spese s
        WHERE (s.movimento_id = ? OR s.movimento_rimborso_id = ?)
          AND s.archived_at IS NULL AND s.id <> ? AND $scope");
    $st->execute(array_merge([$movimentoId, $movimentoId, $escludiSpesaId], $sp));
    return (int)$st->fetchColumn() === 0;
}

/* ============================ GET: export e download (solo manager) ============================ */

if (isset($_GET['export']) || isset($_GET['attestato']) || isset($_GET['fascicolo']) || isset($_GET['allegato'])) {
    if (!$blManager) { http_response_code(403); exit('Accesso negato: export e documenti sono riservati a Disaster Manager e Amministratore.'); }
    try {
        if (isset($_GET['allegato'])) {
            $allegatoId = (int)$_GET['allegato'];
            [$scope, $sp] = bl_scope('al');
            $st = $pdo->prepare("SELECT al.* FROM benefici_allegati al WHERE al.id = ? AND al.archived_at IS NULL AND $scope");
            $st->execute(array_merge([$allegatoId], $sp));
            $al = $st->fetch(PDO::FETCH_ASSOC);
            if (!$al) { http_response_code(404); exit('Allegato non trovato.'); }
            $path = BeneficiLegge::allegatoPath($al);
            if (!is_file($path) || !is_readable($path)) { http_response_code(404); exit('File allegato non disponibile.'); }
            User::audit('benefici_allegato_scaricato', 'benefici_allegati', $allegatoId, 'Download allegato benefici di legge');
            bl_download_headers((string)$al['mime_type'], basename((string)$al['nome_originale']));
            header('Content-Length: ' . filesize($path));
            readfile($path);
            exit;
        }

        if (isset($_GET['attestato'])) {
            $volunteerId = (int)$_GET['attestato'];
            $attivazioneId = (int)($_GET['attivazione'] ?? 0);
            $attivazione = $attivazioneId > 0 ? bl_get_attivazione($pdo, $attivazioneId) : null;
            $volontario = $volunteerId > 0 ? bl_get_volontario($pdo, $volunteerId) : null;
            if (!$attivazione || !$volontario) { http_response_code(404); exit('Attivazione o volontario non trovato.'); }
            $giornate = bl_giornate_volontario($pdo, $attivazioneId, $volunteerId);
            if (!$giornate) { http_response_code(404); exit('Nessuna giornata registrata per questo volontario in questa attivazione.'); }
            $errori = BeneficiLegge::completezzaAttestato($pdo, $attivazione, $volontario);
            if ($errori) {
                http_response_code(422);
                echo '<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Attestato non generabile</title></head><body style="font-family:system-ui,sans-serif;padding:24px;max-width:720px;margin:auto">';
                echo '<h1>Attestato non generabile</h1><p>Correggi prima questi dati:</p><ul>';
                foreach ((array)$errori as $e) echo '<li>' . bl_h(is_array($e) ? implode(' ', $e) : $e) . '</li>';
                echo '</ul><p><a href="benefici_legge.php?attivazione=' . $attivazioneId . '">Torna all\'attivazione</a></p></body></html>';
                exit;
            }
            $download = (string)($_GET['download'] ?? '0') === '1';
            User::audit('benefici_attestato_' . ($download ? 'scaricato' : 'anteprima'), 'benefici_attivazioni', $attivazioneId,
                'Attestato volontario #' . $volunteerId . ', giornate ' . count($giornate));
            $pdf = bl_attestato_pdf($attivazione, $volontario, $giornate);
            bl_download_headers('application/pdf', 'attestato_' . $attivazioneId . '_' . $volunteerId . '.pdf', !$download);
            header('Content-Length: ' . strlen($pdf));
            echo $pdf;
            exit;
        }

        if (isset($_GET['export']) && $_GET['export'] === 'csv_pratiche') {
            [$scope, $sp] = bl_scope('p');
            [$aScope, $aParams] = bl_scope('a');
            [$vScope, $vParams] = bl_tenant_sql('v');
            $where = [$scope];
            $params = array_merge($aParams, $vParams, $sp);
            $stato = (string)($_GET['stato'] ?? '');
            if (isset(BeneficiLegge::STATI_PRATICA[$stato])) { $where[] = 'p.stato = ?'; $params[] = $stato; }
            $tipo = (string)($_GET['tipo'] ?? '');
            if (in_array($tipo, ['datore', 'autonomo', 'organizzazione'], true)) { $where[] = 'p.tipo = ?'; $params[] = $tipo; }
            $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 120);
            if ($q !== '') {
                $where[] = '(a.titolo LIKE ? OR v.cognome LIKE ? OR v.nome LIKE ? OR p.datore_denominazione LIKE ? OR p.protocollo_presentazione LIKE ?)';
                $like = bl_like($q);
                array_push($params, $like, $like, $like, $like, $like);
            }
            $st = $pdo->prepare("SELECT p.*, a.titolo AS attivazione_titolo, a.protocollo AS attivazione_protocollo,
                    v.nome AS volontario_nome, v.cognome AS volontario_cognome
                FROM benefici_pratiche p
                JOIN benefici_attivazioni a ON a.id = p.attivazione_id AND $aScope
                LEFT JOIN volunteers v ON v.id = p.volunteer_id AND $vScope
                WHERE " . implode(' AND ', $where) . ' ORDER BY p.data_scadenza, p.id LIMIT 5000');
            $st->execute($params);
            $rows = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rows[] = [$r['id'], bl_tipo_pratica_label((string)$r['tipo']),
                    bl_label(BeneficiLegge::STATI_PRATICA, $r['stato']), $r['attivazione_titolo'],
                    $r['attivazione_protocollo'], trim((string)$r['volontario_cognome'] . ' ' . (string)$r['volontario_nome']),
                    $r['datore_denominazione'], $r['datore_pec'],
                    $r['importo_richiesto'] !== null ? number_format((float)$r['importo_richiesto'], 2, ',', '') : '',
                    $r['importo_approvato'] !== null ? number_format((float)$r['importo_approvato'], 2, ',', '') : '',
                    $r['importo_rimborsato'] !== null ? number_format((float)$r['importo_rimborsato'], 2, ',', '') : '',
                    $r['anticipazione_importo'] !== null ? number_format((float)$r['anticipazione_importo'], 2, ',', '') : '',
                    $r['anticipazione_data'], $r['modalita_rimborso'], $r['data_presentazione'],
                    $r['protocollo_presentazione'], $r['data_scadenza'], $r['note']];
            }
            User::audit('benefici_export_csv_pratiche', 'benefici_pratiche', null, 'Righe: ' . count($rows));
            $csv = bl_csv_string(['ID', 'Tipo', 'Stato', 'Attivazione', 'Protocollo attivazione', 'Volontario',
                'Datore', 'PEC datore', 'Importo richiesto EUR', 'Importo approvato EUR', 'Importo rimborsato EUR',
                'Anticipazione EUR', 'Data anticipazione', 'Modalità rimborso', 'Data presentazione',
                'Protocollo presentazione', 'Scadenza', 'Note'], $rows);
            bl_download_headers('text/csv; charset=utf-8', 'benefici_pratiche_' . date('Ymd_His') . '.csv');
            header('Content-Length: ' . strlen($csv));
            echo $csv;
            exit;
        }

        if (isset($_GET['export']) && $_GET['export'] === 'csv_spese') {
            [$scope, $sp] = bl_scope('s');
            [$pScope, $pParams] = bl_scope('p');
            [$aScope, $aParams] = bl_scope('a');
            $st = $pdo->prepare("SELECT s.*, p.id AS pratica_ref, a.titolo AS attivazione_titolo
                FROM benefici_spese s
                JOIN benefici_pratiche p ON p.id = s.pratica_id AND $pScope
                JOIN benefici_attivazioni a ON a.id = p.attivazione_id AND $aScope
                WHERE s.archived_at IS NULL AND $scope
                ORDER BY s.data_spesa, s.id LIMIT 5000");
            $st->execute(array_merge($pParams, $aParams, $sp));
            $rows = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                [$catLabel] = bl_categoria_spesa((string)$r['categoria']);
                $rows[] = [$r['id'], $r['pratica_ref'], $r['attivazione_titolo'], $catLabel, $r['descrizione'],
                    $r['data_spesa'], number_format((float)$r['importo'], 2, ',', ''),
                    $r['importo_ammesso'] !== null ? number_format((float)$r['importo_ammesso'], 2, ',', '') : '',
                    !empty($r['autorizzazione_preventiva']) ? 'Sì' : 'No', $r['autorizzazione_riferimento'],
                    $r['fornitore'], $r['documento_riferimento'], $r['movimento_id'], $r['movimento_rimborso_id'], $r['note']];
            }
            User::audit('benefici_export_csv_spese', 'benefici_spese', null, 'Righe: ' . count($rows));
            $csv = bl_csv_string(['ID', 'Pratica ID', 'Attivazione', 'Categoria', 'Descrizione', 'Data spesa',
                'Importo EUR', 'Importo ammesso EUR', 'Autorizzazione preventiva', 'Riferimento autorizzazione',
                'Fornitore', 'Documento', 'Movimento uscita ID', 'Movimento rimborso ID', 'Note'], $rows);
            bl_download_headers('text/csv; charset=utf-8', 'benefici_spese_' . date('Ymd_His') . '.csv');
            header('Content-Length: ' . strlen($csv));
            echo $csv;
            exit;
        }

        if (isset($_GET['fascicolo'])) {
            $praticaId = (int)$_GET['fascicolo'];
            $pratica = $praticaId > 0 ? bl_get_pratica($pdo, $praticaId) : null;
            if (!$pratica) { http_response_code(404); exit('Pratica non trovata.'); }
            if (!class_exists('ZipArchive')) { http_response_code(501); exit('Export ZIP non disponibile su questo server (estensione ZipArchive assente).'); }
            $attivazione = bl_get_attivazione($pdo, (int)$pratica['attivazione_id']);
            $spese = bl_spese_pratica($pdo, $praticaId, false, $blUserId);
            $tmpZip = tempnam(sys_get_temp_dir(), 'geem_benefici_');
            if ($tmpZip === false) throw new RuntimeException('Creazione fascicolo temporaneo fallita.');
            $zip = new ZipArchive();
            if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                @unlink($tmpZip);
                throw new RuntimeException('Apertura fascicolo ZIP fallita.');
            }
            $note = [];
            $zip->addFromString('riepilogo_pratica.pdf', bl_riepilogo_pratica_pdf($pdo, $pratica, $spese));
            $speseRows = [];
            foreach ($spese as $s) {
                [$catLabel] = bl_categoria_spesa((string)$s['categoria']);
                $speseRows[] = [$s['id'], $catLabel, $s['descrizione'], $s['data_spesa'],
                    number_format((float)$s['importo'], 2, ',', ''),
                    $s['importo_ammesso'] !== null ? number_format((float)$s['importo_ammesso'], 2, ',', '') : '',
                    $s['fornitore'], $s['documento_riferimento'], $s['movimento_id'], $s['movimento_rimborso_id']];
            }
            $zip->addFromString('spese.csv', bl_csv_string(
                ['ID', 'Categoria', 'Descrizione', 'Data', 'Importo EUR', 'Ammesso EUR', 'Fornitore', 'Documento', 'Movimento uscita', 'Movimento rimborso'],
                $speseRows));
            // Attestati: volontario della pratica, oppure tutti i presenti dell'attivazione.
            $volIds = [];
            if (!empty($pratica['volunteer_id'])) $volIds[] = (int)$pratica['volunteer_id'];
            elseif ($attivazione) {
                foreach (bl_presenze_attivazione($pdo, (int)$attivazione['id']) as $pr) $volIds[(int)$pr['volunteer_id']] = (int)$pr['volunteer_id'];
                $volIds = array_values($volIds);
            }
            foreach ($volIds as $vid) {
                $vol = bl_get_volontario($pdo, $vid);
                if (!$vol || !$attivazione) continue;
                $giornate = bl_giornate_volontario($pdo, (int)$attivazione['id'], $vid);
                if (!$giornate) { $note[] = 'Attestato volontario #' . $vid . ' non incluso: nessuna giornata registrata.'; continue; }
                $errori = BeneficiLegge::completezzaAttestato($pdo, $attivazione, $vol);
                if ($errori) {
                    $note[] = 'Attestato volontario #' . $vid . ' non incluso: ' . implode('; ', array_map(
                        static fn($e) => is_array($e) ? implode(' ', $e) : (string)$e, (array)$errori));
                    continue;
                }
                $nomeFile = 'attestati/attestato_' . bl_safe_name(trim((string)$vol['cognome'] . '_' . (string)$vol['nome']), 'volontario_' . $vid) . '_' . $vid . '.pdf';
                $zip->addFromString($nomeFile, bl_attestato_pdf($attivazione, $vol, $giornate));
            }
            // Allegati: atto attivazione, pratica e spese.
            $allegati = [];
            if ($attivazione) $allegati = array_merge($allegati, bl_allegati($pdo, 'attivazione_id', (int)$attivazione['id']));
            $allegati = array_merge($allegati, bl_allegati($pdo, 'pratica_id', $praticaId));
            foreach ($spese as $s) $allegati = array_merge($allegati, bl_allegati($pdo, 'spesa_id', (int)$s['id']));
            foreach ($allegati as $al) {
                $path = BeneficiLegge::allegatoPath($al);
                $ext = strtolower(pathinfo((string)$al['nome_archivio'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) $ext = 'bin';
                $zipPath = 'allegati/' . (int)$al['id'] . '_' . bl_safe_name(pathinfo((string)$al['nome_originale'], PATHINFO_FILENAME), 'allegato') . '.' . $ext;
                if (is_file($path) && is_readable($path)) $zip->addFile($path, $zipPath);
                else $note[] = 'Allegato #' . (int)$al['id'] . ' (' . $al['nome_originale'] . ') non incluso: file non disponibile sul server.';
            }
            $indice = "Fascicolo pratica benefici di legge #" . $praticaId . "\n"
                . 'Tipo: ' . bl_tipo_pratica_label((string)$pratica['tipo']) . "\n"
                . 'Stato: ' . bl_label(BeneficiLegge::STATI_PRATICA, $pratica['stato']) . "\n"
                . 'Attivazione: ' . $pratica['attivazione_titolo'] . "\n"
                . 'Generato il ' . date('d/m/Y H:i') . "\n\n"
                . "Contenuto: riepilogo_pratica.pdf, spese.csv, attestati/, allegati/\n"
                . "Il fascicolo registra e prepara documenti: non dichiara che il beneficio spetti.\n";
            if ($note) $indice .= "\nNote:\n- " . implode("\n- ", $note) . "\n";
            $zip->addFromString('indice.txt', $indice);
            $zip->close();
            User::audit('benefici_fascicolo_scaricato', 'benefici_pratiche', $praticaId,
                'Fascicolo ZIP, allegati ' . count($allegati) . ', note ' . count($note));
            bl_download_headers('application/zip', 'fascicolo_pratica_' . $praticaId . '.zip');
            header('Content-Length: ' . filesize($tmpZip));
            readfile($tmpZip);
            @unlink($tmpZip);
            exit;
        }

        http_response_code(400);
        exit('Export non valido.');
    } catch (RuntimeException $e) {
        http_response_code(422);
        exit(bl_h($e->getMessage()));
    } catch (Throwable $e) {
        error_log('GEEM benefici export errore tecnico ' . get_class($e) . ': ' . $e->getMessage());
        http_response_code(500);
        exit('Si è verificato un errore tecnico. Riprova più tardi.');
    }
}

/* ============================ POST: azioni (CSRF verificato dal bootstrap) ============================ */

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        geem_csrf_verify_or_fail();

        if ($action === 'crea_attivazione' || $action === 'modifica_attivazione') {
            bl_require_manager();
            $d = bl_parse_attivazione($pdo);
            $cols = ['event_id', 'titolo', 'tipo_attivita', 'autorita_tipo', 'autorita_nome',
                'data_comunicazione', 'protocollo', 'data_inizio', 'data_fine', 'emergenza_nazionale',
                'estensione_autorizzata', 'estensione_riferimento', 'note'];
            if ($action === 'crea_attivazione') {
                $pdo->prepare('INSERT INTO benefici_attivazioni (comitato_id, ' . implode(',', $cols) . ', created_by, updated_by, sync_uuid)
                    VALUES (?' . str_repeat(',?', count($cols)) . ',?,?,?)')
                    ->execute(array_merge([$blTenantId], array_map(static fn($c) => $d[$c], $cols), [$blUserId, $blUserId, BeneficiLegge::uuid()]));
                $id = (int)$pdo->lastInsertId();
                User::audit('benefici_attivazione_creata', 'benefici_attivazioni', $id, $d['titolo']);
                $flash = 'Attivazione creata.';
            } else {
                $id = (int)($_POST['id'] ?? 0);
                $existing = $id > 0 ? bl_get_attivazione($pdo, $id) : null;
                if (!$existing) throw new RuntimeException('Attivazione non trovata o non accessibile.');
                if (!empty($existing['archived_at'])) throw new RuntimeException('Attivazione archiviata: modifica non consentita.');
                [$scope, $sp] = bl_scope('benefici_attivazioni');
                $sets = implode(',', array_map(static fn($c) => $c . '=?', $cols));
                $pdo->prepare("UPDATE benefici_attivazioni SET $sets, updated_by=? WHERE id=? AND $scope")
                    ->execute(array_merge(array_map(static fn($c) => $d[$c], $cols), [$blUserId, $id], $sp));
                User::audit('benefici_attivazione_modificata', 'benefici_attivazioni', $id, $d['titolo']);
                $flash = 'Attivazione aggiornata.';
            }
            // Allegato atto opzionale.
            if (!empty($_FILES['allegato_atto']) && (int)($_FILES['allegato_atto']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    BeneficiLegge::storeAllegato($pdo, ['attivazione_id' => $id], $_FILES['allegato_atto']);
                    $flash .= ' Atto allegato.';
                } catch (Throwable $e) {
                    $flash .= ' Attenzione: allegato atto non caricato (' . $e->getMessage() . '). Riprova dalla scheda attivazione.';
                }
            }
            bl_redirect(bl_current_url(['vista' => null, 'attivazione' => $id, 'pratica' => null, 'nuova' => null]), $flash);
        }

        if ($action === 'archivia_attivazione') {
            bl_require_manager();
            $id = (int)($_POST['id'] ?? 0);
            $existing = $id > 0 ? bl_get_attivazione($pdo, $id) : null;
            if (!$existing || !empty($existing['archived_at'])) throw new RuntimeException('Attivazione non trovata o già archiviata.');
            $reason = bl_text($_POST, 'archive_reason', 255);
            [$scope, $sp] = bl_scope('benefici_attivazioni');
            $pdo->prepare("UPDATE benefici_attivazioni SET archived_at=NOW(), archived_by=?, archive_reason=?, updated_by=?
                WHERE id=? AND archived_at IS NULL AND $scope")
                ->execute(array_merge([$blUserId, $reason, $blUserId, $id], $sp));
            User::audit('benefici_attivazione_archiviata', 'benefici_attivazioni', $id, (string)$reason);
            bl_redirect(bl_current_url(['vista' => 'attivazioni', 'attivazione' => null, 'pratica' => null]),
                'Attivazione archiviata. Nessun dato è stato cancellato.');
        }

        if ($action === 'importa_presenze') {
            bl_require_manager();
            $id = (int)($_POST['attivazione_id'] ?? 0);
            $existing = $id > 0 ? bl_get_attivazione($pdo, $id) : null;
            if (!$existing) throw new RuntimeException('Attivazione non trovata o non accessibile.');
            if (empty($existing['event_id'])) throw new RuntimeException('Attivazione senza evento collegato: import non possibile.');
            $res = BeneficiLegge::importaPresenzeEvento($pdo, $id);
            $inserite = (int)($res['inserite'] ?? $res[0] ?? 0);
            $gia = (int)($res['gia_presenti'] ?? $res[1] ?? 0);
            User::audit('benefici_presenze_importate', 'benefici_attivazioni', $id,
                'Inserite ' . $inserite . ', già presenti ' . $gia);
            bl_redirect(bl_current_url(['attivazione' => $id]),
                'Import presenze completato: ' . $inserite . ' inserite, ' . $gia . ' già presenti.');
        }

        if ($action === 'aggiungi_presenza') {
            if (!$blManager && !$blOperator) throw new RuntimeException('Inserimento presenze riservato a operatori e responsabili.');
            $attivazioneId = (int)($_POST['attivazione_id'] ?? 0);
            $attivazione = $attivazioneId > 0 ? bl_get_attivazione($pdo, $attivazioneId) : null;
            if (!$attivazione) throw new RuntimeException('Attivazione non trovata o non accessibile.');
            if (!empty($attivazione['archived_at'])) throw new RuntimeException('Attivazione archiviata: presenze non modificabili.');
            $volunteerId = (int)($_POST['volunteer_id'] ?? 0);
            if ($volunteerId <= 0 || !bl_get_volontario($pdo, $volunteerId)) {
                throw new RuntimeException('Seleziona un volontario valido.');
            }
            $data = bl_date_or_null($_POST, 'data', 'data presenza');
            if ($data === null) throw new RuntimeException('Indica la data della giornata.');
            $note = bl_text($_POST, 'note', 255);
            [$scope, $sp] = bl_scope('pr');
            $st = $pdo->prepare("SELECT pr.* FROM benefici_presenze pr
                WHERE pr.attivazione_id=? AND pr.volunteer_id=? AND pr.data=? AND $scope");
            $st->execute(array_merge([$attivazioneId, $volunteerId, $data], $sp));
            $existing = $st->fetch(PDO::FETCH_ASSOC);
            if ($existing && empty($existing['archived_at'])) {
                throw new RuntimeException('Giornata già registrata per questo volontario in questa attivazione.');
            }
            if ($existing) {
                [$uScope, $uParams] = bl_scope('benefici_presenze');
                $pdo->prepare("UPDATE benefici_presenze SET archived_at=NULL, archived_by=NULL, archive_reason=NULL,
                    fonte='manuale', note=?, created_by=? WHERE id=? AND $uScope")
                    ->execute(array_merge([$note, $blUserId, (int)$existing['id']], $uParams));
                $presenzaId = (int)$existing['id'];
            } else {
                $pdo->prepare("INSERT INTO benefici_presenze
                    (comitato_id, attivazione_id, volunteer_id, data, fonte, note, created_by, sync_uuid)
                    VALUES (?,?,?,?,?,?,?,?)")
                    ->execute([$blTenantId, $attivazioneId, $volunteerId, $data, 'manuale', $note, $blUserId, BeneficiLegge::uuid()]);
                $presenzaId = (int)$pdo->lastInsertId();
            }
            User::audit('benefici_presenza_aggiunta', 'benefici_presenze', $presenzaId,
                'Attivazione #' . $attivazioneId . ' volontario #' . $volunteerId . ' data ' . $data);
            bl_redirect(bl_current_url(['attivazione' => $attivazioneId]), 'Giornata registrata.');
        }

        if ($action === 'annulla_presenza') {
            if (!$blManager && !$blOperator) throw new RuntimeException('Operazione non consentita con il tuo profilo.');
            $id = (int)($_POST['id'] ?? 0);
            [$scope, $sp] = bl_scope('pr');
            $st = $pdo->prepare("SELECT pr.* FROM benefici_presenze pr WHERE pr.id=? AND pr.archived_at IS NULL AND $scope");
            $st->execute(array_merge([$id], $sp));
            $presenza = $st->fetch(PDO::FETCH_ASSOC);
            if (!$presenza) throw new RuntimeException('Presenza non trovata o già annullata.');
            if ($blOperator && (int)$presenza['created_by'] !== $blUserId) {
                throw new RuntimeException('Puoi annullare solo le giornate inserite da te.');
            }
            $reason = bl_text($_POST, 'archive_reason', 255);
            [$uScope, $uParams] = bl_scope('benefici_presenze');
            $pdo->prepare("UPDATE benefici_presenze SET archived_at=NOW(), archived_by=?, archive_reason=?
                WHERE id=? AND archived_at IS NULL AND $uScope")
                ->execute(array_merge([$blUserId, $reason, $id], $uParams));
            User::audit('benefici_presenza_annullata', 'benefici_presenze', $id, (string)$reason);
            bl_redirect(bl_current_url(['attivazione' => (int)$presenza['attivazione_id']]), 'Giornata annullata.');
        }

        if ($action === 'crea_pratica' || $action === 'modifica_pratica') {
            bl_require_manager();
            $parsed = bl_parse_pratica($pdo);
            $d = $parsed['data'];
            $cols = ['attivazione_id', 'tipo', 'volunteer_id', 'importo_richiesto', 'importo_approvato',
                'importo_rimborsato', 'anticipazione_importo', 'anticipazione_data', 'modalita_rimborso',
                'data_presentazione', 'protocollo_presentazione', 'data_scadenza', 'datore_denominazione',
                'datore_pec', 'note'];
            if ($action === 'crea_pratica') {
                $pdo->beginTransaction();
                try {
                    $pdo->prepare('INSERT INTO benefici_pratiche (comitato_id, ' . implode(',', $cols) . ', stato, created_by, updated_by, sync_uuid)
                        VALUES (?' . str_repeat(',?', count($cols)) . ",'bozza',?,?,?)")
                        ->execute(array_merge([$blTenantId], array_map(static fn($c) => $d[$c], $cols), [$blUserId, $blUserId, BeneficiLegge::uuid()]));
                    $id = (int)$pdo->lastInsertId();
                    bl_registra_storico($pdo, $id, null, 'bozza', 'Creazione pratica', $blUserId);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                User::audit('benefici_pratica_creata', 'benefici_pratiche', $id, 'Tipo ' . $d['tipo']);
                bl_redirect(bl_current_url(['vista' => null, 'pratica' => $id, 'attivazione' => null, 'nuova_pratica' => null]),
                    'Pratica creata in stato Bozza.');
            }
            $id = (int)($_POST['id'] ?? 0);
            $existing = $id > 0 ? bl_get_pratica($pdo, $id) : null;
            if (!$existing) throw new RuntimeException('Pratica non trovata o non accessibile.');
            if (!empty($existing['archived_at']) || $existing['stato'] === 'archiviata') {
                throw new RuntimeException('Pratica archiviata: riaprila prima di modificarla.');
            }
            [$scope, $sp] = bl_scope('benefici_pratiche');
            $sets = implode(',', array_map(static fn($c) => $c . '=?', $cols));
            $pdo->prepare("UPDATE benefici_pratiche SET $sets, updated_by=? WHERE id=? AND $scope")
                ->execute(array_merge(array_map(static fn($c) => $d[$c], $cols), [$blUserId, $id], $sp));
            User::audit('benefici_pratica_modificata', 'benefici_pratiche', $id, 'Tipo ' . $d['tipo']);
            bl_redirect(bl_current_url(['pratica' => $id]), 'Pratica aggiornata.');
        }

        if ($action === 'cambia_stato' || $action === 'archivia_pratica') {
            bl_require_manager();
            $id = (int)($_POST['id'] ?? 0);
            $pratica = $id > 0 ? bl_get_pratica($pdo, $id) : null;
            if (!$pratica) throw new RuntimeException('Pratica non trovata o non accessibile.');
            $nuovo = $action === 'archivia_pratica' ? 'archiviata' : (string)($_POST['nuovo_stato'] ?? '');
            $motivo = bl_text($_POST, 'motivo', 500);
            if ($motivo === null) $motivo = bl_text($_POST, 'archive_reason', 255);
            $da = (string)$pratica['stato'];
            $consentiti = bl_transizioni()[$da] ?? [];
            if (!in_array($nuovo, $consentiti, true)) {
                throw new RuntimeException('Transizione da "' . bl_label(BeneficiLegge::STATI_PRATICA, $da)
                    . '" a "' . bl_label(BeneficiLegge::STATI_PRATICA, $nuovo) . '" non consentita.');
            }
            if ((BeneficiLegge::richiedeMotivoTransizione($da, $nuovo) || $nuovo === 'respinta') && $motivo === null) {
                throw new RuntimeException('Indica il motivo per archiviare, respingere o riaprire la pratica.');
            }
            $pdo->beginTransaction();
            try {
                [$scope, $sp] = bl_scope('benefici_pratiche');
                if ($nuovo === 'archiviata') {
                    $pdo->prepare("UPDATE benefici_pratiche SET stato='archiviata', archived_at=NOW(), archived_by=?,
                        archive_reason=?, updated_by=? WHERE id=? AND $scope")
                        ->execute(array_merge([$blUserId, mb_substr((string)$motivo, 0, 255), $blUserId, $id], $sp));
                } elseif ($da === 'archiviata') {
                    $pdo->prepare("UPDATE benefici_pratiche SET stato=?, archived_at=NULL, archived_by=NULL,
                        archive_reason=NULL, updated_by=? WHERE id=? AND $scope")
                        ->execute(array_merge([$nuovo, $blUserId, $id], $sp));
                } else {
                    $pdo->prepare("UPDATE benefici_pratiche SET stato=?, updated_by=? WHERE id=? AND $scope")
                        ->execute(array_merge([$nuovo, $blUserId, $id], $sp));
                }
                bl_registra_storico($pdo, $id, $da, $nuovo, $motivo, $blUserId);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            User::audit('benefici_pratica_stato', 'benefici_pratiche', $id, $da . ' -> ' . $nuovo);
            bl_redirect(bl_current_url(['pratica' => $id]),
                'Stato pratica aggiornato: ' . bl_label(BeneficiLegge::STATI_PRATICA, $nuovo) . '.');
        }

        if ($action === 'aggiungi_spesa') {
            if (!$blManager && !$blOperator) throw new RuntimeException('Inserimento spese riservato a operatori e responsabili.');
            $praticaId = (int)($_POST['pratica_id'] ?? 0);
            $pratica = $praticaId > 0 ? bl_get_pratica($pdo, $praticaId) : null;
            if (!$pratica) throw new RuntimeException('Pratica non trovata o non accessibile.');
            if ($pratica['tipo'] !== 'organizzazione') {
                throw new RuntimeException('Le spese si registrano solo su pratiche organizzazione.');
            }
            if (!empty($pratica['archived_at']) || $pratica['stato'] === 'archiviata') {
                throw new RuntimeException('Pratica archiviata: spese non modificabili.');
            }
            $d = bl_parse_spesa();
            if ($blOperator) $d['importo_ammesso'] = null; // l'ammesso lo valuta il responsabile
            $movimentoId = null;
            $creaMovimento = false;
            if ($blManager) {
                $movimentoId = (int)($_POST['movimento_id'] ?? 0) ?: null;
                $creaMovimento = !empty($_POST['crea_movimento']);
                if ($movimentoId && $creaMovimento) {
                    throw new RuntimeException('Scegli: collega un movimento esistente oppure creane uno nuovo, non entrambi.');
                }
                if ($movimentoId) {
                    $mov = bl_get_movimento($pdo, $movimentoId);
                    if (!$mov || $mov['tipo'] !== 'uscita') throw new RuntimeException('Movimento uscita non trovato o non accessibile.');
                    if (!bl_movimento_libero($pdo, $movimentoId)) throw new RuntimeException('Movimento già collegato a un\'altra spesa.');
                }
            }
            $pdo->beginTransaction();
            try {
                $pdo->prepare('INSERT INTO benefici_spese
                    (comitato_id, pratica_id, categoria, descrizione, data_spesa, importo, importo_ammesso,
                     autorizzazione_preventiva, autorizzazione_riferimento, movimento_id, fornitore,
                     documento_riferimento, note, created_by, updated_by, sync_uuid)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$blTenantId, $praticaId, $d['categoria'], $d['descrizione'], $d['data_spesa'],
                        $d['importo'], $d['importo_ammesso'], $d['autorizzazione_preventiva'],
                        $d['autorizzazione_riferimento'], $movimentoId, $d['fornitore'],
                        $d['documento_riferimento'], $d['note'], $blUserId, $blUserId, BeneficiLegge::uuid()]);
                $spesaId = (int)$pdo->lastInsertId();
                if ($creaMovimento) {
                    $attivazione = bl_get_attivazione($pdo, (int)$pratica['attivazione_id']);
                    if (!$attivazione) throw new RuntimeException('Attivazione della pratica non trovata.');
                    [$catLabel] = bl_categoria_spesa($d['categoria']);
                    $movimentoId = bl_crea_movimento($pdo, $attivazione, 'uscita',
                        $d['data_spesa'] ?: date('Y-m-d'), bl_categoria_movimento($d['categoria']),
                        $catLabel . ': ' . $d['descrizione'], $d['importo'], $d['fornitore'],
                        $d['documento_riferimento'], 'Rimborso atteso',
                        'Movimento generato da spesa benefici di legge #' . $spesaId . ' (pratica #' . $praticaId . ')',
                        $blUserId);
                    [$uScope, $uParams] = bl_scope('benefici_spese');
                    $pdo->prepare("UPDATE benefici_spese SET movimento_id=? WHERE id=? AND $uScope")
                        ->execute(array_merge([$movimentoId, $spesaId], $uParams));
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            User::audit('benefici_spesa_aggiunta', 'benefici_spese', $spesaId,
                'Pratica #' . $praticaId . ' categoria ' . $d['categoria']
                . ($movimentoId ? ' movimento #' . $movimentoId : ''));
            bl_redirect(bl_current_url(['pratica' => $praticaId]),
                'Spesa registrata.' . ($creaMovimento ? ' Movimento di uscita creato in Rendicontazione.' : ''));
        }

        if ($action === 'archivia_spesa') {
            bl_require_manager();
            $id = (int)($_POST['id'] ?? 0);
            $spesa = $id > 0 ? bl_get_spesa($pdo, $id) : null;
            if (!$spesa || !empty($spesa['archived_at'])) throw new RuntimeException('Spesa non trovata o già archiviata.');
            $reason = bl_text($_POST, 'archive_reason', 255);
            [$scope, $sp] = bl_scope('benefici_spese');
            $pdo->prepare("UPDATE benefici_spese SET archived_at=NOW(), archived_by=?, archive_reason=?, updated_by=?
                WHERE id=? AND archived_at IS NULL AND $scope")
                ->execute(array_merge([$blUserId, $reason, $blUserId, $id], $sp));
            User::audit('benefici_spesa_archiviata', 'benefici_spese', $id, (string)$reason);
            bl_redirect(bl_current_url(['pratica' => (int)$spesa['pratica_id']]), 'Spesa archiviata.');
        }

        if ($action === 'collega_movimento') {
            bl_require_manager();
            $spesaId = (int)($_POST['spesa_id'] ?? 0);
            $spesa = $spesaId > 0 ? bl_get_spesa($pdo, $spesaId) : null;
            if (!$spesa || !empty($spesa['archived_at'])) throw new RuntimeException('Spesa non trovata o archiviata.');
            $movimentoId = (int)($_POST['movimento_id'] ?? 0) ?: null;
            if ($movimentoId) {
                $mov = bl_get_movimento($pdo, $movimentoId);
                if (!$mov || $mov['tipo'] !== 'uscita') throw new RuntimeException('Movimento uscita non trovato o non accessibile.');
                if (!bl_movimento_libero($pdo, $movimentoId, $spesaId)) {
                    throw new RuntimeException('Movimento già collegato a un\'altra spesa.');
                }
            }
            [$scope, $sp] = bl_scope('benefici_spese');
            $pdo->prepare("UPDATE benefici_spese SET movimento_id=?, updated_by=? WHERE id=? AND $scope")
                ->execute(array_merge([$movimentoId, $blUserId, $spesaId], $sp));
            User::audit('benefici_spesa_movimento_collegato', 'benefici_spese', $spesaId,
                $movimentoId ? 'Movimento #' . $movimentoId : 'Collegamento rimosso');
            bl_redirect(bl_current_url(['pratica' => (int)$spesa['pratica_id']]),
                $movimentoId ? 'Movimento collegato alla spesa.' : 'Collegamento movimento rimosso.');
        }

        if ($action === 'crea_movimento_spesa') {
            bl_require_manager();
            $spesaId = (int)($_POST['spesa_id'] ?? 0);
            $spesa = $spesaId > 0 ? bl_get_spesa($pdo, $spesaId) : null;
            if (!$spesa || !empty($spesa['archived_at'])) throw new RuntimeException('Spesa non trovata o archiviata.');
            if (!empty($spesa['movimento_id'])) throw new RuntimeException('Spesa già collegata a un movimento: doppio conteggio evitato.');
            $pratica = bl_get_pratica($pdo, (int)$spesa['pratica_id']);
            $attivazione = $pratica ? bl_get_attivazione($pdo, (int)$pratica['attivazione_id']) : null;
            if (!$pratica || !$attivazione) throw new RuntimeException('Pratica o attivazione non trovata.');
            [$catLabel] = bl_categoria_spesa((string)$spesa['categoria']);
            $pdo->beginTransaction();
            try {
                $movimentoId = bl_crea_movimento($pdo, $attivazione, 'uscita',
                    $spesa['data_spesa'] ?: date('Y-m-d'), bl_categoria_movimento((string)$spesa['categoria']),
                    $catLabel . ': ' . $spesa['descrizione'],
                    number_format((float)$spesa['importo'], 2, '.', ''), $spesa['fornitore'],
                    $spesa['documento_riferimento'], 'Rimborso atteso',
                    'Movimento generato da spesa benefici di legge #' . $spesaId . ' (pratica #' . (int)$spesa['pratica_id'] . ')',
                    $blUserId);
                [$scope, $sp] = bl_scope('benefici_spese');
                $upd = $pdo->prepare("UPDATE benefici_spese SET movimento_id=?, updated_by=?
                    WHERE id=? AND movimento_id IS NULL AND $scope");
                $upd->execute(array_merge([$movimentoId, $blUserId, $spesaId], $sp));
                if ($upd->rowCount() !== 1) throw new RuntimeException('Collegamento già presente: doppio conteggio evitato.');
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            User::audit('benefici_spesa_movimento_creato', 'benefici_spese', $spesaId, 'Movimento #' . $movimentoId);
            bl_redirect(bl_current_url(['pratica' => (int)$spesa['pratica_id']]),
                'Movimento di uscita creato in Rendicontazione e collegato alla spesa.');
        }

        if ($action === 'registra_rimborso') {
            bl_require_manager();
            $praticaId = (int)($_POST['pratica_id'] ?? 0);
            $pratica = $praticaId > 0 ? bl_get_pratica($pdo, $praticaId) : null;
            if (!$pratica) throw new RuntimeException('Pratica non trovata o non accessibile.');
            if (!empty($pratica['archived_at']) || $pratica['stato'] === 'archiviata') {
                throw new RuntimeException('Pratica archiviata: riaprila prima di registrare un rimborso.');
            }
            $spesaId = (int)($_POST['spesa_id'] ?? 0) ?: null;
            $spesa = null;
            if ($spesaId) {
                $spesa = bl_get_spesa($pdo, $spesaId);
                if (!$spesa || (int)$spesa['pratica_id'] !== $praticaId || !empty($spesa['archived_at'])) {
                    throw new RuntimeException('Spesa non trovata in questa pratica.');
                }
                if (!empty($spesa['movimento_rimborso_id'])) {
                    throw new RuntimeException('Rimborso già registrato per questa spesa: doppio conteggio evitato.');
                }
            }
            $importo = bl_decimal_required($_POST, 'importo', 'importo rimborso ricevuto');
            $data = bl_date_or_null($_POST, 'data', 'data rimborso') ?: date('Y-m-d');
            $attivazione = bl_get_attivazione($pdo, (int)$pratica['attivazione_id']);
            if (!$attivazione) throw new RuntimeException('Attivazione della pratica non trovata.');
            $fonte = bl_text($_POST, 'fonte', 160);
            if ($fonte === null) {
                $fonte = match ((string)$attivazione['autorita_tipo']) {
                    'dipartimento' => 'Dipartimento Protezione Civile',
                    'regione', 'provincia_autonoma' => 'Protezione Civile regionale',
                    'comune' => 'Protezione Civile comunale',
                    default => 'Altro ente',
                };
            }
            if (!in_array($fonte, Rendicontazione::FONTI_COPERTURA, true)) $fonte = 'Altro ente';
            $controparte = bl_text($_POST, 'controparte', 255)
                ?: ($attivazione['autorita_nome'] ?: $fonte);
            $pdo->beginTransaction();
            try {
                $movimentoId = bl_crea_movimento($pdo, $attivazione, 'entrata', $data,
                    'Contributi e rimborsi ricevuti',
                    'Rimborso benefici di legge pratica #' . $praticaId . ' — ' . $attivazione['titolo'],
                    $importo, $controparte, bl_text($_POST, 'documento_riferimento', 160), $fonte,
                    'Entrata generata da rimborso benefici di legge, pratica #' . $praticaId
                        . ($spesaId ? ', spesa #' . $spesaId : ''),
                    $blUserId);
                if ($spesaId) {
                    [$sScope, $sParams] = bl_scope('benefici_spese');
                    $upd = $pdo->prepare("UPDATE benefici_spese SET movimento_rimborso_id=?, updated_by=?
                        WHERE id=? AND movimento_rimborso_id IS NULL AND $sScope");
                    $upd->execute(array_merge([$movimentoId, $blUserId, $spesaId], $sParams));
                    if ($upd->rowCount() !== 1) throw new RuntimeException('Rimborso già collegato: doppio conteggio evitato.');
                }
                $rimborsato = (float)($pratica['importo_rimborsato'] ?? 0) + (float)$importo;
                $target = (float)($pratica['importo_approvato'] ?? $pratica['importo_richiesto'] ?? 0);
                $completo = $target > 0 && $rimborsato >= $target - 0.005;
                [$pScope, $pParams] = bl_scope('benefici_pratiche');
                if ($completo && in_array($pratica['stato'], ['approvata', 'presentata', 'in_istruttoria', 'integrazione_richiesta'], true)) {
                    $pdo->prepare("UPDATE benefici_pratiche SET importo_rimborsato=?, stato='rimborsata', updated_by=?
                        WHERE id=? AND $pScope")
                        ->execute(array_merge([number_format($rimborsato, 2, '.', ''), $blUserId, $praticaId], $pParams));
                    bl_registra_storico($pdo, $praticaId, (string)$pratica['stato'], 'rimborsata',
                        'Rimborso completo registrato, movimento #' . $movimentoId, $blUserId);
                } else {
                    $pdo->prepare("UPDATE benefici_pratiche SET importo_rimborsato=?, updated_by=? WHERE id=? AND $pScope")
                        ->execute(array_merge([number_format($rimborsato, 2, '.', ''), $blUserId, $praticaId], $pParams));
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            User::audit('benefici_rimborso_registrato', 'benefici_pratiche', $praticaId,
                'Movimento entrata #' . $movimentoId . ($spesaId ? ' spesa #' . $spesaId : ''));
            bl_redirect(bl_current_url(['pratica' => $praticaId]),
                'Rimborso registrato come entrata in Rendicontazione e collegato.');
        }

        if ($action === 'carica_allegato') {
            bl_require_manager();
            $parent = [];
            foreach (['attivazione_id', 'pratica_id', 'spesa_id'] as $k) {
                if ((int)($_POST[$k] ?? 0) > 0) $parent[$k] = (int)$_POST[$k];
            }
            if (count($parent) !== 1) throw new RuntimeException('Allegato da collegare a una sola entità (attivazione, pratica o spesa).');
            $key = array_key_first($parent);
            $exists = match ($key) {
                'attivazione_id' => bl_get_attivazione($pdo, $parent[$key]),
                'pratica_id' => bl_get_pratica($pdo, $parent[$key]),
                default => bl_get_spesa($pdo, $parent[$key]),
            };
            if (!$exists) throw new RuntimeException('Entità di destinazione non trovata o non accessibile.');
            if (empty($_FILES['allegato']) || (int)($_FILES['allegato']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new RuntimeException('Seleziona un file PDF, JPG o PNG (max 10 MB).');
            }
            $allegatoId = BeneficiLegge::storeAllegato($pdo, $parent, $_FILES['allegato']);
            User::audit('benefici_allegato_caricato', 'benefici_allegati', $allegatoId, $key . ' #' . $parent[$key]);
            bl_redirect(bl_current_url(), 'Allegato caricato.');
        }

        if ($action === 'archivia_allegato') {
            bl_require_manager();
            $id = (int)($_POST['id'] ?? 0);
            [$scope, $sp] = bl_scope('al');
            $st = $pdo->prepare("SELECT al.* FROM benefici_allegati al WHERE al.id=? AND al.archived_at IS NULL AND $scope");
            $st->execute(array_merge([$id], $sp));
            $al = $st->fetch(PDO::FETCH_ASSOC);
            if (!$al) throw new RuntimeException('Allegato non trovato o già archiviato.');
            $reason = bl_text($_POST, 'archive_reason', 255);
            [$uScope, $uParams] = bl_scope('benefici_allegati');
            $pdo->prepare("UPDATE benefici_allegati SET archived_at=NOW(), archived_by=?, archive_reason=?
                WHERE id=? AND archived_at IS NULL AND $uScope")
                ->execute(array_merge([$blUserId, $reason, $id], $uParams));
            User::audit('benefici_allegato_archiviato', 'benefici_allegati', $id, (string)$reason);
            bl_redirect(bl_current_url(), 'Allegato archiviato. Il file resta conservato in area privata.');
        }

        if ($action === 'aggiungi_parametro') {
            if (!$blAdmin) throw new RuntimeException('Parametro tetto autonomo riservato all\'Amministratore.');
            $valore = bl_decimal_required($_POST, 'valore', 'tetto giornaliero autonomo');
            $dataValidita = bl_date_or_null($_POST, 'data_validita', 'data validità');
            if ($dataValidita === null) throw new RuntimeException('Indica la data di validità del parametro.');
            $riferimento = bl_text($_POST, 'riferimento', 255);
            $pdo->prepare('INSERT INTO benefici_parametri (comitato_id, chiave, valore, data_validita, riferimento, created_by, sync_uuid)
                VALUES (?,?,?,?,?,?,?)')
                ->execute([$blTenantId, 'tetto_autonomo_giornaliero', $valore, $dataValidita, $riferimento, $blUserId, BeneficiLegge::uuid()]);
            $id = (int)$pdo->lastInsertId();
            User::audit('benefici_parametro_aggiunto', 'benefici_parametri', $id,
                'Tetto autonomo ' . $valore . ' dal ' . $dataValidita);
            bl_redirect(bl_current_url(['vista' => 'panoramica']), 'Parametro tetto autonomo registrato.');
        }

        throw new RuntimeException('Azione non riconosciuta.');
    } catch (RuntimeException $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('GEEM benefici errore tecnico action=' . $action . ' ' . get_class($e) . ': ' . $e->getMessage());
        $error = 'Si è verificato un errore tecnico. Riprova; se il problema continua, segnalalo all\'amministratore.';
    }
}

/* ============================ Preparazione viste ============================ */

$vista = (string)($_GET['vista'] ?? 'panoramica');
if (!in_array($vista, ['panoramica', 'attivazioni', 'pratiche'], true)) $vista = 'panoramica';
$attivazioneId = (int)($_GET['attivazione'] ?? 0);
$praticaId = (int)($_GET['pratica'] ?? 0);
$blReadOnly = !$blManager && !$blOperator;
if ($blReadOnly) { $vista = 'panoramica'; $attivazioneId = 0; $praticaId = 0; }

$detailAttivazione = null;
$detailPratica = null;
if ($praticaId > 0) {
    $detailPratica = bl_get_pratica($pdo, $praticaId);
    if (!$detailPratica) { http_response_code(404); $error = $error ?: 'Pratica non trovata.'; }
    elseif ($blOperator && $detailPratica['tipo'] !== 'organizzazione') {
        http_response_code(403);
        $detailPratica = null;
        $error = $error ?: 'Con il tuo profilo puoi aprire solo pratiche organizzazione, senza importi e dati datore.';
    }
} elseif ($attivazioneId > 0) {
    $detailAttivazione = bl_get_attivazione($pdo, $attivazioneId);
    if (!$detailAttivazione) { http_response_code(404); $error = $error ?: 'Attivazione non trovata.'; }
}

$kpi = BeneficiLegge::kpi($pdo);
$volontari = ($blManager || $blOperator) ? bl_volontari($pdo) : [];
$eventi = $blManager ? bl_eventi($pdo) : [];
$movimentiUscita = $blManager ? bl_movimenti_uscita($pdo) : [];

/* ---- Helper di rendering ---- */

function bl_badge(string $text, string $class = ''): string {
    return '<span class="bl-badge ' . bl_h($class) . '">' . bl_h($text) . '</span>';
}
function bl_options(array $map, $selected, string $emptyLabel = ''): string {
    $html = $emptyLabel !== '' ? '<option value="">' . bl_h($emptyLabel) . '</option>' : '';
    foreach ($map as $k => $label) {
        $html .= '<option value="' . bl_h($k) . '"' . ((string)$selected === (string)$k ? ' selected' : '') . '>'
            . bl_h(is_array($label) ? ($label[0] ?? $k) : $label) . '</option>';
    }
    return $html;
}
function bl_volontari_options(array $volontari, $selected, string $emptyLabel): string {
    $html = '<option value="">' . bl_h($emptyLabel) . '</option>';
    foreach ($volontari as $v) {
        $html .= '<option value="' . (int)$v['id'] . '"' . ((int)$selected === (int)$v['id'] ? ' selected' : '') . '>'
            . bl_h(trim((string)$v['cognome'] . ' ' . (string)$v['nome'])) . '</option>';
    }
    return $html;
}
function bl_allegati_html(PDO $pdo, string $colonna, int $id, string $returnUrl): string {
    $allegati = bl_allegati($pdo, $colonna, $id);
    $html = '<div class="bl-allegati"><strong>Allegati</strong>';
    if (!$allegati) $html .= '<p class="bl-muted">Nessun allegato attivo.</p>';
    foreach ($allegati as $al) {
        $html .= '<div class="bl-allegato"><a href="benefici_legge.php?allegato=' . (int)$al['id'] . '">'
            . bl_h($al['nome_originale']) . '</a> <small>' . bl_h(number_format(((int)$al['dimensione']) / 1024, 0, ',', '.'))
            . ' KB · ' . bl_data(substr((string)$al['created_at'], 0, 10)) . '</small> '
            . '<form method="POST" action="' . bl_h($returnUrl) . '" class="bl-inline" '
            . 'onsubmit="return confirm(\'Archiviare questo allegato? Il file resta in area privata ma non sarà più scaricabile.\')">'
            . geem_csrf_field() . '<input type="hidden" name="action" value="archivia_allegato">'
            . '<input type="hidden" name="id" value="' . (int)$al['id'] . '">'
            . '<button class="btn btn-secondary" type="submit">Archivia allegato</button></form></div>';
    }
    $html .= '<form method="POST" enctype="multipart/form-data" action="' . bl_h($returnUrl) . '" class="bl-upload">'
        . geem_csrf_field() . '<input type="hidden" name="action" value="carica_allegato">'
        . '<input type="hidden" name="' . bl_h($colonna) . '" value="' . $id . '">'
        . '<label>Carica allegato PDF/JPG/PNG max 10 MB<input type="file" name="allegato" '
        . 'accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" class="form-control" required></label>'
        . '<button class="btn" type="submit">Carica allegato</button></form></div>';
    return $html;
}
function bl_attivazione_form(array $eventi, ?array $a, string $actionName, string $submitLabel, string $returnUrl): string {
    $v = static fn($k) => bl_h($a[$k] ?? '');
    $html = '<form method="POST" enctype="multipart/form-data" action="' . bl_h($returnUrl) . '" class="bl-form">'
        . geem_csrf_field() . '<input type="hidden" name="action" value="' . bl_h($actionName) . '">';
    if ($a) $html .= '<input type="hidden" name="id" value="' . (int)$a['id'] . '">';
    $html .= '<label class="bl-wide">Titolo attivazione *<input name="titolo" maxlength="255" class="form-control" value="' . $v('titolo') . '" required></label>'
        . '<label>Evento collegato (opzionale)<select name="event_id" class="form-control"><option value="">— Nessun evento —</option>';
    foreach ($eventi as $e) {
        $html .= '<option value="' . (int)$e['id'] . '"' . ((int)($a['event_id'] ?? 0) === (int)$e['id'] ? ' selected' : '') . '>'
            . bl_h($e['nome']) . (!empty($e['inizio']) ? ' (' . bl_data(substr((string)$e['inizio'], 0, 10)) . ')' : '') . '</option>';
    }
    $html .= '</select></label>'
        . '<label>Tipo attività *<select name="tipo_attivita" class="form-control" required>'
        . bl_options(BeneficiLegge::TIPI_ATTIVITA, $a['tipo_attivita'] ?? 'soccorso_assistenza') . '</select></label>'
        . '<label>Autorità competente *<select name="autorita_tipo" class="form-control" required>'
        . bl_options(BeneficiLegge::AUTORITA, $a['autorita_tipo'] ?? 'dipartimento') . '</select></label>'
        . '<label>Nome autorità<input name="autorita_nome" maxlength="255" class="form-control" value="' . $v('autorita_nome') . '"></label>'
        . '<label>Data comunicazione atto<input type="date" name="data_comunicazione" class="form-control" value="' . $v('data_comunicazione') . '"></label>'
        . '<label>Protocollo atto<input name="protocollo" maxlength="120" class="form-control" value="' . $v('protocollo') . '"></label>'
        . '<label>Data inizio<input type="date" name="data_inizio" class="form-control" value="' . $v('data_inizio') . '"></label>'
        . '<label>Data fine<input type="date" name="data_fine" class="form-control" value="' . $v('data_fine') . '"></label>'
        . '<label class="bl-check"><input type="checkbox" name="emergenza_nazionale" value="1"'
        . (!empty($a['emergenza_nazionale']) ? ' checked' : '') . '> Emergenza nazionale dichiarata (limiti 60/180)</label>'
        . '<label class="bl-check"><input type="checkbox" name="estensione_autorizzata" value="1"'
        . (!empty($a['estensione_autorizzata']) ? ' checked' : '') . '> Estensione autorizzata oltre i limiti ordinari</label>'
        . '<label>Riferimento autorizzazione estensione<input name="estensione_riferimento" maxlength="255" class="form-control" value="' . $v('estensione_riferimento') . '"></label>'
        . '<label>Allegato atto (PDF/JPG/PNG max 10 MB)<input type="file" name="allegato_atto" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" class="form-control"></label>'
        . '<label class="bl-wide">Note<textarea name="note" rows="3" class="form-control">' . $v('note') . '</textarea></label>'
        . '<div class="bl-wide bl-actions"><button class="btn" type="submit">' . bl_h($submitLabel) . '</button></div></form>';
    return $html;
}
function bl_pratica_form(PDO $pdo, array $volontari, ?array $p, ?int $attivazionePreselezionata, string $returnUrl): string {
    [$scope, $sp] = bl_scope('a');
    $st = $pdo->prepare("SELECT a.id, a.titolo FROM benefici_attivazioni a
        WHERE a.archived_at IS NULL AND $scope ORDER BY a.data_inizio DESC, a.id DESC LIMIT 300");
    $st->execute($sp);
    $attivazioni = $st->fetchAll(PDO::FETCH_ASSOC);
    $v = static fn($k) => bl_h($p[$k] ?? '');
    $num = static fn($k) => isset($p[$k]) && $p[$k] !== null ? number_format((float)$p[$k], 2, ',', '') : '';
    $selAtt = $p['attivazione_id'] ?? $attivazionePreselezionata;
    $html = '<form method="POST" action="' . bl_h($returnUrl) . '" class="bl-form">' . geem_csrf_field()
        . '<input type="hidden" name="action" value="' . ($p ? 'modifica_pratica' : 'crea_pratica') . '">';
    if ($p) $html .= '<input type="hidden" name="id" value="' . (int)$p['id'] . '">';
    $html .= '<label>Attivazione *<select name="attivazione_id" class="form-control" required><option value="">— Seleziona attivazione —</option>';
    foreach ($attivazioni as $a) {
        $html .= '<option value="' . (int)$a['id'] . '"' . ((int)$selAtt === (int)$a['id'] ? ' selected' : '') . '>'
            . bl_h($a['titolo']) . '</option>';
    }
    $html .= '</select></label>'
        . '<label>Tipo pratica *<select name="tipo" class="form-control" required>'
        . bl_options(BeneficiLegge::TIPI_PRATICA, $p['tipo'] ?? 'datore')
        . '</select></label>'
        . '<label>Volontario (obbligatorio datore/autonomo)<select name="volunteer_id" class="form-control">'
        . bl_volontari_options($volontari, $p['volunteer_id'] ?? 0, '— Nessuno (solo organizzazione) —') . '</select></label>'
        . '<label>Importo richiesto €<input name="importo_richiesto" inputmode="decimal" class="form-control" value="' . $num('importo_richiesto') . '"></label>'
        . '<label>Importo approvato €<input name="importo_approvato" inputmode="decimal" class="form-control" value="' . $num('importo_approvato') . '"></label>'
        . '<label>Importo rimborsato €<input name="importo_rimborsato" inputmode="decimal" class="form-control" value="' . $num('importo_rimborsato') . '"></label>'
        . '<label>Anticipazione €<input name="anticipazione_importo" inputmode="decimal" class="form-control" value="' . $num('anticipazione_importo') . '"></label>'
        . '<label>Data anticipazione<input type="date" name="anticipazione_data" class="form-control" value="' . $v('anticipazione_data') . '"></label>'
        . '<label>Modalità rimborso (solo datore)<select name="modalita_rimborso" class="form-control">'
        . bl_options(['pagamento' => 'Pagamento', 'credito_imposta' => 'Credito d\'imposta'], $p['modalita_rimborso'] ?? '', '— Non indicata —')
        . '</select></label>'
        . '<label>Data presentazione<input type="date" name="data_presentazione" class="form-control" value="' . $v('data_presentazione') . '"></label>'
        . '<label>Protocollo presentazione<input name="protocollo_presentazione" maxlength="120" class="form-control" value="' . $v('protocollo_presentazione') . '"></label>'
        . '<label>Datore (vuoto = da rubrica)<input name="datore_denominazione" maxlength="255" class="form-control" value="' . $v('datore_denominazione') . '"></label>'
        . '<label>PEC datore (vuoto = da rubrica)<input name="datore_pec" maxlength="255" class="form-control" value="' . $v('datore_pec') . '"></label>'
        . '<label class="bl-wide">Note<textarea name="note" rows="3" class="form-control">' . $v('note') . '</textarea></label>'
        . '<div class="bl-wide bl-actions"><button class="btn" type="submit">' . ($p ? 'Salva modifiche pratica' : 'Crea pratica') . '</button></div></form>'
        . '<p class="bl-muted">La scadenza è calcolata dall\'attivazione (fine attività + 2 anni). '
        . 'Per gli autonomi il tetto giornaliero vigente è ' . bl_money(BeneficiLegge::tettoAutonomo($pdo, null)) . '.</p>';
    return $html;
}
function bl_spesa_form(array $pratica, array $movimentiUscita, bool $manager, string $returnUrl): string {
    $html = '<form method="POST" action="' . bl_h($returnUrl) . '" class="bl-form">' . geem_csrf_field()
        . '<input type="hidden" name="action" value="aggiungi_spesa">'
        . '<input type="hidden" name="pratica_id" value="' . (int)$pratica['id'] . '">'
        . '<label>Categoria *<select name="categoria" class="form-control" required>';
    foreach (BeneficiLegge::CATEGORIE_SPESA as $codice => $c) {
        [$label, $richiede, $nota] = bl_categoria_spesa((string)$codice);
        $html .= '<option value="' . bl_h($codice) . '" title="' . bl_h($nota) . '">'
            . bl_h($label) . ($richiede ? ' (autorizzazione preventiva)' : '') . '</option>';
    }
    $html .= '</select></label>'
        . '<label class="bl-wide">Descrizione *<input name="descrizione" maxlength="500" class="form-control" required></label>'
        . '<label>Data spesa<input type="date" name="data_spesa" class="form-control"></label>'
        . '<label>Importo € *<input name="importo" inputmode="decimal" class="form-control" required></label>';
    if ($manager) {
        $html .= '<label>Importo ammesso €<input name="importo_ammesso" inputmode="decimal" class="form-control"></label>';
    }
    $html .= '<label class="bl-check"><input type="checkbox" name="autorizzazione_preventiva" value="1"> Autorizzazione preventiva ottenuta</label>'
        . '<label>Riferimento autorizzazione<input name="autorizzazione_riferimento" maxlength="255" class="form-control"></label>'
        . '<label>Fornitore<input name="fornitore" maxlength="255" class="form-control"></label>'
        . '<label>Documento (tipo/numero)<input name="documento_riferimento" maxlength="160" class="form-control"></label>';
    if ($manager) {
        $html .= '<label>Movimento uscita collegato<select name="movimento_id" class="form-control"><option value="">— Nessuno —</option>';
        foreach ($movimentiUscita as $m) {
            $html .= '<option value="' . (int)$m['id'] . '">' . bl_data($m['data_movimento']) . ' · '
                . bl_h(mb_substr((string)$m['descrizione'], 0, 60)) . ' · ' . bl_money($m['importo']) . '</option>';
        }
        $html .= '</select></label>'
            . '<label class="bl-check"><input type="checkbox" name="crea_movimento" value="1"> Crea movimento di uscita in Rendicontazione</label>';
    }
    $html .= '<label class="bl-wide">Note<textarea name="note" rows="2" class="form-control"></textarea></label>'
        . '<div class="bl-wide bl-actions"><button class="btn" type="submit">Aggiungi spesa</button></div></form>'
        . '<details class="bl-details"><summary>Note sulle categorie spesa</summary><ul>';
    foreach (BeneficiLegge::CATEGORIE_SPESA as $codice => $c) {
        [$label, $richiede, $nota] = bl_categoria_spesa((string)$codice);
        if ($nota !== '') $html .= '<li><strong>' . bl_h($label) . '</strong>: ' . bl_h($nota) . '</li>';
    }
    $html .= '</ul></details>';
    return $html;
}

?>
<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Benefici di legge</title>
<link rel="stylesheet" href="assets/geem.css">
<style>
.bl-wrap{max-width:1280px;margin:0 auto;padding:20px;box-sizing:border-box}
.bl-wrap *{box-sizing:border-box}
.bl-avviso{background:#fffbeb;border:1px solid #f59e0b;border-radius:14px;padding:14px 16px;line-height:1.5;margin:14px 0}
.bl-msg{padding:12px 14px;border-radius:12px;margin:12px 0}.bl-msg.ok{background:#dcfce7}.bl-msg.err{background:#fee2e2}
.bl-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:16px 0}
.bl-tabs a{padding:11px 18px;border-radius:999px;background:#f5f5f7;color:inherit;text-decoration:none;font-weight:800;border:1px solid #d2d2d7}
.bl-tabs a.active{background:#1d1d1f;color:#fff}
.bl-card{background:#fff;border:1px solid #d2d2d7;border-radius:18px;padding:18px;margin:16px 0}
.bl-card h2,.bl-card h3{margin-top:0}
.bl-kpi-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin:14px 0}
.bl-kpi{background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:14px;min-width:0}
.bl-kpi strong{display:block;font-size:1.45rem;margin-top:4px;overflow-wrap:anywhere}
.bl-kpi small{display:block;color:#64748b;margin-top:4px;line-height:1.35}
.bl-kpi.warn{background:#fffbeb;border-color:#f59e0b}.bl-kpi.bad{background:#fef2f2;border-color:#fca5a5}
.bl-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:12px;margin:12px 0}
.bl-form label{display:flex;flex-direction:column;gap:6px;font-weight:650;min-width:0}
.bl-form .bl-wide{grid-column:1/-1}
.bl-check{flex-direction:row!important;align-items:center;gap:8px;min-height:44px}
.bl-check input{width:20px;height:20px;flex:0 0 auto}
.bl-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.bl-actions form{margin:0}
.bl-actions .btn{padding:8px 14px;font-size:.88rem}
.bl-inline{display:inline}
.bl-muted{color:#64748b;line-height:1.45}
.bl-badge{display:inline-block;padding:3px 10px;border-radius:999px;background:#f1f5f9;font-size:.8rem;font-weight:700;white-space:nowrap;margin:2px 2px 2px 0}
.bl-badge.ok{background:#dcfce7;color:#166534}
.bl-badge.attenzione{background:#fef3c7;color:#92400e}
.bl-badge.superato,.bl-badge.incompleta{background:#fee2e2;color:#991b1b}
.bl-badge.archiviata{background:#e5e7eb;color:#4b5563}
.bl-badge.info{background:#dbeafe;color:#1e40af}
.bl-table-wrap{overflow:visible}
.bl-table{width:100%;border-collapse:collapse}
.bl-table th,.bl-table td{padding:9px;border-bottom:1px solid #e5e5ea;text-align:left;vertical-align:top;overflow-wrap:anywhere}
.bl-details{margin:12px 0;border:1px solid #d2d2d7;border-radius:14px;padding:0 16px;background:#fff}
.bl-details summary{cursor:pointer;font-weight:800;padding:14px 0;min-height:44px}
.bl-details>div,.bl-details>form{padding-bottom:16px}
.bl-allegati{margin:14px 0;padding-top:12px;border-top:1px solid #e5e5ea}
.bl-allegato{margin:8px 0;overflow-wrap:anywhere}
.bl-upload{display:flex;flex-wrap:wrap;gap:10px;align-items:end;margin-top:12px}
.bl-upload label{flex:1 1 260px;font-weight:650}
.bl-filter{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;align-items:end;margin:12px 0}
.bl-filter label{display:flex;flex-direction:column;gap:6px;font-weight:650;min-width:0}
.bl-head{display:flex;flex-wrap:wrap;gap:12px;align-items:flex-start;justify-content:space-between}
.bl-head h1{margin:0 0 6px}
@media(max-width:768px){
.bl-wrap{padding:12px}
.bl-form,.bl-filter{grid-template-columns:1fr}
.bl-kpi-grid{grid-template-columns:repeat(2,minmax(0,1fr))}
.bl-tabs a{flex:1 1 30%;text-align:center}
.bl-table,.bl-table tbody,.bl-table tr,.bl-table td{display:block;width:100%}
.bl-table thead{display:none}
.bl-table tr{border:1px solid #d2d2d7;border-radius:14px;padding:10px;margin:0 0 12px;background:#fff}
.bl-table td{border-bottom:1px solid #f1f5f9;padding:7px 4px}
.bl-table td:last-child{border-bottom:0}
.bl-table td::before{content:attr(data-label);display:block;font-size:.75rem;font-weight:800;color:#64748b;text-transform:uppercase;letter-spacing:.03em;margin-bottom:2px}
.bl-actions .btn{flex:1 1 auto;justify-content:center;text-align:center}
}
</style></head><body>
<?php include __DIR__ . '/nav.php'; ?>
<main class="bl-wrap">
<div class="bl-head"><div>
<h1>Benefici di legge</h1>
<p class="bl-muted">Attivazioni, presenze, pratiche datore/autonomo/organizzazione, spese e attestati ex artt. 39/40 D.Lgs 1/2018.</p>
</div></div>

<div class="bl-avviso" role="note"><strong>Avviso.</strong> Il modulo registra attivazioni e prepara documenti: non dichiara che il beneficio spetti. Servono atto di attivazione dell'autorità competente e attestato nominativo.</div>

<?php if ($message): ?><div class="bl-msg ok"><?= bl_h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="bl-msg err"><?= bl_h($error) ?></div><?php endif; ?>

<?php if (!$blReadOnly): ?>
<nav class="bl-tabs" aria-label="Sezioni benefici di legge">
<a href="benefici_legge.php?vista=panoramica" class="<?= $vista === 'panoramica' && !$detailAttivazione && !$detailPratica ? 'active' : '' ?>">Panoramica</a>
<a href="benefici_legge.php?vista=attivazioni" class="<?= $vista === 'attivazioni' || $detailAttivazione ? 'active' : '' ?>">Attivazioni</a>
<a href="benefici_legge.php?vista=pratiche" class="<?= $vista === 'pratiche' || $detailPratica ? 'active' : '' ?>">Pratiche</a>
</nav>
<?php endif; ?>

<?php if ($detailPratica): ?>
<?php
$p = $detailPratica;
$returnUrl = 'benefici_legge.php?pratica=' . (int)$p['id'];
$attivazionePratica = bl_get_attivazione($pdo, (int)$p['attivazione_id']);
$spese = $p['tipo'] === 'organizzazione'
    ? bl_spese_pratica($pdo, (int)$p['id'], $blOperator, $blUserId) : [];
$totSpese = 0.0;
foreach ($spese as $s) $totSpese += (float)$s['importo'];
$archiviata = !empty($p['archived_at']) || $p['stato'] === 'archiviata';
$transizioni = bl_transizioni()[(string)$p['stato']] ?? [];
?>
<section class="bl-card">
<div class="bl-head"><div>
<h2>Pratica #<?= (int)$p['id'] ?> — <?= bl_h(bl_tipo_pratica_label((string)$p['tipo'])) ?></h2>
<p class="bl-muted">Attivazione: <a href="benefici_legge.php?attivazione=<?= (int)$p['attivazione_id'] ?>"><?= bl_h($p['attivazione_titolo']) ?></a></p>
</div><a class="btn btn-secondary" href="benefici_legge.php?vista=pratiche">Tutte le pratiche</a></div>

<p><?= bl_badge(bl_label(BeneficiLegge::STATI_PRATICA, $p['stato']), $archiviata ? 'archiviata' : 'info') ?>
<?php if (trim((string)($p['attivazione_protocollo'] ?? '')) === '' || empty($p['attivazione_data_comunicazione'])): ?>
<?= bl_badge('Incompleta: manca atto di attivazione', 'incompleta') ?><?php endif; ?>
<?php if (!empty($p['data_scadenza']) && $p['data_scadenza'] < date('Y-m-d')
    && !in_array($p['stato'], ['rimborsata', 'respinta', 'archiviata'], true)): ?>
<?= bl_badge('Scaduta', 'superato') ?><?php endif; ?></p>

<div class="bl-kpi-grid">
<div class="bl-kpi">Scadenza<strong><?= bl_data($p['data_scadenza']) ?></strong><small>Fine attività + 2 anni</small></div>
<?php if ($blManager): ?>
<div class="bl-kpi">Volontario<strong><?= bl_h(trim((string)$p['volontario_cognome'] . ' ' . (string)$p['volontario_nome']) ?: '—') ?></strong>
<?php if (!empty($p['datore_denominazione'])): ?><small>Datore: <?= bl_h($p['datore_denominazione']) ?><?= !empty($p['datore_pec']) ? ' · ' . bl_h($p['datore_pec']) : '' ?></small><?php endif; ?></div>
<div class="bl-kpi">Richiesto / Approvato<strong><?= $p['importo_richiesto'] !== null ? bl_money($p['importo_richiesto']) : '—' ?> / <?= $p['importo_approvato'] !== null ? bl_money($p['importo_approvato']) : '—' ?></strong></div>
<div class="bl-kpi">Rimborsato<strong><?= $p['importo_rimborsato'] !== null ? bl_money($p['importo_rimborsato']) : '—' ?></strong>
<?php if ($p['anticipazione_importo'] !== null): ?><small>Anticipazione <?= bl_money($p['anticipazione_importo']) ?> del <?= bl_data($p['anticipazione_data']) ?></small><?php endif; ?></div>
<div class="bl-kpi">Presentazione<strong><?= bl_data($p['data_presentazione']) ?></strong>
<small><?= !empty($p['protocollo_presentazione']) ? 'Prot. ' . bl_h($p['protocollo_presentazione']) : 'Protocollo non registrato' ?>
<?= !empty($p['modalita_rimborso']) ? ' · ' . bl_h($p['modalita_rimborso'] === 'credito_imposta' ? 'Credito d\'imposta' : 'Pagamento') : '' ?></small></div>
<?php endif; ?>
<?php if ($p['tipo'] === 'organizzazione'): ?>
<div class="bl-kpi">Spese registrate<strong><?= count($spese) ?></strong>
<?php if ($blManager): ?><small>Totale <?= bl_money($totSpese) ?></small><?php else: ?><small>Solo le tue spese, senza importi</small><?php endif; ?></div>
<?php endif; ?>
</div>
<?php if ($blManager && !empty($p['note'])): ?><p><strong>Note:</strong> <?= nl2br(bl_h($p['note'])) ?></p><?php endif; ?>
<?php if ($blOperator): ?><p class="bl-muted">Vista operatore: importi, dati datore, allegati ed export sono riservati ai responsabili.</p><?php endif; ?>

<?php if ($blManager): ?>
<div class="bl-actions">
<a class="btn" href="benefici_legge.php?fascicolo=<?= (int)$p['id'] ?>">Scarica fascicolo ZIP</a>
<?php if (!empty($p['volunteer_id'])): ?>
<a class="btn btn-secondary" href="benefici_legge.php?attestato=<?= (int)$p['volunteer_id'] ?>&amp;attivazione=<?= (int)$p['attivazione_id'] ?>&amp;download=0" target="_blank" rel="noopener">Anteprima PDF attestato</a>
<a class="btn btn-secondary" href="benefici_legge.php?attestato=<?= (int)$p['volunteer_id'] ?>&amp;attivazione=<?= (int)$p['attivazione_id'] ?>&amp;download=1">Scarica PDF attestato</a>
<?php endif; ?>
</div>

<?php if ($transizioni): ?>
<details class="bl-details"<?= $archiviata ? ' open' : '' ?>><summary><?= $archiviata ? 'Riapri pratica' : 'Cambia stato pratica' ?></summary><div>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-form"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="cambia_stato">
<input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
<label>Nuovo stato *<select name="nuovo_stato" class="form-control" required>
<?php foreach ($transizioni as $stato): ?>
<option value="<?= bl_h($stato) ?>"><?= bl_h(bl_label(BeneficiLegge::STATI_PRATICA, $stato)) ?></option>
<?php endforeach; ?>
</select></label>
<label>Motivo (obbligatorio per archiviazione, respinta, riapertura)<input name="motivo" maxlength="500" class="form-control"></label>
<div class="bl-actions"><button class="btn" type="submit">Aggiorna stato</button></div>
</form></div></details>
<?php endif; ?>

<?php if (!$archiviata): ?>
<details class="bl-details"><summary>Modifica pratica</summary><div>
<?= bl_pratica_form($pdo, $volontari, $p, null, $returnUrl) ?>
</div></details>
<details class="bl-details"><summary>Registra rimborso ricevuto</summary><div>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-form"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="registra_rimborso">
<input type="hidden" name="pratica_id" value="<?= (int)$p['id'] ?>">
<label>Importo ricevuto € *<input name="importo" inputmode="decimal" class="form-control" required></label>
<label>Data incasso<input type="date" name="data" class="form-control" value="<?= date('Y-m-d') ?>"></label>
<label>Fonte copertura<select name="fonte" class="form-control">
<?= bl_options(array_combine(Rendicontazione::FONTI_COPERTURA, Rendicontazione::FONTI_COPERTURA), 'Dipartimento Protezione Civile') ?>
</select></label>
<label>Controparte (vuoto = autorità attivazione)<input name="controparte" maxlength="255" class="form-control"></label>
<label>Riferimento documento<input name="documento_riferimento" maxlength="160" class="form-control"></label>
<div class="bl-actions"><button class="btn" type="submit">Registra entrata in Rendicontazione</button></div>
</form>
<p class="bl-muted">Crea un movimento di entrata «Contributi e rimborsi ricevuti» collegato alla pratica;
se il totale rimborsato raggiunge l'importo approvato/richiesto, la pratica passa a Rimborsata.</p>
</div></details>
<?php endif; ?>

<?= bl_allegati_html($pdo, 'pratica_id', (int)$p['id'], $returnUrl) ?>

<?php $storico = bl_storico_pratica($pdo, (int)$p['id']); ?>
<?php if ($storico): ?>
<h3>Storico stati</h3>
<div class="bl-table-wrap"><table class="bl-table"><thead><tr><th>Data</th><th>Transizione</th><th>Motivo</th></tr></thead><tbody>
<?php foreach ($storico as $st): ?>
<tr><td data-label="Data"><?= bl_data(substr((string)$st['created_at'], 0, 10)) ?></td>
<td data-label="Transizione"><?= bl_h($st['stato_da'] ? bl_label(BeneficiLegge::STATI_PRATICA, $st['stato_da']) : '—') ?>
→ <?= bl_h(bl_label(BeneficiLegge::STATI_PRATICA, $st['stato_a'])) ?></td>
<td data-label="Motivo"><?= bl_h($st['motivo'] ?? '') ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<?php endif; ?>
</section>

<?php if ($p['tipo'] === 'organizzazione'): ?>
<section class="bl-card">
<h3>Spese organizzazione</h3>
<?php if (!$archiviata): ?>
<details class="bl-details"><summary>Aggiungi spesa</summary><div>
<?= bl_spesa_form($p, $movimentiUscita, $blManager, $returnUrl) ?>
</div></details>
<?php endif; ?>
<?php if (!$spese): ?><p class="bl-muted">Nessuna spesa registrata<?= $blOperator ? ' da te' : '' ?>.</p>
<?php else: ?>
<div class="bl-table-wrap"><table class="bl-table"><thead><tr>
<th>Spesa</th><th>Data</th><?php if ($blManager): ?><th>Importo</th><th>Movimenti Rendicontazione</th><?php endif; ?><th>Autorizzazione</th><?php if ($blManager): ?><th>Azioni</th><?php endif; ?>
</tr></thead><tbody>
<?php foreach ($spese as $s): ?>
<?php [$catLabel, $catRichiede, $catNota] = bl_categoria_spesa((string)$s['categoria']); ?>
<tr>
<td data-label="Spesa"><strong><?= bl_h($s['descrizione']) ?></strong><br><small><?= bl_h($catLabel) ?>
<?= !empty($s['fornitore']) ? ' · ' . bl_h($s['fornitore']) : '' ?>
<?= !empty($s['documento_riferimento']) ? ' · Doc. ' . bl_h($s['documento_riferimento']) : '' ?></small>
<?php if ($blManager): ?><?= bl_allegati_html($pdo, 'spesa_id', (int)$s['id'], $returnUrl) ?><?php endif; ?></td>
<td data-label="Data"><?= bl_data($s['data_spesa']) ?></td>
<?php if ($blManager): ?>
<td data-label="Importo"><?= bl_money($s['importo']) ?>
<?php if ($s['importo_ammesso'] !== null): ?><br><small>Ammesso <?= bl_money($s['importo_ammesso']) ?></small><?php endif; ?></td>
<td data-label="Movimenti Rendicontazione">
Uscita: <?= !empty($s['movimento_id']) ? '#' . (int)$s['movimento_id'] : 'non collegata' ?><br>
Rimborso: <?= !empty($s['movimento_rimborso_id']) ? '#' . (int)$s['movimento_rimborso_id'] : 'non registrato' ?>
</td>
<?php endif; ?>
<td data-label="Autorizzazione">
<?php if ($catRichiede): ?>
<?= !empty($s['autorizzazione_preventiva']) ? bl_badge('Autorizzata', 'ok') : bl_badge('Autorizzazione mancante', 'superato') ?>
<?php if (!empty($s['autorizzazione_riferimento'])): ?><br><small><?= bl_h($s['autorizzazione_riferimento']) ?></small><?php endif; ?>
<?php else: ?><?= bl_badge('Non richiesta') ?><?php endif; ?>
</td>
<?php if ($blManager): ?>
<td data-label="Azioni">
<?php if (!$archiviata): ?>
<div class="bl-actions">
<?php if (empty($s['movimento_id'])): ?>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-inline"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="crea_movimento_spesa">
<input type="hidden" name="spesa_id" value="<?= (int)$s['id'] ?>">
<button class="btn btn-secondary" type="submit">Crea movimento uscita</button></form>
<?php endif; ?>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-inline"
onsubmit="return confirm('Archiviare questa spesa?')"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="archivia_spesa">
<input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
<button class="btn btn-secondary" type="submit">Archivia spesa</button></form>
</div>
<details class="bl-details"><summary>Collega movimento uscita esistente</summary><div>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-form"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="collega_movimento">
<input type="hidden" name="spesa_id" value="<?= (int)$s['id'] ?>">
<label>Movimento uscita<select name="movimento_id" class="form-control">
<option value="">— Nessuno (scollega) —</option>
<?php foreach ($movimentiUscita as $m): ?>
<option value="<?= (int)$m['id'] ?>"<?= (int)($s['movimento_id'] ?? 0) === (int)$m['id'] ? ' selected' : '' ?>>
<?= bl_data($m['data_movimento']) ?> · <?= bl_h(mb_substr((string)$m['descrizione'], 0, 60)) ?> · <?= bl_money($m['importo']) ?></option>
<?php endforeach; ?>
</select></label>
<div class="bl-actions"><button class="btn" type="submit">Salva collegamento</button></div>
</form></div></details>
<?php if (empty($s['movimento_rimborso_id'])): ?>
<details class="bl-details"><summary>Registra rimborso di questa spesa</summary><div>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-form"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="registra_rimborso">
<input type="hidden" name="pratica_id" value="<?= (int)$p['id'] ?>">
<input type="hidden" name="spesa_id" value="<?= (int)$s['id'] ?>">
<label>Importo ricevuto € *<input name="importo" inputmode="decimal" class="form-control" value="<?= number_format((float)$s['importo'], 2, ',', '') ?>" required></label>
<label>Data incasso<input type="date" name="data" class="form-control" value="<?= date('Y-m-d') ?>"></label>
<label>Fonte copertura<select name="fonte" class="form-control">
<?= bl_options(array_combine(Rendicontazione::FONTI_COPERTURA, Rendicontazione::FONTI_COPERTURA), 'Dipartimento Protezione Civile') ?>
</select></label>
<div class="bl-actions"><button class="btn" type="submit">Registra entrata rimborso</button></div>
</form></div></details>
<?php endif; ?>
<?php endif; ?>
</td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<?php endif; ?>
<?php elseif ($detailAttivazione): ?>
<?php
$a = $detailAttivazione;
$returnUrl = 'benefici_legge.php?attivazione=' . (int)$a['id'];
$limiti = BeneficiLegge::limitiPer($a);
$presenze = bl_presenze_attivazione($pdo, (int)$a['id']);
$annoContatori = !empty($a['data_inizio']) ? (int)substr((string)$a['data_inizio'], 0, 4) : (int)date('Y');
// Riepilogo per volontario con contatori annuali indicativi.
$perVolontario = [];
foreach ($presenze as $pr) {
    $vid = (int)$pr['volunteer_id'];
    if (!isset($perVolontario[$vid])) {
        $perVolontario[$vid] = ['nome' => trim((string)$pr['volontario_cognome'] . ' ' . (string)$pr['volontario_nome']),
            'giornate' => 0, 'contatori' => BeneficiLegge::contatoriVolontario($pdo, $vid, $annoContatori)];
    }
    $perVolontario[$vid]['giornate']++;
}
[$pScope, $pParams] = bl_scope('p');
$stPratiche = $pdo->prepare("SELECT p.id, p.tipo, p.stato, p.data_scadenza, p.importo_richiesto, p.importo_rimborsato
    FROM benefici_pratiche p WHERE p.attivazione_id = ? AND p.archived_at IS NULL AND $pScope
    ORDER BY p.id LIMIT 200");
$stPratiche->execute(array_merge([(int)$a['id']], $pParams));
$praticheCollegate = $stPratiche->fetchAll(PDO::FETCH_ASSOC);
if ($blOperator) {
    $praticheCollegate = array_values(array_filter($praticheCollegate,
        static fn($p) => $p['tipo'] === 'organizzazione'));
}
?>
<section class="bl-card">
<div class="bl-head"><div>
<h2><?= bl_h($a['titolo']) ?></h2>
<p class="bl-muted"><?= bl_h(bl_label(BeneficiLegge::TIPI_ATTIVITA, $a['tipo_attivita'])) ?> ·
<?= bl_h(bl_label(BeneficiLegge::AUTORITA, $a['autorita_tipo'])) ?><?= !empty($a['autorita_nome']) ? ' — ' . bl_h($a['autorita_nome']) : '' ?>
<?php if (!empty($a['evento_nome'])): ?> · Evento: <?= bl_h($a['evento_nome']) ?><?php endif; ?></p>
</div><a class="btn btn-secondary" href="benefici_legge.php?vista=attivazioni">Tutte le attivazioni</a></div>

<?php if (bl_attivazione_incompleta($a)): ?><p><?= bl_badge('Incompleta: manca atto di attivazione', 'incompleta') ?>
<span class="bl-muted">Protocollo o data comunicazione assenti: completa i dati dell'atto prima di presentare pratiche.</span></p><?php endif; ?>
<?php if (!empty($a['archived_at'])): ?><p><?= bl_badge('Archiviata', 'archiviata') ?> <?= bl_h($a['archive_reason'] ?? '') ?></p><?php endif; ?>

<div class="bl-kpi-grid">
<div class="bl-kpi">Protocollo atto<strong><?= bl_h($a['protocollo'] ?? '—') ?></strong><small>Comunicazione <?= bl_data($a['data_comunicazione']) ?></small></div>
<div class="bl-kpi">Periodo<strong><?= bl_data($a['data_inizio']) ?> → <?= bl_data($a['data_fine']) ?></strong></div>
<div class="bl-kpi">Limiti giornate<strong><?= (int)($limiti['continuativi'] ?? 0) ?> / <?= (int)($limiti['annuali'] ?? 0) ?></strong>
<small>Continuativi / annuali, gruppo <?= bl_h($limiti['gruppo'] ?? '') ?><?= !empty($a['emergenza_nazionale']) ? ', emergenza nazionale' : '' ?><?= !empty($a['estensione_autorizzata']) ? ', estensione autorizzata' : '' ?></small></div>
<div class="bl-kpi">Scadenza pratiche<strong><?= bl_data(BeneficiLegge::scadenzaPratica($a)) ?></strong><small>Fine attività + 2 anni</small></div>
<div class="bl-kpi">Giornate registrate<strong><?= count($presenze) ?></strong><small><?= count($perVolontario) ?> volontari</small></div>
</div>
<?php if (!empty($a['note'])): ?><p><strong>Note:</strong> <?= nl2br(bl_h($a['note'])) ?></p><?php endif; ?>
<?php if (!empty($a['estensione_riferimento'])): ?><p><strong>Riferimento estensione:</strong> <?= bl_h($a['estensione_riferimento']) ?></p><?php endif; ?>

<?php if ($blManager && empty($a['archived_at'])): ?>
<details class="bl-details"><summary>Modifica attivazione</summary><div>
<?= bl_attivazione_form($eventi, $a, 'modifica_attivazione', 'Salva modifiche attivazione', $returnUrl) ?>
</div></details>
<details class="bl-details"><summary>Archivia attivazione</summary><div>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-form"
onsubmit="return confirm('Archiviare questa attivazione? Presenze e pratiche restano conservate.')">
<?= geem_csrf_field() ?><input type="hidden" name="action" value="archivia_attivazione">
<input type="hidden" name="id" value="<?= (int)$a['id'] ?>">
<label class="bl-wide">Motivo archiviazione<input name="archive_reason" maxlength="255" class="form-control"></label>
<div class="bl-actions"><button class="btn btn-secondary" type="submit">Archivia attivazione</button></div>
</form></div></details>
<?= bl_allegati_html($pdo, 'attivazione_id', (int)$a['id'], $returnUrl) ?>
<?php endif; ?>
</section>

<section class="bl-card">
<h3>Presenze e giornate</h3>
<p class="bl-muted">Contatori annuali <?= $annoContatori ?> indicativi: sommano tutte le attivazioni del gruppo
(soccorso / formazione) e usano il limite più ampio tra quelle presenti. Non dichiarano la spettanza del beneficio.</p>
<?php if (empty($a['archived_at'])): ?>
<div class="bl-actions">
<?php if ($blManager && !empty($a['event_id'])): ?>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-inline"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="importa_presenze">
<input type="hidden" name="attivazione_id" value="<?= (int)$a['id'] ?>">
<button class="btn" type="submit">Importa presenze da evento (benefici di legge)</button></form>
<?php elseif ($blManager): ?><span class="bl-muted">Nessun evento collegato: import presenze non disponibile, inserisci le giornate manualmente.</span><?php endif; ?>
</div>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-form"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="aggiungi_presenza">
<input type="hidden" name="attivazione_id" value="<?= (int)$a['id'] ?>">
<label>Volontario *<select name="volunteer_id" class="form-control" required>
<?= bl_volontari_options($volontari, 0, '— Seleziona volontario —') ?></select></label>
<label>Data giornata *<input type="date" name="data" class="form-control" required></label>
<label>Note<input name="note" maxlength="255" class="form-control"></label>
<div class="bl-actions"><button class="btn" type="submit">Aggiungi giornata</button></div>
</form>
<?php endif; ?>

<?php if (!$presenze): ?><p class="bl-muted">Nessuna giornata registrata.</p>
<?php else: ?>
<h4>Riepilogo per volontario</h4>
<div class="bl-table-wrap"><table class="bl-table"><thead><tr>
<th>Volontario</th><th>Giornate attivazione</th><th>Contatori anno <?= $annoContatori ?></th><?php if ($blManager): ?><th>Attestato</th><?php endif; ?>
</tr></thead><tbody>
<?php foreach ($perVolontario as $vid => $info): ?>
<tr>
<td data-label="Volontario"><strong><?= bl_h($info['nome']) ?></strong></td>
<td data-label="Giornate attivazione"><?= (int)$info['giornate'] ?></td>
<td data-label="Contatori anno">
<?php foreach (['soccorso' => 'Soccorso', 'formazione' => 'Formazione'] as $gruppo => $labelGruppo): ?>
<?php $c = $info['contatori'][$gruppo] ?? null; if (!$c) continue; ?>
<div><?= bl_h($labelGruppo) ?>: <?= (int)($c['giornate'] ?? 0) ?>/<?= (int)($c['limite_annuale'] ?? 0) ?> anno,
max <?= (int)($c['max_continuativi'] ?? 0) ?>/<?= (int)($c['limite_continuativi'] ?? 0) ?> continuativi
<?= bl_badge(ucfirst((string)($c['livello'] ?? 'ok')), (string)($c['livello'] ?? 'ok')) ?></div>
<?php endforeach; ?>
</td>
<?php if ($blManager): ?>
<td data-label="Attestato">
<?php
$volRow = bl_get_volontario($pdo, (int)$vid);
$erroriAtt = $volRow ? BeneficiLegge::completezzaAttestato($pdo, $a, $volRow) : ['Volontario non trovato'];
?>
<?php if ($erroriAtt): ?>
<?= bl_badge('Attestato incompleto', 'incompleta') ?>
<small><?= bl_h(implode('; ', array_map(static fn($e) => is_array($e) ? implode(' ', $e) : (string)$e, (array)$erroriAtt))) ?></small>
<?php else: ?>
<?php $avvisiAtt = BeneficiLegge::avvisiAttestato($volRow); ?>
<?php if ($avvisiAtt): ?><small><?= bl_h(implode('; ', $avvisiAtt)) ?></small><?php endif; ?>
<div class="bl-actions">
<a class="btn btn-secondary" href="benefici_legge.php?attestato=<?= (int)$vid ?>&amp;attivazione=<?= (int)$a['id'] ?>&amp;download=0" target="_blank" rel="noopener">Anteprima PDF</a>
<a class="btn" href="benefici_legge.php?attestato=<?= (int)$vid ?>&amp;attivazione=<?= (int)$a['id'] ?>&amp;download=1">Scarica PDF</a>
</div>
<?php endif; ?>
</td>
<?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody></table></div>

<h4>Elenco giornate</h4>
<div class="bl-table-wrap"><table class="bl-table"><thead><tr>
<th>Data</th><th>Volontario</th><th>Fonte</th><th>Note</th><th></th>
</tr></thead><tbody>
<?php foreach ($presenze as $pr): ?>
<tr>
<td data-label="Data"><?= bl_data($pr['data']) ?></td>
<td data-label="Volontario"><?= bl_h(trim((string)$pr['volontario_cognome'] . ' ' . (string)$pr['volontario_nome'])) ?></td>
<td data-label="Fonte"><?= bl_badge($pr['fonte'] === 'evento' ? 'Da evento' : 'Manuale', 'info') ?></td>
<td data-label="Note"><?= bl_h($pr['note'] ?? '') ?></td>
<td data-label="Azioni">
<?php if (empty($a['archived_at']) && ($blManager || (int)$pr['created_by'] === $blUserId)): ?>
<form method="POST" action="<?= bl_h($returnUrl) ?>" class="bl-inline"
onsubmit="return confirm('Annullare questa giornata?')"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="annulla_presenza">
<input type="hidden" name="id" value="<?= (int)$pr['id'] ?>">
<button class="btn btn-secondary" type="submit">Annulla giornata</button></form>
<?php endif; ?>
</td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>

<section class="bl-card">
<h3>Pratiche collegate</h3>
<?php if (!$praticheCollegate): ?><p class="bl-muted">Nessuna pratica collegata.</p>
<?php else: ?>
<div class="bl-table-wrap"><table class="bl-table"><thead><tr>
<th>Pratica</th><th>Stato</th><th>Scadenza</th><?php if ($blManager): ?><th>Importi</th><?php endif; ?><th></th>
</tr></thead><tbody>
<?php foreach ($praticheCollegate as $p): ?>
<tr>
<td data-label="Pratica">#<?= (int)$p['id'] ?> <?= bl_h(bl_tipo_pratica_label((string)$p['tipo'])) ?></td>
<td data-label="Stato"><?= bl_badge(bl_label(BeneficiLegge::STATI_PRATICA, $p['stato'])) ?></td>
<td data-label="Scadenza"><?= bl_data($p['data_scadenza']) ?></td>
<?php if ($blManager): ?><td data-label="Importi">Richiesto <?= $p['importo_richiesto'] !== null ? bl_money($p['importo_richiesto']) : '—' ?> ·
Rimborsato <?= $p['importo_rimborsato'] !== null ? bl_money($p['importo_rimborsato']) : '—' ?></td><?php endif; ?>
<td data-label="Azioni"><div class="bl-actions"><a class="btn btn-secondary" href="benefici_legge.php?pratica=<?= (int)$p['id'] ?>">Apri pratica</a></div></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<?php if ($blManager && empty($a['archived_at'])): ?>
<details class="bl-details"><summary>Nuova pratica per questa attivazione</summary><div>
<?= bl_pratica_form($pdo, $volontari, null, (int)$a['id'], $returnUrl) ?>
</div></details>
<?php endif; ?>
</section>
<?php elseif ($vista === 'attivazioni' && !$blReadOnly): ?>
<section class="bl-card">
<div class="bl-head"><h2>Attivazioni</h2>
<?php if ($blManager): ?><a class="btn" href="benefici_legge.php?vista=attivazioni&amp;nuova=1">Nuova attivazione</a><?php endif; ?>
</div>
<?php if ($blManager && !empty($_GET['nuova'])): ?>
<details class="bl-details" open><summary>Nuova attivazione</summary><div>
<?= bl_attivazione_form($eventi, null, 'crea_attivazione', 'Crea attivazione', 'benefici_legge.php?vista=attivazioni') ?>
</div></details>
<?php endif; ?>
<?php
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 120);
$mostraArchiviate = $blManager && !empty($_GET['archiviate']);
[$aScope, $aParams] = bl_scope('a');
[$evScope, $evParams] = bl_tenant_sql('e');
$where = [$aScope, $mostraArchiviate ? 'a.archived_at IS NOT NULL' : 'a.archived_at IS NULL'];
$params = array_merge($evParams, $aParams);
if ($q !== '') {
    $where[] = '(a.titolo LIKE ? OR a.protocollo LIKE ? OR a.autorita_nome LIKE ? OR e.nome LIKE ?)';
    $like = bl_like($q);
    array_push($params, $like, $like, $like, $like);
}
$stList = $pdo->prepare("SELECT a.*, e.nome AS evento_nome,
        (SELECT COUNT(*) FROM benefici_presenze pr WHERE pr.attivazione_id = a.id AND pr.archived_at IS NULL) AS presenze_count,
        (SELECT COUNT(*) FROM benefici_pratiche p WHERE p.attivazione_id = a.id AND p.archived_at IS NULL) AS pratiche_count
    FROM benefici_attivazioni a
    LEFT JOIN events e ON e.id = a.event_id AND $evScope
    WHERE " . implode(' AND ', $where) . '
    ORDER BY a.data_inizio DESC, a.id DESC LIMIT 201');
$stList->execute($params);
$attivazioni = $stList->fetchAll(PDO::FETCH_ASSOC);
$oltreLimite = count($attivazioni) > 200;
if ($oltreLimite) $attivazioni = array_slice($attivazioni, 0, 200);
?>
<form method="GET" class="bl-filter">
<input type="hidden" name="vista" value="attivazioni">
<label>Cerca<input name="q" class="form-control" value="<?= bl_h($q) ?>" placeholder="Titolo, protocollo, autorità, evento"></label>
<?php if ($blManager): ?><label class="bl-check"><input type="checkbox" name="archiviate" value="1"<?= $mostraArchiviate ? ' checked' : '' ?>> Mostra archiviate</label><?php endif; ?>
<div class="bl-actions"><button class="btn" type="submit">Filtra</button><a class="btn btn-secondary" href="benefici_legge.php?vista=attivazioni">Azzera</a></div>
</form>
<?php if ($oltreLimite): ?><p class="bl-msg err">Elenco limitato alle prime 200 attivazioni: restringi la ricerca per vedere le altre.</p><?php endif; ?>
<?php if (!$attivazioni): ?><p class="bl-muted">Nessuna attivazione trovata.</p>
<?php else: ?>
<div class="bl-table-wrap"><table class="bl-table"><thead><tr>
<th>Attivazione</th><th>Tipo / Autorità</th><th>Periodo</th><th>Atto</th><th>Presenze / Pratiche</th><th></th>
</tr></thead><tbody>
<?php foreach ($attivazioni as $a): ?>
<tr>
<td data-label="Attivazione"><strong><?= bl_h($a['titolo']) ?></strong>
<?php if (!empty($a['evento_nome'])): ?><br><small>Evento: <?= bl_h($a['evento_nome']) ?></small><?php endif; ?>
<?php if (!empty($a['archived_at'])): ?><?= bl_badge('Archiviata', 'archiviata') ?><?php endif; ?>
<?php if (!empty($a['emergenza_nazionale'])): ?><?= bl_badge('Emergenza nazionale', 'info') ?><?php endif; ?>
<?php if (!empty($a['estensione_autorizzata'])): ?><?= bl_badge('Estensione autorizzata', 'info') ?><?php endif; ?></td>
<td data-label="Tipo / Autorità"><?= bl_h(bl_label(BeneficiLegge::TIPI_ATTIVITA, $a['tipo_attivita'])) ?><br>
<small><?= bl_h(bl_label(BeneficiLegge::AUTORITA, $a['autorita_tipo'])) ?><?= !empty($a['autorita_nome']) ? ' — ' . bl_h($a['autorita_nome']) : '' ?></small></td>
<td data-label="Periodo"><?= bl_data($a['data_inizio']) ?> → <?= bl_data($a['data_fine']) ?></td>
<td data-label="Atto"><?php if (bl_attivazione_incompleta($a)): ?><?= bl_badge('Incompleta: manca atto di attivazione', 'incompleta') ?>
<?php else: ?>Prot. <?= bl_h($a['protocollo']) ?><br><small><?= bl_data($a['data_comunicazione']) ?></small><?php endif; ?></td>
<td data-label="Presenze / Pratiche"><?= (int)$a['presenze_count'] ?> giornate<br><?= (int)$a['pratiche_count'] ?> pratiche</td>
<td data-label="Azioni"><div class="bl-actions"><a class="btn btn-secondary" href="benefici_legge.php?attivazione=<?= (int)$a['id'] ?>">Apri</a></div></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<?php elseif ($vista === 'pratiche' && !$blReadOnly): ?>
<section class="bl-card">
<div class="bl-head"><h2><?= $blOperator ? 'Pratiche organizzazione' : 'Pratiche' ?></h2>
<?php if ($blManager): ?><div class="bl-actions">
<a class="btn" href="benefici_legge.php?vista=pratiche&amp;nuova_pratica=1">Nuova pratica</a>
<a class="btn btn-secondary" href="benefici_legge.php?export=csv_pratiche">CSV pratiche</a>
<a class="btn btn-secondary" href="benefici_legge.php?export=csv_spese">CSV spese</a>
</div><?php endif; ?>
</div>
<?php if ($blOperator): ?><p class="bl-muted">Vedi solo le pratiche organizzazione, senza importi e senza dati datore: puoi aprirle per inserire spese.</p><?php endif; ?>
<?php if ($blManager && !empty($_GET['nuova_pratica'])): ?>
<details class="bl-details" open><summary>Nuova pratica</summary><div>
<?= bl_pratica_form($pdo, $volontari, null, null, 'benefici_legge.php?vista=pratiche') ?>
</div></details>
<?php endif; ?>
<?php
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 120);
$fStato = (string)($_GET['stato'] ?? '');
$fTipo = (string)($_GET['tipo'] ?? '');
[$pScope, $pParams] = bl_scope('p');
[$aScope, $aParams] = bl_scope('a');
[$vScope, $vParams] = bl_tenant_sql('v');
$where = [$pScope];
$params = array_merge($aParams, $vParams, $pParams);
if ($blOperator) $where[] = "p.tipo = 'organizzazione' AND p.archived_at IS NULL";
if (isset(BeneficiLegge::STATI_PRATICA[$fStato])) { $where[] = 'p.stato = ?'; $params[] = $fStato; }
elseif ($blManager) $where[] = 'p.archived_at IS NULL';
if ($blManager && in_array($fTipo, ['datore', 'autonomo', 'organizzazione'], true)) { $where[] = 'p.tipo = ?'; $params[] = $fTipo; }
if ($q !== '') {
    if ($blManager) {
        $where[] = '(a.titolo LIKE ? OR v.cognome LIKE ? OR v.nome LIKE ? OR p.datore_denominazione LIKE ? OR p.protocollo_presentazione LIKE ?)';
        $like = bl_like($q);
        array_push($params, $like, $like, $like, $like, $like);
    } else {
        $where[] = 'a.titolo LIKE ?';
        $params[] = bl_like($q);
    }
}
$stList = $pdo->prepare("SELECT p.*, a.titolo AS attivazione_titolo, a.protocollo AS attivazione_protocollo,
        a.data_comunicazione AS attivazione_data_comunicazione,
        v.nome AS volontario_nome, v.cognome AS volontario_cognome
    FROM benefici_pratiche p
    JOIN benefici_attivazioni a ON a.id = p.attivazione_id AND $aScope
    LEFT JOIN volunteers v ON v.id = p.volunteer_id AND $vScope
    WHERE " . implode(' AND ', $where) . '
    ORDER BY p.data_scadenza, p.id LIMIT 201');
$stList->execute($params);
$pratiche = $stList->fetchAll(PDO::FETCH_ASSOC);
$oltreLimite = count($pratiche) > 200;
if ($oltreLimite) $pratiche = array_slice($pratiche, 0, 200);
?>
<form method="GET" class="bl-filter">
<input type="hidden" name="vista" value="pratiche">
<label>Cerca<input name="q" class="form-control" value="<?= bl_h($q) ?>"></label>
<label>Stato<select name="stato" class="form-control"><?= bl_options(BeneficiLegge::STATI_PRATICA, $fStato, 'Tutti gli stati') ?></select></label>
<?php if ($blManager): ?><label>Tipo<select name="tipo" class="form-control"><?= bl_options(BeneficiLegge::TIPI_PRATICA, $fTipo, 'Tutti i tipi') ?></select></label><?php endif; ?>
<div class="bl-actions"><button class="btn" type="submit">Filtra</button><a class="btn btn-secondary" href="benefici_legge.php?vista=pratiche">Azzera</a></div>
</form>
<?php if ($oltreLimite): ?><p class="bl-msg err">Elenco limitato alle prime 200 pratiche: restringi i filtri per vedere le altre.</p><?php endif; ?>
<?php if (!$pratiche): ?><p class="bl-muted">Nessuna pratica trovata.</p>
<?php else: ?>
<div class="bl-table-wrap"><table class="bl-table"><thead><tr>
<th>Pratica</th><th>Attivazione</th><?php if ($blManager): ?><th>Volontario / Datore</th><th>Importi</th><?php endif; ?><th>Stato</th><th>Scadenza</th><th></th>
</tr></thead><tbody>
<?php foreach ($pratiche as $p): ?>
<tr>
<td data-label="Pratica"><strong>#<?= (int)$p['id'] ?> <?= bl_h(bl_tipo_pratica_label((string)$p['tipo'])) ?></strong>
<?php if (!empty($p['archived_at'])): ?><?= bl_badge('Archiviata', 'archiviata') ?><?php endif; ?></td>
<td data-label="Attivazione"><?= bl_h($p['attivazione_titolo']) ?>
<?php if (trim((string)($p['attivazione_protocollo'] ?? '')) === '' || empty($p['attivazione_data_comunicazione'])): ?><br><?= bl_badge('Incompleta: manca atto di attivazione', 'incompleta') ?><?php endif; ?></td>
<?php if ($blManager): ?>
<td data-label="Volontario / Datore"><?= bl_h(trim((string)$p['volontario_cognome'] . ' ' . (string)$p['volontario_nome']) ?: '—') ?>
<?php if (!empty($p['datore_denominazione'])): ?><br><small><?= bl_h($p['datore_denominazione']) ?></small><?php endif; ?></td>
<td data-label="Importi">Richiesto <?= $p['importo_richiesto'] !== null ? bl_money($p['importo_richiesto']) : '—' ?><br>
<small>Rimborsato <?= $p['importo_rimborsato'] !== null ? bl_money($p['importo_rimborsato']) : '—' ?></small></td>
<?php endif; ?>
<td data-label="Stato"><?= bl_badge(bl_label(BeneficiLegge::STATI_PRATICA, $p['stato'])) ?></td>
<td data-label="Scadenza"><?= bl_data($p['data_scadenza']) ?>
<?php if (!empty($p['data_scadenza']) && $p['data_scadenza'] < date('Y-m-d') && !in_array($p['stato'], ['rimborsata', 'respinta', 'archiviata'], true)): ?><?= bl_badge('Scaduta', 'superato') ?><?php endif; ?></td>
<td data-label="Azioni"><div class="bl-actions"><a class="btn btn-secondary" href="benefici_legge.php?pratica=<?= (int)$p['id'] ?>">Apri</a></div></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</section>
<?php else: ?>
<section class="bl-card">
<h2>Panoramica <?= (int)date('Y') ?></h2>
<?php if ($blReadOnly): ?><p class="bl-muted">Vista aggregata in sola lettura: conteggi e scadenze, senza nomi e senza importi.</p><?php endif; ?>
<div class="bl-kpi-grid">
<div class="bl-kpi">Volontari con giornate<strong><?= (int)($kpi['volontari'] ?? 0) ?></strong><small>Anno corrente</small></div>
<div class="bl-kpi">Giornate registrate<strong><?= (int)($kpi['giornate'] ?? 0) ?></strong><small>Anno corrente</small></div>
<div class="bl-kpi">Pratiche aperte<strong><?= (int)($kpi['pratiche_aperte'] ?? 0) ?></strong><small>Escluse rimborsate, respinte, archiviate</small></div>
<?php if ($blManager): ?>
<div class="bl-kpi">Importo richiesto<strong><?= bl_money($kpi['importo_richiesto'] ?? 0) ?></strong><small>Pratiche non archiviate</small></div>
<div class="bl-kpi">Importo rimborsato<strong><?= bl_money($kpi['importo_rimborsato'] ?? 0) ?></strong><small>Totale registrato</small></div>
<?php endif; ?>
<div class="bl-kpi <?= (int)($kpi['scadute'] ?? 0) > 0 ? 'bad' : '' ?>">Pratiche scadute<strong><?= (int)($kpi['scadute'] ?? 0) ?></strong><small>Scadenza superata e ancora aperte</small></div>
<div class="bl-kpi <?= (int)($kpi['scadenze_7'] ?? 0) > 0 ? 'warn' : '' ?>">Scadenze entro 7 giorni<strong><?= (int)($kpi['scadenze_7'] ?? 0) ?></strong></div>
<div class="bl-kpi">Scadenze entro 30 giorni<strong><?= (int)($kpi['scadenze_30'] ?? 0) ?></strong></div>
<div class="bl-kpi">Scadenze entro 90 giorni<strong><?= (int)($kpi['scadenze_90'] ?? 0) ?></strong></div>
</div>

<?php if ($blManager): ?>
<?php
[$pScope, $pParams] = bl_scope('p');
[$aScope, $aParams] = bl_scope('a');
[$vScope, $vParams] = bl_tenant_sql('v');
$stScad = $pdo->prepare("SELECT p.id, p.tipo, p.stato, p.data_scadenza, p.importo_richiesto,
        a.titolo AS attivazione_titolo, a.protocollo AS attivazione_protocollo,
        a.data_comunicazione AS attivazione_data_comunicazione,
        v.nome AS volontario_nome, v.cognome AS volontario_cognome
    FROM benefici_pratiche p
    JOIN benefici_attivazioni a ON a.id = p.attivazione_id AND $aScope
    LEFT JOIN volunteers v ON v.id = p.volunteer_id AND $vScope
    WHERE p.archived_at IS NULL AND p.stato NOT IN ('rimborsata','respinta','archiviata')
      AND p.data_scadenza IS NOT NULL AND p.data_scadenza <= DATE_ADD(CURDATE(), INTERVAL 90 DAY)
      AND $pScope
    ORDER BY p.data_scadenza, p.id LIMIT 50");
$stScad->execute(array_merge($aParams, $vParams, $pParams));
$scadenze = $stScad->fetchAll(PDO::FETCH_ASSOC);
$stInc = $pdo->prepare("SELECT COUNT(*) FROM benefici_pratiche p
    JOIN benefici_attivazioni a ON a.id = p.attivazione_id AND $aScope
    WHERE p.archived_at IS NULL AND (a.protocollo IS NULL OR a.protocollo = '' OR a.data_comunicazione IS NULL)
      AND $pScope");
$stInc->execute(array_merge($aParams, $pParams));
$incomplete = (int)$stInc->fetchColumn();
?>
<h3>Prossime scadenze (90 giorni)</h3>
<?php if ($incomplete > 0): ?><p><?= bl_badge('Incompleta: manca atto di attivazione', 'incompleta') ?> <?= $incomplete ?> pratiche collegate ad attivazioni senza protocollo o data comunicazione.</p><?php endif; ?>
<?php if (!$scadenze): ?><p class="bl-muted">Nessuna pratica aperta in scadenza nei prossimi 90 giorni.</p>
<?php else: ?>
<div class="bl-table-wrap"><table class="bl-table"><thead><tr>
<th>Scadenza</th><th>Pratica</th><th>Attivazione</th><th>Volontario</th><th>Stato</th><th>Richiesto</th><th></th>
</tr></thead><tbody>
<?php foreach ($scadenze as $s): ?>
<tr>
<td data-label="Scadenza"><strong><?= bl_data($s['data_scadenza']) ?></strong>
<?php if ($s['data_scadenza'] < date('Y-m-d')): ?><?= bl_badge('Scaduta', 'superato') ?><?php endif; ?></td>
<td data-label="Pratica">#<?= (int)$s['id'] ?> <?= bl_h(bl_tipo_pratica_label((string)$s['tipo'])) ?></td>
<td data-label="Attivazione"><?= bl_h($s['attivazione_titolo']) ?>
<?php if (trim((string)($s['attivazione_protocollo'] ?? '')) === '' || empty($s['attivazione_data_comunicazione'])): ?><?= bl_badge('Incompleta: manca atto di attivazione', 'incompleta') ?><?php endif; ?></td>
<td data-label="Volontario"><?= bl_h(trim((string)$s['volontario_cognome'] . ' ' . (string)$s['volontario_nome']) ?: '—') ?></td>
<td data-label="Stato"><?= bl_badge(bl_label(BeneficiLegge::STATI_PRATICA, $s['stato'])) ?></td>
<td data-label="Richiesto"><?= $s['importo_richiesto'] !== null ? bl_money($s['importo_richiesto']) : '—' ?></td>
<td data-label="Azioni"><div class="bl-actions"><a class="btn btn-secondary" href="benefici_legge.php?pratica=<?= (int)$s['id'] ?>">Apri pratica</a></div></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>

<div class="bl-actions" style="margin-top:16px">
<a class="btn btn-secondary" href="benefici_legge.php?export=csv_pratiche">Esporta CSV pratiche</a>
<a class="btn btn-secondary" href="benefici_legge.php?export=csv_spese">Esporta CSV spese</a>
<a class="btn" href="benefici_legge.php?vista=attivazioni&amp;nuova=1">Nuova attivazione</a>
<a class="btn" href="benefici_legge.php?vista=pratiche&amp;nuova_pratica=1">Nuova pratica</a>
</div>

<h3 style="margin-top:24px">Tetto giornaliero lavoratori autonomi</h3>
<p>Valore vigente oggi: <strong><?= bl_money(BeneficiLegge::tettoAutonomo($pdo, null)) ?></strong> al giorno.
Il parametro è datato: le pratiche usano il valore vigente alla data dell'attività.</p>
<?php
[$parScope, $parParams] = bl_scope('par');
$stPar = $pdo->prepare("SELECT par.* FROM benefici_parametri par
    WHERE par.chiave = 'tetto_autonomo_giornaliero' AND $parScope
    ORDER BY par.data_validita DESC, par.id DESC LIMIT 20");
$stPar->execute($parParams);
$parametri = $stPar->fetchAll(PDO::FETCH_ASSOC);
?>
<?php if ($parametri): ?>
<div class="bl-table-wrap"><table class="bl-table"><thead><tr><th>Dal</th><th>Valore</th><th>Riferimento</th></tr></thead><tbody>
<?php foreach ($parametri as $par): ?>
<tr><td data-label="Dal"><?= bl_data($par['data_validita']) ?></td>
<td data-label="Valore"><?= bl_money($par['valore']) ?></td>
<td data-label="Riferimento"><?= bl_h($par['riferimento'] ?? '—') ?></td></tr>
<?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
<?php if ($blAdmin): ?>
<form method="POST" action="benefici_legge.php?vista=panoramica" class="bl-form"><?= geem_csrf_field() ?>
<input type="hidden" name="action" value="aggiungi_parametro">
<label>Nuovo tetto €/giorno *<input name="valore" inputmode="decimal" class="form-control" required></label>
<label>Data validità *<input type="date" name="data_validita" class="form-control" required></label>
<label>Riferimento normativo<input name="riferimento" maxlength="255" class="form-control"></label>
<div class="bl-actions"><button class="btn" type="submit">Registra parametro</button></div>
</form>
<p class="bl-muted">Solo Amministratore. Il nuovo valore non modifica i parametri storici.</p>
<?php endif; ?>
<?php elseif ($blOperator): ?>
<p class="bl-muted">Con il tuo profilo puoi registrare giornate nelle attivazioni e inserire spese sulle pratiche organizzazione. Importi, dati datore, allegati ed export sono riservati ai responsabili.</p>
<div class="bl-actions">
<a class="btn" href="benefici_legge.php?vista=attivazioni">Vai alle attivazioni</a>
<a class="btn btn-secondary" href="benefici_legge.php?vista=pratiche">Pratiche organizzazione</a>
</div>
<?php endif; ?>
</section>
<?php endif; ?>
</main></body></html>
