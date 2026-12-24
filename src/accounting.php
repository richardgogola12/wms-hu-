<?php
declare(strict_types=1);

/**
 * Export dokladov do účtovníctva.
 *
 * Tri formáty, každý na iný účel:
 *
 *   ISDOC    slovenský/český štandard pre faktúry a dodacie listy,
 *            prečíta ho Pohoda, Money, Helios aj Abra
 *   XML      vlastná štruktúra so všetkým, čo o doklade vieme –
 *            na mieru pre účtovníka, ktorý si napíše prevod
 *   CSV      jednoduchý riadkový výpis pre tých, čo si to chcú
 *            pretiahnuť do Excelu
 *
 * Export nič nemení ani neoznačuje. Doklad sa dá vyexportovať opakovane –
 * účtovník si vypýta opravu častejšie, než by sa čakalo, a zamykanie
 * exportovaných dokladov by len robilo problémy. Čo je uzavreté, stráži
 * uzávierka obdobia (`companies.locked_until`).
 */
final class Accounting
{
    /** Formáty do výberu. */
    public static function formats(): array
    {
        return [
            'isdoc' => 'ISDOC 6.0.1 – štandard pre účtovné programy',
            'xml'   => 'XML – úplné dáta dokladov',
            'csv'   => 'CSV – riadkový výpis pre Excel',
        ];
    }

    /**
     * Doklady za obdobie.
     *
     * @return array<int,array>
     */
    public static function documents(int $companyId, string $from, string $to, array $types = []): array
    {
        $arg = ['c' => $companyId, 'f' => $from, 't' => $to];
        $sql = "SELECT d.*, p.name AS partner_name, p.ico AS partner_ico, p.dic AS partner_dic,
                       p.ic_dph AS partner_ic_dph, p.street AS partner_street,
                       p.city AS partner_city, p.zip AS partner_zip, p.country AS partner_country,
                       w.code AS wh_code, cu.code AS currency_code
                  FROM documents d
                  LEFT JOIN partners   p  ON p.id = d.partner_id
                  LEFT JOIN warehouses w  ON w.id = d.warehouse_id
                  LEFT JOIN currencies cu ON cu.id = d.currency_id
                 WHERE d.company_id = :c AND d.status = 'POSTED'
                   AND d.doc_date BETWEEN :f AND :t";
        if ($types) {
            $ph = [];
            foreach (array_values($types) as $i => $t) {
                $ph[]            = ':t' . $i;
                $arg['t' . $i]   = $t;
            }
            $sql .= ' AND d.doc_type IN (' . implode(',', $ph) . ')';
        }
        $sql .= ' ORDER BY d.doc_date, d.id';
        return DB::all($sql, $arg);
    }

    /** Riadky dokladu aj s kartou. */
    public static function items(int $documentId): array
    {
        return DB::all(
            'SELECT di.*, p.code AS product_code, p.name AS product_name, p.ean,
                    u.code AS unit_code
               FROM document_items di
               JOIN products p ON p.id = di.product_id
               LEFT JOIN units u ON u.id = COALESCE(di.unit_id, p.unit_id)
              WHERE di.document_id = :d
              ORDER BY di.line_no, di.id',
            ['d' => $documentId]
        );
    }

    /**
     * Zostaví export a pošle ho prehliadaču ako súbor.
     *
     * @param array<int,array> $docs
     */
    public static function send(string $format, array $docs, string $from, string $to): never
    {
        $name = 'doklady_' . $from . '_' . $to;
        switch ($format) {
            case 'isdoc':
                $body = self::isdoc($docs);
                self::download($name . '.isdocx.xml', 'application/xml', $body);
            case 'csv':
                $body = self::csv($docs);
                self::download($name . '.csv', 'text/csv', $body);
            default:
                $body = self::xml($docs);
                self::download($name . '.xml', 'application/xml', $body);
        }
    }

