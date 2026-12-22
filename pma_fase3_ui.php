<?php
/**
 * PMA Fase 3 - UI operativa: evacuazioni, handover SBAR/radio, logistica,
 * comunicazioni, cartaceo offline e trascrizioni.
 *
 * Includibile da pma.php in due punti (vedi README.md):
 *   $pma3Mode='dashboard' dopo pma_fase1_ui.php  (comando evento)
 *   $pma3Mode='patient'   nella scheda paziente, dopo pma_fase2_ui.php
 * Default $pma3Mode='full': entrambe le sezioni in un unico include.
 * CSS/JS vengono stampati una sola volta anche con doppio include.
 *
 * Variabili dal chiamante (contratto in README.md):
 *   $pdo, $eventId, $csrfToken, $pma3RequestId (callable generatore id
 *   richiesta; fallback PmaFase0::requestId/UUID), $selectedPaziente
 *   (nullable), $eventVolunteers, $canClinicalRead, $isManager,
 *   $pma3 (PmaFase3::dashboard), $pma3Patient (PmaFase3::patientBundle).
 * Opzionali: $canModify (default: $canClinicalRead), $canExport,
 *   $pma3Urls (link PDF cartaceo/comando).
 * Bundle/dashboard con chiavi parziali o alias: lettura difensiva.
 *
 * Regole:
 * - Viewer (!$canClinicalRead): solo aggregati e codici paziente/modulo,
 *   nessun nominativo, nessun form di scrittura, nessun testo libero.
 * - Nessun invio esterno: SBAR/radio sono testo da copiare/leggere;
 *   la conferma e' il readback registrato con pma3_handover_confirm.
 * - Nessuna cache di dati sensibili: niente localStorage/sessionStorage,
 *   niente service worker; la copia usa solo la clipboard su richiesta.
 * - QR: in UI solo codice modulo grande e payload testuale; il QR vero
 *   e' disegnato nel PDF cartaceo (TCPDF), nessun JS esterno/CDN.
 */

$pma3Mode = isset($pma3Mode) && in_array($pma3Mode, ['dashboard', 'patient', 'full'], true) ? $pma3Mode : 'full';
$pma3 = (isset($pma3) && is_array($pma3)) ? $pma3 : [];
$pma3Patient = (isset($pma3Patient) && is_array($pma3Patient)) ? $pma3Patient : [];
$csrfToken = $csrfToken ?? '';
$eventVolunteers = (isset($eventVolunteers) && is_array($eventVolunteers)) ? $eventVolunteers : [];
$canClinicalRead = !empty($canClinicalRead);
$isManager = !empty($isManager);
$p3Write = $canClinicalRead && (isset($canModify) ? !empty($canModify) : true);
$p3Pid = (!empty($selectedPaziente) && is_array($selectedPaziente)) ? (int)($selectedPaziente['id'] ?? 0) : 0;
$p3Urls = array_merge([
    'emergenza' => 'pma_report_pdf.php?type=cartaceo_emergenza',
    'moduli'    => 'pma_report_pdf.php?type=moduli_numerati',
    'comando'   => 'pma_report_pdf.php?type=comando',
], (isset($pma3Urls) && is_array($pma3Urls)) ? $pma3Urls : []);

/* ---------- helper locali (chiusure: nessuna collisione con pma.php) ---------- */
$p3h = static function ($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); };
$p3pick = static function (array $src, array $keys, $default = null) {
    foreach ($keys as $k) { if (isset($src[$k]) && $src[$k] !== '' && $src[$k] !== null) return $src[$k]; }
    return $default;
};
$p3rows = static function (array $src, array $keys) {
    foreach ($keys as $k) {
        if (!empty($src[$k]) && is_array($src[$k])) {
            $v = $src[$k];
            $isList = array_keys($v) === range(0, count($v) - 1);
            return $isList ? $v : [$v];
        }
    }
    return [];
};
$p3when = static function ($v) {
    if (!$v) return '-';
    $t = strtotime((string)$v);
    return $t ? date('d/m H:i', $t) : (string)$v;
};
$p3uuid = static function () use (&$pma3RequestId) {
    if (isset($pma3RequestId) && is_callable($pma3RequestId)) return (string)$pma3RequestId();
    if (class_exists('PmaFase0') && method_exists('PmaFase0', 'requestId')) return PmaFase0::requestId();
    $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
};
$p3hidden = static function ($action, array $extra = []) use ($csrfToken, $p3h, $p3uuid) {
    echo '<input type="hidden" name="csrf_token" value="' . $p3h($csrfToken) . '">'
       . '<input type="hidden" name="client_request_id" value="' . $p3h($p3uuid()) . '">'
       . '<input type="hidden" name="action" value="' . $p3h($action) . '">';
    foreach ($extra as $k => $v) {
        echo '<input type="hidden" name="' . $p3h($k) . '" value="' . $p3h($v) . '">';
    }
};
$p3opts = static function (array $opts, $selected = null) use ($p3h) {
    foreach ($opts as $val => $label) {
        echo '<option value="' . $p3h($val) . '"' . ((string)$selected === (string)$val ? ' selected' : '') . '>' . $p3h($label) . '</option>';
    }
};
$p3people = static function ($selected = null, $emptyLabel = '-- Nessuno --') use ($eventVolunteers, $p3h) {
    echo '<option value="">' . $p3h($emptyLabel) . '</option>';
    foreach ($eventVolunteers as $v) {
        if (!is_array($v) || !isset($v['id'])) continue;
        $label = trim(($v['cognome'] ?? '') . ' ' . ($v['nome'] ?? ''));
        if ($label === '') $label = (string)($v['nome_completo'] ?? ('ID ' . $v['id']));
        $spec = trim((string)($v['specializzazione'] ?? $v['qualifica'] ?? $v['ruolo'] ?? ''));
        echo '<option value="' . (int)$v['id'] . '"' . ((int)$selected === (int)$v['id'] ? ' selected' : '') . '>'
           . $p3h($label . ($spec !== '' ? ' (' . $spec . ')' : '')) . '</option>';
    }
};
$p3dl = static function ($url) { return $url . (strpos($url, '?') === false ? '?' : '&') . 'download=1'; };

/* ---------- dati dashboard (alias tollerati, forma canonica in README) ---------- */
$p3Evacs = $p3rows($pma3, ['evacuations', 'evacuazioni']);
$p3Logistics = (isset($pma3['logistics']) && is_array($pma3['logistics'])) ? $pma3['logistics']
    : ((isset($pma3['logistica']) && is_array($pma3['logistica'])) ? $pma3['logistica'] : []);
$p3Items = $p3rows($p3Logistics, ['items', 'articoli', 'voci']);
if (!$p3Items) $p3Items = $p3rows($pma3, ['logistics_items', 'logistica_items', 'items']);
$p3Movements = $p3rows($p3Logistics, ['movements', 'movimenti']);
if (!$p3Movements) $p3Movements = $p3rows($pma3, ['logistics_movements', 'movimenti']);
$p3Comms = $p3rows($pma3, ['communications', 'comunicazioni']);
$p3Forms = $p3rows($pma3, ['paper_forms', 'paperForms', 'moduli', 'moduli_cartacei']);
$p3Templates = $p3rows($pma3, ['templates', 'modelli', 'template']);
$p3Transcriptions = $p3rows($pma3, ['transcriptions', 'trascrizioni']);
$p3Counts = (isset($pma3['counts']) && is_array($pma3['counts'])) ? $pma3['counts']
    : ((isset($pma3['kpi']) && is_array($pma3['kpi'])) ? $pma3['kpi'] : []);

$p3EvacByState = [];
foreach ($p3Evacs as $e) {
    if (!is_array($e)) continue;
    $st = (string)$p3pick($e, ['stato', 'status'], 'N.D.');
    $p3EvacByState[$st] = ($p3EvacByState[$st] ?? 0) + 1;
}
$p3LowStock = 0; $p3Expiring = 0;
foreach ($p3Items as $it) {
    if (!is_array($it)) continue;
    $qty = $p3pick($it, ['quantita', 'qty', 'giacenza']);
    $min = $p3pick($it, ['soglia_minima','scorta_minima','minima','soglia']);
    if (is_numeric($qty) && is_numeric($min) && ($qty + 0) < ($min + 0)) $p3LowStock++;
    $exp = $p3pick($it, ['scadenza', 'scadenza_at', 'expiry']);
    if ($exp && ($t = strtotime((string)$exp)) && $t < time() + 30 * 86400) $p3Expiring++;
}
$p3OpenComms = 0;
foreach ($p3Comms as $c) {
    if (is_array($c) && in_array(strtoupper((string)$p3pick($c, ['richiamata_stato','stato','status'], 'NON_NECESSARIA')), ['DA_RICHIAMARE'], true)) $p3OpenComms++;
}
$p3FormsByState = [];
foreach ($p3Forms as $m) {
    if (!is_array($m)) continue;
    $st = (string)$p3pick($m, ['stato', 'status'], 'N.D.');
    $p3FormsByState[$st] = ($p3FormsByState[$st] ?? 0) + 1;
}
$p3PendingTranscriptions = 0;
foreach ($p3Transcriptions as $t) {
    if (is_array($t) && strtoupper((string)$p3pick($t, ['stato', 'status'], '')) === 'DA_VERIFICARE') $p3PendingTranscriptions++;
}
$p3ReadyEvacs = (int)($p3Counts['evacuazioni_pronte'] ?? (($p3EvacByState['PRONTO_CARICO'] ?? 0) + ($p3EvacByState['MEZZO_ASSEGNATO'] ?? 0) + ($p3EvacByState['MEZZO_IN_ARRIVO'] ?? 0)));
$p3InTransit = (int)($p3Counts['evacuazioni_in_transito'] ?? (($p3EvacByState['PARTITO'] ?? 0) + ($p3EvacByState['ARRIVATO'] ?? 0)));

