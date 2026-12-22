<?php
/**
 * PMA Fase 3 - helper PDF (evacuazioni, handover SBAR, logistica,
 * comunicazioni, moduli cartacei, trascrizioni).
 *
 * Includibile da pma_report_pdf.php (ramo type=paziente e type=comando,
 * gia' negati al viewer da canExport/canAggregate) e da qualsiasi report
 * che abbia dashboard/bundle Fase 3. Non stampa nulla da solo: espone
 * funzioni pure che restituiscono HTML compatibile con GeemPdf::writeHTML
 * (tabelle border/padding come Fase 0/1/2) e testo semplice SBAR/radio.
 *
 * Regole:
 * - $showNames=false: nessun nominativo (paziente, operatori, equipaggi,
 *   destinatari personali); restano codici PMA, codici modulo, ruoli,
 *   destinazioni e mezzi. I testi liberi (note, comunicazioni, SBAR) sono
 *   omessi o sostituiti da segnaposto, perche' possono contenere nomi.
 * - Bundle/dashboard con chiavi parziali o alias: lettura difensiva con
 *   pick/rows, come Fase 2. Forma canonica: vedi README.md.
 * - Nessun invio esterno: SBAR e riepilogo radio sono solo testo da
 *   leggere/copiare; la conferma (readback) e' un dato registrato.
 */

if (!function_exists('pma3_pdf_pick')) {
    function pma3_pdf_pick(array $src, array $keys, $default = null)
    {
        foreach ($keys as $k) {
            if (isset($src[$k]) && $src[$k] !== '' && $src[$k] !== null) return $src[$k];
        }
        return $default;
    }
}
if (!function_exists('pma3_pdf_rows')) {
    function pma3_pdf_rows(array $src, array $keys)
    {
        foreach ($keys as $k) {
            if (!empty($src[$k]) && is_array($src[$k])) {
                $v = $src[$k];
                $isList = array_keys($v) === range(0, count($v) - 1);
                return $isList ? $v : [$v];
            }
        }
        return [];
    }
}
if (!function_exists('pma3_pdf_h')) {
    function pma3_pdf_h($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('pma3_pdf_when')) {
    function pma3_pdf_when($v)
    {
        if (!$v) return '-';
        $t = strtotime((string)$v);
        return $t ? date('d/m H:i', $t) : (string)$v;
    }
}
if (!function_exists('pma3_pdf_name')) {
    function pma3_pdf_name($name, $showNames, $fallback = 'Operatore')
    {
        $name = trim((string)($name ?? ''));
        if (!$showNames) return $fallback;
        return $name !== '' ? $name : '-';
    }
}
if (!function_exists('pma3_pdf_free')) {
    /** Testo libero: con nomi nascosti non viene stampato (puo' contenere nomi). */
    function pma3_pdf_free($text, $showNames, $placeholder = 'Testo registrato in scheda')
    {
        $text = trim((string)($text ?? ''));
        if ($text === '') return '-';
        return $showNames ? $text : $placeholder;
    }
}
if (!function_exists('pma3_pdf_table')) {
    function pma3_pdf_table(array $headers, array $rows)
    {
        $html = '<table border="1" cellpadding="4" cellspacing="0" style="width:100%; font-size:8pt; border-color:#d2d2d7;">'
              . '<tr style="background-color:#f5f5f7;">';
        foreach ($headers as $hd) $html .= '<th>' . pma3_pdf_h($hd) . '</th>';
        $html .= '</tr>';
        if (!$rows) {
            $html .= '<tr><td colspan="' . count($headers) . '">Non registrato</td></tr>';
        }
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $cell) $html .= '<td>' . $cell . '</td>'; // celle gia' escapate dal chiamante
            $html .= '</tr>';
        }
        return $html . '</table><br>';
    }
}
if (!function_exists('pma3_pdf_title')) {
    function pma3_pdf_title($text)
    {
        return '<h3 style="color:#1d1d1f; font-size:10pt; border-bottom:1px solid #d2d2d7; padding-bottom:3px; margin-top:10px;">'
             . pma3_pdf_h($text) . '</h3>';
    }
}

