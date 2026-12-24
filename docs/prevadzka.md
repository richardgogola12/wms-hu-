# Prevádzkový postup

Čo robiť pri nasadení, pri zálohovaní a keď sa niečo pokazí. Nie je to
príručka pre skladníka – tá je v `prirucka.html`. Toto je pre toho, kto
systém spravuje.

---

## 1. Nasadenie novej verzie

Systém nemá Composer ani build – nasadenie je rozbalenie archívu.

```
1. záloha databázy        php tools/backup.php
2. rozbalenie archívu     (prepíše src/, pages/, public/, views/, tools/, install/)
3. config.php             NEPREPISOVAŤ – je v ňom heslo k databáze
4. migrácie               mysql -u root -p wms < install/migrate_0NN_*.sql
5. kontrola               otvoriť úvodnú obrazovku
```

**Poradie 1 a 2 sa nedá vymeniť.** Záloha pred rozbalením je jediná
cesta späť, keď sa migrácia nepodarí.

**`config.php` sa z archívu nepreberá.** Keď sa prepíše, systém sa
prestane pripájať k databáze. Pri rozbaľovaní ho vylúčte alebo si ho
najprv odložte.

### Ktoré migrácie treba spustiť

Systém to povie sám. Keď je kód novší než databáza, namiesto bielej
stránky sa zobrazí obrazovka so zoznamom chýbajúcich migrácií. Rovnaký
zoznam dá:

```
php tools/fix_schema.php            # porovná databázu so schémou
```

Migrácie sú napísané tak, že sa dajú spustiť opakovane – druhé
spustenie nič nepokazí. Keď si nie ste istí, či už prebehla, spustite ju.

### Keď migrácia spadne

Chybu si prečítajte celú. Najčastejšie:

| Hláška | Čo to znamená | Čo urobiť |
|---|---|---|
| `Duplicate column name 'x'` | stĺpec už existuje | migrácia už prebehla, pokračujte ďalšou |
| `Duplicate key name` | index už existuje | to isté |
| `Cannot add foreign key constraint` | chýba nadriadená tabuľka alebo nesedí typ | spustite migrácie v poradí od najnižšieho čísla |
| `Data truncated for column 'status'` | chýba hodnota v `ENUM` | chýba migrácia, ktorá ju pridáva (013, 016) |

**Pozor na jednu vec:** keď `ALTER TABLE` pridáva viac stĺpcov naraz a
jeden z nich už existuje, MySQL odmietne celý príkaz – ostatné stĺpce sa
NEPRIDAJÚ. Preto po neúspešnej migrácii vždy spustite
`php tools/fix_schema.php` a skontrolujte, čo naozaj chýba.

---

## 2. Zálohovanie

```
php tools/backup.php                # jedna záloha
php tools/backup.php --check        # je vôbec nejaká a nie je stará?
```

Do cronu, každú noc:

```
30 2 * * *  php /cesta/wms/tools/backup.php >> /var/log/wms-backup.log 2>&1
```

Záloha, ktorú nikto nikdy neobnovil, nie je záloha. Preto:

```
php tools/restore.php --verify     # je archív celý a čitateľný? (nič nemení)
php tools/restore.php --test       # obnoví do dočasnej databázy a porovná
```

`--test` je jediná skutočná odpoveď na otázku „funguje naša záloha".
Do cronu raz za týždeň:

```
15 4 * * 0  php /cesta/wms/tools/restore.php --test >> /var/log/wms-restore.log 2>&1
```

### Obnova pri havárii

```
php tools/restore.php --list                  # čo je k dispozícii
php tools/restore.php --into wms_kopia        # najprv do kópie, nie naostro
```

Do kópie preto, že potom sa dá porovnať, čo v nej je, kým ostrá databáza
zostáva nedotknutá. Až keď je jasné, že obnovená kópia je v poriadku:

```
php tools/restore.php --force                 # prepíše ostrú databázu
```

Po obnove skontrolujte, či schéma súhlasí s kódom (`tools/fix_schema.php`)
a prípadne dospustite migrácie – záloha mohla byť spravená pred nimi.

---

## 3. Čo sledovať

| Kde | Čo | Ako často |
|---|---|---|
| Správa systému → Chyby aplikácie | otvorené chyby | denne (na úvodnej obrazovke je upozornenie) |
| Správa systému → Kontrola integrity | stav skladu vs. pohyby | po migrácii a raz za mesiac |
| `tools/backup.php --check` | existuje aktuálna záloha | z cronu denne |
| `tools/restore.php --test` | záloha sa dá obnoviť | z cronu týždenne |
| Správa systému → Auditný denník | kto čo zmenil | pri podozrení |

Upozornenia e-mailom:

