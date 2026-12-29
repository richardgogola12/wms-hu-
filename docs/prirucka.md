---
title: "WMS"
subtitle: "Používateľská a správcovská príručka – systém, skener pre Android a skener v prehliadači"
lang: sk
---

\newpage

# O tejto príručke

Príručka opisuje skladový systém **WMS** – webovú aplikáciu na
evidenciu zásob so **skenerom** pre ručné čítačky a telefóny: ako
aplikáciu pre Android aj ako skener v prehliadači.

Je rozdelená do piatich častí. **Časť I** je pre každého, kto systém vidí
prvýkrát. **Časť II** je pre kanceláriu, **časť III** pre skladníkov v hale.
**Časť IV** patrí správcovi systému a **časť V** obsahuje prílohy, ktoré sa
hodí mať poruke.

Nemusíte ju čítať celú. Ak systém práve nasadzujete, prejdite si kapitoly
2 a 3, potom časť IV. Ak v ňom budete pracovať, stačí vám časť II alebo III
podľa toho, kde sedíte.

> **Značenie v texte**
>
> `Takto` sú zapísané príkazy, názvy súborov a hodnoty v nastaveniach.
> *Kurzívou* sú názvy tlačidiel a položiek menu.
> Bloky uvedené zvislou čiarou obsahujú upozornenia a vysvetlenia,
> prečo je niečo navrhnuté tak, ako je.

\newpage

# ČASŤ I — ZÁKLADY

# 1. Čo systém robí

Systém stráži tri veci: **čo** máte na sklade, **kde** to leží a **kto**
s tým hýbal.

Kancelária pripraví doklad – príjemku, výdajku alebo prevodku. Skladník ho
v hale vybaví čítačkou: naskenuje tovar, potvrdí množstvo a regál. Stav zásob
sa prepočíta sám, vrátane cien, šarží a expirácií. Každý pohyb zostane
v histórii.

## 1.1 Hlavné vlastnosti

| Oblasť | Čo systém vie |
|---|---|
| Zásoby | stav po skladoch, lokáciách a šaržách; rozlíšenie voľné / rezervované |
| Oceňovanie | vážený priemer, automaticky pri každom príjme |
| Doklady | príjemky, výdajky, prevodky, inventúrne príjmy a manká |
| Objednávky | u dodávateľa, s návrhom podľa podlimitných zásob |
| Skener | aplikácia pre Android aj skener v prehliadači: príjem, výdaj, zmena umiestnenia, kontrola, inventúra; kamera v bubline, zadanie bez skenovania, návrh regálu, trasa výdaja |
| Inventúra | slepá, cyklická, dva postupy počítania, prepočítanie rozdielov, presun nájdeného tovaru na správne miesto |
| Šarže | sledovanie šarží a expirácií, výdaj metódou FEFO |
| Viac firiem | jedna inštalácia obslúži viac spoločností oddelene |
| Prehľady | podlimitné zásoby, ležiaky, obrátkovosť, hodnota skladu, výkon obsluhy |
| Správa | aktualizácia z GitHubu jedným tlačidlom, prihlásené zariadenia, GDPR, audit |

## 1.2 Technické požiadavky

- PHP 8.3 alebo novšie (overené aj na PHP 8.5)
- MySQL 5.7+ alebo MariaDB 10.3+
- Webový server Apache alebo Nginx
- Pre skener: ručná čítačka alebo telefón s Androidom 7+ (aplikácia),
  alebo akékoľvek zariadenie s prehliadačom (skener v prehliadači, HTTPS)
- Pre obnovu hesla a upozornenia: prístup k SMTP serveru

Systém nepoužíva Composer ani iné externé knižnice. Nasadenie znamená
rozbaliť archív, spustiť jeden inštalačný súbor databázy a upraviť jeden
súbor s nastaveniami. Ďalšie verzie sa inštalujú z prehliadača
(kapitola 2.2).

\newpage

# 2. Inštalácia

## 2.1 Nová inštalácia

**1. Súbory.** Rozbaľte archív `wms.zip` na server. Systém nepotrebuje
Composer ani nič iné – stačí PHP a databáza.

**2. Databáza.** Na hostingu vytvorte prázdnu databázu (názov je na vás)
a používateľa s plným prístupom k nej. Systém sa dá nainštalovať do
ľubovoľnej databázy MySQL 8 / MariaDB 10.5+ – každý zákazník má svoju.

**3. Inštalácia v prehliadači.** Otvorte adresu systému – kým systém nie
je nainštalovaný (chýba `config.php`, databáza alebo tabuľky), otvorí sa
namiesto prihlásenia sám sprievodca `install.php`. Sprievodca:

1. skontroluje požiadavky (PHP 8.1+, pdo_mysql, mbstring, openssl, curl,
   zip, zapisovateľný priečinok `storage/`),
2. sa pripojí k databáze a zapíše `config.php` – spolu s adresou
   systému, vynútením HTTPS (pri lokálnom serveri bez certifikátu ho
   vypnite), časom odhlásenia po nečinnosti, **e-mailom (SMTP)**:
   server, port, šifrovanie, používateľ, heslo, odosielateľ, e-mail
   správcu na upozornenia, a údajmi prevádzkovateľa pre ochranu
   osobných údajov (všetko okrem databázy je nepovinné a dá sa doplniť
   neskôr v `config.php`),
3. vytvorí všetky tabuľky (`install/wms.sql`),
4. založí spoločnosť a účet **správcu systému** (s príznakom
   `is_superadmin`),
5. nastaví **názov a logo systému** (kapitola 21.11),
6. prijme **licenčný kód** – bez neho beží systém 5 dní v skúšobnom
   režime so všetkými modulmi.

Keď je hotovo, inštalácia sa natrvalo vypne (`storage/install.lock`) –
nedá sa ňou nič prepísať.

**Ukážkové dáta (nepovinné).** V kroku *Spoločnosť* môžete zaškrtnúť
**Nahrať ukážkové dáta**. Systém potom založí dve vymyslené spoločnosti
(*Horizont Distribúcia s.r.o.* s centrálnym skladom v Bratislave a pobočkou
v Košiciach, *Techno Servis a.s.* so servisným skladom v Žiline), lokácie,
1000 kariet tovaru (aj so šaržami, expiráciou a sériovými číslami), 36
partnerov, cenníky (veľkoobchod, akcia, ceny dodávateľov), menu CZK, asi
40 dokladov všetkých typov (príjemky, výdajky, prevodky, vratky – väčšina
zrealizovaná, niekoľko rozpracovaných na vyskúšanie skenera), objednávky
u dodávateľov aj od odberateľov, uzavretú inventúru s rozdielmi a
rozpracovanú inventúru, súpravy, reklamáciu, blokovanú zásobu, zásielku,
vlnu vychystávania a päť ukážkových používateľov (vedúci, skladníci,
čitateľ). Ich heslá a PINy do skenera sa zobrazia **iba raz** na konci
inštalácie. Vlastnú spoločnosť môžete vyplniť hneď, alebo ju nechať
prázdnu a založiť neskôr. Ukážkové dáta sa dajú nahrať aj neskôr v
*Správa systému → Vymazanie a reset dát → Ukážkové dáta* (len správca
systému) a odstránia sa úplným resetom. Všetky mená, firmy, IČO a EAN sú
vymyslené. Nahrávanie trvá asi minútu.

**Ručne (bez sprievodcu).** Spustite v pripravenej databáze

```bash
mysql -u POUZIVATEL -p NAZOV_DATABAZY < install/wms.sql
```

(alebo phpMyAdmin → *Import*), skopírujte `config.sample.php` ako
`config.php` a doplňte prístup k databáze (kapitola 19). Prvý účet sa
potom založí registráciou pri prvom otvorení systému.

**4. Webový server.** Koreňom webu má byť priečinok `public/`. Ostatné
priečinky nesmú byť prístupné z internetu – obsahujú zdrojový kód
a nastavenia s heslami. Keď hosting nedovolí zmeniť koreň webu, chránia
ich súbory `.htaccess`, ktoré sú súčasťou archívu.

```apache
DocumentRoot /cesta/wms/public
<Directory /cesta/wms/public>
    AllowOverride All
    Require all granted
</Directory>
```

**5. Prvé prihlásenie.** Prihláste sa účtom správcu z inštalácie (pri
ručnej inštalácii sa pri prázdnom systéme ponúkne registrácia prvého
účtu so spoločnosťou). Potom vás privíta *Sprievodca systémom*, ktorý krok po
kroku ukáže, čo ešte chýba (sklad, lokácie, používatelia).

**Správca systému.** Aktualizáciu systému a údaje naprieč spoločnosťami
smie len účet s príznakom `is_superadmin`. Inštalácia ho dá správcovi
sama; pri ručnej inštalácii sa nastaví raz priamo v databáze:

```sql
UPDATE users SET is_superadmin = 1 WHERE username = 'vase_meno';
```

Zmena platí po obnovení stránky.

**6. Demonštračné dáta** (voliteľné, len na skúšku):

```bash
php install/demo_data.php      # vytvorí účet admin / admin123
```

> **Zmeňte predvolené heslo.** Účet `admin` s heslom `admin123` z demo dát
> je verejne známy. Prvá vec po prihlásení je jeho zmena v *Profile*.

> **`config.php` nikdy nezdieľajte.** Obsahuje heslo k databáze a k pošte.
> Nepatrí do archívu, ktorý posielate ďalej, ani do repozitára –
> preto sa dodáva len vzor `config.sample.php`.

## 2.2 Aktualizácia z GitHubu

Správca systému aktualizuje z prehliadača: *meno vpravo hore →
Aktualizácia systému* (alebo *Správa systému → Aktualizácia systému*).
Obrazovka ukáže nainštalovanú verziu, najnovšiu verziu na GitHube
a zoznam zmien. Tlačidlo *Aktualizovať* potom:

1. stiahne novú verziu z GitHubu a overí, že je to tento systém,
2. zálohuje súbory aj databázu (zálohy sú na tej istej obrazovke na
   stiahnutie),
3. zapne údržbu – ostatní používatelia na chvíľu uvidia *prebieha
   aktualizácia* a skenery počkajú,
4. prepíše súbory; **`config.php` a priečinok `storage/` nechá na
   pokoji**, rovnako ako zdrojové súbory aplikácie pre Android,
5. zmaže súbory, ktoré v novej verzii už nie sú,
6. spustí `install/wms.sql` – **dorovná databázu** (doplní tabuľky,
   stĺpce, indexy a kľúče; nič nemaže),
7. vypne údržbu a ukáže priebeh krok po kroku.

Keď sa pokazí kopírovanie súborov, systém vráti zo zálohy pôvodné
súbory. Odkiaľ sa aktualizuje, sa nastavuje v `config.php`
(kapitola 19.6).

## 2.3 Aktualizácia bez GitHubu

Keď server na GitHub nevidí:

```bash
php tools/backup.php                 # najprv záloha
# nahrajte a rozbaľte nový archív – config.php a storage/ nechajte
mysql -u root -p wms < install/wms.sql
```

`install/wms.sql` sa dá spustiť **koľkokrát chcete** – na existujúcej
databáze dorovná, čo chýba, a druhé spustenie už neurobí nič. Starý
postup s očíslovanými migráciami sa už nepoužíva.

> **Čo sa stane, keď na databázu zabudnete.** Aplikácia to rozpozná sama
> a namiesto chybovej stránky povie, že databázu treba dorovnať. Skener
> v takom prípade hlási *Server treba aktualizovať*. Nehrozí tichá strata
> dát – len sa nedostanete ďalej, kým databázu nedorovnáte.

## 2.4 Priečinky a práva

| Priečinok | Obsah | Prístup z webu |
|---|---|---|
| `public/` | vstupný bod, obrázky, štýly, právne stránky | áno (koreň webu) |
| `public/scan/` | skener v prehliadači, rozhranie pre aplikáciu, klasický terminál | áno |
| `src/` | jadro aplikácie | **nie** |
| `pages/` | obrazovky | **nie** |
| `views/` | spoločné časti vzhľadu | **nie** |
| `install/` | inštalačný súbor a schéma | **nie** |
| `tools/` | nástroje príkazového riadka | **nie** |
| `android/` | zdroj aplikácie pre Android (na serveri ho netreba) | **nie** |
| `storage/` | zálohy, archívy, importy, hlásenia zo skenerov | **nie** |
| `config.php` | nastavenia vrátane hesiel | **nie** |

Priečinok `storage/` musí byť zapisovateľný pre používateľa webového servera:

```bash
chmod -R 770 storage/
chown -R www-data:www-data storage/
```

\newpage

# 3. Prihlásenie, používatelia a práva

## 3.1 Ako sú práva usporiadané

Systém pozná tri úrovne:

1. **Spoločnosť** – jedna inštalácia môže obsluhovať viac firiem. Dáta sú
   medzi nimi oddelené; používateľ sa medzi spoločnosťami prepína v hlavičke.
2. **Rola** – súbor práv. Používateľ má v **každej spoločnosti vlastnú rolu**,
   takže ten istý človek môže byť v Bratislave manažér a v Košiciach čitateľ.
3. **Sklad** – voliteľné obmedzenie na konkrétne sklady v rámci spoločnosti.

Roly sú systémové (Administrátor, Manažér, Skladník, Čitateľ – spoločné pre
všetky firmy) alebo vlastné (patria konkrétnej spoločnosti).

## 3.2 Pridanie používateľa

1. Prepnite sa do správnej **spoločnosti** – všetko, čo nastavíte, sa týka
   práve aktívnej firmy. Toto je najčastejší zdroj zmätku.
2. *Správa → Používatelia → Nový* alebo *Pripojiť existujúceho*, ak je
   človek už v systéme z inej firmy.
3. Vyberte rolu pre túto spoločnosť.
4. Voliteľne obmedzte prístup na sklady (ikona domčeka).

## 3.3 Obmedzenie na sklady

Bez pridelenia vidí používateľ **všetky** sklady spoločnosti. Len čo mu
zaškrtnete konkrétne, obmedzí sa výhradne na ne – v dokladoch, zásobách,
pohyboch, inventúrach, objednávkach aj v skeneri.

Obmedzenie sa kontroluje na ôsmich miestach, nie len skrytím v rozhraní:
v SQL dotazoch zoznamov, pri otvorení dokladu, v editore, pri tlači,
pri objednávke, pri inventúre, vo výbere skladu a pri každej požiadavke skenera.

> **Prečo príznak a nie počet pridelených skladov.** Prvá verzia odvodzovala
> obmedzenie z toho, či má používateľ nejaké pridelené sklady. Lenže zmazaním
> prideleného skladu by sa mu ticho otvorili všetky ostatné. Preto o obmedzení
> rozhoduje samostatný príznak: ak je zapnutý a zoznam je prázdny, používateľ
> nevidí **nič**. Plný prístup sa vracia len vedomým zrušením zaškrtnutí.

## 3.4 Ochrana prihlásenia

| Vrstva | Hranica | Chráni pred |
|---|---|---|
| Blokovanie účtu | 10 neúspešných pokusov / 15 minút | hádaním hesla ku konkrétnemu účtu |
| Blokovanie IP | 25 neúspešných pokusov / 15 minút | skúšaním rôznych mien z jednej adresy |

Zablokovaný účet odomkne správca v *Správe používateľov*, alebo sa odomkne
sám po uplynutí času.

## 3.5 Zabudnuté heslo

Na prihlasovacej obrazovke je odkaz *Zabudli ste heslo?*. Používateľ zadá
meno alebo e-mail, systém mu pošle odkaz a na ňom si nastaví nové heslo.

Podrobnosti o nastavení a bezpečnostných zásadách sú v kapitole 19.

## 3.6 Zmena práv platí okamžite

Práva sa načítavajú do relácie, ale pri každej požiadavke sa porovná ich
verzia. Zmena roly, zmena práv roly aj odobratie používateľa zo spoločnosti
sa prejavia **ihneď**, bez odhlásenia.

\newpage

# ČASŤ II — PRÁCA V KANCELÁRII

# 4. Ovládanie systému

Obrazovka má tri pevné časti: **hornú lištu**, **strom vľavo** a
**obsah** s hlavičkou stránky. Všetko je na rovnakom mieste na každej
obrazovke, takže sa netreba učiť každú zvlášť.

## 4.1 Horná lišta

| Prvok | Čo robí |
|---|---|
| **☰** (Ctrl+B) | skryje alebo ukáže strom vľavo – viac miesta pre zoznam |
| **názov systému** s logom | návrat na nástenku |
| **Sklad** | pracovný sklad; klikom sa zmení a celý systém sa zúži naň (kapitola 35) |
| **Hľadať…** (Ctrl+K) | rýchle hľadanie v celom systéme (kapitola 4.3) |
| spoločnosť | pri viacerých firmách prepínač spoločnosti |
| **Terminál** | otvorí skener v prehliadači (kapitola 13) |
| **?** | *Sprievodca systémom*, *Príručka* a verzia systému |
| meno | *Môj profil*, *Aktualizácia systému* (len správca systému) a *Odhlásiť sa* |

## 4.2 Strom vľavo

Vľavo je **strom**: *Nástenka* a šesť vetiev – *Sklad*, *Doklady*,
*Nákup a predaj*, *Číselníky*, *Prehľady* a *Správa systému*. Otvorená je
vždy len tá, v ktorej práve ste; ostatné sa rozbalia ťuknutím a systém si
to zapamätá. Položky, na ktoré nemáte právo, sa v strome vôbec neukážu.

Nad stromom je políčko **Hľadať v strome**. Pri písaní sa vetvy
s nájdenými položkami samy otvoria, Enter skočí na prvú nájdenú a Esc
hľadanie zruší.

Na spodku stromu sú odkazy *Ochrana osobných údajov*, *Cookies*
a *Podmienky používania* a číslo verzie (kapitola 20.6).

## 4.3 Rýchle hľadanie (Ctrl+K)

Políčko *Hľadať tovar, doklad, partnera…* v hornej lište (alebo Ctrl+K
kdekoľvek) otvorí jedno hľadanie pre celý systém. Pri písaní ukazuje
výsledky v skupinách:

- **tovar** – podľa kódu, názvu alebo EAN,
- **doklady** – podľa čísla aj partnera,
- **objednávky** – u dodávateľa aj od odberateľa,
- **partneri** – podľa názvu, IČO alebo mesta.

Šípkami sa vyberá, Enter otvorí, Esc zavrie. Ukážu sa len záznamy, na
ktoré máte právo, a len z vašich skladov.

## 4.4 Nástenka

Nástenka je prvá obrazovka po prihlásení. Hore sú **dlaždice s počtami**,
na ktoré sa oplatí pozrieť každé ráno:

| Dlaždica | Čo počíta |
|---|---|
| Prijaté dnes / Vydané dnes | zrealizované príjemky a výdajky za dnešok |
| Čaká na vychystanie / na príjem | rozpracované výdajky a príjemky |
| Dodávky po termíne | objednávky u dodávateľov po dátume dodania |
| Expedícia po termíne | objednávky odberateľov po termíne |
| Pod minimom | skladové karty na doobjednanie |
| Otvorené inventúry | inventúry, v ktorých sa počíta |
| Zásielky | na zabalenie alebo odvoz |
| Reklamácie | otvorené prípady |

Naliehavé dlaždice (po termíne, pod minimom, reklamácie) sú zvýraznené,
keď nie sú nulové; pri nule ukážu *všetko v poriadku*. Ťuknutím na
dlaždicu sa otvorí presne ten zoznam s nastaveným filtrom. Dlaždica, na
ktorú nemáte právo, sa nezobrazí.

## 4.5 Hlavička stránky a tlačidlá

Pod hornou lištou je hlavička obrazovky: nadpis, pod ním upresnenie
(sklad, stav dokladu) a nad nadpisom odkaz **späť** na zoznam. Tlačidlá
vpravo majú každé svoje miesto podľa toho, čo robia:

| Miesto | Čo tam je |
|---|---|
| plné tlačidlo | hlavná akcia obrazovky – *Nový*, *Uložiť*, *Realizovať* |
| obrysové tlačidlá | ďalšie časté akcie |
| **Tlač** | tlačové výstupy (jedno tlačidlo alebo ponuka) |
| **Ďalšie** | zriedkavé akcie; mazanie a rušenie je na spodku ponuky červené |
| **Prejsť na** | súvisiace obrazovky |

Akcia, ktorá sa na obrazovke použiť nedá, sa nezobrazí. Riskantné akcie
(uzavretie inventúry, storno, mazanie) sa vždy najprv opýtajú.

Nad zoznamom je riadok s **rýchlymi prepínačmi** vľavo (napr. *Otvorené
/ Všetky*) a **nástrojmi zoznamu** vpravo – filter, stĺpce, uložené
zostavy, zoskupenie, export do Excelu a tlač.

### Nástroje zoznamu

| Nástroj | Čo robí |
|---|---|
| **Filter** | ukáže alebo schová dva riadky filtra pod hlavičkou |
| **Hľadať** (Ctrl+F) | hľadá v otvorenom zozname |
| **Stĺpce** | ktoré stĺpce vidieť a v akom poradí (aj pravým tlačidlom na hlavičke) |
| **Excel** | uloží presne to, čo máte pred sebou, aj s filtrom; pri dokladoch aj *Excel s položkami* |
| **Zostavy** | *Uložené zostavy*, *Zoskupiť (kontingenčná tabuľka)*, *Graf*, *Detail pod zoznamom* |
| **Tlač** | vytlačí, čo je na obrazovke |

*Oprava* a *Zrušiť* pracujú s **označeným riadkom**. Riadok sa označí
kliknutím; keď nie je označený žiadny, systém to pripomenie hláškou dole.

## 4.6 Mriežka

Zoznamy sa ovládajú všade rovnako:

| Úkon | Ako |
|---|---|
| označiť riadok | kliknutie; šípky hore/dole posúvajú, Enter otvorí |
| otvoriť záznam | dvojklik na riadok, alebo tlačidlo *Oprava* |
| zoradiť | ťuknutie na hlavičku stĺpca, druhé obráti poradie |
| filtrovať | dva riadky pod hlavičkou – hore spôsob porovnania, dole hodnota |
| vybrať stĺpce | pravé tlačidlo na hlavičke, alebo nástroj *Stĺpce* |
| zoskupiť | potiahnutie hlavičky do pásu nad mriežkou, alebo *Zostavy → Zoskupiť* |
| akcie riadku | pravé tlačidlo nad riadkom |

### Filtrovanie so spôsobom porovnania

Nad každým stĺpcom je voľba, ako sa má hodnota porovnávať. Predvolené je
*začína na*, pretože tak sa najčastejšie hľadá kód alebo názov.

| Voľba | Nájde |
|---|---|
| začína na | všetko, čo sa začína napísaným textom |
| obsahuje | text kdekoľvek v hodnote |
| sa rovná / nerovná sa | presnú zhodu, prípadne všetko ostatné |
| končí na | koniec hodnoty |
| je väčšie / menšie ako | čísla, množstvá, ceny aj dátumy |
| je prázdne / nie je prázdne | nevyplnené, prípadne vyplnené políčka |

Pri číselných porovnaniach sa hodnota prevedie na číslo, takže *je väčšie
ako 100* funguje aj na stĺpec s cenou „1 250,00 €". Diakritika a veľké
písmená sa pri porovnávaní neriešia – *vrut* nájde aj *Vŕtaný*.

