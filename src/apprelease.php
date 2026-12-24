<?php
declare(strict_types=1);

/**
 * APLIKÁCIA PRE ANDROID – posledná vydaná verzia
 *
 * Inštalačný súbor (.apk) zostaví GitHub (priečinok android/ v repozitári,
 * postup .github/workflows/android.yml) a priloží ho k vydaniu
 * s označením „android-v<číslo>". Tu sa zisťuje, ktoré je najnovšie –
 * pre stránku Skenery a pre aplikáciu, ktorá sa podľa toho sama aktualizuje.
 * Výsledok sa na 15 minút zapamätá, aby sa GitHub nepýtal pri každom
 * spustení skenera.
 */
final class AppRelease
{
    private const CACHE_SECONDS = 900;

    /** @return array{code:int,version:string,url:string,notes:string,date:string}|null */
    public static function latest(bool $fresh = false): ?array
    {
        $file = Updater::root() . '/storage/update/apk.json';
        if (!$fresh && is_file($file) && time() - (int)filemtime($file) < self::CACHE_SECONDS) {
            $c = json_decode((string)file_get_contents($file), true);
            return is_array($c) && !empty($c['url']) ? $c : null;
        }
        $res = null;
        try {
            $r = Updater::http('https://api.github.com/repos/' . Updater::repo() . '/releases?per_page=15',
                               'application/vnd.github+json');
            $list = $r['ok'] ? json_decode($r['body'], true) : null;
            foreach ((array)$list as $rel) {
                if (!empty($rel['draft']) || !preg_match('/^android-v(\d+)$/', (string)($rel['tag_name'] ?? ''), $m)) {
                    continue;
                }
                foreach ((array)($rel['assets'] ?? []) as $a) {
                    if (str_ends_with((string)($a['name'] ?? ''), '.apk')) {
                        $ver = preg_match('/(\d+\.\d+(?:\.\d+)?)/', (string)($rel['name'] ?? ''), $vm) ? $vm[1] : $m[1];
                        $cand = ['code' => (int)$m[1], 'version' => $ver, 'url' => (string)$a['browser_download_url'],
                                 'notes' => mb_substr((string)($rel['body'] ?? ''), 0, 500),
                                 'date' => (string)($rel['published_at'] ?? '')];
                        if (!$res || $cand['code'] > $res['code']) {
                            $res = $cand;
                        }
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $res = null;
        }
        Updater::storage();   /* vytvorí priečinok a ochranu */
        @file_put_contents($file, json_encode($res ?? ['url' => ''], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return $res;
    }
}
