# AllStat

[English](README.md) | **Čeština**

[![Poslední verze](https://img.shields.io/github/v/release/ffscz/AllStat?label=verze)](https://github.com/ffscz/AllStat/releases/latest)
[![Licence GPLv3](https://img.shields.io/github/license/ffscz/AllStat?label=licence)](LICENSE)
[![Návod](https://img.shields.io/badge/n%C3%A1vod-online-2563eb)](https://ffscz.github.io/AllStat/)

![AllStat: statistiky webu a sociálních sítí na jednom místě, ve vaší vlastní databázi](.github/social-preview.png)

[![AllStat 1.6.0: plnění cílů a přehled kanálů na ukázkových datech](.github/tour-preview.webp)](https://ffscz.github.io/AllStat/#video)

[**Video prohlídka za 90 sekund (ukázková data, anglicky): přehled kanálů, zdroje dat, cíle, události, reklama, trychtýř, sociální sítě, upozornění a AI konektor.**](https://ffscz.github.io/AllStat/#video)
Hudba: [Hero Immortal](https://opengameart.org/content/hero-immortal), autor Trevor Lentz, licence [CC BY-SA 3.0](https://creativecommons.org/licenses/by-sa/3.0/).

Unifikovaný analytický dashboard: na jednom místě sbírá statistiky webu a sociálních sítí
a ukládá je do **vaší vlastní databáze**. Běží na běžném webhostingu s PHP a MySQL.

**Návod k instalaci, napojení služeb, připojení AI a aktualizaci: https://ffscz.github.io/AllStat/**

## Co umí

- **Zdroje dat:** Google Analytics 4, Google Search Console, Microsoft Clarity, Facebook, Instagram,
  Meta Ads, LinkedIn, YouTube, Google Ads, Microsoft Ads, TikTok Ads, OpenAI Ads, Bing Webmaster Tools,
  Google Business Profile, Google Merchant Center, Seznam Webmaster, import CSV z Meta Business Suite.
- **E-shop:** objednávky, tržby, noví a stálí zákazníci z WooCommerce, jejich útrata za celou dobu a kontrola,
  kolik nákupů zachytil GA4. Jen čtení; jména, e-maily ani adresy se neukládají.
- **E-mailový marketing:** kampaně a automatizace z Leadhubu a Ecomailu (doručení, otevření, prokliky,
  odhlášení, objednávky a tržby připsané kampaním), vývoj seznamů kontaktů a segmentů.
- **Reklama napříč platformami:** všechny reklamní účty vedle sebe (útrata v měně účtu, CTR, CPC, CPM, CPA,
  ROAS) a k tomu návštěvy, klíčové události a tržby, které GA4 přiřadilo každé platformě.
- **Více webů** pod jednou instalací, u každého uživatele lze omezit, které weby vidí.
- **Google účty:** jeden nebo víc Google účtů (agentura, klienti) a výběr webů z jejich GA4 a Search Console,
  bez opisování Property ID a Client ID.
- **Všechny weby** na jedné stránce: návštěvy, klíčové události, tržby a kliknutí z Googlu se srovnáním
  s předchozím obdobím.
- **Cíle:** měsíční a roční cíle webu s tempem plnění, prognózou konce období a stavem (cíl k dosažení
  nebo strop pro útratu a cenu za konverzi). Tempo se řídí stejným obdobím loni, když na to jsou data.
- **Události:** kampaně, změny webu a výpadky jako značky v grafech, aby výkyvy v datech měly vysvětlení.
- **Upozornění a týdenní souhrn** e-mailem (SMTP nebo PHP mail()), každý uživatel si vybere, co a kdy
  dostane. Volitelně i do kanálu v Microsoft Teams, Slacku nebo Discordu. Správcům chodí i systémové zprávy.
- **Růst kanálů** měsíc po měsíci napříč zdroji (Seznam Webmaster jako stránky v indexu), reporty, sdílené
  odkazy pro AI analýzu, datové feedy.
- **Jazyk rozhraní:** čeština, slovenština a angličtina, každý uživatel si vybere sám.
- **Připojení AI (MCP)** pro Claude a ChatGPT: jen ke čtení, souhrnná data bez osobních údajů,
  zapíná a ruší administrátor. Umí i srovnání reklamních platforem a hledání neobvyklých změn.
- **Bezpečnost:** šifrované přístupové tokeny (AES-256-GCM), dvoufázové ověření, přihlášení passkey, audit log.

## Požadavky

- PHP 8.1 nebo novější (doporučeno 8.3) s rozšířeními `pdo_mysql`, `curl`, `openssl`, `mbstring`, `json`, `ctype`
- MySQL 5.7.8+ nebo MariaDB 10.3+
- Apache nebo LiteSpeed (pravidla v `.htaccess`), HTTPS
- cron (stačí jednou denně)

## Instalace

1. Stáhněte poslední verzi z [Releases](https://github.com/ffscz/AllStat/releases): v části Assets soubor
   `allstat-X.Y.Z.zip`, ne „Source code“ (a ověřte ho podle `.sha256`).
2. Rozbalte ho a složku `allstat` nahrajte přes FTP na hosting.
3. Otevřete adresu složky v prohlížeči, spustí se instalační průvodce.
4. Průvodce vytvoří ve složce soubor `install-token.php`. Otevřete ho přes FTP nebo správce souborů
   a kód z řádku `KOD:` zadejte do pole Instalační kód. Bez něj instalaci nikdo cizí nedokončí.

Podrobný návod s obrázky je na [ffscz.github.io/AllStat](https://ffscz.github.io/AllStat/), vždy pro nejnovější
verzi. Celou instalaci na jedné stránce shrnuje [kontrolní karta](https://ffscz.github.io/AllStat/#karta),
návod jde vytisknout nebo uložit jako PDF.

## Aktualizace

**Od verze 1.2.0 jedním tlačítkem.** AllStat sám zjistí novou verzi (feed [`update.json`](update.json)),
administrátor ji uvidí v bočním panelu a nainstaluje ze stránky Aktualizace. Balíček je podepsaný
(ECDSA P-256, veřejný klíč je v `lib/updater.php`), bez platného podpisu se nic nenainstaluje.
Přepisované soubory se zálohují a předchozí verzi jde vrátit.

**Ručně (verze 1.1.0 a starší, nebo když PHP nesmí zapisovat do složky aplikace):** novou verzi nahrajte
přes stávající instalaci (stejné místo, přepsat soubory). Soubory `config.php` a `config-keys.php`
balíček neobsahuje, takže zůstanou beze změny. Databáze se při prvním otevření doplní sama (migrace jen
přidávají tabulky a sloupce, data nemažou). Postup je v [kapitole 8 návodu](https://ffscz.github.io/AllStat/#aktualizace).

## Repozitář

Repozitář obsahuje přesně to, co instalační balíček: žádné přístupové údaje ani klíče.
Každá verze je tag `vX.Y.Z` a vydání s instalačním ZIPem a kontrolním součtem (do verze 1.2.5 i s PDF
příručkou). Návod je ve větvi `gh-pages` a běží na GitHub Pages.
Konce řádků se v gitu nemění (`.gitattributes`), aby seděly kontrolní součty v `lib/manifest.json`.

Chyby a nápady hlaste přes [Issues](https://github.com/ffscz/AllStat/issues/new/choose), formulář se zeptá
na verzi a hosting. Bezpečnostní chybu prosím nehlaste veřejně, ale přes
[soukromé hlášení zranitelnosti](https://github.com/ffscz/AllStat/security/advisories/new), viz [SECURITY.md](.github/SECURITY.md).
Když chcete přispět kódem, přečtěte si nejdřív [CONTRIBUTING.md](.github/CONTRIBUTING.md) (česky v druhé půlce).

## Licence

[GNU GPL verze 3](LICENSE).