Nástroj *Filter* oba riadky schová a zároveň zruší všetko, čo je
nafiltrované.

### Úprava skladovej karty

Karta má cez dvadsať políčok, preto je formulár rozdelený na prepínacie
karty — *Základné údaje*, *Ceny a DPH*, *Sklad*, *Vlastnosti*. Na
obrazovke je naraz jeden okruh údajov. Medzi kartami sa prepína kliknutím
alebo šípkami vľavo/vpravo, keď je karta zameraná.

Uloží sa vždy celý formulár, nielen otvorená karta. Keď na niektorej
karte niečo chýba, systém po stlačení *Uložiť* sám prepne na ňu, postaví
kurzor do chybného políčka a kartu označí červeným — nestane sa, že by
tlačidlo zdanlivo nereagovalo. Naposledy otvorená karta sa pamätá, takže
po uložení pokračujete tam, kde ste boli.

### Uložené zostavy

Keď si nastavíte stĺpce, zoradenie, zoskupenie **a filtre** tak, ako ich
potrebujete, *Zostavy → Uložené zostavy → Uložiť túto zostavu* si to
zapamätá pod menom, ktoré zadáte. Zostava si pamätá aj to, čo je
nafiltrované – po jej otvorení teda vidíte presne ten výber, pre ktorý
ste si ju robili, nielen poprehadzované stĺpce.

V okne pri ukladaní sa zároveň určí, **kto zostavu uvidí**:

| Voľba | Kto ju vidí |
|---|---|
| *Len ja* | nikto okrem vás |
| *Všetci v spoločnosti* | každý, kto má prístup na túto obrazovku |
| *Vybraní ľudia* | vy a tí, ktorých v zozname zaškrtnete |

Prístup sa dá zmeniť aj neskôr – v ponuke *Uložené zostavy* je pri každej
vašej zostave ozubené koliesko. Hviezdičkou sa zostava označí ako tá,
ktorá sa použije hneď po otvorení obrazovky, krížikom sa zmaže. Meniť a
mazať môže len ten, kto zostavu vytvoril; kolegovi sa v zozname ukáže
s jeho menom v zátvorke a môže si ju len otvoriť.

Zostavy sú uložené na serveri, takže ich máte aj na inom počítači. Keď
server práve nie je dostupný, uloží sa zostava aspoň do prehliadača a
systém na to upozorní.

Nastavenie stĺpcov a zoskupenia si prehliadač pamätá pre každú obrazovku
zvlášť aj bez ukladania, takže sa po návrate nemusí nastavovať znova.
Súhrnné riadky dole sa nefiltrujú ani nezoraďujú – vždy zostávajú na
mieste. Stĺpec s tlačidlami sa nedá triediť ani filtrovať, nie je v ňom
čo porovnávať.

\newpage

# 5. Číselníky

Číselníky sú základ – bez nich sa nedá vystaviť doklad.

## 5.1 Sklady

Sklad je miesto, kde tovar fyzicky leží. Väčšine firiem stačí jeden; viac ich
má zmysel pri oddelených prevádzkach alebo pri sklade reklamácií.

*Číselníky → Sklady*. Jeden sklad môže byť označený ako predvolený.

## 5.2 Lokácie

Lokácia je konkrétny regál, polica alebo paleta. Bez nej systém vie len to,
že tovar „je na sklade", nie kde ho hľadať.

Pri zakladaní sa dajú použiť **rozsahy**: zápis `A1.01.01–A2.05.05` vytvorí
naraz všetky lokácie medzi nimi. Pred vytvorením systém ukáže náhľad
a počet, aby ste si omylom nezaložili tisícky regálov.

> Lokácia s kódom `-` má v systéme zvláštny význam: znamená „bez umiestnenia".
> Pri príjme sa na ňu nedá naskladniť – taký tovar by v hale nikto nenašiel.

## 5.3 Skladové karty (tovar)

*Číselníky → Tovar*. Karta obsahuje:

- **kód** – vaše interné označenie, musí byť jedinečné
- **názov**, **merná jednotka**, **sadzba DPH**
- **nákupná a predajná cena** – nákupnú systém priebežne prepočítava sám
- **minimálna a maximálna zásoba** – podklad pre návrh objednávky
- **balenie** – koľko kusov je v kartóne
- **hlavný dodávateľ** – podľa neho sa delí návrh objednávky
- **sledovanie šarží** – zapnite pri tovare s expiráciou
- **povoliť výdaj do mínusu** – tovar sa smie vydať aj bez zásoby (kapitola 5.3.2)
- **čiarové kódy** – ľubovoľný počet, každý s údajom koľko MJ predstavuje
- **ceny dodávateľov** – s históriou a množstvennými pásmami

Pri stovkách položiek ich nezadávajte ručne – použite import z Excelu
(kapitola 11).

### 5.3.1 Hromadná zmena kariet

V zozname tovaru označte karty v prvom stĺpci (hlavička označí všetky na
strane). Nad zoznamom sa otvorí panel **Hromadná zmena označených
kariet**: zaškrtnite, čo sa má zmeniť – kategória, DPH, minimum,
maximum, hlavný dodávateľ, aktívna karta, sledovanie šarží, výdaj do
mínusu, zmena predajnej alebo nákupnej ceny o percento – a ťuknite na
*Zmeniť označené karty*. Ostatné údaje zostanú. Potrebné je právo
*Hromadné zmeny skladových kariet*; zmena sa zapíše do auditu.

### 5.3.2 Výdaj do mínusu

Bežne sa tovar, ktorý na sklade nie je, vydať nedá – doklad sa odmietne
s hláškou *Nedostatok zásoby*. Pri tovare, ktorý odchádza skôr, než sa
zapíše príjemka (dodávka priamo k zákazníkovi, materiál na meter,
spotrebný materiál), sa dá výdaj do mínusu povoliť. Musia platiť **obe**
podmienky:

1. na **skladovej karte** je zaškrtnuté *Povoliť výdaj do mínusu*
   (jednotlivo, hromadnou zmenou alebo importom – stĺpec *Výdaj do mínusu
   (1/0)*),
2. používateľ má právo **Výdaj do mínusu** (`stock.negative`, modul
   *Sklad*) – správca ho zaškrtne pri role.

Čo platí pri výdaji do mínusu:

- ide len o **výdaj dokladom** (výdajka, vratka dodávateľovi…); presun
  medzi regálmi ani prevodka do mínusu nejdú,
- **blokované** ani cudzie **rezervované** kusy sa ani tak nevydajú,
- pri výdaji bez regálu sa najprv vezme všetko, čo na regáloch je,
  chýbajúce ide do mínusu na poslednom regáli (alebo na predvolenom
  regáli karty),
- po realizácii hláška povie **POZOR – zásoba išla do mínusu: KLIESTE
  (A-01) −3** a zapíše sa do auditu,
- **skener** (aplikácia aj prehliadač) pri skenovaní ukáže oranžovo
  *POZOR – do mínusu: na vydanie je voľných len 5 ks, sklad pôjde na −3*
  a pred ukončením dokladu sa výslovne opýta *Doklad pôjde do mínusu…
  Naozaj ukončiť?*; v kontrole tovaru je *výdaj do mínusu povolený*,
- najbližší **príjem** mínus najprv vyrovná; do ocenenia (vrstvy FIFO)
  ide len to, čo stav dostane nad nulu, a priemerná cena sa vezme z ceny
  príjmu. Mínus sa dá vyrovnať aj inventúrou.

Záporné stavy nájdete v *Číselníky → Tovar → Záporná zásoba* (aspoň na
jednom regáli) a v kontrole dát (`php tools/check_integrity.php`) – pri
karte s povoleným mínusom je to upozornenie, pri ostatných chyba.

Bez zaškrtnutej karty ani s právom do mínusu nič neide; s kartou, ale
bez práva hláška povie *Karta výdaj do mínusu povoľuje, ale na to nemáte
právo.*

## 5.4 Partneri

Dodávatelia a odberatelia, ktorí sa objavia na dokladoch. U dodávateľa je
dôležitý **e-mail** – bez neho sa nedá odoslať objednávka.

## 5.5 Číselné rady

Určujú formát čísel dokladov, napríklad `PR2026-00001`. Každý typ dokladu
má vlastný rad. Číslo sa prideľuje atomicky, takže ani pri súbežnej práci
viacerých ľudí nevzniknú duplicity.

\newpage

# 6. Doklady

## 6.1 Typy dokladov

| Skratka | Názov | Čo robí so zásobou |
|---|---|---|
| PR | Príjemka | pridáva |
| VY | Výdajka | odoberá |
| PP | Prevodka | presúva medzi skladmi |
| VO | Vratka od odberateľa | pridáva (reklamácia, vrátený tovar) |
| VD | Vratka dodávateľovi | odoberá (vadný tovar ide späť) |
| IP | Inventúrny prebytok | pridáva (výsledok inventúry) |
| IM | Inventúrne manko | odoberá (výsledok inventúry) |

## 6.2 Tri stavy dokladu

Toto je najdôležitejší koncept celého systému.

**Rozpracovaný** – doklad sa dá ľubovoľne meniť, mazať riadky, prepisovať
množstvá. So zásobou nerobí nič.

**Potvrdený** – doklad je hotový a čaká na realizáciu. Výdajka a prevodka
v tomto stave **rezervujú** zásobu, aby ju medzitým nikto nevydal.

**Zrealizovaný** – doklad zmenil stav skladu. Opraviť sa dá už len stornom.

> **Prečo sa zrealizovaný doklad nedá upraviť.** História musí sedieť.
> Keby sa dal spätne prepísať, nikdy by ste nevedeli, či stav zásob
> zodpovedá tomu, čo sa naozaj stalo. Storno nie je mazanie – je to
> protipohyb, ktorý pôvodný doklad ponechá v histórii.

## 6.3 Vytvorenie dokladu

*Doklady → Nový príjem / výdaj / prevod*. V hlavičke vyberiete sklad,
partnera a dátum, do riadkov tovar s množstvom a cenou.

Užitočné drobnosti:

- tovar sa hľadá napovedaním podľa kódu, názvu aj EAN
- riadok sa dá **rozdeliť** na viac lokácií
- pri prevodke sa zadáva aj **cieľová lokácia**
- súčty sa prepočítavajú priebežne

**Výdaj nad voľné množstvo sa nedá zadať.** Pri výdajke, vratke
dodávateľovi a prevodke systém už pri pridaní alebo uložení riadku
skontroluje, koľko sa dá naozaj vydať:

- voľné = stav − **blokované** − **rezervované inými dokladmi**
  (vlastnú rezerváciu doklad smie použiť),
- odpočíta sa, čo majú iné riadky toho istého dokladu,
- pri zadanom regáli platí aj to, čo je na tom regáli (bez blokovaného).

Keď je množstvo väčšie, riadok sa nepridá (pri úprave zostane pôvodné
množstvo) a hláška povie presne prečo: *KLIESTE na regáli A-01: na výdaj
je voľných najviac 5 ks (blokované 2) (rezervované inými dokladmi 4).*
Výnimkou je tovar s povoleným výdajom do mínusu a používateľ s právom
(kapitola 5.3.2) – riadok sa uloží so žltým upozornením *pôjde do
mínusu*. Rovnako kontroluje aj skener (kapitola 14.9).

## 6.4 Rezervácie

Potvrdením výdajky alebo prevodky sa tovar rezervuje. Rezervácia sa uvoľní
pri realizácii, storne, vrátení dokladu do rozpracovania aj pri jeho zmazaní.

Rezervácia **nie je len informatívna**. Pri realizácii výdaja sa kontroluje
a doklad sa odmietne, ak by siahol na kusy rezervované iným dokladom:

```
Zásoba je rezervovaná: Skrutka M8 – na sklade 100,
z toho rezervované 30, voľné iba 70 (požadované 100).
Rezervuje: VY2026-00042.
```

Vlastnú rezerváciu si doklad neblokuje – pred realizáciou ju uvoľní.

## 6.5 Uzávierka obdobia

*Správa → Spoločnosť → Uzávierka*. Zamkne doklady staršie než zvolený dátum –
nedajú sa realizovať ani stornovať. Používajte ju po odovzdaní podkladov
účtovníčke, inak sa vám môžu meniť už uzavreté mesiace.

\newpage

# 7. Objednávky u dodávateľa

## 7.1 Stavy objednávky

```
DRAFT (rozpracovaná) → SENT (odoslaná) → PARTIAL (čiastočne dodaná)
                                       → COMPLETED (dodaná)
                                       → CANCELLED (zrušená)
```

## 7.2 Návrh z podlimitných zásob

*Objednávky → Nová → Návrh z podlimitných zásob*. Systém nájde tovar pod
minimálnou zásobou a navrhne doplnenie po maximum. Návrh je **rozdelený
podľa hlavných dodávateľov**, takže vidíte, čo objednať u koho.

Keď má objednávka nastaveného dodávateľa, predvolene sa zaškrtnú len jeho
položky – ostatné si objednáte samostatnou objednávkou.

## 7.3 Cenník dodávateľov

Na karte tovaru je panel *Ceny dodávateľov*. Každý dodávateľ môže mať vlastnú
cenu, voliteľne množstevnú (od 100 ks lacnejšie). Pri zadaní novej ceny sa
predchádzajúca automaticky ukončí dňom pred jej platnosťou – vzniká **história**,
takže viete, za koľko ste tovar kupovali vlani.

Dá sa uložiť aj kód tovaru u dodávateľa; ten sa použije v e-maile objednávky.

## 7.4 Odoslanie e-mailom

V detaile objednávky tlačidlo *Odoslať e-mailom*. Odošle sa textová podoba
so zoznamom položiek, množstvami, cenami, termínom a adresou dodania.
Objednávka v stave *Rozpracovaná* sa odoslaním prepne na *Odoslanú*.

Vyžaduje nastavené odosielanie pošty (kapitola 19.3).

## 7.5 Príjemka z objednávky

Tlačidlo *Vytvoriť príjemku* predvyplní zostávajúce množstvá a doklad naviaže
na objednávku. Po jeho realizácii sa prepočíta dodané množstvo a stav
objednávky. Storno príjemky objednávku vráti späť na *čiastočne dodanú*.

Príjemku sa dá vytvoriť aj priamo z klasického terminálu – skladník
naskenuje číslo objednávky a začne prijímať (príloha E).

\newpage

# 8. Zásoby, pohyby a oceňovanie

## 8.1 Stav zásob

*Sklad → Zásoby*. Stav sa eviduje v najjemnejšom členení:

```
sklad → lokácia → tovar → šarža
```

Pre každú kombináciu systém vedie množstvo, rezervované množstvo,
priemernú cenu, dátum expirácie a čas posledného pohybu.

## 8.2 Oceňovanie váženým priemerom

Pri každom príjme sa cena prepočíta:

```
nová priemerná cena = (stav × stará cena + prijaté × nákupná cena)
                      ÷ (stav + prijaté)
```

Príklad: 100 ks za 10 € a potom 100 ks za 20 € dá priemernú cenu 15 €.
Výdaj cenu **nemení** – odpisuje sa priemernou cenou.

> Do nákupnej ceny nezasahujte ručne, pokiaľ presne neviete, čo robíte.
> Prepíšete tým základ, z ktorého sa počíta hodnota celého skladu.

## 8.3 FEFO a FIFO

Pri výdaji tovaru so šaržami systém navrhne šaržu s **najbližšou expiráciou**
(FEFO – First Expired, First Out). Ak tovar expiráciu nemá, použije sa
poradie podľa dátumu príjmu (FIFO).

Návrh je odporúčanie, nie príkaz – skladník môže vybrať inú šaržu, ak je
na to dôvod.

## 8.4 História pohybov

*Sklad → História pohybov*. Každý pohyb obsahuje: čo, koľko, odkiaľ, kam,
kedy, kto a na základe akého dokladu. Nič sa nemaže ani neprepisuje.

Typy pohybov zodpovedajú typom dokladov, plus **Presun lokácie** (PL),
ktorý vzniká pri premiestnení v rámci skladu.

## 8.5 Presun medzi lokáciami

*Sklad → Presun lokácií*, v skeneri *Zmena umiestnenia* (kapitola 15).

Nie je to doklad – celkové množstvo na sklade sa nemení, mení sa len
umiestnenie. V histórii vzniknú dva pohyby typu PL (výdaj zo zdroja,
príjem na cieľ), takže je dohľadateľné, kto a kedy tovar presunul.

**Rezervované kusy zostávajú na pôvodnej lokácii** – potvrdený doklad s nimi
počíta práve tam. Presúva sa len voľné množstvo.

\newpage

# 9. Inventúra

## 9.1 Priebeh

1. *Sklad → Inventúry → Nová*. Vyberiete sklad, dátum, prípadne rozsah
   (celý sklad, zóna, regál, skupina, trieda ABC – kapitola 32) a či je
   inventúra slepá.
2. Systém vygeneruje položky – všetko, čo na sklade podľa evidencie je.
3. Vytlačte **hárok na počítanie** (kapitola 9.5), ak sa počíta na papieri.
4. Skladníci počítajú v skeneri dlaždicou *Inventúra* (kapitola 17),
   alebo sa napočítané množstvá zapíšu v systéme do stĺpca *Napočítané*
   a uložia tlačidlom *Uložiť zápis*. Zápis sa dá aj naimportovať
   z Excelu.
5. Voliteľne sa rozdiely pošlú na **prepočítanie** (kapitola 9.4).
6. **Uzavrieť a zaúčtovať** – systém presunie tovar nájdený na inom
   regáli a zvyšok rozdielov zapíše dokladmi IP (prebytok) a IM (manko),
   ktoré hneď zrealizuje (kapitola 9.3).

Nad položkami sú súčty – položiek, zapísaných, s rozdielom, prebytok,
manko a rozdiel spolu v peniazoch. Filter vie ukázať *Nezapísané*,
*Zapísané*, *Iba rozdiely*, *Čaká na prepočítanie* a *Prepočítané*.

*Potvrdiť zvyšok bez rozdielu* zapíše všetky nezapísané položky
v systémovom stave – hodí sa, keď sa počítala len časť a zvyšok sedí.
*Obnoviť systémový stav* znova načíta stav pre nezapísané položky, keď sa
medzitým na sklade pohlo.

## 9.2 Slepá inventúra

Pri zakladaní je **predvolene zapnutá** voľba *Slepá inventúra*. Počítajúci
potom nevidí, koľko tovaru „má byť" – ani v skeneri, ani v plnej verzii.
Systémový stav aj rozdiel sa odhalia až **po zapísaní** napočítaného
množstva.

> **Prečo na tom záleží.** Keď skladník vidí *systém 40*, nepočíta – potvrdzuje.
> Inventúra tým stráca zmysel.

Inventúry so slepým režimom sú v zozname označené ikonou prečiarknutého oka.

## 9.3 Uzavretie a tovar na správnom mieste

Pri uzavretí systém najprv **spáruje manko s prebytkom toho istého
tovaru** (a tej istej šarže) na inom regáli toho istého skladu. Tovar,
ktorý nechýba, len leží inde, sa **presunie** tam, kde naozaj je – ako
bežný presun medzi lokáciami. Doklady IP a IM vzniknú len zo zvyšku.

Príklad: na A-01 chýba 6 ks, na B-02 je navyše 4 ks a na C-03 navyše
5 ks. Systém presunie 4 ks z A-01 na B-02 a 2 ks z A-01 na C-03. Manko
nevznikne, prebytok 3 ks zostane na C-03.

**Pôvodný regál netreba chodiť zapisovať nulou.** Keď skladník naskenuje
kliešte na regáli B a systém ich vedie na A, ktorý zatiaľ nikto
nespočítal, systém pri uzavretí (aj pri *Potvrdiť zvyšok bez rozdielu*)
sám zníži stav na A o množstvo nájdené na B a tovar presunie. Skener to
povie už pri skenovaní: *v systéme je na A-01 (5) – pri uzavretí sa
presunie sem*. Pri slepej inventúre sa regál ani množstvo neukazujú.
Ak skladník regál A spočíta sám, platí jeho počet.

Pri presunutých riadkoch je v súpise poznámka, odkiaľ a kam sa
presúvalo, a hlásenie po uzavretí povie, koľko položiek sa presunulo.
Inventúrny súpis tak ukazuje skutočnú stratu, nie tovar položený vedľa.

> **Čo sa nepresunie.** Tovar odložený pre iný doklad (rezervovaný) alebo
> blokovaný sa nehýbe – zostane ako manko a prebytok, aby sa nerozbila
> rezervácia.

Uzavrieť sa nedá, kým sú v inventúre nezapísané položky alebo položky
čakajúce na prepočítanie – systém povie, koľko ich je.

## 9.4 Prepočítanie rozdielov

Rozdiel býva často chyba počítania, nie skutočné manko. Pred uzavretím
ho preto môže spočítať ešte raz **iný človek**:

1. V inventúre stlačte **Prepočítať rozdiely**. Všetky zapísané položky
   s rozdielom sa označia *čaká na prepočítanie*; ich prvý počet sa
   odloží.
2. Skladníci ich v skeneri nájdu pod tlačidlom *Prepočítanie rozdielov*
   (kapitola 17.6). Prvý počet ani systémový stav nevidia.
3. Po druhom počte je položka *prepočítaná*. Platí druhý počet a do
   poznámky sa zapíše oboje: *1. počet 4 (Ján), prepočítané 6*.
4. Keď nič nečaká, inventúra sa dá uzavrieť.

| Tlačidlo | Čo urobí |
|---|---|
| **Prepočítať rozdiely** | prepočítať musí iný skladník než ten, kto počítal prvýkrát |
| *Prepočítať rozdiely (aj ten istý človek)* | pre malé sklady s jedným skladníkom |
| *Zrušiť prepočítanie* | čakajúce položky sa vrátia, platí prvý počet |

Nad položkami je žltý pruh so stavom (*čaká 5, prepočítané 12*)
a pri položke odznak *čaká na prepočítanie* / *prepočítané*; podržaním
myši nad odznakom sa ukáže prvý počet a kto ho urobil. Vedúci môže
množstvo prepísať aj priamo v systéme – vtedy sa pravidlo o inom
človeku neuplatní.

## 9.5 Tlač

| Výstup | Na čo je |
|---|---|
| **Hárok na počítanie** | papier do haly – lokácia, tovar, šarža a prázdne políčko na počet a poznámku; pri slepej inventúre bez systémového stavu |
| **Inventúrny súpis** | výsledok – systémový stav, napočítané, rozdiel, cena, hodnota rozdielu a poznámka (aj o presunoch a prepočítaní) |

Oba výstupy majú logo a hlavičku spoločnosti a tlačia sa z hlavičky
inventúry tlačidlom *Tlač*.

\newpage

# 10. Prehľady a export

## 10.1 Dostupné prehľady

| Prehľad | Čo ukáže |
|---|---|
| Podlimitné zásoby | tovar pod minimom, podklad pre objednávku |
| Ležiaky | tovar bez pohybu dlhšie než zvolený čas |
| Obrátkovosť | ako rýchlo sa tovar otáča |
| Hodnota skladu | ocenenie zásob k dátumu |
| Pohyby za obdobie | súhrn príjmov a výdajov |
| Výkon obsluhy | koľko kto vybavil |
| Expirácie | čo sa blíži ku koncu trvanlivosti |