    /** Pošle hotový obsah ako súbor na stiahnutie. */
    private static function download(string $file, string $mime, string $body): never
    {
        header('Content-Type: ' . $mime . '; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('Content-Length: ' . (string)strlen($body));
        echo $body;
        exit;
    }

    /* ==================================================================
     * ISDOC
     * ================================================================== */

    /**
     * ISDOC 6.0.1. Jeden súbor obsahuje viac dokladov v obálke
     * `<Invoices>` – tak to prijímajú bežné účtovné programy pri
     * dávkovom importe.
     */
    public static function isdoc(array $docs): string
    {
        $co = Auth::company();
        $x  = new XMLWriter();
        $x->openMemory();
        $x->setIndent(true);
        $x->setIndentString('  ');
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('Invoices');
        $x->writeAttribute('xmlns', 'http://isdoc.cz/namespace/2013');
        $x->writeAttribute('version', '6.0.1');

        foreach ($docs as $d) {
            $items = self::items((int)$d['id']);
            $x->startElement('Invoice');
            $x->writeElement('DocumentType', self::isdocType((string)$d['doc_type']));
            $x->writeElement('ID', (string)$d['number']);
            $x->writeElement('IssueDate', (string)$d['doc_date']);
            $x->writeElement('TaxPointDate', (string)$d['doc_date']);
            $x->writeElement('LocalCurrencyCode', (string)($d['currency_code'] ?? Money::homeCode()));
            $x->writeElement('CurrRate', number_format((float)($d['exchange_rate'] ?: 1), 6, '.', ''));

            /* dodávateľ – my */
            $x->startElement('AccountingSupplierParty');
            self::isdocParty($x, [
                'name'    => (string)($co['name'] ?? ''),
                'street'  => (string)($co['street'] ?? ''),
                'city'    => (string)($co['city'] ?? ''),
                'zip'     => (string)($co['zip'] ?? ''),
                'country' => (string)($co['country'] ?? 'SK'),
                'ico'     => (string)($co['ico'] ?? ''),
                'dic'     => (string)($co['dic'] ?? ''),
                'icdph'   => (string)($co['ic_dph'] ?? ''),
            ]);
            $x->endElement();

            /* odberateľ – partner z dokladu */
            $x->startElement('AccountingCustomerParty');
            self::isdocParty($x, [
                'name'    => (string)($d['partner_name'] ?? 'Neuvedený'),
                'street'  => (string)($d['partner_street'] ?? ''),
                'city'    => (string)($d['partner_city'] ?? ''),
                'zip'     => (string)($d['partner_zip'] ?? ''),
                'country' => (string)($d['partner_country'] ?? 'SK'),
                'ico'     => (string)($d['partner_ico'] ?? ''),
                'dic'     => (string)($d['partner_dic'] ?? ''),
                'icdph'   => (string)($d['partner_ic_dph'] ?? ''),
            ]);
            $x->endElement();

            /* riadky */
            $x->startElement('InvoiceLines');
            $vat  = [];
            $base = 0.0;
            $tax  = 0.0;
            foreach ($items as $i => $it) {
                $net  = (float)$it['line_total'];
                $rate = (float)$it['vat_rate'];
                $vt   = round($net * $rate / 100, 2);
                $base += $net;
                $tax  += $vt;
                $vat[(string)$rate] = ($vat[(string)$rate] ?? 0) + $net;

                $x->startElement('InvoiceLine');
                $x->writeElement('ID', (string)($i + 1));
                $x->writeElement('InvoicedQuantity', number_format((float)$it['quantity'], 3, '.', ''));
                $x->writeAttribute('unitCode', (string)($it['unit_code'] ?? 'ks'));
                $x->writeElement('LineExtensionAmount', number_format($net, 2, '.', ''));
                $x->writeElement('LineExtensionAmountTaxInclusive', number_format($net + $vt, 2, '.', ''));
                $x->writeElement('LineExtensionTaxAmount', number_format($vt, 2, '.', ''));
                $x->startElement('ClassifiedTaxCategory');
                $x->writeElement('Percent', number_format($rate, 2, '.', ''));
                $x->writeElement('VATCalculationMethod', '0');
                $x->endElement();
                $x->startElement('Item');
                $x->writeElement('Description', (string)$it['product_name']);
                $x->writeElement('SellersItemIdentification', (string)$it['product_code']);
                if ((string)$it['ean'] !== '') {
                    $x->writeElement('BarCode', (string)$it['ean']);
                }
                $x->endElement();
                $x->endElement();
            }
            $x->endElement();

            /* rekapitulácia DPH */
            $x->startElement('TaxTotal');
            foreach ($vat as $rate => $amount) {
                $vt = round($amount * (float)$rate / 100, 2);
                $x->startElement('TaxSubTotal');
                $x->writeElement('TaxableAmount', number_format($amount, 2, '.', ''));
                $x->writeElement('TaxAmount', number_format($vt, 2, '.', ''));
                $x->writeElement('TaxInclusiveAmount', number_format($amount + $vt, 2, '.', ''));
                $x->startElement('TaxCategory');
                $x->writeElement('Percent', number_format((float)$rate, 2, '.', ''));
                $x->endElement();
                $x->endElement();
            }
            $x->writeElement('TaxAmount', number_format($tax, 2, '.', ''));
            $x->endElement();

            $x->startElement('LegalMonetaryTotal');
            $x->writeElement('TaxExclusiveAmount', number_format($base, 2, '.', ''));
            $x->writeElement('TaxInclusiveAmount', number_format($base + $tax, 2, '.', ''));
            $x->writeElement('PayableAmount', number_format($base + $tax, 2, '.', ''));
            $x->endElement();

            if ((string)$d['note'] !== '') {
                $x->writeElement('Note', (string)$d['note']);
            }
            $x->endElement();
        }

        $x->endElement();
        $x->endDocument();
        return $x->outputMemory();
    }

    /** Jedna strana obchodu v ISDOC. */
    private static function isdocParty(XMLWriter $x, array $p): void
    {
        $x->startElement('Party');
        $x->startElement('PartyIdentification');
        $x->writeElement('ID', $p['ico'] !== '' ? $p['ico'] : '0');
        $x->endElement();
        $x->startElement('PartyName');
        $x->writeElement('Name', $p['name']);
        $x->endElement();
        $x->startElement('PostalAddress');
        $x->writeElement('StreetName', $p['street']);
        $x->writeElement('CityName', $p['city']);
        $x->writeElement('PostalZone', $p['zip']);
        $x->startElement('Country');
        $x->writeElement('IdentificationCode', $p['country'] !== '' ? $p['country'] : 'SK');
        $x->endElement();
        $x->endElement();
        if ($p['dic'] !== '') {
            $x->startElement('PartyTaxScheme');
            $x->writeElement('CompanyID', $p['dic']);
            $x->writeElement('TaxScheme', 'TIN');
            $x->endElement();
        }
        if ($p['icdph'] !== '') {
            $x->startElement('PartyTaxScheme');
            $x->writeElement('CompanyID', $p['icdph']);
            $x->writeElement('TaxScheme', 'VAT');
            $x->endElement();
        }
        $x->endElement();
    }

    /** Typ dokladu podľa ISDOC. */
    private static function isdocType(string $t): string
    {
        /* 1 = faktúra, 2 = dobropis. Skladové doklady posielame ako
           faktúru – účtovný program z nich urobí, čo potrebuje. */
        return in_array($t, ['IM', 'VY'], true) ? '1' : '1';
    }

    /* ==================================================================
     * VLASTNÉ XML
     * ================================================================== */

    /** Úplné dáta dokladov – pre účtovníka, ktorý si napíše prevod sám. */
    public static function xml(array $docs): string
    {
        $co = Auth::company();
        $x  = new XMLWriter();
        $x->openMemory();
        $x->setIndent(true);
        $x->setIndentString('  ');
        $x->startDocument('1.0', 'UTF-8');
        $x->startElement('wms-export');
        $x->writeAttribute('generated', date('c'));
        $x->writeAttribute('company', (string)($co['name'] ?? ''));
        $x->writeAttribute('ico', (string)($co['ico'] ?? ''));

        foreach ($docs as $d) {
            $x->startElement('doklad');
            $x->writeAttribute('typ', (string)$d['doc_type']);
            $x->writeAttribute('cislo', (string)$d['number']);
            $x->writeElement('datum', (string)$d['doc_date']);
            $x->writeElement('sklad', (string)($d['wh_code'] ?? ''));
            $x->writeElement('mena', (string)($d['currency_code'] ?? Money::homeCode()));
            $x->writeElement('kurz', number_format((float)($d['exchange_rate'] ?: 1), 6, '.', ''));
            $x->writeElement('referencia', (string)$d['reference']);
            $x->writeElement('poznamka', (string)$d['note']);

            if ($d['partner_name']) {
                $x->startElement('partner');
                $x->writeElement('nazov', (string)$d['partner_name']);
                $x->writeElement('ico', (string)($d['partner_ico'] ?? ''));
                $x->writeElement('dic', (string)($d['partner_dic'] ?? ''));
                $x->writeElement('icdph', (string)($d['partner_ic_dph'] ?? ''));
                $x->endElement();
            }

            $x->startElement('polozky');
            foreach (self::items((int)$d['id']) as $it) {
                $x->startElement('polozka');
                $x->writeElement('kod', (string)$it['product_code']);
                $x->writeElement('nazov', (string)$it['product_name']);
                $x->writeElement('ean', (string)$it['ean']);
                $x->writeElement('mj', (string)($it['unit_code'] ?? ''));
                $x->writeElement('mnozstvo', number_format((float)$it['quantity'], 3, '.', ''));
                $x->writeElement('cena', number_format((float)$it['unit_price'], 4, '.', ''));
                $x->writeElement('zlava', number_format((float)($it['discount_pct'] ?? 0), 3, '.', ''));
                $x->writeElement('dph', number_format((float)$it['vat_rate'], 2, '.', ''));
                $x->writeElement('spolu', number_format((float)$it['line_total'], 2, '.', ''));
                $x->writeElement('sarza', (string)$it['batch_no']);
                $x->endElement();
            }
            $x->endElement();
            $x->endElement();
        }

        $x->endElement();
        $x->endDocument();
        return $x->outputMemory();
    }

    /* ==================================================================
     * CSV
     * ================================================================== */

    /** Riadkový výpis: jeden riadok dokladu = jeden riadok súboru. */
    public static function csv(array $docs): string
    {
        $out = "\xEF\xBB\xBF";   // BOM, aby Excel otvoril diakritiku správne
        $cols = ['Typ', 'Číslo dokladu', 'Dátum', 'Sklad', 'Partner', 'IČO', 'IČ DPH',
                 'Mena', 'Kurz', 'Kód', 'Názov', 'EAN', 'MJ', 'Množstvo',
                 'Cena/MJ', 'Zľava %', 'DPH %', 'Bez DPH', 'DPH', 'S DPH', 'Šarža'];
        $out .= implode(';', $cols) . "\r\n";

        $num = static fn(float $v, int $d = 2): string => number_format($v, $d, ',', '');
        $esc = static fn(string $v): string => '"' . str_replace('"', '""', $v) . '"';

        foreach ($docs as $d) {
            foreach (self::items((int)$d['id']) as $it) {
                $net = (float)$it['line_total'];
                $vat = round($net * (float)$it['vat_rate'] / 100, 2);
                $row = [
                    (string)$d['doc_type'],
                    $esc((string)$d['number']),
                    (string)$d['doc_date'],
                    $esc((string)($d['wh_code'] ?? '')),
                    $esc((string)($d['partner_name'] ?? '')),
                    $esc((string)($d['partner_ico'] ?? '')),
                    $esc((string)($d['partner_ic_dph'] ?? '')),
                    (string)($d['currency_code'] ?? Money::homeCode()),
                    $num((float)($d['exchange_rate'] ?: 1), 6),
                    $esc((string)$it['product_code']),
                    $esc((string)$it['product_name']),
                    $esc((string)$it['ean']),
                    $esc((string)($it['unit_code'] ?? '')),
                    $num((float)$it['quantity'], 3),
                    $num((float)$it['unit_price'], 4),
                    $num((float)($it['discount_pct'] ?? 0), 2),
                    $num((float)$it['vat_rate'], 2),
                    $num($net),
                    $num($vat),
                    $num($net + $vat),
                    $esc((string)$it['batch_no']),
                ];
                $out .= implode(';', $row) . "\r\n";
            }
        }
        return $out;
    }
}
