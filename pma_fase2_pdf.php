<?php
/**
 * PMA Fase 2 - helper PDF/handover (staging, non pubblicato).
 *
 * Includibile da pma_report_pdf.php (ramo type=paziente, gia' negato al viewer
 * da canExport) e da qualsiasi report che abbia il bundle Fase 2.
 * Non stampa nulla da solo: espone funzioni pure che restituiscono HTML
 * compatibile con GeemPdf::writeHTML (tabelle border/padding come Fase 0/1)
 * e righe testuali per handover verbale/SBAR.
 *
 * Regole:
 * - $showNames=false: nessun nominativo (paziente, operatori, familiari);
 *   resta il codice PMA, la relazione del familiare e il ruolo.
 * - Valori critici marcati anche in testo [CRITICO]/[attenzione], leggibili
 *   in stampa bianco e nero.
 * - Nessun dosaggio raccomandato: compaiono solo dose/via registrate.
 * Forma del bundle $pma2: vedi README.md (alias tollerati come nella UI).
 */

if (!function_exists('pma2_pdf_pick')) {
    function pma2_pdf_pick(array $src, array $keys, $default = null)
    {
        foreach ($keys as $k) {
            if (isset($src[$k]) && $src[$k] !== '' && $src[$k] !== null) return $src[$k];
        }
        return $default;
    }
}
if (!function_exists('pma2_pdf_rows')) {
    function pma2_pdf_rows(array $src, array $keys)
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
if (!function_exists('pma2_pdf_h')) {
    function pma2_pdf_h($v) { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('pma2_pdf_when')) {
    function pma2_pdf_when($v)
    {
        if (!$v) return '-';
        $t = strtotime((string)$v);
        return $t ? date('d/m H:i', $t) : (string)$v;
    }
}
if (!function_exists('pma2_pdf_flag')) {
    /** Marcatore testuale di criticita' (solo evidenza, nessuna indicazione terapeutica). */
    function pma2_pdf_flag($kind, $v)
    {
        if ($v === null || $v === '' || !is_numeric($v)) return '';
        $n = $v + 0; $red = false; $amber = false;
        switch ($kind) {
            case 'spo2':   $red = $n < 90;             $amber = $n >= 90 && $n <= 93; break;
            case 'fr':     $red = $n <= 8 || $n >= 30; $amber = ($n >= 9 && $n <= 11) || ($n >= 21 && $n <= 29); break;
            case 'fc':     $red = $n < 40 || $n > 130; $amber = ($n >= 40 && $n <= 50) || ($n >= 91 && $n <= 130); break;
            case 'pas':    $red = $n <= 90 || $n >= 220; $amber = ($n >= 91 && $n <= 110) || ($n >= 180 && $n < 220); break;
            case 'gcs':    $red = $n <= 8;             $amber = $n >= 9 && $n <= 12; break;
            case 'temp':   $red = $n < 35 || $n >= 39.5; $amber = ($n >= 35 && $n <= 36) || ($n >= 38.1 && $n < 39.5); break;
            case 'glic':   $red = $n < 70 || $n > 300; $amber = $n >= 70 && $n <= 80; break;
            case 'dolore': $red = $n >= 7;             $amber = $n >= 4 && $n < 7; break;
            case 'news2':  $red = $n >= 7;             $amber = $n >= 5 && $n < 7; break;
            case 'qsofa':  $red = $n >= 2;             $amber = $n == 1; break;
        }
        return $red ? ' [CRITICO]' : ($amber ? ' [attenzione]' : '');
    }
}
if (!function_exists('pma2_pdf_name')) {
    function pma2_pdf_name($name, $showNames, $fallback = 'Operatore')
    {
        $name = trim((string)($name ?? ''));
        if (!$showNames) return $fallback;
        return $name !== '' ? $name : '-';
    }
}
if (!function_exists('pma2_pdf_table')) {
    function pma2_pdf_table(array $headers, array $rows)
    {
        $html = '<table border="1" cellpadding="4" cellspacing="0" style="width:100%; font-size:8pt; border-color:#d2d2d7;">'
              . '<tr style="background-color:#f5f5f7;">';
        foreach ($headers as $hd) $html .= '<th>' . pma2_pdf_h($hd) . '</th>';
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
if (!function_exists('pma2_pdf_title')) {
    function pma2_pdf_title($text)
    {
        return '<h3 style="color:#1d1d1f; font-size:10pt; border-bottom:1px solid #d2d2d7; padding-bottom:3px; margin-top:10px;">'
             . pma2_pdf_h($text) . '</h3>';
    }
}

/**
 * Righe di sintesi handover: array di [etichetta, valore] in testo semplice.
 * Usabili come tabella di testa nel PDF o lette per il passaggio verbale.
 */
if (!function_exists('pma2_pdf_handover_rows')) {
    function pma2_pdf_handover_rows(array $pma2, array $patient, $showNames = true)
    {
        $abcde = pma2_pdf_rows($pma2, ['abcde', 'abcde_assessments', 'assessments', 'valutazioni']);
        $latest = (isset($pma2['latest']) && is_array($pma2['latest'])) ? $pma2['latest'] : [];
        $last = pma2_pdf_pick($latest, ['abcde', 'assessment']) ?: ($abcde ? $abcde[0] : []);
        if (!is_array($last)) $last = [];
        $oxygen = pma2_pdf_rows($pma2, ['oxygen', 'oxygen_therapy', 'ossigeno', 'ventilazione']);
        $o2 = null;
        foreach ($oxygen as $o) {
            if (is_array($o) && !pma2_pdf_pick($o, ['stopped_at', 'ended_at', 'fine_at'])) { $o2 = $o; break; }
        }
        $vulnRows = pma2_pdf_rows($pma2, ['vulnerable', 'vulnerability', 'vulnerabilita', 'vulnerabili']);
        $vuln = $vulnRows ? $vulnRows[0] : [];
        $consent = pma2_pdf_rows($pma2, ['consent', 'consents', 'consenso', 'consensi']);
        $next = pma2_pdf_pick($pma2, ['next_reassessment_at', 'prossima_rivalutazione_at'])
            ?: ($patient['pma_next_reassessment_at'] ?? null);

        $num = static function (array $r, array $keys) {
            $v = pma2_pdf_pick($r, $keys);
            return ($v === null || !is_numeric($v)) ? null : $v + 0;
        };
        $news2 = $num($latest, ['news2', 'news2_score']);
        if ($news2 === null) $news2 = $num($last, ['news2', 'news2_score']);
        $qsofa = $num($latest, ['qsofa', 'qsofa_score']);
        if ($qsofa === null) $qsofa = $num($last, ['qsofa', 'qsofa_score']);

        $vital = static function ($label, $kind, $val, $unit = '') {
            return $val === null ? null : $label . ' ' . $val . $unit . pma2_pdf_flag($kind, $val);
        };
        $vitals = array_filter([
            $vital('FR', 'fr', $num($last, ['frequenza_respiratoria', 'fr', 'rr']), '/min'),
            $vital('SpO2', 'spo2', $num($last, ['spo2', 'spo2_o2', 'spo2_aria']), '%'),
            $vital('FC', 'fc', $num($last, ['frequenza_cardiaca', 'fc', 'hr']), '/min'),
            ($num($last, ['pa_sistolica', 'pas']) !== null
                ? 'PA ' . $num($last, ['pa_sistolica', 'pas']) . '/' . ($num($last, ['pa_diastolica', 'pad']) ?? '-')
                  . pma2_pdf_flag('pas', $num($last, ['pa_sistolica', 'pas'])) : null),
            $vital('GCS', 'gcs', $num($last, ['gcs', 'gcs_totale'])),
            $vital('Temp', 'temp', $num($last, ['temperatura', 'temp']), ' C'),
            $vital('Glicemia', 'glic', $num($last, ['glicemia'])),
            $vital('Dolore', 'dolore', $num($last, ['dolore']), '/10'),
        ]);

        $flags = ['minore' => 'minore', 'anziano_fragile' => 'anziano fragile', 'gravidanza' => 'gravidanza',
            'disabilita' => 'disabilita', 'barriera_linguistica' => 'barriera linguistica',
            'salute_mentale' => 'salute mentale', 'senza_dimora' => 'senza dimora',
            'vittima_violenza' => 'possibile vittima di violenza', 'dipendenze' => 'dipendenze',
            'isolamento' => 'isolamento sociale', 'altro' => 'altra vulnerabilita'];
        $active = [];
        foreach ($flags as $k => $label) { if (!empty($vuln[$k])) $active[] = $label; }
        if (!empty($vuln['flags']) && is_array($vuln['flags'])) {
            foreach ($vuln['flags'] as $f) { if (isset($flags[$f])) $active[] = $flags[$f]; }
        }

        $rows = [];
        $rows[] = ['Paziente', trim((string)($patient['codice_pma'] ?? '-'))
            . ($showNames ? ' - ' . trim(($patient['cognome'] ?? '') . ' ' . ($patient['nome'] ?? '')) : '')
            . ' | Triage ' . ($patient['codice_triage_attuale'] ?? '-')];
        $rows[] = ['Allergie', trim((string)($patient['allergie'] ?? '')) !== ''
            ? trim((string)$patient['allergie']) : 'NON REGISTRATE - verificare'];
        $rows[] = ['Ultima valutazione ABCDE', $last
            ? pma2_pdf_when(pma2_pdf_pick($last, ['recorded_at', 'created_at']))
              . ($vitals ? ' | ' . implode(' | ', $vitals) : ' | vitali non registrati')
            : 'Non registrata'];
        $rows[] = ['NEWS2 / qSOFA (supporto rivalutazione)',
            ($news2 === null ? 'NEWS2 n.d.' : 'NEWS2 ' . $news2 . pma2_pdf_flag('news2', $news2))
            . ' | ' . ($qsofa === null ? 'qSOFA n.d.' : 'qSOFA ' . $qsofa . pma2_pdf_flag('qsofa', $qsofa))];
        $rows[] = ['Ossigeno in corso', $o2
            ? trim((string)pma2_pdf_pick($o2, ['dispositivo', 'device'], '')
                . ' ' . (pma2_pdf_pick($o2, ['flusso_l_min', 'flusso']) ? pma2_pdf_pick($o2, ['flusso_l_min', 'flusso']) . ' L/min' : '')
                . ' ' . (pma2_pdf_pick($o2, ['fio2']) ? 'FiO2 ' . pma2_pdf_pick($o2, ['fio2']) . '%' : '')
                . ' da ' . pma2_pdf_when(pma2_pdf_pick($o2, ['started_at', 'recorded_at', 'inizio_at'])))
            : 'Nessuno registrato (aria ambiente se non diversamente indicato)'];
        $rows[] = ['Vulnerabilita', $active ? implode(', ', array_unique($active)) : 'Nessuna registrata'];
        $lastConsent = $consent ? $consent[0] : null;
        $rows[] = ['Consenso / rifiuto', is_array($lastConsent)
            ? trim((string)pma2_pdf_pick($lastConsent, ['tipo'], '') . ' ' . (string)pma2_pdf_pick($lastConsent, ['stato'], '')
                . ' ' . pma2_pdf_when(pma2_pdf_pick($lastConsent, ['recorded_at', 'created_at'])))
            : 'Non documentato'];
        $rows[] = ['Prossima rivalutazione', $next ? pma2_pdf_when($next) : 'Non programmata'];
        return $rows;
    }
}

/** Sezioni HTML complete Fase 2 per il PDF paziente / handover. */
if (!function_exists('pma2_pdf_sections')) {
    function pma2_pdf_sections(array $pma2, array $patient, $showNames = true)
    {
        $h = 'pma2_pdf_h';
        $triage = pma2_pdf_rows($pma2, ['triage', 'triage_history', 'retriage', 'triages']);
        $abcde = pma2_pdf_rows($pma2, ['abcde', 'abcde_assessments', 'assessments', 'valutazioni']);
        $proc = pma2_pdf_rows($pma2, ['procedures', 'procedure', 'interventi']);
        $oxygen = pma2_pdf_rows($pma2, ['oxygen', 'oxygen_therapy', 'ossigeno', 'ventilazione']);
        $drugs = pma2_pdf_rows($pma2, ['drugs', 'medications', 'farmaci', 'drug_administrations', 'prescrizioni_fase2']);
        $vulnRows = pma2_pdf_rows($pma2, ['vulnerable', 'vulnerability', 'vulnerabilita', 'vulnerabili']);
        $vuln = $vulnRows ? $vulnRows[0] : [];
        $family = pma2_pdf_rows($pma2, ['family', 'family_contacts', 'familiari', 'contatti']);
        $consent = pma2_pdf_rows($pma2, ['consent', 'consents', 'consenso', 'consensi']);

        $html = pma2_pdf_title('HANDOVER FASE 2 - SINTESI');
        $rows = [];
        foreach (pma2_pdf_handover_rows($pma2, $patient, $showNames) as $r) {
            $rows[] = ['<b>' . $h($r[0]) . '</b>', $h($r[1])];
        }
        $html .= pma2_pdf_table(['Voce', 'Valore'], $rows);

        $html .= pma2_pdf_title('TRIAGE DOCUMENTATO E RETRIAGE');
        $rows = [];
        foreach ($triage as $t) {
            if (!is_array($t)) continue;
            $rows[] = [$h(pma2_pdf_when(pma2_pdf_pick($t, ['recorded_at', 'created_at', 'ora']))),
                '<b>' . $h(pma2_pdf_pick($t, ['codice_triage', 'codice', 'triage'], '-')) . '</b>',
                $h(pma2_pdf_pick($t, ['metodo', 'method'], '-')),
                $h(trim((string)pma2_pdf_pick($t, ['criteri', 'criteri_testo'], '') . ' ' . (string)pma2_pdf_pick($t, ['motivo', 'note'], ''))),
                $h(pma2_pdf_name(pma2_pdf_pick($t, ['operatore_nome', 'operatore']), $showNames))];
        }
        $html .= pma2_pdf_table(['Ora', 'Codice', 'Metodo', 'Criteri / motivo', 'Operatore'], $rows);

        $html .= pma2_pdf_title('VALUTAZIONI ABCDE E PARAMETRI VITALI');
        $rows = [];
        $cell = static function ($kind, $val) use ($h) {
            if ($val === null || $val === '') return '-';
            $flag = pma2_pdf_flag($kind, $val);
            return $flag !== '' ? '<b>' . $h($val . $flag) . '</b>' : $h($val);
        };
        $num = static function (array $r, array $keys) {
            $v = pma2_pdf_pick($r, $keys);
            return ($v === null || !is_numeric($v)) ? null : $v + 0;
        };
        foreach ($abcde as $a) {
            if (!is_array($a)) continue;
            $detail = trim(implode(' | ', array_filter([
                pma2_pdf_pick($a, ['vie_aeree']) ? 'A: ' . pma2_pdf_pick($a, ['vie_aeree']) : '',
                pma2_pdf_pick($a, ['valutazione_b']) ? 'B: ' . pma2_pdf_pick($a, ['valutazione_b']) : '',
                pma2_pdf_pick($a, ['valutazione_c']) ? 'C: ' . pma2_pdf_pick($a, ['valutazione_c']) : '',
                pma2_pdf_pick($a, ['pupille']) ? 'Pupille: ' . pma2_pdf_pick($a, ['pupille']) : '',
                pma2_pdf_pick($a, ['valutazione_e']) ? 'E: ' . pma2_pdf_pick($a, ['valutazione_e']) : '',
                (string)pma2_pdf_pick($a, ['note', 'note_evoluzione'], ''),
            ])));
            $rows[] = [$h(pma2_pdf_when(pma2_pdf_pick($a, ['recorded_at', 'created_at']))),
                $cell('fr', $num($a, ['frequenza_respiratoria', 'fr', 'rr'])),
                $cell('spo2', $num($a, ['spo2', 'spo2_o2', 'spo2_aria']))
                    . ($num($a, ['fio2']) !== null ? ' FiO2 ' . $h($num($a, ['fio2'])) . '%' : ''),
                $cell('fc', $num($a, ['frequenza_cardiaca', 'fc', 'hr'])),
                $h(($num($a, ['pa_sistolica', 'pas']) ?? '-') . '/' . ($num($a, ['pa_diastolica', 'pad']) ?? '-')
                    . pma2_pdf_flag('pas', $num($a, ['pa_sistolica', 'pas']))),
                $cell('gcs', $num($a, ['gcs', 'gcs_totale'])) . ' / ' . $h(pma2_pdf_pick($a, ['avpu', 'stato_coscienza_avpu'], '-')),
                $cell('temp', $num($a, ['temperatura', 'temp'])),
                $cell('glic', $num($a, ['glicemia'])),
                $cell('dolore', $num($a, ['dolore'])),
                $cell('news2', $num($a, ['news2', 'news2_score'])) . ' / ' . $cell('qsofa', $num($a, ['qsofa', 'qsofa_score'])),
                $h($detail),
                $h(pma2_pdf_name(pma2_pdf_pick($a, ['operatore_nome', 'operatore']), $showNames))];
        }
        $html .= pma2_pdf_table(['Ora', 'FR', 'SpO2', 'FC', 'PA', 'GCS/AVPU', 'Temp', 'Glic', 'Dolore', 'NEWS2/qSOFA', 'Dettaglio A-E e note', 'Valutatore'], $rows);
        $html .= '<p style="font-size:8pt;">NEWS2/qSOFA: supporto alla rivalutazione, non sostituiscono il giudizio clinico. NEWS2 adulto non applicabile sotto i 16 anni.</p>';

        $html .= pma2_pdf_title('PROCEDURE');
        $rows = [];
        foreach ($proc as $pr) {
            if (!is_array($pr)) continue;
            $rows[] = [$h(pma2_pdf_when(pma2_pdf_pick($pr, ['recorded_at', 'started_at', 'created_at']))),
                '<b>' . $h(pma2_pdf_pick($pr, ['tipo', 'nome', 'procedura'], '-')) . '</b>',
                $h(trim((string)pma2_pdf_pick($pr, ['sede'], '') . ' ' . (string)pma2_pdf_pick($pr, ['dettagli', 'note'], ''))),
                $h(pma2_pdf_pick($pr, ['esito', 'stato'], '-')),
                $h(pma2_pdf_name(pma2_pdf_pick($pr, ['operatore_nome', 'operatore']), $showNames)),
                $h(pma2_pdf_pick($pr, ['complicanze'], ''))];
        }
        $html .= pma2_pdf_table(['Ora', 'Procedura', 'Sede / dettagli', 'Esito', 'Operatore', 'Complicanze'], $rows);

        $html .= pma2_pdf_title('OSSIGENO E VENTILAZIONE');
        $rows = [];
        foreach ($oxygen as $o) {
            if (!is_array($o)) continue;
            $stopped = pma2_pdf_pick($o, ['stopped_at', 'ended_at', 'fine_at']);
            $rows[] = [$h(pma2_pdf_when(pma2_pdf_pick($o, ['started_at', 'recorded_at', 'inizio_at']))),
                '<b>' . $h(pma2_pdf_pick($o, ['dispositivo', 'device'], '-')) . '</b>' . ($stopped ? '' : ' [IN CORSO]'),
                $h(trim((pma2_pdf_pick($o, ['flusso_l_min', 'flusso']) ? pma2_pdf_pick($o, ['flusso_l_min', 'flusso']) . ' L/min ' : '')
                    . (pma2_pdf_pick($o, ['fio2']) ? 'FiO2 ' . pma2_pdf_pick($o, ['fio2']) . '% ' : '')
                    . (pma2_pdf_pick($o, ['peep']) ? 'PEEP ' . pma2_pdf_pick($o, ['peep']) : ''))),
                $h(pma2_pdf_pick($o, ['target_spo2', 'target'], '-')),
                $h($stopped ? pma2_pdf_when($stopped) : '-'),
                $h(pma2_pdf_name(pma2_pdf_pick($o, ['operatore_nome', 'operatore']), $showNames)),
                $h(pma2_pdf_pick($o, ['note'], ''))];
        }
        $html .= pma2_pdf_table(['Inizio', 'Dispositivo', 'Flusso / FiO2 / PEEP', 'Target prescritto', 'Fine', 'Operatore', 'Note'], $rows);

        $html .= pma2_pdf_title('FARMACI: PRESCRIZIONI E SOMMINISTRAZIONI FASE 2');
        $rows = [];
        foreach ($drugs as $d) {
            if (!is_array($d)) continue;
            $controlled = !empty(pma2_pdf_pick($d, ['stupefacente', 'controlled', 'is_controlled']));
            $rows[] = [$h(pma2_pdf_when(pma2_pdf_pick($d, ['prescribed_at', 'data_ora_prescrizione', 'recorded_at', 'created_at']))),
                '<b>' . $h(pma2_pdf_pick($d, ['farmaco', 'nome', 'drug_name'], '-')) . '</b>' . ($controlled ? ' [STUPEFACENTE]' : '')
                    . '<br>' . $h(pma2_pdf_pick($d, ['dose_prescritta', 'dose'], '')) . ' - ' . $h(pma2_pdf_pick($d, ['via', 'via_somministrazione'], '')),
                $h(pma2_pdf_pick($d, ['indicazione'], '')),
                $h(pma2_pdf_name(pma2_pdf_pick($d, ['medico_nome', 'medico']), $showNames, 'Medico')),
                $h(pma2_pdf_pick($d, ['stato', 'status'], '-')),
                $h(pma2_pdf_pick($d, ['administered_at', 'data_ora_somministrazione'])
                    ? pma2_pdf_when(pma2_pdf_pick($d, ['administered_at', 'data_ora_somministrazione']))
                      . ' dose ' . (string)pma2_pdf_pick($d, ['dose_somministrata'], '-')
                      . ' da ' . pma2_pdf_name(pma2_pdf_pick($d, ['somministratore_nome', 'somministrata_da_nome']), $showNames)
                      . (pma2_pdf_pick($d, ['lotto']) ? ' lotto ' . pma2_pdf_pick($d, ['lotto']) : '')
                      . (pma2_pdf_pick($d, ['doppio_controllo_nome']) ? ' doppio controllo ' . pma2_pdf_name(pma2_pdf_pick($d, ['doppio_controllo_nome']), $showNames) : '')
                      . (pma2_pdf_pick($d, ['quantita_scarto']) ? ' scarto ' . pma2_pdf_pick($d, ['quantita_scarto']) : '')
                    : '-')];
        }
        $html .= pma2_pdf_table(['Prescritto', 'Farmaco / dose registrata / via', 'Indicazione', 'Medico', 'Stato', 'Somministrazione'], $rows);
        $html .= '<p style="font-size:8pt;">Dosi e vie sono quelle decise dal medico e registrate in scheda: il sistema non propone dosaggi.</p>';

        $html .= pma2_pdf_title('VULNERABILITA, FAMILIARI E CONSENSO');
        $rows = [];
        $flagLabels = ['minore' => 'Minore', 'anziano_fragile' => 'Anziano fragile', 'gravidanza' => 'Gravidanza',
            'disabilita' => 'Disabilita', 'barriera_linguistica' => 'Barriera linguistica',
            'salute_mentale' => 'Salute mentale', 'senza_dimora' => 'Senza dimora',
            'vittima_violenza' => 'Possibile vittima di violenza', 'dipendenze' => 'Dipendenze',
            'isolamento' => 'Isolamento sociale', 'altro' => 'Altra vulnerabilita'];
        $active = [];
        foreach ($flagLabels as $k => $label) { if (!empty($vuln[$k])) $active[] = $label; }
        if (!empty($vuln['flags']) && is_array($vuln['flags'])) {
            foreach ($vuln['flags'] as $f) { if (isset($flagLabels[$f])) $active[] = $flagLabels[$f]; }
        }
        $rows[] = ['<b>Vulnerabilita</b>', $h($active ? implode(', ', array_unique($active)) : 'Nessuna registrata')
            . (pma2_pdf_pick($vuln, ['lingua']) ? '<br>Lingua: ' . $h(pma2_pdf_pick($vuln, ['lingua'])) : '')
            . (pma2_pdf_pick($vuln, ['interprete']) ? '<br>Interprete: ' . $h($showNames ? pma2_pdf_pick($vuln, ['interprete']) : 'presente') : '')
            . (pma2_pdf_pick($vuln, ['ausili']) ? '<br>Ausili: ' . $h(pma2_pdf_pick($vuln, ['ausili'])) : '')
            . (pma2_pdf_pick($vuln, ['segnalazione_a', 'safeguarding_a']) ? '<br>Segnalazione safeguarding: ' . $h($showNames ? pma2_pdf_pick($vuln, ['segnalazione_a', 'safeguarding_a']) : 'avvenuta') : '')
            . (pma2_pdf_pick($vuln, ['note']) ? '<br>' . $h(pma2_pdf_pick($vuln, ['note'])) : '')];
        foreach ($family as $fam) {
            if (!is_array($fam)) continue;
            $rows[] = ['<b>Familiare</b>', $h(pma2_pdf_name(pma2_pdf_pick($fam, ['nome', 'nominativo']), $showNames, 'Familiare'))
                . ' (' . $h(pma2_pdf_pick($fam, ['relazione', 'rapporto'], '-')) . ')'
                . ($showNames && pma2_pdf_pick($fam, ['telefono', 'cellulare']) ? ' tel. ' . $h(pma2_pdf_pick($fam, ['telefono', 'cellulare'])) : '')
                . ' - ' . (!empty(pma2_pdf_pick($fam, ['presente'])) ? 'presente' : 'non presente')
                . ', ' . $h(pma2_pdf_pick($fam, ['stato_informazione', 'informato_stato'], 'da informare'))
                . (pma2_pdf_pick($fam, ['note']) ? '<br>' . $h(pma2_pdf_pick($fam, ['note'])) : '')];
        }
        foreach ($consent as $c) {
            if (!is_array($c)) continue;
            $rows[] = ['<b>Consenso</b>', $h(pma2_pdf_when(pma2_pdf_pick($c, ['recorded_at', 'created_at']))
                . ' ' . (string)pma2_pdf_pick($c, ['tipo'], '') . ' - ' . (string)pma2_pdf_pick($c, ['stato'], '')
                . ' da ' . ($showNames ? (string)pma2_pdf_pick($c, ['da_chi', 'soggetto'], '-') : 'soggetto registrato')
                . ' testimone ' . pma2_pdf_name(pma2_pdf_pick($c, ['testimone_nome', 'testimone']), $showNames))
                . (pma2_pdf_pick($c, ['note']) ? '<br>' . $h(pma2_pdf_pick($c, ['note'])) : '')];
        }
        $html .= pma2_pdf_table(['Voce', 'Dettaglio'], $rows);
        return $html;
    }
}

/** Righe testuali handover (una per riga), per passaggio verbale o note. */
if (!function_exists('pma2_pdf_text_lines')) {
    function pma2_pdf_text_lines(array $pma2, array $patient, $showNames = true)
    {
        $lines = [];
        foreach (pma2_pdf_handover_rows($pma2, $patient, $showNames) as $r) {
            $lines[] = $r[0] . ': ' . $r[1];
        }
        return $lines;
    }
}