/* ------------------------------------------------------------------ */
/* SBAR                                                                */
/* ------------------------------------------------------------------ */

/**
 * Normalizza lo SBAR da bundle/handover in righe [etichetta, valore].
 * Accetta: $bundle['sbar'] come array (situazione/background/valutazione/
 * raccomandazione o alias EN), come stringa gia' composta, oppure ultimo
 * handover con campi SBAR. In assenza, compone una base dai soli dati
 * registrati (codice, triage, evacuazione) marcando i campi mancanti:
 * non inventa contenuto clinico.
 */
if (!function_exists('pma3_pdf_sbar_rows')) {
    function pma3_pdf_sbar_rows(array $bundle, array $patient, $showNames = true)
    {
        $h = 'pma3_pdf_h';
        $sbar = pma3_pdf_pick($bundle, ['sbar', 'handover_sbar']);
        if (is_string($sbar) && trim($sbar) !== '') {
            return [['SBAR', pma3_pdf_free($sbar, $showNames, 'SBAR registrato in scheda (testo non stampato senza nominativi)')]];
        }
        $src = is_array($sbar) ? $sbar : [];
        if (!$src) {
            $handovers = pma3_pdf_rows($bundle, ['handovers', 'handover', 'passaggi']);
            foreach ($handovers as $ho) {
                if (is_array($ho) && (pma3_pdf_pick($ho, ['situazione', 'situation', 's']) || strtoupper((string)pma3_pdf_pick($ho, ['tipo', 'type'], '')) === 'SBAR')) { $src = $ho; break; }
            }
        }
        $evacRows = pma3_pdf_rows($bundle, ['evacuations', 'evacuazioni', 'evacuation', 'evacuazione']);
        $evac = $evacRows && is_array($evacRows[0]) ? $evacRows[0] : [];
        $code = (string)pma3_pdf_pick($patient, ['codice_pma', 'codice'], '-');
        $name = trim((string)($patient['cognome'] ?? '') . ' ' . (string)($patient['nome'] ?? ''));
        $triage = (string)pma3_pdf_pick($patient, ['codice_triage_attuale', 'triage'], '-');
        $dest = trim((string)pma3_pdf_pick($evac, ['destinazione_nome', 'destinazione', 'ospedale'], ''));
        $mezzo = trim((string)pma3_pdf_pick($evac, ['mezzo_codice', 'mezzo', 'vettore'], ''));
        $statoEvac = trim((string)pma3_pdf_pick($evac, ['stato', 'status'], ''));

        $situazione = pma3_pdf_pick($src, ['situazione', 'situation', 's']);
        if (!$situazione) {
            $situazione = 'Paziente ' . $code . ($showNames && $name !== '' ? ' (' . $name . ')' : '')
                . ', triage ' . $triage
                . ($statoEvac !== '' ? ', evacuazione ' . $statoEvac : '')
                . ($dest !== '' ? ' verso ' . $dest : '')
                . ($mezzo !== '' ? ' con mezzo ' . $mezzo : '') . '.';
        }
        $background = pma3_pdf_pick($src, ['background', 'anamnesi', 'contesto', 'b'], 'Non registrato: completare da scheda clinica Fase 2.');
        $valutazione = pma3_pdf_pick($src, ['valutazione', 'assessment', 'a'], 'Non registrata: completare da ultima valutazione ABCDE.');
        $raccomandazione = pma3_pdf_pick($src, ['raccomandazione', 'recommendation', 'r', 'richiesta'],
            $dest !== '' ? 'Trasferimento a ' . $dest . ($mezzo !== '' ? ' con ' . $mezzo : '') . '; conferma ricezione richiesta.'
                         : 'Non registrata: indicare destinazione/mezzo o azione richiesta.');

        return [
            ['S - Situazione', pma3_pdf_free($situazione, $showNames, 'Paziente ' . $code . ', triage ' . $triage . ($statoEvac !== '' ? ', evacuazione ' . $statoEvac : '') . ($dest !== '' ? ' verso ' . $dest : '') . '.')],
            ['B - Background', pma3_pdf_free($background, $showNames)],
            ['A - Valutazione', pma3_pdf_free($valutazione, $showNames)],
            ['R - Raccomandazione', pma3_pdf_free($raccomandazione, $showNames)],
        ];
    }
}

