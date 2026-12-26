<?php
declare(strict_types=1);

/**
 * Kto inštaláciu začal, ten ju dokončí: prehliadač dostane náhodný kľúč
 * (cookie), na serveri ostane len jeho odtlačok (storage/install.owner).
 */
const INSTALL_OWNER = __DIR__ . '/../storage/install.owner';

function installer_grant(): void
{
    $k = bin2hex(random_bytes(24));
    if (@file_put_contents(INSTALL_OWNER, hash('sha256', $k)) === false) {
        throw new RuntimeException('Do priečinka storage/ sa nedá zapisovať.');
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (PHP_SAPI !== 'cli') {
        setcookie('wms_portal_inst', $k, ['expires' => time() + 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
    }
    $_COOKIE['wms_portal_inst'] = $k;
}

function installer_owner(): bool
{
    $c = $_COOKIE['wms_portal_inst'] ?? '';
    return is_string($c) && $c !== '' && is_file(INSTALL_OWNER)
        && hash_equals(trim((string)file_get_contents(INSTALL_OWNER)), hash('sha256', $c));
}