```
*/30 * * * *  php /cesta/wms/tools/notify_errors.php      # nové chyby
0 6 * * 1     php /cesta/wms/tools/notify_lowstock.php    # podlimitné zásoby
```

Adresa, kam chodia chyby, je v `config.php` → `mail` → `admin_to`.

---

## 4. Keď sa niečo pokazí

### Biela stránka

Pozrite do logu PHP na serveri a do Správa systému → Chyby aplikácie.
Keď je nedostupná aj tá, chyba je v pripojení k databáze – skontrolujte
`config.php` a či beží MySQL.

V `config.php` je `app.debug`. Na ostrej prevádzke má byť `false`, inak
sa pri chybe návštevníkovi zobrazí výpis zásobníka. Pri hľadaní príčiny
sa dá na chvíľu zapnúť.

### „Databázu treba aktualizovať"

Chýba migrácia. Zoznam je priamo na tej obrazovke.

### Doklad sa nedá zrealizovať

Hláška hovorí dôvod. Časté:

- **Nedostatok zásoby** – na lokácii nie je tovar; skontrolujte, či je
  na inej lokácii.
- **Blokovaná zásoba** – tovar je v karanténe (Sklad → Blokovaná zásoba).
- **Zásoba je rezervovaná** – drží ju potvrdená odberateľská objednávka
  alebo iný potvrdený doklad.
- **Sériové čísla** – počet zadaných čísel nesúhlasí s množstvom.
- **Kapacita lokácií** – lokácia má limit; uložte tovar inam alebo limit
  upravte v číselníku lokácií.
- **Uzavreté obdobie** – dátum dokladu patrí do uzavretého obdobia.

### Terminál nereaguje / „doklad spracúva iný používateľ"

Doklad má zámok. Zámok sa uvoľní sám po nečinnosti; skôr sa dá uvoľniť
v kancelárii na doklade.

### Stav skladu nesúhlasí s pohybmi

Správa systému → Kontrola integrity to ukáže aj vyčísli. Nikdy to
neopravujte priamo v databáze – stav aj pohyby sa prepočítavajú
z dokladov.

---

## 5. Údržba, ktorá sa platí v čase

### Archivácia pohybov

Tabuľka pohybov rastie navždy. Sklad so sto pohybmi denne má po piatich
rokoch okolo 180 tisíc riadkov.

```
php tools/archive.php --report              # čo by sa archivovalo
php tools/archive.php --run --years 5       # vykoná archiváciu
```

Pohyby sa **nemažú** – kopírujú sa do `stock_movements_archive`. Stav
skladu sa nemení, doklady sa nemažú. Nič sa nedeje samo; archiváciu
treba spustiť ručne.

### Upratanie vyriešených chýb

Na obrazovke Chyby aplikácie je tlačidlo *Upratať staré* (vyriešené
staršie ako 90 dní).

---

## 6. Čo si nechať po ruke

- **Záloha z dnešnej noci** a istota, že sa dá obnoviť.
- **Heslo k databáze** – je len v `config.php`. Keď sa stratí
  `config.php`, systém sa nerozbehne, aj keď je databáza v poriadku.
- **Číslo poslednej spustenej migrácie** – podľa toho sa pozná, čo
  dospustiť po obnove zálohy.

---

## 7. Kontrola pred odovzdaním zmeny

Keď sa v kóde niečo mení, tieto štyri veci musia byť zelené:

```
python3 tools/check_schema.py      # SQL v kóde vs. schéma, hodnoty v ENUM
python3 tools/check_app.py         # konzistencia aplikácie
php tools/smoke_app.php            # vykreslenie kancelárskych obrazoviek
php tools/smoke_scan.php           # vykreslenie obrazoviek terminálu
php tools/selftest.php             # funkčné testy proti databáze
php tools/concurrency_test.php     # zámky pri súbežnom prístupe
```

Dymové testy bežia v prísnom režime: náhradná databáza vracia len tie
stĺpce, ktoré si dotaz vyžiadal, takže sa prejaví aj stránka, ktorá číta
stĺpec mimo svojho `SELECT`. `--lax` to vypne.

Prvé štyri nepotrebujú databázu a trvajú sekundy. `selftest.php`
a `concurrency_test.php` pracujú proti skutočnej databáze: založia si
skúšobnú spoločnosť, všetko v nej odskúšajú a nakoniec ju zmažú.
Spúšťajte ich na testovacej databáze.

`concurrency_test.php` spustí naraz osem procesov, ktoré si navzájom
lezú do cesty – vydávajú ten istý tovar, realizujú ten istý doklad a
rezervujú tú istú zásobu. Overí, že zásoba neklesne pod nulu, že sa
doklad nezrealizuje dvakrát a že číselný rad nedá dve rovnaké čísla.
Sú to chyby, ktoré sa pri ručnom skúšaní neukážu nikdy.
