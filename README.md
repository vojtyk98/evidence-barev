# Evidence barev · prototyp

> **Pro ostrý provoz použijte centrální verzi ve složce `centralni/`.** Má jednu společnou databázi pro všechny uživatele, přihlašování a automatické zálohy. Návod k instalaci je v `centralni/PRO-SPRAVCE.md`. Tento soubor popisuje původní verzi (`index.html` v této složce), která ukládá data jen do prohlížeče.

Responzivní samostatná webová stránka pro evidenci skladových barev.

## Spuštění

Otevřete `index.html` v aktuálním webovém prohlížeči. Není potřeba instalace ani sestavení projektu.

## Co prototyp umí

- Přidávat a upravovat položky včetně kódu barvy, výrobce, umístění a minimální zásoby.
- Automaticky přidělit jedinečný kód štítku `BAR-...` a vyhledávat podle názvu, interního kódu, kódu barvy, výrobce nebo umístění.
- Zaznamenávat zvážený zůstatek, změnu proti předchozímu vážení a poznámku; zobrazit historii.
- Upozornit na položky pod nastaveným minimem.
- Vytisknout jeden štítek nebo všechny štítky ve skladu na tiskárně štítků **100 × 60 mm** (jeden štítek na stránku). Štítek obsahuje název, výrobce a kód barvy, čárový kód Code 128, čitelný kód, umístění a minimální zásobu.
- Skenovat štítek kamerou telefonu, pokud prohlížeč podporuje čtení Code 128; kód lze vždy také zadat ručně.
- Stáhnout zálohu všech dat (včetně historie vážení) jako soubor `evidence-barev-zaloha_RRRR-MM-DD_HHMM.json` a obnovit ji tlačítkem „Obnovit ze zálohy“. Obnova po potvrzení **nahradí** data v aktuálním prohlížeči; poškozený soubor nebo duplicitní kódy štítků obnovu zastaví beze změny dat. Pokud je poslední záloha starší než 7 dní (nebo žádná není), panel zálohy na to upozorní.

## Tisk štítků

V tiskovém dialogu zvolte tiskárnu štítků a nastavte:

- formát papíru **100 × 60 mm** (pokud ho ovladač nenabízí, založte vlastní formát v ovladači tiskárny),
- okraje **Žádné**, měřítko **100 %** / „Skutečná velikost“ (ne „Přizpůsobit stránce“),
- vypnout záhlaví a zápatí prohlížeče.

Při prvním tisku zkontrolujte, že se čárový kód dá načíst čtečkou i telefonem.

**Přechod na štítky 100 × 80 mm:** v `index.html` najděte řádek `const LABEL={w:100,h:60};` a změňte `60` na `80`. Rozvržení se přizpůsobí samo (čárový kód bude vyšší).

## Zálohování a přenos dat

Zálohujte pravidelně (např. po každém dni vážení) a soubor ukládejte mimo tento počítač (síťový disk, OneDrive, USB). Stejný soubor slouží i k přenosu dat do jiného prohlížeče nebo zařízení: na novém zařízení otevřete aplikaci a použijte „Obnovit ze zálohy“. Data se mezi zařízeními nesynchronizují automaticky – vždy platí ta, která byla obnovena naposledy.

## Historie změn

- 25. 11. 2026: čárový kód na tištěném štítku se nově přizpůsobí šířce štítku (dříve byl širší než štítek a jeho konec se ořízl). Přidán export a obnova zálohy. Původní verze je uložena jako `index.puvodni.html`.
- 4. 12. 2026: přidána centrální verze (`centralni/`, PHP + SQLite): společná data pro všechny, přihlášení jménem a PINem, role skladník/správce, záznam o tom, kdo vážil, automatické denní zálohy, import dat z této verze.
- 26. 11. 2026: tisk přepracován z archu A4 na samostatné štítky 100 × 60 mm (připraveno i pro 100 × 80 mm). Na štítku je místo aktuální hmotnosti uvedena minimální zásoba, protože vytištěná hmotnost po dalším vážení přestane platit.

## Provozní omezení

Toto je prototyp pro ověření workflow. Data se ukládají pouze do úložiště aktuálního prohlížeče na daném zařízení. Nejsou sdílená mezi zaměstnanci ani zálohovaná na serveru. Skenování kamerou v telefonu vyžaduje HTTPS a podporu prohlížeče. Pro firemní nasazení je potřeba doplnit přihlášení, sdílenou databázi, zálohy a hostování přes HTTPS.
