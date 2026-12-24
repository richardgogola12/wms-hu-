# Prevádzkový postup

Čo robiť pri nasadení, pri zálohovaní a keď sa niečo pokazí. Nie je to
príručka pre skladníka – tá je v `prirucka.html`. Toto je pre toho, kto
systém spravuje.

---

## 1. Nasadenie novej verzie

### Z prehliadača (odporúčané)

*meno vpravo hore → Aktualizácia systému* (len účet s `is_superadmin`).
Obrazovka ukáže nainštalovanú a najnovšiu verziu a zmeny. *Aktualizovať*
urobí všetko samo:

```
1. stiahne verziu z GitHubu a overí ju
2. zálohuje súbory aj databázu    (na tej istej obrazovke na stiahnutie)
3. zapne údržbu                   (skenery a ostatní počkajú)
4. prepíše súbory                 (config.php, storage/ a android/ nechá)
5. zmaže súbory, ktoré už nie sú
6. spustí install/wms.sql         (dorovná databázu, nič nemaže)
7. vypne údržbu
```

Keď sa pokazí kopírovanie súborov, vráti pôvodné zo zálohy. Priebeh krok
po kroku zostane na obrazovke.

### Ručne

```
1. záloha databázy        php tools/backup.php
2. rozbalenie archívu     (prepíše src/, pages/, public/, views/, tools/, install/)
3. config.php, storage/   NEPREPISOVAŤ – v config.php je heslo k databáze
4. databáza               mysql -u root -p rga_wms < install/wms.sql
5. kontrola               otvoriť úvodnú obrazovku a skener
```

**Poradie 1 a 2 sa nedá vymeniť.** Záloha pred rozbalením je jediná
cesta späť.

**`config.php` sa z archívu nepreberá** – archív ho ani neobsahuje, je
v ňom len `config.sample.php`. Keď sa prepíše, systém sa prestane
pripájať k databáze.

### Databáza

`install/wms.sql` je jediný inštalačný súbor. Na prázdnej databáze
vytvorí všetko, na existujúcej dorovná chýbajúce tabuľky, stĺpce, indexy,
cudzie kľúče a zmenené typy. Dá sa spúšťať opakovane – druhé spustenie
neurobí nič. Očíslované migrácie sa už nespúšťajú.

```
php tools/fix_schema.php            # porovná databázu so schémou
```

Keď kód predbehne databázu, systém namiesto bielej stránky povie, že
databázu treba dorovnať, a skener hlási *Server treba aktualizovať*.

### Aplikácia pre Android

Zostavuje ju GitHub sám po zmene v `android/` a zverejní ako vydanie
`android-v<číslo>`. Zariadenia ju stiahnu samy a ponuka na inštaláciu sa
nedá odložiť. Podpisový kľúč v `android/keystore/` sa nesmie zmeniť,
inak sa aktualizácie na zariadeniach nenainštalujú.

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
a spustite `install/wms.sql` – záloha mohla byť spravená pred poslednou
aktualizáciou.

---

## 3. Čo sledovať

| Kde | Čo | Ako často |
|---|---|---|
| Správa systému → Chyby aplikácie | otvorené chyby | denne (na úvodnej obrazovke je upozornenie) |
| Správa systému → Kontrola integrity | stav skladu vs. pohyby | po aktualizácii a raz za mesiac |
| Číselníky → Skenery → Hlásenia problémov | hlásenia skladníkov zo skenerov | denne |
| Číselníky → Skenery | zariadenia, ktoré sa nepoužívajú (uvoľniť miesto) | mesačne |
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

Kód je novší než databáza. Spustite *Aktualizáciu systému* alebo
`install/wms.sql`.

### Skener hlási chybu

Skladník pošle *Nastavenia → Diagnostika → Nahlásiť problém*. V systéme
je v *Číselníky → Skenery → Hlásenia problémov* jeho popis aj denník
posledných krokov skenera s odpoveďami servera.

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

### Skener nereaguje / „doklad spracúva iný používateľ"

Doklad má zámok. Skener ponúkne *Prevziať*; zámok sa uvoľní aj sám po
nečinnosti alebo v kancelárii na doklade. Keď skener nereaguje vôbec,
*Diagnostika* ukáže, či server odpovedá a či zariadenie smie na sklad.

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
- **Verziu systému** z obrazovky *Aktualizácia systému* – po obnove
  zálohy stačí znova spustiť `install/wms.sql`, ktorý dorovná, čo chýba.

---

## 7. Kontrola pred odovzdaním zmeny

Keď sa v kóde niečo mení, tieto veci musia byť zelené:

```
python3 tools/build_sql.py         # po zmene install/schema.sql
python3 tools/check_sql.py         # inštalačný súbor je úplný a bezpečný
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

Všetky okrem posledných dvoch nepotrebujú databázu a trvajú sekundy. `selftest.php`
a `concurrency_test.php` pracujú proti skutočnej databáze: založia si
skúšobnú spoločnosť, všetko v nej odskúšajú a nakoniec ju zmažú.
Spúšťajte ich na testovacej databáze.

`concurrency_test.php` spustí naraz osem procesov, ktoré si navzájom
lezú do cesty – vydávajú ten istý tovar, realizujú ten istý doklad a
rezervujú tú istú zásobu. Overí, že zásoba neklesne pod nulu, že sa
doklad nezrealizuje dvakrát a že číselný rad nedá dve rovnaké čísla.
Sú to chyby, ktoré sa pri ručnom skúšaní neukážu nikdy.
