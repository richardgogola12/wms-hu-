<?php
declare(strict_types=1);

/**
 * Kontrola, či je databáza aktualizovaná na úroveň kódu.
 *
 * Keď sa nasadí nová verzia a zabudne sa spustiť migrácia, aplikácia
 * inak spadne na nezrozumiteľnú chybu 500. Táto trieda zistí, ktoré
 * migrácie chýbajú, a umožní to používateľovi jasne oznámiť.
 */
final class SchemaCheck
{
    /**
     * Čo ktorá migrácia prináša.
     * Formát: 'súbor.sql' => [['tabuľka', 'stĺpec'|null], …]
     * Hodnota null pri stĺpci znamená, že sa overuje existencia celej tabuľky.
     */
    public const REQUIRED = [
        'migrate_001_picking.sql' => [
            ['document_items', 'picked_quantity'],
        ],
        'migrate_002_target_location.sql' => [
            ['document_items', 'target_location_id'],
        ],
        'migrate_003_operations.sql' => [
            ['users', 'locked_until'],
            ['companies', 'locked_until'],
            ['documents', 'locked_by'],
            ['documents', 'is_reserved'],
            ['products', 'pack_size'],
            ['stock_items', 'expiry_date'],
        ],
        'migrate_004_offline.sql' => [
            ['scan_tokens', null],
        ],
        'migrate_005_orders.sql' => [
            ['orders', null],
            ['order_items', null],
            ['documents', 'order_id'],
        ],
        'migrate_006_purchasing.sql' => [
            ['products', 'default_supplier_id'],
            ['product_barcodes', null],
            ['supplier_prices', null],
        ],
        'migrate_007_warehouse_access.sql' => [
            ['user_warehouses', null],
            ['user_companies', 'restrict_warehouses'],
        ],
        'migrate_010_password_reset.sql' => [
            ['password_resets', null],
        ],
        'migrate_009_relocation.sql' => [
            /* prináša len novú hodnotu do ENUM stĺpca – overuje sa
               v REQUIRED_ENUMS nižšie */
        ],
        'migrate_011_erp.sql' => [
            ['currencies', null],
            ['exchange_rates', null],
            ['unit_conversions', null],
            ['price_levels', null],
            ['product_prices', null],
            ['stock_layers', null],
            ['landed_costs', null],
            ['attachments', null],
            ['comments', null],
            ['saved_views', null],
            ['saved_view_users', null],
            ['pick_waves', null],
            ['pallets', null],
            ['orders', 'order_type'],
            ['documents', 'sales_order_id'],
            ['document_items', 'unit_factor'],
            ['document_items', 'discount_pct'],
            ['document_items', 'landed_cost'],
            ['order_items', 'reserved_quantity'],
            ['order_items', 'delivered_quantity'],
            ['order_items', 'unit_factor'],
            ['order_items', 'discount_pct'],
            ['orders', 'confirmed_at'],
            ['documents', 'wave_id'],
            ['documents', 'currency_id'],
            ['companies', 'valuation_method'],
            ['companies', 'gs1_prefix'],
            ['locations', 'capacity_mode'],
            ['locations', 'max_weight_kg'],
            ['inventories', 'scope'],
            ['partners', 'price_level_id'],
        ],
        'migrate_012_context.sql' => [
            ['user_settings', null],
            ['user_companies', 'last_warehouse_id'],
            ['warehouses', 'sort_order'],
        ],
        'migrate_008_operations2.sql' => [
            ['inventories', 'is_blind'],
            ['roles', 'perms_version'],
            ['login_attempts', null],
        ],
        'migrate_013_order_status.sql' => [
            /* mení len zoznam hodnôt stavu – pozri REQUIRED_ENUMS */
        ],
        'migrate_014_blocking.sql' => [
            ['stock_blocks', null],
            ['stock_items', 'blocked_quantity'],
        ],
        'migrate_015_errors.sql' => [
            ['app_errors', null],
        ],
        'migrate_016_claims.sql' => [
            ['claims', null],
            ['claim_items', null],
            ['documents', 'claim_id'],
        ],
        'migrate_017_serials.sql' => [
            ['serial_numbers', null],
            ['document_item_serials', null],
        ],
        'migrate_018_kits.sql' => [
            ['product_components', null],
            ['kit_operations', null],
        ],
        'migrate_019_shipments.sql' => [
            ['carriers', null],
            ['shipments', null],
            ['shipment_documents', null],
        ],
        'migrate_020_view_access.sql' => [
            ['saved_view_users', null],
        ],
    ];

