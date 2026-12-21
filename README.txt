AllStat
=======

Přehledný nástroj, který na jednom místě sbírá statistiky vašeho webu a sociálních sítí
(Google Analytics 4, Search Console, Bing Webmaster Tools, Google Business Profile,
Google Merchant Center, Microsoft Clarity, Facebook, Instagram, LinkedIn, YouTube, Meta Ads,
Google Ads, Microsoft Ads, TikTok Ads, OpenAI Ads, WooCommerce, Leadhub, Ecomail) a ukládá je do vaší vlastní databáze. Data zůstávají u vás na hostingu.
Umí i cíle s tempem plnění, události v grafech, upozornění a týdenní souhrny e-mailem nebo do
Teams, Slacku a Discordu. Součástí je i připojení AI: asistenti Claude a ChatGPT si z AllStatu
mohou číst data (jen ke čtení, zapíná a ruší ho administrátor).

Licence: GNU GPL verze 3 (soubor LICENSE). Zdrojový kód a nové verze: https://github.com/ffscz/AllStat


Co potřebujete
--------------
 * webhosting s PHP 8.1 nebo novějším (doporučeno 8.3), HTTPS certifikátem a přístupem přes FTP
 * prázdnou databázi MySQL nebo MariaDB a uživatele, který k ní má plná práva
 * asi 15 minut času


Instalace ve zkratce
--------------------
 1. Nahrajte celou složku "allstat" přes FTP na svůj hosting (například do složky public_html).
 2. V administraci hostingu vytvořte prázdnou databázi a uživatele k ní.
 3. V prohlížeči otevřete adresu složky, například https://www.vase-domena.cz/allstat/
    (nebo adresu subdomény, když jste AllStat nahráli do její složky).
    Zobrazí se instalační průvodce.
 4. Průvodce vytvoří ve složce AllStatu soubor install-token.php. Otevřete ho přes FTP nebo
    správce souborů hostingu (v prohlížeči je prázdný) a kód z řádku "KOD:" opište do pole
    "Instalační kód".
 5. Vyplňte údaje o databázi, organizaci a administrátorovi, zvolte umístění připojení AI
    a klikněte na "Nainstalovat".
 6. Zálohujte soubory config.php a config-keys.php a nastavte denní cron podle pokynů na
    poslední stránce průvodce.

Instalaci dokončete hned po nahrání souborů. Bez instalačního kódu ji nikdo cizí dokončit
nemůže, ale dokud není hotová, průvodce zůstává otevřený.


Podrobný návod
--------------
Návod s obrázky, nastavením cronu, napojením služeb, aktualizací a řešením problémů je na webu:
https://ffscz.github.io/AllStat/
Je vždy pro nejnovější verzi a jde vytisknout nebo uložit jako PDF. Tento soubor můžete
po instalaci ze serveru smazat.


Změny ve verzi 1.7.4
--------------------
 * Uložená čísla už nejde přepsat nulou. Služby drží historii jen omezenou dobu a za starší dny
   vracejí nuly nebo nic, jindy přestane chodit jen jedna metrika (třeba tržby, na které účet
   ztratil právo). Kromě dneška se proto žádné uložené číslo nulou nepřepíše a jeho rozpad podle
   kampaní, zemí nebo zdrojů se nesmaže. Platí pro všechny zdroje. Zachované dny ukáže výsledek
   synchronizace. Na nulu klesne jen ojedinělá oprava, například odebraná konverze v jednom nebo
   dvou dnech, a její původní hodnota zůstane v záznamu synchronizace.
 * LinkedIn: historie se stahuje jen 12 měsíců zpět, víc LinkedIn nedává. Dřív stažení historie
   starší dny vynulovalo.
 * Instagram: dosah a noví sledující jsou u stejného dne jako v Business Suite. Verze 1.5.4 až
   1.7.3 je ukládaly o den dřív, součty za měsíc byly správně. Uložený dosah se při první
   synchronizaci po aktualizaci sám stáhne znovu. Noví sledující starší než 28 dní zůstanou
   o den dřív, Meta je zpětně nedává.
 * Google Analytics: když účet Google nemá právo na tržby, řekne to výsledek synchronizace.
 * WooCommerce a Leadhub: prázdná odpověď nesmaže uložené objednávky ani statistiky kampaní.
 * Příspěvky: chybějící počet lajků, komentářů nebo sdílení nevynuluje uložená čísla.
 * Dvě stahování stejného napojení najednou si nepřekážejí, druhé chvíli počká. Když první
   mezitím neskončí, ohlásí, že to máte zkusit později.
 * Dlouhá zpráva v záznamu synchronizace už neoznačí hotové stažení za chybu.


Změny ve verzi 1.7.3
--------------------
 * Bezpečnost přihlášení: přihlášení platí jen v instalaci, ve které vzniklo. Na hostingu,
   kde víc aplikací sdílí úložiště přihlášení, mohl AllStat přijmout i přihlášení z jiné
   aplikace. Aktualizaci doporučujeme všem. Po ní se každý jednou znovu přihlásí.
 * Přihlášení: požadavek z druhé záložky ve chvíli přihlašování už uživatele neodhlásí.
 * Google Analytics: kanály, stránky, země a další rozpady se při novém stažení dne nahradí
   celé, staré řádky se už nesčítají s novými.
 * Meta Ads: nákup se počítá jednou, dřív se mohl započítat pod každým názvem, který Meta
   pro tutéž událost posílá. Stahují se všechny stránky výsledků.
 * Kampaně, sestavy a hledané výrazy se stejným názvem se sčítají, dřív zůstala jen poslední
   hodnota. Týká se Google Ads, Meta Ads, Search Console, Bingu, Firemního profilu a Clarity.
 * Neúplná odpověď služby se ohlásí jako chyba synchronizace, neuloží se jako nula.
 * Reporty: sledující a další stavy ukazují poslední hodnotu, časy a podíly vážený průměr,
   stejně jako přehled. Dřív se sčítaly po dnech.
 * Starší dny: cron přepočítá jen posledních 7 dní. Aby byla správně i starší čísla, stáhněte
   po aktualizaci u Google Analytics a Meta Ads znovu historii (Zdroje dat).

