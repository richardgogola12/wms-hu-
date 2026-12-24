<?php
/**
 * UPOZORNENIE NA PODLIMITNÉ ZÁSOBY
 *
 * Spúšťa sa z príkazového riadka, typicky cez cron:
 *     0 6 * * 1  php /cesta/k/wms/tools/notify_lowstock.php
 *
 * Prejde všetky aktívne spoločnosti a pre každú, ktorá má tovar pod
 * minimálnou zásobou, pošle prehľad na adresu z config.php ('mail').
 * Bez nastavenej pošty len vypíše prehľad na obrazovku – vhodné na test.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Tento skript spúšťajte z príkazového riadka.');
}

require __DIR__ . '/../src/bootstrap.php';

$mailCfg = cfg('mail', []);
$enabled = !empty($mailCfg['enabled']);
$dryRun  = in_array('--test', $argv, true) || !$enabled;

$companies = DB::all('SELECT id, code, name, email FROM companies WHERE is_active = 1 ORDER BY code');
$sent = 0;

foreach ($companies as $co) {
    $rows = DB::all(
        'SELECT p.code, p.name, p.min_stock, p.max_stock, p.purchase_price, u.code AS unit_code,
                COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id),0) AS on_hand
         FROM products p JOIN units u ON u.id = p.unit_id
         WHERE p.company_id = :c AND p.is_active = 1 AND p.min_stock > 0
           AND COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id),0) < p.min_stock
         ORDER BY (COALESCE((SELECT SUM(si.quantity) FROM stock_items si WHERE si.product_id = p.id),0) / p.min_stock)
         LIMIT 200',
        ['c' => (int)$co['id']]
    );
    if (!$rows) {
        echo "[{$co['code']}] v poriadku – žiadne podlimitné zásoby\n";
        continue;
    }

    $cost = 0.0;
    $lines = [];
    foreach ($rows as $r) {
        $order = (float)$r['max_stock'] > 0
            ? (float)$r['max_stock'] - (float)$r['on_hand']
            : (float)$r['min_stock'] - (float)$r['on_hand'];
        $cost += $order * (float)$r['purchase_price'];
        $lines[] = sprintf('%-14s %-40s na sklade %10s   min %10s   objednať %10s %s',
            $r['code'], mb_strimwidth((string)$r['name'], 0, 40, '…'),
            fmt_qty($r['on_hand']), fmt_qty($r['min_stock']), fmt_qty($order), $r['unit_code']);
    }

    $subject = '[' . $co['code'] . '] Podlimitné zásoby: ' . count($rows) . ' položiek';
    $body = "Prehľad podlimitných zásob – " . $co['name'] . "\n"
          . "Vygenerované " . date('d.m.Y H:i') . "\n"
          . str_repeat('=', 108) . "\n"
          . implode("\n", $lines) . "\n"
          . str_repeat('=', 108) . "\n"
          . 'Odhadovaný náklad na doplnenie: ' . fmt_money($cost) . " EUR\n\n"
          . "Podrobnosti nájdete v systéme: Prehľady → Podlimitné zásoby.\n";

    if ($dryRun) {
        echo "\n" . $subject . "\n" . $body . "\n";
        continue;
    }

    $to   = (string)($mailCfg['to'] ?? '') ?: (string)($co['email'] ?? '');
    $from = (string)($mailCfg['from'] ?? 'wms@localhost');
    if ($to === '') {
        echo "[{$co['code']}] preskočené – nie je kam poslať (doplňte e-mail spoločnosti)\n";
        continue;
    }
    $cnt = $rows ? count($rows) : 0;
    if (Mailer::send($to, $subject, $body)) {
        echo "[{$co['code']}] odoslané na {$to} ({$cnt} položiek)\n";
        Audit::log('REPORT', 0, 'NOTIFY', 'Upozornenie na podlimitné zásoby odoslané na ' . $to, (int)$co['id']);
        $sent++;
    } else {
        echo "[{$co['code']}] CHYBA pri odosielaní na {$to}\n";
    }
}

echo "\nHotovo. Odoslaných správ: {$sent}"
   . ($dryRun ? " (testovací režim – pošta je vypnutá v config.php)" : '') . "\n";