    /**
     * Hodnoty, ktoré musí ENUM stĺpec poznať.
     * Formát: 'súbor.sql' => [['tabuľka', 'stĺpec', 'hodnota'], …]
     *
     * Niektoré migrácie nepridávajú stĺpec, len rozširujú zoznam
     * povolených hodnôt. Taká chýbajúca migrácia je zradnejšia než
     * chýbajúci stĺpec: zápis neznámej hodnoty neskončí hláškou
     * „neznámy stĺpec", ale podľa nastavenia servera buď chybou pri
     * ukladaní, alebo tichým uložením prázdnej hodnoty – a doklad
     * zmizne zo zoznamov. Preto sa kontrolujú rovnako ako stĺpce.
     */
    public const REQUIRED_ENUMS = [
        'migrate_009_relocation.sql' => [
            ['stock_movements', 'doc_type', 'PL'],
        ],
        'migrate_013_order_status.sql' => [
            ['orders', 'status', 'CONFIRMED'],
        ],
        'migrate_016_claims.sql' => [
            ['documents', 'doc_type', 'VO'],
            ['documents', 'doc_type', 'VD'],
            ['document_series', 'doc_type', 'VO'],
            ['stock_movements', 'doc_type', 'VD'],
        ],
    ];

    /**
     * Zistí chýbajúce migrácie.
     *
     * @return array<string,array<int,string>>  migrácia => zoznam chýbajúcich vecí
     */
    public static function missing(): array
    {
        $db = cfg('db.name', '');
        if ($db === '') {
            return [];
        }

        $tables = [];
        foreach (DB::all('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = :d',
                         ['d' => $db]) as $r) {
            $tables[strtolower((string)($r['TABLE_NAME'] ?? $r['table_name'] ?? ''))] = true;
        }
        $columns = [];
        $types   = [];
        foreach (DB::all('SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE FROM information_schema.COLUMNS
                           WHERE TABLE_SCHEMA = :d',
                         ['d' => $db]) as $r) {
            $t = strtolower((string)($r['TABLE_NAME'] ?? $r['table_name'] ?? ''));
            $c = strtolower((string)($r['COLUMN_NAME'] ?? $r['column_name'] ?? ''));
            $columns[$t . '.' . $c] = true;
            $types[$t . '.' . $c]   = (string)($r['COLUMN_TYPE'] ?? $r['column_type'] ?? '');
        }

        $missing = [];
        foreach (self::REQUIRED as $file => $needs) {
            foreach ($needs as [$table, $column]) {
                $t = strtolower($table);
                if ($column === null) {
                    if (!isset($tables[$t])) {
                        $missing[$file][] = 'tabuľka ' . $table;
                    }
                } elseif (isset($tables[$t]) && !isset($columns[$t . '.' . strtolower($column)])) {
                    $missing[$file][] = $table . '.' . $column;
                } elseif (!isset($tables[$t])) {
                    $missing[$file][] = 'tabuľka ' . $table;
                }
            }
        }

        foreach (self::REQUIRED_ENUMS as $file => $needs) {
            foreach ($needs as [$table, $column, $value]) {
                $key  = strtolower($table) . '.' . strtolower($column);
                $type = $types[$key] ?? '';
                if ($type === '') {
                    continue;   /* stĺpec rieši kontrola vyššie */
                }
                /* V COLUMN_TYPE je zoznam v tvare enum('A','B'). */
                if (!str_contains($type, "'" . $value . "'")) {
                    $missing[$file][] = $table . '.' . $column . ' – chýba hodnota ' . $value;
                }
            }
        }
        return $missing;
    }

    /** Je databáza aktuálna? Výsledok sa v rámci relácie ukladá, aby sa nekontrolovalo stále dokola. */
    public static function isCurrent(): bool
    {
        if (isset($_SESSION['schema_ok']) && $_SESSION['schema_ok'] === true) {
            return true;
        }
        $ok = self::missing() === [];
        if ($ok) {
            $_SESSION['schema_ok'] = true;
        }
        return $ok;
    }

    /** Vynúti opätovnú kontrolu (napr. po spustení migrácií) */
    public static function forget(): void
    {
        unset($_SESSION['schema_ok']);
    }

    /**
     * Je táto výnimka spôsobená zastaranou schémou?
     * MySQL: 1054 = neznámy stĺpec, 1146 = neexistujúca tabuľka.
     */
    public static function looksLikeSchemaError(Throwable $e): bool
    {
        $m = $e->getMessage();
        return str_contains($m, '1054') || str_contains($m, '1146')
            || str_contains($m, 'Unknown column') || str_contains($m, "doesn't exist");
    }
}