## 10.2 Výkon obsluhy

Prehľad ukazuje doklady, riadky, množstvo, minúty na doklad, riadkov za
hodinu, storná a počet dokladov, kde sa skutočnosť líšila od predpisu.

> **Ako čísla čítať.** *Min. na doklad* je rozpätie medzi prvým a posledným
> skenom; doklady s jediným riadkom sa do priemeru nerátajú. Vysoký počet
> úprav nemusí znamenať chybu skladníka – častejšie ukazuje na nepresné
> zadania z kancelárie alebo nepresný stav zásob. Kusový výdaj a paletový
> príjem sa porovnávať nedajú. Je to podklad na rozhovor, nie hodnotenie.

## 10.3 Export

Takmer každý zoznam má v páse kariet tlačidlo *MS Office* – tovar,
zásoby, pohyby, doklady (aj s položkami) a všetky prehľady. Stiahne sa
zošit `.xlsx`, ktorý sa otvorí dvojklikom: hlavička je tučná a zamrznutá,
nad stĺpcami je zapnutý filter, čísla sú čísla a dátumy dátumy, takže sa
s nimi dá rovno počítať a triediť. Exportuje sa presne to, čo máte na
obrazovke – aj s nastaveným filtrom.

Jediná výnimka je *Podklad pre prepravcu* v expedícii: ten zostáva CSV,
pretože ho načítava systém prepravcu, nie človek.

\newpage

# 11. Tlač a etikety

## 11.1 Tlač dokladu

Formát A4 s hlavičkou, položkami, rekapituláciou DPH a podpisovými poľami.
Číslo dokladu je vytlačené aj ako čiarový kód Code128, takže sa doklad dá
v skeneri otvoriť naskenovaním.

Voľby: *Originál + kópia*, stornovaný doklad dostane vodoznak STORNO.

## 11.2 Dodací list bez cien

Vodičovi ani príjemcovi sa nákupné ceny ukazovať nemajú. Tlačidlo
*Dodací list* vytlačí doklad bez cien, DPH aj súčtového bloku; namiesto nich
pribudne stĺpec *Prevzal / poznámka* na ručné odškrtávanie. Zostáva celkové
množstvo a počet položiek.

## 11.3 Etikety

**Lokácie** – *Číselníky → Lokácie → Etikety*. Tri veľkosti, filter podľa zóny.

**Tovar** – *Číselníky → Tovar → Etikety*. Kód sa vytlačí ako Code128
z EAN alebo interného kódu.

\newpage

# 12. Import z Excelu

*Nástroje → Import*. Systém číta `.xlsx` aj `.csv` natívne, bez knižníc.

| Typ importu | Na čo slúži |
|---|---|
| Skladové karty | hromadné založenie tovaru |
| Partneri | dodávatelia a odberatelia |
| Počiatočné stavy | čo na sklade leží dnes |
| Položky dokladu | riadky do rozpracovaného dokladu |
| Inventúra | napočítané množstvá z papiera |

Postup je vždy rovnaký: nahráte súbor, systém ukáže **náhľad s kontrolou**
(zelené prejdú, červené nie, s uvedením dôvodu) a až po potvrdení sa dáta
zapíšu. Chybné riadky sa dajú stiahnuť späť do Excelu, opraviť a nahrať znova.

\newpage

# ČASŤ III — PRÁCA V HALE

# 13. Skener

Skener je pracovný nástroj skladníka. Používa sa na príjem, výdaj, zmenu
umiestnenia, kontrolu a inventúru. Je navrhnutý na prácu jednou rukou,
v rukaviciach a v zlom svetle: tlačidlá a dlaždice sú veľké, písmo je veľké
a každý úkon sa dá urobiť ťuknutím, čítačkou aj kamerou.

## 13.1 Aplikácia a prehliadač – ten istý skener

Skener existuje v dvoch podobách s rovnakými obrazovkami, postupmi aj
vzhľadom:

| Podoba | Kde | Kedy ju použiť |
|---|---|---|
| **Aplikácia pre Android** | inštaluje sa do zariadenia (APK) | ručné čítačky a telefóny s Androidom – najrýchlejšia kamera, príjem kódov zo systémových správ čítačky, aktualizuje sa sama |
| **Skener v prehliadači** | adresa `…/wms/scan/` | čokoľvek s prehliadačom – iný telefón, tablet, počítač s čítačkou; nič sa neinštaluje |

Obe podoby hovoria s tým istým rozhraním servera (`scan/api.php`). Server
kontroluje každý zápis – právo, sklad, existenciu tovaru a regálu,
rozsah inventúry aj zásobu na regáli. Je jedno, z ktorej podoby skladník
pracuje; pravidlá sú rovnaké.

> **Klasický webový terminál zostal.** Pôvodný terminál s podmenu,
> riadeným výberom a automatom je stále dostupný na adrese
> `…/scan/index.php?p=menu` a odkaz naň je v *Nastaveniach* skenera
> v prehliadači. Popis je v prílohe E.

## 13.2 Inštalácia aplikácie pre Android

1. Stiahnite aplikáciu – stály odkaz na najnovšiu verziu je
   `https://rgogola-wms.eu/wms/apk.php` (netreba prihlásenie). Nájdete ho:
   - na **prihlasovacej stránke** systému (*Stiahnuť skener pre Android*),
   - v systéme v ponuke **Pomoc (?)** vpravo hore,
   - v *Číselníky → Skenery* (panel s verziou a tlačidlom *Stiahnuť aplikáciu*),
   - v **skeneri v prehliadači** – na prihlásení, pod menu a v *Nastaveniach*.

   Odkaz otvorte priamo v zariadení, alebo si súbor `wms-skener.apk`
   preneste e-mailom či káblom.
2. Otvorte stiahnutý súbor. Android sa opýta, či smie inštalovať z tohto
   zdroja (prehliadač, Súbory, Gmail…) – zvoľte *Nastavenia → Povoliť
   z tohto zdroja* a vráťte sa späť.
3. Ťuknite na *Inštalovať*. Ak sa ozve Play Protect, zvoľte *Napriek tomu
   inštalovať* – aplikácia nie je z Obchodu Play, preto sa pýta.
4. Spustite **WMS Skener**. Pri prvom spustení zadajte v *Nastaveniach*
   (na prihlasovacej obrazovke) **adresu servera** – napríklad
   `https://wms.vasafirma.sk/scan/`; dá vám ju správca. Aplikácia je
   jedna pre všetkých zákazníkov: po pripojení si zo servera vezme
   **názov a logo** vašej inštalácie.

Aplikácia potrebuje Android 7 alebo novší a prístup k sieti. Kameru si
vypýta až vtedy, keď ju prvýkrát zapnete.

## 13.3 Automatická aktualizácia aplikácie

Aplikácia sa aktualizuje sama, nič sa nespúšťa ručne:

- novú verziu hľadá pri prihlásení, pri návrate na hlavné menu a najviac
  raz za hodinu; ručne v *Nastaveniach → Skontrolovať aktualizáciu*,
- najprv sa pýta vlastného servera (`scan/app.php`), keď ten neodpovie,
  pozrie sa priamo do vydaní na GitHube,
- novú verziu **sama stiahne** a ukáže okno *Inštalovať*. Jedno ťuknutie
  treba – Android inštaláciu bez potvrdenia nedovolí.

Okno s ponukou sa **nedá zavrieť ani odložiť**. Keď inštaláciu zrušíte
alebo prejdete na inú obrazovku, ponuka sa vráti, kým novú verziu
nenainštalujete. Pri prvej aktualizácii sa Android ešte raz opýta na
povolenie inštalácie – tentoraz pre samotnú aplikáciu. Okno vás rovno
pošle do nastavení; po povolení sa ponuka objaví hneď.

> **Prečo sa aktualizácia nedá odmietnuť.** Skener a server sa vyvíjajú
> spolu. Stará aplikácia nad novým serverom by nepoznala nové kontroly
> a skladník by pracoval podľa iných pravidiel ako kolegovia.

Nové verzie zostavuje GitHub sám po každej zmene aplikácie a všetky sú
podpísané tým istým kľúčom, takže sa inštalujú cez starú verziu bez
odinštalovania a prihlásenie aj nastavenia zostanú.

## 13.4 Skener v prehliadači

Skener v prehliadači sa otvorí na adrese `…/wms/scan/`, tlačidlom
*Terminál* v hornej lište systému alebo z nástenky. Vyzerá a ovláda sa
rovnako ako aplikácia.

- **Pridajte si ho na plochu** (Chrome: *Pridať na plochu*, Safari:
  *Zdieľať → Pridať na plochu*). Spúšťa sa potom ako aplikácia, na celú
  obrazovku a na výšku.
- **Celá obrazovka** sa zapne po prvom ťuknutí – prehliadač ju skôr
  nedovolí. Vypína sa v *Nastaveniach*.
- **Kamera** vyžaduje HTTPS a povolenie v prehliadači. V Chrome na
  Androide číta kódy priamo prehliadač (rýchle); inde sa načíta priložená
  čítacia knižnica, ktorá je o niečo pomalšia.
- **Svetlo pri kamere** ovláda len prehliadač, ktorý to podporuje
  (Chrome na Androide). Inde sa ukáže hlásenie.
- **Čítačka** musí byť v režime klávesnice s Enterom na konci.
  Systémové správy čítačky, ktoré používa aplikácia, prehliadač prijať
  nevie.
- Každý prehliadač sa počíta do **limitu skenerov** skladu ako jedno
  zariadenie (kapitola 21.7).

## 13.5 Prihlásenie a výber skladu

Skladník sa prihlási rovnakým menom a heslom ako do systému. Prihlásenie
vydrží, kým sa skladník neodhlási, alebo kým ho správca neodhlási na
diaľku (*Môj profil → Prihlásené zariadenia*, kapitola 20.4). Po 30 dňoch
bez použitia vyprší.

**Prvé spustenie aplikácie** – aplikácia sa najprv opýta na adresu servera
(dá ju správca; stačí adresa systému, `/scan/` sa doplní). Spojenie sa hneď
overí.

**Prihlásenie PINom** – do skenera sa prihlasuje len **4-miestnym PINom**,
heslo sa v skeneri nepoužíva. Na prihlasovacej obrazovke sú mená ľudí zo
systému (len na zariadení, ktoré sa už raz prihlásilo na sklad; bez hlavných
správcov) – ťuknutím na meno sa otvorí číselná klávesnica. Kto v zozname nie
je (alebo na novom zariadení), napíše meno do poľa *Iné meno* a pokračuje
PINom. Predvolený PIN je **1111** – kým si ho človek nezmení, skener mu
nedovolí nič iné (vynucuje to server). PIN si skladník zmení aj sám v
*Nastaveniach skenera → Zmeniť PIN*. Po 5 chybných PINoch sa PIN zablokuje;
správca ho obnoví na 1111 v *Používatelia → tlačidlo skenera → Obnoviť na
1111*. Zablokované zariadenie sa neprihlási vôbec. Hlavný správca môže v
*Sklad → Skenery* vypnúť zoznam mien alebo PIN (vtedy sa skener prihlasuje
menom a heslom).

Pri prvom príchode na sklad sa zariadenie **zaregistruje** v *Číselníky →
Skenery*. Ak má sklad nastavený limit skenerov a je plný, skener na sklad
nepustí a povie prečo – vtedy treba v systéme uvoľniť miesto alebo zmeniť
sklad.

Dlaždica *Zmena skladu* ukáže spoločnosti a sklady, na ktoré má skladník
prístup. Vybraný sklad je označený žltou. Skener pracuje vždy len
s dokladmi, zásobami a inventúrami vybraného skladu.

## 13.6 Hlavné menu

```
1  Príjem               2  Výdaj
3  Zmena umiestnenia    4  Kontrola
5  Inventúra            6  Zmena skladu
7  Odhlásenie
```

Na menu sú len činnosti, ktoré skladník smie – nastavuje ich správca
v *Používateľoch* (kapitola 21.7). Dlaždica *Inventúra* sa ukáže, len keď
na sklade nejaká inventúra beží. Číslo na dlaždici je **klávesová
skratka** – na čítačke s klávesnicou stačí stlačiť číslo; čísla sa
prispôsobia právam, takže rad je vždy súvislý.

Pod dlaždicami je tlačidlo *Nastavenia a diagnostika* (kapitola 18).

Keď účet nemá v skeneri povolenú žiadnu činnosť, menu to povie červeným
hlásením a ukáže len *Zmenu skladu* a *Odhlásenie*.

## 13.7 Ovládanie obrazovky

Každá obrazovka má rovnakú stavbu:

| Časť | Čo robí |
|---|---|
| **hlavička** | šípka späť, názov obrazovky, pod ním sklad alebo doklad |
| **pole na sken** | sem píše čítačka; vedľa je **⌨** (zadanie bez skenovania) a **kamera** |
| **pruh kroku** | farebný pruh, ktorý hovorí, čo sa čaká – napr. *1 · Naskenujte regál* |
| **obsah** | riadky dokladu, zásoby, položky inventúry – ťuknutím sa otvoria |
| **hlásenie dole** | výsledok posledného úkonu; ťuknutím sa schová |
| **tlačidlá dole** | pri palci – *Ukončiť doklad*, *Začať odznova*… |

**Farba hlásenia** hovorí, čo sa stalo, skôr než ho skladník prečíta:
zelená = v poriadku, žltá = upozornenie (napr. viac než je na doklade),
červená = chyba (zlý kód, bez práva, nie je zásoba). Každé hlásenie má
aj **zvuk a vibráciu** – krátke pípnutie pri úspechu, dvojité pri
upozornení, hlboký tón pri chybe.

**Farby pruhu kroku:** tmavomodrá = čaká sa na prvý sken, oranžová = treba
naskenovať regál (alebo cieľový regál), žltá = regál je naskenovaný,
pokračujte tovarom. Ťuknutím na pruh s krížikom ✕ sa krok zruší.

**Klávesnica nevyskakuje.** Pole na sken je pripravené pre čítačku
a klávesnicu ukáže len po ťuknutí do poľa. Dvojitý sken toho istého kódu
v rýchlom slede čítačka občas pošle omylom – skener ho zahodí. Kým sa
predchádzajúci sken spracúva, ďalší sa nezapíše a skener na to upozorní.

## 13.8 Čítačka

- **Režim klávesnice** (väčšina čítačiek a všetky Bluetooth čítačky):
  čítačka napíše kód a stlačí Enter. Funguje v aplikácii aj v prehliadači
  bez nastavovania. Ak skladník píše mimo poľa, skener znaky presmeruje
  do poľa na sken.
- **Systémové správy** (len aplikácia): ručné čítačky Zebra, Honeywell,
  Urovo, Chainway, Newland a podobné posielajú kód ako správu systému.
  Aplikácia počúva najbežnejšie názvy správ sama. Pri Zebra DataWedge
  nastavte v profile odoslanie cez *Intent – broadcast* s akciou
  `eu.rgogola.wms.SCAN`. Iné názvy sa doplnia v *Nastaveniach*.

Ak si nie ste istí, či čítačka posiela kód správne, použite *Diagnostiku*
(kapitola 18.2) – ukáže presne to, čo skener prijal, aj so skrytými
znakmi.

## 13.9 Kamera v bubline

Tlačidlo s fotoaparátom vedľa poľa na sken otvorí **kameru v bubline** –
plávajúce okno nad obrazovkou. Kód prečíta samo, bez stláčania; pri
úspešnom skene okno na chvíľu zabliká na zeleno. Ten istý kód sa znova
prečíta najskôr po dvoch a pol sekundách, aby sa nezapísal dvakrát.

| Ovládanie | Čo robí |
|---|---|
| ťahanie za okno | posun po obrazovke |
| roh **⤡** vpravo dole alebo dva prsty | zväčšenie a zmenšenie |
| **☀** vľavo hore | svetlo (prisvietenie) – zapnúť a vypnúť |
| **−** vpravo hore | zbalí kameru do malého okrúhleho tlačidla 📷; ťuknutím sa rozbalí |
| **◐** vľavo dole | priehľadnosť – každé ťuknutie o krok (až na 70 %), podržanie vráti plnú |

Poloha, veľkosť, svetlo aj priehľadnosť sa pamätajú. Bublina sa ukazuje
na každej obrazovke so skenovaním, kým ju v *Nastaveniach* nevypnete;
zbalená kamera je naozaj vypnutá a nemíňa batériu.

### Spúšť a režim kamery (aplikácia aj prehliadač)

V *Nastaveniach* sa dá ľubovoľné **hardvérové tlačidlo** zvoliť ako spúšť
skenera – tlačidlo hlasitosti, tlačidlo fotoaparátu, bočné tlačidlo alebo
spúšť čítačky. Po ťuknutí na *Nastaviť tlačidlo* stačí to tlačidlo
stlačiť. V skeneri potom tlačidlo nemení hlasitosť ani nič iné.

- **krátke stlačenie** – kamera číta, kým neprečíta jeden kód (najviac
  8 sekúnd),
- **podržanie** – číta, kým tlačidlo držíte.

V **prehliadači** sa spúšť nastavuje rovnako (*Nastavenia → Nastaviť
tlačidlo*). Prehliadač však dostane len tlačidlá, ktoré sa správajú ako
klávesy – spúšť či bočné tlačidlá čítačiek (často F-klávesy), klávesnicu.
Tlačidlo hlasitosti na telefóne prehliadač väčšinou nedostane; tam
použite aplikáciu.

Režim kamery:

| Režim | Ako to vyzerá |
|---|---|
| *Bublina stále zobrazená, číta stále* | ako doteraz – prečíta všetko, čo je pred kamerou |
| *Bublina stále zobrazená, číta len po stlačení spúšte* | bublina je vidieť, ale prečíta kód až po stlačení; susedný kód nevezme omylom |
| *Kamera sa ukáže len po stlačení spúšte* | bez bubliny; po stlačení sa kamera ukáže, prečíta jeden kód a schová sa |
| *Bublina stále zobrazená, číta len kým držíte spúšť* | číta **jeden kód za druhým, kým je spúšť stlačená**; po pustení hneď prestane. Bez tlačidla stačí držať prst na kamere |

Bez nastaveného tlačidla je spúšťou **ťuknutie do kamery** alebo tlačidlo
s fotoaparátom vedľa poľa na sken. Kým kamera čaká, je v nej nápis
*Stlačte spúšť* (pri držaní *Držte spúšť*) a zameriavacia čiara je
bledá; po stlačení zčervenie. Ten istý kód sa ani pri držaní neprečíta
dvakrát po sebe skôr ako po dvoch a pol sekundách.

Ak spúšť ručnej čítačky posiela kód sama (Zebra DataWedge, Honeywell),
netreba ju nastavovať – kód príde ako doteraz.

## 13.10 Zadanie bez skenovania

Keď štítok chýba, je poškodený alebo ho čítačka neprečíta, ťuknite na
**⌨** vedľa poľa na sken. Otvorí sa okno *Zadať bez skenovania*:

1. Záložky **Tovar / Regál / Všetko** určujú, čo sa hľadá. Okno samo
   predvolí to, čo obrazovka práve čaká.
2. Napíšte časť kódu, názvu alebo EAN. Výsledky sa ukazujú priebežne.
3. Ťuknite na správnu položku – spracuje sa presne tak, ako keby ste ju
   naskenovali, so všetkými kontrolami.
4. Kto pozná presný kód, napíše ho a stlačí *Použiť napísaný kód*.

**Hľadá sa len tam, kde pracujete:**

| Obrazovka | Tovar | Regály |
|---|---|---|
| inventúra | len tovar z tejto inventúry; z naskenovaného regála navrchu | len regály z inventúry (pri inventúre zóny či regála aj prázdne regály z nej) |
| výdaj | len tovar z dokladu | len regály z dokladu |
| príjem | len tovar z dokladu | všetky regály skladu, tie z dokladu navrchu |
| presun, kontrola | len tovar, ktorý na sklade leží | regály skladu |