Změny ve verzi 1.7.2
--------------------
 * Microsoft Clarity: data se ukládají ke správnému dni. Clarity dává přes API jen
   posledních 24 hodin, dosud se zapsaly pod den stažení, takže noční cron uložil celý
   včerejšek pod nový den. Teď patří dni, do kterého spadá jejich větší část, a přesnější
   uložený den už pozdější stažení nepřepíše. Nejpřesnější je cron těsně po půlnoci.
 * Clarity, starší dny: dny uložené před aktualizací zůstanou posunuté. Návštěvy, uživatele,
   časy, frustrační signály, stránky, odkazy a prohlížeče opravíte importem jednodenních
   exportů CSV (Zdroje dat, Microsoft Clarity, Import CSV). Zařízení, operační systémy, země
   a kliknutí s chybou export nemá, u těchto dnů zůstanou z původního stažení.
 * Clarity, import CSV: nově bere i unikátní uživatele, celkový čas a frustrační signály.
   Údaje, které export nemá, už u dne nesmaže.
 * Clarity, vyčištění starých dat už nemaže platné metriky z API (zařízení, země,
   frustrační signály a další).

Změny ve verzi 1.7.1
--------------------
 * Nové: zdroj WooCommerce. Objednávky a tržby přímo z e-shopu, typická objednávka
   (medián i průměr), tržby bez DPH a dopravy, vrácené peníze, zdroje návštěv,
   stavy a měny. Stačí klíč jen pro čtení, v e-shopu se nic neinstaluje ani nemění.
 * Noví a stálí zákazníci: kolik objednávek a tržeb udělali ti, kteří nakoupili poprvé,
   a ti, kteří se vrátili.
 * Zákazníci za celou dobu: kolik jich nakoupilo víckrát, za jak dlouho přichází druhý
   nákup, kdo už nenakupuje a kolik zákazník utratí do 90, 180 a 365 dní.
 * Odkud objednávky přišly: konkrétní zdroj (Google, Seznam, Facebook, ChatGPT…),
   nejen jeho typ. Neznámý název se ukáže až od pěti objednávek.
 * Kontrola měření: kolik skutečných objednávek zachytil Google Analytics.
 * WooCommerce je i v Přehledu, v cílech, v reportu Analyzovat s AI a v AI konektoru.
 * Soukromí: jména, e-maily, adresy ani telefony se neukládají. Zákazníka AllStat pozná
   podle otisku e-mailu. Smazáním napojení zmizí i všechny jeho objednávky.
 * Databáze: 1 nová tabulka pro objednávky, vytvoří se sama po aktualizaci.

Změny ve verzi 1.7.0
--------------------
 * Nové: zdroj Google Merchant Center. Kliknutí a zobrazení produktů na Googlu po dnech
   (neplacené záznamy i reklamy), kliknutí podle země a produktu a kliknutí na odkazy
   e-shopu. AllStat z účtu jen čte, produkty, ceny ani reklamy nemění.
 * Merchant Center, zdraví feedu: denní snímek schválených, omezených a neschválených
   produktů a produkty, které brzy vyprší. Každý problém má vysvětlení: co je špatně,
   proč, čeho se týká a jak ho opravit. Produkty, které Google našel na webu sám, jsou
   zvlášť.
 * Merchant Center, cena proti trhu: nejdražší a nejlevnější produkty proti průměrné
   ceně trhu. Ukáže se, když ceny trhu Google účtu dává.
 * Merchant Center, stažení do XLSX: všechny vlastní produkty s cenou, cenou trhu
   a stavem, každý feed a země na vlastním listu, se souhrnem a vysvětlivkami. Zvlášť jde
   stáhnout seznam produktů, které Google našel sám.
 * Upozornění: přibyly neschválené produkty, produkty, které brzy vyprší, a feed, jehož
   stav se nedaří stáhnout.
 * Merchant Center je i v Přehledu, v cílech, v reportu Analyzovat s AI a v AI konektoru
   (MCP). Kliknutí se překrývají se Search Console a GA4, proto se nikde nesčítají.
 * Před prvním použitím musí správce účtu jednou zaregistrovat projekt Google Cloud
   v Merchant Center. Postup je v návodu v kapitole Google Merchant Center.
 * Přehled: poznámka na kartě metriky už nekončí osamoceným slovem na posledním řádku.
 * Databáze: 3 nové tabulky pro Merchant Center, vytvoří se samy po aktualizaci.


