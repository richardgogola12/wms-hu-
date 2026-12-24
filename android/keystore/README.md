# Podpisový kľúč aplikácie RGA WMS Skener

Na výslovné želanie vlastníka je kľúč uložený priamo v repozitári, aby
GitHub mohol aplikáciu podpísať a zverejniť bez ďalšieho nastavovania.

Pozor: repozitár je verejný, kľúč teda môže použiť ktokoľvek. Bezpečnejšie je
presunúť ho do tajomstiev repozitára (ANDROID_KEYSTORE_BASE64,
ANDROID_KEYSTORE_PASSWORD) – postup zostavenia ich použije prednostne.
Kľúč sa nesmie zmeniť, inak sa nainštalované skenery nebudú dať aktualizovať.
