<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/OrganizationType.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }
User::requireAdmin();
$pdo = DB::pdo();
$msg = ''; $err = '';
Tenant::ensureTenantInfoSchema();
$isGeneral = User::isGeneralAdmin();
$comitatiList = Tenant::getAll();
if ($isGeneral) {
    $targetComitatoId = (int)($_POST['target_comitato_id'] ?? $_GET['comitato_id'] ?? Tenant::getCurrentId() ?? 1);
    if (!Tenant::getById($targetComitatoId)) $targetComitatoId = (int)(Tenant::getCurrentId() ?? 1);
} else {
    $targetComitatoId = (int)(User::getComitatoId() ?? 0);
}
$comitato = Tenant::getById($targetComitatoId);
if (!$comitato) { http_response_code(403); exit('Comitato non valido.'); }
User::requireComitatoAccess($targetComitatoId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'save_info') {
        $fields = [];
        foreach (['nome_esteso','indirizzo','cap','citta','provincia','codice_fiscale','partita_iva','sdi','pec','email','telefono','sito_web'] as $k) {
            $fields[$k] = trim((string)($_POST[$k] ?? ''));
        }
        $fields['provincia'] = strtoupper($fields['provincia']);
        $fields['codice_fiscale'] = strtoupper(preg_replace('/\s+/', '', $fields['codice_fiscale']));
        $fields['partita_iva'] = preg_replace('/\D+/', '', $fields['partita_iva']);
        $fields['sdi'] = strtoupper(preg_replace('/\s+/', '', $fields['sdi']));
        if ($fields['nome_esteso'] === '') $err = 'La denominazione estesa è obbligatoria.';
        elseif ($fields['cap'] !== '' && !preg_match('/^[0-9]{5}$/', $fields['cap'])) $err = 'CAP non valido: servono 5 cifre.';
        elseif ($fields['provincia'] !== '' && !preg_match('/^[A-Z]{2}$/', $fields['provincia'])) $err = 'Provincia non valida: servono 2 lettere.';
        elseif ($fields['codice_fiscale'] !== '' && !preg_match('/^[A-Z0-9]{11,16}$/', $fields['codice_fiscale'])) $err = 'Codice fiscale non valido.';
        elseif ($fields['partita_iva'] !== '' && !preg_match('/^[0-9]{11}$/', $fields['partita_iva'])) $err = 'Partita IVA non valida: servono 11 cifre.';
        elseif ($fields['sdi'] !== '' && !preg_match('/^[A-Z0-9]{7}$/', $fields['sdi'])) $err = 'Codice SDI non valido: servono 7 caratteri.';
        elseif ($fields['email'] !== '' && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) $err = 'Email non valida.';
        elseif ($fields['pec'] !== '' && !filter_var($fields['pec'], FILTER_VALIDATE_EMAIL)) $err = 'PEC non valida.';
        elseif ($fields['sito_web'] !== '' && !preg_match('#^https?://#i', $fields['sito_web'])) $err = 'Sito web non valido: deve iniziare con http:// o https://.';
        if ($err === '') {
            $legacy = $fields['partita_iva'] !== '' ? $fields['partita_iva'] : $fields['codice_fiscale'];
            $stmt = $pdo->prepare("INSERT INTO tenant_info
                (comitato_id,nome_esteso,indirizzo,cap,citta,provincia,codice_fiscale,partita_iva,piva_cf,sdi,pec,email,telefono,sito_web,updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
                ON DUPLICATE KEY UPDATE nome_esteso=VALUES(nome_esteso),indirizzo=VALUES(indirizzo),cap=VALUES(cap),citta=VALUES(citta),provincia=VALUES(provincia),codice_fiscale=VALUES(codice_fiscale),partita_iva=VALUES(partita_iva),piva_cf=VALUES(piva_cf),sdi=VALUES(sdi),pec=VALUES(pec),email=VALUES(email),telefono=VALUES(telefono),sito_web=VALUES(sito_web),updated_at=NOW()");
            if ($stmt->execute([$targetComitatoId,$fields['nome_esteso'],$fields['indirizzo'],$fields['cap'],$fields['citta'],$fields['provincia'],$fields['codice_fiscale'],$fields['partita_iva'],$legacy,$fields['sdi'],$fields['pec'],$fields['email'],$fields['telefono'],$fields['sito_web']])) {
                $msg = 'Identità e dati fiscali aggiornati con successo.';
                User::audit('tenant_info_aggiornata', 'comitato', $targetComitatoId);
            } else $err = 'Errore durante il salvataggio dei dati.';
        }
    } elseif ($action === 'upload_logo' || $action === 'upload_secondary_logo') {
        $key = $action === 'upload_logo' ? 'logo_file' : 'logo_secondario_file';
        if (!isset($_FILES[$key])) $err = 'Nessun file selezionato.';
        else {
            $result = $action === 'upload_logo'
                ? Tenant::saveLogo($targetComitatoId, $_FILES[$key])
                : Tenant::saveSecondaryLogo($targetComitatoId, $_FILES[$key]);
            if ($result['success']) {
                $msg = $result['message'];
                User::audit($action === 'upload_logo' ? 'tenant_logo_aggiornato' : 'tenant_logo_secondario_aggiornato', 'comitato', $targetComitatoId);
                $comitato = Tenant::getById($targetComitatoId);
            } else { $err = $result['message']; User::audit('upload_rifiutato','comitato',$targetComitatoId,'Logo: '.$err); }
        }
    } elseif ($action === 'reset_logo') {
        if (Tenant::resetLogo($targetComitatoId)) {
            $msg = $targetComitatoId === 1 ? 'Logo ripristinato al logo GEEM predefinito.' : 'Logo ripristinato al logo GEEM predefinito.';
            User::audit('tenant_logo_ripristinato', 'comitato', $targetComitatoId);
            $comitato = Tenant::getById($targetComitatoId);
        } else $err = 'Errore durante il ripristino del logo.';
    } elseif ($action === 'reset_secondary_logo') {
        if (Tenant::resetSecondaryLogo($targetComitatoId)) {
            $msg = 'Logo secondario rimosso.';
            User::audit('tenant_logo_secondario_rimosso', 'comitato', $targetComitatoId);
        } else $err = 'Errore durante la rimozione del logo secondario.';
    }
}
$currentLogo = Tenant::getLogoFor($targetComitatoId);
$secondaryLogo = Tenant::getSecondaryLogoFor($targetComitatoId);
$tenantInfo = Tenant::getInfo($targetComitatoId);
$orgType = OrganizationType::normalize($comitato['tipo_organizzazione'] ?? null);
$orgSingular = OrganizationType::singular($orgType);
$orgLabel = OrganizationType::label($orgType);
function h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Impostazioni Identità <?= h($orgSingular) ?> • GEEM Hub</title>
    <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <style>
        :root {
            --cri-red: #E30613;
            --cri-dark: #b2040f;
            --bg-base: #f5f5f7;
            --card-bg: #ffffff;
            --text-main: #1d1d1f;
            --text-muted: #64748b;
            --border-color: #d2d2d7;
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body { 
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; 
            background: var(--bg-base); 
            color: var(--text-main); 
            padding-bottom: 50px; 
        }

        .container {
            max-width: 900px;
            margin: 30px auto;
            padding: 0 16px;
        }

        .header-section {
            margin-bottom: 25px;
        }

        .header-section h1 {
            font-size: 1.7rem;
            font-weight: 700;
            color: var(--text-main);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .header-section p {
            color: var(--text-muted);
            font-size: 0.95rem;
            margin-top: 4px;
        }

        .card {
            background: var(--card-bg);
            border-radius: 16px;
            padding: 28px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.06);
            border: 1px solid rgba(210, 210, 215, 0.6);
            margin-bottom: 24px;
        }

        .card-title {
            font-size: 1.15rem;
            font-weight: 600;
            margin-bottom: 16px;
            display: flex;
            align-items: center;
            gap: 8px;
            color: #1d1d1f;
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 12px;
        }

        .alert {
            padding: 12px 16px;
            border-radius: 10px;
            margin-bottom: 20px;
            font-size: 0.95rem;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .alert-success { background: #d4edda; color: #155724; border: 1px solid #c3e6cb; }
        .alert-danger { background: #f8d7da; color: #721c24; border: 1px solid #f5c6cb; }

        .form-group {
            margin-bottom: 20px;
        }
        .form-group label {
            display: block;
            font-weight: 600;
            font-size: 0.9rem;
            margin-bottom: 6px;
            color: #1d1d1f;
        }

        .form-control {
            width: 100%;
            padding: 10px 14px;
            border-radius: 10px;
            border: 1px solid var(--border-color);
            font-size: 0.95rem;
            background: #fff;
        }
        .form-control:focus {
            outline: none;
            border-color: var(--cri-red);
            box-shadow: 0 0 0 3px rgba(227, 6, 19, 0.12);
        }

        .form-row {
            display: flex;
            gap: 15px;
        }
        .form-row .form-group {
            flex: 1;
        }

        .preview-wrapper {
            display: flex;
            align-items: center;
            justify-content: center;
            background: repeating-conic-gradient(#f0f0f2 0% 25%, #ffffff 0% 50%) 50% / 20px 20px;
            border: 2px dashed #ccd0d5;
            border-radius: 12px;
            padding: 30px;
            min-height: 160px;
            margin-bottom: 20px;
        }

        .preview-img {
            max-width: 280px;
            max-height: 130px;
            width: auto;
            height: auto;
            object-fit: contain;
        }

        .btn-group {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
        }

        .btn {
            padding: 10px 20px;
            border-radius: 10px;
            font-size: 0.95rem;
            font-weight: 600;
            border: 0;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s ease;
        }
        .btn-primary {
            background: var(--cri-red);
            color: #fff;
        }
        .btn-primary:hover { background: var(--cri-dark); }

        .btn-secondary {
            background: #e5e5ea;
            color: #1d1d1f;
        }
        .btn-secondary:hover { background: #d1d1d6; }

        .logo-grid{display:grid;grid-template-columns:1fr 1fr;gap:24px}.logo-card{min-width:0}@media(max-width:760px){.form-row{flex-direction:column}.logo-grid{grid-template-columns:1fr}.card{padding:20px}}
        .hint {
            font-size: 0.82rem;
            color: var(--text-muted);
            margin-top: 6px;
        }
    </style>
</head>
<body>

<?php require_once __DIR__ . '/nav.php'; ?>

<div class="container">
    <div class="header-section">
        <h1><i class="bi bi-building-gear" style="color: var(--cri-red);"></i> Identità e Impostazioni <?= h($orgSingular) ?></h1>
        <p>Loghi, intestazione fiscale e contatti usati in tutti i PDF di <?= h($comitato['nome']) ?></p>
    </div>

    <?php if (!empty($msg)): ?>
        <div class="alert alert-success"><i class="bi bi-check-circle-fill"></i> <?= htmlspecialchars($msg) ?></div>
    <?php endif; ?>
    <?php if (!empty($err)): ?>
        <div class="alert alert-danger"><i class="bi bi-exclamation-triangle-fill"></i> <?= htmlspecialchars($err) ?></div>
    <?php endif; ?>

    <?php if ($isGeneral): ?>
        <div class="card" style="padding: 20px; margin-bottom: 24px; background: #f8f9fa;">
            <form method="get" style="margin: 0;">
                <label for="comitato_search" style="font-weight: bold; margin-bottom: 8px; display: block;">Seleziona organizzazione da configurare (Admin Globale):</label>
                <input id="comitato_search" type="search" class="form-control" placeholder="Scrivi una parte del nome" data-comitato-target="comitato_select" autocomplete="off">
                <select id="comitato_select" name="comitato_id" class="form-control" onchange="this.form.submit()">
                    <?php foreach ($comitatiList as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= ((int)$c['id'] === $targetComitatoId) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($c['nome']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-title">
            <i class="bi bi-file-earmark-text"></i> Dati Anagrafici e Fiscali (Intestazioni PDF)
        </div>
        
        <form method="post">
<?= geem_csrf_field() ?>
            <input type="hidden" name="action" value="save_info">
            <input type="hidden" name="target_comitato_id" value="<?= $targetComitatoId ?>">

            <div class="form-group"><label>Denominazione estesa</label>
                <input type="text" name="nome_esteso" class="form-control" maxlength="255" required value="<?= h($tenantInfo['nome_esteso']) ?>" placeholder="Denominazione ufficiale completa">
                <div class="hint">Intestazione principale di tutti i PDF dell’organizzazione.</div></div>
            <div class="form-group"><label>Indirizzo sede</label>
                <input type="text" name="indirizzo" class="form-control" maxlength="255" value="<?= h($tenantInfo['indirizzo']) ?>" placeholder="Via e numero civico"></div>
            <div class="form-row">
                <div class="form-group"><label>CAP</label><input name="cap" class="form-control" maxlength="5" inputmode="numeric" value="<?= h($tenantInfo['cap']) ?>"></div>
                <div class="form-group"><label>Città</label><input name="citta" class="form-control" maxlength="120" value="<?= h($tenantInfo['citta']) ?>"></div>
                <div class="form-group"><label>Provincia</label><input name="provincia" class="form-control" maxlength="2" value="<?= h($tenantInfo['provincia']) ?>" placeholder="MI"></div>
            </div>
            <div class="form-row">
                <div class="form-group"><label>Codice fiscale</label><input name="codice_fiscale" class="form-control" maxlength="16" value="<?= h($tenantInfo['codice_fiscale']) ?>"></div>
                <div class="form-group"><label>Partita IVA</label><input name="partita_iva" class="form-control" maxlength="11" inputmode="numeric" value="<?= h($tenantInfo['partita_iva']) ?>"></div>
                <div class="form-group"><label>Codice SDI</label><input name="sdi" class="form-control" maxlength="7" value="<?= h($tenantInfo['sdi']) ?>"></div>
            </div>
            <div class="form-row">
                <div class="form-group"><label>PEC</label><input type="email" name="pec" class="form-control" maxlength="190" value="<?= h($tenantInfo['pec']) ?>"></div>
                <div class="form-group"><label>Email</label><input type="email" name="email" class="form-control" maxlength="190" value="<?= h($tenantInfo['email']) ?>"></div>
            </div>
            <div class="form-row">
                <div class="form-group"><label>Telefono</label><input type="tel" name="telefono" class="form-control" maxlength="60" value="<?= h($tenantInfo['telefono']) ?>"></div>
                <div class="form-group"><label>Sito web</label><input type="url" name="sito_web" class="form-control" maxlength="255" value="<?= h($tenantInfo['sito_web']) ?>" placeholder="https://..."></div>
            </div>
            <div class="btn-group">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-floppy-fill"></i> Salva identità <?= h($orgSingular) ?>
                </button>
            </div>
        </form>
    </div>

    <div class="logo-grid">
    <div class="card logo-card">
        <div class="card-title"><i class="bi bi-palette-fill"></i> Logo <?= h($orgSingular) ?></div>
        <div class="preview-wrapper"><img id="logoPreview" src="<?= h($currentLogo) ?>" alt="Anteprima logo organizzazione" class="preview-img"></div>
        <div class="hint"><?= !empty($comitato['logo_path']) ? 'Logo personalizzato dell’organizzazione.' : 'Logo GEEM predefinito.' ?></div>
        <form method="post" enctype="multipart/form-data" style="margin-top:16px">
<?= geem_csrf_field() ?>
            <input type="hidden" name="action" value="upload_logo"><input type="hidden" name="target_comitato_id" value="<?= $targetComitatoId ?>">
            <div class="form-group"><label for="logo_file">Carica logo <?= h($orgSingular) ?> (PNG, JPG, WEBP, max 4MB)</label>
            <input type="file" id="logo_file" name="logo_file" class="form-control" accept="image/png,image/jpeg,image/webp" required onchange="previewUpload(this,'logoPreview')"></div>
            <button type="submit" class="btn btn-primary"><i class="bi bi-cloud-arrow-up-fill"></i> Salva logo <?= h($orgSingular) ?></button>
        </form>
        <?php if (!empty($comitato['logo_path'])): ?>
        <form method="post" style="margin-top:12px" onsubmit="return confirm('Ripristinare il logo predefinito?')">
<?= geem_csrf_field() ?><input type="hidden" name="action" value="reset_logo"><input type="hidden" name="target_comitato_id" value="<?= $targetComitatoId ?>">
            <button type="submit" class="btn btn-secondary"><i class="bi bi-arrow-counterclockwise"></i> Ripristina predefinito</button></form>
        <?php endif; ?>
    </div>
    <div class="card logo-card">
        <div class="card-title"><i class="bi bi-images"></i> Logo secondario / SOL locale</div>
        <div class="preview-wrapper"><?php if ($secondaryLogo): ?><img id="secondaryLogoPreview" src="<?= h($secondaryLogo) ?>" alt="Anteprima logo secondario" class="preview-img"><?php else: ?><img id="secondaryLogoPreview" alt="" class="preview-img" style="display:none"><span class="hint">Nessun logo secondario: nei PDF resta solo il logo organizzazione<?= $targetComitatoId === 1 ? '' : '' ?>.</span><?php endif; ?></div>
        <form method="post" enctype="multipart/form-data" style="margin-top:16px">
<?= geem_csrf_field() ?>
            <input type="hidden" name="action" value="upload_secondary_logo"><input type="hidden" name="target_comitato_id" value="<?= $targetComitatoId ?>">
            <div class="form-group"><label for="logo_secondario_file">Carica logo secondario (PNG, JPG, WEBP, max 4MB)</label>
            <input type="file" id="logo_secondario_file" name="logo_secondario_file" class="form-control" accept="image/png,image/jpeg,image/webp" required onchange="previewUpload(this,'secondaryLogoPreview')"></div>
            <button type="submit" class="btn btn-primary"><i class="bi bi-cloud-arrow-up-fill"></i> Salva logo secondario</button>
        </form>
        <?php if ($secondaryLogo): ?>
        <form method="post" style="margin-top:12px" onsubmit="return confirm('Rimuovere il logo secondario?')">
<?= geem_csrf_field() ?><input type="hidden" name="action" value="reset_secondary_logo"><input type="hidden" name="target_comitato_id" value="<?= $targetComitatoId ?>">
            <button type="submit" class="btn btn-secondary"><i class="bi bi-trash"></i> Rimuovi logo secondario</button></form>
        <?php endif; ?>
    </div>
    </div>
</div>

<script>
function previewUpload(input,targetId) {
    if (input.files && input.files[0]) {
        const reader = new FileReader();
        reader.onload = function(e) {
            var img=document.getElementById(targetId); img.style.display='block'; img.src=e.target.result;
        }
        reader.readAsDataURL(input.files[0]);
    }
}
</script>

</body>
</html>