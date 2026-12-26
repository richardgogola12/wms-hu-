# Inštalácia a aktualizácia

## Webový inštalátor (odporúčané)

1. Nahrajte súbory na hosting a vytvorte **prázdnu** databázu.
2. Otvorte `https://vas-server/wms/install.php`.
3. Zadajte prístup k databáze, prvú spoločnosť, správcu, názov a logo,
   prípadne licenčný kód. Inštalátor sám spustí `install/wms.sql`
   a zapíše `config.php`.

## Ručne – jeden súbor

```
mysql -u root -p NAZOV_DATABAZY < install/wms.sql
```

To je všetko. Rovnaký príkaz platí pre novú inštaláciu aj pre
aktualizáciu z ktorejkoľvek staršej verzie:

* na prázdnom serveri vytvorí v zvolenej databáze všetky tabuľky (databázu si vytvorte vopred),
* na existujúcej databáze dorovná, čo chýba – stĺpce, indexy, cudzie
  kľúče aj typy, do ktorých pribudli hodnoty (napr. nový druh dokladu
  v ENUM),
* nič nemaže a nič neprepisuje; dá sa spustiť koľkokrát chcete.

Po ňom nastavte prístup k databáze v `config.php` a na ostrom serveri
vypnite `app.debug` a vyplňte `app.base_url`.

### Cez phpMyAdmin

Použite kartu **Import** a súbor nahrajte, nie kartu *SQL* s vložením
textu – pri 190 kB sa to inak môže useknúť uprostred.

Keď sa niečo nepodarí, súbor sa nezastaví: na konci vypíše tabuľku
*Nepodarilo sa* so zoznamom indexov alebo cudzích kľúčov, ktoré
nevznikli. Systém beží aj bez nich – stráca sa len kontrola väzby na
strane databázy, tú si kód robí sám. Prázdna tabuľka znamená, že
prebehlo všetko.

Keby hosting nedovolil zakladať procedúry (`CREATE ROUTINE`), ozvite sa
– dá sa vygenerovať aj podoba bez nich.

## Prečo nie migrácie

V priečinku `install/` je **jediný SQL súbor – `wms.sql`**. Staré
migrácie `migrate_0NN_*.sql` a zdrojová schéma sú len v repozitári
v `tools/sql/` (pre vývoj); spúšťať ich netreba – `wms.sql` ich obsah
pokrýva celý.

Mali jednu nepríjemnú vlastnosť: `schema.sql` sa písal ručne vedľa nich
a časom sa rozišli. Dvanásť cudzích kľúčov a indexov existovalo len
v migráciách, takže čerstvá inštalácia mala inú databázu než
aktualizovaná – a chyba, ktorú zákazník hlásil, sa na novej inštalácii
nedala zopakovať.

## Ako vzniká wms.sql

Generuje ho `tools/build_sql.py` z `tools/sql/schema.sql`, ktorý je
jediným zdrojom pravdy. **Nikdy ho neupravujte ručne** – pri najbližšom
generovaní by sa zmena stratila.

```
python3 tools/build_sql.py     # pregenerovanie po zmene schémy
python3 tools/check_sql.py     # overenie: úplnosť, bezpečnosť, opakovateľnosť
```

`check_sql.py` zároveň ohlási, keď je `wms.sql` neaktuálny voči schéme,
takže sa nestane, že by zákazník dostal starú databázu k novému kódu.

## Skúšobné dáta

```
php install/demo_data.php
```