Změny ve verzi 1.6.0
--------------------
 * Nové: Události. Kampaně, newslettery, změny webu, výpadky nebo svátky zapíšete k webu
   v menu Události nebo odkazem pod grafem. V grafech jsou vidět jako značky (vícedenní
   s pruhem) se seznamem Události v období. AI je dostane v reportu Analyzovat s AI
   a v AI konektoru u neobvyklých změn. Zapisuje administrátor, v Nastavení může zápis
   povolit i uživatelům.
 * Nové: Cíle s tempem plnění. Měsíční a roční cíle webu z katalogu metrik (návštěvy,
   konverze, tržby, hledání, útrata a výkon reklam, sociální sítě, e-maily a další), cíl
   k dosažení nebo strop, rovnoměrné nebo sezónní tempo podle loňska (jen z dostatečně
   hustých loňských dat), prognóza konce období a stav. Karta Plnění cílů je na Přehledu,
   v detailu zdroje a v Reklamě napříč platformami. Cíle jsou i v reportu Analyzovat s AI
   a v novém nástroji AI konektoru get_goals. Měsíční cíle jde zkopírovat na další měsíc.
 * Nové: Odesílání zpráv. Profily e-mailu (SMTP, PHP mail()) a webhooků (Microsoft Teams
   přes Workflows, Slack, Discord, obecný JSON), výchozí profil instalace a vlastní
   e-mailový profil nebo webhooky pro vybrané weby. Hesla a adresy webhooků se ukládají
   šifrovaně. Fronta zpráv s opakováním, limity služeb a přehledem stavu. Kopie databáze
   na jiném serveru nebo v jiné složce (staging, lokální vývoj) nic neodešle, ani přes
   nově založený profil, dokud správce odesílání z nového místa nepotvrdí. Pozastavené
   odesílání ukazuje každá stránka administrace.
 * Nové: Upozornění a týdenní souhrn. Každý uživatel si v Moje upozornění zapne zprávy
   o webech, ke kterým má přístup: upozornění na problémy s napojením, neobvyklé změny
   a cíle, které se zhoršily, a týdenní souhrn ve zvolený den (pondělí až pátek).
   E-maily jsou v jazyce příjemce a mají hlavičku List-Unsubscribe, správce ji může
   vypnout.
 * Nové: Systémové zprávy pro správce přes výchozí profil: nová verze AllStatu, cron,
   který po výpadku znovu naběhl, nedoběhlé nebo opakovaně selhávající stahování, zprávy,
   které se nepodařilo odeslat, a bezpečnostní události (nový správce, zapnutí a nové
   připojení AI, znovu použitý token AI, výměna šifrovacího klíče, zrušené 2FA, opakovaná
   neúspěšná přihlášení).
 * Cron: zprávy odcházejí po stažení dat. Volitelně druhá úloha jen pro frontu zpráv
   (outbox=1, z příkazové řádky --outbox) třeba každých 15 minut, aby opakované pokusy
   přišly včas. Návod je v kapitole 5 příručky.
 * Přehled: Seznam Webmaster má vlastní kartu a řádek v tabulce Měsíc po měsíci. Hlavní
   metrikou je počet stránek v indexu ke konci měsíce (stav, ne součet). Do žebříčku
   nejrychleji rostoucích kanálů, týdenního souhrnu ani neobvyklých změn nevstupuje.
 * Přehled: kanál napojený v rozběhnutém měsíci (třeba Clarity nebo Bing Webmaster)
   ukáže na kartě hodnotu tohoto měsíce a dny s daty místo pomlčky. Do růstu se
   rozběhnutý měsíc dál nepočítá.
 * AI konektor (MCP): nový nástroj get_goals, detect_changes vrací i události v okně
   změny.
 * Bezpečnost: změna hesla, 2FA nebo režimu passkey a vypnutí účtu odhlásí ostatní
   přihlášení, přihlášení platí nejdéle 12 hodin. Limity přihlášení a kódů 2FA platí
   i pro souběžné pokusy a pro účet (z obvyklé adresy se majitel přihlásí dál).
 * Bezpečnost: za Cloudflare nebo jinou proxy nastavte v config.php
   security.trusted_proxies, AllStat pak pozná skutečnou adresu návštěvníka a HTTPS.
 * Bezpečnost: rotace šifrovacího klíče nepřijde o dosavadní klíč ani při chybě,
   veřejným výchozím klíčem už nejde nic uložit a stará nešifrovaná tajemství se po
   aktualizaci zašifrují.
 * Bezpečnost: připojení AI platí jen s 2FA, změna adres a zapnutí připojení AI chce
   heslo a kód z aplikace, ukradený obnovovací token z jiného místa připojení odvolá.
 * Bezpečnost: odkaz datového feedu se ukáže jen při vytvoření (ukládá se jen jeho
   otisk) a může mít platnost; SMTP jen na veřejné servery nebo localhost a porty
   25, 465, 587, 2525; aktualizace ověřuje a rozbaluje tatáž data a návrat na starší
   verzi chce potvrzení.
   Po návratu na verzi 1.5.x je potřeba datové feedy vytvořit znovu.
 * Databáze: 7 nových tabulek (události, cíle, profily odesílání, přiřazení k webům,
   webhooky webů, odběry a fronta zpráv), vytvoří se samy po aktualizaci.

Změny ve verzi 1.5.10
---------------------
 * Ecomail: detail kampaně a automatizace po kliknutí na název. Ukáže doručenost, míru
   prokliku z otevření (CTOR), nejklikanější odkazy, poštovní klienty, systémy, země,
   strojová otevření, trvale a dočasně nedoručené, cílové seznamy a odkaz na webovou verzi.
 * Ecomail: noví a odhlášení odběratelé po dnech a zdroj přihlášení (formulář, import, API).
   Počítají se z historie kontaktů i zpětně před napojením, ukládají se jen denní počty,
   žádné e-maily. Graf ukazuje vedle odeslaných e-mailů i nové odběratele.
 * Ecomail: zdraví seznamů (nepotvrzení, odhlášení, nedoručitelní, stížnosti na spam),
   segmenty s počty a zdraví účtu (ověření odesílacích domén, potvrzovací a transakční
   e-maily za 6 měsíců). Automatizace mají sloupce Spuštěno a Dokončeno.
 * Ecomail: zkušební rozesílky s méně než 10 příjemci jsou skryté z tabulky kampaní
   i z nejlepších kampaní, jde je zobrazit odkazem. V souhrnech období zůstávají.
 * Ecomail: seznamy čerstvě napojeného účtu se ukážou hned, ne až další den.
 * Analyzovat s AI: report obsahuje data, která ukazuje detail zdroje. U Ecomailu
   odběratele, zdroje přihlášení, zdraví seznamů a účtu a detail nejlepších kampaní,
   u Google Ads, OpenAI Ads a TikTok Ads kampaně (dřív jen Microsoft Ads), u Seznam
   Webmaster vývoj indexace, týdenní vývoj Bingu a Google Business Profile. Tlačítko je
   i na pohledu Reklamy. Odkazy z e-mailů se čistí od parametrů a osobních údajů.
 * AI konektor (MCP): get_source_metrics vrací u Ecomailu odkazy, klienty, země,
   odběratele, zdroje přihlášení a zdraví účtu.
 * Oprava: Seznam Webmaster s platným klíčem, který zatím nemá data (HTTP 204), už při
   testu připojení ani při syncu nehlásí chybu.

