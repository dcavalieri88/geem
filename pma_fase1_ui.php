<?php
// Dashboard comando Fase 1. Variabili da pma.php: $pma1, $eventVolunteers, $csrfToken, permessi.
$cfg=$pma1['config']??null;$areas=$pma1['areas']??[];$positions=$pma1['positions']??[];$team=$pma1['team']??[];
$queues=$pma1['queues']??[];$stuck=$pma1['stuck']??[];$canCommand=PmaFase1::canCommand();$canOperate=PmaFase1::canOperate();
$h=static function($v){return htmlspecialchars((string)($v??''),ENT_QUOTES,'UTF-8');};
$queueLabels=['ATTESA_TRIAGE'=>'Attesa triage','ATTESA_VALUTAZIONE'=>'Attesa valutazione','IN_TRATTAMENTO'=>'In trattamento','ATTESA_RIVALUTAZIONE'=>'Attesa rivalutazione','PRONTO_EVACUAZIONE'=>'Pronti evacuazione'];
$hidden=static function(string $action)use($csrfToken,$h){echo '<input type="hidden" name="csrf_token" value="'.$h($csrfToken).'"><input type="hidden" name="client_request_id" value="'.$h(PmaFase0::requestId()).'"><input type="hidden" name="action" value="'.$h($action).'">';};
$volOptions=static function($selected=null)use($eventVolunteers,$h){
 echo '<option value="">-- Nessuno --</option>';
 foreach($eventVolunteers as $v){
  $sel=((int)$selected===(int)$v['id'])?' selected':'';
  $label=trim(($v['cognome']??'').' '.($v['nome']??''));
  $spec=$v['specializzazione']??'Volontario';
  echo '<option value="'.(int)$v['id'].'"'.$sel.'>'.$h($label).' ('.$h($spec).')</option>';
 }
};
?>
<style>
.pma1-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}.pma1-card{border:1px solid var(--border-color,#d2d2d7);border-radius:14px;padding:14px;background:#fff}.pma1-card h3{margin:0 0 8px}.pma1-big{font-size:1.8rem;font-weight:900}.pma1-bar{height:12px;background:#e5e7eb;border-radius:999px;overflow:hidden}.pma1-bar i{display:block;height:100%;background:var(--cri-red,#b2040f)}.pma1-pos{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px}.pma1-pos article{border:2px solid #cbd5e1;border-radius:12px;padding:10px;min-height:92px}.pma1-pos .occupata{border-color:#dc2626;background:#fef2f2}.pma1-pos .libera{border-color:#16a34a;background:#f0fdf4}.pma1-pos .pulizia{border-color:#d97706;background:#fffbeb}.pma1-pos .fuori_servizio{opacity:.65;background:#f3f4f6}.pma1-actions{display:flex;gap:8px;flex-wrap:wrap}.pma1-actions .btn,.pma1-card .btn{min-height:44px}.pma1-risk{display:flex;gap:8px;flex-wrap:wrap;padding:12px;border:2px solid #b45309;background:#fffbeb;border-radius:12px;margin-bottom:14px;font-weight:700}.pma1-table{overflow:auto}.pma1-table table{width:100%;border-collapse:collapse}.pma1-table th,.pma1-table td{padding:8px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:top}body.theme-anpas{--cri-red:#ea580c}body.theme-misericordie{--cri-red:#0284c7}body.theme-protezione-civile{--cri-red:#1d4ed8}@media(max-width:640px){.pma1-grid{grid-template-columns:1fr 1fr}.pma1-pos{grid-template-columns:1fr 1fr}.pma1-big{font-size:1.35rem}}@media(max-width:420px){.pma1-grid{grid-template-columns:1fr}}
</style>
<section class="card-panel" aria-label="Comando PMA">
  <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
    <div><h2 style="margin:0">Comando e flusso PMA</h2><p style="margin:4px 0;color:var(--text-muted)"><?= $cfg ? 'Stato '.$h($cfg['stato_operativo']).($canClinicalRead?' • Responsabile '.$h($cfg['responsabile_nome']?:'non assegnato').' • Sostituto '.$h($cfg['sostituto_nome']?:'non assegnato'):'') : 'Comando non ancora inizializzato.' ?></p></div>
    <div class="pma1-actions">
      <?php if($canExport): ?><a class="btn btn-secondary" data-no-loading target="_blank" rel="noopener" href="pma_report_pdf.php?type=comando">Anteprima Comando PDF</a><a class="btn btn-secondary" data-no-loading download href="pma_report_pdf.php?type=comando&amp;download=1">Scarica Comando PDF</a><?php endif; ?>
      <?php if(!$cfg && $canCommand): ?><form method="POST"><?php $hidden('pma1_init'); ?><button class="btn" type="submit">Inizializza comando, aree e postazioni</button></form><?php endif; ?>
    </div>
  </div>
  <?php if($cfg): ?>
  <div class="pma1-grid" style="margin-top:14px">
    <article class="pma1-card"><h3>Capacità</h3><div class="pma1-big"><?= (int)$pma1['occupied'] ?> / <?= (int)$pma1['capacity'] ?></div><div class="pma1-bar"><i style="width:<?= min(100,(float)($pma1['saturation']??0)) ?>%"></i></div><p>Saturazione <?= $pma1['saturation']===null?'n.d.':$h($pma1['saturation']).'%' ?> • Pazienti in carico <?= count($pma1['patients']) ?></p></article>
    <?php foreach($queueLabels as $key=>$label): ?><article class="pma1-card"><h3><?= $h($label) ?></h3><div class="pma1-big"><?= count($queues[$key]??[]) ?></div><p><?= $key==='ATTESA_RIVALUTAZIONE'?'Include rivalutazioni scadute.':'' ?></p></article><?php endforeach; ?>
    <article class="pma1-card" style="border-color:#b45309"><h3>Fermi / oltre soglia</h3><div class="pma1-big"><?= count($stuck) ?></div><p>Attesa, rivalutazione, evacuazione o permanenza oltre soglie.</p></article>
  </div>

  <?php if($canClinicalRead && $stuck): ?><details open style="margin-top:14px"><summary><strong>Pazienti oltre soglia</strong></summary><div class="pma1-table"><table><thead><tr><th>Codice</th><th>Triage</th><th>Coda</th><th>Tempo PMA</th><th>Ultima rivalutazione</th><th></th></tr></thead><tbody>
    <?php foreach($stuck as $p): ?><tr><td><strong><?= $h($p['codice_pma']) ?></strong><br><?= $h(trim(($p['cognome']??'').' '.($p['nome']??''))) ?></td><td><?= $h($p['codice_triage_attuale']) ?></td><td><?= $h($queueLabels[$p['effective_queue']]??$p['effective_queue']) ?> (<?= (int)$p['queue_minutes'] ?> min)</td><td><?= (int)$p['minutes_in_pma'] ?> min</td><td><?= $h($p['last_reassessment_at']?:'mai') ?><?= $p['reassessment_overdue_minutes']?' • scaduta da '.(int)$p['reassessment_overdue_minutes'].' min':'' ?></td><td><a class="btn btn-small" href="pma.php?id=<?= (int)$p['id'] ?>">Apri</a></td></tr><?php endforeach; ?>
  </tbody></table></div></details><?php endif; ?>

  <h3 style="margin-top:20px">Aree e postazioni</h3>
  <div class="pma1-grid">
  <?php foreach($areas as $a): $sat=(int)$a['capacita']>0?round((int)$a['occupati']*100/(int)$a['capacita'],1):null; ?>
    <article class="pma1-card"><h3><?= $h($a['nome']) ?> <small>(<?= $h($a['tipo']) ?>)</small></h3>
      <div class="pma1-big"><?= (int)$a['occupati'] ?> / <?= (int)$a['capacita'] ?></div><div class="pma1-bar"><i style="width:<?= min(100,(float)($sat??0)) ?>%"></i></div>
      <p><?= empty($a['attiva'])?'Disattivata • ':'' ?>Libere <?= (int)$a['libere'] ?> • Pulizia <?= (int)$a['pulizia'] ?> • Fuori servizio <?= (int)$a['fuori_servizio'] ?><?php if($canClinicalRead): ?><br>Responsabile: <?= $h($a['responsabile_nome']?:'non assegnato') ?><?php endif; ?></p>
      <?php if($canCommand): ?><details><summary>Modifica area</summary><form method="POST"><?php $hidden('pma1_area_save'); ?><input type="hidden" name="area_id" value="<?= (int)$a['id'] ?>">
        <label>Codice<input class="form-control" name="codice" required value="<?= $h($a['codice']) ?>"></label><label>Nome<input class="form-control" name="nome" required value="<?= $h($a['nome']) ?>"></label>
        <label>Tipo<select class="form-control" name="tipo"><?php foreach(PmaFase1::TIPI_AREA as $t): ?><option <?= $a['tipo']===$t?'selected':'' ?>><?= $t ?></option><?php endforeach; ?></select></label>
        <label>Capacità<input class="form-control" type="number" min="0" name="capacita" value="<?= (int)$a['capacita'] ?>"></label><label>Ordine<input class="form-control" type="number" name="ordinamento" value="<?= (int)$a['ordinamento'] ?>"></label>
        <label>Responsabile<select class="form-control" name="responsabile_volunteer_id"><?php $volOptions($a['responsabile_volunteer_id']); ?></select></label>
        <label><input type="checkbox" name="attiva" value="1" <?= !empty($a['attiva'])?'checked':'' ?>> Attiva</label><br><button class="btn" type="submit">Salva area</button></form></details><?php endif; ?>
    </article>
  <?php endforeach; ?>
  </div>

  <div class="pma1-pos" style="margin-top:14px">
  <?php foreach($positions as $pos): $cls=strtolower($pos['stato']); ?>
    <article class="<?= $h($cls) ?>"><strong><?= $h($pos['codice']) ?></strong><br><?= $h($pos['area_nome']) ?><br><span><?= $h($pos['stato']) ?></span>
    <?php if(!empty($pos['paziente_id'])): ?><br><strong><?= $h($pos['codice_pma']) ?> <?= $h($pos['codice_triage_attuale']) ?></strong><?php if($canClinicalRead): ?><br><?= $h(trim(($pos['cognome']??'').' '.($pos['nome']??''))) ?><br><a class="btn btn-small" href="pma.php?id=<?= (int)$pos['paziente_id'] ?>">Scheda</a><?php endif; ?><?php endif; ?>
    <?php if($canOperate && empty($pos['paziente_id'])): ?><form method="POST"><?php $hidden('pma1_position_status'); ?><input type="hidden" name="postazione_id" value="<?= (int)$pos['id'] ?>"><select class="form-control" name="stato" aria-label="Stato postazione"><?php foreach(['LIBERA','PULIZIA','FUORI_SERVIZIO'] as $s): ?><option <?= $pos['stato']===$s?'selected':'' ?>><?= $s ?></option><?php endforeach; ?></select><button class="btn btn-small" type="submit">Aggiorna</button></form><?php endif; ?>
    </article>
  <?php endforeach; ?>
  </div>

  <h3 style="margin-top:20px">Équipe e turni</h3>
  <?php if(!$canClinicalRead): ?><p>Presenti: <?= count(array_filter($team,static function($t){return $t['stato']==='PRESENTE';})) ?> • In pausa: <?= count(array_filter($team,static function($t){return $t['stato']==='PAUSA';})) ?> • Turni registrati: <?= count($team) ?></p><?php else: ?>
  <div class="pma1-table"><table><thead><tr><th>Volontario</th><th>Funzione</th><th>Area</th><th>Turno</th><th>Stato</th><th>Carico</th></tr></thead><tbody>
  <?php if(!$team): ?><tr><td colspan="6">Nessun turno PMA registrato.</td></tr><?php endif; ?>
  <?php foreach($team as $t): ?><tr><td><strong><?= $h($t['volunteer_nome']) ?></strong></td><td><?= $h($t['funzione']) ?></td><td><?= $h($t['area_nome']?:'Tutto PMA') ?></td><td><?= $h($t['turno_inizio']?:'-') ?> → <?= $h($t['turno_fine']?:'-') ?></td><td><?= $h($t['stato']) ?></td><td><?= (int)$t['carico'] ?> pazienti</td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?>

  <?php if($canCommand): ?>
  <details style="margin-top:16px"><summary><strong>Configura comando e soglie</strong></summary>
    <form method="POST" class="form-grid"><?php $hidden('pma1_config_save'); ?>
      <label>Stato operativo<select class="form-control" name="stato_operativo"><?php foreach(PmaFase1::STATI_PMA as $s): ?><option <?= $cfg['stato_operativo']===$s?'selected':'' ?>><?= $s ?></option><?php endforeach; ?></select></label>
      <label>Capacità totale<input class="form-control" type="number" min="0" name="capacita_totale" value="<?= (int)$cfg['capacita_totale'] ?>"></label>
      <label>Responsabile<select class="form-control" name="responsabile_volunteer_id"><?php $volOptions($cfg['responsabile_volunteer_id']); ?></select></label>
      <label>Sostituto<select class="form-control" name="sostituto_volunteer_id"><?php $volOptions($cfg['sostituto_volunteer_id']); ?></select></label>
      <label>Apertura<input class="form-control" type="datetime-local" name="apertura_at" value="<?= $cfg['apertura_at']?date('Y-m-d\TH:i',strtotime($cfg['apertura_at'])):'' ?>"></label>
      <label>Chiusura<input class="form-control" type="datetime-local" name="chiusura_at" value="<?= $cfg['chiusura_at']?date('Y-m-d\TH:i',strtotime($cfg['chiusura_at'])):'' ?>"></label>
      <label>Soglia attesa min<input class="form-control" type="number" min="1" name="soglia_attesa_min" value="<?= (int)$cfg['soglia_attesa_min'] ?>"></label>
      <label>Soglia rivalutazione min<input class="form-control" type="number" min="1" name="soglia_rivalutazione_min" value="<?= (int)$cfg['soglia_rivalutazione_min'] ?>"></label>
      <label>Soglia evacuazione min<input class="form-control" type="number" min="1" name="soglia_evacuzione_min" value="<?= (int)$cfg['soglia_evacuzione_min'] ?>"></label>
      <label>Soglia fermo min<input class="form-control" type="number" min="1" name="soglia_fermo_min" value="<?= (int)$cfg['soglia_fermo_min'] ?>"></label>
      <label style="grid-column:1/-1">Note comando<textarea class="form-control" name="note_comando"><?= $h($cfg['note_comando']) ?></textarea></label>
      <button class="btn" type="submit">Salva comando</button>
    </form></details>
  <details style="margin-top:10px"><summary><strong>Aggiungi area / postazione / turno</strong></summary>
    <form method="POST" class="form-grid"><?php $hidden('pma1_area_save'); ?><input type="hidden" name="attiva" value="1"><input type="hidden" name="ordinamento" value="99">
      <label>Codice area<input class="form-control" name="codice" required></label><label>Nome area<input class="form-control" name="nome" required></label>
      <label>Tipo<select class="form-control" name="tipo"><?php foreach(PmaFase1::TIPI_AREA as $t): ?><option><?= $t ?></option><?php endforeach; ?></select></label>
      <label>Capacità<input class="form-control" type="number" min="0" name="capacita" value="0"></label><label>Responsabile<select class="form-control" name="responsabile_volunteer_id"><?php $volOptions(); ?></select></label><button class="btn" type="submit">Aggiungi area</button></form>
    <form method="POST" class="form-grid" style="margin-top:12px"><?php $hidden('pma1_position_save'); ?>
      <label>Area<select class="form-control" name="area_id" required><?php foreach($areas as $a): ?><option value="<?= (int)$a['id'] ?>"><?= $h($a['nome']) ?></option><?php endforeach; ?></select></label>
      <label>Codice postazione<input class="form-control" name="codice" required></label><label>Nome<input class="form-control" name="nome" required></label>
      <label>Stato<select class="form-control" name="stato"><option>LIBERA</option><option>PULIZIA</option><option>FUORI_SERVIZIO</option></select></label><button class="btn" type="submit">Aggiungi postazione</button></form>
    <form method="POST" class="form-grid" style="margin-top:12px"><?php $hidden('pma1_team_save'); ?>
      <label>Volontario evento<select class="form-control" name="volunteer_id" required><?php $volOptions(); ?></select></label>
      <label>Funzione<select class="form-control" name="funzione"><?php foreach(PmaFase1::FUNZIONI as $f): ?><option><?= $f ?></option><?php endforeach; ?></select></label>
      <label>Area<select class="form-control" name="area_id"><option value="">Tutto PMA</option><?php foreach($areas as $a): ?><option value="<?= (int)$a['id'] ?>"><?= $h($a['nome']) ?></option><?php endforeach; ?></select></label>
      <label>Inizio turno<input class="form-control" type="datetime-local" name="turno_inizio"></label><label>Fine turno<input class="form-control" type="datetime-local" name="turno_fine"></label>
      <label>Stato<select class="form-control" name="stato"><?php foreach(PmaFase1::STATI_EQUIPE as $s): ?><option><?= $s ?></option><?php endforeach; ?></select></label>
      <button class="btn" type="submit">Aggiungi turno</button></form>
  </details>
  <?php endif; ?>
  <?php endif; ?>
</section>