/** SBAR in testo semplice (una riga per sezione), per copia/lettura radio. */
if (!function_exists('pma3_pdf_sbar_text')) {
    function pma3_pdf_sbar_text(array $bundle, array $patient, $showNames = true)
    {
        $lines = [];
        foreach (pma3_pdf_sbar_rows($bundle, $patient, $showNames) as $r) {
            $lines[] = $r[0] . ': ' . $r[1];
        }
        $radio = pma3_pdf_pick($bundle, ['radio_summary', 'riepilogo_radio', 'testo_radio']);
        if (is_string($radio) && trim($radio) !== '') {
            $lines[] = 'Radio: ' . pma3_pdf_free($radio, $showNames);
        }
        return implode("\n", $lines);
    }
}

/* ------------------------------------------------------------------ */
/* Sezioni paziente                                                    */
/* ------------------------------------------------------------------ */

/**
 * Sezioni Fase 3 per la scheda paziente PDF: evacuazione, handover/SBAR,
 * comunicazioni collegate, moduli cartacei e trascrizioni.
 * $bundle = PmaFase3::patientBundle (chiavi parziali tollerate).
 */
if (!function_exists('pma3_pdf_sections')) {
    function pma3_pdf_sections(array $bundle, array $patient, $showNames = true)
    {
        $h = 'pma3_pdf_h';
        $html = '';

        $html .= pma3_pdf_title('EVACUAZIONE E TRASFERIMENTO');
        $rows = [];
        foreach (pma3_pdf_rows($bundle, ['evacuations', 'evacuazioni', 'evacuation', 'evacuazione']) as $e) {
            if (!is_array($e)) continue;
            $rows[] = [
                '<b>' . $h(pma3_pdf_pick($e, ['stato', 'status'], '-')) . '</b>'
                    . '<br>Priorita ' . $h(pma3_pdf_pick($e, ['priorita', 'priority'], '-'))
                    . (pma3_pdf_pick($e, ['codice_missione', 'missione']) ? '<br>Missione ' . $h(pma3_pdf_pick($e, ['codice_missione', 'missione'])) : ''),
                $h(trim((string)pma3_pdf_pick($e, ['destinazione_tipo', 'tipo_destinazione'], '') . ' ' . (string)pma3_pdf_pick($e, ['destinazione_nome', 'destinazione', 'ospedale'], '-')))
                    . '<br>Mezzo: ' . $h(trim((string)pma3_pdf_pick($e, ['mezzo_tipo'], '') . ' ' . (string)pma3_pdf_pick($e, ['mezzo_codice', 'mezzo', 'vettore'], '-')))
                    . ($showNames && pma3_pdf_pick($e, ['equipaggio', 'equipaggio_nome']) ? '<br>Equipaggio: ' . $h(pma3_pdf_pick($e, ['equipaggio', 'equipaggio_nome'])) : ''),
                'Pronta ' . $h(pma3_pdf_when(pma3_pdf_pick($e, ['pronta_at', 'ready_at'])))
                    . '<br>Assegnata ' . $h(pma3_pdf_when(pma3_pdf_pick($e, ['assegnata_at', 'assigned_at'])))
                    . '<br>Partenza ' . $h(pma3_pdf_when(pma3_pdf_pick($e, ['partenza_at', 'departed_at'])))
                    . '<br>Arrivo ' . $h(pma3_pdf_when(pma3_pdf_pick($e, ['arrivo_at', 'arrived_at'])))
                    . '<br>Consegna ' . $h(pma3_pdf_when(pma3_pdf_pick($e, ['consegna_at', 'handover_at', 'delivered_at']))),
                $h(pma3_pdf_free(pma3_pdf_pick($e, ['note', 'note_evacuzione']), $showNames))
                    . '<br>Resp. ' . $h(pma3_pdf_name(pma3_pdf_pick($e, ['responsabile_nome', 'operatore_nome']), $showNames)),
            ];
        }
        $html .= pma3_pdf_table(['Stato', 'Destinazione / mezzo', 'Tempi', 'Note / responsabile'], $rows);

        $html .= pma3_pdf_title('HANDOVER SBAR');
        $sbarRows = [];
        foreach (pma3_pdf_sbar_rows($bundle, $patient, $showNames) as $r) {
            $sbarRows[] = ['<b>' . $h($r[0]) . '</b>', $h($r[1])];
        }
        $html .= pma3_pdf_table(['Sezione', 'Contenuto'], $sbarRows);

        $rows = [];
        foreach (pma3_pdf_rows($bundle, ['handovers', 'handover', 'passaggi']) as $ho) {
            if (!is_array($ho)) continue;
            $rows[] = [
                $h(pma3_pdf_when(pma3_pdf_pick($ho, ['recorded_at', 'created_at', 'ora']))),
                '<b>' . $h(pma3_pdf_pick($ho, ['tipo', 'type'], 'SBAR')) . '</b> ' . $h(pma3_pdf_pick($ho, ['stato', 'status'], '-'))
                    . '<br>Canale: ' . $h(pma3_pdf_pick($ho, ['canale', 'channel'], '-'))
                    . '<br>A: ' . $h(pma3_pdf_name(pma3_pdf_pick($ho, ['destinatario', 'destinatario_nome', 'a']), $showNames, 'Destinatario registrato')),
                'Da ' . $h(pma3_pdf_name(pma3_pdf_pick($ho, ['operatore_nome', 'da_nome', 'da']), $showNames))
                    . '<br>Conferma/readback: ' . $h(pma3_pdf_pick($ho, ['readback', 'conferma_testo']) ? pma3_pdf_free(pma3_pdf_pick($ho, ['readback', 'conferma_testo']), $showNames, 'registrata') : '-')
                    . ' ' . $h(pma3_pdf_when(pma3_pdf_pick($ho, ['confermata_at', 'confirmed_at'])))
                    . ' ' . $h(pma3_pdf_name(pma3_pdf_pick($ho, ['confermata_da_nome', 'confermata_da']), $showNames, '')),
            ];
        }
        $html .= pma3_pdf_table(['Ora', 'Handover', 'Operatore / conferma'], $rows);

        $html .= pma3_pdf_title('COMUNICAZIONI COLLEGATE');
        $rows = [];
        foreach (pma3_pdf_rows($bundle, ['communications', 'comunicazioni']) as $c) {
            if (!is_array($c)) continue;
            $rows[] = [
                $h(pma3_pdf_when(pma3_pdf_pick($c, ['recorded_at', 'created_at', 'ora']))),
                '<b>' . $h(pma3_pdf_pick($c, ['canale', 'channel'], '-')) . '</b> ' . $h(pma3_pdf_pick($c, ['direzione', 'direction'], ''))
                    . '<br>' . $h(pma3_pdf_pick($c, ['stato', 'status'], '-')) . ' - priorita ' . $h(pma3_pdf_pick($c, ['priorita', 'priority'], '-')),
                $h(pma3_pdf_free(pma3_pdf_pick($c, ['oggetto', 'subject']), $showNames, 'Oggetto registrato')),
                $h(pma3_pdf_free(pma3_pdf_pick($c, ['testo', 'text', 'note']), $showNames)),
            ];
        }
        $html .= pma3_pdf_table(['Ora', 'Canale', 'Oggetto', 'Testo'], $rows);

        $html .= pma3_pdf_title('MODULI CARTACEI E TRASCRIZIONI');
        $rows = [];
        foreach (pma3_pdf_rows($bundle, ['paper_forms', 'paperForms', 'moduli', 'moduli_cartacei']) as $m) {
            if (!is_array($m)) continue;
            $rows[] = [
                '<b>' . $h(pma3_pdf_pick($m, ['codice', 'code', 'numero'], '-')) . '</b>',
                $h(pma3_pdf_pick($m, ['tipo', 'type'], '-')) . '<br>' . $h(pma3_pdf_pick($m, ['stato', 'status'], '-')),
                'Emesso ' . $h(pma3_pdf_when(pma3_pdf_pick($m, ['emesso_at', 'issued_at', 'created_at'])))
                    . '<br>Rientrato ' . $h(pma3_pdf_when(pma3_pdf_pick($m, ['rientrato_at', 'returned_at']))),
                $h(pma3_pdf_name(pma3_pdf_pick($m, ['assegnato_a_nome', 'assegnato_a']), $showNames, 'Assegnatario registrato')),
            ];
        }
        foreach (pma3_pdf_rows($bundle, ['transcriptions', 'trascrizioni']) as $t) {
            if (!is_array($t)) continue;
            $rows[] = [
                '<b>Trascrizione</b> ' . $h(pma3_pdf_pick($t, ['modulo_codice', 'codice_modulo'], '')),
                $h(pma3_pdf_pick($t, ['stato', 'status'], '-')),
                'Trascritta ' . $h(pma3_pdf_when(pma3_pdf_pick($t, ['recorded_at', 'created_at'])))
                    . '<br>Verificata ' . $h(pma3_pdf_when(pma3_pdf_pick($t, ['verificata_at', 'verified_at']))),
                'Da ' . $h(pma3_pdf_name(pma3_pdf_pick($t, ['trascritto_da_nome', 'trascritto_da', 'operatore_nome']), $showNames))
                    . '<br>Verifica ' . $h(pma3_pdf_name(pma3_pdf_pick($t, ['verificata_da_nome', 'verificata_da']), $showNames, '-'))
                    . (pma3_pdf_pick($t, ['note_discrepanze', 'discrepanze']) ? '<br>Discrepanze: ' . $h(pma3_pdf_free(pma3_pdf_pick($t, ['note_discrepanze', 'discrepanze']), $showNames, 'registrate')) : ''),
            ];
        }
        $html .= pma3_pdf_table(['Modulo', 'Tipo / stato', 'Tempi', 'Assegnazione / verifica'], $rows);

        return $html;
    }
}