Změny ve verzi 1.5.9
--------------------
 * Nové: přihlášení passkey (otisk prstu, obličej nebo PIN zařízení) bez hesla. Passkey si
   přidá každý uživatel se zapnutým 2FA na stránce Dvoufaktorové ověření po zadání hesla
   a kódu z aplikace, nejvýš 10 na účet. Uživatel si zvolí, jestli passkey stačí, nebo jestli
   po něm chce ještě kód z aplikace. Heslo s kódem a záložní kódy fungují dál.
 * Passkey jde přejmenovat a smazat. Reset 2FA, nové heslo nastavené administrátorem
   a smazání účtu smažou i passkeys účtu. Přidání, přihlášení, neúspěchy a změny jsou
   v auditu, neúspěšná přihlášení passkey se počítají do stejného limitu jako heslo.
 * Passkey funguje jen na adrese s doménovým jménem přes HTTPS. U instalace v podsložce
   webu (například example.org/allstat) patří passkey celé doméně, proto AllStat doporučí
   režim s kódem z aplikace.
 * Ověření passkey dělá přibalená knihovna lbuchs/WebAuthn 2.2.0 (licence MIT), AllStat
   k ní přidává přísnější kontroly: přesná adresa, povinné ověření uživatele v zařízení,
   jednorázová výzva a počítadlo podpisů.
 * Oprava: návratová adresa po přihlášení se zpětným lomítkem nebo řídicím znakem (třeba
   tabulátorem) mohla u instalace v kořeni webu vést na cizí web.

Změny ve verzi 1.5.8
--------------------
 * Nové: kategorie zdrojů E-mailový marketing se zdroji Leadhub a Ecomail. AllStat stáhne
   odeslané kampaně, A/B testy a SMS kampaně s čísly za celou dobu (doručeno, otevření,
   prokliky, odhlášení, nedoručené, stížnosti na spam, objednávky a tržby), automatizace
   a pop-upy, denní stav seznamů kontaktů a u Leadhubu i velikost segmentů. Detail zdroje
   ukazuje dlaždice s grafem, kampaně v období, automatizace, seznamy a segmenty.
 * Leadhub: objednávky připsané kampaním podle zvoleného atribučního modelu. V souhrnu se
   každá objednávka počítá jednou, i když ji Leadhub připíše více kampaním. AllStat ukládá jen
   otisk čísla objednávky, žádné údaje zákazníka. Stačí jeden API token s oprávněními
   campaigns:read, jobs:read, orders:read, interest_lists:read, subscriptions:read a
   segments:read.
 * Ecomail: konverze a jejich hodnota z kampaní, počítané ke dni odeslání kampaně.
 * Připojení AI a report pro AI: e-mailové kampaně v get_source_metrics, nové datasety
   email_campaigns a email_automations v query_data, oddíl E-mailový marketing v reportu
   s vývojem po týdnech a návštěvami webu z e-mailů podle GA4, e-mail v Růstu kanálů
   a v detect_changes.
 * Stahování historie e-mailových zdrojů pokračuje po dávkách, dokud není hotovo. Kampaň,
   kterou poskytovatel opakovaně odmítne nebo u které selže, se odloží a nezdrží ostatní.

Změny ve verzi 1.5.7
--------------------
 * Oprava: tlačítka „Přidat účet“ a „Obnovit připojení“ v Google účtech a „Připojit přes
   Facebook“ v Připojit Meta nic nedělala. Bezpečnostní pravidlo prohlížeče (Content Security
   Policy) zablokovalo přechod na přihlášení Googlu a Facebooku. Na těchto dvou stránkách teď
   smí formulář vést kromě AllStatu i na přihlášení Googlu, resp. Facebooku, ostatní stránky
   zůstávají beze změny.
 * Bezpečnost: u instalace v kořeni webu (například subdoména) šlo po přihlášení přesměrovat
   na cizí web adresou v parametru next. Návratová adresa teď smí vést jen dovnitř AllStatu.

Změny ve verzi 1.5.6
--------------------
 * Microsoft Clarity: když Clarity neodpoví (chyba 502, 503 nebo 504 na straně Microsoftu),
   synchronizace i test napojení to řeknou srozumitelně, místo nic neříkající chyby „HTTP 0“.
   Na odpověď se čeká až 90 s (dřív 60 s, test napojení 20 s). Chybějící dny jde doplnit
   přes Import CSV (denní).
 * Když se s Clarity nepodaří navázat spojení, hláška nově uvádí i důvod (například vypršel
   časový limit) a jak dlouho pokus trval.
 * Připravenost na PHP 8.4 až 8.6: odstraněna upozornění na zastaralé funkce (CSV, curl,
   obrázky, instalační průvodce).

