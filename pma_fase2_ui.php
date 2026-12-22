<?php
/**
 * PMA Fase 2 - UI clinica nella scheda paziente selezionata (staging, non pubblicata).
 *
 * Includibile da pma.php SOLO nel ramo paziente selezionato (dettaglio clinico,
 * gia' negato al viewer in pma.php). Variabili assunte dal contesto chiamante:
 *   $pdo, $eventId, $selectedPaziente, $csrfToken, $canModify, $isClosed,
 *   $volList, $mediciList, $infermieriList, $pma2 (bundle PmaFase2::patientBundle
 *   + catalogo/stock). Forma attesa del bundle e azioni POST: vedi README.md.
 * Nessun dosaggio raccomandato: dose/target sono solo valori decisi e registrati
 * dal clinico. NEWS2/qSOFA sono supporto alla rivalutazione, non diagnosi.
 */
if (empty($selectedPaziente) || !is_array($selectedPaziente)) return;
if (isset($canClinicalRead) && !$canClinicalRead) return; // dettaglio mai al viewer

$pma2 = (isset($pma2) && is_array($pma2)) ? $pma2 : [];
$csrfToken = $csrfToken ?? '';
$volList = (isset($volList) && is_array($volList)) ? $volList : [];
$mediciList = (isset($mediciList) && is_array($mediciList)) ? $mediciList : $volList;
$infermieriList = (isset($infermieriList) && is_array($infermieriList)) ? $infermieriList : $volList;
$pma2Write = !empty($canModify) && empty($isClosed);
$pma2Pid = (int)($selectedPaziente['id'] ?? 0);

/* ---------- helper locali (chiusure: nessuna collisione con pma.php) ---------- */
$pma2h = static function ($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); };
$pma2pick = static function (array $src, array $keys, $default = null) {
    foreach ($keys as $k) { if (isset($src[$k]) && $src[$k] !== '' && $src[$k] !== null) return $src[$k]; }
    return $default;
};
$pma2rows = static function (array $src, array $keys) {
    foreach ($keys as $k) {
        if (!empty($src[$k]) && is_array($src[$k])) {
            $v = $src[$k];
            // riga singola associativa -> normalizza a lista di una riga
            $isList = array_keys($v) === range(0, count($v) - 1);
            return $isList ? $v : [$v];
        }
    }
    return [];
};
$pma2uuid = static function () {
    if (class_exists('PmaFase0') && method_exists('PmaFase0', 'requestId')) return PmaFase0::requestId();
    $d = random_bytes(16); $d[6] = chr((ord($d[6]) & 0x0f) | 0x40); $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
};
$pma2hidden = static function ($action) use ($csrfToken, $pma2Pid, $pma2h, $pma2uuid) {
    echo '<input type="hidden" name="csrf_token" value="' . $pma2h($csrfToken) . '">'
       . '<input type="hidden" name="client_request_id" value="' . $pma2h($pma2uuid()) . '">'
       . '<input type="hidden" name="action" value="' . $pma2h($action) . '">'
       . '<input type="hidden" name="paziente_id" value="' . $pma2Pid . '">';
};
$pma2when = static function ($v) {
    if (!$v) return '-';
    $t = strtotime((string)$v);
    return $t ? date('d/m H:i', $t) : (string)$v;
};
$pma2num = static function ($v) { return ($v === null || $v === '') ? null : (is_numeric($v) ? $v + 0 : null); };
/* Classe di evidenza per valori fuori range: solo evidenza visiva, nessuna indicazione terapeutica. */
$pma2crit = static function ($kind, $v) use ($pma2num) {
    $n = $pma2num($v); if ($n === null) return '';
    $red = false; $amber = false;
    switch ($kind) {
        case 'spo2':  $red = $n < 90;            $amber = $n >= 90 && $n <= 93; break;
        case 'fr':    $red = $n <= 8 || $n >= 30; $amber = ($n >= 9 && $n <= 11) || ($n >= 21 && $n <= 29); break;
        case 'fc':    $red = $n < 40 || $n > 130;  $amber = ($n >= 40 && $n <= 50) || ($n >= 91 && $n <= 130); break;
        case 'pas':   $red = $n <= 90 || $n >= 220; $amber = ($n >= 91 && $n <= 110) || ($n >= 180 && $n < 220); break;
        case 'gcs':   $red = $n <= 8;             $amber = $n >= 9 && $n <= 12; break;
        case 'temp':  $red = $n < 35 || $n >= 39.5; $amber = ($n >= 35 && $n <= 36) || ($n >= 38.1 && $n < 39.5); break;
        case 'glic':  $red = $n < 70 || $n > 300; $amber = $n >= 70 && $n <= 80; break;
        case 'dolore': $red = $n >= 7;            $amber = $n >= 4 && $n < 7; break;
        case 'news2': $red = $n >= 7;             $amber = $n >= 5 && $n < 7; break;
        case 'qsofa': $red = $n >= 2;             $amber = $n == 1; break;
    }
    return $red ? ' pma2-crit' : ($amber ? ' pma2-warn' : '');
};
$pma2people = static function ($list, $selected = null, $emptyLabel = '-- Seleziona --') use ($pma2h) {
    echo '<option value="">' . $pma2h($emptyLabel) . '</option>';
    foreach ((array)$list as $v) {
        if (!is_array($v) || !isset($v['id'])) continue;
        $label = trim(($v['cognome'] ?? '') . ' ' . ($v['nome'] ?? ''));
        if ($label === '') $label = (string)($v['nome_completo'] ?? ('ID ' . $v['id']));
        $spec = trim((string)($v['specializzazione'] ?? ''));
        echo '<option value="' . (int)$v['id'] . '"' . ((int)$selected === (int)$v['id'] ? ' selected' : '') . '>'
           . $pma2h($label . ($spec !== '' ? ' (' . $spec . ')' : '')) . '</option>';
    }
};
$pma2opts = static function (array $opts, $selected = null) use ($pma2h) {
    foreach ($opts as $val => $label) {
        // Chiave sempre = valore inviato (le chiavi numeriche '5'/'1' diventano int in PHP).
        echo '<option value="' . $pma2h($val) . '"' . ((string)$selected === (string)$val ? ' selected' : '') . '>' . $pma2h($label) . '</option>';
    }
};

/* ---------- bundle (alias tollerati, forma canonica in README) ---------- */
$pma2Triage   = $pma2rows($pma2, ['triage', 'triage_history', 'retriage', 'triages']);
$pma2Abcde    = $pma2rows($pma2, ['abcde', 'abcde_assessments', 'assessments', 'valutazioni']);
$pma2Proc     = $pma2rows($pma2, ['procedures', 'procedure', 'interventi']);
$pma2Oxygen   = $pma2rows($pma2, ['oxygen', 'oxygen_therapy', 'ossigeno', 'ventilazione']);
$pma2Drugs    = $pma2rows($pma2, ['drugs', 'medications', 'farmaci', 'drug_administrations', 'prescrizioni_fase2']);
$pma2Catalog  = $pma2rows($pma2, ['catalog', 'drug_catalog', 'catalogo', 'catalogo_farmaci']);
$pma2Stock    = $pma2rows($pma2, ['stock', 'drug_stock', 'stock_farmaci', 'magazzino_farmaci']);
$pma2VulnRows = $pma2rows($pma2, ['vulnerable', 'vulnerability', 'vulnerabilita', 'vulnerabili']);
$pma2Vuln     = $pma2VulnRows ? $pma2VulnRows[0] : [];
$pma2Family   = $pma2rows($pma2, ['family', 'family_contacts', 'familiari', 'contatti']);
$pma2Consent  = $pma2rows($pma2, ['consent', 'consents', 'consenso', 'consensi']);
$pma2Timeline = $pma2rows($pma2, ['timeline', 'events', 'cronologia']);
$pma2Latest   = (isset($pma2['latest']) && is_array($pma2['latest'])) ? $pma2['latest'] : [];
$pma2LastAbcde = $pma2pick($pma2Latest, ['abcde', 'assessment']) ?: ($pma2Abcde ? $pma2Abcde[0] : []);
if (!is_array($pma2LastAbcde)) $pma2LastAbcde = [];
$pma2PrevAbcde = (count($pma2Abcde) > 1 && is_array($pma2Abcde[1])) ? $pma2Abcde[1] : [];
$pma2Next = $pma2pick($pma2, ['next_reassessment_at', 'prossima_rivalutazione_at'])
    ?: ($selectedPaziente['pma_next_reassessment_at'] ?? null);
$pma2NextTs = $pma2Next ? strtotime((string)$pma2Next) : false;
$pma2OverdueMin = ($pma2NextTs && $pma2NextTs < time()) ? (int)round((time() - $pma2NextTs) / 60) : 0;
$pma2O2active = null;
foreach ($pma2Oxygen as $o) {
    if (is_array($o) && empty($pma2pick($o, ['stopped_at', 'ended_at', 'fine_at'])) && strtoupper((string)$pma2pick($o, ['stato', 'status'], 'ATTIVA')) !== 'TERMINATA') { $pma2O2active = $o; break; }
}
$pma2Age = $pma2num($selectedPaziente['eta_presunta'] ?? null);
$pma2IsChild = ($pma2Age !== null && $pma2Age < 16);

/* NEWS2 (scala SpO2 1, adulto) e qSOFA: dal bundle se presenti, altrimenti
   calcolati dai vitali registrati. Solo supporto alla rivalutazione. */