/* ------------------------------------------------------------------ */
/* Sezioni comando                                                     */
/* ------------------------------------------------------------------ */

/**
 * Sezioni Fase 3 per il report comando PDF: evacuazioni per stato e
 * destinazione, logistica sotto scorta e scadenze, comunicazioni aperte,
 * registro moduli cartacei e trascrizioni da verificare.
 * $dashboard = PmaFase3::dashboard (chiavi parziali tollerate).
 */
if (!function_exists('pma3_pdf_command_sections')) {
    function pma3_pdf_command_sections(array $dashboard, $showNames = true)
    {
        $h = 'pma3_pdf_h';
        $html = '';

        $evacs = pma3_pdf_rows($dashboard, ['evacuations', 'evacuazioni']);
        $logistics = (isset($dashboard['logistics']) && is_array($dashboard['logistics'])) ? $dashboard['logistics']
            : ((isset($dashboard['logistica']) && is_array($dashboard['logistica'])) ? $dashboard['logistica'] : []);
        $items = pma3_pdf_rows($logistics, ['items', 'articoli', 'voci']);
        if (!$items) $items = pma3_pdf_rows($dashboard, ['logistics_items', 'logistica_items', 'items']);
        $movements = pma3_pdf_rows($logistics, ['movements', 'movimenti']);
        if (!$movements) $movements = pma3_pdf_rows($dashboard, ['logistics_movements', 'movimenti']);
        $comms = pma3_pdf_rows($dashboard, ['communications', 'comunicazioni']);
        $forms = pma3_pdf_rows($dashboard, ['paper_forms', 'paperForms', 'moduli', 'moduli_cartacei']);
        $transcriptions = pma3_pdf_rows($dashboard, ['transcriptions', 'trascrizioni']);

        $byState = [];
        $byDest = [];
        foreach ($evacs as $e) {
            if (!is_array($e)) continue;
            $st = (string)pma3_pdf_pick($e, ['stato', 'status'], 'N.D.');
            $byState[$st] = ($byState[$st] ?? 0) + 1;
            $dest = trim((string)pma3_pdf_pick($e, ['destinazione_nome', 'destinazione', 'ospedale'], ''));
            if ($dest !== '') $byDest[$dest] = ($byDest[$dest] ?? 0) + 1;
        }
        $html .= pma3_pdf_title('EVACUAZIONI');
        $summary = [];
        foreach ($byState as $st => $n) $summary[] = $st . ': ' . $n;
        $destSummary = [];
        foreach ($byDest as $dest => $n) $destSummary[] = $dest . ': ' . $n;
        $html .= '<p style="font-size:8pt;">Totale ' . count($evacs)
            . ($summary ? ' | ' . $h(implode(' | ', $summary)) : '')
            . ($destSummary ? '<br>Destinazioni: ' . $h(implode(' | ', $destSummary)) : '') . '</p>';
        $rows = [];
        foreach ($evacs as $e) {
            if (!is_array($e)) continue;
            $name = trim((string)($e['cognome'] ?? '') . ' ' . (string)($e['nome'] ?? ''));
            $rows[] = [
                '<b>' . $h(pma3_pdf_pick($e, ['codice_pma', 'codice'], '-')) . '</b> ' . $h(pma3_pdf_pick($e, ['triage', 'codice_triage_attuale'], ''))
                    . ($showNames && $name !== '' ? '<br>' . $h($name) : ''),
                '<b>' . $h(pma3_pdf_pick($e, ['stato', 'status'], '-')) . '</b><br>Priorita ' . $h(pma3_pdf_pick($e, ['priorita', 'priority'], '-')),
                $h(pma3_pdf_pick($e, ['destinazione_nome', 'destinazione', 'ospedale'], '-'))
                    . '<br>Mezzo ' . $h(pma3_pdf_pick($e, ['mezzo_codice', 'mezzo', 'vettore'], '-')),
                'Pronta ' . $h(pma3_pdf_when(pma3_pdf_pick($e, ['pronta_at', 'ready_at'])))
                    . '<br>Partenza ' . $h(pma3_pdf_when(pma3_pdf_pick($e, ['partenza_at', 'departed_at'])))
                    . '<br>Arrivo ' . $h(pma3_pdf_when(pma3_pdf_pick($e, ['arrivo_at', 'arrived_at']))),
            ];
        }
        $html .= pma3_pdf_table(['Paziente', 'Stato', 'Destinazione / mezzo', 'Tempi'], $rows);

        $html .= pma3_pdf_title('LOGISTICA PMA');
        $rows = [];
        foreach ($items as $it) {
            if (!is_array($it)) continue;
            $qty = pma3_pdf_pick($it, ['quantita', 'qty', 'giacenza']);
            $min = pma3_pdf_pick($it, ['scorta_minima', 'minima', 'soglia']);
            $low = is_numeric($qty) && is_numeric($min) && ($qty + 0) < ($min + 0);
            $rows[] = [
                '<b>' . $h(pma3_pdf_pick($it, ['nome', 'name', 'descrizione'], '-')) . '</b>'
                    . '<br>' . $h(pma3_pdf_pick($it, ['codice', 'code'], '')) . ' - ' . $h(pma3_pdf_pick($it, ['categoria', 'category'], '')),
                $h($qty ?? '-') . ' ' . $h(pma3_pdf_pick($it, ['unita', 'unit'], ''))
                    . ' (min ' . $h($min ?? '-') . ')' . ($low ? ' <b>[SOTTO SCORTA]</b>' : ''),
                'Lotto ' . $h(pma3_pdf_pick($it, ['lotto', 'batch'], '-'))
                    . '<br>Scadenza ' . $h(pma3_pdf_when(pma3_pdf_pick($it, ['scadenza', 'scadenza_at', 'expiry']))),
                $h(pma3_pdf_pick($it, ['ubicazione', 'location', 'posizione'], '-'))
                    . '<br>' . $h(pma3_pdf_pick($it, ['stato', 'status'], '')),
            ];
        }
        $html .= pma3_pdf_table(['Articolo', 'Giacenza', 'Lotto / scadenza', 'Ubicazione'], $rows);
        $rows = [];
        foreach (array_slice($movements, 0, 50) as $mv) {
            if (!is_array($mv)) continue;
            $rows[] = [
                $h(pma3_pdf_when(pma3_pdf_pick($mv, ['recorded_at', 'created_at', 'ora']))),
                '<b>' . $h(pma3_pdf_pick($mv, ['tipo', 'type'], '-')) . '</b> ' . $h(pma3_pdf_pick($mv, ['quantita', 'qty'], '-')),
                $h(pma3_pdf_pick($mv, ['articolo_nome', 'item_nome', 'nome'], '-')),
                $h(pma3_pdf_free(pma3_pdf_pick($mv, ['motivo', 'note', 'riferimento']), $showNames, 'Motivo registrato'))
                    . '<br>' . $h(pma3_pdf_name(pma3_pdf_pick($mv, ['operatore_nome', 'operatore']), $showNames)),
            ];
        }
        $html .= pma3_pdf_table(['Ora', 'Movimento', 'Articolo', 'Motivo / operatore'], $rows);

        $html .= pma3_pdf_title('COMUNICAZIONI');
        $rows = [];
        foreach (array_slice($comms, 0, 50) as $c) {
            if (!is_array($c)) continue;
            $rows[] = [
                $h(pma3_pdf_when(pma3_pdf_pick($c, ['recorded_at', 'created_at', 'ora']))),
                '<b>' . $h(pma3_pdf_pick($c, ['canale', 'channel'], '-')) . '</b> ' . $h(pma3_pdf_pick($c, ['direzione', 'direction'], ''))
                    . '<br>' . $h(pma3_pdf_pick($c, ['stato', 'status'], '-')) . ' - ' . $h(pma3_pdf_pick($c, ['priorita', 'priority'], '-')),
                $h(pma3_pdf_pick($c, ['codice_pma', 'codice'], '')),
                $h(pma3_pdf_free(pma3_pdf_pick($c, ['oggetto', 'subject']), $showNames, 'Oggetto registrato'))
                    . '<br>' . $h(pma3_pdf_free(pma3_pdf_pick($c, ['testo', 'text']), $showNames)),
            ];
        }
        $html .= pma3_pdf_table(['Ora', 'Canale / stato', 'Codice', 'Oggetto / testo'], $rows);

        $html .= pma3_pdf_title('CARTACEO OFFLINE E TRASCRIZIONI');
        $formByState = [];
        foreach ($forms as $m) {
            if (!is_array($m)) continue;
            $st = (string)pma3_pdf_pick($m, ['stato', 'status'], 'N.D.');
            $formByState[$st] = ($formByState[$st] ?? 0) + 1;
        }
        $pending = 0;
        foreach ($transcriptions as $t) {
            if (is_array($t) && strtoupper((string)pma3_pdf_pick($t, ['stato', 'status'], '')) === 'DA_VERIFICARE') $pending++;
        }
        $fs = [];
        foreach ($formByState as $st => $n) $fs[] = $st . ': ' . $n;
        $html .= '<p style="font-size:8pt;">Moduli ' . count($forms)
            . ($fs ? ' | ' . $h(implode(' | ', $fs)) : '')
            . ' | Trascrizioni da verificare: ' . $pending . '</p>';
        $rows = [];
        foreach ($forms as $m) {
            if (!is_array($m)) continue;
            $rows[] = [
                '<b>' . $h(pma3_pdf_pick($m, ['codice', 'code', 'numero'], '-')) . '</b>',
                $h(pma3_pdf_pick($m, ['tipo', 'type'], '-')) . '<br>' . $h(pma3_pdf_pick($m, ['stato', 'status'], '-')),
                $h(pma3_pdf_pick($m, ['codice_pma', 'paziente_codice'], '')),
                'Emesso ' . $h(pma3_pdf_when(pma3_pdf_pick($m, ['emesso_at', 'issued_at', 'created_at'])))
                    . '<br>Rientrato ' . $h(pma3_pdf_when(pma3_pdf_pick($m, ['rientrato_at', 'returned_at']))),
            ];
        }
        $html .= pma3_pdf_table(['Codice modulo', 'Tipo / stato', 'Codice paziente', 'Tempi'], $rows);

        return $html;
    }
}
