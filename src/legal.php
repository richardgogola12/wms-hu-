<?php
declare(strict_types=1);

/**
 * Právne údaje: kto systém prevádzkuje a lišta o cookies.
 *
 * Prevádzkovateľ sa berie z config.php (sekcia 'legal'). Keď tam nie je,
 * použije sa prvá aktívna spoločnosť v systéme – tá, ktorá ho založila.
 */
final class Legal
{
    /** Meno cookie, ktorým si prehliadač pamätá, že lištu už videl. */
    public const COOKIE = 'wms_cookies';
    /** názov zo starších verzií – súhlas, ktorý už človek dal, platí ďalej */
    public const COOKIE_OLD = 'rga_cookies';

    /** @return array{name:string,address:string,ico:string,email:string,phone:string,web:string,missing:bool} */
    public static function operator(): array
    {
        $c = (array)cfg('legal', []);
        $o = [
            'name'    => trim((string)($c['operator'] ?? '')),
            'address' => trim((string)($c['address'] ?? '')),
            'ico'     => trim((string)($c['ico'] ?? '')),
            'email'   => trim((string)($c['email'] ?? '')),
            'phone'   => trim((string)($c['phone'] ?? '')),
            'web'     => trim((string)($c['web'] ?? '')),
        ];
        if ($o['name'] === '') {
            try {
                $co = DB::one('SELECT name, ico, street, zip, city, country, email, phone
                               FROM companies WHERE is_active = 1 ORDER BY id LIMIT 1');
                if ($co) {
                    $o['name']    = (string)$co['name'];
                    $o['ico']     = $o['ico'] ?: (string)$co['ico'];
                    $o['address'] = $o['address'] ?: trim(implode(', ', array_filter([
                        (string)$co['street'], trim($co['zip'] . ' ' . $co['city']), (string)$co['country']])), ', ');
                    $o['email']   = $o['email'] ?: (string)$co['email'];
                    $o['phone']   = $o['phone'] ?: (string)$co['phone'];
                }
            } catch (Throwable $e) {
                /* právna stránka sa musí zobraziť aj bez databázy */
            }
        }
        $o['missing'] = $o['name'] === '' || $o['address'] === '' || $o['email'] === '';
        return $o;
    }

    /** Videl už prehliadač lištu o cookies? */
    public static function bannerSeen(): bool
    {
        return ($_COOKIE[self::COOKIE] ?? ($_COOKIE[self::COOKIE_OLD] ?? '')) === '1';
    }

    /**
     * Lišta o cookies. Systém používa len nevyhnutné cookies (prihlásenie,
     * ochrana formulárov), preto lišta informuje a potvrdzuje sa jedným
     * tlačidlom – nie je čo odmietnuť. Keby sa raz pridalo meranie
     * návštevnosti, musí pribudnúť tlačidlo „Odmietnuť" a meranie sa smie
     * spustiť až po súhlase.
     *
     * $base = cesta k legal.php (z terminálu je o priečinok vyššie).
     */
    public static function banner(string $base = ''): string
    {
        if (self::bannerSeen()) {
            return '';
        }
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? '; Secure' : '';
        return '<div class="hx-cookie" id="hxCookie" role="region" aria-label="Informácia o cookies">'
            . '<p><b>Cookies.</b> Používame len nevyhnutné súbory cookie – na prihlásenie a ochranu formulárov. '
            . 'Žiadne reklamné ani analytické. '
            . '<a href="' . h($base) . 'legal.php?d=cookies">Viac o cookies</a></p>'
            . '<button type="button" id="hxCookieOk">Rozumiem</button>'
            . '</div>'
            . '<script>(function(){var b=document.getElementById("hxCookieOk");if(!b)return;'
            . 'b.addEventListener("click",function(){document.cookie="' . self::COOKIE
            . '=1; Max-Age=31536000; Path=/; SameSite=Lax' . $secure . '";'
            . 'var e=document.getElementById("hxCookie");if(e)e.remove();});})();</script>';
    }
}
