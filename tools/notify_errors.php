<?php
/**
 * UPOZORNENIE NA NOVÉ CHYBY APLIKÁCIE
 *
 *     php tools/notify_errors.php          # pošle, čo je nové
 *     php tools/notify_errors.php --test   # len vypíše, neposiela
 *
 * Do cronu každú polhodinu:
 *     *\/30 * * * *  php /cesta/wms/tools/notify_errors.php >> /var/log/wms-errors.log 2>&1
 *
 * Posiela sa len to, čo ešte nebolo ohlásené (`notified_at IS NULL`),
 * takže tá istá chyba neotravuje každú polhodinu. Keď sa chyba stane
 * znova po tom, ako ju niekto označil za vyriešenú, záznam sa otvorí
 * a ohlási druhý raz – presne o tom treba vedieť.
 *
 * Adresa sa berie z config.php ('mail' → 'admin_to', inak 'from').
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    die('Spúšťajte z príkazového riadka.');
}
require __DIR__ . '/../src/bootstrap.php';

$dryRun = in_array('--test', $argv, true);
$mail   = cfg('mail', []);
$to     = (string)($mail['admin_to'] ?? ($mail['from'] ?? ''));

$rows = DB::all(
    "SELECT e.*, u.full_name AS user_name, c.name AS company_name
       FROM app_errors e
       LEFT JOIN users u ON u.id = e.last_user_id
       LEFT JOIN companies c ON c.id = e.company_id
      WHERE e.is_resolved = 0 AND e.notified_at IS NULL
      ORDER BY e.last_seen DESC
      LIMIT 50"
);

if (!$rows) {
    echo "Žiadne nové chyby.\n";
    exit(0);
}

$lines = [];
foreach ($rows as $r) {
    $lines[] = sprintf(
        "%s  %s\n    %s:%d · obrazovka %s · %dx · naposledy %s%s%s",
        str_pad(AppErrors::kindName((string)$r['kind']), 12),
        (string)$r['message'],
        basename((string)$r['file_path']),
        (int)$r['line_no'],
        (string)$r['last_page'] !== '' ? (string)$r['last_page'] : '—',
        (int)$r['hit_count'],
        date('d.m.Y H:i', strtotime((string)$r['last_seen'])),
        $r['user_name'] ? "\n    používateľ: " . (string)$r['user_name'] : '',
        $r['company_name'] ? "\n    spoločnosť: " . (string)$r['company_name'] : ''
    );
}

$subject = 'WMS: ' . count($rows) . ' '
         . (count($rows) === 1 ? 'nová chyba' : (count($rows) < 5 ? 'nové chyby' : 'nových chýb'));
$body = "V systéme pribudli chyby, o ktorých ešte nikto nebol upozornený.\n\n"
      . implode("\n\n", $lines)
      . "\n\nCelý zoznam aj s výpisom zásobníka je v Správa systému → Chyby aplikácie.\n"
      . "Keď je chyba opravená, označte ju tam ako vyriešenú – keby sa stala\n"
      . "znova, sama sa vráti medzi otvorené a prídе nové upozornenie.\n";

echo $subject . "\n\n" . $body . "\n";

if ($dryRun) {
    echo "(--test: neposielam, záznamy zostávajú neohlásené)\n";
    exit(0);
}
if (!Mailer::isConfigured() || $to === '') {
    echo "Pošta nie je nastavená (mail.enabled / mail.admin_to) – neposielam.\n";
    echo "Záznamy zostávajú neohlásené, upozornenie príde, keď bude pošta nastavená.\n";
    exit(0);
}

if (!Mailer::send($to, $subject, $body)) {
    fwrite(STDERR, 'Odoslanie zlyhalo: ' . Mailer::$lastError . "\n");
    exit(1);
}

$ids = array_map(static fn($r) => (int)$r['id'], $rows);
DB::q('UPDATE app_errors SET notified_at = NOW() WHERE id IN ('
      . implode(',', array_fill(0, count($ids), '?')) . ')', $ids);

echo 'Odoslané na ' . $to . ', ohlásených záznamov: ' . count($ids) . "\n";
exit(0);
