<?php
// UI Fase 4: dashboard e paziente. Viewer solo aggregati.
$pma4Mode=$pma4Mode??'dashboard';
$pma4Data=$pma4Data??[];
$pma4Patient=$pma4Patient??[];
$pma4H=static fn($v)=>htmlspecialchars((string)($v??''),ENT_QUOTES,'UTF-8');
$pma4Req=static fn()=>PmaFase0::requestId();
$pma4Hidden=static function(string $action)use($csrfToken,$pma4Req,$pma4H){
    return '<input type="hidden" name="csrf_token" value="'.$pma4H($csrfToken).'">'
        .'<input type="hidden" name="client_request_id" value="'.$pma4H($pma4Req()).'">'
        .'<input type="hidden" name="action" value="'.$pma4H($action).'">';
};
if(empty($GLOBALS['pma4_assets_printed'])){
$GLOBALS['pma4_assets_printed']=true;
?>
<style>
.pma4{margin:18px 0}.pma4-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}
.pma4-card{border:1px solid #d8d8de;border-radius:14px;padding:14px;background:#fff}
.pma4 details{border:1px solid #d8d8de;border-radius:14px;margin:12px 0;background:#fff}
.pma4 summary{min-height:56px;padding:16px;font-weight:800;cursor:pointer}
.pma4-body{padding:0 16px 16px}.pma4-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px;align-items:end}
.pma4 label{display:block;font-weight:700}.pma4 input,.pma4 select,.pma4 textarea{width:100%;min-height:48px;font-size:16px;box-sizing:border-box}
.pma4 button,.pma4 .btn{min-height:48px}.pma4-tablewrap{overflow-x:auto}.pma4 table{min-width:620px;width:100%}
.pma4-check{display:flex;gap:10px;align-items:center;padding:10px;border:1px solid #e2e2e8;border-radius:10px}
.pma4-check input{width:24px;height:24px}.pma4-code{font-family:ui-monospace,monospace;font-weight:800;letter-spacing:.04em}
.pma4-video{width:100%;max-width:520px;border-radius:14px;background:#111;display:none}
@media(max-width:640px){.pma4-form{grid-template-columns:1fr}.pma4-body{padding:0 10px 14px}}
</style>
<script>
(function(){
  function stop(video){if(video&&video.srcObject){video.srcObject.getTracks().forEach(function(t){t.stop()});video.srcObject=null;video.style.display='none';}}
  document.addEventListener('click',async function(ev){
    var btn=ev.target.closest('[data-pma4-camera]'); if(!btn)return;
    var box=btn.closest('.pma4-scan'); var status=box.querySelector('[data-pma4-status]');
    var video=box.querySelector('video'); var input=box.querySelector('[name="codice_pubblico"]');
    if(!('BarcodeDetector' in window)||!navigator.mediaDevices||!navigator.mediaDevices.getUserMedia){
      status.textContent='Camera/BarcodeDetector non disponibili su questo browser: usa il codice manuale.'; input.focus(); return;
    }
    try{
      var formats=await BarcodeDetector.getSupportedFormats();
      if(formats.indexOf('qr_code')<0) throw new Error('QR non supportato');
      var detector=new BarcodeDetector({formats:['qr_code']});
      video.srcObject=await navigator.mediaDevices.getUserMedia({video:{facingMode:'environment'},audio:false});
      video.style.display='block'; await video.play(); status.textContent='Inquadra il QR del braccialetto.';
      var deadline=Date.now()+60000;
      (async function loop(){
        if(!video.srcObject)return;
        try{
          var codes=await detector.detect(video);
          if(codes.length){
            var raw=codes[0].rawValue||''; stop(video);
            if(raw.indexOf('#t=')>=0){window.location.href=raw;return;}
            var m=raw.match(/PMA-B-[A-Z0-9]{4}-[A-Z0-9]{4}/i);
            if(m){input.value=m[0].toUpperCase();status.textContent='Codice letto: conferma per aprire la scheda.';input.form.requestSubmit();return;}
            status.textContent='QR non riconosciuto come braccialetto PMA.';
          }
        }catch(e){}
        if(Date.now()<deadline&&video.srcObject) requestAnimationFrame(loop);
        else{stop(video);status.textContent='Scansione terminata: usa il codice manuale.';}
      })();
    }catch(e){stop(video);status.textContent='Camera non avviata o permesso negato: usa il codice manuale.';input.focus();}
  });
  window.addEventListener('pagehide',function(){document.querySelectorAll('.pma4-video').forEach(stop);});
})();
</script>
<?php } ?>
<?php if($pma4Mode==='dashboard'): ?><section class="pma4" aria-label="PMA Fase 4 braccialetti allegati integrazioni">
<h2>Fase 4 · Braccialetti, allegati e integrazioni</h2>
<?php $agg=$pma4Data['aggregate']??[]; ?>
<div class="pma4-grid">
  <div class="pma4-card"><strong>Braccialetti attivi</strong><br><span style="font-size:28px"><?= (int)($agg['bracelets_active']??0) ?></span></div>
  <div class="pma4-card"><strong>Allegati attivi</strong><br><span style="font-size:28px"><?= (int)($agg['attachments_active']??0) ?></span></div>
  <div class="pma4-card"><strong>Integrazioni esterne</strong><br>Predisposte, nessun invio automatico<br>Webhook: <strong>disattivati</strong></div>
</div>
<?php if(!empty($pma4Data['viewer'])): ?>
<p>Vista aggregata: braccialetti, allegati ed export clinici sono riservati agli operatori PMA.</p>
<?php else: ?>
<?php if($pma4Mode==='dashboard'): ?><details open id="pma4-scan"><summary>Scansiona o inserisci braccialetto</summary><div class="pma4-body pma4-scan">
  <form method="post" action="pma_scan.php" class="pma4-form">
    <?= $pma4Hidden('pma4_bracciale_scan') ?>
    <label for="pma4-code">Codice braccialetto
      <input id="pma4-code" name="codice_pubblico" placeholder="PMA-B-XXXX-XXXX" autocomplete="off" required>
    </label>
    <button type="button" class="btn" data-pma4-camera>Avvia camera QR</button>
    <button type="submit" class="btn btn-primary">Verifica braccialetto</button>
  </form>
  <video class="pma4-video" playsinline muted aria-label="Anteprima camera per scansione QR"></video>
  <p data-pma4-status aria-live="polite">Il QR contiene solo un token opaco nel frammento URL: nessun nome o dato clinico. Apertura solo dopo login, tenant e conferma.</p>
</div></details><?php endif; ?>

<?php if($pma4Mode==='dashboard'): ?>
<details open id="pma4-braccialetti"><summary>Stampa braccialetti multipla A4</summary><div class="pma4-body">
<p>Ogni stampa genera un nuovo token e revoca il precedente dello stesso paziente. Formati: strisce A4, 8 per pagina, linee di taglio.</p>
<form method="post" action="pma_braccialetti_pdf.php">
  <?= $pma4Hidden('pma4_braccialetti_print') ?>
  <div class="pma4-grid">
  <?php foreach(($pma4Data['patient_options']??[]) as $p): ?>
    <label class="pma4-check"><input type="checkbox" name="patient_ids[]" value="<?= (int)$p['id'] ?>">
      <span><span class="pma4-code"><?= $pma4H($p['codice_pma']) ?></span><br><?= $pma4H($p['codice_triage_attuale']) ?> · <?= $pma4H($p['stato_paziente']) ?></span></label>
  <?php endforeach; ?>
  </div>
  <div class="pma4-form" style="margin-top:12px">
    <label>Modalita<select name="download"><option value="0">Anteprima PDF</option><option value="1">Scarica PDF</option></select></label>
    <label>Motivo ristampa<input name="motivo" placeholder="Prima emissione / ristampa"></label>
    <button class="btn btn-primary" type="submit" data-no-loading>Genera braccialetti</button>
  </div>
</form>
</div></details>


<details id="pma4-registro"><summary>Braccialetti, scansioni e allegati recenti</summary><div class="pma4-body">
<?php $pma4PatientCodes=[]; foreach(($pma4Data['patient_options']??[]) as $po) $pma4PatientCodes[(int)$po['id']]=$po['codice_pma']; ?>
<h3>Braccialetti correnti e storico</h3>
<div class="pma4-tablewrap"><table><thead><tr><th>Codice</th><th>Paziente</th><th>Stato</th><th>Motivo</th><th>Operatore</th><th>Registrato</th></tr></thead><tbody>
<?php foreach(array_slice(($pma4Data['bracelets']['history']??[]),0,50) as $b): ?>
<tr><td class="pma4-code"><?= $pma4H($b['codice_pubblico']) ?></td><td><?= $pma4H($pma4PatientCodes[(int)$b['paziente_id']]??('#'.$b['paziente_id'])) ?></td><td><?= $pma4H($b['stato']) ?></td><td><?= $pma4H($b['motivo']?:'-') ?></td><td><?= $pma4H($b['operatore_nome']?:'-') ?></td><td><?= $pma4H($b['recorded_at']) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<h3>Registro scansioni</h3>
<div class="pma4-tablewrap"><table><thead><tr><th>Codice</th><th>Paziente</th><th>Metodo</th><th>Esito</th><th>Conferma</th><th>Operatore</th><th>Ora</th></tr></thead><tbody>
<?php foreach(array_slice(($pma4Data['scans']??[]),0,50) as $sc): ?>
<tr><td class="pma4-code"><?= $pma4H($sc['codice_pubblico']?:'-') ?></td><td><?= $pma4H($sc['paziente_id']?($pma4PatientCodes[(int)$sc['paziente_id']]??('#'.$sc['paziente_id'])):'-') ?></td><td><?= $pma4H($sc['metodo']) ?></td><td><?= $pma4H($sc['esito']) ?></td><td><?= $pma4H(trim(($sc['conferma_triage']?:'').' '.($sc['conferma_area']?:''))?:'-') ?></td><td><?= $pma4H($sc['operatore_nome']?:'-') ?></td><td><?= $pma4H($sc['recorded_at']) ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<h3>Allegati correnti</h3>
<div class="pma4-tablewrap"><table><thead><tr><th>Categoria</th><th>Paziente</th><th>File</th><th>Stato</th><th>Ora clinica / caricamento</th><th>Autore</th><th>Azioni</th></tr></thead><tbody>
<?php foreach(($pma4Data['attachments']['current']??[]) as $a): ?>
<tr><td><?= $pma4H($a['categoria']) ?></td><td><?= $pma4H($pma4PatientCodes[(int)$a['paziente_id']]??('#'.$a['paziente_id'])) ?></td><td><?= $pma4H($a['nome_originale']) ?><br><small>SHA256 <?= $pma4H(substr((string)$a['sha256'],0,12)) ?>…</small></td><td><?= $pma4H($a['stato']) ?></td><td><?= $pma4H($a['clinical_at']?:'-') ?><br><small><?= $pma4H($a['recorded_at']) ?></small></td><td><?= $pma4H($a['operatore_nome']?:'-') ?></td><td><?php if($a['stato']==='ATTIVO'||PmaFase4::canManage()): ?><a class="btn" data-no-loading href="pma_allegato.php?uuid=<?= urlencode($a['allegato_uuid']) ?>">Anteprima</a> <a class="btn" data-no-loading download href="pma_allegato.php?uuid=<?= urlencode($a['allegato_uuid']) ?>&download=1">Scarica</a><?php else: ?>Solo responsabile<?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>
</div></details>

<details id="pma4-integrazioni"><summary>Integrazioni predisposte, API ed export</summary><div class="pma4-body">
<?php if(PmaFase4::canManageApiTokens()&&!empty($_SESSION['pma4_api_token_once'])): ?>
  <div class="pma4-card" role="alert"><strong>Token API mostrato una sola volta</strong><br>
  <span class="pma4-code"><?= $pma4H($_SESSION['pma4_api_token_once']) ?></span><br>
  Conservalo in un gestore segreti. Non inviarlo in chat o email.</div>
  <?php unset($_SESSION['pma4_api_token_once'],$_SESSION['pma4_api_token_label']); ?>
<?php endif; ?>
<p>Nessuna connessione a ospedali, AREU o Gaia. FHIR/CSV/XML sono export locali; import solo validazione senza scrittura clinica.</p>
<form method="post" action="pma_export.php" class="pma4-form">
  <?= $pma4Hidden('pma4_export') ?>
  <label>Formato<select name="format"><option value="fhir">FHIR R4 JSON</option><option value="csv">CSV</option><option value="xml">XML</option><option value="pdf">PDF con watermark</option></select></label>
  <label>Base/finalita giuridica<select name="base_giuridica"><option>CURA</option><option>HANDOVER</option><option>RICHIESTA_PAZIENTE</option><option>OBBLIGO</option><option>QUALITA_ANONIMA</option><option>ALTRO</option></select></label>
  <label>Finalita concreta<input name="finalita" required placeholder="Es. consegna a struttura ricevente"></label>
  <label class="pma4-check"><input type="checkbox" name="minimizzato" value="1" checked> Minimizzato senza nominativi/CF</label>
  <label>Modalita<select name="download"><option value="0">Anteprima</option><option value="1">Scarica</option></select></label>
  <button class="btn btn-primary" type="submit" data-no-loading>Esporta evento</button>
</form>
<?php if(PmaFase4::canManage()): $cfg=$pma4Data['config']??[]; ?>
<hr><h3>Configurazione responsabile</h3>
<form method="post" class="pma4-form">
  <?= $pma4Hidden('pma4_config_save') ?>
  <label class="pma4-check"><input type="checkbox" name="api_enabled" value="1" <?= !empty($cfg['api_enabled'])?'checked':'' ?>> API read-only attiva</label>
  <label class="pma4-check"><input type="checkbox" name="export_minimizzato_default" value="1" <?= !empty($cfg['export_minimizzato_default'])?'checked':'' ?>> Export minimizzato predefinito</label>
  <label>Note<input name="note" value="<?= $pma4H($cfg['note']??'') ?>"></label>
  <button class="btn" type="submit">Salva configurazione</button>
</form>
<?php if(PmaFase4::canManageApiTokens()): ?><h3>Token API (solo amministratore)</h3>
<form method="post" class="pma4-form">
  <?= $pma4Hidden('pma4_api_token_create') ?>
  <label>Etichetta<input name="etichetta" required placeholder="Sistema ricevente / test"></label>
  <label>Validita ore<input type="number" name="validita_ore" min="1" max="720" value="24"></label>
  <?php foreach(PmaFase4::SCOPES_API as $scope): ?>
    <label class="pma4-check"><input type="checkbox" name="scopes[]" value="<?= $pma4H($scope) ?>"> <?= $pma4H($scope) ?></label>
  <?php endforeach; ?>
  <button class="btn btn-primary" type="submit">Crea token</button>
</form>
<div class="pma4-tablewrap"><table><thead><tr><th>Token</th><th>Scope</th><th>Scadenza</th><th>Ultimo uso</th><th>Stato</th><th>Azione</th></tr></thead><tbody>
<?php foreach(($pma4Data['api_tokens']??[]) as $t): ?>
<tr><td><?= $pma4H($t['etichetta']) ?></td><td><?= $pma4H(implode(', ',json_decode((string)$t['scopes_json'],true)?:[])) ?></td>
<td><?= $pma4H($t['expires_at']) ?></td><td><?= $pma4H($t['last_used_at']?:'-') ?></td>
<td><?= $t['revoked_at']?'Revocato':'Attivo' ?></td><td>
<?php if(!$t['revoked_at']): ?><form method="post"><?= $pma4Hidden('pma4_api_token_revoke') ?>
<input type="hidden" name="token_uuid" value="<?= $pma4H($t['token_uuid']) ?>">
<input name="motivo" required placeholder="Motivo revoca" aria-label="Motivo revoca">
<button class="btn" type="submit">Revoca</button></form><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php endif; ?>
<h3>Validazione import controllata</h3>
<form method="post" enctype="multipart/form-data" class="pma4-form">
  <?= $pma4Hidden('pma4_import_validate') ?>
  <label>Formato<select name="formato"><option>FHIR</option><option>CSV</option><option>XML</option></select></label>
  <label>File max 5 MB<input type="file" name="import_file" accept=".json,.csv,.xml,application/json,text/csv,application/xml"></label>
  <label>oppure contenuto<textarea name="contenuto" rows="4"></textarea></label>
  <button class="btn" type="submit">Valida senza applicare</button>
</form>
<h3>Audit export/import recenti</h3>
<div class="pma4-tablewrap"><table><thead><tr><th>Tipo</th><th>Formato</th><th>Ambito/esito</th><th>Finalita / note</th><th>Operatore</th><th>Ora</th></tr></thead><tbody>
<?php foreach(($pma4Data['export_logs']??[]) as $l): ?><tr><td>Export</td><td><?= $pma4H($l['formato']) ?></td><td><?= $pma4H($l['ambito']) ?> · minimizzato <?= !empty($l['minimizzato'])?'si':'no' ?></td><td><?= $pma4H($l['base_giuridica'].' · '.$l['finalita']) ?></td><td><?= $pma4H($l['operatore_nome']?:'-') ?></td><td><?= $pma4H($l['recorded_at']) ?></td></tr><?php endforeach; ?>
<?php foreach(($pma4Data['import_logs']??[]) as $l): ?><tr><td>Import validazione</td><td><?= $pma4H($l['formato']) ?></td><td><?= $pma4H($l['esito']) ?> · applicato no</td><td><?= $pma4H($l['nome_originale']?:'-') ?></td><td><?= $pma4H($l['operatore_nome']?:'-') ?></td><td><?= $pma4H($l['recorded_at']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php endif; ?>
</div></details>
<?php endif; ?>

<?php endif; ?><?php endif; ?><?php if($pma4Mode==='patient'&&!empty($pma4Patient['patient'])): $pp=$pma4Patient['patient']; $active=$pma4Patient['active_bracelet']??null; ?>
<details open id="pma4-paziente"><summary>Braccialetto e allegati paziente</summary><div class="pma4-body">
<p>Codice PMA <span class="pma4-code"><?= $pma4H($pp['codice_pma']) ?></span> ·
Braccialetto attivo: <strong><?= $active?$pma4H($active['codice_pubblico']):'nessuno' ?></strong></p>
<form method="post" action="pma_braccialetti_pdf.php" class="pma4-form">
  <?= $pma4Hidden('pma4_braccialetti_print') ?>
  <input type="hidden" name="patient_ids[]" value="<?= (int)$pp['id'] ?>">
  <label>Modalita<select name="download"><option value="0">Anteprima PDF</option><option value="1">Scarica PDF</option></select></label>
  <label>Motivo<input name="motivo" placeholder="<?= $active?'Ristampa sostitutiva':'Prima emissione' ?>"></label>
  <button class="btn btn-primary" type="submit" data-no-loading><?= $active?'Ristampa sostitutiva':'Stampa braccialetto' ?></button>
</form>
<?php if($active): ?>
<form method="post" class="pma4-form" style="margin-top:10px">
  <?= $pma4Hidden('pma4_bracciale_transition') ?>
  <input type="hidden" name="braccialetto_uuid" value="<?= $pma4H($active['braccialetto_uuid']) ?>">
  <label>Stato<select name="stato"><option>REVOCATO</option><option>SMARRITO</option></select></label>
  <label>Motivo<input name="motivo" required></label>
  <button class="btn" type="submit">Revoca / smarrito</button>
</form>
<?php endif; ?>
<hr><h3>Allegati clinici privati</h3>
<p>PDF/JPG/PNG/WEBP, max 10 MB. Immagini ricodificate senza EXIF; PDF attivi respinti. Storage fuori webroot, hash verificato.</p>
<form method="post" enctype="multipart/form-data" class="pma4-form">
  <?= $pma4Hidden('pma4_allegato_upload') ?>
  <input type="hidden" name="paziente_id" value="<?= (int)$pp['id'] ?>">
  <label>Categoria<select name="categoria"><?php foreach(PmaFase4::CATEGORIE_ALLEGATO as $c): ?><option><?= $pma4H($c) ?></option><?php endforeach; ?></select></label>
  <label>File<input type="file" name="allegato" accept=".pdf,.jpg,.jpeg,.png,.webp,application/pdf,image/jpeg,image/png,image/webp" capture="environment" required></label>
  <label>Ora clinica<input type="datetime-local" name="clinical_at"></label>
  <label>Descrizione<input name="descrizione"></label>
  <button class="btn btn-primary" type="submit">Carica allegato</button>
</form>
<div class="pma4-tablewrap"><table><thead><tr><th>Categoria</th><th>File</th><th>Dimensione</th><th>Ora clinica</th><th>Stato</th><th>Azioni</th></tr></thead><tbody>
<?php foreach(($pma4Patient['attachments']['current']??[]) as $a): ?>
<tr><td><?= $pma4H($a['categoria']) ?></td><td><?= $pma4H($a['nome_originale']) ?><br><small>SHA256 <?= $pma4H(substr((string)$a['sha256'],0,12)) ?>…</small></td>
<td><?= number_format(((int)$a['dimensione'])/1024,1,',','.') ?> KB</td><td><?= $pma4H($a['clinical_at']?:'-') ?><br><small>Caricato <?= $pma4H($a['recorded_at']) ?> da <?= $pma4H($a['operatore_nome']?:'-') ?></small><?php if($a['descrizione']): ?><br><?= $pma4H($a['descrizione']) ?><?php endif; ?></td><td><?= $pma4H($a['stato']) ?><?php if($a['motivo_archiviazione']): ?><br><small><?= $pma4H($a['motivo_archiviazione']) ?></small><?php endif; ?></td>
<td><?php if($a['stato']==='ATTIVO'||PmaFase4::canManage()): ?><a class="btn" data-no-loading href="pma_allegato.php?uuid=<?= urlencode($a['allegato_uuid']) ?>">Anteprima</a>
<a class="btn" data-no-loading download href="pma_allegato.php?uuid=<?= urlencode($a['allegato_uuid']) ?>&download=1">Scarica</a><?php else: ?>Solo responsabile<?php endif; ?>
<?php if($a['stato']==='ATTIVO'&&PmaFase4::canManage()): ?><form method="post"><?= $pma4Hidden('pma4_allegato_archive') ?>
<input type="hidden" name="allegato_uuid" value="<?= $pma4H($a['allegato_uuid']) ?>">
<input name="motivo" required placeholder="Motivo archiviazione" aria-label="Motivo archiviazione">
<button class="btn" type="submit">Archivia</button></form><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div>

<hr><h3>Storico braccialetto e scansioni</h3>
<div class="pma4-tablewrap"><table><thead><tr><th>Codice</th><th>Stato/esito</th><th>Motivo/metodo</th><th>Operatore</th><th>Ora</th></tr></thead><tbody>
<?php foreach(($pma4Patient['bracelets']['history']??[]) as $b): ?><tr><td class="pma4-code"><?= $pma4H($b['codice_pubblico']) ?></td><td><?= $pma4H($b['stato']) ?></td><td><?= $pma4H($b['motivo']?:'-') ?></td><td><?= $pma4H($b['operatore_nome']?:'-') ?></td><td><?= $pma4H($b['recorded_at']) ?></td></tr><?php endforeach; ?>
<?php foreach(($pma4Patient['scans']??[]) as $sc): ?><tr><td class="pma4-code"><?= $pma4H($sc['codice_pubblico']?:'-') ?></td><td><?= $pma4H($sc['esito']) ?></td><td><?= $pma4H($sc['metodo']) ?></td><td><?= $pma4H($sc['operatore_nome']?:'-') ?></td><td><?= $pma4H($sc['recorded_at']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<hr><h3>Export scheda</h3>
<form method="post" action="pma_export.php" class="pma4-form">
  <?= $pma4Hidden('pma4_export') ?>
  <input type="hidden" name="patient_id" value="<?= (int)$pp['id'] ?>">
  <label>Formato<select name="format"><option value="fhir">FHIR R4 JSON</option><option value="csv">CSV</option><option value="xml">XML</option><option value="pdf">PDF watermark</option></select></label>
  <label>Base<select name="base_giuridica"><option>CURA</option><option>HANDOVER</option><option>RICHIESTA_PAZIENTE</option><option>OBBLIGO</option><option>ALTRO</option></select></label>
  <label>Finalita<input name="finalita" required></label>
  <label class="pma4-check"><input type="checkbox" name="minimizzato" value="1" checked> Minimizzato</label>
  <label>Modalita<select name="download"><option value="0">Anteprima</option><option value="1">Scarica</option></select></label>
  <button class="btn" type="submit" data-no-loading>Esporta scheda</button>
</form>
</div></details>
<?php endif; ?>
<?php if($pma4Mode==='dashboard'): ?></section><?php endif; ?>