Pod políčkom je napísané, kde sa hľadalo („Hľadá sa v tejto
inventúre…").

Napísaný text sa **pamätá zvlášť pre každú záložku** – pri ďalšom otvorení
v nej zostane posledné hľadanie (napr. v *Tovare* „ŠROUB", v *Regáli*
„A-0") a výsledky sa hneď ukážu.

Ručné zadanie je samostatné právo **Ručné zadanie** (predvolene povolené,
vypína sa každému zvlášť) a **každé použitie sa zapíše do auditného
denníka** – kto, aký kód a na ktorej obrazovke.

\newpage
## 13.11 Neznámy kód – založenie karty alebo regálu

Keď skener načíta kód, ktorý systém nepozná, ukáže chybu *Kód … nebol
nájdený*. Ak má skladník práva, hneď pod ňou sa otvorí okno **Kód …
nepoznám – čo je to za kód?** s voľbami:

| Voľba | Právo | Čo sa vyplní |
|---|---|---|
| **Založiť regál** | `scan.location_new` – *Skener – zakladanie lokácie (regálu)* | kód (predvyplnený naskenovaným), názov nepovinne; regál vznikne na vybranom sklade |
| **Založiť skladovú kartu** | `scan.product_new` – *Skener – zakladanie skladovej karty* | kód (predvyplnený), názov, merná jednotka, kategória (výber zo zoznamu s hľadaním; nepovinná) |

Obe práva sú v module *Číselníky*. Správca ich zaškrtne pri role
(*Správa → Roly a práva*) a používateľ ich dostane cez svoju rolu.

Po založení skener kód **načíta znova**, takže práca pokračuje: nový
regál sa rovno vyberie, nový tovar sa ponúkne na zadanie množstva
(napríklad pri inventúre, alebo pri príjme s právom z kapitoly 14.7).

Na čo myslieť:

- Naskenovaný kód sa uloží na kartu ako **EAN**, keď je to EAN (8, 12, 13
  alebo 14 číslic) alebo keď kód karty prepíšete – tovar sa potom dá
  znova naskenovať.
- Karta zo skenera má len kód, názov, jednotku a kategóriu. **Cenu, DPH
  a ďalšie údaje doplní kancelária** v *Číselníky → Tovar*. V audite je
  zapísané, že vznikla v skeneri.
- Keď karta alebo regál s tým kódom existuje, ale je vyradený, skener ho
  znova nezaloží a povie to – obnoviť ho treba v kancelárii.
- Ponuka sa zobrazí len tam, kde dáva zmysel: pri výdaji a pri presune
  len regál (nová karta nemá zásobu), pri hľadaní tovaru v inventúre len
  karta.

# 14. Príjem a výdaj

## 14.1 Výber dokladu

*Príjem* ukáže príjemky a vratky od odberateľov, *Výdaj* výdajky a vratky
dodávateľom – prepína sa tlačidlami nad zoznamom. V zozname sú doklady
vybraného skladu, ktoré čakajú na vybavenie, s číslom, dátumom,
partnerom, počtom položiek a percentom hotového.

Doklad sa otvorí ťuknutím, alebo **naskenovaním čísla dokladu** z
vytlačenej zostavy. Doklad, ktorý práve vybavuje kolega, má oranžový
okraj a meno; pri otvorení sa skener opýta, či ho chcete *Prevziať*.

## 14.2 Regál a tovar

Na doklade sa skenuje **regál** a **tovar**, v ľubovoľnom poradí:

- **Regál** sa ukáže v žltom pruhu *Regál: A-01 ✕*. Pri príjme sa tovar
  ukladá naň, pri výdaji sa z neho berie. Ťuknutím na pruh sa regál zruší.
- **Tovar** otvorí zadanie množstva pre jeho riadok. Keď je ten istý
  tovar na doklade viackrát, prednosť má riadok na naskenovanom regáli.
- **Kód balenia** (kartón, paleta s vlastným EAN) sa zapíše rovno celým
  balením – kartón s 12 kusmi pridá 12 kusov bez pýtania.
- **Číslo iného dokladu** otvorí ten doklad.

Pri príjme na riadok bez regála skener najprv vypýta regál – pruh
zoranžovie a povie *Naskenujte regál, kam tovar ukladáte*.

## 14.3 Návrh regálu pri príjme

Pri riadkoch príjmu bez regála skener **navrhne, kam tovar uložiť** –
na karte riadka je oranžovo napríklad *Návrh: regál B-07 · tovar tu už je
– zostane pokope*. Návrh je ten istý ako pri riadenom zakladaní
v kancelárii (kapitola 41):

1. predvolená lokácia karty,
2. regál, kde tovar už leží,
3. prázdne miesto v zóne, kde tovar býva,
4. akékoľvek voľné miesto – všetko s ohľadom na kapacitu regálov.

Návrh je len rada. Tovar sa uloží tam, kde skladník **naskenuje regál** –
naskenovaním návrhu ho potvrdí, naskenovaním iného regála ho zmení.
Pri výdaji z riadka bez regála skener rovnako ukáže regál, kde je
tovaru najviac voľného.

## 14.4 Trasa pri výdaji

Riadky dokladu sú zoradené **podľa poradia regálov** (A-2 pred A-10),
vybavené riadky idú na koniec. Skladník tak ide skladom po poradí a
nevracia sa.

Nad riadkami je tmavý pruh **Ďalej: regál A-03 · SKR-10 · vezmite 3 ks** –
vždy prvý nevybavený riadok. Trasa platí aj pre príjem (tam s regálom
z návrhu a poznámkou *(návrh)*).

**Odkiaľ a koľko vziať.** Pri výdaji (aj prevodke) má každý nevybavený
riadok rozpis **Vezmite: A-01 → 3 ks · B-02 → 3 ks**. Systém ho
počíta zo skutočnej zásoby po regáloch:

- regál predpísaný na doklade ide prvý, potom najskôr expirujúce
  a najdlhšie uložené (FEFO / FIFO),
- blokované kusy sa nepočítajú,
- čo je z regála na tomto doklade už naskenované, sa odpočíta, a viac
  riadkov toho istého tovaru si zásobu rozdelí – nedostanú ten istý kus,
- keď tovar na sklade nestačí, riadok červeno píše *Na sklade chýba 2 ks*.

Po každom skene sa rozpis prepočíta, takže po vybraní A-01 ukazuje už len
B-02.

## 14.5 Zadanie množstva

Okno množstva má veľké číslo, tlačidlá **−** a **+** a tlačidlo
*Zvyšok (6)*, ktoré doplní to, čo na riadku ešte chýba. Nad číslom je
názov tovaru, odkiaľ sa berie / kam sa ukladá a koľko je naskenované.

- **Viac než na doklade** sa zapíše, ale so žltým upozornením *o 2 viac,
  než je na doklade*.
- **Výdaj – regál je povinný:** keď tovar leží na regáloch, skener
  pred zadaním množstva vyžiada sken regálu, *odkiaľ beriete* (s návrhom
  z rozpisu). Bez neho by sa nevedelo, z ktorého regála kusy ubudli.
- **Výdaj – predvolené množstvo** je to, čo na naskenovanom regáli
  naozaj je (najviac zvyšok riadku). V okne je *Na regáli A-01 je voľných:
  3 ks* a *Zvyšok vezmite z: B-02 3*.
- **Časť na inom regáli:** keď skladník naskenuje iný regál a zadá len
  časť množstva, riadok sa **rozdelí** – naskenované ide na nový riadok
  s týmto regálom, zvyšok čaká na ďalší regál (*3 ks vzaté z regála,
  zvyšok 3 ks čaká na ďalší regál*).
- Každý zápis nesie jednorazový kľúč, takže sa pri slabom signáli
  a opakovanom odoslaní nezapíše dvakrát.

## 14.6 Oprava naskenovaného

Ťuknutie na riadok, ktorý už má niečo naskenované (alebo podržanie
akéhokoľvek riadka), otvorí ponuku:

| Voľba | Čo urobí |
|---|---|
| *Pridať ďalšie kusy* | ďalšie množstvo k naskenovanému |
| *Opraviť množstvo (prepísať)* | zadáte, koľko je naozaj naskenované; staré číslo sa prepíše |
| *Vynulovať riadok* | naskenované na riadku sa zruší (po potvrdení) |
| *Odobrať z dokladu* | len pri riadku pridanom skenerom – riadok sa vymaže |

## 14.7 Pridávanie tovaru na doklad zo skenera

Keď kancelária pripraví len **hlavičku** príjemky alebo výdajky (dodávateľ
či odberateľ, dátum, poznámka) bez položiek, skladník ich doplní skenerom.
Potrebuje na to právo **Skener – pridávanie tovaru na príjemku a výdajku**
(`scan.doc_items`, modul *Doklady*). Správca ho zaškrtne pri role
(*Správa → Roly a práva*) a používateľ ho dostane cez svoju rolu.

1. V kancelárii založte doklad – stačí hlavička, uložte ho. Zostane
   *Rozpracovaný* a v skeneri sa ukáže v zozname dokladov.
2. V skeneri otvorte doklad. Prázdny doklad píše *Naskenujte tovar
   a zadajte množstvo – pridá sa na doklad.*
3. Pri príjme naskenujte **regál**, pri výdaji regál podľa potreby.
4. Naskenujte **tovar** a zadajte množstvo. Na doklade vznikne riadok
   označený *＋ pridané skenerom*. Ďalší sken toho istého tovaru množstvo
   pripočíta; na inom regáli vznikne nový riadok.
5. **Ukončiť doklad** – doklad sa zrealizuje, alebo sa odovzdá vedúcemu
   (podľa práv, ako v kapitole 14.8).

Pri pridávaní platí všetko z kapitoly 14.9: tovar musí existovať a byť
aktívny, pri výdaji musí byť na sklade (a na naskenovanom regáli) dosť
zásoby. Cena na riadku sa vezme z karty (nákupná pri príjme, predajná
pri výdaji), DPH a jednotka tiež – kancelária ich môže pred realizáciou
upraviť.

Na doklade, ktorý už položky má, sa dá právom pridať aj tovar, ktorý na
ňom nie je. Bez práva skener hlási *Tovar X na doklade nie je. Na
pridávanie tovaru na doklad nemáte právo.* Pri ručnom zadaní (⌨) sa
s právom hľadá v celom tovare (pri výdaji v tovare so zásobou), tovar
z dokladu je prvý.

## 14.8 Ukončenie dokladu

Tlačidlo **Ukončiť doklad** dole. Keď nie je všetko naskenované, skener
sa opýta: *Pokračovať v skenovaní*, alebo *Ukončiť s naskenovaným* –
vtedy sa množstvá na doklade prispôsobia skutočnosti a nenaskenované
riadky sa odstránia.

Čo sa stane potom, závisí od práv skladníka:

- smie realizovať doklady → doklad sa **rovno zrealizuje** a zásoby sa
  zmenia,
- nesmie → doklad sa **odovzdá vedúcemu** v stave *Potvrdený* a tovar sa
  rezervuje; zrealizuje ho kancelária.

## 14.9 Čo skener kontroluje

Kontroluje to server pri každom zápise, či kód prišiel z čítačky,
kamery alebo ručného zadania:

- tovar a regál musia existovať a nesmú byť vyradené,
- naskenovaný tovar musí byť na doklade – inak *Tovar X na doklade nie je*
  (s právom `scan.doc_items` sa pridá, kapitola 14.7),
- regál musí patriť vybranému skladu,
- **pri výdaji musí byť na naskenovanom regáli dosť tovaru** – inak
  *Na regáli A-01 je X len 3 ks. Naskenujte iný regál.* Započíta sa aj to,
  čo je z regála už naskenované na iných riadkoch toho istého dokladu,
- **blokovaná zásoba sa nevydáva** (karanténa, poškodené, pozastavené…).
  Skener ju do voľného množstva nepočíta a v hláške povie, koľko je
  blokované. Uvoľniť ju treba v kancelárii (*Sklad → Blokovaná zásoba*),
- tovar, ktorý si doklad sám rezervoval (potvrdená výdajka), sa počíta
  ako dostupný pre tento doklad – iným dokladom ho skener nedá,
- skladník musí mať právo na danú činnosť a zariadenie musí byť na
  sklade povolené.

\newpage

# 15. Zmena umiestnenia

Presun tovaru z regála na regál v troch krokoch:

1. **Naskenujte tovar alebo regál**, odkiaľ beriete. Ukáže sa zoznam
   zásob – pri tovare všetky regály, kde leží, pri regáli všetok tovar
   na ňom. Pri zásobe, z ktorej je časť odložená pre doklad, je oranžovo
   *voľné 4 · odložené 2*; pri blokovanej červeno *voľné 4 · blokované 6*.
2. **Ťuknite na zásobu** a zadajte množstvo (*Všetko voľné* doplní celé
   voľné množstvo).
3. **Naskenujte cieľový regál.** Pruh zoranžovie: *2 · Naskenujte
   CIEĽOVÝ regál pre 5 × SKR-10*.

Presun sa zapíše hneď ako pohyb a skener zostane na tom istom tovare
alebo regáli, aby sa dalo presúvať ďalej. *Začať odznova* zruší
rozrobený krok. Presúvať sa dá len voľné množstvo.

# 16. Kontrola

Kontrola nič nemení, len ukazuje:

- **naskenovaný regál** → čo na ňom leží, s množstvami, šaržami
  a odloženým či blokovaným množstvom aj s dôvodom (*blokované 6
  (karanténa)*),
- **naskenovaný tovar** → kde všade na sklade je, spolu, koľko je voľné
  a koľko blokované; pri každom regáli aj odložené a blokované množstvo.

Voľné = na sklade − odložené pre doklady − blokované. To isté ukazuje aj
klasický terminál (*Stav tovaru*, *Tovar na umiestnení*, *Presun*).

Je to najrýchlejší spôsob, ako zistiť, či čítačka správne číta štítok
a či kód patrí tomu tovaru, ktorý držíte v ruke.

\newpage

# 17. Inventúra v skeneri

## 17.1 Výber inventúry

Dlaždica *Inventúra* ukáže inventúry vybraného skladu, ktoré bežia
(stav *Otvorená* alebo *Počíta sa*). Slepé sú označené *· slepá*. Po
výbere je v hlavičke počet spočítaných položiek a pod ňou:

- tlačidlo **Postup: … · zmeniť** – prepína dva spôsoby počítania,
- tlačidlo **Prepočítanie rozdielov (N)**, ak vedúci poslal rozdiely na
  druhý počet (kapitola 17.6),
- dole **Spočítané – oprava** a **Iná inventúra**.

## 17.2 Postup regál → tovar

Klasický postup – regál po regáli:

1. **Naskenujte regál.** Ukáže sa, čo na ňom podľa systému má byť,
   a koľko z toho je už spočítané. Pri slepej inventúre sa systémový stav
   neukazuje.
2. **Naskenujte tovar** a zadajte, koľko ho na regáli je. Zápis prepíše
   predchádzajúci počet tej istej položky. Kód balenia sa pripočíta rovno.
3. Ťuknutím na položku v zozname sa dá zadať alebo opraviť bez skenu.

## 17.3 Postup tovar → počet → regál

Hodí sa, keď skladník drží tovar v ruke alebo počíta po kusoch:

1. **Naskenujte tovar** – skener sa opýta *koľko kusov?* (predvolené je
   balenie alebo 1).
2. **Naskenujte regál**, kde tovar leží. Pruh ukazuje, čo čaká:
   *2 · Naskenujte regál pre 5 ks × SKR-10 ✕*.
3. Množstvo sa na regáli **pripočíta** k už spočítanému – ten istý tovar
   sa dá zapisovať po častiach. Ak tam podľa systému nemá byť, zapíše sa
   ako nález.

Zvolený postup si skener pamätá.

## 17.4 Nález

Tovar, ktorý na regáli podľa systému nemá byť, sa zapíše ako **nález** –
nový riadok inventúry s poznámkou *nájdené navyše*. Skener hneď povie,
kde ho systém vedie. Pri uzavretí ho systém presunie z pôvodného regála –
ten netreba chodiť zapisovať nulou (kapitola 9.3).

## 17.5 Oprava spočítaného

*Spočítané – oprava* ukáže všetko spočítané v tejto inventúre, najnovšie
hore. Predvolene len vaše záznamy, tlačidlom sa prepne na všetky.
Hľadá sa podľa kódu, názvu, regálu alebo naskenovaním. Ťuknutím na záznam:

- *Opraviť množstvo* – prepíše počet,
- *Zrušiť spočítanie* – položka je znova nespočítaná; nález pridaný
  omylom sa zruší celý.

## 17.6 Prepočítanie rozdielov

Keď vedúci pošle rozdiely na prepočítanie (kapitola 9.4), objaví sa
oranžové tlačidlo **Prepočítanie rozdielov (N)**. Otvorí zoznam položiek
na druhý počet, zoradený podľa regálov:

1. Naskenujte regál (zoznam sa zúži naň) a potom tovar – alebo ťuknite
   na položku priamo.
2. Zadajte, koľko tovaru na regáli je. **Prvý počet ani systémový stav
   sa neukazujú** – druhý počet nemá byť ovplyvnený prvým.
3. Po zápise položka zo zoznamu zmizne. Keď je zoznam prázdny, vedúci
   môže inventúru uzavrieť.

Ak vedúci nastavil, že prepočítať musí **iný človek**, položky, ktoré
ste počítali vy, sú zosvetlené s textom *Počítali ste vy – prepočíta iný
skladník* a skener ich zápis odmietne. Aj na bežnej obrazovke inventúry
sú položky na prepočítanie žlté s textom *prepočítať*.

## 17.7 Rozsah inventúry

Cyklická inventúra (kapitola 32) má rozsah – zónu, regál, skupinu tovaru
alebo triedu ABC. Skener ho stráži:

- regál z inej zóny alebo regála skener odmietne
  (*Regál C-01 nepatrí do tejto inventúry*),
- tovar z inej skupiny alebo triedy sa nedá zapísať ani ako nález,
- pri inventúre celého skladu sa nález dá zapísať aj na prázdny regál.

\newpage

# 18. Nastavenia a diagnostika skenera

## 18.1 Nastavenia

Nastavenia sa otvoria tlačidlom *Nastavenia a diagnostika* pod menu,
z obrazovky *Zmena skladu* alebo z prihlasovacej obrazovky.

| Nastavenie | Aplikácia | Prehliadač | Čo robí |
|---|---|---|---|
| Adresa servera | áno | — | kam sa skener pripája |
| Systémové správy čítačky, názov údaja | áno | — | pre čítačky, ktoré neposielajú kód ako klávesnicu |
| Obrazovka nezhasína | áno | áno | počas práce displej nezhasne |
| Spúšť – hardvérové tlačidlo | áno | áno* | ktoré tlačidlo spúšťa skener (kapitola 13.9) |
| Režim kamery | áno | áno | stále / stále, ale číta po spúšti / len na spúšť / len kým držíte spúšť |
| Zvuky, hlasitosť, vibrácie | áno | áno | zvuk pri úspechu, upozornení a chybe; klik pri spúšti; *Vyskúšať zvuky* |
| Kamera v bubline | áno | áno | bublina na obrazovkách so skenovaním |
| Priehľadnosť kamery | áno | áno | posuvník 0–70 % |
| Celá obrazovka | áno | áno | skryje horný a dolný pruh (vrátia sa potiahnutím od okraja) |
| Skontrolovať aktualizáciu | áno | — | hneď pohľadá novú verziu |
| Odhlásiť sa | áno | v menu | ukončí prihlásenie skenera |

\* v prehliadači len tlačidlá, ktoré prehliadač dostane ako kláves.

V prehliadači je v *Nastaveniach* aj odkaz na stiahnutie aplikácie,
na klasický terminál a návrat bublinky kamery na pôvodné miesto.

## 18.2 Diagnostika

*Nastavenia → Diagnostika a nahlásenie problému*:

- **Spojenie so serverom** – za koľko milisekúnd server odpovedá (nad
  1,5 sekundy upozorní na pomalé spojenie), verzia systému, čas servera,
  kto je prihlásený, sklad, pod akým menom je zariadenie zaregistrované
  a ktoré činnosti smie. Ak zariadenie na sklad nesmie, povie prečo.
- **Skúška čítačky a kamery** – naskenujte ľubovoľný kód; ukáže sa presne
  to, čo skener prijal, počet znakov a skryté znaky ako `<13>`.
- **Zariadenie** – verzia aplikácie, model a verzia Androidu alebo
  prehliadač, rozmer obrazovky, ako sa čítajú kódy kamerou, počet
  záznamov v denníku.

## 18.3 Nahlásiť problém

Tlačidlo *Nahlásiť problém* otvorí okno na popis („pri výdaji PR26-0012
nejde naskenovať regál A-03…"). Po odoslaní dostane správca:

- popis od skladníka,
- údaje o zariadení,
- **denník posledných 150 krokov** skenera – obrazovky, skeny, odpovede
  servera s časom a chybové hlásenia. Heslá sa do denníka nezapisujú.

Hlásenia sú v systéme v *Číselníky → Skenery → Hlásenia problémov zo
skenerov* (kapitola 21.8). Odoslať sa dá aj zo zablokovaného zariadenia.

\newpage

# ČASŤ IV — SPRÁVA A ÚDRŽBA

# 19. Nastavenia (config.php)

Všetky nastavenia sú v jedinom súbore `config.php` v koreni projektu.

## 19.1 Databáza

```php
'db' => [
    'host'    => 'localhost',
    'name'    => 'wms',
    'user'    => 'wms',
    'pass'    => 'heslo',
    'charset' => 'utf8mb4',
],
```

## 19.2 Aplikácia

```php
'app' => [
    'name'            => 'WMS',   // len predvolený – názov a logo sa nastavujú v aplikácii
    'debug'           => false,   // v prevádzke vždy false
    'rows_per_page'   => 50,
    'session_timeout' => 3600 * 8,
    'allow_register'  => true,
],
```

> `debug => true` vypisuje podrobnosti o chybách vrátane ciest k súborom.
> V prevádzke ho nechajte vypnutý; zapnite ho len na chvíľu pri hľadaní chyby.

## 19.3 Odosielanie pošty (SMTP)

```php
'smtp' => [
    'host'        => 'mail.poskytovatel.sk',
    'port'        => 587,              // 587 = STARTTLS, 465 = SSL
    'encryption'  => 'STARTTLS',       // 'STARTTLS' | 'ssl' | ''
    'username'    => 'postmaster@firma.sk',
    'password'    => 'heslo',
    'from_email'  => 'postmaster@firma.sk',
    'from_name'   => 'WMS',
    'timeout'     => 15,
    'verify_peer' => true,
],
```

Keď je `host` prázdny, použije sa funkcia `mail()` zo servera podľa sekcie
`mail` nižšie. SMTP je spoľahlivejšie – správy menej často končia
v nevyžiadanej pošte.

**Overenie nastavenia:**

```bash
php tools/test_mail.php vasa@adresa.sk
php tools/test_mail.php vasa@adresa.sk --debug   # vypíše komunikáciu
```

## 19.4 Obnova hesla

```php
'reset' => [
    'enabled'      => true,
    'ttl_minutes'  => 60,   // ako dlho platí odkaz z e-mailu
    'max_per_hour' => 5,    // koľko žiadostí z jednej IP za hodinu
],
```

## 19.5 Zálohovanie a audit

```php
'backup' => [
    'dir'       => __DIR__ . '/storage/backups',
    'keep'      => 14,
    'mysqldump' => 'mysqldump',
],
'audit' => [
    'keep_months'            => 24,
    'anonymize_after_months' => 6,
    'archive_dir'            => __DIR__ . '/storage/archives',
],
```

## 19.6 Aktualizácia systému

```php
'update' => [
    'repo'   => 'richardgogola12/wms-hu-',   // vlastník/repozitár na GitHube
    'branch' => 'main',
    'token'  => '',                          // len pre súkromný repozitár
],
```

Z tohto repozitára berie novú verziu *Aktualizácia systému* (kapitola 2.2)
a z jeho vydaní aj aplikácia pre Android (kapitola 21.10).

## 19.7 Prevádzkovateľ a právne stránky

```php
'legal' => [
    'operator' => 'Vaša firma s.r.o.',
    'address'  => 'Ulica 1, 945 01 Komárno',
    'ico'      => '12345678',
    'email'    => 'gdpr@firma.sk',   // kontakt pre otázky k osobným údajom
    'phone'    => '',
],
```

Údaje sa zobrazia na stránkach *Ochrana osobných údajov*, *Cookies*
a *Podmienky používania* (kapitola 20.6). Keď sú prázdne, použijú sa
údaje prvej spoločnosti v systéme.

## 19.8 Adresa a HTTPS

```php
'app' => [
    'base_url'    => 'https://rgogola-wms.eu/wms',
    'force_https' => true,
    // …
],
```

`base_url` sa používa v e-mailoch (obnova hesla). Bez neho by sa odkaz
skladal z hlavičky, ktorú vie podvrhnúť ktokoľvek. `force_https`
presmeruje nešifrované spojenie na HTTPS – kamera v skeneri v prehliadači
bez HTTPS nefunguje.

\newpage

# 20. Heslá, zariadenia a osobné údaje

## 20.1 Zabudnuté heslo – ako to funguje

1. Používateľ klikne na *Zabudli ste heslo?* a zadá meno alebo e-mail.
2. Systém vytvorí jednorazový token a pošle odkaz na e-mail z karty používateľa.
3. Na odkaze si nastaví nové heslo (aspoň 8 znakov, písmeno aj číslica).
4. Token sa znehodnotí a ostatné nevyužité odkazy toho istého používateľa
   prestanú platiť.

## 20.2 Bezpečnostné zásady

| Zásada | Prečo |
|---|---|
| V databáze je len **odtlačok** tokenu | kto sa dostane k databáze, heslo neobnoví |
| Token platí **60 minút** a použije sa **raz** | ukradnutý e-mail má krátke okno |
| Odpoveď **neprezradí**, či účet existuje | inak by sa formulár dal zneužiť na zisťovanie adries |
| **5 žiadostí z IP za hodinu** | ochrana pred zahltením schránky |
| Zrušený účet odkaz nedostane | bývalý zamestnanec sa nevráti |

> Formulár odpovedá rovnako pre existujúci aj neexistujúci účet – vrátane
> rovnakého oneskorenia, aby sa existencia nedala odvodiť ani z rýchlosti
> odpovede.

## 20.3 Keď e-mail nepríde

1. Overte odosielanie: `php tools/test_mail.php vasa@adresa.sk --debug`
2. Skontrolujte, či má používateľ v systéme vyplnený e-mail.
3. Pozrite do priečinka s nevyžiadanou poštou.
4. Pozrite chybový log servera – dôvod zlyhania sa doň zapisuje.

Správca môže heslo vždy nastaviť priamo v *Správe používateľov*.

## 20.4 Prihlásené zariadenia

*Môj profil → Prihlásené zariadenia* ukáže každé zariadenie, kde ste
prihlásení – počítač, prehliadač, skener – s časom posledného použitia
a adresou. Pri každom je tlačidlo na odhlásenie a hore *Odhlásiť všade
inde*, ktoré nechá prihlásené len to zariadenie, pri ktorom sedíte.

- **Zmena hesla** odhlási všetky ostatné zariadenia samo.
- Správca v *Používateľoch* môže odhlásiť človeka zo všetkých zariadení
  naraz – napríklad pri strate čítačky.
- Skener zostane prihlásený, kým sa neodhlási, ale po 30 dňoch bez
  použitia prihlásenie vyprší.

### Kto je prihlásený (správca)

*Správa systému → Kto je prihlásený* (právo *Používatelia* –
`admin.users`) ukáže prihlásenia **všetkých používateľov spoločnosti**
(správca systému vidí všetky spoločnosti):

| Stĺpec | Čo ukazuje |
|---|---|
| Stav | zelené *teraz pracuje* (stránka či aplikácia je otvorená), *pred 12 min*, *pred 3 h* |
| Používateľ | meno a prihlasovacie meno |
| Zariadenie | *Počítač* (prehliadač a systém), *Skener v prehliadači*, *Aplikácia Skener 1.0.120* s menom zariadenia a skladu zo stránky Skenery |
| IP adresa, prihlásený od, naposledy | odkiaľ a kedy |

Hore sú počty: koľko ľudí a zariadení je práve aktívnych a koľko
z toho sú skenery. Predvolene sa ukazuje posledných 8 hodín, tlačidlom
*Všetky (30 dní)* aj staršie. Tlačidlo **Odhlásiť** odhlási jedno
zariadenie (zapíše sa do auditu) – používateľ sa bude musieť prihlásiť
znova.

## 20.5 Osobné údaje (GDPR)

| Kto | Kde | Čo |
|---|---|---|
| každý používateľ | *Môj profil → Moje osobné údaje* | stiahne si všetko, čo o ňom systém vedie (súbor JSON) |
| správca | *Používatelia → riadok → osobné údaje* | export údajov používateľa |
| správca | *Používatelia → riadok → anonymizovať* | nahradí meno, prihlasovacie meno a e-mail, vymaže telefón, zablokuje účet a z auditu vymaže IP a prehliadač; doklady a záznamy o práci zostanú, len bez mena |
| správca | *Partneri → partner* | export a anonymizácia kontaktu partnera (kontaktná osoba, e-mail, telefón, adresa doručenia); doklady zostanú |

Anonymizácia sa nedá vrátiť, preto sa pred ňou musí opísať prihlasovacie
meno. Posledný aktívny správca systému sa anonymizovať nedá. Každý export
aj anonymizácia sa zapíšu do auditu.

Auditný denník po šiestich mesiacoch zabudne IP adresy a prehliadač
(`audit.anonymize_after_months`, kapitola 19.5).

## 20.6 Právne stránky a cookies

Na spodku stromu vľavo, na prihlasovacej obrazovke aj na právnych
stránkach sú odkazy *Ochrana osobných údajov*, *Cookies* a *Podmienky
používania* (`public/legal.php`). Prevádzkovateľ sa nastavuje
v `config.php` (kapitola 19.7).

Systém používa **len nevyhnutné cookies** – prihlásenie s ochranou
formulárov, značku, že ste lištu o cookies videli, technickú značku pri
prechode na HTTPS a pri skeneri v prehliadači náhodné číslo zariadenia.
Takéto cookies podľa zákona o elektronických komunikáciách nevyžadujú
súhlas; lišta pri prvej návšteve o nich len informuje. Reklamné,
analytické ani sledovacie cookies systém nemá a nenačítava nič od tretích
strán (písma, knižnice – všetko je na vlastnom serveri).

## 20.7 Ochrana systému

Systém je postavený tak, aby sa k nemu nikto zvonka nedostal a aby
osobné údaje a heslá neodišli:

| Ochrana | Čo robí |
|---|---|
| heslá | ukladajú sa len ako odtlačok (`password_hash`), nikdy čitateľne |
| blokovanie | účtu po 10 a IP adresy po 25 neúspešných pokusoch za 15 minút |
| formuláre | každý zápis nesie jednorazový bezpečnostný token (CSRF) |
| prihlásenie | cookie sa nedá čítať skriptom, posiela sa len cez HTTPS a nie na cudzie stránky |
| prehliadač | hlavičky zakazujú vloženie systému do cudzej stránky, načítanie skriptov odinakiaľ a prístup ku kamere cudzím stránkam |
| skener | prihlasuje sa vlastným kľúčom, ktorý sa dá odvolať; každý zápis overí právo, sklad a zariadenie |
| priečinky | `src/`, `config.php`, `storage/` a ostatné sú pre web zamknuté |
| chyby | podrobnosti chyby sa ukazujú len pri `debug => true`; inak sa zapíšu do *Chýb aplikácie* |
| SQL | každý dotaz s parametrami; názvy stĺpcov na triedenie a filtre len zo zoznamu – vložený text sa nikdy nestane príkazom |
| vstupy | čísla sa kontrolujú na serveri (aj „1e999" či záporné množstvo), texty sa pri výpise vždy escapujú |
| bez JavaScriptu | všetky pravidlá (práva, limit množstva, blokovaná zásoba, sklad, licencia) platia na serveri – vypnutý JavaScript ani upravený prehliadač ich neobíde |
| práva | načítajú sa pri každej požiadavke; deaktivácia, zmena roly či odobratie správcu platí okamžite |
| prílohy | len povolené prípony, uložené pod náhodným menom mimo webu, sťahujú sa vždy ako súbor (nespustia sa v prehliadači) |
| inštalácia | dokončí ju len ten, kto ju začal (alebo zadá heslo k databáze); po založení správcu sa natrvalo vypne |
| licencia | kód je digitálne podpísaný; okamžitú zmenu z portálu systém prijme len s platným podpisom, pre túto inštaláciu a čerstvú (10 min) |
| aplikácia Android | len šifrované spojenie (HTTPS), token zašifrovaný kľúčom v Android Keystore, nič sa nezálohuje do cloudu, pri zmene servera sa token zahodí, obrázky zo servera sa načítajú zmenšené |

Automatický test bezpečnosti výpisov: `WMS_SMOKE_XSS=1 php tools/smoke_app.php`
(a `tools/smoke_scan.php`) – do všetkých textov vloží útočný kód a overí,
že ho žiadna obrazovka nevypíše bez escapovania.

**Veľké objemy dát (desaťtisíce kariet, lokácií, pohybov):** zoznamy
sa stránkujú na serveri, tovar sa vo formulároch (doklad, objednávka
odberateľa, paleta) hľadá na serveri – do stránky sa nenačítava celý
katalóg; sklad s viac ako 300 lokáciami má v riadkoch dokladu
vyhľadávací výber lokácie namiesto celého zoznamu. Export do Excelu sa
skladá po riadkoch do dočasného súboru (100 000 riadkov zaberie menej
než 1 MB pamäte), export pohybov a dokladov má strop 50 000 riadkov,
kariet 200 000.

**Tlačidlo zapínania ako spúšť:** Android tlačidlo na zamknutie
obrazovky aplikáciám neposiela – nedá sa nastaviť ako spúšť. Aplikácia to
pri pokuse rozpozná a vysvetlí; použite tlačidlo hlasitosti alebo bočné
tlačidlo.

**Bez internetu (lokálny server v sklade):** systém nepotrebuje internet
na nič, čo robí každý deň. Všetky knižnice (Bootstrap, ikony, písmo,
čítačka kódov v prehliadači) sú na vlastnom serveri, aplikácia pre
Android číta kódy vlastným modelom v telefóne. Licencia sa overuje
offline (podpis). Internet treba len na: aktualizáciu systému z GitHubu,
hlásenie licenčnému portálu (bez neho platí licencia ďalej) a stiahnutie
novej verzie aplikácie. Aplikáciu si server **uloží k sebe** (*Sklad →
Skenery → Stiahnuť najnovšiu na server*; keď je internet, robí to sám
dvakrát denne) – telefóny ju potom inštalujú a aktualizujú zo servera
aj bez internetu.

**Server v sklade s vlastným certifikátom (XAMPP, lokálna sieť):**
aplikácia pre Android nepovolí nešifrované `http://`, ale server
s vlastným (self-signed) certifikátom pridať vie:

1. V aplikácii zadajte adresu, napr. `https://192.168.0.14/scan/`, a
   prihláste sa.
2. Aplikácia zistí, že certifikátu telefón neverí, a ukáže jeho
   **odtlačok SHA-256** (meno ani heslo sa pritom neposielajú).
3. Na počítači otvorte *Sklad → Skenery* – dole je *Odtlačok certifikátu
   tohto servera*. Ak sa zhoduje, v aplikácii potvrďte *Odtlačok sedí –
   dôverovať*.

Odvtedy aplikácia verí **len tomuto certifikátu** tohto servera. Keby sa
niekto v sieti vydával za server, mal by iný certifikát a spojenie sa
odmietne. Keď sa certifikát na serveri vymení, aplikácia sa spýta znova.
Druhá možnosť: firemný certifikát nainštalovaný do zariadení (Nastavenia
→ Zabezpečenie → Šifrovanie a poverenia → Inštalovať certifikát).

\newpage

# 21. Údržba a poistky

## 21.1 Zálohovanie

```bash
php tools/backup.php           # vytvorí zálohu
php tools/backup.php --list    # zoznam existujúcich
php tools/backup.php --check   # overí, že posledná nie je staršia než 36 h
```

Do cronu denne v noci:

```
30 2 * * * php /cesta/wms/tools/backup.php
```

Heslo sa odovzdáva cez premennú prostredia, takže sa neobjaví v zozname
procesov. Staršie zálohy sa automaticky mažú podľa `backup.keep`.

**Obnova** (prepíše celú databázu):

```bash
gunzip < storage/backups/wms_2026-10-06_0230.sql.gz | mysql -u root -p wms
```

## 21.2 Kontrola integrity

*Správa → Kontrola integrity* alebo `php tools/check_integrity.php`.

Prepočíta stav zásob z histórie pohybov a porovná so skladovými kartami.
Overuje šesť vecí: zásoby vs. pohyby, súčty dokladov, záporné zásoby,
rezervácie, plnenie objednávok a osirené záznamy.

Kontrola **iba číta**. Tlačidlo *Opraviť opraviteľné* prepočíta stav
z pohybov (história je zdroj pravdy). Záporné zásoby a osirené záznamy
neopravuje – môžu mať legitímnu príčinu, ktorú treba najprv objasniť.

Vhodné do cronu týždenne: `0 3 * * 1`.

## 21.3 Archivácia auditu

Denník rastie donekonečna; pri desiatkach tisíc pohybov mesačne to za rok
znamená milióny riadkov.

```bash
php tools/archive_audit.php --dry-run    # ukáže, čoho sa to týka
php tools/archive_audit.php              # archivuje do CSV.gz a zmaže z DB
php tools/archive_audit.php --anonymize  # len zbaví staré záznamy IP
```

> **Poistka:** mazanie sa spustí len vtedy, keď počet zapísaných záznamov
> presne sedí s počtom nájdených. Ak zápis archívu zlyhá, v databáze
> zostane všetko.

## 21.4 Upozornenie na podlimitné zásoby

```bash
php tools/notify_lowstock.php --test     # suchý beh
php tools/notify_lowstock.php            # odošle e-mail
```

Do cronu napríklad každý pondelok ráno: `0 7 * * 1`.

## 21.5 Testovacia sada

```bash
php tools/selftest.php
```

Vytvorí dočasnú testovaciu spoločnosť, prebehne v nej 19 skupín scenárov
proti skutočnej databáze a po sebe upratá. Overuje veci, ktoré statická
analýza nevidí: či vážená cena vychádza, či sa výdaj nad stav odmietne,
či storno vráti presne to, čo odobralo.

> Testy pracujú výhradne vo vlastnej dočasnej spoločnosti. Napriek tomu
> ich púšťajte radšej na testovacej kópii databázy. Návratový kód 1 pri
> zlyhaní ich umožňuje zapojiť do nasadzovania.

## 21.6 Dymový test skenera a terminálu

```bash
php tools/smoke_scan.php
```

**Databázu nepotrebuje.** Urobí si dočasnú kópiu projektu, v ktorej
nahradí vrstvu databázy náhradou vracajúcou vymyslené riadky, a potom
vykreslí každú obrazovku klasického terminálu a spustí každú akciu –
príjem, výdaj, zmenu umiestnenia, kontrolu aj celú inventúru. Rozhranie,
s ktorým hovorí skener (`scan/api.php`), používa tie isté funkcie.

Odhalí to, čo kontrola zdrojového kódu nevidí: preklep v názve stĺpca,
chýbajúcu premennú, volanie neexistujúcej funkcie. Beží za pár sekúnd,
takže sa oplatí spustiť po každej úprave terminálu – ešte pred tým, než
sa systém nahrá na server.

## 21.7 Skenery – limit, zariadenia a práva

**Zariadenia a limit.** *Číselníky → Skenery* ukáže pre každý sklad,
ktoré zariadenia na ňom pracujú: názov, druh (aplikácia / prehliadač),
model, verzia, kedy a kto naposledy. Zariadenie sa zaregistruje samo pri
prvom prihlásení na sklad.

| Úkon | Čo urobí |
|---|---|
| *Najviac* (limit) | koľko zariadení smie sklad mať; prázdne = bez obmedzenia |
| premenovať | napr. „Čítačka 3 – rampa" namiesto modelu |
| *Zablokovať* | zariadenie sa na sklad nedostane, kým ho neodblokujete |
| *Odstrániť* | uvoľní miesto; pri ďalšom prihlásení sa zaregistruje znova, ak je voľno |

**Čo smie kto v skeneri robiť** sa nastavuje v *Správa systému →
Používatelia* tlačidlom s čiarovým kódom pri používateľovi:

| Právo | Dlaždica / činnosť | Predvolené podľa roly |
|---|---|---|
| **Príjem** | príjemky, vratky od odberateľov | kto vidí príjemky alebo vratky |
| **Výdaj** | výdajky, vratky dodávateľom | kto vidí výdajky |
| **Zmena umiestnenia** | presun tovaru | kto smie upravovať prevodky |
| **Kontrola** | čo je kde | kto vidí zásoby |
| **Inventúra** | počítanie (len keď beží) | kto smie upravovať inventúru |
| **Ručné zadanie** | ⌨ – zadanie bez skenovania | každý |

*Podľa roly* znamená, že skener sa riadi rolou v systéme. Keď správca
zaškrtne práva ručne, platí presne to, čo zaškrtol.

## 21.8 Hlásenia problémov zo skenerov

Na spodku stránky *Číselníky → Skenery* sú **Hlásenia problémov zo
skenerov** – posledných 30, najnovšie hore. Pri každom je čas, kto ho
poslal a popis; po rozbalení údaje o zariadení a denník posledných krokov
skenera (obrazovky, skeny, odpovede servera s časom a chyby).

Hlásenia sa ukladajú do `storage/scan_reports/` (z webu nedostupné)
a odoslanie sa zapíše do auditu. Vyriešené hlásenie správca vymaže
tlačidlom *Vymazať*.

## 21.9 Vymazanie a reset dát skladu

*Správa systému → Vymazanie a reset dát* (právo **Vymazanie a reset dát
skladu**, predvolene len rola *Administrátor*). Hodí sa po skúšobnej
prevádzke, pred ostrým štartom alebo pri novom začiatku skladu.

Najprv vyberiete sklad – ukáže sa, čo na ňom je (zásoby, hodnota,
doklady, pohyby, inventúry, objednávky, lokácie, skenery). Potom
zaškrtnete, čo sa má urobiť:

| Voľba | Čo urobí |
|---|---|
| **Vynulovať zásoby** | celý stav sa odpíše dokladom inventúrneho manka; doklady a história zostanú |
| **Vymazať doklady, pohyby a zásoby** | čistý štart – zmažú sa doklady skladu (aj prevodky z neho a doň), pohyby, zásoby, FIFO vrstvy, sériové čísla, blokácie, palety, vlny, zásielky a reklamácie skladu |
| **Vymazať inventúry** | všetky inventúry skladu s položkami |
| **Vymazať objednávky** | objednávky na tento sklad |
| **Vymazať lokácie** | regály bez zásoby a bez pohybov; pri tovare sa zruší predvolená lokácia |
| **Vymazať zariadenia skenerov** | zaregistrované čítačky – pri ďalšom prihlásení sa zaregistrujú znova |
| **Vymazať skladové karty** *(celá spoločnosť)* | karty tovaru bez histórie na žiadnom sklade – aj s EAN, cenami, cenníkmi a prepočtami |
| **Deaktivovať zvyšné použité karty** *(celá spoločnosť)* | karty s históriou sa skryjú z ponúk, história zostane |
| **Vymazať kategórie tovaru** *(celá spoločnosť)* | všetky kategórie aj podkategórie; karty, ktoré zostanú, budú bez kategórie |

Keď chcete začať úplne načisto aj s kartami, zaškrtnite naraz *Vymazať
doklady, pohyby a zásoby*, *inventúry*, *objednávky* a *Vymazať skladové
karty* – karty uvoľnené z tohto skladu sa zmažú v tom istom kroku. Pri
viacerých skladoch to urobte postupne pre každý sklad; karta sa zmaže,
až keď ju nepoužíva žiadny.

Na potvrdenie treba **opísať kód skladu** a zaškrtnúť, že rozumiete
následkom. Počty v náhľade ukazujú aj, koľko kariet je bez histórie.
Potom:

1. uloží sa **záloha celej databázy** (`storage/backups/databaza_reset-…`;
   správca systému ju stiahne v *Aktualizácii systému*),
2. vybrané kroky prebehnú v jednej transakcii – buď všetko, alebo nič,
3. do auditu sa zapíše, kto, kedy a koľko čoho vymazal.

*Vynulovať zásoby* nejde, kým je časť zásoby odložená pre potvrdené
doklady alebo blokovaná – systém povie, ktoré doklady to sú. Partneri,
používatelia a nastavenia sa nikdy nemažú; karty tovaru a kategórie len
vtedy, keď zvolíte *Vymazať skladové karty* alebo *Vymazať kategórie
tovaru*.

## 21.10 Aplikácia pre Android – zostavenie a vydanie

Zdroj aplikácie je v priečinku `android/` v repozitári. Na server sa
nekopíruje.

- Po každej zmene v `android/` ju **GitHub Actions** zostaví sami
  (`.github/workflows/android.yml`), podpíšu a zverejnia ako vydanie
  `android-v<číslo>` so súborom `wms-skener.apk`.
- Server si najnovšie vydanie zisťuje sám (`scan/app.php`, pamätá si ho
  15 minút) a ponúka ho aplikáciám aj na stránke *Skenery*.
- Aplikácie sa aktualizujú samy (kapitola 13.3).

> **Podpisový kľúč sa nesmie zmeniť.** Android nainštaluje aktualizáciu len
> vtedy, keď je podpísaná tým istým kľúčom ako nainštalovaná aplikácia.
> Kľúč je uložený v repozitári (`android/keystore/`). Keby sa zmenil,
> všetky zariadenia by museli aplikáciu odinštalovať a nainštalovať
> znova. Repozitár je verejný, preto kľúč neslúži ako tajomstvo – len
> zaručuje, že aktualizácia pochádza z tej istej zostavy.

## 21.11 Licencia, moduly, názov a logo

*Správa systému → Licencia a značka* (právo *Licencia, názov a logo
systému* – `admin.license`, predvolene rola Administrátor).

### Moduly

Systém je rozdelený na moduly. Licencia určuje, ktoré sú zapnuté.
Modul, ktorý licencia neobsahuje, nemá nikto – zmizne z menu, jeho
stránky sú zakázané a skener ho neponúkne (ani správcovi).

| Modul | Čo obsahuje | Práva |
|---|---|---|
| **Základ** (vždy) | číselníky, príjem, výdaj, prevodky, stav skladu, pohyby, lokácie, import, používatelia a roly, správa | všetko ostatné |
| **Skener** | aplikácia pre Android, skener v prehliadači, klasický terminál | `scan.*`, činnosti skenera |
| **Inventúra** | inventúry, prepočítanie rozdielov, inventúra v skeneri | `inventory.*` |
| **Nákup** | objednávky u dodávateľa, návrh objednávky | `order.*` |
| **Predaj** | odberateľské objednávky, rezervácie | `sales.*` |
| **Expedícia** | zásielky, prepravcovia, vlny, palety a SSCC | `shipment.*`, `wave.*`, `pallet.*` |
| **Kvalita** | reklamácie, blokovaná zásoba, sériové čísla | `claim.*`, `stock.block`, `serial.view` |
| **Súpravy** | kompletizácia a rozobratie | `kit.edit` |
| **Cenníky a meny** | cenové hladiny, meny a kurzy | `price.view/edit`, `currency.*` |
| **Prehľady** | analýzy, obrátkovosť, ležiaky, ABC | `report.view` |
| **Účtovníctvo** | export do účtovníctva | `export.accounting` |

### Licencia

Licenčný kód vydáva predajca (licenčný portál) a je v PDF potvrdení
o predaji licencie. Vložte celý kód do poľa *Zadať licenčný kód* a zvoľte
*Aktivovať licenciu*. Kód je digitálne podpísaný – systém ho overí **bez
internetu** a zmeniť v ňom čokoľvek sa nedá.

Licencia obsahuje: číslo, zákazníka, moduly, **limity** (aktívni
používatelia, skenery, aktívne sklady, spoločnosti), **platnosť** (dátum
alebo trvalá) a prípadne **doménu**, na ktorej smie systém bežať.

- **Používatelia a skenery = súčasne pracujúci ľudia.** Licencia ráta
  človeka, nie zariadenie ani účet: kto je prihlásený na troch
  počítačoch, zaberá jedno miesto; skener (aplikácia aj skener
  v prehliadači) má vlastný počet. Účtov aj zariadení môže byť
  koľkokoľvek. Keď sú miesta plné, ďalší sa neprihlási a dozvie sa, kto
  práve pracuje. Otvorená stránka aj aplikácia každú minútu pošle
  znamenie; po zatvorení prehliadača či aplikácie sa miesto uvoľní do
  3 minút (aplikácia tlačidlom Späť z hlavnej obrazovky hneď) a skener
  sa po 30 minútach bez znamenia odhlási. Správca systému sa prihlási
  vždy.
- **Sklady a spoločnosti** sa strážia pri pridávaní – keď je limit plný,
  systém to povie a nič nepridá.
- **Moduly a roly spolupracujú:** právo z modulu, ktorý licencia nemá,
  nedovolí nič nikomu (ani správcovi). V *Rolách* je pri ňom značka
  *nie je v licencii*. Položky menu takého modulu sa skryjú a pri
  priamom otvorení stránky sa ukáže „Nie je v licencii" – na rozdiel od
  „Vaša rola nemá právo …", keď chýba právo roly.
- **Skúšobný režim:** bez licencie beží systém 5 dní so všetkými modulmi
  (limity 5 používateľov, 3 skenery, 2 sklady, 1 spoločnosť).
- **Koniec platnosti:** 30 dní vopred upozornenie, po skončení ešte
  **14 dní lehota** s upozornením, potom sa systém zastaví na stránke
  licencie (ostatní používatelia uvidia „Licencia systému neplatí").
  Skener sa zastaví tiež.
- **ID inštalácie** (na stránke licencie) pošlite predajcovi pri
  objednávke – podľa neho vie, ktorá inštalácia je vaša.

### Online hlásenie

Ak má server prístup na internet, **každých 5 minút** sa nahlási licenčnému
portálu predajcu (číslo licencie, ID inštalácie, doména, verzia, počty
používateľov, skenerov, skladov a spoločností). Hlásenie odosiela aj
skener (inštalácia, kde sa pracuje len skenermi, sa hlási tiež) – vždy až
po odoslaní odpovede, takže práca sa nespomalí. Portál vráti podpísanú
odpoveď:

- **zmenená, obnovená alebo rozšírená licencia** sa nainštaluje sama,
- **zrušená licencia** (napr. neuhradená) – systém ukáže upozornenie a po
  7 dňoch sa zastaví.

**Štatistika používania:** s hlásením idú aj **počty**, aby predajca videl,
či sa systém naozaj používa. Keď sa niečo udeje (sken, zobrazenie stránky,
zaúčtovanie, prihlásenie), počty idú **hneď** – najviac raz za 10 sekúnd;
inak hlásenie chodí každých 5 minút. Keď portál neodpovedá, systém to
skúsi znova až o 5 minút, aby nedostupný portál nebrzdil prácu.

| Čo sa posiela | Príklad |
|---|---|
| zobrazené stránky webu | 12 |
| požiadavky skenera – aplikácia / webový skener | 30 / 4 |
| skeny (vychystanie, kontrola, presun, inventúra, hľadanie) | 17 |
| prihlásenia na PC / do skenera | 1 / 2 |
| zaúčtované doklady | 3 |
| práve pracujúce skenery – aplikácia / web | 2 / 1 |
| počet aktívnych kariet tovaru | 129 |

**Neposielajú sa** mená ani prihlasovacie mená, e-maily, kódy či názvy
tovaru, množstvá, ceny, partneri, obsah dokladov, IP adresy zariadení ani
nič iné, čo by identifikovalo ľudí alebo obchod. Počítadlá sú v tabuľke
`usage_counters` (len kľúč a číslo) a po odoslaní sa vynulujú; keď portál
nie je dostupný, pošlú sa pri ďalšom hlásení. Bez portálu (bez internetu)
sa nič neodosiela.

**Okamžitá zmena:** keď predajca licenciu v portáli zmení alebo zruší,
portál ju pošle na server hneď (adresa `…/license_push.php`, ktorú
server portálu oznámil pri hlásení). Správa je podpísaná kľúčom
predajcu, platí len pre túto inštaláciu a len 10 minút – podvrhnutú
server odmietne. Ak server nie je z internetu dostupný (beží len v
sklade), zmena príde pri najbližšom hodinovom hlásení.

Bez internetu sa nič nedeje – licencia platí ďalej podľa kódu. Ručne sa
dá nahlásiť tlačidlom *Nahlásiť sa portálu teraz*.

### Keď skener nepustí – presné hlásenie

Skener (aplikácia aj prehliadač) vždy povie jeden konkrétny dôvod,
v poradí, v akom ho treba riešiť:

| Nadpis | Čo robiť |
|---|---|
| Licencia systému neplatí | vypršala, zrušená, iná doména – správca licencie |
| Licencia neobsahuje skener | dokúpiť modul Skener |
| Nemáte pridelený sklad | Používatelia → Sklady |
| Zariadenie je zablokované | Sklad → Skenery – odblokovať |
| Sklad má obsadené všetky skenery | limit skladu – uvoľniť alebo zvýšiť |
| Všetky miesta v skeneri sú obsadené | počkať, kým niekto zatvorí skener (do 3 minút), alebo rozšíriť licenciu |
| Žiadna povolená činnosť | povie, či chýba nastavenie skenera používateľa alebo právo roly (s názvom práva) |

Práva sa overujú pri **každej** požiadavke – na webe, v skeneri
v prehliadači aj v aplikácii. Zmena roly, práv, deaktivácia účtu či
odobratie správcu platí okamžite, nie až po odhlásení.

### Názov a logo

V paneli *Názov a logo systému* nastavíte **názov** (predvolene „WMS")
a **logo** (PNG, JPG, WEBP alebo SVG do 300 kB, najlepšie štvorcové).
Ukazujú sa v hlavičke, na prihlásení, v záložke prehliadača, na
tlačových dokladoch, v skeneri v prehliadači aj v aplikácii pre Android
(tá si ich stiahne zo servera). Nastavujú sa aj pri inštalácii. Sú
v databáze, takže ich aktualizácia neprepíše a sú v zálohe.

\newpage

# 22. Riešenie problémov

## 22.1 Biela stránka alebo chyba 500

Najčastejšia príčina po ručnom nasadení novej verzie je **novší kód nad
starou databázou**. Aplikácia to rozpozná a povie, že databázu treba
dorovnať – spustite `install/wms.sql` (kapitola 2.3) alebo použite
*Aktualizáciu systému*, ktorá to urobí sama.

```bash
php tools/check_db.php
```

Ak zoznam nepomôže, zapnite `'debug' => true` v `config.php` a pozrite
podrobný výpis. Plný záznam chyby sa vždy zapisuje do chybového logu servera
(`/var/log/apache2/error.log` alebo `/var/log/nginx/error.log`).

## 22.2 Chyba „headers already sent"

Znamená, že sa niečo vypísalo pred presmerovaním. Najčastejšie medzera
alebo prázdny riadok za `?>` na konci súboru.

## 22.3 Nesedí stav zásob

```bash
php tools/check_integrity.php
```

Nástroj prepočíta zásoby z histórie pohybov. Ak sa líšia, ukáže, kde.
Pred opravou spravte zálohu.

## 22.4 Skener nevidí doklad

- je doklad v stave *Rozpracovaný* alebo *Potvrdený*? Zrealizovaný už nie je úloha
- patrí doklad **vybranému skladu**? Skener ukazuje len doklady svojho skladu
- má skladník **prístup na ten sklad**? Overte v *Správe používateľov*
- je to správny typ? Vratky sú pod tlačidlom *Vratky od odberateľov* / *Vratky dodávateľom*
- vybavuje ho kolega? Doklad má oranžový okraj a skener ponúkne *Prevziať*

## 22.5 Nedá sa vydať tovar

Hláška *Zásoba je rezervovaná* znamená, že kusy patria inému potvrdenému
dokladu. Buď ten doklad zrealizujte, alebo ho vráťte do rozpracovania –
tým sa rezervácia uvoľní.

## 22.6 E-mail sa neodosiela

```bash
php tools/test_mail.php vasa@adresa.sk --debug
```

Výpis komunikácie so serverom ukáže, kde to zlyhalo. Najčastejšie príčiny:
nesprávny port k šifrovaniu (587 patrí k STARTTLS, 465 k ssl), menom býva
celá e-mailová adresa, alebo hosting blokuje odchádzajúci port.

## 22.7 Skener: „nemá prístup" alebo „všetky sú obsadené"

Sklad má limit skenerov a je plný, alebo je zariadenie zablokované.
V *Číselníky → Skenery* odstráňte zariadenie, ktoré sa už nepoužíva,
zvýšte limit, alebo zariadenie odblokujte. Skladník medzitým môže
v skeneri zvoliť *Zmeniť sklad*.

## 22.8 Skener: chýba dlaždica alebo tlačidlo ⌨

Skener ukazuje len činnosti, ktoré skladník smie (kapitola 21.7).
*Inventúra* sa ukáže, len keď na vybranom sklade nejaká beží. Tlačidlo ⌨
chýba, keď je vypnuté právo *Ručné zadanie*. Po zmene práv stačí vrátiť sa
na hlavné menu.

## 22.9 Skener: kamera nejde

- **Aplikácia:** povoľte kameru v *Nastavenia Androidu → Aplikácie →
  WMS Skener → Povolenia*, alebo ťuknite na *Povoliť kameru*
  v bubline.
- **Prehliadač:** kamera funguje len cez **HTTPS** a po povolení
  prehliadaču (ikona zámky pri adrese). Na počítači bez kamery ostáva
  čítačka a ručné zadanie.
- Svetlo nejde: prehliadač alebo kamera ho neovládajú – skener to oznámi.

## 22.10 Skener: aktualizácia sa nenainštaluje

Najčastejšie chýba povolenie inštalácie pre samotnú aplikáciu – okno
s ponukou vás pošle do nastavení, zapnite *Povoliť z tohto zdroja*.
Ak Android hlási, že aplikácia sa **nezhoduje s nainštalovanou**, bola
pôvodná aplikácia podpísaná iným kľúčom; odinštalujte ju a nainštalujte
novú (kapitola 21.10).

## 22.11 Výdaj: „Na regáli … je len …"

Na naskenovanom regáli nie je podľa evidencie dosť tovaru. Skontrolujte
regál cez *Kontrola*. Keď tovar fyzicky je, ale v systéme leží inde,
presuňte ho najprv *Zmenou umiestnenia*, alebo ho vezmite z regála,
ktorý ukazuje *Kontrola* tovaru.

## 22.12 Inventúra sa nedá uzavrieť

Hlásenie povie dôvod:

- *obsahuje N nezapísaných položiek* – dopočítajte ich, alebo použite
  *Potvrdiť zvyšok bez rozdielu*,
- *N položiek s rozdielom čaká na prepočítanie* – nechajte ich prepočítať
  v skeneri (kapitola 17.6), alebo *Zrušiť prepočítanie*.

## 22.13 Skladník hlási chybu skenera

Požiadajte ho o *Nastavenia → Diagnostika → Nahlásiť problém*. V systéme
potom v *Číselníky → Skenery → Hlásenia problémov* uvidíte jeho popis
aj denník posledných krokov – čo skenoval, čo server odpovedal a kedy.

\newpage

# ČASŤ IV½ — ROZŠÍRENÁ EVIDENCIA

Táto časť popisuje, čo pribudlo nad rámec základnej skladovej evidencie.
Všetko je voliteľné: kto to nepotrebuje, nemusí nastaviť nič a systém sa
správa ako predtým.

# 23. Meny a kurzy

Číselník mien si napĺňate sami – systém dopredu nevie, s čím firma
pracuje. Nájdete ho v **Číselníky → Meny**.

| Pole | Načo je |
|---|---|
| Kód | trojpísmenový kód (EUR, CZK, USD) |
| Názov a symbol | čo sa ukazuje na dokladoch |
| Desatinné miesta | na koľko miest sa zaokrúhľuje |
| Kurz za | koľko jednotiek je kurz (napr. 100 HUF) |
| Domáca mena | práve jedna; voči nej sa prepočítava všetko |

Kurzy sa zadávajú s platnosťou od dátumu. Doklad si pri uložení zapamätá
kurz platný k svojmu dátumu, takže neskoršia zmena kurzu staré doklady
neprepočíta – to je správne, účtovná hodnota sa spätne nemení.

Keď k dátumu dokladu kurz chýba, systém doklad neuloží a povie to.
Radšej zastaviť, než ticho počítať s jednotkou.

# 24. Merné jednotky a prepočet

Karta má jednu **evidenčnú** jednotku – v nej sa drží zásoba. Okrem nej
môže mať ľubovoľne veľa ďalších, ktoré sa na ňu prepočítavajú:
**Číselníky → Merné jednotky**.

Príklad: karta sa eviduje v kusoch, ale nakupuje sa po kartónoch po 24 ks
a predáva po paletách po 1 200 ks. Zadáte dva prevody a na doklade si
vyberiete, v čom práve zadávate; systém si prepočet urobí sám a do skladu
uloží kusy.

Každý prevod môže mať **vlastný čiarový kód**. Keď sa načíta, skener
vie, že ide o kartón, nie o kus – nemusí sa nič prepínať ručne.

Pre každú kartu sa dá povedať, ktorá jednotka je predvolená pri nákupe
a ktorá pri predaji. Nákup býva po baleniach, predaj po kusoch.

# 25. Cenové úrovne a cenotvorba

Cenová úroveň je pravidlo, ako sa z jednej ceny odvodí iná:
**Číselníky → Cenové úrovne**.

| Druh | Čo robí |
|---|---|
| Pevná cena | cena sa zadá na karte ručne |
| Zľava z predajnej | percento dole z predajnej ceny |
| Prirážka k nákupnej | percento hore z nákupnej ceny |
| Marža | cena sa dopočíta na požadovanú maržu |

Partnerovi sa priradí úroveň a jeho objednávky ju dostanú automaticky.
Nad tým sa dá nastaviť **množstevná zľava** – od určitého počtu kusov
nižšia cena – a **termínovaná akcia** s platnosťou od–do.

Poradie je dané: najprv sa hľadá akcia, potom množstevná cena, potom
úroveň partnera, nakoniec predajná cena z karty. Prvé, čo sa nájde,
platí – takže akcia prebije všetko ostatné.

# 26. Odberateľské objednávky

**Nákup a predaj → Objednávky odberateľov.** Opak objednávky
u dodávateľa: tovar si pýta zákazník.

Objednávka prejde týmito stavmi:

| Stav | Čo to znamená pre sklad |
|---|---|
| Rozpracovaná | sklad sa jej zatiaľ netýka |
| Potvrdená | tovar je **odložený bokom** – nikto iný ho nevydá |
| Čiastočne vybavená | časť už odišla, zvyšok zostáva odložený |
| Vybavená | odišlo všetko, rezervácie sú uvoľnené |
| Zrušená | odložený tovar sa vrátil medzi voľný |

Potvrdenie odloží, čo je na sklade. Keď niečo chýba, objednávka sa
potvrdí aj tak a chýbajúce množstvo sa vypíše – zákazník si objednal
a sklad má vidieť, že mu dlhuje. Keď tovar neskôr pribudne, tlačidlo
**Doodložiť tovar** rezerváciu doplní.

**Vytvoriť výdajku** založí výdajku na to, čo je naozaj na sklade.
Výdajka, ktorú by sklad nevedel zrealizovať, by nikomu nepomohla.
Po jej zrealizovaní sa objednávke doplní, koľko odišlo, a zvyšok si
odloží znova.

# 27. Vlnové vychystávanie

Keď má sklad vybaviť dvadsať výdajok, nemá zmysel prejsť ho dvadsaťkrát.
**Nákup a predaj → Vlnové vychystávanie** zlúči viac výdajok do jednej
obchôdzky.

Poradie krokov si vyberiete:

| Poradie | Kedy sa hodí |
|---|---|
| Podľa lokácií | najkratšia cesta skladom – väčšinou najrýchlejšie |
| Podľa výdajok | jedna za druhou; keď sa balí rovno do krabíc |
| Podľa tovaru | rovnaký tovar naraz; keď sa triedi až na konci |

Riadkom, ktoré nemajú určenú lokáciu, systém navrhne tú, kde je tovaru
najviac – označí ich žiarovkou, nech je vidieť, že to je návrh.

Obchôdzka sa dá **vytlačiť** (A4, veľké písmo, políčko na odškrtnutie),
takže sa dá pracovať aj bez skenera.

Vlna sama nič neodpisuje. Zásobu odpíše až realizácia jednotlivých
výdajok – vlna je len poradie, v akom sa chodí.

# 28. FIFO a ocenenie zásob

V **Správa systému → Spoločnosti** sa nastavuje, ako sa oceňuje výdaj:

- **Vážený priemer** – pri každom príjme sa prepočíta priemerná cena
  a výdaj ide v nej.
- **FIFO** – vydáva sa v cenách jednotlivých príjmov od najstaršieho.

Vrstvy príjmov systém vedie **vždy**, aj pri váženom priemere. Vďaka tomu
sa dá FIFO zapnúť kedykoľvek bez dopočítavania histórie. Prepnutie platí
od najbližšieho výdaja; už zaúčtované doklady sa spätne neprepočítavajú.

Presun medzi lokáciami jedného skladu vrstvy nehýbe – tovar sklad
neopustil. Prevodka do iného skladu vrstvu prenesie aj s jej cenou.

# 29. Súvisiace náklady

Doprava, clo, balné a poistenie patria do ceny tovaru, nie do réžie. Bez
nich je sklad ocenený nižšie, než koľko tovar stál, a každá marža
vychádza optimisticky.

Na **nerealizovanej príjemke** je panel *Súvisiace náklady*. Náklad sa
rozpustí medzi riadky jedným zo štyroch kľúčov:

| Kľúč | Na čo sedí |
|---|---|
| podľa hodnoty | clo, poistenie |
| podľa počtu kusov | balné |
| podľa hmotnosti | doprava ťažkého tovaru |
| podľa objemu | doprava objemného tovaru |

Keď kľúč nedáva zmysel (doprava podľa hmotnosti, ale karty hmotnosť
nemajú), rozdelí sa rovným dielom – lepšie než nerozdeliť nič.

Po realizácii príjemky sa náklad pripočíta k obstarávacej cene a prejaví
sa v priemere aj vo vrstvách FIFO. K realizovanej príjemke sa náklad
doplniť nedá: to už je zásah do zaúčtovaného ocenenia a patrí do
opravného dokladu.

# 30. Prílohy a komentáre

Na detaile dokladu, karty, partnera, objednávky aj inventúry je panel
s **prílohami** a **komentármi**.

Prilepiť sa dá dodací list, atest, faktúra od dopravcu, fotka poškodenia.
Najviac 10 MB, povolené sú PDF, obrázky, Office, CSV, XML a ZIP. Súbory
sa ukladajú do `storage/attachments` pod náhodným menom – pôvodný názov
sa do priečinka nikdy nedostane.

Komentár je odkaz pre kolegu. Dôležitý sa dá **pripnúť navrch**.

# 31. Kapacita lokácií

Lokácia má tri limity: počet kusov, hmotnosť a objem. Nula znamená „bez
limitu". Čo sa stane po prekročení, sa nastavuje pri každej lokácii
zvlášť:

| Režim | Správanie |
|---|---|
| nestrážiť | systém príjem nad limit prepustí bez slova |
| upozorniť | doklad prejde, ale systém to povie |
| neprijať | doklad sa nad limit nezrealizuje |

Prísnosť je zámerne na lokácii, nie globálna. Paletové miesto treba
strážiť tvrdo, policu s drobným spojovacím materiálom nemá zmysel
strážiť vôbec.

Prehľad **Naplnenosť lokácií** ukazuje, kde už nie je kam ukladať.
Naplnenosť je najvyššia z troch pomerov – lokácia môže byť na 20 % podľa
kusov a pritom na 100 % podľa hmotnosti.

# 32. Cyklická inventúra

Inventúra sa dá obmedziť na časť skladu, takže sa počíta priebežne
namiesto raz ročne celý sklad naraz:

- **jedna zóna** alebo **jeden regál**
- **jedna skupina kariet**
- **trieda ABC** – A sú karty, ktoré tvoria prvých 80 % hodnoty výdaja
  za posledný rok; tie sa oplatí počítať najčastejšie, lebo chyba
  v nich bolí najviac

Trieda ABC sa počíta načerstvo pri generovaní položiek, nie z uloženého
stĺpca, ktorý by postupne prestal sedieť.

Skener rozsah stráži: regál z inej zóny či regála a tovar z inej skupiny
alebo triedy odmietne, a v ručnom hľadaní ponúkne len to, čo do
inventúry patrí (kapitola 17.7).

# 33. Palety a SSCC

**Sklad → Palety a SSCC.** SSCC je 18-miestne číslo, ktorým sa paleta
označí na celej ceste – dopravca aj odberateľ ju podľa neho načítajú.

Paleta tu je zoznam tovaru, nie skladová zásoba: zásobu drží sklad,
paleta len hovorí, čo je naskladané spolu a kam to ide. Etiketa sa tlačí
na A5 s kódom 128 cez celú šírku.

SSCC aj **EAN-13** sa generujú z GS1 prefixu firmy (nastavuje sa
v Spoločnosti). Bez prefixu systém použije náhradný – dobrý na vnútorné
použitie, nie na výmenu s obchodnými partnermi.

# 34. Export do účtovníctva

**Prehľady → Export do účtovníctva.** Vyberie sa obdobie a typy dokladov,
systém ukáže, čo do výberu spadá, a až potom sa súbor stiahne.

| Formát | Komu |
|---|---|
| ISDOC 6.0.1 | Pohoda, Money, Abra |
| XML | účtovníkovi, ktorý si píše prevod na mieru |
| CSV | do Excelu – stredníky a desatinné čiarky |

Exportujú sa len **zrealizované** doklady. Export doklady neoznačí ani
nezamkne – ten istý mesiac sa dá stiahnuť znova, keď účtovník vypýta
opravu. Čo sa už meniť nemá, zavrite uzávierkou obdobia.

\newpage

# 35. Pracovný sklad

V pätičke vpravo od mena je **pracovný sklad**. Dvojklik naň otvorí okno
s tabuľkou skladov; jeden klik riadok označí, dvojklik ho rovno potvrdí,
šípky posúvajú a Enter potvrdí. Odkiaľkoľvek sa okno otvorí aj klávesmi
**Ctrl+Shift+S**.

Zvolený sklad platí pre **celý systém** – stav zásob, doklady, pohyby,
objednávky aj vlny sa ním zúžia. Voľba sa zapamätá na server, takže
platí aj po odhlásení a na inom počítači.

Voľba **všetky sklady** je plnohodnotná, nie prázdny stav – vedúci
potrebuje vidieť naprieč skladmi. Kto má prístup len k jednému skladu,
dostane ho nastavený sám a okno sa ho nepýta.

Výber skladu nad tabuľkou (tam, kde je) pracovný sklad dočasne prebije –
hodí sa, keď treba len nazrieť inam bez prepínania celého systému.

# 36. Filtrovanie v tabuľkách

Pod hlavičkou každej tabuľky sú dva riadky: **ako porovnávať** a **čo
hľadať**.

Ľavý riadok je tlačidlo s ikonou. Po ťuknutí sa rozbalí ponuka spôsobov
porovnania; ikona na tlačidle ukazuje, ktorý je zvolený, a tlačidlo
zmodrie, keď je nastavený iný než predvolený.

| Ikona | Spôsob | Nájde |
|---|---|---|
| lupa | **obsahuje** (predvolené) | text kdekoľvek v hodnote |
| ›› | začína na | začiatok hodnoty |
| ‹‹ | končí na | koniec hodnoty |
| = | sa rovná | presnú zhodu |
| ≠ | nerovná sa | všetko ostatné |
| > ≥ < ≤ | porovnania | čísla, množstvá, ceny aj dátumy |
| ⊘ | je prázdne | nevyplnené políčka |
| ✓ | nie je prázdne | vyplnené políčka |

Pri stĺpcoch s pevným zoznamom hodnôt (typ dokladu, stav) je namiesto
políčka rovno výber – nedá sa tam preklepnúť.

**Filtrovanie beží na serveri.** Je to dôležitejšie, než to znie: keď
filter pracuje len s načítanou stranou, hľadaná položka z tretej strany
sa na prvej nenájde a systém tvrdí, že neexistuje. To je horšie než
žiadny filter, lebo to vyzerá ako odpoveď. Tu sa prehľadáva celá
tabuľka a vráti sa správna strana správneho výsledku.

Po dopísaní sa zoznam obnoví sám asi po pol sekunde. **Enter** obnoví
hneď, **Esc** políčko vyprázdni. Ťuknutie na názov stĺpca triedi,
druhé ťuknutie obráti poradie.

Krátke číselníky (kategórie, merné jednotky, meny) sa načítavajú celé
naraz, takže im filter v prehliadači stačí – vyzerajú a ovládajú sa
rovnako.

# 37. Výbery s vyhľadávaním

Dlhé výbery – partner, tovar, sklad, lokácia, používateľ – sa po
ťuknutí rozbalia s políčkom na hľadanie. Píše sa bez ohľadu na
diakritiku a veľké písmená: *vrut* nájde aj *Vŕtaný*. Šípky posúvajú,
Enter vyberie, Esc zatvorí.

Krátke výbery zostávajú obyčajné – vyhľadávanie v piatich položkách by
len zavadzalo.

# 38. Úpravy v okne

Nový záznam aj oprava krátkych formulárov (skladová karta, partner,
číselník, lokácia) sa otvoria v **okne nad zoznamom**. Človek tak
nestratí miesto, kde bol, a po uložení vidí zmenu rovno v tabuľke.

Okno zavrie **Esc**, krížik alebo kliknutie vedľa neho.

Keď uloženie neprejde – chýba povinné políčko, kód už existuje – okno
**zostane otvorené** a hláška je navrchu. Nič sa nestratí a netreba
nič písať znova.

Doklady a objednávky sa naďalej otvárajú na celú stránku: majú položky,
prepočty a viac krokov, na ktoré je okno primalé.

Technicky ide o tú istú stránku, len bez hlavičky, stromu a pätičky.
Beží teda rovnaký kód aj rovnaká kontrola vstupov. Keby skript zlyhal,
odkaz sa otvorí po starom ako celá stránka – nič sa nestratí.

# 39. Čo si systém pamätá

Nastavenie, ktoré si človek spraví, sa ukladá **na server**, nie do
prehliadača:

- ktoré stĺpce sú zobrazené a v akom poradí,
- podľa čoho sa triedi a zoskupuje,
- uložené zostavy (aj tie zdieľané s kolegami),
- naposledy zvolený pracovný sklad.

Dôvody sú tri: prejde to s používateľom na iný počítač, je to v zálohe
databázy a správca to vidí, keď niekto hlási, že „mu zmizli stĺpce".
Keď server práve nie je dostupný, nastavenie zostane aspoň v prehliadači
a pošle sa, keď sa spojenie vráti.

# 40. Blokovaná zásoba (karanténa)

Tovar je fyzicky na sklade, ale vydať sa nesmie: čaká na reklamáciu, je
poškodený, po záruke alebo ho pozastavila kvalita.

Bez systému sa to rieši presunom na „odkladaciu" lokáciu. Nikde potom
nie je napísané, prečo tovar odložili, kto to rozhodol a dokedy to
platí – a výdaju z tej lokácie nič nebráni.

Blokovanie je oddelené od umiestnenia: tovar zostáva tam, kde je, len sa
z neho nedá brať.

**Sklad → Blokovaná zásoba**, tlačidlo *Zablokovať zásobu*. Vyberie sa
riadok zásoby, množstvo, dôvod (karanténa, poškodené, pozastavené
kvalitou, po dobe použiteľnosti, stiahnutie z trhu) a popis. Popis je
povinný – bez neho po týždni nikto nevie, prečo tovar leží.

Čo blokovanie znamená v praxi:

- voľná zásoba = množstvo − rezervované − **blokované**, takže sa
  prejaví všade, kde sa pozerá na to, čo je k dispozícii,
- výdaj aj presun na inú lokáciu systém zastaví s vysvetlením,
- vychystávanie blokované kusy vôbec nenavrhne.

Z blokovania sa vychádza dvoma cestami:

| Tlačidlo | Čo sa stane |
|---|---|
| Uvoľniť | tovar sa vráti medzi voľnú zásobu |
| Odpísať výdajkou | pripraví sa výdajka a zásoba sa podrží, aby ju medzitým nikto nevydal |

Záznamy sa nemažú. Aj po uvoľnení zostáva v zozname (filtrom stavu) to,
čo bolo kedy zablokované, kto to urobil a ako to skončilo.

# 41. Riadené zakladanie

Pri príjme systém navrhne, kam tovar uložiť. Poradie návrhov:

1. **predvolená lokácia karty** – ak ju niekto nastavil, je to
   rozhodnutie skladu a má prednosť,
2. **kde tovar už leží** – aby nebol na piatich miestach; vychystávanie
   je potom kratšie a inventúra jednoduchšia,
3. **prázdne miesto v jeho zóne** – tovar zostane pri svojom sortimente,
4. **čokoľvek, kam sa zmestí**.

Z návrhov vypadne všetko, kam sa množstvo nezmestí podľa kapacity.

Návrh sa dá vždy prebiť. Systém nerozhoduje za obsluhu – paleta je
rozbitá, cesta zatarasená, tovar ide hneď von.

- **V kancelárii:** na rozpracovanej príjemke tlačidlo *Doplniť
  lokácie*. Riadky, ktoré lokáciu už majú, zostanú nedotknuté.
- **V skeneri:** pri riadku príjmu bez regála je *Návrh: regál …*
  s dôvodom a pruh *Ďalej* vedie po návrhoch (kapitola 14.3); tovar sa
  uloží tam, kde skladník naskenuje regál.
- **V klasickom termináli:** pri výbere lokácie sú navrchu zelené návrhy
  s dôvodom; pod nimi zostáva celý zoznam regálov.

Predvolená lokácia karty sa zadáva na karte tovaru.

# 42. Reklamácie a vratky

Reklamácia nie je doklad – je to prípad, ktorý trvá. Tovar príde, leží,
niekto ho posúdi a až potom sa rozhodne, čo s ním.

**Sklad → Reklamácie a vratky.** Postup, ktorým obrazovka vedie:

1. **Založiť** – odberateľ alebo dodávateľ, čo sa vytýka, číslo
   u partnera.
2. **Položky** – čo presne sa reklamuje a aká je závada.
3. **Prevziať tovar** – systém pripraví *vratku od odberateľa* (VO).
   Doplní sa lokácia a vratka sa zrealizuje.
4. **Zablokovať do posúdenia** – reklamovaný tovar sa dostane do
   karantény, aby ho nikto omylom nevydal. Toto je najdôležitejší krok:
   bez neho sa poškodený tovar skôr či neskôr vydá ďalšiemu zákazníkovi
   a reklamácia sa vráti druhý raz.
5. **Vybaviť** – podľa výsledku sa s tovarom naozaj niečo stane:

| Vybavenie | Čo systém urobí |
|---|---|
| Vrátené do zásoby | uvoľní blokovanie |
| Odpísané | pripraví výdajku na odpis |
| Poslané dodávateľovi | založí *vratku dodávateľovi* (VD) |
| Vrátené odberateľovi | uvoľní tovar, aby sa dal vydať |
| Dobropis, oprava, výmena | so zásobou nehýbe |

Reklamáciu so zrealizovanými dokladmi nemožno zrušiť – najprv treba
doklady stornovať, inak by zásoba nesúhlasila.

V skeneri sa vratky preberajú v **Príjem → Vratky od odberateľov**,
tým istým postupom ako bežný príjem.

# 43. Sériové čísla

Karta tovaru má prepínač *Sledovať sériové čísla*. Keď je zapnutý,
každý kus má v systéme vlastný záznam a vie sa, kde je a komu odišiel.

Na doklade sa pri takej karte objaví tlačidlo s počtom (napr. **0/3**).
Otvorí okno, do ktorého sa čísla naskenujú jedno za druhým alebo nalepia
z e-mailu dodávateľa – oddeľovačom môže byť medzera, nový riadok,
čiarka, bodkočiarka aj tabulátor.

Čo systém vynucuje:

- **Doklad sa bez čísel nezrealizuje.** Počet čísel musí sedieť
  s množstvom na riadku.
- **Ten istý kus sa nedá vydať dvakrát.** Číslo, ktoré už odišlo alebo
  je na inom sklade, systém nepustí.
- **Neznáme číslo prejde s upozornením.** Sledovanie sa zapína kedykoľvek
  a na sklade vtedy už tovar leží – odmietnuť výdaj by znamenalo, že
  sklad stojí, kým niekto nedoplní evidenciu spätne.

**Sklad → Sériové čísla** odpovedá na otázku „kde je kus s týmto
číslom": kedy prišiel, na ktorej lokácii je, komu a kedy odišiel a na
ktorých dokladoch sa objavil. Pri reklamácii a záruke je to prvá vec,
ktorú treba vedieť.

Storno dokladu vráti kus presne tam, kde bol. Nič sa nemaže – história
kusa zostáva čitateľná.

# 44. Montáž sád

Sada je karta, ktorá sa skladá z iných kariet – darčekové balenie,
zostava náradia, stroj s príslušenstvom.

Zloženie sa zadáva na **karte tovaru** v časti *Zloženie sady*: ktoré
karty a koľko z nich ide na jednu sadu. Karta nemôže obsahovať samu
seba ani viesť do kruhu.

**Sklad → Montáž sád** potom montuje a rozoberá:

- **Zmontovať** – výdajka na komponenty + príjemka na sadu,
- **Rozobrať** – výdajka na sadu + príjemka na komponenty.

**Cena sa nezadáva.** Sada sa prijme presne za to, čo komponenty pri
výdaji stáli, takže montážou nevznikne ani nezmizne hodnota. Pri
rozobraní sa cena sady rozdelí medzi komponenty podľa ich podielu na
hodnote zostavy.

Keď príjem neprejde, výdaj sa automaticky stornuje – na sklade nikdy
nezostane polovičný stav.

V zložení je pri každom komponente vidieť, koľko je ho voľného a na
koľko sád to stačí. Hore je číslo, koľko sád sa dá z aktuálnej zásoby
zmontovať.

# 45. Balenie a expedícia

Výdajka hovorí, čo odišlo zo skladu. Nehovorí, čím to odišlo, v koľkých
balíkoch, koľko to vážilo a pod akým číslom to má odberateľ sledovať.
To je zásielka – a je to iná vec než doklad:

- jedna zásielka môže niesť viac výdajok (ten istý odberateľ, jeden
  odvoz),
- jedna výdajka sa môže rozpadnúť do viacerých zásielok,
- zásielka žije aj po realizácii dokladu – číslo od prepravcu príde
  niekedy až na druhý deň.

**Sklad → Expedícia.** Postup:

1. **Nová zásielka** – odberateľ, sklad, prepravca, dátum odvozu.
2. **Pridať výdajky** – ponúkajú sa potvrdené a realizované výdajky toho
   istého odberateľa a skladu, ktoré v žiadnej zásielke ešte nie sú.
3. **Baliaci list** – papier do krabice, zoskupený po kartách zo
   všetkých výdajok zásielky. Balič skladá krabice, nie doklady. Ceny na
   ňom nie sú.
4. **Zabalené** – počet balíkov a skutočná hmotnosť. Hmotnosť
   z kariet je len návrh; obal a výplň sa na kartách neevidujú.
5. **Odoslať** – zapíše sa číslo od prepravcu. Zásielka s nezrealizovanou
   výdajkou neodíde: inak by tovar odišiel a v systéme by stále bol na
   sklade.

Číslo od prepravcu nie je povinné a dá sa doplniť aj po odoslaní.

**Prepravcovia** (Sklad → Expedícia → Prepravcovia) majú vzor adresy na
sledovanie s `{t}` namiesto čísla zásielky. Systém doplní číslo a odkaz
v zozname funguje. Nového prepravcu tak pridáte bez zásahu do kódu.

**Podklad pre prepravcu** vypíše zabalené zásielky do CSV – adresa,
počet balíkov, hmotnosť, referencia. Súbor sa nahrá do portálu
prepravcu. Je to zámerne takto a nie napojenie na jedno konkrétne
rozhranie: každý prepravca má vlastný formát a pri jeho zmene by sa
napojenie zahodilo.

# 46. Chyby aplikácie

Chyby končili v logu PHP na serveri. Vedel o nich len ten, kto má
prístup na server – teda nikto z tých, kto so systémom pracuje.

**Správa systému → Chyby aplikácie** ich zbiera do databázy. Rovnaká
chyba na rovnakom mieste je jeden riadok s počítadlom; inak by jedna
chyba v cykle zoznam zavalila a to podstatné by sa v ňom stratilo.

Pri každej je vidieť, kedy sa stala prvý a posledný raz, koľkokrát, na
ktorej obrazovke, komu a výpis zásobníka.

*Vyriešené* nie je zmazanie: keď sa chyba stane znova, záznam sa sám
vráti medzi otvorené. Vďaka tomu sa dá odlíšiť „opravili sme to" od
„už sa to nestalo, lebo to nikto nepoužíva".

Tlačidlo *Skúška zapisovania* zapíše skúšobný záznam – prázdny zoznam
sa tak dá odlíšiť od rozbitého zapisovania.

Na úvodnej obrazovke je upozornenie pre toho, kto chyby rieši.
Upozornenie e-mailom posiela `tools/notify_errors.php` z cronu; adresa
je v `config.php` → `mail` → `admin_to`.

# 47. Nákupné ceny majú vlastné právo

V sklade je bežné, že obsluha vidí stavy, doklady aj predajné ceny, ale
nákupné ceny a ocenenie zásob nie – to je informácia pre vedenie.

Právo **price.purchase** rozhoduje, či sa zobrazia:

- obstarávacia cena a hodnota zásob (stav skladu, karta tovaru,
  úvodná obrazovka),
- nákupná cena na karte tovaru a ceny dodávateľov,
- prehľady, ktoré sú celé o ocenení (Ocenenie zásob, ABC analýza, Obrat
  podľa partnerov).

Bez práva sa namiesto čísla zobrazí `•••`. Nula sa zámerne nevypisuje –
vyzerala by ako „tovar nič nestál".

Platí to aj pre **exporty do CSV**: čo je na obrazovke zakryté, neodíde
ani v súbore. Uloženie karty bez tohto práva nákupnú cenu neprepíše.

Role, ktoré nákupné ceny videli pred zavedením práva, ich vidia aj
naďalej – nové právo nikomu nič nezoberie.

\newpage

# ČASŤ V — PRÍLOHY

# Príloha A — Prehľad práv

| Právo | Umožňuje |
|---|---|
| `dashboard.view` | prístup na nástenku a sprievodcu |
| `product.view` / `product.edit` | tovar – čítanie / úpravy |
| `partner.view` / `partner.edit` | partneri |
| `warehouse.view` / `warehouse.edit` | sklady a lokácie |
| `doc.in.view` / `doc.in.edit` | príjemky |
| `doc.out.view` / `doc.out.edit` | výdajky |
| `doc.transfer.view` / `doc.transfer.edit` | prevodky a presun lokácií |
| `doc.post` | realizácia dokladu do zásob |
| `admin.license` | licencia, názov a logo systému (kapitola 21.11) |
| `stock.negative` | výdaj do mínusu pri tovare, ktorý to má povolené na karte (kapitola 5.3.2) |
| `scan.product_new` | skener smie založiť skladovú kartu pre neznámy kód (kapitola 13.11) |
| `scan.location_new` | skener smie založiť regál pre neznámy kód (kapitola 13.11) |
| `scan.doc_items` | skener (aplikácia aj prehliadač) smie pridávať tovar na príjemku a výdajku – hlavička z kancelárie, položky zo skenera |
| `doc.cancel` | storno zrealizovaného dokladu |
| `stock.view` | zásoby a pohyby |
| `inventory.view` / `inventory.edit` | inventúry |
| `order.view` / `order.edit` | objednávky |
| `report.view` | prehľady a export |
| `admin.users` | správa používateľov |
| `admin.roles` | roly a práva |
| `admin.company` | nastavenia spoločnosti, uzávierka, integrita |
| `admin.series` | číselné rady |
| `admin.audit` | auditný denník |
| `admin.errors` | chyby aplikácie |
| `stock.block` | blokovanie zásoby (karanténa) a vyradenie sériového kusa |
| `price.purchase` | nákupné a obstarávacie ceny (bez neho sa zakryjú) |
| `claim.view` / `claim.edit` | reklamácie a vratky |
| `serial.view` | evidencia sériových čísel |
| `kit.edit` | montáž a rozobranie sád |
| `shipment.view` / `shipment.edit` | expedícia, zásielky a prepravcovia |

Používateľ s príznakom `is_superadmin` obchádza všetky kontroly a smie
aktualizovať systém – držte ho len na jednom technickom účte.

**Práva v skeneri** sa nastavujú zvlášť pri používateľovi (tlačidlo
s čiarovým kódom, kapitola 21.7):

| Právo | Umožňuje |
|---|---|
| `PR` Príjem | príjemky a vratky od odberateľov |
| `VY` Výdaj | výdajky a vratky dodávateľom |
| `PP` Zmena umiestnenia | presun tovaru medzi regálmi |
| `KO` Kontrola | čo je na regáli, kde je tovar |
| `INV` Inventúra | počítanie, oprava spočítaného, prepočítanie rozdielov |
| `MAN` Ručné zadanie | zadanie bez skenovania (⌨) – predvolene povolené |

Právo **Vymazanie a reset dát skladu** (`data.reset`) má predvolene len
rola *Administrátor* (kapitola 21.9).

\newpage

# Príloha B — Nástroje príkazového riadka

| Nástroj | Čo robí |
|---|---|
| `php tools/check_db.php` | je databáza aktualizovaná na úroveň kódu? |
| `php tools/backup.php` | záloha databázy (`--list`, `--check`) |
| `php tools/check_integrity.php` | zásoby vs. história pohybov (`--fix`) |
| `php tools/selftest.php` | 36 skupín scenárov proti skutočnej databáze |
| `php tools/test_mail.php adresa` | overenie odosielania pošty (`--debug`) |
| `php tools/notify_lowstock.php` | upozornenie na podlimitné zásoby (`--test`) |
| `php tools/archive_audit.php` | archivácia auditu (`--dry-run`, `--anonymize`) |
| `python3 tools/check_schema.py` | SQL dotazy vs. schéma databázy |
| `python3 tools/check_app.py` | konzistencia aplikácie, PHP lint, CSRF |
| `php tools/smoke_scan.php` | vykreslí každú obrazovku terminálu a spustí jeho akcie bez databázy |
| `php tools/smoke_app.php` | vykreslí každú kancelársku obrazovku bez databázy |
| `php tools/concurrency_test.php` | zámky pri súbežnom prístupe – spustí naraz viac procesov |
| `php tools/restore.php --verify` | overí, že záloha je celá a čitateľná (nič nemení) |
| `php tools/restore.php --test` | obnoví zálohu do dočasnej databázy a porovná ju s ostrou |
| `php tools/restore.php --into <db>` | obnoví zálohu do inej databázy; `--force` prepíše ostrú |
| `php tools/fix_schema.php` | porovná databázu so schémou (`--apply` doplní stĺpce) |
| `php tools/notify_errors.php` | e-mail o nových chybách aplikácie |
| `php tools/archive.php --report` | koľko starých pohybov by sa archivovalo (`--run` archivuje) |
| `python3 tools/build_docs.py` | zostaví túto príručku do HTML a PDF |
| `python3 tools/build_sql.py` | zostaví `install/wms.sql` zo schémy `tools/sql/schema.sql` |
| `php tools/check_calls.php` | statická kontrola: každé volanie funkcie a metódy existuje a má správny počet argumentov (aj `portal`) |
| `php tools/test_units.php` | hĺbkový test: každá funkcia a statická metóda zavolaná s nezmyselnými hodnotami (záporné, obrovské, nekonečné čísla, útočné texty, nulový bajt, polia) |
| `php tools/test_inputs.php` | každá obrazovka a každá akcia formulára aj rozhrania skenera so zlým vstupom (ako bez JavaScriptu) |
| `python3 tools/check_sql.py` | overí, že `install/wms.sql` je úplný, bezpečný a opakovateľný |

## Táto príručka

Zdrojom je `docs/prirucka.md`. Keď do nej doplníte vlastné postupy, spustite:

```bash
python3 tools/build_docs.py
```

Skript vytvorí `docs/prirucka.html` (na čítanie aj na tlač klávesmi Ctrl+P)
a `docs/prirucka.pdf` s obsahom a číslovaním strán. Prevod používa `pandoc`
a `xelatex`, ak sú na serveri; keď nie sú, HTML vznikne aj bez nich a vytlačiť
sa dá priamo z prehliadača.

## Databáza – jeden inštalačný súbor

Databázu zakladá aj dorovnáva jediný súbor `install/wms.sql`. Na prázdnej
databáze vytvorí všetko, na existujúcej doplní chýbajúce tabuľky, stĺpce,
indexy, cudzie kľúče a zmenené typy. Nič nemaže a dá sa spúšťať
opakovane. Spúšťa ho aj *Aktualizácia systému*.

Súbor sa **neupravuje ručne**. Jediným zdrojom pravdy je
`install/schema.sql`; po zmene schémy sa `wms.sql` zostaví znova:

```bash
python3 tools/build_sql.py     # zostaví install/wms.sql
python3 tools/check_sql.py     # overí ho
```

Staré súbory `install/migrate_0XX_….sql` zostávajú len pre históriu –
všetko, čo prinášali, je už vo `wms.sql`.

\newpage

# Príloha C — Hlavné tabuľky databázy

| Tabuľka | Obsah |
|---|---|
| `companies` | spoločnosti, uzávierka obdobia |
| `users`, `roles`, `permissions` | používatelia a práva |
| `user_companies` | väzba používateľ – spoločnosť – rola |
| `user_warehouses` | obmedzenie na konkrétne sklady |
| `warehouses`, `locations` | sklady a regály |
| `products`, `product_barcodes` | tovar a jeho čiarové kódy |
| `supplier_prices` | cenníky dodávateľov s históriou |
| `partners`, `units`, `product_categories` | číselníky |
| `document_series`, `documents`, `document_items` | doklady |
| `stock_items` | stav zásob (sklad × lokácia × tovar × šarža) |
| `stock_movements` | história všetkých pohybov |
| `orders`, `order_items` | objednávky u dodávateľa |
| `inventories`, `inventory_items` | inventúry |
| `audit_log` | auditný denník |
| `password_resets` | jednorazové odkazy na obnovu hesla |
| `login_attempts` | pokusy o prihlásenie (ochrana podľa IP) |
| `scan_tokens` | idempotencia skenov zo skenera (každý zápis raz) |
| `user_sessions` | prihlásenia – počítače, prehliadače aj skenery; odvolanie na diaľku |
| `scanner_devices` | zariadenia skenera na skladoch, limit a blokovanie |
| `user_companies.scan_rights` | práva v skeneri (PR, VY, PP, KO, INV, MAN) |
| `inventory_items.recount` | prepočítanie rozdielov – stav a prvý počet |

\newpage

# Príloha D — Pojmy

**FEFO** (First Expired, First Out) – výdaj najskôr tej šarže, ktorej skôr
končí trvanlivosť.

**FIFO** (First In, First Out) – výdaj najskôr toho, čo prišlo skôr.
Používa sa, keď tovar nemá expiráciu.

**Lokácia** – konkrétny regál, polica alebo paleta v rámci skladu.

**Rezervácia** – kusy pridelené potvrdenému dokladu. Fyzicky na sklade sú,
ale nikto iný ich nesmie vydať.

**Slepá inventúra** – počítanie, pri ktorom obsluha nevidí systémový stav.

**Storno** – protipohyb, ktorý zruší účinok zrealizovaného dokladu.
Pôvodný doklad zostáva v histórii.

**Šarža** – výrobná dávka tovaru, zvyčajne s vlastnou expiráciou.

**Vážený priemer** – metóda oceňovania, pri ktorej sa cena prepočítava
pri každom príjme podľa pomeru množstiev.

**Zrealizovaný doklad** – doklad, ktorý už zmenil stav skladu.

**Blokovaná zásoba** – tovar fyzicky na sklade, ktorý sa nesmie vydať:
karanténa, poškodené, pozastavené kvalitou. Nie je to to isté ako
rezervované – rezervované drží doklad alebo objednávka.

**Riadené zakladanie** – návrh systému, kam pri príjme tovar uložiť.
Je to návrh, nie povinnosť.

**Reklamácia** – prípad, ktorý trvá, nie doklad. Drží pohromade vratky,
blokovanie a odpis, ktoré k nej vznikli.

**Vratka** – doklad, ktorým sa tovar vracia: VO od odberateľa k nám,
VD od nás dodávateľovi.

**Sada** – karta, ktorá sa skladá z iných kariet. Montuje sa výdajkou na
komponenty a príjemkou na sadu.

**Zásielka** – čím a v koľkých balíkoch tovar odišiel. Nesie číslo od
prepravcu a môže obsahovať viac výdajok.

**Baliaci list** – papier do krabice s obsahom zásielky. Ceny na ňom
nie sú.

**ZPL** – textový jazyk termotlačiarní etikiet (Zebra a podobné).
Etiketa sa pošle na tlačiareň ako súbor, nie cez prehliadač.

**Skener** – pracovná obrazovka skladníka; aplikácia pre Android alebo
skener v prehliadači. Obe hovoria s tým istým rozhraním servera.

**Kamera v bubline** – plávajúce okno skenera, ktoré číta kódy kamerou
bez stláčania.

**Zadanie bez skenovania** – vyhľadanie tovaru alebo regálu podľa kódu,
názvu či EAN, keď štítok nejde naskenovať; zapisuje sa do auditu.

**Nález** – tovar, ktorý sa pri inventúre našiel na regáli, kde podľa
systému nemá byť.

**Prepočítanie rozdielov** – druhý počet položiek s rozdielom pred
uzavretím inventúry, spravidla iným človekom.

**Trasa výdaja** – poradie riadkov dokladu podľa regálov, aby skladník
prešiel skladom raz.

\newpage

# Príloha E — Klasický webový terminál

Pôvodný webový terminál zostal v systéme pre zariadenia a postupy, ktoré
na ňom stoja – podmenu príjmu a výdaja, riadený výber, automat,
objednávky, prevody a rozpracované doklady. Otvorí sa na adrese
`…/scan/index.php?p=menu` alebo z *Nastavení* skenera v prehliadači.
Na bežnú prácu odporúčame skener (časť III).

Odkazy na kapitoly v tejto prílohe sa týkajú pôvodného číslovania
terminálu.

## E.1 Terminál

### Spustenie

Terminál beží na adrese `.../scan/`. Funguje v prehliadači telefónu alebo
ručnej čítačky – nič sa neinštaluje.

Dá sa pridať na plochu a spúšťať ako aplikácia; v menu sa objaví tlačidlo
*Nainštalovať na plochu* (podrobnosti v kapitole 17).

### Ovládanie

Rozhranie je navrhnuté pre prácu v rukaviciach a v zlom svetle:

- veľké sivé tlačidlá s čiernym textom
- zelená hlavička tabuliek, **oranžový vybraný riadok**
- spodné lišty držia dolný okraj obrazovky – na *Späť* sa vždy dosiahne
- päta ukazuje prihláseného a aktívny sklad

**Výber v tabuľke** je všade rovnaký: jedno ťuknutie riadok označí,
**dvojité ťuknutie ho potvrdí**. Tlačidlá pod tabuľkou (*Výber*, *Vykryť*,
*Presun*, *Zrušiť*) pracujú vždy s práve označeným riadkom – prepnú sa
hneď, ako ťuknete na iný.

**Hlavička tabuľky zoradí zoznam.** Prvé ťuknutie zoradí vzostupne, druhé
zostupne. Pri kontrole sa hodí zostupné poradie – posledný záznam je hore.
Funguje na ľubovoľný stĺpec.

Nad tabuľkou je lišta `<<` · názov a počet · `F` · `>>`. Počet sa číta
ako *(celkom) [zobrazené]*, takže `(50) [31]` znamená 50 položiek, z toho
31 prejde cez zapnutý filter. Tlačidlo `F` filter zapína a vypína.

**Klávesnica nevyskakuje.** Skenovacie pole je pripravené pre pripojenú
čítačku a systémovú klávesnicu nevyvoláva – obrazovku nič nezakryje.

### Hlavné menu

```
1-Príjem..        2-Výdaj..
3-Objednávka..    4-Inventúra
5-Zmena umiest..  6-Prevod..
7-Kontrola..      8-Dokumenty..
9-Zmena skladu    10-Odhlásenie
```

Každá dlaždica má ikonu, aby sa menu dalo prečítať aj letmým pohľadom.
Voľby, na ktoré obsluha nemá právo, zostávajú viditeľné a zošednuté –
skladník vidí rovnaké menu ako kolega a vie sa opýtať, prečo mu niečo nejde.

**Farba tlačidla hovorí, čo sa stane**, skôr než si skladník prečíta nápis:

| Farba | Význam |
|---|---|
| zelená | potvrdiť – *OK*, *Výber*, *Generuj* |
| oranžová | späť |
| červená | zrušiť, zmazať |
| sivá | ostatné voľby; svetlosivá = nedostupné |

*Príjem* a *Výdaj* otvárajú podmenu, nie rovno zoznam dokladov –
rovnako ako v SD Clientovi.

Čísla sú **klávesové skratky** – na čítačke s fyzickou klávesnicou stačí
stlačiť číslo. Číslovanie sa prispôsobí právam, takže rad je vždy súvislý.

## E.2 Príjem a výdaj v termináli

### Výber dokladu

*Príjem → Kontrola príjmu*, resp. *Výdaj → Kontrola výdaja*.
Zobrazia sa doklady, ktoré má prihlásený skladník **rozpracované**.

| Tlačidlo | Čo ukáže |
|---|---|
| **Nový** | doklady, ktoré ešte nikto neotvoril |
| **Všetky rozprac.** | doklady rozpracované kýmkoľvek |
| **Výber** | otvorí označený doklad |
| **Zrušiť** | vymaže všetky skeny na označenom doklade |

*Zrušiť* vráti aj rozdelené riadky do pôvodných, takže doklad je presne
v stave, v akom prišiel z kancelárie.

Doklad sa dá otvoriť aj naskenovaním jeho čiarového kódu z tlače.

### Skenovanie

Doklad sa otvára **priamo na skenovacej obrazovke**. Hore je detail aktuálnej
položky – umiestnenie, kód, názov, naskenované/plánované množstvo a pozícia
`(3/75)`. Pod ním štyri tlačidlá:

| Tlačidlo | Funkcia |
|---|---|
| `<-` `->` | listovanie všetkými položkami dokladu |
| `+` | pripočíta, ako keby sa položka naskenovala znova |
| `…` | výber lokácie pre túto položku |

Po otvorení dokladu sa terminál postaví na **prvú nevybavenú** položku.

### Riadený výber pri výdaji

Výdajka a prevodka sa neotvárajú na zozname položiek, ale na **trase výberu**.
Terminál si pri otvorení spočíta mapu skladu a povie skladníkovi, kam ísť:

```
Umiestnenie:  C19.1.a1.01      ← veľkým modrým písmom
600 UVC_6HR
Pedal FP-803
Množ.:  40 ks           (1/12)
Šarža:  L2026-03  exp. 31.03.2027
```

Zásoby sa prechádzajú v poradí **lokácia predpísaná kanceláriou → najskôr
expirujúca šarža (FEFO) → najstarší príjem (FIFO)** a kroky sa zoradia podľa
kódu regálu, aby sa hala prešla jedným ťahom. Keď jedna položka leží na
viacerých regáloch, rozpadne sa na toľko krokov, koľko je regálov.

Pod detailom sú štyri tlačidlá: celá trasa, `+`, výber inej lokácie
a prechod na listovanie položkami dokladu. Z listovania sa späť k riadenému
výberu vráti tlačidlo *Späť na riadený výber*.

*Funkcie → Trasa výberu* ukáže celú trasu naraz; hotové kroky sú zelené.

> **Keď tovar na sklade chýba**, terminál to napíše hneď na skenovacej
> obrazovke – aj s tým, koľko a čoho chýba. Doklad sa dá vybaviť čiastočne
> a zvyšok rieši kancelária.

### Automat

Pri skenovacom poli je prepínač *Automat*, **predvolene vypnutý**:

- **vypnutý** – po každom skene sa terminál opýta na množstvo
- **zapnutý** – sken rovno odpíše celé zostávajúce množstvo

### Zadanie množstva

Obrazovka ukazuje kód a názov tovaru, celkové množstvo na sklade a pod tým
polia v tomto poradí:

| Pole | Kedy sa vypĺňa |
|---|---|
| **Šarža** s tlačidlom `…` | pri príjme tovaru vedeného po šaržiach; `…` ponúkne šarže, ktoré už na sklade sú |
| **Dátum expirácie** | pri príjme; práve podľa neho sa potom vydáva (FEFO) |
| **Popis šarže** | pri príjme, voliteľný |
| **Umiestnenie** s tlačidlom `…` | vždy; výber ponúka najprv regály, kde tovar leží |
| **Množstvo** s údajom *Požiadavka* | vždy |

Výber umiestnenia má prepínač **Zobraziť všetky umiestnenia** /
**Zobraziť len živé umiestnenia** – predvolene sa ponúkajú len regály,
na ktorých tovar naozaj je.

> **Tovar vedený po šaržiach sa bez šarže neprijme.** Bez nej by systém
> nevedel, čo vydať ako prvé, a FEFO by stratilo zmysel.

**Pri príjme musí byť zadaný skutočný regál.** Naskladnenie bez umiestnenia
alebo na kód `-` systém odmietne – taký tovar by v hale nikto nenašiel.

Po vybavení položky sa terminál automaticky posunie na nasledujúcu nevybavenú.

### Delenie na viac lokácií

Skladník nič neprepína – zadá množstvo a systém si odvodí, čo sa deje:

| Zadané | Lokácia | Čo sa stane |
|---|---|---|
| ≥ zostáva | ľubovoľná | riadok je hotový |
| < zostáva | iná než na riadku | časť sa uloží tam a terminál sa vráti so zvyškom |
| < zostáva | tá istá | len čiastočný odpis, riadok sa nedelí |

Príjem 100 ks tak vybavíte tromi zadaniami (60 na A-01, 30 na B-02,
10 na C-05) bez jediného prepínača. Rozdelené riadky sú v *Položkách dokladu*
označené a dajú sa dodatočne upraviť.

### Skenovanie balení

Ak má tovar čiarový kód kartóna s údajom „12 MJ", naskenovaním kartóna sa
započíta rovno 12 kusov. Dá sa skenovať opakovane; posledný sken sa oreže
tak, aby sa neprekročilo plánované množstvo.

### Funkcie a oprava

Tlačidlo *Funkcie* otvorí menu dokladu:

| Voľba | Čo robí |
|---|---|
| Informácie hlavičky | číslo dokladu, zdrojový doklad, organizácia, priebeh |
| Položky príjemky / výdajky | všetky riadky dokladu s filtrom |
| Nasnímané položky (N) | len to, čo už bolo naskenované – množstvo, MJ, šarža a regál, s tlačidlami *Zrušiť* a *Oprava* |
| Trasa výberu | pri výdaji celá trasa naraz, hotové kroky zelené |
| Nasnímané položky Σ | súčet za celý doklad, jeden riadok na tovar |
| Nenasnímané (N) | čo ešte zostáva |
| Oprava položky | otvorí aktuálnu položku na opravu množstva alebo lokácie |
| Zrušiť sken položky | po potvrdení *Zmazať položku? …* vynuluje riadok |
| Korekcia umiestnenia | preskočí do zmeny umiestnenia |
| Zrušiť všetky skeny | vráti doklad do stavu, v akom prišiel |

Dole sú *Generuj*, *Odložiť doklad* a *Späť*. Na skenovacej obrazovke
otvára toto menu tlačidlo s tromi čiarkami (☰), rovnako ako v SD Clientovi.

**Zoznam položiek dokladu** má stĺpce `#`, *Množstvo*, *Nasnímané*,
*Zostáva*, *MJ*, *Reg. číslo*, *Názov* a *Lokácia*. Tlačidlo `F` v hlavičke
zobrazí len nenasnímané položky.

Pod zoznamom sú dve tlačidlá na vybavenie bez skenovania:

- **Vykryť** – označený riadok sa zapíše tak, ako keby sa naskenoval
- **Vykryť všetky nenasnímané** – to isté naraz pre celý doklad

> **Pri výdaji sa nevykrýva naslepo.** Systém najprv overí, či je tovar
> naozaj na sklade. Keď nie je, vykrytie odmietne a napíše, ktorý tovar
> chýba – inak by do dokladu zapísal množstvo, ktoré v regáli nie je.

### Ukončenie dokladu

Tlačidlo *Generuj*. Terminál porovná naskenované množstvá s dokladom:

- **všetko sedí** → *Ukončiť a zaskladniť*
- **niečo nesedí** → vypíše rozdiely a ponúkne *Prevziať skutočné a ukončiť*;
  doklad sa upraví na naskenované množstvá a riadky bez naskenovania sa odstránia

Kto má právo realizovať, tomu sa doklad zaúčtuje do zásob. Kto ho nemá,
odovzdá doklad vedúcemu.

## E.3 Zmena umiestnenia

Premiestnenie tovaru v rámci jedného skladu.

```
čaká sa na sken
 ├ naskenovaný TOVAR   → okno s informáciami
 │                        · Umiestnenie – odkiaľ (len regály, kde tovar je)
 │                        · Umiestnenie – kam
 │                        · Množstvo (predvyplnené voľným množstvom)
 │                        OK vľavo dole, Späť vpravo
 └ naskenovaná LOKÁCIA → výpis obsahu ako tabuľka
                          · ťuknutím sa presúva konkrétna položka
                          · alebo sa presunie celý obsah naraz
```

Pri výbere cieľa sú **voľné regály hore** – systém ponúka najskôr prázdne
miesta.

## E.4 Kontrola

Kontrola je v hale najpoužívanejšia časť terminálu. Odpovedá na štyri
otázky a bez nej sa chyba odhalí až pri inventúre.

```
1-Kontrola čiarového kódu tovaru
2-Kontrola umiestnenia tovaru
3-Kontrola tovaru na umiestnení
4-Rozpracované doklady
5-Späť
```

### Kontrola čiarového kódu tovaru

Odpovedá na otázku **„čo je to za tovar a koľko ho je"**. Obrazovka má
tri stavy:

1. **Vstup** – prázdne pole, tlačidlo *Umiestnenia* je zošednuté, lebo
   sa ešte nehľadalo.
2. **Karta tovaru** – po naskenovaní sa pole podfarbí zeleno a pod ním
   sa ukáže reg. číslo, názov, *Skladom*, *Objednané* (čo je u dodávateľa
   objednané a ešte nedodané) a stav na všetkých skladoch. Keď je časť
   zásoby rezervovaná, rozpíše sa aj *Voľné*.
3. **Umiestnenia** – tlačidlo *Umiestnenia* vypíše regály na aktívnom
   sklade aj so šaržami. Súčet riadkov sedí na údaj *Skladom*.

### Kontrola umiestnenia tovaru

Odpovedá na otázku **„kde všade ten tovar leží"** a ide **naprieč
skladmi**, nielen po aktívnom. Má navyše stĺpec *Šarža* a pod tabuľkou
súčty po skladoch. Riadky aktívneho skladu sú podfarbené.

Keď hľadanie nevráti nič, skontrolujte kód a zopakujte ho – ide o ten
istý postup ako v SD Clientovi.

### Kontrola tovaru na umiestnení

Odpovedá na otázku **„čo leží na tomto regáli"**. Naskenujte etiketu
regálu. Zoznam má stĺpce `#`, *Reg. číslo*, *Názov*, *Šarža*, *Množstvo*
a *MJ*. Pod ním:

| Tlačidlo | Použitie |
|---|---|
| **Presun** | preskladní označenú položku inam |
| **Oprava** | otvorí kartu označeného tovaru |
| **+** | pridá tovar na umiestnenie |
| **Iná lokácia** | návrat na skenovanie regálu |

Dostupnosť tlačidiel závisí od práv prihláseného používateľa.

### Rozpracované doklady

Vypíše doklady, ktoré prihlásený používateľ otvoril a nedokončil, vrátane
rozpracovanej inventúry. Tlačidlo *Všetky rozprac.* prepne na doklady
rozpracované kýmkoľvek.

Je to kontrola po každej operácii: **ak sa stav po operácii nezmenil,
doklad pravdepodobne zostal rozpracovaný.**

## E.5 Inventúra v termináli

Inventúru zakladá kancelária (kapitola 8), v hale sa iba počíta. Terminál
ju vedie rovnako ako príjem či výdaj, takže skladník nemusí prepínať
myslenie.

### Výber inventúry

Po vstupe sa zobrazia **rozpracované inventúry** aktívneho skladu so
stĺpcami `#`, *Číslo*, *Sklad* a *Inventúra* (vrátane postupu
„spočítaných / celkom"). Slepá inventúra je označená.

| Tlačidlo | Čo robí |
|---|---|
| **Nový** | inventúry, ktoré ešte nikto nezačal počítať |
| **Všetky inventúry** | obidve skupiny |
| **Výber** | otvorí označenú inventúru |
| **Zrušiť** | vymaže všetky zápisy na označenej inventúre |

Pri prvom otvorení si terminál sám pripraví položky zo stavu skladu
a inventúra prejde do stavu *Počíta sa*.

### Počítanie

```
naskenuj REGÁL
 └ naskenuj TOVAR  → Umiestnenie (pevné) · Množstvo · OK
                      · po zápise skočí na ďalšiu nespočítanú položku regálu
                      · iný regál sa naskenuje kedykoľvek, lokácia sa prepne
                      · neznámy tovar sa zapíše ako NÁLEZ
```

Hore je regál a počet spočítaných položiek, pod ním aktuálna položka.
Tlačidlá `<-` a `->` listujú položkami regálu, `…` otvorí celý zoznam
a *Iný regál* sa vráti na skenovanie regálu.

> **Slepá inventúra nikde neukáže systémový stav.** Ani na karte položky,
> ani v zozname. Počítajúci musí napísať, koľko naozaj napočítal – inak
> by sa čísla len odklikali a inventúra by nič neoverila.

### Funkcie inventúry

| Voľba | Čo robí |
|---|---|
| Informácie hlavičky | číslo, sklad, dátum, spôsob, priebeh, prebytok a manko |
| Položky inventúry | všetky riadky s filtrom `F` na nespočítané |
| Nasnímané položky (N) | len spočítané, s možnosťou opravy |
| Nasnímané položky Σ | súčet za celú inventúru, jeden riadok na tovar |
| Zmena regálu | vráti sa na skenovanie regálu |
| Zrušiť zápis položky | vynuluje zápis na aktuálnej položke |

V zozname položiek sú navyše **Vykryť** a **Vykryť všetky nespočítané** –
zapíšu systémový stav bez počítania. Pri slepej inventúre sú zošednuté.

### Ukončenie

Tlačidlo *Generuj* je dostupné, až keď je spočítané všetko. Ukáže, koľko
položiek má prebytok a koľko manko, a po potvrdení vytvorí doklady
inventúrneho prebytku a manka a rovno ich zrealizuje na sklad.

Rozpracovanú inventúru možno kedykoľvek **odložiť** a vrátiť sa k nej.

## E.6 Terminál ako aplikácia (PWA)

Terminál sa dá nainštalovať na plochu a spúšťať bez panela prehliadača –
na displeji zostane viac miesta na zoznamy.

V hlavnom menu sa objaví tlačidlo *Nainštalovať na plochu* (Android/Chrome),
na iOS sa použije *Pridať na plochu* v ponuke prehliadača.
Inštalácia vyžaduje **HTTPS** (výnimkou je `localhost`).

> **Zámerne to nie je plne offline aplikácia.** Ukladá sa len vzhľad
> (CSS, JavaScript, ikony), aby sa terminál spustil okamžite aj pri slabom
> signáli. Doklady a zásoby idú **vždy zo servera** – so starými číslami by
> skladník robil chyby. Pri výpadku sa zobrazí zrozumiteľná stránka a skeny
> podrží fronta v prehliadači, ktorá ich odošle po obnovení spojenia.

\newpage

# Rýchly prehľad

## Denná prevádzka

| Chcem… | Kde |
|---|---|
| prijať tovar | *Doklady → Nová príjemka*, potom skener *Príjem* |
| vydať tovar | *Doklady → Nová výdajka*, potom skener *Výdaj* |
| presunúť v sklade | skener *Zmena umiestnenia* |
| zistiť, kde všade tovar leží | skener *Kontrola* – naskenovať tovar |
| vidieť obsah regálu | skener *Kontrola* – naskenovať regál |
| zadať kód, ktorý nejde naskenovať | skener – tlačidlo ⌨ |
| objednať u dodávateľa | *Objednávky → Nová → Návrh z podlimitných* |
| spočítať sklad | *Sklad → Inventúry → Nová* (slepá), potom skener *Inventúra* |
| prepočítať rozdiely | inventúra → *Prepočítať rozdiely*, skener *Prepočítanie rozdielov* |
| nahlásiť chybu skenera | skener *Nastavenia → Diagnostika → Nahlásiť problém* |
| nájsť čokoľvek | Ctrl+K |

## Správcovské úkony

| Chcem… | Príkaz alebo cesta |
|---|---|
| zálohovať | `php tools/backup.php` |
| overiť zásoby | `php tools/check_integrity.php` |
| overiť poštu | `php tools/test_mail.php adresa@firma.sk` |
| aktualizovať systém | *meno vpravo hore → Aktualizácia systému* |
| ručne dorovnať databázu | `mysql … < install/wms.sql` |
| obmedziť počet skenerov | *Číselníky → Skenery → Najviac* |
| vynulovať alebo vymazať sklad | *Správa systému → Vymazanie a reset dát* |
| nastaviť, čo smie skladník v skeneri | *Správa → Používatelia → tlačidlo s čiarovým kódom* |
| pozrieť hlásenia zo skenerov | *Číselníky → Skenery → Hlásenia problémov* |
| odhlásiť stratené zariadenie | *Správa → Používatelia* alebo *Môj profil → Prihlásené zariadenia* |
| pridať človeka | *Správa systému → Používatelia* |
| obmedziť na sklad | *Správa → Používatelia → ikona domčeka* |
| uzavrieť mesiac | *Správa → Spoločnosť → Uzávierka* |
