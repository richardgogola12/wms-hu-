<?php
declare(strict_types=1);
/**
 * PDF – potvrdenie o predaji licencie WMS s licenčným kódom.
 */
require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/pdf.php';
require __DIR__ . '/lib/certificate.php';
portal_session();
if (empty($_SESSION['admin_id'])) {
    header('Location: index.php');
    exit;
}

$l = qone('SELECT l.*, c.* , l.id AS lic_id, l.note AS lic_note FROM licenses l JOIN customers c ON c.id = l.customer_id WHERE l.id = :i',
          ['i' => (int)($_GET['id'] ?? 0)]);
if (!$l) {
    http_response_code(404);
    exit('Licencia neexistuje.');
}

$out = license_pdf($l, static fn(string $k, string $d = ''): string => setting($k, $d), MODULES);
header('Content-Type: application/pdf');
header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="licencia-' . $l['number'] . '.pdf"');
header('Content-Length: ' . strlen($out));
echo $out;
