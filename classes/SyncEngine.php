<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Sincronizzazione bidirezionale GEEM <-> GEEM Hub (tenant Pieve Emanuele).
// Identita' stabile per UUID, hash canonico, rilevamento conflitti, tombstone.
// Utenti/password/2FA NON vengono sincronizzati: i riferimenti utente viaggiano
// come username e vengono rimappati localmente.

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/PmaFase1.php';
require_once __DIR__ . '/PmaFase2.php';
require_once __DIR__ . '/PmaFase3.php';
require_once __DIR__ . '/PmaFase4.php';
if (is_file(__DIR__ . '/BeneficiLegge.php')) {
    require_once __DIR__ . '/BeneficiLegge.php';
}
require_once __DIR__ . '/OrganizationType.php';

class SyncEngine
{
    // Tabelle sincronizzate in ordine topologico (genitori prima dei figli).
    // refs: colonna => tabella referenziata (viaggia come UUID)
    // user_refs: colonne che referenziano users (viaggiano come username)
    // vol_refs: colonne che referenziano volunteers (viaggiano come UUID)
    // scope: SQL per limitare le righe Hub al tenant (placeholder ? = comitato_id)
    // natural: campi per adozione iniziale di righe gia' presenti su entrambi i lati
    public static function tables(): array
    {
        return [
            'volunteers' => ['tenant' => true, 'user_refs' => ['archived_by'],
                'natural' => [['codice_fiscale'], ['nome', 'cognome', 'data_nascita']]],
            'mezzi' => ['tenant' => true, 'user_refs' => ['archived_by'],
                'natural' => [['targa'], ['sigla_radio']]],
            'radio' => ['tenant' => true, 'user_refs' => ['archived_by'],
                'natural' => [['numero_seriale'], ['codice_radio']]],
            'events' => ['tenant' => true, 'user_refs' => ['archived_by'],
                'natural' => [['nome', 'inizio']]],
            'articoli' => ['tenant' => true, 'vol_refs' => ['volontario_inserimento_id'],
                'natural' => [['codice_barre'], ['nome', 'categoria']]],
            'kit' => ['tenant' => true, 'natural' => [['codice_kit']]],
            'event_squads' => ['refs' => ['event_id' => 'events', 'vehicle_id' => 'mezzi', 'radio_id' => 'radio'],
                'vol_refs' => ['referente_id'], 'exclude' => ['token', 'pin', 'token_scadenza'],
                'scope' => 'JOIN events e ON e.id = t.event_id AND e.comitato_id = ?'],
            'event_squad_members' => ['refs' => ['event_squad_id' => 'event_squads', 'volunteer_id' => 'volunteers'],
                'scope' => 'JOIN event_squads sq ON sq.id = t.event_squad_id JOIN events e ON e.id = sq.event_id AND e.comitato_id = ?'],
            'event_volunteers' => ['refs' => ['event_id' => 'events', 'volunteer_id' => 'volunteers', 'vehicle_id' => 'mezzi', 'radio_id' => 'radio'],
                'scope' => 'JOIN events e ON e.id = t.event_id AND e.comitato_id = ?'],
            'event_vol_meals' => ['refs' => ['event_id' => 'events', 'volunteer_id' => 'volunteers'],
                'scope' => 'JOIN events e ON e.id = t.event_id AND e.comitato_id = ?'],
            'interventi' => ['refs' => ['event_id' => 'events'],
                'scope' => 'JOIN events e ON e.id = t.event_id AND e.comitato_id = ?'],
            'brogliaccio' => ['tenant' => true, 'refs' => ['event_id' => 'events'], 'vol_refs' => ['referente_id'], 'user_refs' => ['created_by_user_id']],
            'strutture_accoglienza' => ['tenant' => true, 'refs' => ['event_id' => 'events'],
                'natural' => [['nome', 'event_id']]],
            'nuclei_familiari' => ['tenant' => true, 'refs' => ['event_id' => 'events', 'struttura_id' => 'strutture_accoglienza'],
                'natural' => [['codice_nucleo']]],
            'nucleo_componenti' => ['refs' => ['nucleo_id' => 'nuclei_familiari'],
                'scope' => 'JOIN nuclei_familiari n ON n.id = t.nucleo_id AND n.comitato_id = ?'],
            'pma_config' => ['tenant' => true, 'refs' => ['event_id' => 'events'], 'vol_refs' => ['responsabile_volunteer_id','sostituto_volunteer_id'], 'exclude' => ['client_request_id'], 'natural' => [['event_id']]],
            'pma_config_history' => ['tenant' => true, 'refs' => ['event_id' => 'events','config_id' => 'pma_config'], 'user_refs' => ['autore_user_id'], 'exclude' => ['client_request_id'], 'include_created_at' => true, 'append_only' => true],
            'pma_aree' => ['tenant' => true, 'refs' => ['event_id' => 'events'], 'vol_refs' => ['responsabile_volunteer_id'], 'exclude' => ['client_request_id'], 'natural' => [['event_id','codice']]],
            'pma_postazioni' => ['tenant' => true, 'refs' => ['event_id' => 'events','area_id' => 'pma_aree'], 'exclude' => ['client_request_id'], 'natural' => [['event_id','codice']]],
            'pma_equipe' => ['tenant' => true, 'refs' => ['event_id' => 'events','area_id' => 'pma_aree'], 'vol_refs' => ['volunteer_id'], 'exclude' => ['client_request_id']],
            'pma_farmaci_catalogo' => ['tenant'=>true,'refs'=>['event_id'=>'events'],'user_refs'=>['created_by_user_id','updated_by_user_id'],'exclude'=>['client_request_id','scope_tenant','scope_event']],
            'pma_pazienti' => ['refs' => ['event_id' => 'events','pma_area_id'=>'pma_aree','pma_postazione_id'=>'pma_postazioni'],
                'vol_refs' => ['medico_responsabile_id','medico_responsabile_volunteer_id','operatore_gate_id','pma_assigned_volunteer_id'],
                'user_refs' => ['chiuso_da_user_id','riaperta_da_user_id'],
                'exclude' => ['client_request_id','version'],
                'scope' => 'JOIN events e ON e.id = t.event_id AND e.comitato_id = ?',
                'natural' => [['event_id','codice_pma'], ['event_id','codice_fiscale']]],
            'pma_assegnazioni' => ['tenant' => true, 'refs' => ['event_id' => 'events','paziente_id'=>'pma_pazienti','area_id'=>'pma_aree','postazione_id'=>'pma_postazioni'], 'user_refs' => ['operatore_user_id'], 'exclude' => ['client_request_id','active_paziente_id','active_postazione_id'], 'include_created_at' => true],
            'pma_diario_clinico' => ['refs' => ['paziente_id' => 'pma_pazienti'], 'user_refs' => ['operatore_id'],
                'exclude' => ['client_request_id'], 'include_created_at' => true,
                'scope' => 'JOIN pma_pazienti p ON p.id = t.paziente_id JOIN events e ON e.id = p.event_id AND e.comitato_id = ?'],
            'pma_prescrizioni' => ['refs' => ['paziente_id' => 'pma_pazienti','catalogo_id'=>'pma_farmaci_catalogo'],
                'vol_refs' => ['medico_id','medico_volunteer_id','somministrata_da_id','somministrata_da_volunteer_id','somministratore_id'],
                'user_refs' => ['registrato_da_id','annullata_da_user_id'],
                'exclude' => ['client_request_id'],
                'scope' => 'JOIN pma_pazienti p ON p.id = t.paziente_id JOIN events e ON e.id = p.event_id AND e.comitato_id = ?'],
            'pma_addenda' => ['refs' => ['paziente_id' => 'pma_pazienti'], 'user_refs' => ['autore_user_id'],
                'exclude' => ['client_request_id'], 'include_created_at' => true, 'append_only' => true,
                'scope' => 'JOIN pma_pazienti p ON p.id = t.paziente_id JOIN events e ON e.id = p.event_id AND e.comitato_id = ?'],
            'pma_farmaci_stock' => ['tenant'=>true,'refs'=>['event_id'=>'events','catalogo_id'=>'pma_farmaci_catalogo'],'exclude'=>['client_request_id','lotto_norm','scadenza_norm','quantita_attuale'],'natural'=>[['event_id','catalogo_id','lotto']]],
            'pma_somministrazioni' => ['refs' => ['prescrizione_id' => 'pma_prescrizioni','paziente_id' => 'pma_pazienti','catalogo_id'=>'pma_farmaci_catalogo','stock_id'=>'pma_farmaci_stock'],
                'vol_refs' => ['somministrata_da_volunteer_id','doppio_controllo_volunteer_id','allergia_override_medico_volunteer_id'], 'user_refs' => ['registrato_da_user_id'],
                'exclude' => ['client_request_id','legacy_prescrizione_id'], 'include_created_at' => true, 'append_only' => true,
                'scope' => 'JOIN pma_pazienti p ON p.id = t.paziente_id JOIN events e ON e.id = p.event_id AND e.comitato_id = ?'],
            'pma_valutazioni' => ['refs' => ['paziente_id' => 'pma_pazienti'], 'user_refs' => ['operatore_id'],
                'scope' => 'JOIN pma_pazienti p ON p.id = t.paziente_id JOIN events e ON e.id = p.event_id AND e.comitato_id = ?'],
            'pma_scheda_log' => ['refs' => ['paziente_id' => 'pma_pazienti'], 'user_refs' => ['utente_id'],
                'scope' => 'JOIN pma_pazienti p ON p.id = t.paziente_id JOIN events e ON e.id = p.event_id AND e.comitato_id = ?'],
            'pma_farmaci_catalogo_history' => ['tenant'=>true,'refs'=>['event_id'=>'events','catalogo_id'=>'pma_farmaci_catalogo'],'user_refs'=>['autore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_triage_history' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'vol_refs'=>['sanitario_volunteer_id'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_abcde' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'vol_refs'=>['sanitario_volunteer_id'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_procedure' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'vol_refs'=>['sanitario_volunteer_id','assistente_volunteer_id'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_ossigeno' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'vol_refs'=>['sanitario_volunteer_id'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_vulnerabilita' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'vol_refs'=>['sanitario_volunteer_id'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_familiari' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'vol_refs'=>['sanitario_volunteer_id'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_consensi' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'vol_refs'=>['sanitario_volunteer_id','medico_volunteer_id','testimone_volunteer_id'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_farmaci_movimenti' => ['tenant'=>true,'refs'=>['event_id'=>'events','stock_id'=>'pma_farmaci_stock','catalogo_id'=>'pma_farmaci_catalogo','paziente_id'=>'pma_pazienti','prescrizione_id'=>'pma_prescrizioni','somministrazione_id'=>'pma_somministrazioni'],'vol_refs'=>['sanitario_volunteer_id','testimone_volunteer_id'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_logistica_items' => ['tenant'=>true,'refs'=>['event_id'=>'events','area_id'=>'pma_aree','postazione_id'=>'pma_postazioni'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_logistica_movimenti' => ['tenant'=>true,'refs'=>['event_id'=>'events','item_id'=>'pma_logistica_items','area_id'=>'pma_aree','postazione_id'=>'pma_postazioni'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_evacuazioni' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti','mezzo_id'=>'mezzi'],'vol_refs'=>['responsabile_volunteer_id'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_handover' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_comunicazioni' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_moduli_cartacei' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'vol_refs'=>['issued_to_volunteer_id'],'user_refs'=>['operatore_user_id','transcribed_by_user_id','verified_by_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_trascrizioni_cartacee' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti','diario_id'=>'pma_diario_clinico'],'user_refs'=>['operatore_user_id','trascrittore_user_id','verificatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_braccialetti' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_braccialetti_scansioni' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_allegati' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'user_refs'=>['operatore_user_id'],'attachment'=>true,'attachment_kind'=>'pma','exclude'=>['client_request_id','nome_archivio'],'include_created_at'=>true,'append_only'=>true],
            'pma_integrazioni_config' => ['tenant'=>true,'refs'=>['event_id'=>'events'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_export_log' => ['tenant'=>true,'refs'=>['event_id'=>'events','paziente_id'=>'pma_pazienti'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'pma_import_log' => ['tenant'=>true,'refs'=>['event_id'=>'events'],'user_refs'=>['operatore_user_id'],'exclude'=>['client_request_id'],'include_created_at'=>true,'append_only'=>true],
            'articoli_seriali' => ['refs' => ['articolo_id' => 'articoli'],
                'scope' => 'JOIN articoli a ON a.id = t.articolo_id AND a.comitato_id = ?',
                'natural' => [['codice_barre_seriale'], ['articolo_id', 'numero_seriale']]],
            'kit_composizione' => ['refs' => ['kit_id' => 'kit', 'articolo_id' => 'articoli'],
                'scope' => 'JOIN kit k ON k.id = t.kit_id AND k.comitato_id = ?'],
            'ddt' => ['tenant' => true, 'refs' => ['event_id' => 'events'], 'vol_refs' => ['volontario_responsabile_id'],
                'natural' => [['numero_ddt', 'data_uscita']]],
            'ddt_righe' => ['refs' => ['ddt_id' => 'ddt', 'articolo_id' => 'articoli', 'seriale_id' => 'articoli_seriali'],
                'scope' => 'JOIN ddt d ON d.id = t.ddt_id AND d.comitato_id = ?'],
            'rientri' => ['refs' => ['ddt_id' => 'ddt'], 'vol_refs' => ['volontario_ricevente_id'],
                'scope' => 'JOIN ddt d ON d.id = t.ddt_id AND d.comitato_id = ?'],
            'rientri_righe' => ['refs' => ['rientro_id' => 'rientri', 'ddt_riga_id' => 'ddt_righe', 'articolo_id' => 'articoli', 'seriale_id' => 'articoli_seriali'],
                'scope' => 'JOIN rientri r ON r.id = t.rientro_id JOIN ddt d ON d.id = r.ddt_id AND d.comitato_id = ?'],
            'manutenzioni' => ['refs' => ['articolo_id' => 'articoli', 'seriale_id' => 'articoli_seriali'],
                'vol_refs' => ['volontario_segnalante_id'],
                'scope' => 'JOIN articoli a ON a.id = t.articolo_id AND a.comitato_id = ?'],
            'rettifiche_giacenza' => ['refs' => ['articolo_id' => 'articoli'], 'vol_refs' => ['volontario_id'],
                'scope' => 'JOIN articoli a ON a.id = t.articolo_id AND a.comitato_id = ?'],
            'rettifiche_giacenze' => ['refs' => ['articolo_id' => 'articoli'], 'vol_refs' => ['volontario_id'],
                'scope' => 'JOIN articoli a ON a.id = t.articolo_id AND a.comitato_id = ?'],
            'registrazioni_stato' => ['refs' => ['event_squad_id' => 'event_squads', 'event_id' => 'events'],
                'user_refs' => ['accettato_da_user_id'],
                'scope' => 'JOIN events e ON e.id = t.event_id AND e.comitato_id = ?'],
            'registrazioni_stato_archivio' => ['refs' => ['event_squad_id' => 'event_squads', 'event_id' => 'events'],
                'exclude' => ['original_id'],
                'scope' => 'JOIN events e ON e.id = t.event_id AND e.comitato_id = ?'],
            'rendicontazione_movimenti' => ['tenant' => true, 'refs' => ['event_id' => 'events'],
                'vol_refs' => ['volontario_anticipante_id'],
                'user_refs' => ['created_by', 'updated_by', 'approved_by', 'archived_by']],
            'rendicontazione_donazioni' => ['tenant' => true,
                'refs' => ['event_id' => 'events', 'movimento_id' => 'rendicontazione_movimenti'],
                'user_refs' => ['created_by', 'updated_by', 'archived_by']],
            'rendicontazione_budget' => ['tenant' => true, 'pk' => 'anno', 'user_refs' => ['updated_by'],
                'natural' => [['anno']]],
            'rendicontazione_allegati' => ['tenant' => true, 'refs' => ['movimento_id' => 'rendicontazione_movimenti'],
                'user_refs' => ['uploaded_by', 'archived_by'], 'attachment' => true, 'exclude' => ['nome_archivio']],
            'rendicontazione_donazioni_allegati' => ['tenant' => true, 'refs' => ['donazione_id' => 'rendicontazione_donazioni'],
                'user_refs' => ['uploaded_by', 'archived_by'], 'attachment' => true, 'exclude' => ['nome_archivio']],
            'benefici_attivazioni' => ['tenant' => true, 'refs' => ['event_id' => 'events'],
                'user_refs' => ['created_by', 'updated_by', 'archived_by']],
            'benefici_presenze' => ['tenant' => true, 'refs' => ['attivazione_id' => 'benefici_attivazioni'],
                'vol_refs' => ['volunteer_id'], 'user_refs' => ['created_by', 'archived_by'],
                'natural' => [['attivazione_id', 'volunteer_id', 'data']]],
            'benefici_pratiche' => ['tenant' => true, 'refs' => ['attivazione_id' => 'benefici_attivazioni'],
                'vol_refs' => ['volunteer_id'], 'user_refs' => ['created_by', 'updated_by', 'archived_by']],
            'benefici_spese' => ['tenant' => true,
                'refs' => ['pratica_id' => 'benefici_pratiche', 'movimento_id' => 'rendicontazione_movimenti', 'movimento_rimborso_id' => 'rendicontazione_movimenti'],
                'user_refs' => ['created_by', 'updated_by', 'archived_by']],
            'benefici_allegati' => ['tenant' => true,
                'refs' => ['attivazione_id' => 'benefici_attivazioni', 'pratica_id' => 'benefici_pratiche', 'spesa_id' => 'benefici_spese'],
                'user_refs' => ['uploaded_by', 'archived_by'], 'attachment' => true, 'attachment_kind' => 'benefici',
                'exclude' => ['nome_archivio']],
            'benefici_parametri' => ['tenant' => true, 'user_refs' => ['created_by'],
                'natural' => [['chiave', 'data_validita']]],
            'benefici_stati_storico' => ['tenant' => true, 'refs' => ['pratica_id' => 'benefici_pratiche'],
                'user_refs' => ['user_id'], 'include_created_at' => true, 'append_only' => true],
        ];
    }

    public function activeTables(): array { $t=self::tables(); if(!$this->pmaAllowed){ foreach(array_keys($t) as $k){ if(strpos($k,'pma_')===0) unset($t[$k]); } } return $t; }
    private PDO $pdo;
    private string $app;          // 'geem' oppure 'geemt'
    private ?int $tenantId;       // solo Hub
    private string $privateDir;
    private array $columns = [];  // tabella => [colonna => [type, nullable]]
    private array $uuidCache = []; // tabella => [id => uuid]
    private array $idCache = [];   // tabella => [uuid => id]
    private array $userById = [];
    private array $userByName = [];
    private array $uuidMap = []; // tabella => [uuid sorgente => uuid locale]
    private bool $pmaAllowed = true;

    public function __construct(string $app, ?int $tenantId, string $privateDir)
    {
        $this->pdo = DB::pdo();
        $this->app = $app;
        $this->tenantId = $tenantId;
        $this->privateDir = rtrim($privateDir, '/');
        if ($app === 'geemt' && $tenantId !== null) { try { OrganizationType::ensureSchema(); $st=$this->pdo->prepare('SELECT tipo_organizzazione FROM comitati WHERE id=?'); $st->execute([$tenantId]); $this->pmaAllowed=OrganizationType::pmaAllowed((string)($st->fetchColumn() ?: OrganizationType::CROCE_ROSSA)); } catch (Throwable $e) { $this->pmaAllowed=false; } }
        $this->ensureBeneficiSchema();
        try{PmaFase2::ensureSchema($this->pdo); PmaFase3::ensureSchema($this->pdo); PmaFase4::ensureSchema($this->pdo);}catch(Throwable $e){error_log('Sync schema Fase3: '.$e->getMessage());} $this->loadColumns();
        $this->loadUsers();
    }

    // Schema benefici di legge prima di loadColumns, cosi' le tabelle
    // benefici_* entrano subito in sincronizzazione. In Hub senza tenant
    // in sessione (endpoint sync) crea solo lo schema: il seed parametri
    // per tenant avviene alla prima apertura del modulo con tenant attivo.
    private function ensureBeneficiSchema(): void
    {
        if (!class_exists('BeneficiLegge')) return;
        try {
            BeneficiLegge::ensureTables($this->pdo);
        } catch (Throwable $e) {
            error_log('Sync schema Benefici di legge: ' . $e->getMessage());
        }
    }

    public static function deterministicUuid(string $app, string $table, $id): string
    {
        $h = hash('sha256', $app . '|' . $table . '|' . $id);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-5' . substr($h, 13, 3)
            . '-' . dechex(8 + (hexdec($h[16]) % 4)) . substr($h, 17, 3) . '-' . substr($h, 20, 12);
    }

    private function loadColumns(): void
    {
        $rows = $this->pdo->query(
            "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $this->columns[$r['TABLE_NAME']][$r['COLUMN_NAME']] = [
                'type' => $r['DATA_TYPE'], 'nullable' => $r['IS_NULLABLE'] === 'YES',
            ];
        }
    }

    private function loadUsers(): void
    {
        if ($this->app === 'geemt' && $this->tenantId !== null) {
            $st = $this->pdo->prepare('SELECT id, username FROM users WHERE comitato_id = ?');
            $st->execute([$this->tenantId]);
        } else {
            $st = $this->pdo->query('SELECT id, username FROM users');
        }
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $this->userById[(int)$u['id']] = $u['username'];
            $this->userByName[strtolower($u['username'])] = (int)$u['id'];
        }
    }

    private function hasSyncUuid(string $table): bool
    {
        return isset($this->columns[$table]['sync_uuid']);
    }

    private function scopeSql(string $table, array $cfg): array
    {
        // Ritorna [joinSql, whereSql, params] per le righe locali in ambito.
        if ($this->app !== 'geemt' || $this->tenantId === null) {
            return ['', '1=1', []];
        }
        if (!empty($cfg['tenant'])) {
            return ['', 't.comitato_id = ?', [$this->tenantId]];
        }
        if (!empty($cfg['scope'])) {
            return [$cfg['scope'], '1=1', [$this->tenantId]];
        }
        return ['', '1=1', []];
    }

    public function localRows(string $table): array
    {
        $cfg = $this->activeTables()[$table];
        [$join, $where, $params] = $this->scopeSql($table, $cfg);
        $sql = "SELECT t.* FROM `$table` t $join WHERE $where";
        $st = $this->pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function uuidOf(string $table, array $row): string
    {
        $pk = $this->activeTables()[$table]['pk'] ?? 'id';
        $id = $row[$pk];
        if (isset($this->uuidCache[$table][$id])) return $this->uuidCache[$table][$id];
        $uuid = !empty($row['sync_uuid'])
            ? $row['sync_uuid']
            : self::deterministicUuid($this->app, $table, $id);
        $this->uuidCache[$table][$id] = $uuid;
        $this->idCache[$table][$uuid] = $id;
        return $uuid;
    }

    private function uuidForId(string $table, $id): ?string
    {
        if ($id === null || $id === '' || (int)$id === 0) return null;
        if (isset($this->uuidCache[$table][$id])) return $this->uuidCache[$table][$id];
        $allCfg = method_exists($this, 'activeTables') ? $this->activeTables() : self::tables();
        $cfg = $allCfg[$table] ?? [];
        $pk = $cfg['pk'] ?? 'id';
        $cols = $this->hasSyncUuid($table) ? 't.sync_uuid' : "t.`$pk`";
        [$join, $where, $params] = $this->scopeSql($table, $cfg);
        $st = $this->pdo->prepare("SELECT $cols FROM `$table` t $join WHERE $where AND t.`$pk` = ?");
        $st->execute(array_merge($params, [$id]));
        $u = $st->fetchColumn();
        if ($u === false) return 'missing:' . $table . ':' . $id;
        if ($this->hasSyncUuid($table) && $u) {
            $this->uuidCache[$table][$id] = $u;
            $this->idCache[$table][$u] = $id;
            return $u;
        }
        $uuid = self::deterministicUuid($this->app, $table, $id);
        $this->uuidCache[$table][$id] = $uuid;
        $this->idCache[$table][$uuid] = $id;
        return $uuid;
    }

    private function idForUuid(string $table, ?string $uuid)
    {
        if ($uuid === null || $uuid === '') return null;
        if (isset($this->idCache[$table][$uuid])) return $this->idCache[$table][$uuid];
        $allCfg = method_exists($this, 'activeTables') ? $this->activeTables() : self::tables();
        $cfg = $allCfg[$table] ?? [];
        $pk = $cfg['pk'] ?? 'id';
        if ($this->hasSyncUuid($table)) {
            // Risoluzione UUID limitata al tenant/ambito corrente (Hub).
            [$join, $where, $params] = $this->scopeSql($table, $cfg);
            $st = $this->pdo->prepare("SELECT t.`$pk` FROM `$table` t $join WHERE $where AND t.sync_uuid = ?");
            $st->execute(array_merge($params, [$uuid]));
            $id = $st->fetchColumn();
            if ($id !== false) {
                $this->idCache[$table][$uuid] = $id;
                return $id;
            }
        }
        // UUID deterministico di questo lato: cerca la riga locale corrispondente.
        foreach ($this->localRows($table) as $row) {
            if ($this->uuidOf($table, $row) === $uuid) {
                return $row[$pk];
            }
        }
        return null;
    }

    // Forma canonica confrontabile tra i due lati: riferimenti come UUID/username,
    // senza id locali, comitato_id, timestamp di creazione/aggiornamento e segreti.
    public function canonical(string $table, array $row, bool $forHash = false): array
    {
        $cfg = $this->activeTables()[$table];
        $exclude = array_merge(
            array_merge(['id', 'comitato_id', 'sync_uuid', 'updated_at'], empty($cfg['include_created_at']) ? ['created_at'] : []),
            $cfg['exclude'] ?? []
        );
        $refs = $cfg['refs'] ?? [];
        foreach ($cfg['vol_refs'] ?? [] as $c) $refs[$c] = 'volunteers';
        $out = [];
        foreach ($row as $col => $val) {
            if (in_array($col, $exclude, true)) continue;
            if (isset($refs[$col])) {
                $out[$col] = $this->uuidForId($refs[$col], $val);
            } elseif (in_array($col, $cfg['user_refs'] ?? [], true)) {
                if ($forHash) continue;
                $out[$col] = ($val === null || (int)$val === 0)
                    ? null
                    : ($this->userById[(int)$val] ?? ('#user' . (int)$val));
            } else {
                $out[$col] = self::normalize($val);
            }
        }
        // Diario: recorded_at viaggia nei campi (preservato in inserimento), ma
        // l'hash lo normalizza a created_at per non creare conflitti legacy
        // quando un lato lo aveva assente e l'altro valorizzato.
        if ($forHash && $table === 'pma_diario_clinico' && array_key_exists('recorded_at', $out)) {
            $out['recorded_at'] = $out['created_at'] ?? null;
        }
        ksort($out);
        return $out;
    }

    private static function normalize($val)
    {
        if ($val === null) return null;
        if (is_numeric($val) && preg_match('/^-?\d+$/', (string)$val)) return (int)$val;
        if (is_numeric($val)) return rtrim(rtrim(number_format((float)$val, 4, '.', ''), '0'), '.');
        return (string)$val;
    }

    public static function hashOf(array $canonical): string
    {
        return hash('sha256', json_encode($canonical, JSON_UNESCAPED_UNICODE));
    }

    private function attachmentDir(string $table = ''): string
    {
        $home = dirname($this->privateDir);
        $cfg = self::tables()[$table] ?? [];
        if (($cfg['attachment_kind'] ?? '') === 'pma') {
            return $this->app === 'geemt'
                ? $home . '/geemt-pma-allegati/comitato-' . $this->tenantId
                : $home . '/geem-pma-allegati';
        }
        if (($cfg['attachment_kind'] ?? '') === 'benefici') {
            return $this->app === 'geemt'
                ? $home . '/geemt-benefici-allegati/comitato-' . $this->tenantId
                : $home . '/geem-benefici-allegati';
        }
        if ($this->app === 'geemt') {
            return $home . '/geemt-rendicontazione-allegati/comitato-' . $this->tenantId;
        }
        return $home . '/geem-rendicontazione-allegati';
    }

    // ---------- EXPORT (sola lettura) ----------
    public function exportSnapshot(): array
    {
        $tables = [];
        foreach ($this->activeTables() as $table => $cfg) {
            if (!isset($this->columns[$table])) continue;
            $rows = [];
            foreach ($this->localRows($table) as $row) {
                $canon = $this->canonical($table, $row);
                $entry = [
                    'uuid' => $this->uuidOf($table, $row),
                    'fields' => $canon,
                    'hash' => self::hashOf($this->canonical($table, $row, true)),
                ];
                if (!empty($cfg['attachment']) && !empty($row['nome_archivio'])) {
                    $path = $this->attachmentDir($table) . '/' . basename($row['nome_archivio']);
                    if (is_file($path)) {
                        $entry['file_b64'] = base64_encode((string)file_get_contents($path));
                        $entry['file_sha256'] = hash_file('sha256', $path);
                    }
                }
                $rows[] = $entry;
            }
            $tables[$table] = $rows;
        }
        // Tombstone: UUID noti allo stato di sync ma assenti localmente.
        $tombstones = [];
        if (isset($this->columns['sync_state'])) {
            $present = [];
            foreach ($tables as $table => $rows) {
                foreach ($rows as $r) $present[$table . '|' . $r['uuid']] = true;
            }
            $st = $this->pdo->query('SELECT table_name, uuid FROM sync_state WHERE deleted = 0');
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) {
                $allCfg = method_exists($this,'activeTables') ? $this->activeTables() : self::tables();
                if (isset($allCfg[$s['table_name']]) && empty($allCfg[$s['table_name']]['append_only']) && !isset($present[$s['table_name'] . '|' . $s['uuid']])) {
                    $tombstones[] = ['table' => $s['table_name'], 'uuid' => $s['uuid']];
                }
            }
        }
        return [
            'app' => $this->app,
            'generated_at' => date('c'),
            'tables' => $tables,
            'tombstones' => $tombstones,
        ];
    }

    // ---------- SCHEMA SYNC ----------
    public function ensureSchema(): void
    {
        $this->ensureBeneficiSchema();
        PmaFase1::ensureSchema($this->pdo); try{PmaFase2::ensureSchema($this->pdo); PmaFase3::ensureSchema($this->pdo); PmaFase4::ensureSchema($this->pdo);}catch(Throwable $e){error_log('Sync ensure Fase3: '.$e->getMessage());}
        $this->loadColumns();
        foreach ($this->activeTables() as $table => $cfg) {
            if (isset($this->columns[$table]) && !$this->hasSyncUuid($table)) {
                $this->pdo->exec("ALTER TABLE `$table` ADD COLUMN sync_uuid CHAR(36) NULL, ADD UNIQUE INDEX idx_sync_uuid (sync_uuid)");
                $this->columns[$table]['sync_uuid'] = ['type' => 'char', 'nullable' => true];
            }
        }
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS sync_state (
            table_name VARCHAR(80) NOT NULL,
            uuid CHAR(36) NOT NULL,
            local_id VARCHAR(40) NULL,
            last_source_hash CHAR(64) NULL,
            last_local_hash CHAR(64) NULL,
            deleted TINYINT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (table_name, uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS sync_conflicts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            table_name VARCHAR(80) NOT NULL,
            uuid CHAR(36) NOT NULL,
            kind VARCHAR(40) NOT NULL,
            local_hash CHAR(64) NULL,
            incoming_hash CHAR(64) NULL,
            incoming_json LONGTEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'open',
            resolution VARCHAR(20) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            resolved_at DATETIME NULL,
            resolved_by VARCHAR(80) NULL,
            UNIQUE KEY uq_conflict (table_name, uuid, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS sync_runs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            direction VARCHAR(40) NOT NULL,
            trigger_src VARCHAR(20) NOT NULL,
            mode VARCHAR(10) NOT NULL,
            status VARCHAR(20) NOT NULL,
            summary_json LONGTEXT NULL,
            backup_path VARCHAR(255) NULL,
            started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            finished_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->loadColumns();
    }

    private function state(string $table, string $uuid): ?array
    {
        if (!isset($this->columns['sync_state'])) return null;
        $st = $this->pdo->prepare('SELECT * FROM sync_state WHERE table_name = ? AND uuid = ?');
        $st->execute([$table, $uuid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    private function saveState(string $table, string $uuid, $localId, ?string $srcHash, ?string $localHash, int $deleted = 0): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO sync_state (table_name, uuid, local_id, last_source_hash, last_local_hash, deleted)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE local_id = VALUES(local_id),
                last_source_hash = VALUES(last_source_hash),
                last_local_hash = VALUES(last_local_hash),
                deleted = VALUES(deleted)'
        );
        $st->execute([$table, $uuid, $localId === null ? null : (string)$localId, $srcHash, $localHash, $deleted]);
    }

    private function recordConflict(string $table, string $uuid, string $kind, ?string $localHash, ?string $incomingHash, $incoming): void
    {
        $st = $this->pdo->prepare(
            'INSERT INTO sync_conflicts (table_name, uuid, kind, local_hash, incoming_hash, incoming_json, status)
             VALUES (?, ?, ?, ?, ?, ?, \'open\')
             ON DUPLICATE KEY UPDATE kind = VALUES(kind), local_hash = VALUES(local_hash),
                incoming_hash = VALUES(incoming_hash), incoming_json = VALUES(incoming_json)'
        );
        $st->execute([$table, $uuid, $kind, $localHash, $incomingHash,
            $incoming === null ? null : json_encode($incoming, JSON_UNESCAPED_UNICODE)]);
    }

    private function fallbackUserId(): ?int
    {
        // Admin locale per riferimenti utente non rimappabili su colonne NOT NULL.
        if ($this->app === 'geemt' && $this->tenantId !== null) {
            $st = $this->pdo->prepare(
                "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
                 WHERE u.comitato_id = ? AND u.active = 1 AND LOWER(r.name) IN ('administrator','admin','amministratore')
                 ORDER BY u.id LIMIT 1"
            );
            $st->execute([$this->tenantId]);
        } else {
            $st = $this->pdo->query(
                "SELECT u.id FROM users u JOIN roles r ON r.id = u.role_id
                 WHERE u.active = 1 AND LOWER(r.name) IN ('administrator','admin','amministratore')
                 ORDER BY u.id LIMIT 1"
            );
        }
        $id = $st->fetchColumn();
        return $id === false ? null : (int)$id;
    }

    // Traduce i campi canonici in valori locali. Ritorna [valori, errori[]].
    private function denormalize(string $table, array $fields, array &$stats): array
    {
        $cfg = $this->activeTables()[$table];
        $refs = $cfg['refs'] ?? [];
        foreach ($cfg['vol_refs'] ?? [] as $c) $refs[$c] = 'volunteers';
        $values = [];
        $errors = [];
        foreach ($fields as $col => $val) {
            if (!isset($this->columns[$table][$col])) continue;
            if (isset($refs[$col])) {
                if ($val === null) { $values[$col] = null; continue; }
                $id = $this->idForUuid($refs[$col], $val);
                if ($id === null) {
                    if ($this->columns[$table][$col]['nullable']) {
                        $values[$col] = null;
                        $stats['ref_missing_nullable']++;
                    } else {
                        $errors[] = "$table.$col " . (strpos((string)$val, 'missing:') === 0 ? 'riferimento orfano nella sorgente' : 'riferimento non risolto');
                    }
                } else {
                    $values[$col] = $id;
                }
            } elseif (in_array($col, $cfg['user_refs'] ?? [], true)) {
                if ($val === null) { $values[$col] = null; continue; }
                $id = $this->userByName[strtolower((string)$val)] ?? null;
                if ($id === null) {
                    if ($this->columns[$table][$col]['nullable']) {
                        $values[$col] = null;
                    } else {
                        $values[$col] = $this->fallbackUserId();
                        $stats['user_fallback']++;
                        if ($values[$col] === null) $errors[] = "$table.$col utente non rimappabile";
                    }
                } else {
                    $values[$col] = $id;
                }
            } else {
                $values[$col] = $val;
            }
        }
        return [$values, $errors];
    }

    private function insertRow(string $table, array $values, string $uuid)
    {
        $cfg = $this->activeTables()[$table];
        if ($this->app === 'geemt' && (!empty($cfg['tenant']) || strpos($table,'pma_')===0) && isset($this->columns[$table]['comitato_id'])) {
            $values['comitato_id'] = $this->tenantId;
        }
        if ($this->hasSyncUuid($table)) $values['sync_uuid'] = $uuid;
        if (isset($this->columns[$table]['created_at']) && !isset($values['created_at'])) {
            $values['created_at'] = date('Y-m-d H:i:s');
        }
        if (isset($this->columns[$table]['updated_at']) && !isset($values['updated_at'])) {
            $values['updated_at'] = date('Y-m-d H:i:s');
        }
        $cols = array_keys($values);
        $sql = "INSERT INTO `$table` (`" . implode('`,`', $cols) . "`) VALUES (" .
            implode(',', array_fill(0, count($cols), '?')) . ")";
        $this->pdo->prepare($sql)->execute(array_values($values));
        $pk = $cfg['pk'] ?? 'id';
        $id = $pk === 'id' ? (int)$this->pdo->lastInsertId() : $values[$pk];
        $this->idCache[$table][$uuid] = $id;
        $this->uuidCache[$table][$id] = $uuid;
        return $id;
    }

    private function updateRow(string $table, $id, array $values, string $uuid): void
    {
        $cfg = $this->activeTables()[$table];
        $pk = $cfg['pk'] ?? 'id';
        unset($values[$pk]);
        if ($this->hasSyncUuid($table)) $values['sync_uuid'] = $uuid;
        if (isset($this->columns[$table]['updated_at'])) {
            $values['updated_at'] = date('Y-m-d H:i:s');
        }
        if (!$values) return;
        $sets = implode(', ', array_map(fn($c) => "`$c` = ?", array_keys($values)));
        $params = array_values($values);
        $params[] = $id;
        $this->pdo->prepare("UPDATE `$table` SET $sets WHERE `$pk` = ?")->execute($params);
        $this->idCache[$table][$uuid] = $id;
        $this->uuidCache[$table][$id] = $uuid;
    }

    private function writeAttachment(array $entry, array $values, bool $dry, string $table = ''): ?string
    {
        if (empty($entry['file_b64'])) return null;
        $data = base64_decode($entry['file_b64'], true);
        if ($data === false) return null;
        if (!empty($entry['file_sha256']) && hash('sha256', $data) !== $entry['file_sha256']) {
            return null;
        }
        $ext = pathinfo((string)($values['nome_originale'] ?? 'file'), PATHINFO_EXTENSION);
        $name = 'sync-' . substr(hash('sha256', $entry['uuid']), 0, 24) . ($ext ? '.' . $ext : '');
        if (!$dry) {
            $dir = $this->attachmentDir($table);
            if (!is_dir($dir)) mkdir($dir, 0700, true);
            $path = $dir . '/' . $name;
            if (!is_file($path) || hash_file('sha256', $path) !== hash('sha256', $data)) {
                file_put_contents($path, $data, LOCK_EX);
                chmod($path, 0600);
            }
        }
        return $name;
    }

    private function backup(string $direction): ?string
    {
        $dir = $this->privateDir . '/sync-backups';
        if (!is_dir($dir)) mkdir($dir, 0700, true);
        $path = $dir . '/backup-' . date('Ymd-His') . '-' . preg_replace('/[^a-z0-9-]/i', '', $direction) . '.json';
        $dump = ['app' => $this->app, 'tenant' => $this->tenantId, 'created_at' => date('c'), 'tables' => []];
        foreach ($this->activeTables() as $table => $cfg) {
            if (isset($this->columns[$table])) $dump['tables'][$table] = $this->localRows($table);
        }
        foreach (['sync_state', 'sync_conflicts'] as $t) {
            if (isset($this->columns[$t])) {
                $dump['tables'][$t] = $this->pdo->query("SELECT * FROM `$t`")->fetchAll(PDO::FETCH_ASSOC);
            }
        }
        file_put_contents($path, json_encode($dump, JSON_UNESCAPED_UNICODE), LOCK_EX);
        chmod($path, 0600);
        return $path;
    }

    // ---------- IMPORT ----------
    // $mode: 'dry' (nessuna scrittura, transazione con rollback) oppure 'apply'.
    public function import(array $snapshot, string $mode, string $trigger): array
    {
        $dry = $mode !== 'apply';
        $direction = ($snapshot['app'] ?? 'peer') . '->' . $this->app;
        $stats = ['inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'adopted' => 0,
            'conflicts' => 0, 'deleted' => 0, 'skipped' => 0,
            'ref_missing_nullable' => 0, 'user_fallback' => 0];
        $details = [];
        $backupPath = null;
        $runId = null;

        $lock = $this->pdo->query("SELECT GET_LOCK('geem_sync', 10)")->fetchColumn();
        if ((int)$lock !== 1) {
            return ['ok' => false, 'error' => 'Sincronizzazione gia in corso', 'direction' => $direction];
        }
        try {
            if (!$dry) {
                $this->ensureSchema();
                $backupPath = $this->backup($direction);
                $this->pdo->prepare(
                    'INSERT INTO sync_runs (direction, trigger_src, mode, status, backup_path) VALUES (?, ?, ?, \'running\', ?)'
                )->execute([$direction, $trigger, $mode, $backupPath]);
                $runId = (int)$this->pdo->lastInsertId();
            }
            $this->pdo->beginTransaction();
            try {
                if ($dry && !isset($this->columns['sync_state'])) {
                    // Dry-run prima della prima applicazione: schema sync assente,
                    // si simula con stato vuoto senza creare nulla.
                    $details[] = 'Schema sync non ancora creato: simulazione con stato vuoto';
                }
                foreach ($this->activeTables() as $table => $cfg) {
                    if (!isset($this->columns[$table])) continue;
                    $incoming = $snapshot['tables'][$table] ?? [];
                    $this->importTable($table, $cfg, $incoming, $dry, $stats, $details);
                }
                // Tombstone in ordine inverso (figli prima dei genitori).
                $tombs = $snapshot['tombstones'] ?? [];
                $order = array_flip(array_keys($this->activeTables()));
                usort($tombs, fn($a, $b) => ($order[$b['table']] ?? 0) <=> ($order[$a['table']] ?? 0));
                foreach ($tombs as $t) {
                    $this->applyTombstone($t['table'], $t['uuid'], $dry, $stats, $details);
                }
                if ($dry) {
                    $this->pdo->rollBack();
                } else {
                    try{PmaFase2::recalcStock($this->pdo,$this->tenantId);}catch(Throwable $e){} $this->pdo->commit();
                }
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $e;
            }
            $result = ['ok' => true, 'direction' => $direction, 'mode' => $mode,
                'stats' => $stats, 'details' => array_slice($details, 0, 200),
                'backup' => $backupPath ? basename($backupPath) : null];
            if (!$dry && $runId) {
                $this->pdo->prepare(
                    'UPDATE sync_runs SET status = \'ok\', summary_json = ?, finished_at = NOW() WHERE id = ?'
                )->execute([json_encode($result, JSON_UNESCAPED_UNICODE), $runId]);
            }
            return $result;
        } catch (Throwable $e) {
            if (!$dry && $runId) {
                try {
                    $this->pdo->prepare(
                        'UPDATE sync_runs SET status = \'error\', summary_json = ?, finished_at = NOW() WHERE id = ?'
                    )->execute([json_encode(['error' => $e->getMessage()]), $runId]);
                } catch (Throwable $ignored) {
                }
            }
            return ['ok' => false, 'direction' => $direction, 'mode' => $mode,
                'error' => $e->getMessage(), 'stats' => $stats, 'details' => array_slice($details, 0, 200)];
        } finally {
            $this->pdo->query("SELECT RELEASE_LOCK('geem_sync')");
        }
    }

    // Traduce i riferimenti UUID sorgente negli UUID locali noti (adozioni/inserimenti
    // di questo run), per confrontare la forma canonica in arrivo con quella locale.
    private function translateFields(string $table, array $fields): array
    {
        $cfg = $this->activeTables()[$table];
        $refs = $cfg['refs'] ?? [];
        foreach ($cfg['vol_refs'] ?? [] as $c) $refs[$c] = 'volunteers';
        foreach ($refs as $col => $target) {
            $v = $fields[$col] ?? null;
            if ($v !== null && isset($this->uuidMap[$target][$v])) {
                $fields[$col] = $this->uuidMap[$target][$v];
            }
        }
        return $fields;
    }

    private function compareHash(string $table, array $fields): string
    {
        $cfg = $this->activeTables()[$table];
        foreach ($cfg['user_refs'] ?? [] as $c) unset($fields[$c]);
        if ($table === 'pma_diario_clinico' && array_key_exists('recorded_at', $fields)) {
            $fields['recorded_at'] = $fields['created_at'] ?? null;
        }
        ksort($fields);
        return self::hashOf($fields);
    }

    private function importTable(string $table, array $cfg, array $incoming, bool $dry, array &$stats, array &$details): void
    {
        $pk = $cfg['pk'] ?? 'id';
        // Indice locale per UUID e per forma canonica (adozione iniziale).
        $localByUuid = [];
        $localCanon = [];
        foreach ($this->localRows($table) as $row) {
            $u = $this->uuidOf($table, $row);
            $localByUuid[$u] = $row;
            $localCanon[$u] = $this->canonical($table, $row, true);
        }
        $claimed = []; // id locali gia' abbinati in questo run

        foreach ($incoming as $entry) {
            $uuid = $entry['uuid'];
            $fields = $entry['fields'];
            $inHash = $entry['hash'];
            $cmpFields = $this->translateFields($table, $fields);
            $cmpHash = $this->compareHash($table, $cmpFields);
            $state = $this->state($table, $uuid);
            $local = $localByUuid[$uuid] ?? null;

            if ($local === null && $state === null) {
                // Adozione iniziale: stessa forma canonica oppure chiave naturale.
                $adopt = $this->findAdoption($table, $cfg, $cmpFields, $localByUuid, $localCanon, $claimed);
                if ($adopt !== null) {
                    [$local, $adoptKind] = $adopt;
                    $claimed[$local[$pk]] = true;
                    $this->uuidMap[$table][$uuid] = $dry ? $this->uuidOf($table, $local) : $uuid;
                    $localHash = self::hashOf($localCanon[$this->uuidOf($table, $local)]);
                    if ($localHash === $cmpHash) {
                        $stats['adopted']++;
                        $stats['unchanged']++;
                        if (!$dry) {
                            $this->updateRow($table, $local[$pk], [], $uuid);
                            $this->saveState($table, $uuid, $local[$pk], $inHash, $inHash);
                        }
                        $this->idCache[$table][$uuid] = $local[$pk];
                        continue;
                    }
                    // Stessa entita' naturale ma contenuti diversi e nessuna base
                    // comune: conflitto iniziale, non sovrascrivere.
                    $stats['conflicts']++;
                    $details[] = "Conflitto iniziale $table $uuid ($adoptKind): contenuti diversi su entrambi i lati";
                    if (!$dry) {
                        $this->recordConflict($table, $uuid, 'initial_divergence', $localHash, $inHash, $entry);
                    }
                    $this->idCache[$table][$uuid] = $local[$pk];
                    continue;
                }
            }

            if ($local === null) {
                if ($state !== null && empty($state['deleted'])) {
                    // Cancellato localmente, non ancora propagato.
                    if ($inHash === $state['last_source_hash']) {
                        $stats['skipped']++;
                        $details[] = "$table $uuid: cancellazione locale in attesa di propagazione";
                        continue;
                    }
                    $stats['conflicts']++;
                    $details[] = "Conflitto $table $uuid: cancellato qui, modificato sull'altro lato";
                    if (!$dry) $this->recordConflict($table, $uuid, 'delete_vs_edit', null, $inHash, $entry);
                    continue;
                }
                if ($state !== null && !empty($state['deleted']) && $inHash === $state['last_source_hash']) {
                    $stats['skipped']++;
                    continue;
                }
                // Nuovo record.
                [$values, $errors] = $this->denormalize($table, $fields, $stats);
                if ($errors) {
                    $stats['skipped']++;
                    $details[] = 'Saltato ' . implode('; ', $errors);
                    continue;
                }
                if (!empty($cfg['attachment'])) {
                    $name = $this->writeAttachment($entry, $values, $dry, $table);
                    if ($name !== null) $values['nome_archivio'] = $name;
                    elseif (isset($this->columns[$table]['nome_archivio']) && !$this->columns[$table]['nome_archivio']['nullable']) {
                        $values['nome_archivio'] = 'sync-missing-' . substr(hash('sha256', $uuid), 0, 16);
                    }
                }
                $id = $this->insertRow($table, $values, $uuid);
                $this->uuidMap[$table][$uuid] = $uuid;
                $stats['inserted']++;
                if (!$dry) {
                    $localHash = self::hashOf($this->canonical($table, $this->fetchRow($table, $id), true));
                    $this->saveState($table, $uuid, $id, $inHash, $localHash);
                }
                continue;
            }

            // Record presente su entrambi i lati.
            $claimed[$local[$pk]] = true;
            $this->uuidMap[$table][$uuid] = $uuid;
            $localHash = self::hashOf($localCanon[$uuid]);
            if ($localHash === $cmpHash) {
                $stats['unchanged']++;
                if (!$dry) {
                    if (empty($local['sync_uuid']) && $this->hasSyncUuid($table)) {
                        $this->updateRow($table, $local[$pk], [], $uuid);
                    }
                    $this->saveState($table, $uuid, $local[$pk], $inHash, $localHash);
                }
                continue;
            }
            if (!empty($cfg['append_only'])) {
                $stats['conflicts']++;
                $details[] = "Conflitto append-only $table $uuid: storia clinica non sovrascrivibile";
                if (!$dry) $this->recordConflict($table, $uuid, 'append_only_divergence', $localHash, $inHash, $entry);
                continue;
            }
            $baseLocal = $state['last_local_hash'] ?? null;
            $baseSource = $state['last_source_hash'] ?? null;
            $localChanged = $baseLocal === null ? true : ($localHash !== $baseLocal);
            $sourceChanged = $baseSource === null ? true : ($inHash !== $baseSource);
            if (!$localChanged && $sourceChanged) {
                // Fast-forward: applica la versione in arrivo.
                [$values, $errors] = $this->denormalize($table, $fields, $stats);
                if ($errors) {
                    $stats['skipped']++;
                    $details[] = 'Saltato ' . implode('; ', $errors);
                    continue;
                }
                if (!empty($cfg['attachment'])) {
                    $name = $this->writeAttachment($entry, $values, $dry, $table);
                    if ($name !== null) $values['nome_archivio'] = $name;
                }
                $this->updateRow($table, $local[$pk], $values, $uuid);
                $stats['updated']++;
                if (!$dry) {
                    $newLocalHash = self::hashOf($this->canonical($table, $this->fetchRow($table, $local[$pk]), true));
                    $this->saveState($table, $uuid, $local[$pk], $inHash, $newLocalHash);
                }
            } elseif ($localChanged && !$sourceChanged) {
                // Modificato solo qui: verra' propagato dalla direzione inversa.
                $stats['unchanged']++;
            } else {
                $stats['conflicts']++;
                $details[] = "Conflitto $table $uuid: modificato su entrambi i lati";
                if (!$dry) $this->recordConflict($table, $uuid, 'both_modified', $localHash, $inHash, $entry);
            }
        }
    }

    private function fetchRow(string $table, $id): array
    {
        $pk = $this->activeTables()[$table]['pk'] ?? 'id';
        $st = $this->pdo->prepare("SELECT * FROM `$table` WHERE `$pk` = ?");
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    private function findAdoption(string $table, array $cfg, array $fields, array $localByUuid, array $localCanon, array $claimed): ?array
    {
        $pk = $cfg['pk'] ?? 'id';
        // 1) Forma canonica identica.
        foreach ($localByUuid as $u => $row) {
            if (isset($claimed[$row[$pk]])) continue;
            if ($this->state($table, $u) !== null) continue;
            if (self::hashOf($localCanon[$u]) === $this->compareHash($table, $fields)) {
                return [$row, 'identico'];
            }
        }
        // 2) Chiave naturale.
        foreach ($cfg['natural'] ?? [] as $keys) {
            $ok = true;
            foreach ($keys as $k) {
                if (!isset($fields[$k]) || $fields[$k] === null || $fields[$k] === '') { $ok = false; break; }
            }
            if (!$ok) continue;
            $matches = [];
            foreach ($localByUuid as $u => $row) {
                if (isset($claimed[$row[$pk]])) continue;
                if ($this->state($table, $u) !== null) continue;
                $same = true;
                foreach ($keys as $k) {
                    $lv = $localCanon[$u][$k] ?? null;
                    if ((string)$lv !== (string)$fields[$k]) { $same = false; break; }
                }
                if ($same) $matches[] = $row;
            }
            if (count($matches) === 1) return [$matches[0], 'chiave naturale ' . implode('+', $keys)];
        }
        // 3) Donazioni importate: marcatore nelle note.
        if ($table === 'rendicontazione_donazioni' && preg_match('/\[Import spazio donazioni ID (\d+)\]/', (string)($fields['note'] ?? ''), $m)) {
            foreach ($localByUuid as $u => $row) {
                if (isset($claimed[$row[$pk]])) continue;
                if (strpos((string)($row['note'] ?? ''), '[Import spazio donazioni ID ' . $m[1] . ']') !== false) {
                    return [$row, 'marcatore import donazioni'];
                }
            }
        }
        return null;
    }

    private function applyTombstone(string $table, string $uuid, bool $dry, array &$stats, array &$details): void
    { $allCfg=self::tables(); if(!empty($allCfg[$table]['append_only'])){ if(!$dry)$this->recordConflict($table,$uuid,'append_only_delete',null,null,['tombstone'=>true]); $stats['conflicts']=($stats['conflicts']??0)+1; return; }
        if (!isset($this->activeTables()[$table]) || !isset($this->columns[$table])) return;
        $cfg = $this->activeTables()[$table];
        $pk = $cfg['pk'] ?? 'id';
        $id = $this->idForUuid($table, $uuid);
        $state = $this->state($table, $uuid);
        if ($id === null) {
            if (!$dry && $state !== null) {
                $this->saveState($table, $uuid, null, $state['last_source_hash'], null, 1);
            }
            return;
        }
        $row = $this->fetchRow($table, $id);
        if (!$row) return;
        $localHash = self::hashOf($this->canonical($table, $row, true));
        $baseLocal = $state['last_local_hash'] ?? null;
        if ($baseLocal !== null && $localHash !== $baseLocal) {
            $stats['conflicts']++;
            $details[] = "Conflitto $table $uuid: cancellato sull'altro lato, modificato qui";
            if (!$dry) $this->recordConflict($table, $uuid, 'edit_vs_delete', $localHash, null, ['tombstone' => true]);
            return;
        }
        try {
            $this->pdo->prepare("DELETE FROM `$table` WHERE `$pk` = ?")->execute([$id]);
            if (!empty($cfg['attachment']) && !empty($row['nome_archivio']) && !$dry) {
                $path = $this->attachmentDir($table) . '/' . basename($row['nome_archivio']);
                if (is_file($path)) unlink($path);
            }
            $stats['deleted']++;
        } catch (Throwable $e) {
            // Vincoli FK: archivia se possibile, altrimenti conflitto.
            if (isset($this->columns[$table]['archived_at']) && empty($row['archived_at'])) {
                $this->pdo->prepare("UPDATE `$table` SET archived_at = NOW() WHERE `$pk` = ?")->execute([$id]);
                $stats['deleted']++;
                $details[] = "$table $uuid: archiviato invece di cancellato (vincoli referenziali)";
            } else {
                $stats['conflicts']++;
                $details[] = "Conflitto $table $uuid: cancellazione bloccata da vincoli referenziali";
                if (!$dry) $this->recordConflict($table, $uuid, 'delete_blocked', $localHash, null, ['tombstone' => true]);
                return;
            }
        }
        if (!$dry) {
            $this->saveState($table, $uuid, null, $state['last_source_hash'] ?? null, null, 1);
        }
    }

    // ---------- CONFLITTI ----------
    public function openConflicts(): array
    {
        if (!isset($this->columns['sync_conflicts'])) return [];
        return $this->pdo->query(
            "SELECT * FROM sync_conflicts WHERE status = 'open' ORDER BY created_at DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    public function recentRuns(int $limit = 10): array
    {
        if (!isset($this->columns['sync_runs'])) return [];
        $st = $this->pdo->prepare('SELECT * FROM sync_runs ORDER BY id DESC LIMIT ?');
        $st->bindValue(1, $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // Risoluzione admin: 'source' applica la versione in arrivo, 'local' tiene la locale.
    public function resolveConflict(int $conflictId, string $choice, string $by): array
    {
        $this->ensureSchema();
        $st = $this->pdo->prepare("SELECT * FROM sync_conflicts WHERE id = ? AND status = 'open'");
        $st->execute([$conflictId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return ['ok' => false, 'error' => 'Conflitto non trovato o gia risolto'];
        $table = $c['table_name'];
        $uuid = $c['uuid'];
        $incoming = $c['incoming_json'] ? json_decode($c['incoming_json'], true) : null;
        $stats = ['ref_missing_nullable' => 0, 'user_fallback' => 0];
        $this->pdo->beginTransaction();
        try {
            $allCfg = method_exists($this,'activeTables') ? $this->activeTables() : self::tables();
            if ($choice === 'source' && !empty($allCfg[$table]['append_only']) && $this->idForUuid($table,$uuid) !== null) {
                throw new RuntimeException('Storia clinica append-only: la versione locale non puo essere sovrascritta o cancellata; conserva locale e registra una correzione.');
            }
            if ($choice === 'source') {
                if (!empty($incoming['tombstone'])) {
                    $id = $this->idForUuid($table, $uuid);
                    if ($id !== null) {
                        $pk = $this->activeTables()[$table]['pk'] ?? 'id';
                        $this->pdo->prepare("DELETE FROM `$table` WHERE `$pk` = ?")->execute([$id]);
                    }
                    $this->saveState($table, $uuid, null, $c['incoming_hash'], null, 1);
                } else {
                    [$values, $errors] = $this->denormalize($table, $incoming['fields'], $stats);
                    if ($errors) throw new RuntimeException(implode('; ', $errors));
                    $cfg = $this->activeTables()[$table];
                    if (!empty($cfg['attachment'])) {
                        $name = $this->writeAttachment($incoming, $values, false, $table);
                        if ($name !== null) $values['nome_archivio'] = $name;
                    }
                    $id = $this->idForUuid($table, $uuid);
                    if ($id === null) {
                        // Adozione iniziale: cerca la riga locale in conflitto per chiave naturale.
                        $localByUuid = [];
                        $localCanon = [];
                        foreach ($this->localRows($table) as $row) {
                            $u = $this->uuidOf($table, $row);
                            $localByUuid[$u] = $row;
                            $localCanon[$u] = $this->canonical($table, $row, true);
                        }
                        $adopt = $this->findAdoption($table, $cfg, $incoming['fields'], $localByUuid, $localCanon, []);
                        if ($adopt !== null) $id = $adopt[0][$cfg['pk'] ?? 'id'];
                    }
                    if ($id === null) {
                        $id = $this->insertRow($table, $values, $uuid);
                    } else {
                        $this->updateRow($table, $id, $values, $uuid);
                    }
                    $localHash = self::hashOf($this->canonical($table, $this->fetchRow($table, $id), true));
                    $this->saveState($table, $uuid, $id, $incoming['hash'], $localHash);
                }
            } else {
                // Tiene la versione locale: aggiorna la base per non ripresentare il conflitto.
                $id = $this->idForUuid($table, $uuid);
                $localHash = null;
                if ($id !== null) {
                    $localHash = self::hashOf($this->canonical($table, $this->fetchRow($table, $id), true));
                }
                $this->saveState($table, $uuid, $id, $c['incoming_hash'], $localHash, $id === null ? 1 : 0);
            }
            $this->pdo->prepare(
                "UPDATE sync_conflicts SET status = 'resolved', resolution = ?, resolved_at = NOW(), resolved_by = ? WHERE id = ?"
            )->execute([$choice, $by, $conflictId]);
            $this->pdo->commit();
            return ['ok' => true];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
