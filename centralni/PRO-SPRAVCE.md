# Evidence barev: instalace centrální verze

Webová aplikace pro evidenci barev ve skladu firmy ALUKOMAX s.r.o. (Železný Brod). Všichni uživatelé pracují se stejnými daty v jedné databázi na serveru. Přihlašují se jménem a PINem.

## Požadavky

- **PHP 8.1 nebo novější** s rozšířeními `pdo_sqlite` a `mbstring` (na většině serverů a webhostingů jsou zapnutá). Jiná rozšíření ani Composer nejsou potřeba.
- Libovolný webový server s PHP: Apache, nginx s PHP-FPM, IIS nebo běžný webhosting.
- **Právo zápisu** pro webový server do složky s daty (výchozí `data/`).
- **HTTPS s důvěryhodným certifikátem** (např. Let's Encrypt). Bez HTTPS nepůjde skenovat kamerou telefonu a PINy by šly po síti nešifrovaně.
- Databázový server (MySQL apod.) potřeba **není**. Databáze je jeden soubor SQLite.

## Obsah balíčku

| Soubor | Účel |
|---|---|
| `index.html` | Aplikace (rozhraní) |
| `api.php` | Serverová část: přihlášení, data, zálohy |
| `config.php` | Nastavení: cesta k datům a zálohám, délka přihlášení |
| `reset-pin.php` | Nouzové nastavení PINu z příkazové řádky |
| `zxing.min.js` | Čtečka čárových kódů pro telefony bez vestavěné čtečky (iPhone). Knihovna ZXing 0.23.0, licence Apache-2.0 |
| `data/` | Sem se při prvním spuštění vytvoří databáze `evidence-barev.sqlite` |
| `.htaccess`, `data/.htaccess`, `data/web.config` | Zákaz přístupu k databázi z webu (Apache, IIS) |

## Instalace

1. Nahrajte obsah složky do webové složky, např. `/var/www/barvy/` → `https://barvy.firma.cz/`.
2. Nastavte právo zápisu pro webový server do složky `data/` (Linux: `chown www-data data`, Windows/IIS: zápis pro `IIS_IUSRS`).
3. **Zabezpečte složku s daty.** Databáze nesmí jít stáhnout z webu. Doporučené řešení je přesunout ji mimo webovou složku: v `config.php` nastavte `data_dir` (např. `/var/lib/evidence-barev`) a `backup_dir`. Pokud zůstane v `data/`:
   - **Apache:** chrání ji přiložený `.htaccess` (musí být povoleno `AllowOverride`).
   - **IIS:** chrání ji přiložený `data/web.config`.
   - **nginx:** `.htaccess` nečte, doplňte do konfigurace:
     ```nginx
     location ^~ /data/ { deny all; }
     location ~ \.(sqlite|sqlite-wal|sqlite-shm|md)$ { deny all; }
     add_header X-Frame-Options "DENY" always;
     add_header Content-Security-Policy "frame-ancestors 'none'" always;
     ```
   Ověření: adresa `https://…/data/evidence-barev.sqlite` musí vracet chybu 403 nebo 404, ne soubor.
4. Otevřete aplikaci v prohlížeči. Při prvním spuštění se zobrazí **„První spuštění“**: zadejte jméno a PIN prvního **správce**. Tento krok jde provést jen jednou, proto ho udělejte hned po nahrání.
5. Správce přidá ostatní uživatele v **Správa → Uživatelé**.

Pokud server stojí za reverzní proxy, která ukončuje HTTPS, nastavte v `config.php` `'trust_proxy' => true`. Jinak prohlížeč neuloží zabezpečené přihlašovací cookie.

## Role

| | Skladník | Správce |
|---|:-:|:-:|
| Prohlížet sklad, hledat, skenovat, tisknout štítky | ✔ | ✔ |
| Vážit, přidávat a upravovat barvy | ✔ | ✔ |
| Přehled spotřeby za období | ✔ | ✔ |
| Vyřazovat položky (historie zůstává v databázi) | | ✔ |
| Stornovat chybné poslední vážení (zůstane v historii) | | ✔ |
| Spravovat uživatele, stahovat zálohu, importovat data | | ✔ |

## Zálohy

- **Automaticky:** jednou denně (při prvním použití aplikace v daný den) se databáze zkopíruje do `backup_dir` jako `evidence-barev_RRRR-MM-DD.sqlite`. Uchovává se posledních 30 záloh (`backup_keep`). Doporučujeme nastavit `backup_dir` na jiný disk nebo NAS a složku zahrnout do běžného zálohování serveru.
- **Ručně:** správce může kdykoli stáhnout zálohu ve formátu JSON tlačítkem **Stáhnout zálohu**.
- **Obnova databáze ze zálohy:** zastavte web (nebo zajistěte, aby aplikaci nikdo nepoužíval), v `data_dir` smažte `evidence-barev.sqlite`, `evidence-barev.sqlite-wal` a `evidence-barev.sqlite-shm`, zkopírujte vybranou zálohu jako `evidence-barev.sqlite` a web znovu spusťte.

## Inventura a hromadný import z Excelu

Aplikace startuje s prázdnou databází. Barvy lze zadávat přímo v aplikaci, nebo hromadně z Excelu:

1. Inventura se zapisuje do šablony `inventura-barev-sablona.xlsx` (list **Inventura**, návod je na listu **Návod**). Jeden řádek = jeden druh barvy. Povinný je název a množství v kg.
2. Správce se přihlásí a v panelu **Správa** klikne na **Importovat z Excelu**. Lze nahrát `.xlsx`, `.csv` nebo zálohu `.json`.
3. Pokud soubor obsahuje chyby (chybí název, množství není číslo), aplikace vypíše čísla řádků a **nenahraje nic**. Po opravě se soubor nahraje znovu.
4. Každá barva dostane automaticky kód štítku. Štítky se vytisknou tlačítkem **Tisk štítků**.

Import nic nepřepíše. Barvy, které už v evidenci jsou (stejný kód štítku, nebo stejný název + kód barvy + výrobce), přeskočí a vypíše je. Omylem nahraný stejný soubor tedy nic nezdvojí.

## Zapomenutý PIN

- Uživateli nastaví nový PIN správce v **Správa → Uživatelé → Upravit**.
- Pokud zapomene PIN jediný správce, nastavte nový z příkazové řádky serveru ve složce aplikace (příklad nastaví PIN `1234` uživateli `Jan`, účet zároveň aktivuje a zruší blokaci přihlášení):
  ```
  php reset-pin.php "Jan" 1234
  ```
  Skript `reset-pin.php` funguje jen z příkazové řádky, z webu vrací 404.

## Bezpečnost

- PINy jsou uložené jako hash (bcrypt), přihlášení drží zabezpečené cookie (HttpOnly, SameSite=Strict, Secure při HTTPS).
- Po 10 neúspěšných pokusech o přihlášení k jednomu jménu (nebo 20 z jedné IP adresy) se přihlašování na 15 minut zablokuje. Po 30 neúspěšných pokusech za 24 hodin se jméno zablokuje do druhého dne. Dřív ho odblokuje správce nastavením nového PINu.
- Aplikace nenačítá nic z cizích serverů a nedá se vložit do cizí stránky (Content-Security-Policy, X-Frame-Options).
- Za reverzní proxy vidí aplikace jako adresu všech uživatelů adresu proxy, takže limit 20 pokusů z jedné IP platí pro všechny dohromady. Limit na jméno funguje normálně.
- Pokud má být aplikace dostupná z internetu, doporučujeme ji navíc omezit na firemní síť nebo VPN. Čtyřmístný PIN je pohodlný ve skladu, ale není to silné heslo.

## Test po instalaci (cca 15 minut)

- [ ] Adresa začíná `https://` a prohlížeč nehlásí chybu certifikátu.
- [ ] `…/data/evidence-barev.sqlite` nejde stáhnout (403/404).
- [ ] Vytvořit správce, přidat uživatele „Test“ jako skladníka.
- [ ] Na PC přidat barvu. Na telefonu (přihlášen jako „Test“) se do 30 sekund objeví.
- [ ] Na telefonu zapsat vážení. V detailu barvy je v historii vidět, kdo vážil.
- [ ] Android (Chrome) i iPhone (Safari): „Skenovat štítek“ načte vytištěný štítek.
- [ ] Tisk štítku na tiskárně štítků 100 × 60 mm (okraje „Žádné“, měřítko 100 %).
- [ ] Druhý den ověřit, že ve složce záloh přibyl soubor `evidence-barev_RRRR-MM-DD.sqlite`.
- [ ] Na závěr testovací položky vyřadit a testovacího uživatele deaktivovat.