$p3EvacStates = ['RICHIESTA'=>'Richiesta','IN_ATTESA_ACCETTAZIONE'=>'In attesa accettazione','ACCETTATA'=>'Accettata','RIFIUTATA'=>'Rifiutata','MEZZO_ASSEGNATO'=>'Mezzo assegnato','MEZZO_IN_ARRIVO'=>'Mezzo in arrivo','PRONTO_CARICO'=>'Pronto al carico','PARTITO'=>'Partito','ARRIVATO'=>'Arrivato','CONSEGNATO'=>'Consegnato','ANNULLATA'=>'Annullata'];
$p3FormStates = ['PREPARATO'=>'Preparato','EMESSO'=>'Emesso','IN_USO'=>'In uso','RIENTRATO'=>'Rientrato','TRASCRITTO'=>'Trascritto','VERIFICATO'=>'Verificato','ANNULLATO'=>'Annullato','SMARRITO'=>'Smarrito'];
$p3FormTypes = ['SCHEDA_PAZIENTE'=>'Scheda paziente','TRIAGE'=>'Triage','ABCDE'=>'ABCDE','FARMACI'=>'Farmaci','EVACUAZIONE'=>'Evacuazione','LOGISTICA'=>'Logistica','GENERICO'=>'Generico'];
$p3Priorities = ['P1'=>'P1','P2'=>'P2','P3'=>'P3','ALTRA'=>'Altra'];

