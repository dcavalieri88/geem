<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
/**
 * Regole di accesso al magazzino GEEM.
 *
 * Sola lettura: consulta inventario e registri, non esporta e non modifica.
 * Operatore: movimenti operativi (carico, DDT, rientro, segnalazione guasti).
 * Disaster Manager / Amministratore: anagrafica articoli, rettifiche,
 * dismissioni e ogni correzione che puo' alterare la storia inventariale.
 */
class WarehouseAccess
{
    public static function canView(): bool
    {
        return User::isManager() || User::isOperator() || User::isReadOnly();
    }

    public static function canOperate(): bool
    {
        return User::isManager() || User::isOperator();
    }

    public static function canManage(): bool
    {
        return User::isManager();
    }

    public static function canExport(): bool
    {
        return self::canOperate();
    }

    public static function canEditArticle(): bool
    {
        return self::canManage();
    }

    public static function canAdjustStock(): bool
    {
        return self::canManage();
    }

    public static function canDismiss(): bool
    {
        return self::canManage();
    }

    public static function requireView(): void
    {
        if (!self::canView()) {
            http_response_code(403);
            exit('Accesso negato: profilo non abilitato al magazzino.');
        }
    }

    public static function requireOperate(): void
    {
        if (!self::canOperate()) {
            http_response_code(403);
            exit('Accesso negato: operazione di magazzino riservata a Operatore, Disaster Manager e Amministratore.');
        }
    }

    public static function requireManage(string $operazione = 'operazione'): void
    {
        if (!self::canManage()) {
            http_response_code(403);
            exit('Accesso negato: ' . $operazione . ' riservata a Disaster Manager e Amministratore.');
        }
    }
}