Změny ve verzi 1.5.5
--------------------
 * Nový zdroj Bing Webmaster Tools: kliknutí a zobrazení z hledání Bing, nejčastější dotazy
   a stránky, procházení robotem, stránky v indexu a zpětné odkazy. Stačí API klíč z Bing
   Webmaster Tools (Nastavení → Přístup k API).
 * Nový zdroj Google Business Profile: zobrazení profilu firmy v Google hledání a Mapách,
   kliknutí na web, hovory, trasy a hledané výrazy. Google musí přístup k API nejdřív schválit
   (formulář „Application for Basic API Access“, profil ověřený aspoň 60 dní), návod je u napojení.
 * Nový zdroj TikTok Ads: útrata, zobrazení, kliknutí, konverze a kampaně. Vývojářskou aplikaci
   musí schválit TikTok (App review), pak se účet připojí přes OAuth.
 * U služeb, kde přístup k API schvaluje provider (Google Business Profile, TikTok Ads, LinkedIn,
   Google Ads, Microsoft Ads), je u napojení upozornění, o co a kde požádat.
 * Nový pohled Reklama napříč platformami (Přepnout zdroj): všechny reklamní účty vedle sebe,
   útrata v měně účtu, podíl na útratě, CTR, CPC, CPM, konverze, CPA a ROAS, a vedle toho návštěvy,
   klíčové události a tržby, které GA4 přiřadilo každé platformě. Útrata se sčítá jen v rámci jedné
   měny a konverze platforem se nesčítají (každá platforma je počítá po svém).
 * Tržby podle zdroje: Google Analytics 4 nově ukládá tržby u kanálů a kampaní (UTM). Starší dny
   doplní „Stáhnout historii“ u napojení GA4.
 * Oprava: Google Ads a Meta Ads ukazovaly útratu vždy v Kč. Měna se nově čte z účtu, takže účet
   v eurech má útratu v EUR (projeví se po další synchronizaci).
 * Připojení AI (MCP): nové nástroje compare_ad_platforms (srovnání reklamních platforem) a
   detect_changes (neobvyklé změny proti typickému týdnu nebo měsíci) a data nových zdrojů.
 * Oprava: připojení AI (Claude, ChatGPT) nešlo nově povolit, protože tlačítko Povolit se kvůli
   chybě ve formuláři s kódem 2FA bralo jako zamítnutí (od verze 1.5.3). Stejná chyba od verze 1.5.2
   rušila tlačítko Vygenerovat nový kód při nastavování 2FA.
 * Připojení AI hned po přihlášení už nežádá druhý kód 2FA: přihlášení kódem z aplikace nejvýš před
   5 minutami, které připojení samo vyvolalo, poslouží pro jeden souhlas. Jinak se kód na stránce
   souhlasu zadává jako dřív.
 * Databáze: nové sloupce pro tržby a nové zdroje, vytvoří se samy po aktualizaci.

Změny ve verzi 1.5.4
--------------------
 * Facebook a Instagram: dosah jako v Meta Business Suite, tedy různí lidé za posledních 28 dní
   a za kalendářní měsíc (dosud součet denních dosahů, který stejného člověka počítal každý den
   znovu). Výchozí období přehledů je 28 dní do včerejška. Přehled (Růst kanálů) ukazuje u Facebooku
   a Instagramu měsíční dosah jako různé lidi, jakmile ho má pro všechny zobrazené měsíce.
 * Oprava: denní hodnoty z Meta (dosah, zobrazení, sledující…) se ukládaly o den později, měsíční
   součty se proto od Business Suite lišily o 1 až 2 %. Po aktualizaci u každého napojení Facebooku
   a Instagramu klikněte na „Stáhnout historii“, přepíše dny správně a doplní dosah za měsíce.
 * Facebook: nové karty Reakce, Doba sledování videí a Zhlédnutí videí, noví sledující jako unikátní
   lidé. Instagram: karty Zobrazení, Interakce a Odhlášení, rozpad za posledních 28 dní (sledující
   a nesledující, typ obsahu) a demografie lidí, kteří reagovali.
 * Náhledy obrázků u příspěvků a stories (malé JPEG, kolem 5 kB, ukládají se na server).
 * Meta: hromadné dotazy přes Graph Batch API místo ukončovaného tvaru ?ids=.
 * Upozornění v nápovědě: Meta počítá den v kalifornském čase, krátká období se proto od Business
   Suite mohou lišit o pár jednotek.
 * LinkedIn: verzované REST API (LinkedIn-Version 202606, platí do června 2027), neverzované /v2
   LinkedIn ukončil. Uložená napojení se převedou sama.
 * Google Analytics 4: metrika keyEvents místo ukončené conversions.
 * Nový zdroj OpenAI Ads (reklamy v ChatGPT): útrata, zobrazení, kliknutí, konverze a kampaně.
   Potřebuje API klíč Správce reklam (Ads Manager API key), konverzní klíč nestačí.
 * Analyzovat s AI a připojení AI (MCP) dostávají všechny nové údaje.
 * Databáze: nový sloupec pro náhledy příspěvků a zdroj OpenAI Ads, vytvoří se samy po aktualizaci.

Změny ve verzi 1.5.3
--------------------
 * Připojení AI (Claude, ChatGPT) se nově povoluje i kódem z autentizační aplikace. U administrátora
   se zapnutým 2FA už převzaté přihlášení v prohlížeči ani se znalostí hesla nestačí na připojení,
   které běží až 180 dní. Dosavadní připojení fungují dál. Doporučujeme zapnout v Nastavení povinné
   2FA pro všechny.
 * Zapnutí 2FA chce heslo, když od přihlášení heslem uběhlo víc než 10 minut.
 * Uživatelé: vytvoření účtu, nové heslo jinému uživateli, povýšení na administrátora (i znovuzapnutí
   vypnutého administrátora) a reset cizího 2FA se potvrzují heslem a kódem z aplikace administrátora
   (bez 2FA jen heslem). Reset cizího 2FA je nově na stránce úpravy uživatele; úprava jména, webů nebo
   vypnutí účtu potvrzení nepotřebuje.
 * Databáze beze změny.