if (empty($GLOBALS['pma3_assets_printed'])) {
    $GLOBALS['pma3_assets_printed'] = true;
?>
<style>
.pma3{--pma3-line:var(--border-color,#d2d2d7);--pma3-accent:var(--cri-red,#b2040f)}
.pma3 *{box-sizing:border-box}
.pma3-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin:12px 0}
.pma3-card{border:1px solid var(--pma3-line);border-radius:14px;padding:14px;background:#fff}
.pma3-card h3{margin:0 0 6px;font-size:.95rem}
.pma3-big{font-size:1.8rem;font-weight:900;line-height:1.1}
.pma3-alert{border:2px solid #b45309;background:#fffbeb}
.pma3-nav{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0}
.pma3-nav a{min-height:48px;display:inline-flex;align-items:center;padding:10px 16px;border:2px solid var(--pma3-line);border-radius:999px;font-weight:800;color:inherit;text-decoration:none;background:#fff}
.pma3 details{border:1px solid var(--pma3-line);border-radius:14px;margin:0 0 12px;background:#fff}
.pma3 summary{min-height:56px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 14px;font-size:1.05rem;font-weight:900;cursor:pointer}
.pma3 summary .pma3-sub{font-size:.85rem;font-weight:700;color:var(--text-muted,#64748b)}
.pma3-body{padding:0 14px 14px}
.pma3-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;align-items:end}
.pma3-form label{display:block;font-weight:700;font-size:.9rem}
.pma3 input,.pma3 select,.pma3 textarea{width:100%;min-height:48px;padding:10px 12px;border:1px solid var(--pma3-line);border-radius:10px;font-size:16px;background:#fafafa;font-family:inherit;margin-top:4px}
.pma3 textarea{min-height:72px}
.pma3 .btn,.pma3 button{min-height:48px;padding:12px 18px;font-size:1rem;font-weight:800;display:inline-flex;align-items:center;justify-content:center;gap:8px}
.pma3-actions{display:flex;gap:8px;flex-wrap:wrap;margin:8px 0}
.pma3-table{overflow:auto;-webkit-overflow-scrolling:touch}
.pma3-table table{width:100%;border-collapse:collapse;min-width:560px}
.pma3-table th,.pma3-table td{padding:9px 8px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top}
.pma3-flag{display:inline-block;padding:2px 8px;border-radius:999px;font-weight:800;font-size:.8rem;border:2px solid #b45309;color:#92400e;background:#fffbeb}
.pma3-flag-red{border-color:#b91c1c;color:#991b1b;background:#fef2f2}
.pma3-flag-ok{border-color:#15803d;color:#166534;background:#f0fdf4}
.pma3-code{font-size:1.6rem;font-weight:900;letter-spacing:.04em;word-break:break-all}
.pma3-payload{font-family:ui-monospace,monospace;font-size:.85rem;word-break:break-all;background:#f5f5f7;border:1px dashed var(--pma3-line);border-radius:10px;padding:10px}
.pma3-copytext{width:100%;min-height:120px;font-family:inherit}
.pma3-note{color:var(--text-muted,#64748b);font-size:.9rem}
.pma3 :focus-visible{outline:3px solid var(--pma3-accent);outline-offset:2px}
body.theme-anpas .pma3{--pma3-accent:#ea580c}
body.theme-misericordie .pma3{--pma3-accent:#0284c7}
body.theme-protezione-civile .pma3{--pma3-accent:#1d4ed8}
@media(max-width:768px){.pma3-grid{grid-template-columns:1fr 1fr}.pma3-form{grid-template-columns:1fr 1fr}}
@media(max-width:420px){.pma3-grid{grid-template-columns:1fr}.pma3-form{grid-template-columns:1fr}.pma3-big{font-size:1.4rem}}
</style>
<script>
(function(){
  if (window.__pma3Bound) return; window.__pma3Bound = true;
  document.addEventListener('click', function(ev){
    var btn = ev.target.closest ? ev.target.closest('[data-pma3-copy]') : null;
    if (!btn) return;
    var target = document.getElementById(btn.getAttribute('data-pma3-copy'));
    if (!target) return;
    var done = function(){ var old = btn.textContent; btn.textContent = 'Copiato'; setTimeout(function(){ btn.textContent = old; }, 1800); };
    var fallback = function(){ target.focus(); target.select(); try { document.execCommand('copy'); done(); } catch(e){} };
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(target.value).then(done, fallback);
    } else { fallback(); }
  });
  document.addEventListener('submit', function(ev){
    var msg = ev.target.getAttribute && ev.target.getAttribute('data-pma3-confirm');
    if (msg && !window.confirm(msg)) ev.preventDefault();
  });
})();
</script>
<?php } ?>

<?php if ($pma3Mode === 'dashboard' || $pma3Mode === 'full'): ?>
<section class="card-panel pma3" aria-label="Evacuazioni, logistica, comunicazioni e cartaceo PMA">
  <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
    <div>
      <h2 style="margin:0">Evacuazioni, logistica e cartaceo</h2>
      <p style="margin:4px 0;color:var(--text-muted)"><?= $canClinicalRead
        ? 'Comando evacuazioni, handover, scorte, comunicazioni e moduli offline.'
        : 'Vista aggregata: conteggi e soli codici. Nominativi e registrazioni sono riservati a operatori e responsabili.' ?></p>
    </div>
    <?php if ($canClinicalRead): ?>
    <div class="pma3-actions">
      <a class="btn btn-secondary" data-no-loading target="_blank" rel="noopener" href="<?= $p3h($p3Urls['emergenza']) ?>">Anteprima pacchetto emergenza PDF</a>
      <a class="btn btn-secondary" data-no-loading download href="<?= $p3h($p3dl($p3Urls['emergenza'])) ?>">Scarica pacchetto emergenza PDF</a>
      <a class="btn btn-secondary" data-no-loading target="_blank" rel="noopener" href="<?= $p3h($p3Urls['moduli']) ?>">Anteprima moduli numerati PDF</a>
      <a class="btn btn-secondary" data-no-loading download href="<?= $p3h($p3dl($p3Urls['moduli'])) ?>">Scarica moduli numerati PDF</a>
    </div>
    <?php endif; ?>
  </div>

  <div class="pma3-grid">
    <article class="pma3-card<?= $p3ReadyEvacs ? ' pma3-alert' : '' ?>"><h3>Evacuazioni pronte / mezzo assegnato</h3><div class="pma3-big"><?= $p3ReadyEvacs ?></div><p>Totale evacuazioni: <?= count($p3Evacs) ?></p></article>
    <article class="pma3-card"><h3>In transito</h3><div class="pma3-big"><?= $p3InTransit ?></div><p>Partite, non ancora arrivate.</p></article>
    <article class="pma3-card<?= $p3LowStock ? ' pma3-alert' : '' ?>"><h3>Logistica sotto scorta</h3><div class="pma3-big"><?= $p3LowStock ?></div><p>Articoli: <?= count($p3Items) ?> • Scadenze entro 30 giorni: <?= $p3Expiring ?></p></article>
    <article class="pma3-card<?= $p3OpenComms ? ' pma3-alert' : '' ?>"><h3>Comunicazioni aperte</h3><div class="pma3-big"><?= $p3OpenComms ?></div><p>Registrate: <?= count($p3Comms) ?></p></article>
    <article class="pma3-card"><h3>Moduli cartacei fuori</h3><div class="pma3-big"><?= (int)(($p3FormsByState['EMESSO'] ?? 0) + ($p3FormsByState['IN_USO'] ?? 0)) ?></div><p>Emessi/in uso su <?= count($p3Forms) ?> • Smarriti: <?= (int)($p3FormsByState['SMARRITO'] ?? 0) ?></p></article>
    <article class="pma3-card<?= $p3PendingTranscriptions ? ' pma3-alert' : '' ?>"><h3>Trascrizioni da verificare</h3><div class="pma3-big"><?= $p3PendingTranscriptions ?></div><p>Verifica riservata al responsabile.</p></article>
  </div>

  <?php if (!$canClinicalRead): /* ---------- viewer: aggregati e codici ---------- */ ?>
  <div class="pma3-table"><table>
    <thead><tr><th>Codice paziente</th><th>Triage</th><th>Stato evacuazione</th><th>Destinazione</th></tr></thead>
    <tbody>
    <?php if (!$p3Evacs): ?><tr><td colspan="4">Nessuna evacuazione registrata.</td></tr><?php endif; ?>
    <?php foreach ($p3Evacs as $e): if (!is_array($e)) continue; ?>
      <tr><td><strong><?= $p3h($p3pick($e, ['codice_pma', 'codice'], '-')) ?></strong></td>
      <td><?= $p3h($p3pick($e, ['triage', 'codice_triage_attuale'], '-')) ?></td>
      <td><?= $p3h($p3pick($e, ['stato', 'status'], '-')) ?></td>
      <td><?= $p3h($p3pick($e, ['destinazione_nome', 'destinazione'], '-')) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <p class="pma3-note">Moduli cartacei per stato:
    <?php $parts = []; foreach ($p3FormsByState as $st => $n) $parts[] = $st . ': ' . $n; echo $p3h($parts ? implode(' • ', $parts) : 'nessun modulo'); ?>.
    In blackout usare il pacchetto cartaceo numerato e il registro rientri.</p>
  <?php else: /* ---------- operatore/responsabile ---------- */ ?>
  <nav class="pma3-nav" aria-label="Sezioni Fase 3">
    <a href="#pma3-evacuazioni">Evacuazioni</a><a href="#pma3-logistica">Logistica</a>
    <a href="#pma3-comunicazioni">Comunicazioni</a><a href="#pma3-cartaceo">Cartaceo offline</a>
  </nav>

  <details id="pma3-evacuazioni" open>
    <summary>Evacuazioni <span class="pma3-sub"><?= count($p3Evacs) ?> registrate • <?= $p3ReadyEvacs ?> pronte</span></summary>
    <div class="pma3-body">
      <div class="pma3-table"><table>
        <thead><tr><th>Paziente</th><th>Stato</th><th>Destinazione / mezzo</th><th>Tempi</th><?php if ($p3Write): ?><th>Transizione</th><?php endif; ?></tr></thead>
        <tbody>
        <?php if (!$p3Evacs): ?><tr><td colspan="5">Nessuna evacuazione registrata. Pianificarla dalla scheda paziente o dal form qui sotto.</td></tr><?php endif; ?>
        <?php foreach ($p3Evacs as $e): if (!is_array($e)) continue;
            $eName = trim((string)($e['cognome'] ?? '') . ' ' . (string)($e['nome'] ?? ''));
            $eState = (string)$p3pick($e, ['stato', 'status'], '-'); ?>
          <tr>
            <td><strong><?= $p3h($p3pick($e, ['codice_pma', 'codice'], '-')) ?></strong> <?= $p3h($p3pick($e, ['triage', 'codice_triage_attuale'], '')) ?>
              <?php if ($eName !== ''): ?><br><?= $p3h($eName) ?><?php endif; ?>
              <?php if (!empty($e['paziente_id'])): ?><br><a class="btn btn-small" href="pma.php?id=<?= (int)$e['paziente_id'] ?>">Scheda</a><?php endif; ?></td>
            <td><strong><?= $p3h($p3EvacStates[$eState] ?? $eState) ?></strong><br>Priorità <?= $p3h($p3pick($e, ['priorita', 'priority'], '-')) ?>
              <?php if ($p3pick($e, ['codice_missione', 'missione'])): ?><br>Missione <?= $p3h($p3pick($e, ['codice_missione', 'missione'])) ?><?php endif; ?></td>
            <td><?= $p3h(trim((string)$p3pick($e, ['destinazione_tipo'], '') . ' ' . (string)$p3pick($e, ['destinazione_assegnata','destinazione_richiesta','destinazione_nome','destinazione','ospedale'], '-'))) ?>
              <br>Mezzo: <?= $p3h(trim((string)$p3pick($e, ['mezzo_tipo'], '') . ' ' . (string)$p3pick($e, ['mezzo_testo','mezzo_codice','mezzo','vettore'], '-'))) ?>
              <?php if ($p3pick($e, ['equipaggio_testo','equipaggio','equipaggio_nome'])): ?><br>Equipaggio: <?= $p3h($p3pick($e, ['equipaggio_testo','equipaggio','equipaggio_nome'])) ?><?php endif; ?></td>
            <td>Pronta <?= $p3h($p3when($p3pick($e, ['pronto_at','pronta_at','ready_at']))) ?><br>Partenza <?= $p3h($p3when($p3pick($e, ['partenza_at', 'departed_at']))) ?><br>Arrivo <?= $p3h($p3when($p3pick($e, ['arrivo_at', 'arrived_at']))) ?></td>
            <?php if ($p3Write && !empty($e['id'])): ?>
            <td><form method="POST"><?php $p3hidden('pma3_evacuazione_transition', ['evacuazione_id' => (int)$e['id']]); ?>
              <label>Nuovo stato<select name="stato" required><?php $p3opts($p3EvacStates, $eState); ?></select></label>
              <label>Mezzo (codice)<input name="mezzo_codice" value="<?= $p3h($p3pick($e, ['mezzo_testo','mezzo_codice','mezzo'], '')) ?>"></label>
              <label>Nota<input name="note" placeholder="Motivo / nota transizione"></label>
              <button class="btn btn-small" type="submit">Aggiorna evacuazione</button></form></td>
            <?php elseif ($p3Write): ?><td>-</td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>

      <?php if ($p3Write): ?>
      <details style="margin-top:12px"><summary>Nuova evacuazione (per codice paziente)</summary><div class="pma3-body">
        <form method="POST" class="pma3-form"><?php $p3hidden('pma3_evacuazione_save'); ?>
          <label>Codice paziente PMA<input name="codice_pma" required placeholder="Es. PMA-001"></label>
          <label>Stato<select name="stato"><?php $p3opts($p3EvacStates, 'RICHIESTA'); ?></select></label>
          <label>Priorità<select name="priorita"><?php $p3opts($p3Priorities, 'P2'); ?></select></label>
          <label>Tipo destinazione<select name="destinazione_tipo"><?php $p3opts(['OSPEDALE' => 'Ospedale', 'ALTRO_PMA' => 'Altro PMA', 'DOMICILIO' => 'Domicilio', 'ALTRO' => 'Altro']); ?></select></label>
          <label>Destinazione<input name="destinazione_nome" placeholder="Nome struttura"></label>
          <label>Tipo mezzo<select name="mezzo_tipo"><?php $p3opts(['AMBULANZA' => 'Ambulanza', 'ELICOTTERO' => 'Elicottero', 'PULLMAN' => 'Pullman', 'ALTRO' => 'Altro']); ?></select></label>
          <label>Codice mezzo<input name="mezzo_codice"></label>
          <label>Codice missione<input name="codice_missione"></label>
          <label>Equipaggio<input name="equipaggio"></label>
          <label>Responsabile<select name="responsabile_volunteer_id"><?php $p3people(); ?></select></label>
          <label>Accettazione<select name="accettazione_stato"><option value="NON_RICHIESTA">Non richiesta</option><option value="IN_ATTESA">In attesa</option><option value="ACCETTATA">Accettata</option><option value="RIFIUTATA">Rifiutata</option></select></label><label>Contatto destinazione<input name="destinazione_contatto"></label><label>Accompagnatore<input name="accompagnatore_testo" placeholder="Nome/rapporto o assente"></label><label>Documenti<select name="documenti_presenti"><option value="">Non dichiarato</option><option value="1">Presenti</option><option value="0">Assenti</option></select></label><label>Effetti personali<select name="effetti_presenti"><option value="">Non dichiarato</option><option value="1">Presenti</option><option value="0">Assenti</option></select></label><label>Ossigeno trasporto<select name="ossigeno_necessario"><option value="0">No</option><option value="1">Sì</option></select></label><label>Dettaglio ossigeno<input name="ossigeno_dettagli"></label><label>Monitor trasporto<select name="monitor_necessario"><option value="0">No</option><option value="1">Sì</option></select></label><label>Dettaglio monitor<input name="monitor_dettagli"></label><label>Motivo ritardo<input name="ritardo_motivo"></label><label style="grid-column:1/-1">Note<textarea name="note"></textarea></label>
          <button class="btn" type="submit">Registra evacuazione</button>
        </form></div></details>
      <?php endif; ?>
    </div>
  </details>

  <details id="pma3-logistica">
    <summary>Logistica PMA <span class="pma3-sub"><?= count($p3Items) ?> articoli • <?= $p3LowStock ?> sotto scorta • <?= $p3Expiring ?> scadenze vicine</span></summary>
    <div class="pma3-body">
      <div class="pma3-table"><table>
        <thead><tr><th>Articolo</th><th>Giacenza</th><th>Lotto / scadenza</th><th>Ubicazione</th></tr></thead>
        <tbody>
        <?php if (!$p3Items): ?><tr><td colspan="4">Nessun articolo logistico registrato.</td></tr><?php endif; ?>
        <?php foreach ($p3Items as $it): if (!is_array($it)) continue;
            $qty = $p3pick($it, ['quantita', 'qty', 'giacenza']); $min = $p3pick($it, ['soglia_minima','scorta_minima','minima','soglia']);
            $low = is_numeric($qty) && is_numeric($min) && ($qty + 0) < ($min + 0);
            $exp = $p3pick($it, ['scadenza', 'scadenza_at', 'expiry']);
            $expSoon = $exp && ($t = strtotime((string)$exp)) && $t < time() + 30 * 86400; ?>
          <tr><td><strong><?= $p3h($p3pick($it, ['nome', 'name', 'descrizione'], '-')) ?></strong><br><?= $p3h($p3pick($it, ['codice', 'code'], '')) ?> <?= $p3h($p3pick($it, ['categoria', 'category'], '')) ?></td>
          <td><?= $p3h($qty ?? '-') ?> <?= $p3h($p3pick($it, ['unita', 'unit'], '')) ?> (min <?= $p3h($min ?? '-') ?>)
            <?php if ($low): ?><br><span class="pma3-flag pma3-flag-red">SOTTO SCORTA</span><?php endif; ?></td>
          <td>Lotto <?= $p3h($p3pick($it, ['lotto', 'batch'], '-')) ?><br>Scadenza <?= $p3h($p3when($exp)) ?>
            <?php if ($expSoon): ?><br><span class="pma3-flag">SCADENZA VICINA</span><?php endif; ?></td>
          <td><?= $p3h($p3pick($it, ['ubicazione', 'location', 'posizione'], '-')) ?><br><?= $p3h($p3pick($it, ['stato', 'status'], '')) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>

      <?php if ($p3Movements): ?>
      <h3>Ultimi movimenti</h3>
      <div class="pma3-table"><table><thead><tr><th>Ora</th><th>Movimento</th><th>Articolo</th><th>Motivo / operatore</th></tr></thead><tbody>
      <?php foreach (array_slice($p3Movements, 0, 20) as $mv): if (!is_array($mv)) continue; ?>
        <tr><td><?= $p3h($p3when($p3pick($mv, ['recorded_at', 'created_at', 'ora']))) ?></td>
        <td><strong><?= $p3h($p3pick($mv, ['tipo', 'type'], '-')) ?></strong> <?= $p3h($p3pick($mv, ['quantita', 'qty'], '-')) ?></td>
        <td><?= $p3h($p3pick($mv, ['articolo_nome', 'item_nome', 'nome'], '-')) ?></td>
        <td><?= $p3h($p3pick($mv, ['motivo', 'note', 'riferimento'], '')) ?><br><?= $p3h($p3pick($mv, ['operatore_nome', 'operatore'], '')) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>

      <?php if ($p3Write): ?>
      <details style="margin-top:12px"><summary>Nuovo articolo / modifica articolo</summary><div class="pma3-body">
        <form method="POST" class="pma3-form"><?php $p3hidden('pma3_logistica_item_save'); ?>
          <label>Articolo esistente (vuoto = nuovo)<select name="item_id"><option value="">-- Nuovo articolo --</option>
            <?php foreach ($p3Items as $it): if (!is_array($it) || empty($it['id'])) continue; ?>
            <option value="<?= (int)$it['id'] ?>"><?= $p3h($p3pick($it, ['nome', 'name'], 'Articolo')) ?> (<?= $p3h($p3pick($it, ['codice', 'code'], '')) ?>)</option>
            <?php endforeach; ?></select></label>
          <label>Nome<input name="nome" required></label>
          <label>Codice<input name="codice"></label>
          <label>Categoria<input name="categoria" placeholder="Es. Presidi, Ossigeno, DPI"></label>
          <label>Unità<input name="unita" placeholder="pz, kit, bombole"></label>
          <label>Quantità<input type="number" step="any" min="0" name="quantita" value="0"></label>
          <label>Scorta minima<input type="number" step="any" min="0" name="scorta_minima" value="0"></label>
          <label>Lotto<input name="lotto"></label>
          <label>Scadenza<input type="date" name="scadenza"></label>
          <label>Ubicazione<input name="ubicazione"></label>
          <button class="btn" type="submit">Salva articolo</button>
        </form></div></details>
      <details><summary>Movimento logistico</summary><div class="pma3-body">
        <form method="POST" class="pma3-form"><?php $p3hidden('pma3_logistica_movimento'); ?>
          <label>Articolo<select name="item_id" required><option value="">-- Seleziona --</option>
            <?php foreach ($p3Items as $it): if (!is_array($it) || empty($it['id'])) continue; ?>
            <option value="<?= (int)$it['id'] ?>"><?= $p3h($p3pick($it, ['nome', 'name'], 'Articolo')) ?> - giacenza <?= $p3h($p3pick($it, ['quantita', 'qty'], '-')) ?></option>
            <?php endforeach; ?></select></label>
          <label>Tipo<select name="tipo"><?php $p3opts(['CARICO' => 'Carico', 'SCARICO' => 'Scarico', 'TRASFERIMENTO' => 'Trasferimento', 'SCARTO' => 'Scarto', 'RETTIFICA' => 'Rettifica inventario']); ?></select></label>
          <label>Quantità<input type="number" step="any" min="0" name="quantita" required></label>
          <label>Da ubicazione<input name="da_ubicazione"></label>
          <label>A ubicazione<input name="a_ubicazione"></label>
          <label>Riferimento<input name="riferimento" placeholder="Codice paziente, mezzo, modulo"></label>
          <label style="grid-column:1/-1">Motivo<textarea name="motivo"></textarea></label>
          <button class="btn" type="submit">Registra movimento</button>
        </form></div></details>
      <?php endif; ?>
    </div>
  </details>

  <details id="pma3-comunicazioni">
    <summary>Comunicazioni <span class="pma3-sub"><?= $p3OpenComms ?> aperte su <?= count($p3Comms) ?> registrate</span></summary>
    <div class="pma3-body">
      <p class="pma3-note">Registro interno: GEEM non invia messaggi esterni. Copiare il testo e trasmetterlo con radio/telefono, poi registrare esito e readback.</p>
      <div class="pma3-table"><table>
        <thead><tr><th>Ora</th><th>Canale / stato</th><th>Da → A</th><th>Oggetto / testo</th></tr></thead>
        <tbody>
        <?php if (!$p3Comms): ?><tr><td colspan="4">Nessuna comunicazione registrata.</td></tr><?php endif; ?>
        <?php foreach (array_slice($p3Comms, 0, 30) as $c): if (!is_array($c)) continue; ?>
          <tr><td><?= $p3h($p3when($p3pick($c, ['recorded_at', 'created_at', 'ora']))) ?></td>
          <td><strong><?= $p3h($p3pick($c, ['canale', 'channel'], '-')) ?></strong> <?= $p3h($p3pick($c, ['direzione', 'direction'], '')) ?>
            <br><?= $p3h($p3pick($c, ['stato', 'status'], '-')) ?> • <?= $p3h($p3pick($c, ['priorita', 'priority'], '-')) ?>
            <?php if ($p3pick($c, ['codice_pma', 'codice'])): ?><br><?= $p3h($p3pick($c, ['codice_pma', 'codice'])) ?><?php endif; ?></td>
          <td><?= $p3h($p3pick($c, ['da', 'da_nome', 'mittente'], '-')) ?> → <?= $p3h($p3pick($c, ['a', 'a_nome', 'destinatario'], '-')) ?></td>
          <td><strong><?= $p3h($p3pick($c, ['oggetto_tipo','oggetto','subject'], '')) ?></strong><br><?= $p3h($p3pick($c, ['testo', 'text', 'note'], '')) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php if ($p3Write): ?>
      <details style="margin-top:12px"><summary>Registra comunicazione</summary><div class="pma3-body">
        <form method="POST" class="pma3-form"><?php $p3hidden('pma3_comunicazione_save'); ?>
          <label>Canale<select name="canale"><?php $p3opts(['RADIO' => 'Radio', 'TELEFONO' => 'Telefono', 'VERBALE' => 'Verbale', 'ALTRO' => 'Altro']); ?></select></label>
          <label>Direzione<select name="direzione"><?php $p3opts(['OUT' => 'In uscita', 'IN' => 'In entrata']); ?></select></label>
          <label>Stato<select name="stato"><?php $p3opts(['APERTA' => 'Aperta', 'DA_RICHIAMARE' => 'Da richiamare', 'CHIUSA' => 'Chiusa']); ?></select></label>
          <label>Priorità<select name="priorita"><?php $p3opts($p3Priorities, 'P2'); ?></select></label>
          <label>Da<input name="da" placeholder="Ruolo / nominativo radio"></label>
          <label>A<input name="a" placeholder="Ruolo / nominativo radio"></label>
          <label>Codice paziente (se collegata)<input name="codice_pma"></label>
          <label>Richiamata (se da richiamare)<input type="datetime-local" name="richiamata_at"></label><label>Oggetto<input name="oggetto" required placeholder="SATURAZIONE, RICHIESTA_EVACUAZIONE, RIFORNIMENTO o testo"></label>
          <label style="grid-column:1/-1">Testo<textarea name="testo" required></textarea></label>
          <button class="btn" type="submit">Registra comunicazione</button>
        </form></div></details>
      <?php endif; ?>
    </div>
  </details>

  <details id="pma3-cartaceo">
    <summary>Cartaceo offline e trascrizioni <span class="pma3-sub"><?= count($p3Forms) ?> moduli • <?= $p3PendingTranscriptions ?> trascrizioni da verificare</span></summary>
    <div class="pma3-body">
      <div class="pma3-card pma3-alert">
        <h3>Blackout: cosa fare subito</h3>
        <ol style="margin:6px 0;padding-left:22px">
          <li>Dichiarare il blackout al responsabile PMA e segnare l'ora sul registro moduli.</li>
          <li>Usare solo moduli numerati del pacchetto emergenza: un modulo per paziente, codice sempre leggibile.</li>
          <li>Codice paziente, triage e ora su ogni foglio; mai fogli anonimi.</li>
          <li>ABCDE, procedure, farmaci, ossigeno, evacuazioni e radio con ora e firma.</li>
          <li>Consegne in SBAR con readback di destinazione, mezzo e criticità.</li>
          <li>Al rientro firmare il registro con l'ora; moduli smarriti dichiarati subito.</li>
          <li>Al ripristino trascrivere in GEEM modulo per modulo; un secondo operatore verifica.</li>
        </ol>
        <div class="pma3-actions">
          <a class="btn" data-no-loading target="_blank" rel="noopener" href="<?= $p3h($p3Urls['emergenza']) ?>">Anteprima pacchetto emergenza PDF</a>
          <a class="btn btn-secondary" data-no-loading download href="<?= $p3h($p3dl($p3Urls['emergenza'])) ?>">Scarica pacchetto emergenza PDF</a>
          <a class="btn btn-secondary" data-no-loading target="_blank" rel="noopener" href="<?= $p3h($p3Urls['moduli']) ?>">Anteprima moduli numerati PDF</a>
          <a class="btn btn-secondary" data-no-loading download href="<?= $p3h($p3dl($p3Urls['moduli'])) ?>">Scarica moduli numerati PDF</a>
        </div>
        <p class="pma3-note">Stampare il pacchetto prima dell'evento e tenerlo in Sala Operativa/PMA: senza rete non è scaricabile.</p>
      </div>

      <?php if ($p3Templates): ?>
      <h3>Modelli modulo disponibili</h3>
      <div class="pma3-grid">
      <?php foreach ($p3Templates as $tpl): if (!is_array($tpl)) continue; ?>
        <article class="pma3-card"><h3><?= $p3h($p3pick($tpl, ['nome', 'name'], $p3pick($tpl, ['codice', 'code'], 'Modello'))) ?></h3>
        <p>Codice: <strong><?= $p3h($p3pick($tpl, ['codice', 'code', 'tipo'], '-')) ?></strong>
        <?php if ($p3pick($tpl, ['descrizione', 'description'])): ?><br><?= $p3h($p3pick($tpl, ['descrizione', 'description'])) ?><?php endif; ?></p></article>
      <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if ($p3Write): ?>
      <details style="margin-top:12px"><summary>Emetti moduli numerati</summary><div class="pma3-body">
        <form method="POST" class="pma3-form"><?php $p3hidden('pma3_modulo_issue'); ?>
          <label>Tipo modulo<select name="tipo" required><?php $p3opts($p3FormTypes); ?></select></label>
          <label>Quantità<input type="number" min="1" max="200" name="quantita" value="10" required></label>
          <label>Assegnato a<select name="assegnato_a_volunteer_id"><?php $p3people(); ?></select></label>
          <label>Codice paziente (se già noto)<input name="codice_pma"></label>
          <label style="grid-column:1/-1">Note emissione<textarea name="note"></textarea></label>
          <button class="btn" type="submit">Emetti moduli</button>
        </form>
        <p class="pma3-note">Dopo l'emissione, stampare i moduli numerati dal PDF: il QR contiene solo evento, codice modulo e tipo.</p>
      </div></details>
      <?php endif; ?>

      <h3>Registro moduli e rientri</h3>
      <div class="pma3-table"><table>
        <thead><tr><th>Codice modulo</th><th>Tipo / stato</th><th>Paziente / assegnato</th><th>Tempi</th><?php if ($p3Write): ?><th>Transizione</th><?php endif; ?></tr></thead>
        <tbody>
        <?php if (!$p3Forms): ?><tr><td colspan="5">Nessun modulo emesso.</td></tr><?php endif; ?>
        <?php foreach ($p3Forms as $m): if (!is_array($m)) continue;
            $mCode = (string)$p3pick($m, ['codice', 'code', 'numero'], '-');
            $mState = (string)$p3pick($m, ['stato', 'status'], '-');
            $mPayload = (string)$p3pick($m, ['payload', 'qr_payload'], ''); ?>
          <tr><td><span class="pma3-code"><?= $p3h($mCode) ?></span>
            <?php if ($mPayload !== ''): ?><div class="pma3-payload"><?= $p3h($mPayload) ?></div><?php endif; ?></td>
          <td><?= $p3h($p3pick($m, ['tipo', 'type'], '-')) ?><br><strong><?= $p3h($p3FormStates[$mState] ?? $mState) ?></strong>
            <?php if ($mState === 'SMARRITO'): ?><br><span class="pma3-flag pma3-flag-red">SMARRITO</span><?php endif; ?></td>
          <td><?= $p3h($p3pick($m, ['codice_pma', 'paziente_codice'], '-')) ?><br><?= $p3h($p3pick($m, ['assegnato_a_nome', 'assegnato_a'], '')) ?></td>
          <td>Emesso <?= $p3h($p3when($p3pick($m, ['emesso_at', 'issued_at', 'created_at']))) ?><br>Rientrato <?= $p3h($p3when($p3pick($m, ['rientrato_at', 'returned_at']))) ?></td>
          <?php if ($p3Write && !empty($m['id'])): ?>
          <td><form method="POST" data-pma3-confirm="Confermi la transizione del modulo <?= $p3h($mCode) ?>?"><?php $p3hidden('pma3_modulo_transition', ['modulo_id' => (int)$m['id']]); ?>
            <label>Nuovo stato<select name="stato" required><?php $p3opts($p3FormStates, $mState); ?></select></label>
            <label>Codice paziente<input name="codice_pma" value="<?= $p3h($p3pick($m, ['codice_pma', 'paziente_codice'], '')) ?>"></label>
            <label>Nota<input name="note" placeholder="Rientro, smarrimento, annullamento"></label>
            <button class="btn btn-small" type="submit">Aggiorna modulo</button></form></td>
          <?php elseif ($p3Write): ?><td>-</td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>

      <h3>Trascrizioni da cartaceo</h3>
      <div class="pma3-table"><table>
        <thead><tr><th>Modulo</th><th>Stato</th><th>Trascritta da</th><th>Verifica</th><?php if ($p3Write): ?><th>Azione</th><?php endif; ?></tr></thead>
        <tbody>
        <?php if (!$p3Transcriptions): ?><tr><td colspan="5">Nessuna trascrizione registrata.</td></tr><?php endif; ?>
        <?php foreach ($p3Transcriptions as $t): if (!is_array($t)) continue;
            $tState = strtoupper((string)$p3pick($t, ['stato', 'status'], '-')); ?>
          <tr><td><strong><?= $p3h($p3pick($t, ['modulo_codice', 'codice_modulo'], '-')) ?></strong>
            <?php if ($p3pick($t, ['codice_pma'])): ?><br><?= $p3h($p3pick($t, ['codice_pma'])) ?><?php endif; ?></td>
          <td><strong><?= $p3h($tState) ?></strong>
            <?php if ($tState === 'DA_VERIFICARE'): ?><br><span class="pma3-flag">DA VERIFICARE</span><?php endif; ?>
            <?php if ($p3pick($t, ['note_discrepanze', 'discrepanze'])): ?><br>Discrepanze: <?= $p3h($p3pick($t, ['note_discrepanze', 'discrepanze'])) ?><?php endif; ?></td>
          <td><?= $p3h($p3pick($t, ['trascritto_da_nome', 'trascritto_da', 'operatore_nome'], '-')) ?><br><?= $p3h($p3when($p3pick($t, ['recorded_at', 'created_at']))) ?></td>
          <td><?= $p3h($p3pick($t, ['verificata_da_nome', 'verificata_da'], '-')) ?><br><?= $p3h($p3when($p3pick($t, ['verificata_at', 'verified_at']))) ?></td>
          <?php if ($p3Write && !empty($t['id']) && $tState === 'DA_VERIFICARE'): ?>
          <td><?php if ($isManager): ?>
            <form method="POST"><?php $p3hidden('pma3_trascrizione_verify', ['trascrizione_id' => (int)$t['id']]); ?>
              <label>Esito<select name="esito" required><?php $p3opts(['VERIFICATA' => 'Verificata', 'RESPINTA' => 'Respinta / da correggere']); ?></select></label>
              <label>Note discrepanze<input name="note_discrepanze"></label>
              <button class="btn btn-small" type="submit">Verifica trascrizione</button></form>
            <?php else: ?><span class="pma3-note">Verifica riservata al responsabile.</span><?php endif; ?></td>
          <?php elseif ($p3Write): ?><td>-</td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>

      <?php if ($p3Write): ?>
      <details style="margin-top:12px"><summary>Nuova trascrizione da modulo rientrato</summary><div class="pma3-body">
        <form method="POST" class="pma3-form"><?php $p3hidden('pma3_trascrizione_save'); ?>
          <label>Codice modulo<input name="modulo_codice" required placeholder="Codice grande sul foglio / QR"></label>
          <label>Codice paziente<input name="codice_pma"></label>
          <label>Tipo dato<select name="tipo_dato" required><option value="NOTA">Nota</option><option value="VITALI">Vitali</option><option value="ABCDE">ABCDE</option><option value="TRIAGE">Triage</option><option value="FARMACO">Farmaco</option><option value="PROCEDURA">Procedura</option><option value="EVACUAZIONE">Evacuazione</option><option value="ALTRO">Altro</option></select></label><label>Ora clinica sul foglio<input type="datetime-local" name="clinical_at" required></label><label style="grid-column:1/-1">Riepilogo trascritto<textarea name="testo" required placeholder="Dati trascritti dal cartaceo: ABCDE, procedure, farmaci, evacuazione"></textarea></label>
          <label style="grid-column:1/-1">Discrepanze o illeggibilità<textarea name="note_discrepanze"></textarea></label>
          <button class="btn" type="submit">Salva trascrizione (da verificare)</button>
        </form></div></details>
      <?php endif; ?>
    </div>
  </details>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if (($pma3Mode === 'patient' || $pma3Mode === 'full') && $canClinicalRead && $p3Pid > 0):
    /* ---------- scheda paziente: evacuazione, SBAR, radio, handover ---------- */
    $p3pEvacs = $p3rows($pma3Patient, ['evacuations', 'evacuazioni', 'evacuation', 'evacuazione']);
    $p3pEvac = ($p3pEvacs && is_array($p3pEvacs[0])) ? $p3pEvacs[0] : [];
    $p3pHandovers = $p3rows($pma3Patient, ['handovers', 'handover', 'passaggi']);
    $p3pComms = $p3rows($pma3Patient, ['communications', 'comunicazioni']);
    $p3pForms = $p3rows($pma3Patient, ['paper_forms', 'paperForms', 'moduli', 'moduli_cartacei']);
    $p3pTranscriptions = $p3rows($pma3Patient, ['transcriptions', 'trascrizioni']);
    $p3pCode = (string)$p3pick($selectedPaziente, ['codice_pma', 'codice'], '-');
    $p3pName = trim((string)($selectedPaziente['cognome'] ?? '') . ' ' . (string)($selectedPaziente['nome'] ?? ''));
    $p3pTriage = (string)$p3pick($selectedPaziente, ['codice_triage_attuale', 'triage'], '-');

    $p3SbarRaw = $p3pick($pma3Patient, ['sbar', 'handover_sbar']);
    if (is_string($p3SbarRaw) && trim($p3SbarRaw) !== '') {
        $p3SbarText = trim($p3SbarRaw);
    } else {
        $src = is_array($p3SbarRaw) ? $p3SbarRaw : [];
        if (!$src) {
            foreach ($p3pHandovers as $ho) {
                if (is_array($ho) && ($p3pick($ho, ['situazione', 'situation', 's']) || strtoupper((string)$p3pick($ho, ['tipo', 'type'], '')) === 'SBAR')) { $src = $ho; break; }
            }
        }
        $dest = trim((string)$p3pick($p3pEvac, ['destinazione_assegnata','destinazione_richiesta','destinazione_nome','destinazione','ospedale'], ''));
        $mezzo = trim((string)$p3pick($p3pEvac, ['mezzo_testo','mezzo_codice','mezzo','vettore'], ''));
        $statoEvac = trim((string)$p3pick($p3pEvac, ['stato', 'status'], ''));
        $situazione = $p3pick($src, ['situazione', 'situation', 's'])
            ?: 'Paziente ' . $p3pCode . ($p3pName !== '' ? ' (' . $p3pName . ')' : '') . ', triage ' . $p3pTriage
               . ($statoEvac !== '' ? ', evacuazione ' . $statoEvac : '')
               . ($dest !== '' ? ' verso ' . $dest : '') . ($mezzo !== '' ? ' con mezzo ' . $mezzo : '') . '.';
        $p3SbarText = 'S - Situazione: ' . $situazione . "\n"
            . 'B - Background: ' . ($p3pick($src, ['background', 'anamnesi', 'contesto', 'b']) ?: 'Non registrato: completare da scheda clinica.') . "\n"
            . 'A - Valutazione: ' . ($p3pick($src, ['valutazione', 'assessment', 'a']) ?: 'Non registrata: completare da ultima valutazione ABCDE.') . "\n"
            . 'R - Raccomandazione: ' . ($p3pick($src, ['raccomandazione', 'recommendation', 'r', 'richiesta'])
                ?: ($dest !== '' ? 'Trasferimento a ' . $dest . ($mezzo !== '' ? ' con ' . $mezzo : '') . '; conferma ricezione richiesta.'
                                  : 'Non registrata: indicare destinazione/mezzo o azione richiesta.'));
    }
    $p3RadioText = trim((string)$p3pick($pma3Patient, ['radio_summary', 'riepilogo_radio', 'testo_radio'], ''));
    if ($p3RadioText === '') {
        $p3RadioText = 'PMA, paziente ' . $p3pCode . ', triage ' . $p3pTriage
            . ($p3pick($p3pEvac, ['stato', 'status']) ? ', evacuazione ' . $p3pick($p3pEvac, ['stato', 'status']) : '')
            . ($p3pick($p3pEvac, ['destinazione_nome', 'destinazione']) ? ', destinazione ' . $p3pick($p3pEvac, ['destinazione_nome', 'destinazione']) : '')
            . ($p3pick($p3pEvac, ['mezzo_testo','mezzo_codice','mezzo']) ? ', mezzo ' . $p3pick($p3pEvac, ['mezzo_testo','mezzo_codice','mezzo']) : '')
            . '. Richiesta conferma ricezione.';
    }
?>
<section class="pma3" aria-label="Evacuazione e handover paziente">
  <details id="pma3-paziente" open>
    <summary>Evacuazione, SBAR e radio <span class="pma3-sub"><?= $p3h($p3pCode) ?> • triage <?= $p3h($p3pTriage) ?><?= $p3pEvac ? ' • ' . $p3h($p3pick($p3pEvac, ['stato', 'status'], '')) : ' • nessuna evacuazione' ?></span></summary>
    <div class="pma3-body">
      <?php if ($p3pEvacs): ?>
      <div class="pma3-table"><table>
        <thead><tr><th>Stato</th><th>Destinazione / mezzo</th><th>Tempi</th><?php if ($p3Write): ?><th>Transizione</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($p3pEvacs as $e): if (!is_array($e)) continue; $eState = (string)$p3pick($e, ['stato', 'status'], '-'); ?>
          <tr><td><strong><?= $p3h($p3EvacStates[$eState] ?? $eState) ?></strong><br>Priorità <?= $p3h($p3pick($e, ['priorita', 'priority'], '-')) ?>
            <?php if ($p3pick($e, ['codice_missione', 'missione'])): ?><br>Missione <?= $p3h($p3pick($e, ['codice_missione', 'missione'])) ?><?php endif; ?></td>
          <td><?= $p3h(trim((string)$p3pick($e, ['destinazione_tipo'], '') . ' ' . (string)$p3pick($e, ['destinazione_assegnata','destinazione_richiesta','destinazione_nome','destinazione','ospedale'], '-'))) ?>
            <br>Mezzo: <?= $p3h(trim((string)$p3pick($e, ['mezzo_tipo'], '') . ' ' . (string)$p3pick($e, ['mezzo_testo','mezzo_codice','mezzo','vettore'], '-'))) ?>
            <?php if ($p3pick($e, ['equipaggio_testo','equipaggio','equipaggio_nome'])): ?><br>Equipaggio: <?= $p3h($p3pick($e, ['equipaggio_testo','equipaggio','equipaggio_nome'])) ?><?php endif; ?>
            <?php if ($p3pick($e, ['note'])): ?><br><?= $p3h($p3pick($e, ['note'])) ?><?php endif; ?></td>
          <td>Pronta <?= $p3h($p3when($p3pick($e, ['pronto_at','pronta_at','ready_at']))) ?><br>Assegnata <?= $p3h($p3when($p3pick($e, ['richiesta_at','assegnata_at','assigned_at']))) ?><br>Partenza <?= $p3h($p3when($p3pick($e, ['partenza_at', 'departed_at']))) ?><br>Arrivo <?= $p3h($p3when($p3pick($e, ['arrivo_at', 'arrived_at']))) ?><br>Consegna <?= $p3h($p3when($p3pick($e, ['consegna_at', 'handover_at', 'delivered_at']))) ?></td>
          <?php if ($p3Write && !empty($e['id'])): ?>
          <td><form method="POST"><?php $p3hidden('pma3_evacuazione_transition', ['evacuazione_id' => (int)$e['id'], 'paziente_id' => $p3Pid]); ?>
            <label>Nuovo stato<select name="stato" required><?php $p3opts($p3EvacStates, $eState); ?></select></label>
            <label>Mezzo (codice)<input name="mezzo_codice" value="<?= $p3h($p3pick($e, ['mezzo_testo','mezzo_codice','mezzo'], '')) ?>"></label>
            <label>Nota<input name="note"></label>
            <button class="btn btn-small" type="submit">Aggiorna evacuazione</button></form></td>
          <?php elseif ($p3Write): ?><td>-</td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php else: ?>
      <p class="pma3-note">Nessuna evacuazione registrata per questo paziente.</p>
      <?php endif; ?>

      <?php if ($p3Write): ?>
      <details style="margin-top:12px"><summary><?= $p3pEvac ? 'Modifica / nuova evacuazione paziente' : 'Pianifica evacuazione paziente' ?></summary><div class="pma3-body">
        <form method="POST" class="pma3-form"><?php $p3hidden('pma3_evacuazione_save', ['paziente_id' => $p3Pid, 'codice_pma' => $p3pCode]); ?>
          <?php if (!empty($p3pEvac['id'])): ?><input type="hidden" name="evacuazione_id" value="<?= (int)$p3pEvac['id'] ?>"><?php endif; ?>
          <label>Stato<select name="stato"><?php $p3opts($p3EvacStates, $p3pick($p3pEvac, ['stato', 'status'], 'RICHIESTA')); ?></select></label>
          <label>Priorità<select name="priorita"><?php $p3opts($p3Priorities, $p3pick($p3pEvac, ['priorita', 'priority'], 'P2')); ?></select></label>
          <label>Tipo destinazione<select name="destinazione_tipo"><?php $p3opts(['OSPEDALE' => 'Ospedale', 'ALTRO_PMA' => 'Altro PMA', 'DOMICILIO' => 'Domicilio', 'ALTRO' => 'Altro'], $p3pick($p3pEvac, ['destinazione_tipo'])); ?></select></label>
          <label>Destinazione<input name="destinazione_nome" value="<?= $p3h($p3pick($p3pEvac, ['destinazione_assegnata','destinazione_richiesta','destinazione_nome','destinazione','ospedale'], '')) ?>"></label>
          <label>Tipo mezzo<select name="mezzo_tipo"><?php $p3opts(['AMBULANZA' => 'Ambulanza', 'ELICOTTERO' => 'Elicottero', 'PULLMAN' => 'Pullman', 'ALTRO' => 'Altro'], $p3pick($p3pEvac, ['mezzo_tipo'])); ?></select></label>
          <label>Codice mezzo<input name="mezzo_codice" value="<?= $p3h($p3pick($p3pEvac, ['mezzo_testo','mezzo_codice','mezzo'], '')) ?>"></label>
          <label>Codice missione<input name="codice_missione" value="<?= $p3h($p3pick($p3pEvac, ['codice_missione', 'missione'], '')) ?>"></label>
          <label>Equipaggio<input name="equipaggio" value="<?= $p3h($p3pick($p3pEvac, ['equipaggio_testo','equipaggio','equipaggio_nome'], '')) ?>"></label>
          <label>Responsabile<select name="responsabile_volunteer_id"><?php $p3people($p3pick($p3pEvac, ['responsabile_volunteer_id'])); ?></select></label>
          <label>Accettazione<select name="accettazione_stato"><option value="NON_RICHIESTA">Non richiesta</option><option value="IN_ATTESA">In attesa</option><option value="ACCETTATA">Accettata</option><option value="RIFIUTATA">Rifiutata</option></select></label><label>Contatto destinazione<input name="destinazione_contatto"></label><label>Accompagnatore<input name="accompagnatore_testo" placeholder="Nome/rapporto o assente"></label><label>Documenti<select name="documenti_presenti"><option value="">Non dichiarato</option><option value="1">Presenti</option><option value="0">Assenti</option></select></label><label>Effetti personali<select name="effetti_presenti"><option value="">Non dichiarato</option><option value="1">Presenti</option><option value="0">Assenti</option></select></label><label>Ossigeno trasporto<select name="ossigeno_necessario"><option value="0">No</option><option value="1">Sì</option></select></label><label>Dettaglio ossigeno<input name="ossigeno_dettagli"></label><label>Monitor trasporto<select name="monitor_necessario"><option value="0">No</option><option value="1">Sì</option></select></label><label>Dettaglio monitor<input name="monitor_dettagli"></label><label>Motivo ritardo<input name="ritardo_motivo"></label><label style="grid-column:1/-1">Note<textarea name="note"><?= $p3h($p3pick($p3pEvac, ['note'], '')) ?></textarea></label>
          <button class="btn" type="submit">Salva evacuazione</button>
        </form></div></details>
      <?php endif; ?>

      <h3>Handover SBAR (testo da leggere/copiare, nessun invio automatico)</h3>
      <label>SBAR<textarea class="pma3-copytext" id="pma3-sbar-<?= $p3Pid ?>" readonly><?= $p3h($p3SbarText) ?></textarea></label>
      <div class="pma3-actions"><button class="btn" type="button" data-pma3-copy="pma3-sbar-<?= $p3Pid ?>">Copia SBAR</button></div>
      <label>Riepilogo radio<textarea class="pma3-copytext" id="pma3-radio-<?= $p3Pid ?>" readonly style="min-height:72px"><?= $p3h($p3RadioText) ?></textarea></label>
      <div class="pma3-actions"><button class="btn btn-secondary" type="button" data-pma3-copy="pma3-radio-<?= $p3Pid ?>">Copia testo radio</button></div>

      <?php if ($p3pHandovers): ?>
      <div class="pma3-table"><table>
        <thead><tr><th>Ora</th><th>Handover</th><th>Conferma / readback</th><?php if ($p3Write): ?><th>Azione</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($p3pHandovers as $ho): if (!is_array($ho)) continue;
            $hoState = strtoupper((string)$p3pick($ho, ['stato', 'status'], '-')); ?>
          <tr><td><?= $p3h($p3when($p3pick($ho, ['recorded_at', 'created_at', 'ora']))) ?></td>
          <td><strong><?= $p3h($p3pick($ho, ['tipo', 'type'], 'SBAR')) ?></strong> <?= $p3h($hoState) ?>
            <br>Canale: <?= $p3h($p3pick($ho, ['canale', 'channel'], '-')) ?> • A: <?= $p3h($p3pick($ho, ['destinatario', 'destinatario_nome', 'a'], '-')) ?>
            <br>Da: <?= $p3h($p3pick($ho, ['operatore_nome', 'da_nome', 'da'], '-')) ?></td>
          <td><?= $p3h($p3pick($ho, ['readback', 'conferma_testo'], '-')) ?><br><?= $p3h($p3when($p3pick($ho, ['confermata_at', 'confirmed_at']))) ?> <?= $p3h($p3pick($ho, ['confermata_da_nome', 'confermata_da'], '')) ?></td>
          <?php if ($p3Write && !empty($ho['id']) && $hoState !== 'CONFERMATA'): ?>
          <td><form method="POST"><?php $p3hidden('pma3_handover_confirm', ['handover_id' => (int)$ho['id'], 'paziente_id' => $p3Pid]); ?>
            <label>Readback ricevuto<input name="readback" required placeholder="Cosa ha ripetuto il destinatario"></label>
            <label>Confermato da<input name="confermata_da" placeholder="Nome/ruolo destinatario"></label>
            <button class="btn btn-small" type="submit">Registra conferma</button></form></td>
          <?php elseif ($p3Write): ?><td><span class="pma3-flag pma3-flag-ok">CONFERMATA</span></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>

      <?php if ($p3Write): ?>
      <details style="margin-top:12px"><summary>Registra handover SBAR / radio</summary><div class="pma3-body">
        <form method="POST" class="pma3-form"><?php $p3hidden('pma3_handover_save', ['paziente_id' => $p3Pid, 'codice_pma' => $p3pCode]); ?>
          <?php if (!empty($p3pEvac['id'])): ?><input type="hidden" name="evacuazione_id" value="<?= (int)$p3pEvac['id'] ?>"><?php endif; ?>
          <label>Tipo<select name="tipo"><?php $p3opts(['SBAR' => 'SBAR', 'RADIO' => 'Radio', 'VERBALE' => 'Verbale']); ?></select></label>
          <label>Canale<select name="canale"><?php $p3opts(['RADIO' => 'Radio', 'TELEFONO' => 'Telefono', 'DI_PERSONA' => 'Di persona', 'ALTRO' => 'Altro']); ?></select></label>
          <label>Destinatario<input name="destinatario" required placeholder="Equipaggio, ospedale, centrale"></label>
          <label>Ruolo ricevente<input name="ricevente_ruolo"></label><label>Ente ricevente<input name="ricevente_ente"></label><label style="grid-column:1/-1">Rischi/allergie<textarea name="rischi"></textarea></label><label style="grid-column:1/-1">S - Situazione<textarea name="situazione" required></textarea></label>
          <label style="grid-column:1/-1">B - Background<textarea name="background"></textarea></label>
          <label style="grid-column:1/-1">A - Valutazione<textarea name="valutazione"></textarea></label>
          <label style="grid-column:1/-1">R - Raccomandazione<textarea name="raccomandazione"></textarea></label>
          <button class="btn" type="submit">Registra handover</button>
        </form>
        <p class="pma3-note">La registrazione non invia nulla: trasmettere a voce/radio e poi registrare il readback.</p>
      </div></details>
      <?php endif; ?>

      <h3>Comunicazioni, moduli e trascrizioni del paziente</h3>
      <?php if (!$p3pComms && !$p3pForms && !$p3pTranscriptions): ?>
      <p class="pma3-note">Nessuna comunicazione, modulo cartaceo o trascrizione collegata.</p>
      <?php endif; ?>
      <?php if ($p3pComms): ?>
      <div class="pma3-table"><table><thead><tr><th>Ora</th><th>Canale / stato</th><th>Oggetto / testo</th></tr></thead><tbody>
      <?php foreach ($p3pComms as $c): if (!is_array($c)) continue; ?>
        <tr><td><?= $p3h($p3when($p3pick($c, ['recorded_at', 'created_at', 'ora']))) ?></td>
        <td><strong><?= $p3h($p3pick($c, ['canale', 'channel'], '-')) ?></strong> <?= $p3h($p3pick($c, ['direzione', 'direction'], '')) ?><br><?= $p3h($p3pick($c, ['stato', 'status'], '-')) ?></td>
        <td><strong><?= $p3h($p3pick($c, ['oggetto_tipo','oggetto','subject'], '')) ?></strong><br><?= $p3h($p3pick($c, ['messaggio','contenuto','testo','text'], '')) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>
      <?php if ($p3pForms || $p3pTranscriptions): ?>
      <div class="pma3-table"><table><thead><tr><th>Modulo</th><th>Tipo / stato</th><th>Tempi / verifica</th></tr></thead><tbody>
      <?php foreach ($p3pForms as $m): if (!is_array($m)) continue;
          $mPayload = (string)$p3pick($m, ['payload', 'qr_payload'], ''); ?>
        <tr><td><span class="pma3-code"><?= $p3h($p3pick($m, ['codice', 'code', 'numero'], '-')) ?></span>
          <?php if ($mPayload !== ''): ?><div class="pma3-payload"><?= $p3h($mPayload) ?></div><?php endif; ?></td>
        <td><?= $p3h($p3pick($m, ['tipo', 'type'], '-')) ?><br><strong><?= $p3h($p3pick($m, ['stato', 'status'], '-')) ?></strong></td>
        <td>Emesso <?= $p3h($p3when($p3pick($m, ['emesso_at', 'issued_at', 'created_at']))) ?><br>Rientrato <?= $p3h($p3when($p3pick($m, ['rientrato_at', 'returned_at']))) ?></td></tr>
      <?php endforeach; ?>
      <?php foreach ($p3pTranscriptions as $t): if (!is_array($t)) continue; ?>
        <tr><td><strong>Trascrizione</strong> <?= $p3h($p3pick($t, ['modulo_codice', 'codice_modulo'], '')) ?></td>
        <td><strong><?= $p3h($p3pick($t, ['stato', 'status'], '-')) ?></strong>
          <?php if ($p3pick($t, ['note_discrepanze', 'discrepanze'])): ?><br>Discrepanze: <?= $p3h($p3pick($t, ['note_discrepanze', 'discrepanze'])) ?><?php endif; ?></td>
        <td>Da <?= $p3h($p3pick($t, ['trascritto_da_nome', 'trascritto_da', 'operatore_nome'], '-')) ?> <?= $p3h($p3when($p3pick($t, ['recorded_at', 'created_at']))) ?>
          <br>Verifica <?= $p3h($p3pick($t, ['verificata_da_nome', 'verificata_da'], '-')) ?> <?= $p3h($p3when($p3pick($t, ['verificata_at', 'verified_at']))) ?></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
      <?php endif; ?>

      <?php if ($p3Write): ?>
      <details style="margin-top:12px"><summary>Comunicazione / modulo / trascrizione per questo paziente</summary><div class="pma3-body">
        <form method="POST" class="pma3-form"><?php $p3hidden('pma3_comunicazione_save', ['paziente_id' => $p3Pid, 'codice_pma' => $p3pCode]); ?>
          <label>Canale<select name="canale"><?php $p3opts(['RADIO' => 'Radio', 'TELEFONO' => 'Telefono', 'VERBALE' => 'Verbale', 'ALTRO' => 'Altro']); ?></select></label>
          <label>Direzione<select name="direzione"><?php $p3opts(['OUT' => 'In uscita', 'IN' => 'In entrata']); ?></select></label>
          <label>Stato<select name="stato"><?php $p3opts(['APERTA' => 'Aperta', 'DA_RICHIAMARE' => 'Da richiamare', 'CHIUSA' => 'Chiusa']); ?></select></label>
          <label>Priorità<select name="priorita"><?php $p3opts($p3Priorities, 'P2'); ?></select></label>
          <label>Da<input name="da"></label><label>A<input name="a"></label>
          <label>Richiamata (se da richiamare)<input type="datetime-local" name="richiamata_at"></label><label>Oggetto<input name="oggetto" required placeholder="SATURAZIONE, RICHIESTA_EVACUAZIONE, RIFORNIMENTO o testo"></label>
          <label style="grid-column:1/-1">Testo<textarea name="testo" required></textarea></label>
          <button class="btn" type="submit">Registra comunicazione paziente</button>
        </form>
        <form method="POST" class="pma3-form" style="margin-top:14px"><?php $p3hidden('pma3_modulo_issue', ['paziente_id' => $p3Pid, 'codice_pma' => $p3pCode]); ?>
          <label>Tipo modulo<select name="tipo" required><?php $p3opts($p3FormTypes); ?></select></label>
          <label>Quantità<input type="number" min="1" max="200" name="quantita" value="1" required></label>
          <label>Assegnato a<select name="assegnato_a_volunteer_id"><?php $p3people(); ?></select></label>
          <button class="btn btn-secondary" type="submit">Emetti modulo per paziente</button>
        </form>
        <form method="POST" class="pma3-form" style="margin-top:14px"><?php $p3hidden('pma3_trascrizione_save', ['paziente_id' => $p3Pid, 'codice_pma' => $p3pCode]); ?>
          <label>Codice modulo<input name="modulo_codice" required></label>
          <label>Tipo dato<select name="tipo_dato" required><option value="NOTA">Nota</option><option value="VITALI">Vitali</option><option value="ABCDE">ABCDE</option><option value="TRIAGE">Triage</option><option value="FARMACO">Farmaco</option><option value="PROCEDURA">Procedura</option><option value="EVACUAZIONE">Evacuazione</option><option value="ALTRO">Altro</option></select></label><label>Ora clinica sul foglio<input type="datetime-local" name="clinical_at" required></label><label style="grid-column:1/-1">Riepilogo trascritto<textarea name="testo" required></textarea></label>
          <label style="grid-column:1/-1">Discrepanze o illeggibilità<textarea name="note_discrepanze"></textarea></label>
          <button class="btn btn-secondary" type="submit">Salva trascrizione paziente</button>
        </form>
      </div></details>
      <?php endif; ?>
    </div>
  </details>
</section>
<?php endif; ?>