$pma2v = static function (array $r, array $keys) use ($pma2pick, $pma2num) { return $pma2num($pma2pick($r, $keys)); };
$pma2News2 = $pma2num($pma2pick($pma2Latest, ['news2', 'news2_score']) ?? $pma2pick($pma2LastAbcde, ['news2', 'news2_score']));
$pma2Qsofa = $pma2num($pma2pick($pma2Latest, ['qsofa', 'qsofa_score']) ?? $pma2pick($pma2LastAbcde, ['qsofa', 'qsofa_score']));
$pma2ScoreCalc = false;
if ($pma2LastAbcde && !$pma2IsChild && ($pma2News2 === null || $pma2Qsofa === null)) {
    $fr = $pma2v($pma2LastAbcde, ['frequenza_respiratoria', 'fr', 'rr']);
    $spo2 = $pma2v($pma2LastAbcde, ['spo2', 'spo2_o2', 'spo2_aria']);
    $pas = $pma2v($pma2LastAbcde, ['pa_sistolica', 'pas', 'sbp']);
    $fc = $pma2v($pma2LastAbcde, ['frequenza_cardiaca', 'fc', 'hr']);
    $temp = $pma2v($pma2LastAbcde, ['temperatura', 'temp']);
    $gcs = $pma2v($pma2LastAbcde, ['gcs', 'gcs_totale']);
    $avpu = strtoupper((string)$pma2pick($pma2LastAbcde, ['avpu', 'stato_coscienza_avpu'], ''));
    $onO2 = $pma2O2active !== null || !empty($pma2pick($pma2LastAbcde, ['ossigeno_in_corso', 'on_oxygen', 'fio2']));
    if ($pma2News2 === null && $fr !== null && $spo2 !== null && $pas !== null && $fc !== null && $temp !== null && ($gcs !== null || $avpu !== '')) {
        $s = 0;
        $s += ($fr <= 8 || $fr >= 25) ? 3 : (($fr >= 21) ? 2 : (($fr >= 9 && $fr <= 11) ? 1 : 0));
        $s += ($spo2 <= 91) ? 3 : (($spo2 <= 93) ? 2 : (($spo2 <= 95) ? 1 : 0));
        if ($onO2) $s += 2;
        $s += ($pas <= 90 || $pas >= 220) ? 3 : (($pas <= 100) ? 2 : (($pas <= 110) ? 1 : 0));
        $s += ($fc <= 40 || $fc >= 131) ? 3 : (($fc >= 111) ? 2 : ((($fc >= 41 && $fc <= 50) || ($fc >= 91 && $fc <= 110)) ? 1 : 0));
        $s += ((($avpu !== '' && $avpu !== 'ALERT' && $avpu !== 'A') || ($gcs !== null && $gcs < 15)) ? 3 : 0);
        $s += ($temp <= 35.0) ? 3 : (($temp >= 39.1) ? 2 : ((($temp >= 35.1 && $temp <= 36.0) || ($temp >= 38.1 && $temp <= 39.0)) ? 1 : 0));
        $pma2News2 = $s; $pma2ScoreCalc = true;
    }
    if ($pma2Qsofa === null && $fr !== null && $pas !== null && ($gcs !== null || $avpu !== '')) {
        $pma2Qsofa = ($fr >= 22 ? 1 : 0) + ($pas <= 100 ? 1 : 0)
            + ((($gcs !== null && $gcs < 15) || ($avpu !== '' && $avpu !== 'ALERT' && $avpu !== 'A')) ? 1 : 0);
        $pma2ScoreCalc = true;
    }
}
$pma2Risks = [];
if (isset($pma2['risks']) && is_array($pma2['risks'])) {
    foreach ($pma2['risks'] as $r) { $t = is_array($r) ? $pma2pick($r, ['label', 'testo', 'nome']) : $r; if ($t) $pma2Risks[] = (string)$t; }
}
$pma2Allergie = trim((string)($selectedPaziente['allergie'] ?? ''));
?>
<style>
.pma2{--pma2-red:#b91c1c;--pma2-amber:#b45309;--pma2-line:var(--border-color,#d2d2d7)}
.pma2-risk{display:flex;gap:8px;flex-wrap:wrap;padding:12px;border:2px solid var(--pma2-amber);background:#fffbeb;border-radius:12px;margin:14px 0;font-weight:700}
.pma2-risk .pma2-crit{background:var(--pma2-red);color:#fff;border-radius:8px;padding:2px 8px}
.pma2-risk .pma2-warn{background:#fde68a;border-radius:8px;padding:2px 8px}
.pma2-nav{display:flex;gap:8px;overflow-x:auto;padding:4px 0 10px;-webkit-overflow-scrolling:touch}
.pma2-nav a{flex:0 0 auto;min-height:48px;display:inline-flex;align-items:center;padding:10px 16px;border:2px solid var(--pma2-line);border-radius:999px;font-weight:800;color:inherit;text-decoration:none;background:#fff}
.pma2 details{border:1px solid var(--pma2-line);border-radius:14px;margin:0 0 12px;background:#fff}
.pma2 summary{min-height:56px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 14px;font-size:1.05rem;font-weight:900;cursor:pointer}
.pma2 summary .pma2-sub{font-size:.85rem;font-weight:700;color:var(--text-muted,#64748b)}
.pma2-body{padding:0 14px 16px}
.pma2-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px}
.pma2-grid label,.pma2-wide{display:block;font-weight:700;font-size:.85rem}
.pma2 input,.pma2 select,.pma2 textarea{width:100%;min-height:48px;padding:10px 12px;border:1px solid var(--pma2-line);border-radius:10px;font-size:16px;box-sizing:border-box;background:#fafafa;font-family:inherit}
.pma2 textarea{min-height:64px}
.pma2 .btn,.pma2 button{min-height:52px;padding:12px 20px;font-size:1rem;font-weight:800}
.pma2-checks{display:flex;gap:8px;flex-wrap:wrap;margin:8px 0}
.pma2-checks label{display:inline-flex;align-items:center;gap:8px;min-height:48px;padding:8px 14px;border:2px solid var(--pma2-line);border-radius:999px;font-weight:700;cursor:pointer}
.pma2-checks input{width:24px;height:24px;min-height:24px;accent-color:var(--cri-red,#b2040f)}
.pma2-vitals{display:grid;grid-template-columns:repeat(auto-fit,minmax(118px,1fr));gap:8px;margin:10px 0}
.pma2-vital{border:2px solid var(--pma2-line);border-radius:12px;padding:10px;text-align:center}
.pma2-vital b{display:block;font-size:1.5rem;line-height:1.15}
.pma2-vital span{font-size:.75rem;font-weight:800;text-transform:uppercase;color:var(--text-muted,#64748b)}
.pma2-vital.pma2-crit{background:var(--pma2-red);border-color:var(--pma2-red);color:#fff}
.pma2-vital.pma2-crit span{color:#fff}
.pma2-vital.pma2-warn{background:#fef3c7;border-color:var(--pma2-amber)}
.pma2-table{overflow-x:auto;-webkit-overflow-scrolling:touch}
.pma2-table table{width:100%;border-collapse:collapse;font-size:.92rem}
.pma2-table th,.pma2-table td{padding:9px 8px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top;white-space:nowrap}
.pma2-table td.pma2-wrap{white-space:normal;min-width:180px}
.pma2 td.pma2-crit,.pma2 span.pma2-crit{background:var(--pma2-red);color:#fff;font-weight:900;border-radius:6px;padding:1px 7px}
.pma2 td.pma2-warn,.pma2 span.pma2-warn{background:#fde68a;font-weight:900;border-radius:6px;padding:1px 7px}
.pma2-badge{display:inline-block;padding:3px 10px;border-radius:999px;border:2px solid var(--pma2-line);font-weight:800;font-size:.8rem}
.pma2-badge.pma2-ctrl{border-color:#7c2d12;background:#ffedd5}
.pma2-note{font-size:.88rem;color:var(--text-muted,#64748b)}
.pma2-alert{border:2px solid var(--pma2-red);background:#fef2f2;border-radius:12px;padding:12px;font-weight:800;margin:10px 0}
.pma2-abcde{border-left:8px solid var(--cri-red,#b2040f);padding:8px 0 8px 12px;margin:14px 0}
.pma2-abcde h4{margin:0 0 8px;font-size:1.05rem}
.pma2-tl{list-style:none;margin:0;padding:0}
.pma2-tl li{display:flex;gap:12px;padding:10px 0;border-bottom:1px solid #e5e7eb}
.pma2-tl time{flex:0 0 86px;font-weight:900}
.pma2-quick{display:flex;gap:8px;flex-wrap:wrap}
.pma2-quick form{flex:1 1 120px}.pma2-quick button{width:100%}
@media(max-width:640px){.pma2-grid{grid-template-columns:1fr 1fr}.pma2-vitals{grid-template-columns:repeat(3,1fr)}.pma2-vital b{font-size:1.25rem}}
@media(max-width:420px){.pma2-grid{grid-template-columns:1fr}.pma2-vitals{grid-template-columns:repeat(2,1fr)}}
</style>
<section class="pma2" aria-label="Valutazione clinica Fase 2">
<div class="pma2-risk" role="status" aria-label="Striscia rischi">
  <span>Triage <?= $pma2h($selectedPaziente['codice_triage_attuale'] ?? '-') ?></span>
  <span class="<?= $pma2Allergie === '' ? 'pma2-warn' : '' ?>">Allergie: <?= $pma2h($pma2Allergie !== '' ? $pma2Allergie : 'NON REGISTRATE, verificare') ?></span>
  <?php if (!empty($selectedPaziente['is_contaminato']) && empty($selectedPaziente['is_decontaminato'])): ?><span class="pma2-crit">CONTAMINATO</span><?php endif; ?>
  <?php if (($selectedPaziente['identita_stato'] ?? '') === 'IGNOTA'): ?><span class="pma2-warn">Identità ignota</span><?php endif; ?>
  <?php if ($pma2IsChild): ?><span class="pma2-warn">Minore (<?= $pma2h($pma2Age) ?> anni)</span><?php endif; ?>
  <?php if ($pma2News2 !== null): ?><span class="<?= trim($pma2crit('news2', $pma2News2)) ?>">NEWS2 <?= $pma2h($pma2News2) ?></span><?php endif; ?>
  <?php if ($pma2Qsofa !== null): ?><span class="<?= trim($pma2crit('qsofa', $pma2Qsofa)) ?>">qSOFA <?= $pma2h($pma2Qsofa) ?></span><?php endif; ?>
  <?php if ($pma2O2active): ?><span>O2: <?= $pma2h($pma2pick($pma2O2active, ['dispositivo', 'device'], 'in corso')) ?><?= ($f = $pma2pick($pma2O2active, ['flusso_l_min', 'flusso'])) ? ' ' . $pma2h($f) . ' L/min' : '' ?><?= ($f = $pma2pick($pma2O2active, ['fio2'])) ? ' FiO2 ' . $pma2h($f) . '%' : '' ?></span><?php endif; ?>
  <?php foreach ($pma2Risks as $r): ?><span class="pma2-warn"><?= $pma2h($r) ?></span><?php endforeach; ?>
  <span class="<?= $pma2OverdueMin > 0 ? 'pma2-crit' : '' ?>">Prossima rivalutazione: <?= $pma2NextTs ? $pma2h(date('d/m H:i', $pma2NextTs)) . ($pma2OverdueMin > 0 ? ' (scaduta da ' . $pma2OverdueMin . ' min)' : '') : 'non programmata' ?></span>
</div>
<?php if (!$pma2Write): ?><div class="pma2-alert"><?= !empty($isClosed) ? 'Scheda chiusa: Fase 2 in sola lettura. Correzioni solo con addendum o riapertura motivata.' : 'Profilo senza modifica clinica: Fase 2 in sola lettura.' ?></div><?php endif; ?>
<nav class="pma2-nav" aria-label="Sezioni Fase 2">
  <a href="#pma2-triage">Triage</a><a href="#pma2-abcde">ABCDE</a><a href="#pma2-procedure">Procedure</a>
  <a href="#pma2-ossigeno">Ossigeno</a><a href="#pma2-farmaci">Farmaci</a><a href="#pma2-vulnerabili">Vulnerabili</a><a href="#pma2-timeline">Timeline</a>
</nav>

<?php /* ---------------- TRIAGE DOCUMENTATO / RETRIAGE ---------------- */ ?>
<details id="pma2-triage" open>
<summary>Triage documentato / retriage <span class="pma2-sub"><?= count($pma2Triage) ?> registrazioni<?= $pma2Triage ? ' • ultimo ' . $pma2h($pma2when($pma2pick($pma2Triage[0], ['recorded_at', 'created_at', 'ora']))) . ' ' . $pma2h($pma2pick($pma2Triage[0], ['codice_triage', 'codice', 'triage'], '')) : '' ?></span></summary>
<div class="pma2-body">
<?php if ($pma2Triage): ?><div class="pma2-table"><table><thead><tr><th>Ora</th><th>Codice</th><th>Metodo</th><th>Criteri / motivo</th><th>Operatore</th></tr></thead><tbody>
<?php foreach (array_slice($pma2Triage, 0, 10) as $t): if (!is_array($t)) continue; ?>
<tr><td><?= $pma2h($pma2when($pma2pick($t, ['recorded_at', 'created_at', 'ora']))) ?></td>
<td><strong><?= $pma2h($pma2pick($t, ['codice_triage', 'codice', 'triage'], '-')) ?></strong></td>
<td><?= $pma2h($pma2pick($t, ['metodo', 'method'], '-')) ?></td>
<td class="pma2-wrap"><?= $pma2h(trim((string)$pma2pick($t, ['criteri', 'criteri_testo'], '') . ' ' . (string)$pma2pick($t, ['motivo', 'note'], ''))) ?></td>
<td><?= $pma2h($pma2pick($t, ['operatore_nome', 'operatore'], '-')) ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php else: ?><p class="pma2-note">Nessun triage documentato in Fase 2. Il codice corrente resta quello di gate/diario finché non registri un retriage.</p><?php endif; ?>
<?php if ($pma2Write): ?>
<form method="POST" style="margin-top:14px"><?php $pma2hidden('pma2_triage_save'); ?>
<div class="pma2-checks" role="group" aria-label="Codice triage">
<?php foreach (['P1' => 'P1 Rosso', 'P2' => 'P2 Giallo', 'P3' => 'P3 Verde', 'P0' => 'P0 Nero'] as $code => $label): ?>
<label><input type="radio" name="codice_triage" value="<?= $code ?>" required <?= ($selectedPaziente['codice_triage_attuale'] ?? '') === $code ? 'checked' : '' ?>> <?= $label ?></label>
<?php endforeach; ?></div>
<div class="pma2-checks" role="group" aria-label="Criteri osservati">
<?php foreach (['deambulante' => 'Deambula', 'respiro_assente' => 'Respiro assente', 'respiro_difficoltoso' => 'Respiro difficoltoso', 'perfusione_compromessa' => 'Perfusione compromessa', 'emorragia' => 'Emorragia', 'coscienza_alterata' => 'Coscienza alterata', 'dolore_importante' => 'Dolore importante', 'lesione_maggiore' => 'Lesione maggiore'] as $val => $label): ?>
<label><input type="checkbox" name="criteri[]" value="<?= $val ?>"> <?= $label ?></label>
<?php endforeach; ?></div>
<div class="pma2-grid">
<label>Metodo<select name="metodo"><?php $pma2opts(['CLINICO' => 'Valutazione clinica', 'START' => 'START', 'JUMPSTART' => 'JumpSTART (pediatrico)', 'SALT' => 'SALT', 'ALTRO' => 'Altro']); ?></select></label>
<label>Operatore triage *<select name="operatore_id" required><?php $pma2people($volList); ?></select></label>
<label>Ora (vuoto = adesso)<input type="datetime-local" name="recorded_at"></label>
<label>Prossima rivalutazione tra<select name="next_reassessment_min"><?php $pma2opts(['' => 'Non programmare', '5' => '5 min', '15' => '15 min', '30' => '30 min', '60' => '60 min', '120' => '2 ore'], '30'); ?></select></label>
</div>
<label class="pma2-wide">Motivo del codice / cambiamento *<textarea name="motivo" required placeholder="Criterio decisivo, cosa è cambiato rispetto al triage precedente"></textarea></label>
<button class="btn" type="submit">Registra retriage</button>
</form>
<?php endif; ?>
</div></details>

<?php /* ---------------- ABCDE + VITALI / TREND / NEWS2-qSOFA ---------------- */
$pma2VitalDefs = [
    ['label' => 'FR /min', 'kind' => 'fr', 'keys' => ['frequenza_respiratoria', 'fr', 'rr']],
    ['label' => 'SpO2 %', 'kind' => 'spo2', 'keys' => ['spo2', 'spo2_o2', 'spo2_aria']],
    ['label' => 'FC /min', 'kind' => 'fc', 'keys' => ['frequenza_cardiaca', 'fc', 'hr']],
    ['label' => 'PA sis', 'kind' => 'pas', 'keys' => ['pa_sistolica', 'pas', 'sbp']],
    ['label' => 'GCS', 'kind' => 'gcs', 'keys' => ['gcs', 'gcs_totale']],
    ['label' => 'Temp °C', 'kind' => 'temp', 'keys' => ['temperatura', 'temp']],
    ['label' => 'Glicemia', 'kind' => 'glic', 'keys' => ['glicemia']],
    ['label' => 'Dolore 0-10', 'kind' => 'dolore', 'keys' => ['dolore']],
];
?>
<details id="pma2-abcde" open>
<summary>ABCDE e parametri vitali <span class="pma2-sub"><?= count($pma2Abcde) ?> valutazioni<?= $pma2News2 !== null ? ' • NEWS2 ' . $pma2h($pma2News2) : '' ?><?= $pma2Qsofa !== null ? ' • qSOFA ' . $pma2h($pma2Qsofa) : '' ?></span></summary>
<div class="pma2-body">
<?php if ($pma2LastAbcde): ?>
<p class="pma2-note" style="margin:0">Ultima valutazione <?= $pma2h($pma2when($pma2pick($pma2LastAbcde, ['recorded_at', 'created_at']))) ?> • <?= $pma2h($pma2pick($pma2LastAbcde, ['operatore_nome', 'operatore'], '')) ?><?= $pma2ScoreCalc ? ' • NEWS2/qSOFA calcolati dai vitali registrati' : '' ?>. Supporto alla rivalutazione: non sostituisce il giudizio clinico<?= $pma2IsChild ? '; NEWS2 adulto non applicato sotto i 16 anni, usare scala pediatrica locale' : '' ?>.</p>
<div class="pma2-vitals">
<?php foreach ($pma2VitalDefs as $def):
    $cur = $pma2v($pma2LastAbcde, $def['keys']);
    $prev = $pma2PrevAbcde ? $pma2v($pma2PrevAbcde, $def['keys']) : null;
    $trend = '';
    if ($cur !== null && $prev !== null && $cur != $prev) $trend = ' ' . ($cur > $prev ? '▲' : '▼') . ' ' . $pma2h(abs($cur - $prev));
    $extra = '';
    if ($def['kind'] === 'pas') { $dia = $pma2v($pma2LastAbcde, ['pa_diastolica', 'pad', 'dbp']); if ($dia !== null) $extra = '/' . $pma2h($dia); }
    if ($def['kind'] === 'spo2') { $ctx = $pma2pick($pma2LastAbcde, ['spo2_contesto', 'spo2_context']); $extra = $ctx ? ' ' . $pma2h($ctx) : ($pma2O2active ? ' con O2' : ''); }
?>
<div class="pma2-vital<?= $pma2crit($def['kind'], $cur) ?>"><span><?= $pma2h($def['label']) ?></span><b><?= $cur === null ? '-' : $pma2h($cur) . $extra ?></b><span><?= $trend !== '' ? 'trend' . $trend : '&nbsp;' ?></span></div>
<?php endforeach; ?>
<div class="pma2-vital<?= $pma2crit('news2', $pma2News2) ?>"><span>NEWS2</span><b><?= $pma2News2 === null ? '-' : $pma2h($pma2News2) ?></b><span><?= $pma2News2 === null ? 'dati incompleti' : ($pma2News2 >= 7 ? 'fascia alta' : ($pma2News2 >= 5 ? 'fascia media' : 'fascia bassa')) ?></span></div>
<div class="pma2-vital<?= $pma2crit('qsofa', $pma2Qsofa) ?>"><span>qSOFA</span><b><?= $pma2Qsofa === null ? '-' : $pma2h($pma2Qsofa) ?></b><span>FR≥22 · PAS≤100 · GCS&lt;15</span></div>
</div>
<?php if (count($pma2Abcde) > 1): ?><div class="pma2-table"><table><thead><tr><th>Ora</th><th>FR</th><th>SpO2</th><th>FC</th><th>PA</th><th>GCS/AVPU</th><th>Temp</th><th>Glic</th><th>Dolore</th><th>NEWS2</th><th>Note</th></tr></thead><tbody>
<?php foreach (array_slice($pma2Abcde, 0, 8) as $a): if (!is_array($a)) continue;
    $cell = static function ($kind, $val) use ($pma2crit, $pma2h) {
        $cls = trim($pma2crit($kind, $val));
        return '<td>' . ($cls !== '' ? '<span class="' . $cls . '">' . $pma2h($val) . '</span>' : $pma2h($val ?? '-')) . '</td>';
    }; ?>
<tr><td><?= $pma2h($pma2when($pma2pick($a, ['recorded_at', 'created_at']))) ?></td>
<?= $cell('fr', $pma2v($a, ['frequenza_respiratoria', 'fr', 'rr'])) ?><?= $cell('spo2', $pma2v($a, ['spo2', 'spo2_o2', 'spo2_aria'])) ?>
<?= $cell('fc', $pma2v($a, ['frequenza_cardiaca', 'fc', 'hr'])) ?>
<td><?= $pma2h(($pma2v($a, ['pa_sistolica', 'pas']) ?? '-') . '/' . ($pma2v($a, ['pa_diastolica', 'pad']) ?? '-')) ?></td>
<td><?= $pma2h(($pma2v($a, ['gcs', 'gcs_totale']) ?? '-') . ' / ' . $pma2pick($a, ['avpu', 'stato_coscienza_avpu'], '-')) ?></td>
<?= $cell('temp', $pma2v($a, ['temperatura', 'temp'])) ?><?= $cell('glic', $pma2v($a, ['glicemia'])) ?><?= $cell('dolore', $pma2v($a, ['dolore'])) ?>
<?= $cell('news2', $pma2v($a, ['news2', 'news2_score'])) ?>
<td class="pma2-wrap"><?= $pma2h($pma2pick($a, ['note', 'note_evoluzione'], '')) ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php else: ?><p class="pma2-note">Nessuna valutazione ABCDE registrata.</p><?php endif; ?>

<?php if ($pma2Write): ?>
<form method="POST" style="margin-top:14px"><?php $pma2hidden('pma2_abcde_save'); ?>
<div class="pma2-abcde"><h4>A · Vie aeree e rachide cervicale</h4><div class="pma2-grid">
<label>Vie aeree<select name="vie_aeree"><?php $pma2opts(['' => '--', 'PERVIE' => 'Pervie', 'PARZIALMENTE_OSTRUITE' => 'Parzialmente ostruite', 'OSTRUITE' => 'Ostruite', 'PROTETTE' => 'Protette (dispositivo)']); ?></select></label>
<label>Manovre / dispositivi A<input name="manovre_a" placeholder="es. aspirazione, cannula, posizione"></label>
<label>Rachide cervicale<select name="c_spine"><?php $pma2opts(['' => '--', 'NON_INDICATA' => 'Non indicata', 'IMMOBILIZZATO' => 'Immobilizzato', 'DA_VALUTARE' => 'Da valutare']); ?></select></label>
</div></div>
<div class="pma2-abcde"><h4>B · Respiro</h4><div class="pma2-grid">
<label>FR /min<input type="number" inputmode="numeric" min="0" max="80" name="frequenza_respiratoria"></label>
<label>SpO2 %<input type="number" inputmode="numeric" min="0" max="100" name="spo2"></label>
<label>SpO2 rilevata<select name="spo2_contesto"><?php $pma2opts(['ARIA' => 'In aria', 'O2' => 'Con ossigeno']); ?></select></label>
<label>FiO2 % (se O2)<input type="number" inputmode="numeric" min="21" max="100" name="fio2"></label>
<label>EtCO2 mmHg<input type="number" inputmode="decimal" step="0.1" min="0" max="150" name="etco2"></label>
<label>Espansione / auscultazione<input name="valutazione_b" placeholder="es. simmetrica, sibili, MV ridotto dx"></label>
</div></div>
<div class="pma2-abcde"><h4>C · Circolo</h4><div class="pma2-grid">
<label>FC /min<input type="number" inputmode="numeric" min="0" max="300" name="frequenza_cardiaca"></label>
<label>PA sistolica<input type="number" inputmode="numeric" min="20" max="300" name="pa_sistolica"></label>
<label>PA diastolica<input type="number" inputmode="numeric" min="10" max="200" name="pa_diastolica"></label>
<label>Refill capillare sec<input type="number" inputmode="decimal" step="0.5" min="0" max="30" name="refill_sec"></label>
<label>Polsi / cute / ritmo<input name="valutazione_c" placeholder="es. radiale debole, cute fredda, ritmo regolare"></label>
<label>Emorragia<select name="emorragia"><?php $pma2opts(['' => '--', 'ASSENTE' => 'Assente', 'CONTROLLATA' => 'Controllata', 'IN_ATTO' => 'In atto']); ?></select></label>
<label>Accesso vascolare<input name="accesso_vascolare" placeholder="es. 18G avambraccio sx, IO tibiale"></label>
</div></div>
<div class="pma2-abcde"><h4>D · Neurologico</h4><div class="pma2-grid">
<label>Coscienza NEWS2<select name="coscienza_news2"><?php $pma2opts(['' => '--', 'ALERT' => 'Alert', 'CONFUSIONE_NUOVA' => 'Confusione nuova', 'VOCE' => 'Risponde a voce', 'DOLORE' => 'Risponde a dolore', 'NON_RESPONSIVO' => 'Non responsivo']); ?></select></label><label>Scala SpO2 NEWS2<select name="b_spo2_scala"><?php $pma2opts(['1' => 'Scala 1', '2' => 'Scala 2 (target 88-92 prescritto)']); ?></select></label><label>AVPU<select name="avpu"><?php $pma2opts(['Alert' => 'Alert', 'Verbal' => 'Verbal', 'Pain' => 'Pain', 'Unresponsive' => 'Unresponsive']); ?></select></label>
<label>GCS occhi (1-4)<input type="number" inputmode="numeric" min="1" max="4" name="gcs_e" data-pma2-gcs></label>
<label>GCS verbale (1-5)<input type="number" inputmode="numeric" min="1" max="5" name="gcs_v" data-pma2-gcs></label>
<label>GCS motorio (1-6)<input type="number" inputmode="numeric" min="1" max="6" name="gcs_m" data-pma2-gcs></label>
<label>GCS totale <span data-pma2-gcs-total class="pma2-badge">-</span><input type="number" inputmode="numeric" min="3" max="15" name="gcs" placeholder="totale se E/V/M non separati"></label>
<label>Pupille<input name="pupille" placeholder="es. isocoriche reagenti, anisocoria dx"></label>
<label>Glicemia mg/dL<input type="number" inputmode="numeric" min="0" max="1000" name="glicemia"></label>
<label>Dolore 0-10<input type="number" inputmode="numeric" min="0" max="10" name="dolore"></label>
<label>Deficit focali<input name="deficit" placeholder="es. ipostenia arto sup. dx, afasia"></label>
</div></div>
<div class="pma2-abcde"><h4>E · Esposizione e ambiente</h4><div class="pma2-grid">
<label>Temperatura °C<input type="number" inputmode="decimal" step="0.1" min="25" max="45" name="temperatura"></label>
<label>Lesioni / esposizione<input name="valutazione_e" placeholder="es. contusione torace, ustione 10%"></label>
<label>Protezione termica<select name="protezione_termica"><?php $pma2opts(['' => '--', 'COPERTA' => 'Coperta', 'TELO_TERMICO' => 'Telo termico', 'RISCALDAMENTO_ATTIVO' => 'Riscaldamento attivo', 'RAFFREDDAMENTO' => 'Raffreddamento in corso']); ?></select></label>
</div></div>
<label class="pma2-wide">Sintesi ABCDE / cambiamenti *<textarea name="note" required placeholder="Problema principale per lettera, cosa è cambiato, cosa resta da rivalutare"></textarea></label>
<div class="pma2-grid">
<label>Valutatore *<select name="operatore_id" required><?php $pma2people($volList); ?></select></label>
<label>Ora (vuoto = adesso)<input type="datetime-local" name="recorded_at"></label>
<label>Prossima rivalutazione tra<select name="next_reassessment_min"><?php $pma2opts(['' => 'Non programmare', '5' => '5 min', '15' => '15 min', '30' => '30 min', '60' => '60 min', '120' => '2 ore'], '15'); ?></select></label>
</div>
<button class="btn" type="submit">Registra valutazione ABCDE</button>
</form>
<div class="pma2-quick" style="margin-top:12px" aria-label="Riprogramma rivalutazione">
<?php foreach ([5, 15, 30, 60] as $min): ?>
<form method="POST"><?php $pma2hidden('pma2_next_reassessment'); ?><input type="hidden" name="next_reassessment_min" value="<?= $min ?>"><button class="btn btn-secondary" type="submit">Rivaluta tra <?= $min ?> min</button></form>
<?php endforeach; ?></div>
<?php endif; ?>
</div></details>

<?php /* ---------------- PROCEDURE ---------------- */ ?>
<details id="pma2-procedure">
<summary>Procedure <span class="pma2-sub"><?= count($pma2Proc) ?> registrate</span></summary>
<div class="pma2-body">
<?php if ($pma2Proc): ?><div class="pma2-table"><table><thead><tr><th>Ora</th><th>Procedura</th><th>Sede / dettagli</th><th>Esito</th><th>Operatore</th><th>Complicanze</th><?php if ($pma2Write): ?><th>Chiudi</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($pma2Proc as $pr): if (!is_array($pr)) continue;
    $esito = (string)$pma2pick($pr, ['esito', 'stato', 'outcome'], '');
    $open = in_array(strtoupper($esito), ['IN_CORSO', 'PROGRAMMATA', ''], true); ?>
<tr><td><?= $pma2h($pma2when($pma2pick($pr, ['recorded_at', 'started_at', 'created_at']))) ?></td>
<td><strong><?= $pma2h($pma2pick($pr, ['tipo', 'nome', 'procedura'], '-')) ?></strong></td>
<td class="pma2-wrap"><?= $pma2h(trim((string)$pma2pick($pr, ['sede'], '') . ' ' . (string)$pma2pick($pr, ['dettagli', 'note'], ''))) ?></td>
<td><?= $open ? '<span class="pma2-warn">' . $pma2h($esito !== '' ? $esito : 'IN_CORSO') . '</span>' : $pma2h($esito) ?></td>
<td><?= $pma2h($pma2pick($pr, ['operatore_nome', 'operatore'], '-')) ?></td>
<td class="pma2-wrap"><?= $pma2h($pma2pick($pr, ['complicanze'], '')) ?></td>
<?php if ($pma2Write): ?><td><?php if ($open && $pma2pick($pr, ['id'])): ?>
<form method="POST"><?php $pma2hidden('pma2_procedure_close'); ?><input type="hidden" name="procedure_id" value="<?= (int)$pr['id'] ?>">
<select name="esito" required aria-label="Esito procedura"><?php $pma2opts(['RIUSCITA' => 'Riuscita', 'FALLITA' => 'Fallita', 'INTERROTTA' => 'Interrotta', 'NON_PIU_INDICATA' => 'Non più indicata']); ?></select>
<input name="note" placeholder="Note esito"><button class="btn btn-small" type="submit">Chiudi procedura</button></form>
<?php endif; ?></td><?php endif; ?></tr>
<?php endforeach; ?></tbody></table></div><?php else: ?><p class="pma2-note">Nessuna procedura registrata.</p><?php endif; ?>
<?php if ($pma2Write): ?>
<form method="POST" style="margin-top:14px"><?php $pma2hidden('pma2_procedure_save'); ?>
<div class="pma2-grid">
<label>Procedura *<select name="tipo" required><?php $pma2opts(['' => '-- Seleziona --', 'ACCESSO_VENOSO' => 'Accesso venoso periferico', 'ACCESSO_IO' => 'Accesso intraosseo', 'TOURNIQUET' => 'Tourniquet / compressione', 'MEDICAZIONE' => 'Medicazione / bendaggio', 'IMMOBILIZZAZIONE' => 'Immobilizzazione / splint', 'SUTURA' => 'Sutura / chiusura ferita', 'ECG_12' => 'ECG 12 derivazioni', 'RCP' => 'RCP', 'DEFIBRILLAZIONE' => 'Defibrillazione / cardioversione', 'VIA_AEREA_SOVRAGLOTTICA' => 'Via aerea sovraglottica', 'INTUBAZIONE' => 'Intubazione tracheale', 'DRENAGGIO' => 'Drenaggio toracico', 'CATETERE' => 'Catetere vescicale', 'SONDINO' => 'Sondino naso-gastrico', 'ECOGRAFIA' => 'Ecografia point-of-care', 'ALTRO' => 'Altro (specificare nei dettagli)']); ?></select></label>
<label>Esito<select name="esito"><?php $pma2opts(['RIUSCITA' => 'Riuscita', 'IN_CORSO' => 'In corso', 'FALLITA' => 'Fallita', 'INTERROTTA' => 'Interrotta']); ?></select></label>
<label>Sede<input name="sede" placeholder="es. avambraccio sx, tibia dx"></label>
<label>Operatore *<select name="operatore_id" required><?php $pma2people($volList); ?></select></label>
<label>Assistente<select name="assistente_id"><?php $pma2people($volList, null, '-- Nessuno --'); ?></select></label>
<label>Ora (vuoto = adesso)<input type="datetime-local" name="recorded_at"></label>
</div>
<label class="pma2-wide">Dettagli (materiale, calibro, tentativi, risposta)<textarea name="dettagli"></textarea></label>
<label class="pma2-wide">Complicanze (vuoto se nessuna)<textarea name="complicanze"></textarea></label>
<button class="btn" type="submit">Registra procedura</button>
</form>
<?php endif; ?>
</div></details>

<?php /* ---------------- OSSIGENO / VENTILAZIONE ---------------- */ ?>
<details id="pma2-ossigeno"<?= $pma2O2active ? ' open' : '' ?>>
<summary>Ossigeno e ventilazione <span class="pma2-sub"><?= $pma2O2active ? 'in corso: ' . $pma2h($pma2pick($pma2O2active, ['dispositivo', 'device'], '')) . ' da ' . $pma2h($pma2when($pma2pick($pma2O2active, ['started_at', 'recorded_at', 'inizio_at']))) : 'nessuna terapia in corso' ?></span></summary>
<div class="pma2-body">
<?php if ($pma2Oxygen): ?><div class="pma2-table"><table><thead><tr><th>Inizio</th><th>Dispositivo</th><th>Flusso / FiO2 / PEEP</th><th>Target prescritto</th><th>Fine</th><th>Operatore</th><?php if ($pma2Write): ?><th></th><?php endif; ?></tr></thead><tbody>
<?php foreach ($pma2Oxygen as $o): if (!is_array($o)) continue;
    $stopped = $pma2pick($o, ['stopped_at', 'ended_at', 'fine_at']); ?>
<tr><td><?= $pma2h($pma2when($pma2pick($o, ['started_at', 'recorded_at', 'inizio_at']))) ?></td>
<td><strong><?= $pma2h($pma2pick($o, ['dispositivo', 'device'], '-')) ?></strong><?= $stopped ? '' : ' <span class="pma2-warn">IN CORSO</span>' ?></td>
<td><?= $pma2h(trim(($pma2pick($o, ['flusso_l_min', 'flusso']) ? $pma2pick($o, ['flusso_l_min', 'flusso']) . ' L/min ' : '') . ($pma2pick($o, ['fio2']) ? 'FiO2 ' . $pma2pick($o, ['fio2']) . '% ' : '') . ($pma2pick($o, ['peep']) ? 'PEEP ' . $pma2pick($o, ['peep']) : ''))) ?></td>
<td><?= $pma2h($pma2pick($o, ['target_spo2', 'target'], '-')) ?></td>
<td><?= $stopped ? $pma2h($pma2when($stopped)) : '-' ?></td>
<td><?= $pma2h($pma2pick($o, ['operatore_nome', 'operatore'], '-')) ?></td>
<?php if ($pma2Write): ?><td><?php if (!$stopped && $pma2pick($o, ['id'])): ?>
<form method="POST"><?php $pma2hidden('pma2_oxygen_stop'); ?><input type="hidden" name="oxygen_id" value="<?= (int)$o['id'] ?>">
<input name="motivo" placeholder="Motivo stop / cambio" required><button class="btn btn-small" type="submit">Termina / cambia</button></form>
<?php endif; ?></td><?php endif; ?></tr>
<?php endforeach; ?></tbody></table></div><?php else: ?><p class="pma2-note">Nessuna ossigenoterapia registrata. Se il paziente è in aria, resta implicito dalle valutazioni ABCDE.</p><?php endif; ?>
<?php if ($pma2Write): ?>
<form method="POST" style="margin-top:14px"><?php $pma2hidden('pma2_oxygen_save'); ?>
<div class="pma2-grid">
<label>Dispositivo *<select name="dispositivo" required><?php $pma2opts(['' => '-- Seleziona --', 'CANNULA_NASALE' => 'Cannula nasale', 'MASCHERA_SEMPLICE' => 'Maschera semplice', 'MASCHERA_VENTURI' => 'Maschera Venturi', 'MASCHERA_RESERVOIR' => 'Maschera con reservoir', 'CPAP_NIV' => 'CPAP / NIV', 'BVM' => 'Pallone autoespandibile (BVM)', 'VENTILATORE' => 'Ventilatore', 'TRACHEOSTOMIA' => 'Tracheostomia', 'ALTRO' => 'Altro']); ?></select></label>
<label>Flusso L/min<input type="number" inputmode="decimal" step="0.5" min="0" max="60" name="flusso_l_min"></label>
<label>FiO2 %<input type="number" inputmode="numeric" min="21" max="100" name="fio2"></label>
<label>PEEP cmH2O<input type="number" inputmode="decimal" step="0.5" min="0" max="25" name="peep"></label>
<label>Target SpO2 prescritto dal medico<input name="target_spo2" placeholder="solo se indicato dal medico, es. 88-92%"></label>
<label>Operatore *<select name="operatore_id" required><?php $pma2people($volList); ?></select></label>
<label>Ora inizio (vuoto = adesso)<input type="datetime-local" name="recorded_at"></label>
</div>
<label class="pma2-wide">Note (risposta, tolleranza, motivo cambio)<textarea name="note"></textarea></label>
<button class="btn" type="submit">Avvia / registra ossigeno</button>
<p class="pma2-note">Un nuovo avvio chiude la terapia precedente lato server (una sola attiva per paziente).</p>
</form>
<?php endif; ?>
</div></details>

<?php /* ---------------- FARMACI: CATALOGO / STOCK / STUPEFACENTI ---------------- */
$pma2PendingDrugs = 0; $pma2ControlledPending = 0;
foreach ($pma2Drugs as $d) {
    if (!is_array($d)) continue;
    if (in_array(strtoupper((string)$pma2pick($d, ['stato', 'status'], '')), ['DA_SOMMINISTRARE', 'PRESCRITTO', 'PENDING'], true)) {
        $pma2PendingDrugs++;
        if (!empty($pma2pick($d, ['stupefacente', 'controlled', 'is_controlled']))) $pma2ControlledPending++;
    }
}
$pma2StockByCatalog = [];
foreach ($pma2Stock as $s) { if (is_array($s)) $pma2StockByCatalog[(int)$pma2pick($s, ['catalog_id', 'drug_catalog_id', 'farmaco_catalogo_id'], 0)] = $s; }
?>
<details id="pma2-farmaci"<?= $pma2PendingDrugs ? ' open' : '' ?>>
<summary>Farmaci, catalogo e stock <span class="pma2-sub"><?= $pma2PendingDrugs ?> da somministrare<?= $pma2ControlledPending ? ' • ' . $pma2ControlledPending . ' stupefacenti (doppio controllo)' : '' ?> • catalogo <?= count($pma2Catalog) ?></span></summary>
<div class="pma2-body">
<?php if ($pma2Allergie === ''): ?><div class="pma2-alert">Allergie NON registrate: verificarle prima di prescrivere o somministrare.</div>
<?php else: ?><div class="pma2-alert">Allergie registrate: <?= $pma2h($pma2Allergie) ?></div><?php endif; ?>
<?php if ($pma2Drugs): ?><div class="pma2-table"><table><thead><tr><th>Prescritto</th><th>Farmaco / dose decisa dal medico / via</th><th>Medico</th><th>Stato</th><th>Somministrazione</th><?php if ($pma2Write): ?><th>Somministra</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($pma2Drugs as $d): if (!is_array($d)) continue;
    $stato = strtoupper((string)$pma2pick($d, ['stato', 'status'], ''));
    $pending = in_array($stato, ['DA_SOMMINISTRARE', 'PRESCRITTO', 'PENDING'], true);
    $controlled = !empty($pma2pick($d, ['stupefacente', 'controlled', 'is_controlled'])); ?>
<tr><td><?= $pma2h($pma2when($pma2pick($d, ['prescribed_at', 'data_ora_prescrizione', 'recorded_at', 'created_at']))) ?></td>
<td class="pma2-wrap"><strong><?= $pma2h($pma2pick($d, ['farmaco', 'nome', 'drug_name'], '-')) ?></strong><?= $controlled ? ' <span class="pma2-badge pma2-ctrl">STUPEFACENTE</span>' : '' ?><br>
<?= $pma2h($pma2pick($d, ['dose_prescritta', 'dose'], '')) ?> · <?= $pma2h($pma2pick($d, ['via', 'via_somministrazione'], '')) ?>
<?= $pma2pick($d, ['indicazione']) ? '<br><span class="pma2-note">' . $pma2h($pma2pick($d, ['indicazione'])) . '</span>' : '' ?></td>
<td><?= $pma2h($pma2pick($d, ['medico_nome', 'medico'], '-')) ?></td>
<td><?= $pending ? '<span class="pma2-warn">' . $pma2h($stato) . '</span>' : $pma2h($stato !== '' ? $stato : '-') ?></td>
<td class="pma2-wrap"><?= $pma2pick($d, ['administered_at', 'data_ora_somministrazione']) ? $pma2h($pma2when($pma2pick($d, ['administered_at', 'data_ora_somministrazione']))) . ' · ' . $pma2h($pma2pick($d, ['somministratore_nome', 'somministrata_da_nome'], '')) . ($pma2pick($d, ['lotto']) ? ' · lotto ' . $pma2h($pma2pick($d, ['lotto'])) : '') : '-' ?></td>
<?php if ($pma2Write): ?><td class="pma2-wrap"><?php if ($pending && $pma2pick($d, ['id'])): ?>
<form method="POST"><?php $pma2hidden('pma2_drug_administer'); ?><input type="hidden" name="prescrizione_id" value="<?= (int)$d['id'] ?>">
<label>Somministratore *<select name="somministratore_id" required><?php $pma2people($infermieriList); ?></select></label>
<label>Dose somministrata *<input name="dose_somministrata" required value="<?= $pma2h($pma2pick($d, ['dose_prescritta', 'dose'], '')) ?>"></label>
<label>Via *<input name="via" required value="<?= $pma2h($pma2pick($d, ['via', 'via_somministrazione'], '')) ?>"></label>
<label>Lotto<input name="lotto"></label><label>Scadenza<input type="date" name="scadenza"></label>
<label>Riga stock/lotto<select name="stock_id"><option value="">-- Nessuno / fuori stock --</option><?php foreach($pma2Stock as $st): ?><option value="<?= (int)($st['id']??0) ?>"><?= $pma2h(($st['nome']??'').' lotto '.($st['lotto']??'-').' giacenza '.($st['quantita']??'-')) ?></option><?php endforeach; ?></select></label><label>Quantità da stock<input type="number" inputmode="decimal" step="any" min="0" name="quantita_usata" placeholder="es. 1"></label>
<label>Unità<input name="unita" placeholder="fiala / compressa / ml"></label>
<?php if ($controlled): ?><label>Doppio controllo (secondo sanitario) *<select name="doppio_controllo_id" required><?php $pma2people($volList); ?></select></label>
<label>Registro stupefacenti pagina/riga *<input name="registro_stupefacenti_ref" required></label><label>Quantità scartata / residua<input type="number" inputmode="decimal" step="any" min="0" name="quantita_scarto" placeholder="0 se nessuna"></label>
<label>Testimone scarto<select name="testimone_scarto_id"><?php $pma2people($volList, null, '-- Se scarto > 0 --'); ?></select></label><?php endif; ?>
<label>Ora (vuoto = adesso)<input type="datetime-local" name="recorded_at"></label>
<label class="pma2-checks"><span><input type="checkbox" name="allergie_verificate" value="1" required> Allergie verificate</span></label>
<button class="btn" type="submit">Registra somministrazione</button></form>
<?php endif; ?></td><?php endif; ?></tr>
<?php endforeach; ?></tbody></table></div><?php else: ?><p class="pma2-note">Nessuna prescrizione Fase 2. Le prescrizioni Fase 0 restano nella tab Terapie finché il backend non le unifica nel bundle.</p><?php endif; ?>

<?php if ($pma2Write): ?>
<form method="POST" style="margin-top:14px"><?php $pma2hidden('pma2_drug_prescribe'); ?>
<div class="pma2-grid">
<label>Farmaco da catalogo<select name="drug_catalog_id"><option value="">-- Fuori catalogo (nome libero sotto) --</option>
<?php foreach ($pma2Catalog as $c): if (!is_array($c) || !$pma2pick($c, ['id'])) continue;
    $st = $pma2StockByCatalog[(int)$c['id']] ?? null;
    $qty = $st ? $pma2pick($st, ['quantita', 'qty', 'disponibile']) : $pma2pick($c, ['stock', 'quantita_stock']);
    $ctrl = !empty($pma2pick($c, ['stupefacente', 'controlled', 'is_controlled'])); ?>
<option value="<?= (int)$c['id'] ?>"><?= $pma2h($pma2pick($c, ['nome', 'farmaco', 'name'], 'ID ' . $c['id'])) ?><?= $pma2pick($c, ['concentrazione', 'forma']) ? ' · ' . $pma2h($pma2pick($c, ['concentrazione', 'forma'])) : '' ?><?= $ctrl ? ' · STUPEFACENTE' : '' ?><?= $qty !== null ? ' · stock ' . $pma2h($qty) : '' ?></option>
<?php endforeach; ?></select></label>
<label>Nome libero (se fuori catalogo)<input name="farmaco_nome" placeholder="nome e concentrazione"></label>
<label>Dose decisa dal medico *<input name="dose_prescritta" required placeholder="dose e unità, decise dal medico"></label>
<label>Via *<select name="via" required><?php $pma2opts(['' => '--', 'EV' => 'EV', 'IM' => 'IM', 'SC' => 'SC', 'OS' => 'Orale', 'SL' => 'Sublinguale', 'IN' => 'Intranasale', 'INALATORIA' => 'Inalatoria / nebulizzata', 'IO' => 'Intraossea', 'RETTALE' => 'Rettale', 'TOPICA' => 'Topica', 'ALTRO' => 'Altro']); ?></select></label>
<label>Medico prescrivente *<select name="medico_id" required><?php $pma2people($mediciList); ?></select></label>
<label>Ora (vuoto = adesso)<input type="datetime-local" name="recorded_at"></label>
</div>
<label class="pma2-wide">Indicazione<textarea name="indicazione" placeholder="motivo clinico della prescrizione"></textarea></label>
<div class="pma2-checks"><label><input type="checkbox" name="allergie_verificate" value="1" required> Allergie verificate prima della prescrizione</label></div>
<button class="btn" type="submit">Registra prescrizione</button>
<p class="pma2-note">Nessun dosaggio è proposto dal sistema: dose, via e indicazione sono decisione del medico prescrivente.</p>
</form>
<?php endif; ?>

<details style="margin-top:14px"><summary>Stock farmaci e stupefacenti <span class="pma2-sub"><?= count($pma2Stock) ?> voci</span></summary><div class="pma2-body">
<?php if ($pma2Stock): ?><div class="pma2-table"><table><thead><tr><th>Farmaco</th><th>Disponibile</th><th>Lotto / scadenza</th><th>Note</th></tr></thead><tbody>
<?php foreach ($pma2Stock as $s): if (!is_array($s)) continue;
    $qty = $pma2num($pma2pick($s, ['quantita', 'qty', 'disponibile']));
    $min = $pma2num($pma2pick($s, ['quantita_minima', 'soglia_minima', 'min_qty']));
    $ctrl = !empty($pma2pick($s, ['stupefacente', 'controlled', 'is_controlled'])); ?>
<tr><td><strong><?= $pma2h($pma2pick($s, ['nome', 'farmaco', 'drug_name'], '-')) ?></strong><?= $ctrl ? ' <span class="pma2-badge pma2-ctrl">STUPEFACENTE</span>' : '' ?></td>
<td><?= $qty === null ? '-' : (($qty <= 0 || ($min !== null && $qty <= $min)) ? '<span class="pma2-crit">' . $pma2h($qty) . ' ' . $pma2h($pma2pick($s, ['unita'], '')) . '</span>' : $pma2h($qty) . ' ' . $pma2h($pma2pick($s, ['unita'], ''))) ?></td>
<td><?= $pma2h(trim((string)$pma2pick($s, ['lotto'], '') . ' ' . (string)$pma2pick($s, ['scadenza', 'expiry'], ''))) ?></td>
<td class="pma2-wrap"><?= $pma2h($pma2pick($s, ['note'], '')) ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php else: ?><p class="pma2-note">Stock non fornito nel bundle: la somministrazione resta registrabile, lo scarico va riconciliato dal responsabile.</p><?php endif; ?>
<?php if($pma2Write && class_exists('PmaFase0') && PmaFase0::isManager()): ?>
<details style="margin-top:12px"><summary>Configura catalogo e dichiara stock PMA (responsabile)</summary><div class="pma2-body">
<form method="POST"><?php $pma2hidden('pma2_catalogo_save'); ?><div class="pma2-grid">
<label>Codice *<input name="codice" required></label><label>Nome farmaco *<input name="nome" required></label>
<label>Principio attivo<input name="principio_attivo"></label><label>Concentrazione<input name="concentrazione_testo"></label>
<label>Forma<input name="forma"></label><label>Unità stock *<input name="unita" required placeholder="fiala"></label>
<label>Vie ammesse (virgola)<input name="vie_ammesse" placeholder="EV,IM"></label><label>Allergeni dichiarati<input name="allergeni_testo"></label>
<label>Ambito<select name="scope"><option value="EVENTO">Evento</option><option value="COMITATO">Comitato</option></select></label></div>
<div class="pma2-checks"><label><input type="checkbox" name="is_critico" value="1"> Critico</label><label><input type="checkbox" name="is_stupefacente" value="1"> Stupefacente</label><label><input type="checkbox" name="richiede_stock" value="1"> Stock obbligatorio</label></div>
<button class="btn btn-secondary" type="submit">Salva catalogo (nessun dosaggio proposto)</button></form>
<form method="POST" style="margin-top:14px"><?php $pma2hidden('pma2_stock_dichiara'); ?><div class="pma2-grid">
<label>Farmaco catalogo *<select name="catalogo_id" required><option value="">--</option><?php foreach($pma2Catalog as $c): ?><option value="<?= (int)$c['id'] ?>"><?= $pma2h($c['nome']??'') ?></option><?php endforeach; ?></select></label>
<label>Quantità dichiarata *<input type="number" step="any" min="0" name="quantita_dichiarata" required></label>
<label>Lotto<input name="lotto"></label><label>Scadenza<input type="date" name="scadenza"></label>
<label>Soglia minima<input type="number" step="any" min="0" name="soglia_minima"></label>
<label>Fonte<select name="fonte"><option value="DOTAZIONE_PMA">Dotazione PMA</option><option value="MAGAZZINO_COMITATO">Magazzino comitato (dichiarato)</option><option value="FORNITURA_EVENTO">Fornitura evento</option><option value="ALTRO">Altro</option></select></label>
<label>Testimone stupefacenti<select name="testimone_volunteer_id"><?php $pma2people($volList,null,'-- Se stupefacente --'); ?></select></label>
<label>Registro stupefacenti pagina/riga<input name="registro_stupefacenti_ref"></label></div>
<button class="btn btn-secondary" type="submit">Dichiara stock separato PMA</button>
<p class="pma2-note">Registro PMA separato dichiarato: nessuno scarico automatico dal magazzino generale.</p></form>
</div></details><?php endif; ?>
<?php if ($pma2Write): ?>
<form method="POST" style="margin-top:12px"><?php $pma2hidden('pma2_stock_movement'); ?>
<div class="pma2-grid">
<label>Farmaco catalogo *<select name="drug_catalog_id" required><option value="">-- Seleziona --</option>
<?php foreach ($pma2Catalog as $c): if (!is_array($c) || !$pma2pick($c, ['id'])) continue; ?>
<option value="<?= (int)$c['id'] ?>"><?= $pma2h($pma2pick($c, ['nome', 'farmaco', 'name'], 'ID ' . $c['id'])) ?><?= !empty($pma2pick($c, ['stupefacente', 'controlled'])) ? ' · STUPEFACENTE' : '' ?></option>
<?php endforeach; ?></select></label>
<label>Movimento *<select name="tipo_movimento" required><?php $pma2opts(['CARICO' => 'Carico', 'SCARICO' => 'Scarico', 'SCARTO' => 'Scarto / residuo stupefacente', 'RETTIFICA' => 'Rettifica inventario']); ?></select></label>
<label>Quantità *<input type="number" inputmode="decimal" step="any" name="quantita" required></label>
<label>Unità<input name="unita" placeholder="fiala / compressa / ml"></label>
<label>Lotto<input name="lotto"></label><label>Scadenza<input type="date" name="scadenza"></label>
<label>Operatore *<select name="operatore_id" required><?php $pma2people($volList); ?></select></label>
<label>Registro stupefacenti pagina/riga<input name="registro_stupefacenti_ref"></label><label>Testimone (obbligatorio per scarto stupefacenti)<select name="testimone_id"><?php $pma2people($volList, null, '-- Nessuno --'); ?></select></label>
</div>
<label class="pma2-wide">Motivo *<textarea name="motivo" required></textarea></label>
<button class="btn btn-secondary" type="submit">Registra movimento stock</button>
</form>
<?php endif; ?>
</div></details>
</div></details>

<?php /* ---------------- VULNERABILI / FAMILIARI / CONSENSO ---------------- */
$pma2VulnFlags = ['minore' => 'Minore', 'anziano_fragile' => 'Anziano fragile', 'gravidanza' => 'Gravidanza',
    'disabilita' => 'Disabilità', 'barriera_linguistica' => 'Barriera linguistica', 'salute_mentale' => 'Salute mentale',
    'senza_dimora' => 'Senza dimora', 'vittima_violenza' => 'Possibile vittima di violenza', 'dipendenze' => 'Dipendenze',
    'isolamento' => 'Isolamento sociale', 'altro' => 'Altra vulnerabilità'];
$pma2ActiveFlags = [];
foreach ($pma2VulnFlags as $k => $label) { if (!empty($pma2Vuln[$k])) $pma2ActiveFlags[] = $label; }
if (!empty($pma2Vuln['flags']) && is_array($pma2Vuln['flags'])) {
    foreach ($pma2Vuln['flags'] as $f) { if (isset($pma2VulnFlags[$f])) $pma2ActiveFlags[] = $pma2VulnFlags[$f]; }
}
$pma2ActiveFlags = array_values(array_unique($pma2ActiveFlags));
?>
<details id="pma2-vulnerabili"<?= $pma2ActiveFlags ? ' open' : '' ?>>
<summary>Vulnerabilità, familiari e consenso <span class="pma2-sub"><?= $pma2ActiveFlags ? $pma2h(implode(' · ', $pma2ActiveFlags)) : 'nessuna vulnerabilità registrata' ?> • familiari <?= count($pma2Family) ?> • consensi <?= count($pma2Consent) ?></span></summary>
<div class="pma2-body">
<?php if ($pma2Vuln): ?><p style="margin-top:0">
<?php foreach ($pma2ActiveFlags as $f): ?><span class="pma2-badge pma2-ctrl"><?= $pma2h($f) ?></span> <?php endforeach; ?>
<?= $pma2pick($pma2Vuln, ['lingua']) ? '<br>Lingua: <strong>' . $pma2h($pma2pick($pma2Vuln, ['lingua'])) . '</strong>' : '' ?>
<?= $pma2pick($pma2Vuln, ['interprete']) ? ' · Interprete: ' . $pma2h($pma2pick($pma2Vuln, ['interprete'])) : '' ?>
<?= $pma2pick($pma2Vuln, ['ausili']) ? '<br>Ausili: ' . $pma2h($pma2pick($pma2Vuln, ['ausili'])) : '' ?>
<?= $pma2pick($pma2Vuln, ['segnalazione_a', 'safeguarding_a']) ? '<br>Segnalazione safeguarding a: <strong>' . $pma2h($pma2pick($pma2Vuln, ['segnalazione_a', 'safeguarding_a'])) . '</strong>' : '' ?>
<?= $pma2pick($pma2Vuln, ['note']) ? '<br>' . $pma2h($pma2pick($pma2Vuln, ['note'])) : '' ?></p><?php endif; ?>
<?php if ($pma2Write): ?>
<form method="POST"><?php $pma2hidden('pma2_vulnerable_save'); ?>
<div class="pma2-checks" role="group" aria-label="Vulnerabilità">
<?php foreach ($pma2VulnFlags as $k => $label): ?>
<label><input type="checkbox" name="flags[]" value="<?= $k ?>" <?= in_array($label, $pma2ActiveFlags, true) ? 'checked' : '' ?>> <?= $label ?></label>
<?php endforeach; ?></div>
<div class="pma2-grid">
<label>Lingua parlata<input name="lingua" value="<?= $pma2h($pma2pick($pma2Vuln, ['lingua'], '')) ?>"></label>
<label>Interprete / mediatore<input name="interprete" value="<?= $pma2h($pma2pick($pma2Vuln, ['interprete'], '')) ?>" placeholder="nome o servizio"></label>
<label>Ausili presenti<input name="ausili" value="<?= $pma2h($pma2pick($pma2Vuln, ['ausili'], '')) ?>" placeholder="occhiali, protesi acustica, carrozzina"></label>
<label>Accompagnatore presente<select name="accompagnatore_presente"><?php $pma2opts(['' => '--', '1' => 'Sì', '0' => 'No'], isset($pma2Vuln['accompagnatore_presente']) ? (string)(int)$pma2Vuln['accompagnatore_presente'] : ''); ?></select></label>
<label>Segnalazione safeguarding a<input name="segnalazione_a" value="<?= $pma2h($pma2pick($pma2Vuln, ['segnalazione_a', 'safeguarding_a'], '')) ?>" placeholder="responsabile / autorità, se avvenuta"></label>
<label>Operatore *<select name="operatore_id" required><?php $pma2people($volList); ?></select></label>
</div>
<label class="pma2-wide">Note vulnerabilità (bisogni concreti, non etichette)<textarea name="note"><?= $pma2h($pma2pick($pma2Vuln, ['note'], '')) ?></textarea></label>
<button class="btn" type="submit">Salva vulnerabilità</button>
</form>
<?php endif; ?>

<h4 style="margin:20px 0 8px">Familiari e contatti</h4>
<?php if ($pma2Family): ?><div class="pma2-table"><table><thead><tr><th>Nome</th><th>Relazione</th><th>Telefono</th><th>Presente / informato</th><th>Note</th><?php if ($pma2Write): ?><th>Aggiorna</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($pma2Family as $fam): if (!is_array($fam)) continue; ?>
<tr><td><strong><?= $pma2h($pma2pick($fam, ['nome', 'nominativo'], '-')) ?></strong></td>
<td><?= $pma2h($pma2pick($fam, ['relazione', 'rapporto'], '-')) ?></td>
<td><?= $pma2h($pma2pick($fam, ['telefono', 'cellulare'], '-')) ?></td>
<td><?= !empty($pma2pick($fam, ['presente'])) ? 'Presente' : 'Non presente' ?> · <?= $pma2h($pma2pick($fam, ['stato_informazione', 'informato_stato'], 'da informare')) ?><?= $pma2pick($fam, ['informato_at']) ? ' ' . $pma2h($pma2when($pma2pick($fam, ['informato_at']))) : '' ?></td>
<td class="pma2-wrap"><?= $pma2h($pma2pick($fam, ['note'], '')) ?></td>
<?php if ($pma2Write): ?><td><?php if ($pma2pick($fam, ['id'])): ?>
<form method="POST"><?php $pma2hidden('pma2_family_update'); ?><input type="hidden" name="family_id" value="<?= (int)$fam['id'] ?>">
<select name="stato_informazione" required aria-label="Stato informazione"><?php $pma2opts(['DA_INFORMARE' => 'Da informare', 'INFORMATO' => 'Informato', 'NON_RAGGIUNGIBILE' => 'Non raggiungibile', 'IN_ARRIVO' => 'In arrivo'], $pma2pick($fam, ['stato_informazione', 'informato_stato'])); ?></select>
<label class="pma2-checks"><span><input type="checkbox" name="presente" value="1" <?= !empty($pma2pick($fam, ['presente'])) ? 'checked' : '' ?>> Presente</span></label>
<button class="btn btn-small" type="submit">Aggiorna</button></form><?php endif; ?></td><?php endif; ?></tr>
<?php endforeach; ?></tbody></table></div><?php else: ?><p class="pma2-note">Nessun familiare o contatto registrato.</p><?php endif; ?>
<?php if ($pma2Write): ?>
<form method="POST" style="margin-top:12px"><?php $pma2hidden('pma2_family_save'); ?>
<div class="pma2-grid">
<label>Nome familiare *<input name="nome" required></label>
<label>Relazione *<input name="relazione" required placeholder="coniuge, figlio, tutore..."></label>
<label>Telefono<input type="tel" inputmode="tel" name="telefono"></label>
<label>Stato informazione<select name="stato_informazione"><?php $pma2opts(['DA_INFORMARE' => 'Da informare', 'INFORMATO' => 'Informato', 'NON_RAGGIUNGIBILE' => 'Non raggiungibile', 'IN_ARRIVO' => 'In arrivo']); ?></select></label>
<label>Operatore *<select name="operatore_id" required><?php $pma2people($volList); ?></select></label>
</div>
<div class="pma2-checks"><label><input type="checkbox" name="presente" value="1"> Presente in PMA</label></div>
<label class="pma2-wide">Note<textarea name="note"></textarea></label>
<button class="btn" type="submit">Aggiungi familiare / contatto</button>
</form>
<?php endif; ?>

<h4 style="margin:20px 0 8px">Consenso e rifiuto</h4>
<?php if ($pma2Consent): ?><div class="pma2-table"><table><thead><tr><th>Ora</th><th>Tipo</th><th>Stato</th><th>Da chi</th><th>Testimone / medico</th><th>Note</th></tr></thead><tbody>
<?php foreach ($pma2Consent as $c): if (!is_array($c)) continue;
    $statoC = strtoupper((string)$pma2pick($c, ['stato', 'status'], '')); ?>
<tr><td><?= $pma2h($pma2when($pma2pick($c, ['recorded_at', 'created_at']))) ?></td>
<td><?= $pma2h($pma2pick($c, ['tipo', 'type'], '-')) ?></td>
<td><?= $statoC === 'RIFIUTATO' ? '<span class="pma2-crit">RIFIUTATO</span>' : $pma2h($statoC !== '' ? $statoC : '-') ?></td>
<td><?= $pma2h($pma2pick($c, ['da_chi', 'soggetto'], '-')) ?></td>
<td><?= $pma2h(trim((string)$pma2pick($c, ['testimone_nome', 'testimone'], '') . ' ' . (string)$pma2pick($c, ['medico_nome', 'medico'], ''))) ?></td>
<td class="pma2-wrap"><?= $pma2h($pma2pick($c, ['note'], '')) ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php else: ?><p class="pma2-note">Nessun consenso o rifiuto documentato.</p><?php endif; ?>
<?php if ($pma2Write): ?>
<form method="POST" style="margin-top:12px"><?php $pma2hidden('pma2_consent_save'); ?>
<div class="pma2-grid">
<label>Tipo *<select name="tipo" required><?php $pma2opts(['TRATTAMENTO' => 'Trattamento', 'TRASPORTO' => 'Trasporto / evacuazione', 'RIFIUTO' => 'Rifiuto trattamento o trasporto', 'MINORE_TUTORE' => 'Consenso tutore per minore', 'DATI_FOTO' => 'Dati / foto', 'ALTRO' => 'Altro']); ?></select></label>
<label>Stato *<select name="stato" required><?php $pma2opts(['OTTENUTO' => 'Ottenuto', 'RIFIUTATO' => 'Rifiutato', 'IMPOSSIBILE' => 'Impossibile ottenere', 'PRESUNTO_EMERGENZA' => 'Presunto in emergenza']); ?></select></label>
<label>Da chi<input name="da_chi" placeholder="paziente, tutore, familiare..."></label>
<label>Medico (obbligatorio per rifiuto)<select name="medico_id"><?php $pma2people($mediciList, null, '-- Nessuno --'); ?></select></label>
<label>Testimone *<select name="testimone_id" required><?php $pma2people($volList); ?></select></label>
<label>Ora (vuoto = adesso)<input type="datetime-local" name="recorded_at"></label>
</div>
<div class="pma2-checks"><label><input type="checkbox" name="capacita_valutata" value="1"> Capacità decisionale valutata (per rifiuto)</label>
<label><input type="checkbox" name="informato_rischi" value="1"> Informato su rischi e alternative</label></div>
<label class="pma2-wide">Note (cosa è stato spiegato, volontà espressa)<textarea name="note"></textarea></label>
<button class="btn" type="submit">Registra consenso / rifiuto</button>
</form>
<?php endif; ?>
</div></details>

<?php /* ---------------- TIMELINE ---------------- */
if (!$pma2Timeline) {
    $build = [];
    $addTl = static function ($rows, $tipo, $labelKeys) use (&$build, $pma2pick) {
        foreach ((array)$rows as $r) {
            if (!is_array($r)) continue;
            $when = $pma2pick($r, ['recorded_at', 'started_at', 'prescribed_at', 'administered_at', 'created_at', 'ora']);
            if (!$when) continue;
            $label = '';
            foreach ($labelKeys as $k) { $label .= trim((string)$pma2pick($r, [$k], '')) . ' '; }
            $build[] = ['recorded_at' => $when, 'tipo' => $tipo, 'testo' => trim($label),
                'operatore_nome' => $pma2pick($r, ['operatore_nome', 'medico_nome', 'somministratore_nome', 'operatore'], '')];
        }
    };
    $addTl($pma2Triage, 'TRIAGE', ['codice_triage', 'motivo']);
    $addTl($pma2Abcde, 'ABCDE', ['note']);
    $addTl($pma2Proc, 'PROCEDURA', ['tipo', 'esito']);
    $addTl($pma2Oxygen, 'OSSIGENO', ['dispositivo', 'flusso_l_min']);
    $addTl($pma2Drugs, 'FARMACO', ['farmaco', 'dose_prescritta', 'stato']);
    $addTl($pma2Consent, 'CONSENSO', ['tipo', 'stato']);
    usort($build, static function ($a, $b) { return strtotime((string)$b['recorded_at']) <=> strtotime((string)$a['recorded_at']); });
    $pma2Timeline = $build;
}
?>
<details id="pma2-timeline">
<summary>Timeline clinica <span class="pma2-sub"><?= count($pma2Timeline) ?> eventi, più recenti in alto</span></summary>
<div class="pma2-body">
<?php if ($pma2Timeline): ?><ul class="pma2-tl">
<?php foreach (array_slice($pma2Timeline, 0, 60) as $ev): if (!is_array($ev)) continue; ?>
<li><time><?= $pma2h($pma2when($pma2pick($ev, ['recorded_at', 'created_at', 'ora']))) ?></time>
<div><span class="pma2-badge"><?= $pma2h($pma2pick($ev, ['tipo', 'type'], 'EVENTO')) ?></span>
<strong><?= $pma2h($pma2pick($ev, ['testo', 'label', 'descrizione', 'note'], '')) ?></strong>
<?= $pma2pick($ev, ['operatore_nome', 'operatore']) ? '<br><span class="pma2-note">' . $pma2h($pma2pick($ev, ['operatore_nome', 'operatore'])) . '</span>' : '' ?></div></li>
<?php endforeach; ?></ul>
<?php else: ?><p class="pma2-note">Timeline vuota: triage, ABCDE, procedure, ossigeno, farmaci e consensi compariranno qui in ordine cronologico.</p><?php endif; ?>
</div></details>
</section>
<script>
(function(){var e=document.querySelectorAll('[data-pma2-gcs]'),t=document.querySelector('[data-pma2-gcs-total]');
if(!e.length||!t)return;function u(){var s=0,ok=true;e.forEach(function(i){var v=parseInt(i.value,10);if(isNaN(v)){ok=false;}else{s+=v;}});
t.textContent=ok?('GCS '+s):'-';}e.forEach(function(i){i.addEventListener('input',u);});u();})();
</script>