Změny ve verzi 1.5.2
--------------------
 * Záložní kódy pro dvoufaktorové ověření: 10 jednorázových kódů pro přihlášení bez telefonu. Ukážou
   se jednou po nastavení 2FA (kopírovat nebo stáhnout jako .txt). Kdo už 2FA má, vygeneruje si je
   na stránce Dvoufaktorové ověření, kde vidí i počet zbývajících kódů; nové kódy vyžadují heslo
   a kód z aplikace (samotná otevřená session s heslem nestačí).
   Přihlašovací stránka počet kódů neukazuje, nabízí jen odkaz „Použít záložní kód“.
 * Pole pro kód 2FA má šest políček: kurzor po každé číslici přeskočí dál, vložený kód (Ctrl+V)
   i ručně dopsaná šestá číslice formulář odešlou samy.
 * Vlastní 2FA jde vypnout jen na stránce Dvoufaktorové ověření se zadáním hesla a kódu z aplikace
   nebo záložního kódu (dosud stačila otevřená session v Uživatelích). Reset smaže i záložní kódy
   a odpojí připojení AI.
 * Přepínač jazyka na přihlašovacích stránkách ukazuje celé názvy (Čeština, Slovenčina, English)
   a šipka už nepřekrývá text.
 * Databáze: nová tabulka allstat_totp_backup_codes, vytvoří se sama po aktualizaci.

Změny ve verzi 1.5.1
--------------------
 * Připojení AI (Claude, ChatGPT) může nově povolit jen administrátor s dvoufaktorovým ověřením. Kdo
   ho nemá, uvidí na stránce souhlasu odkaz na jeho nastavení a pak připojení v aplikaci zopakuje.
   Dosavadní připojení dál fungují; nastavení 2FA je ale (jako dosud) odpojí a je potřeba je připojit
   znovu. Na stránce AI konektory na to upozorní hláška.
 * Přístupový token připojení AI platí místo 8 hodin 1 hodinu. AI aplikace si ho obnovuje sama, nikdo
   se nemusí znovu přihlašovat. Vlastní hodnotu jinou než 8 hodin aktualizace nepřepíše.
 * Databáze: jen úprava nastavení mcp.access_ttl, doplní se sama po aktualizaci.

Změny ve verzi 1.5.0
--------------------
 * Nový vzhled celé administrace: postranní panel s přepínačem webu (od 8 webů s hledáním), horní
   lišta s drobečkovou navigací, stavem dat a uživatelskou nabídkou, světlý i tmavý motiv a písmo Geist
   (z vlastního serveru, bez externích služeb).
 * Přehled (Růst kanálů): souhrnné dlaždice, karty kanálů ve skupinách Web, Sociální sítě a Reklama,
   tabulka Měsíc po měsíci a vysvětlení výpočtu růstu.
 * Detaily zdrojů, Trychtýř a stránky správy jsou postavené ze stejných prvků; grafy berou barvy
   z motivu a po jeho přepnutí se překreslí.
 * Přihlášení, dvoufázové ověření, souhlas pro připojení AI a instalační průvodce mají nový vzhled.
 * Obsah stránek je zarovnaný k levému panelu a na širokém monitoru využije víc místa. Ovládání období
   v detailech zdrojů je pod názvem a popisek období má pevnou šířku, takže po přepnutí období nic
   neposkočí (ani v angličtině).
 * Vybraná záložka metriky nad grafem je podbarvená a má odznak „V grafu“. Dlouhé hodnoty se v záložce
   nezalamují: u Clarity je dovětek „relací (111×)“ a u YouTube minuty sledovaného času menším písmem.
 * Kontext pro AI má každý web vlastní (Administrace, AI konektory, karta Kontext pro AI): seznam webů
   s náhledem a stavem, úprava a uložení u každého webu zvlášť, při více webech hledání a filtr. Dosavadní
   společný popis z Nastavení se při aktualizaci zkopíruje ke všem webům, pak ho stačí u každého upravit.
   Připojení AI ho dostane u každého webu i na začátku reportu.
 * Graf v detailu Clarity, Meta Ads, Google Ads a Microsoft Ads se u delšího období sčítá po týdnech
   nebo měsících jako u ostatních zdrojů (dřív zůstal po dnech a nesouhlasil s nadpisem).
 * Report pro AI (tlačítko Analyzovat s AI i report v připojení AI) upozorní na neúplné dny, týdny
   a měsíce na konci období (zpoždění Search Console a YouTube, poslední synchronizace), uvádí, do kdy
   jsou data k dispozici, a u napojených zdrojů i názvy účtů.
 * Databáze: k webům přibyl sloupec pro kontext pro AI, doplní se sám po aktualizaci.
 * Tabulky jdou řadit kliknutím na záhlaví i v přehledu Měsíc po měsíci a ve Zdrojích dat (ve skupinách
   zvlášť), záhlaví se už nepřekrývají.
 * Facebook: rozpad reakcí za období s emoji a u každého příspěvku emoji s počtem reakcí.
 * Demografie (Facebook, Instagram, Meta Ads, LinkedIn) má věk, pohlaví, země a města v samostatných
   blocích.
 * Na mobilu se navigace otevírá tlačítkem v horní liště a široké tabulky se posouvají uvnitř karty.
 * Styly jsou v nových souborech. Dosavadní assets/css/app.css a admin.css aktualizace odstraní; pokud
   v nich byly vaše úpravy, soubor zůstane a aktualizace na to upozorní, nová verze ho ale nenačítá.


