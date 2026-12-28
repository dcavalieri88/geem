<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
// Solo pagine mappa: OpenStreetMap richiede un Referer valido.
// strict-origin invia solo l'origine del sito, senza percorso o parametri.
header('Referrer-Policy: strict-origin-when-cross-origin');

ini_set('display_errors', 0);
error_reporting(E_ALL);

if (file_exists(__DIR__ . '/classes/DB.php')) {
    require_once __DIR__ . '/classes/DB.php';
}
if (file_exists(__DIR__ . '/classes/User.php')) {
    require_once __DIR__ . '/classes/User.php';
}

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    die("<div style='font-family:sans-serif; padding:20px; color:#fff; background:#0f172a; height:100vh;'><h2>Sessione non valida</h2><p>Accedi prima alla Dashboard e seleziona un evento attivo.</p></div>");
}

$eventId = (int)$_SESSION['active_event_id'];

if (isset($_GET['json'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        if (!class_exists('DB')) {
            echo json_encode([]);
            exit;
        }
        $pdo = DB::pdo();
        $pdo->exec("SET NAMES utf8mb4");

        $query = "
            SELECT sq.id AS squad_id, sq.nome_squadra, sq.codice_squadra,
                   st.token,
                   i.id AS intervento_id, i.titolo_attivita, i.indirizzo,
                   r.stato, r.lat AS latitudine, r.lng AS longitudine, r.accuracy AS accuratezza_metri, r.data_ora
            FROM event_squads sq
            INNER JOIN squad_tokens st ON sq.id = st.squad_id
            LEFT JOIN interventi i ON st.intervento_id = i.id
            LEFT JOIN registrazioni_stato r ON r.id = (
                SELECT id FROM registrazioni_stato WHERE event_squad_id = sq.id ORDER BY data_ora DESC, id DESC LIMIT 1
            )
            WHERE sq.event_id = ? AND st.token IS NOT NULL
            ORDER BY sq.id DESC
        ";
        $stmt = $pdo->prepare($query);
        $stmt->execute([$eventId]);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($data as &$op) {
            $op['operatore_id'] = $op['squad_id'];
            $cod = trim($op['codice_squadra'] ?? '');
            $nomeBase = $op['nome_squadra'] ?? 'Squadra';
            $op['nome_display'] = ($cod !== '') ? ($cod . ' | ' . $nomeBase) : $nomeBase;
        }
        unset($op);

        echo json_encode($data, JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode([]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title>Mappa Cartografica Monitor Secondario</title>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
        <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <style>
        html, body { margin: 0; padding: 0; width: 100%; height: 100%; overflow: hidden; background: #0f172a; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        #map { width: 100vw; height: 100vh; }
        
        .squad-label {
            background: #0f172a !important;
            color: #ffffff !important;
            border: 1px solid #38bdf8 !important;
            border-radius: 6px !important;
            font-weight: bold !important;
            font-size: 13px !important;
            padding: 4px 8px !important;
            box-shadow: 0 4px 10px rgba(0,0,0,0.4) !important;
        }
        .squad-label::before { border-top-color: #0f172a !important; }

        .custom-target-icon {
            background: transparent;
            border: none;
        }
    </style>
</head>
<body>

<div class="map-wrap" style="position:relative;width:100vw;height:100vh"><div id="map"></div><div id="mapTileError" class="map-tile-error" role="alert" style="position:absolute;inset:16px;z-index:600;display:none;place-items:center;padding:24px;border:2px dashed #f59e0b;border-radius:16px;background:rgba(255,251,235,.97);color:#451a03;text-align:center;font-family:system-ui,sans-serif"><div><h2 style="margin:0 0 8px">Mappa non disponibile</h2><p style="margin:0 auto 16px;max-width:520px;line-height:1.5">Il servizio cartografico OpenStreetMap non ha fornito le piastrelle.</p><button type="button" id="mapTileRetry" style="min-height:48px;padding:11px 22px;border:0;border-radius:11px;background:#b2040f;color:#fff;font:inherit;font-weight:800;cursor:pointer">Riprova</button></div></div></div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
<script>
const map = L.map('map').setView([41.9028, 12.4964], 6);

let osmLayer = null;
let osmTileErrors = 0;
function mostraErroreMappa() {
    const box = document.getElementById('mapTileError');
    if (box) { box.classList.add('visible'); box.style.display = 'grid'; }
    if (osmLayer && map.hasLayer(osmLayer)) map.removeLayer(osmLayer);
}
function nascondiErroreMappa() {
    const box = document.getElementById('mapTileError');
    if (box) { box.classList.remove('visible'); box.style.display = 'none'; }
}
async function caricaMappaOsm() {
    nascondiErroreMappa();
    osmTileErrors = 0;
    try {
        // Una sola piastrella di controllo: se OSM blocca, niente schermo
        // pieno di riquadri 403. Il Referer contiene solo l'origine.
        const probe = await fetch('https://tile.openstreetmap.org/6/33/23.png', {
            referrerPolicy: 'strict-origin-when-cross-origin',
            cache: 'default'
        });
        if (!probe.ok || probe.headers.get('x-blocked')) {
            mostraErroreMappa();
            return;
        }
    } catch (e) {
        // Se il controllo non e' leggibile, Leaflet prova comunque e
        // tileerror sotto gestisce un fallimento reale delle immagini.
    }
    if (!osmLayer) {
        osmLayer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a>'
        });
        osmLayer.on('tileerror', function() {
            osmTileErrors++;
            if (osmTileErrors >= 3) mostraErroreMappa();
        });
        osmLayer.on('tileload', function() { osmTileErrors = 0; nascondiErroreMappa(); });
    }
    if (!map.hasLayer(osmLayer)) osmLayer.addTo(map);
}
document.getElementById('mapTileRetry')?.addEventListener('click', caricaMappaOsm);
caricaMappaOsm();

let markers = {};
let targetMarkers = {};
let distanceLines = {};

function geocodificaIndirizzo(indirizzo, callback) {
    if (!indirizzo) return;
    let queryIndirizzo = indirizzo;
    const parti = indirizzo.split(',');
    if (parti.length > 3) {
        queryIndirizzo = parti.slice(-3).join(',').trim();
    }
    const url = 'https://nominatim.openstreetmap.org/search?format=json&q=' + encodeURIComponent(queryIndirizzo);
    fetch(url, { headers: { 'User-Agent': 'GEEM-Emergency-System' } })
        .then(res => res.json())
        .then(data => {
            if (data && data.length > 0) {
                callback(parseFloat(data[0].lat), parseFloat(data[0].lon));
            } else if (queryIndirizzo !== indirizzo) {
                const urlFallback = 'https://nominatim.openstreetmap.org/search?format=json&q=' + encodeURIComponent(parti[parti.length - 1].trim());
                fetch(urlFallback, { headers: { 'User-Agent': 'GEEM-Emergency-System' } })
                    .then(res => res.json())
                    .then(dataFb => {
                        if (dataFb && dataFb.length > 0) {
                            callback(parseFloat(dataFb[0].lat), parseFloat(dataFb[0].lon));
                        }
                    });
            }
        })
        .catch(err => console.error("Errore geocodifica:", err));
}

function escapeHtml(text) {
    if (!text) return '';
    return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function aggiornaMappa() {
    fetch('mappa_secondaria.php?json=1')
    .then(res => res.json())
    .then(data => {
        let bounds = [];

        if (!data || data.length === 0) return;

        data.forEach(op => {
            let squadraLat = null;
            let squadraLng = null;
            const nomeLabel = op.nome_display || op.nome_squadra;

            if (op.latitudine && op.longitudine) {
                squadraLat = parseFloat(op.latitudine);
                squadraLng = parseFloat(op.longitudine);
                bounds.push([squadraLat, squadraLng]);

                const testoEtichetta = `<b>${escapeHtml(nomeLabel)}</b> [${escapeHtml(op.stato || 'N/A')}]`;

                if (markers[op.operatore_id]) {
                    markers[op.operatore_id].setLatLng([squadraLat, squadraLng]);
                    markers[op.operatore_id].setTooltipContent(testoEtichetta);
                } else {
                    const marker = L.marker([squadraLat, squadraLng]).addTo(map);
                    marker.bindTooltip(testoEtichetta, { 
                        permanent: true, 
                        direction: 'top', 
                        className: 'squad-label',
                        offset: [0, -15]
                    });
                    markers[op.operatore_id] = marker;
                }
            }

            if (op.indirizzo && op.intervento_id) {
                const intId = op.intervento_id;
                const destTitolo = op.titolo_attivita;
                const destIndirizzo = op.indirizzo;
                const opId = op.operatore_id;

                if (targetMarkers[intId]) {
                    const targetLatLng = targetMarkers[intId].getLatLng();
                    bounds.push([targetLatLng.lat, targetLatLng.lng]);

                    if (squadraLat !== null && squadraLng !== null) {
                        if (distanceLines[opId]) {
                            distanceLines[opId].setLatLngs([[squadraLat, squadraLng], [targetLatLng.lat, targetLatLng.lng]]);
                        } else {
                            // Linea viola/magenta ad alto contrasto con tratteggio più marcato
                            distanceLines[opId] = L.polyline([[squadraLat, squadraLng], [targetLatLng.lat, targetLatLng.lng]], { color: '#7c3aed', weight: 4, dashArray: '8, 8' }).addTo(map);
                        }
                    }
                } else {
                    geocodificaIndirizzo(destIndirizzo, function(tLat, tLng) {
                        bounds.push([tLat, tLng]);
                        const targetIcon = L.divIcon({
                            className: 'custom-target-icon',
                            html: '<div style="background:#0284c7; color:white; padding:4px 8px; border-radius:4px; font-weight:bold; font-size:11px; white-space:nowrap; border:1px solid #38bdf8; box-shadow:0 2px 5px rgba(0,0,0,0.5);">&#127919; ' + escapeHtml(destTitolo) + '</div>',
                            iconSize: [120, 30]
                        });
                        const tMarker = L.marker([tLat, tLng], { icon: targetIcon }).addTo(map);
                        tMarker.bindPopup('<b>Obiettivo:</b> ' + escapeHtml(destTitolo) + '<br><b>Indirizzo:</b> ' + escapeHtml(destIndirizzo));
                        targetMarkers[intId] = tMarker;
                    });
                }
            }
        });

        if (bounds.length > 0 && !window.mapCentered) {
            map.fitBounds(bounds, { padding: [50, 50], maxZoom: 15 });
            window.mapCentered = true;
        }
    })
    .catch(err => console.error("Errore sincro mappa:", err));
}

aggiornaMappa();
setInterval(aggiornaMappa, 2000);
</script>

</body>
</html>