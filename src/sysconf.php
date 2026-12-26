<?php
declare(strict_types=1);

/**
 * Nastavenia celej inštalácie (nie používateľa ani spoločnosti).
 *
 * Názov systému, logo, licencia, identita inštalácie. Sú v databáze, nie
 * v config.php: prejdú zálohou, aktualizácia ich neprepíše a správca ich
 * mení v aplikácii. Kým databáza tabuľku nemá (súbory sú nahraté, ale
 * aktualizácia databázy ešte nebežala), vracia sa predvolená hodnota –
 * systém sa kvôli tomu nesmie zastaviť.
 */
final class SysConf
{
    /** @var array<string,string>|null */
    private static ?array $cache = null;

    private static function load(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        self::$cache = [];
        try {
            foreach (DB::all('SELECT skey, svalue FROM system_settings') as $r) {
                if (isset($r['skey'], $r['svalue'])) {
                    self::$cache[(string)$r['skey']] = (string)$r['svalue'];
                }
            }
        } catch (Throwable) {
            /* tabuľka ešte nie je – predvolené hodnoty */
        }
        return self::$cache;
    }

    public static function get(string $key, string $default = ''): string
    {
        $a = self::load();
        return array_key_exists($key, $a) ? $a[$key] : $default;
    }

    public static function set(string $key, ?string $value): void
    {
        if ($value === null) {
            DB::q('DELETE FROM system_settings WHERE skey = :k', ['k' => $key]);
        } else {
            DB::q('INSERT INTO system_settings (skey, svalue) VALUES (:k, :v)
                   ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', ['k' => $key, 'v' => $value]);
        }
        self::$cache = null;
    }

    /** Identita inštalácie – vznikne pri prvom použití a už sa nemení. */
    public static function installId(): string
    {
        $id = self::get('install.id');
        if ($id !== '' && self::get('install.date') === '') {
            try {
                self::set('install.date', date('Y-m-d'));
            } catch (Throwable) {
            }
        }
        if ($id === '') {
            $id = bin2hex(random_bytes(16));
            try {
                self::set('install.id', $id);
                self::set('install.date', date('Y-m-d'));
            } catch (Throwable) {
                /* bez tabuľky sa identita neuloží – vráti sa dočasná */
            }
        }
        return $id;
    }
}

/* ------------------------------------------------------------------
 * Značka systému – názov a logo nastavuje správca (alebo inštalácia)
 * ------------------------------------------------------------------ */

/** Názov systému, ako ho nastavil správca; predvolene „WMS". */
function app_name(): string
{
    $n = trim(SysConf::get('brand.name'));
    return $n !== '' ? $n : 'WMS';
}

/** Má inštalácia vlastné logo? */
function brand_has_logo(): bool
{
    return SysConf::get('brand.logo') !== '';
}

/** Adresa loga (vlastné alebo predvolená ikona). $base = cesta k public/. */
function app_logo_url(string $base = ''): string
{
    if (brand_has_logo()) {
        return $base . 'brand.php?v=' . substr(md5(SysConf::get('brand.logo')), 0, 10);
    }
    return $base . 'assets/img/icon.svg';
}

/** Logo ako <img> – do hlavičky, prihlásenia a pod. */
function app_logo_img(int $size = 26, string $base = '', string $class = ''): string
{
    return '<img src="' . h(app_logo_url($base)) . '" alt="" width="' . $size . '" height="' . $size . '"'
         . ($class !== '' ? ' class="' . h($class) . '"' : '') . ' style="object-fit:contain">';
}

/**
 * Uloží logo zo súboru (nahratie v správe alebo inštalácia).
 * Vráti text chyby alebo prázdny reťazec.
 */
function brand_logo_store(string $tmpPath, int $size): string
{
    if ($size > 300 * 1024) {
        return 'Logo môže mať najviac 300 kB.';
    }
    if ($tmpPath === '' || str_contains($tmpPath, "\0") || !is_file($tmpPath)) {
        return 'Súbor loga sa nepodarilo prevziať – skúste ho nahrať znova.';
    }
    $data = (string)file_get_contents($tmpPath);
    $head = substr($data, 0, 512);
    if (str_starts_with($data, "\x89PNG")) {
        $mime = 'image/png';
    } elseif (str_starts_with($data, "\xFF\xD8")) {
        $mime = 'image/jpeg';
    } elseif (str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') {
        $mime = 'image/webp';
    } elseif (stripos($head, '<svg') !== false || stripos($head, '<?xml') !== false) {
        /* SVG bez skriptov a odkazov von – inak by sa dalo podstrčiť niečo spustiteľné */
        if (preg_match('/<script|on[a-z]+\s*=|javascript:|<foreignObject|xlink:href\s*=\s*["\']https?:/i', $data)) {
            return 'SVG logo obsahuje skript alebo odkaz von – uložte ho ako obyčajný obrázok (PNG).';
        }
        $mime = 'image/svg+xml';
    } else {
        return 'Logo musí byť obrázok PNG, JPG, WEBP alebo SVG.';
    }
    SysConf::set('brand.logo', $mime . ';' . base64_encode($data));
    return '';
}