Změny ve verzi 1.4.0
--------------------
 * Nový zdroj Microsoft Ads: denní výkon účtu a kampaní (zobrazení, kliknutí, útrata, konverze,
   hodnota konverzí) přes Reporting API, jen ke čtení. Přihlášení Google účtem nebo účtem Microsoftu
   (Microsoft Entra, i s vlastním tenantem). Data jsou v přehledu, v Růstu kanálů, v reportech pro AI
   i v připojení AI. Připravený report si další synchronizace vyzvedne, i když ho Microsoft
   generuje déle. Funkci přispěl proseo (pull request #1), děkujeme.
 * Odkazy Nápověda vedou uživatele s anglickým rozhraním na anglický návod
   (https://ffscz.github.io/AllStat/en/). Doplněné překlady v instalačním průvodci a bočním panelu.
 * Cron: napojení se označí jako zpracované už před synchronizací, takže pád jednoho napojení
   (například došlá paměť) nezablokuje další běhy pro ostatní.
 * Bezpečnost: složka tests se do balíčku nedává a v .htaccess je z webu zakázaná.


Změny ve verzi 1.3.0
--------------------
 * Google účty: jeden nebo víc Google účtů pro celou instalaci (menu Google účty). Z účtu se načte
   seznam GA4 property a webů ze Search Console a vybrané weby se připojí najednou, bez opisování
   Property ID a Client ID. Stávající napojení fungují dál a jde je na účet přepnout.
 * Všechny weby: nová stránka se souhrnem návštěv, klíčových událostí, tržeb a kliknutí z Googlu
   u všech webů za zvolené období, se srovnáním s předchozím obdobím, filtrem podle Google účtu
   a hledáním.
 * Jazyk rozhraní: čeština, slovenština a angličtina. Každý uživatel si jazyk vybere v horní liště,
   výchozí jazyk instalace je v Nastavení a volí se i v instalačním průvodci. Data pro AI,
   datový feed a exporty zůstávají česky.
 * Připojení AI (MCP): nový nástroj get_websites_summary (souhrn všech webů jedním dotazem) a filtr
   podle Google účtu v list_websites, například „weby v účtu CITADELA“.
 * Rotace šifrovacího klíče nově přešifruje i Meta App Secret a tokeny Google účtů. Dřív Meta App
   Secret po rotaci nešel přečíst.


Změny ve verzi 1.2.10
---------------------
 * Bezpečnost: opravena chyba, kvůli které šlo dvoufázové ověření (2FA) za určitých podmínek obejít,
   a to i vynucené. Doporučujeme aktualizovat co nejdřív. Adresy s cestou za názvem skriptu
   (například .../users.php/cokoli) teď vracejí chybu 404.
 * Bezpečnost: po 5 chybných kódech 2FA během 15 minut se ověření účtu na 15 minut zablokuje
   a přihlášení se zruší.
 * Bezpečnost: instalační průvodce chce instalační kód ze souboru install-token.php, který vytvoří
   ve složce AllStatu. Rozpracovanou instalaci tak nedokončí nikdo bez přístupu k souborům na serveru.
 * Bezpečnost: přístupové tokeny služeb se posílají jen na ověřené adresy poskytovatelů, a to při
   každé synchronizaci. Zdroj dat u existujícího napojení už nejde přepnout na jiný.


Změny ve verzi 1.2.9
--------------------
 * Aktualizace: nový kód se použije hned po výměně souborů, i když hosting drží PHP v mezipaměti
   (OPcache). Dřív mohla stránka hned po aktualizaci ještě pár sekund běžet ve staré verzi.
 * Doplnění pravidel do upraveného .htaccess po aktualizaci ze starší verze se spustí na kterékoli
   stránce administrátora (přehled, administrace), ne jen na stránce Aktualizace.


Změny ve verzi 1.2.8
--------------------
 * Soubor .htaccess: pravidla AllStatu jsou v bloku mezi řádky # BEGIN AllStat a # END AllStat.
   Aktualizace přepisuje jen tento blok a když v souboru chybí, doplní ho. Vlastní pravidla hostingu
   nebo správce mimo blok zůstanou. Po změně AllStat ověří, že web odpovídá, a když ne, změnu sám
   vrátí. Ruční doplňování pravidel do .htaccess už není potřeba.
 * Při aktualizaci z 1.2.7 a starší s upraveným .htaccess doplní pravidla stránka Aktualizace hned
   po aktualizaci (se stejnou kontrolou).


Změny ve verzi 1.2.7
--------------------
 * Aktualizace a soubor .htaccess: upravený .htaccess (vlastní pravidla, blokování robotů, nastavení PHP
   od hostingu) zůstává. Když ho nová verze nemění, aktualizace už nic nehlásí a nevytváří .htaccess.new.
   Když ho mění, stránka Aktualizace ukáže, která pravidla ve vašem souboru chybí a k čemu slouží
   (návod na webu, kapitola 8, Hláška o souboru .htaccess).
 * Upozornění po aktualizaci jsou žlutá, ne červená jako chyba.
 * Při aktualizaci z 1.2.6 se u upraveného .htaccess ukáže ještě naposledy stará hláška „porovnejte je“.
   Stránka Aktualizace pak sama ukáže, jestli je co doplnit, a zbytečný .htaccess.new smaže.


Změny ve verzi 1.2.6
--------------------
 * Nápověda: otazník v záhlaví každé stránky otevře kapitolu návodu, která k ní patří. Formulář
   napojení služby a nastavení cronu odkazují přímo na postup, odkazy na návod má i instalátor.
 * Návod je nově na webu https://ffscz.github.io/AllStat/ (vždy pro nejnovější verzi, jde vytisknout
   nebo uložit jako PDF). Balíček už neobsahuje složku docs ani PDF příručku, starou složku docs
   můžete ze serveru smazat.


Změny ve verzi 1.2.5
--------------------
 * Připojení AI: nový nástroj query_data. Asistent se může zeptat na cokoli, co AllStat ukládá:
   konkrétní stránku, kampaň, událost, dotaz, region nebo příspěvek, seznamy až 500 řádků, vývoj
   po dnech, týdnech nebo měsících a srovnání s předchozím obdobím nebo meziročně. Včetně všech
   metrik a rozpadů zdrojů (demografie sledujících, zdroje zhlédnutí YouTube, kampaně Mety…).
 * Synchronizace: když se nepodaří stáhnout seznam příspěvků z Facebooku nebo Instagramu, poznámka
   to řekne i s odpovědí Mety (dřív jen „0 příspěvků“); výpadek spojení se jednou zopakuje.
 * Cron umí zpracovat jen jedno napojení (only=ID) a klíč přijme i v hlavičce X-Cron-Secret.

Změny ve verzi 1.2.4
--------------------
 * Správnější čísla na dashboardu i v MCP:
   - Uživatelé za běžná období (posledních 7, 30, 90 a 365 dní, měsíce, roky) jsou přesný počet
     různých lidí z GA4. U jiných období je číslo poctivě označené jako součet dní.
   - Podíly stránek, odkazujících webů, AI zdrojů a rozpadů Clarity se počítají z celku.
   - Celý měsíc se srovnává s předchozím celým měsícem (září proti srpnu), rozběhnutý měsíc
     se stejnými dny minulého měsíce.
   - Průměrná pozice dotazů v Google je vážená zobrazeními, stejně jako v Search Console.
   - Nenapojený zdroj nebo metrika bez dat se hlásí jako nedostupná, ne jako nula.
   - Meziroční růst se nepočítá přes změnu definice metriky (dosah Facebooku od 15. 6. 2026).
 * MCP: report v Markdownu vidí i Claude, rozpad trychtýře neztrácí řádky, řady po týdnech
   a měsících i u reklam a Clarity, delší tabulky v reportu, pokrytí dní u metrik zdrojů
   a rozlišení zpoždění dat od výpadku synchronizace.
 * Instagram: noví sledující se znovu stahují (stahování historie je omylem vypínalo),
   chybějící dny za poslední měsíc se při synchronizaci doplní samy.
 * Clarity: nově čas zapojení, hloubka scrollu, rage a dead clicks, rychlé návraty, chyby
   JavaScriptu a rozpady podle zařízení, systému a země (ze stejné odpovědi API, bez volání navíc).
 * Google Ads: rozpad podle kampaní na dashboardu i v MCP.

Změny ve verzi 1.2.3
--------------------
 * MCP hlásí zpoždění dat: Search Console a YouTube Analytics dodávají data o 2 až 3 dny později.
   Nástroje (přehled, dotazy, YouTube, report) nově vrací data_delays s chybějícími dny a označí
   neúplné ukazatele, aby AI nevykládala chybějící dny jako pokles.
 * Popis organizace se v instrukcích MCP už nezkracuje.

Změny ve verzi 1.2.2
--------------------
 * Obnova z GitHubu: na stránce Aktualizace jde přeinstalovat vydání z GitHubu i bez novější verze
   (třeba po nepovedeném ručním nahrání souborů). Se zálohou a možností vrátit předchozí stav.
 * Popis organizace pro AI analýzy je v Nastavení u právních údajů pro všechny instalace.


Změny ve verzi 1.2.1
--------------------
 * Verze AllStatu je vidět v bočním panelu: v přehledu pod stavem synchronizace, v administraci dole.


Změny ve verzi 1.2.0
--------------------
 * Aktualizace jedním tlačítkem: AllStat sám zjistí novou verzi na GitHubu, administrátor ji uvidí
   v bočním panelu a nainstaluje ze stránky Aktualizace (Nastavení, Verze a aktualizace). Balíček je
   podepsaný, přepisované soubory se zálohují a předchozí verzi jde vrátit. Upravený .htaccess zůstane.
 * Z verze 1.1.0 a starší je potřeba na 1.2.0 aktualizovat ještě ručně (návod na webu, kapitola 8),
   další verze už půjdou tlačítkem.


Změny ve verzi 1.1.0
--------------------
 * Trychtýře: konverzní cesty z GA4 eventů (například návštěva, spuštění kalkulačky, dokončení,
   klik na CTA, poptávka). Nastavení v menu Trychtýře (šablony, přetahování kroků, kontrola měření),
   zobrazení v přehledu s úbytkem mezi kroky, vývojem v čase a rozpadem podle kanálu, zdroje nebo kampaně.
 * Připojení AI: nový nástroj get_funnel, asistent umí trychtýře číst a hledat, kde se lidé ztrácejí.
 * Příručka: kapitola o trychtýřích a o přípravě měření v Google Tag Manageru a GA4.
 * Aktualizace z verze 1.0.x: postup je v návodu na webu, kapitola 8. Databáze se doplní sama.


Změny ve verzi 1.0.2
--------------------
 * Přístup k webům podle uživatele: u účtu s rolí Uživatel jde zvolit „Jen vybrané weby“, ostatní
   weby neuvidí v přehledu, reportech ani sdílených odkazech. Výchozí je „Všechny weby“.
 * Správa (weby, zdroje, metriky, logy, feed, importy) je jen pro administrátora, i pro čtení.
 * Dávkový režim cronu pro desítky webů: limit napojení nebo sekund na jedno spuštění (Nastavení).
 * Výběr webu má od 8 webů pole pro hledání.
 * Aktualizace z verze 1.0.0 nebo 1.0.1: postup je v návodu na webu, kapitola 8.


Změny ve verzi 1.0.1
--------------------
 * Google Ads: napojení přešlo na aktuální verzi Google Ads API (v25). Developer token už není
   potřeba, přístup určuje projekt v Google Cloud (viz návod na webu, část Google Ads).
 * Meta Ads: souhrny za celou dobu kampaně, sestavy a reklamy, skutečná frekvence a cíl kampaně.
 * Aktualizace z verze 1.0.0: postup je v návodu na webu, kapitola 8. config.php
   a config-keys.php zůstanou beze změny, databáze se upraví sama při prvním otevření.
