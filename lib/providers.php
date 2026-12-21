<?php

/** Verze LinkedIn Marketing API (hlavička LinkedIn-Version, formát YYYYMM). 202606 platí do 15. 6. 2027. Používá sync i test napojení. */
const ALLSTAT_LINKEDIN_VERSION = '202606';
/** Kolik měsíců zpět LinkedIn vrací denní čísla (organizationalEntityShareStatistics). */
const ALLSTAT_LINKEDIN_HISTORY_MONTHS = 12;

function allstat_default_providers(): array
{
    return [
        [
            'provider_key' => 'ga4',
            'name' => 'Google Analytics 4',
            'category' => 'analytics',
            'supports_oauth' => 1,
            'default_scopes' => 'https://www.googleapis.com/auth/analytics.readonly',
            'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'api_base_url' => 'https://analyticsdata.googleapis.com',
            'docs_url' => 'https://developers.google.com/analytics/devguides/reporting/data/v1',
        ],
        [
            'provider_key' => 'gsc',
            'name' => 'Google Search Console',
            'category' => 'seo',
            'supports_oauth' => 1,
            'default_scopes' => 'https://www.googleapis.com/auth/webmasters.readonly',
            'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'api_base_url' => 'https://searchconsole.googleapis.com',
            'docs_url' => 'https://developers.google.com/webmaster-tools/v1/how-tos/authorizing',
        ],
        [
            'provider_key' => 'clarity',
            'name' => 'Microsoft Clarity',
            'category' => 'analytics',
            'supports_oauth' => 0,
            'default_scopes' => '',
            'auth_url' => '',
            'token_url' => '',
            'api_base_url' => 'https://www.clarity.ms/export-data/api',
            'docs_url' => 'https://learn.microsoft.com/clarity/setup-and-installation/clarity-api',
        ],
        [
            'provider_key' => 'seznam_wmt',
            'name' => 'Seznam Webmaster',
            'category' => 'seo',
            'supports_oauth' => 0,
            'default_scopes' => '',
            'auth_url' => '',
            'token_url' => '',
            'api_base_url' => 'https://reporter.seznam.cz/wm-api',
            'docs_url' => 'https://blog.seznam.cz/2017/04/seznam-webmaster-novy-komunikacnim-nastroj-mezi-vyhledavacem-a-webmasterem/',
        ],
        [
            // Bing vyhledávání: API klíč na uživatele Bing Webmaster Tools, JSON varianta API (SOAP/POX skončily 31. 8. 2026).
            'provider_key' => 'bing_wmt',
            'name' => 'Bing Webmaster',
            'category' => 'seo',
            'supports_oauth' => 0,
            'default_scopes' => '',
            'auth_url' => '',
            'token_url' => '',
            'api_base_url' => 'https://ssl.bing.com/webmaster/api.svc/json',
            'docs_url' => 'https://learn.microsoft.com/bingwebmaster/getting-access',
        ],
        [
            // Profil firmy v Hledání a Mapách Google. Stejný Google OAuth klient jako GA4/GSC, přístup k API schvaluje Google.
            'provider_key' => 'google_business',
            'name' => 'Google Business Profile',
            'category' => 'seo',
            'supports_oauth' => 1,
            'default_scopes' => 'https://www.googleapis.com/auth/business.manage',
            'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'api_base_url' => 'https://businessprofileperformance.googleapis.com',
            'docs_url' => 'https://developers.google.com/my-business/content/prereqs',
        ],
        [
            // Merchant API v1 (lib/google-merchant.php). Scope jen pro čtení Google nemá, čtení hlídá seznam povolených volání.
            'provider_key' => 'google_merchant',
            'name' => 'Google Merchant Center',
            'category' => 'seo',
            'supports_oauth' => 1,
            'default_scopes' => 'https://www.googleapis.com/auth/content',
            'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'api_base_url' => 'https://merchantapi.googleapis.com',
            'docs_url' => 'https://developers.google.com/merchant/api/guides/quickstart',
        ],
        [
            'provider_key' => 'facebook_pages',
            'name' => 'Facebook Pages',
            'category' => 'social',
            'supports_oauth' => 1,
            'default_scopes' => 'pages_read_engagement,pages_show_list,read_insights',
            'auth_url' => 'https://www.facebook.com/v25.0/dialog/oauth',
            'token_url' => 'https://graph.facebook.com/v25.0/oauth/access_token',
            'api_base_url' => 'https://graph.facebook.com/v25.0',
            'docs_url' => 'https://developers.facebook.com/docs/pages-api',
        ],
        [
            'provider_key' => 'instagram_business',
            'name' => 'Instagram Business',
            'category' => 'social',
            'supports_oauth' => 1,
            'default_scopes' => 'instagram_basic,instagram_manage_insights,pages_show_list,pages_read_engagement',
            'auth_url' => 'https://www.facebook.com/v25.0/dialog/oauth',
            'token_url' => 'https://graph.facebook.com/v25.0/oauth/access_token',
            'api_base_url' => 'https://graph.facebook.com/v25.0',
            'docs_url' => 'https://developers.facebook.com/docs/instagram-platform',
        ],
        [
            'provider_key' => 'linkedin_company',
            'name' => 'LinkedIn Company',
            'category' => 'social',
            'supports_oauth' => 1,
            // w_member_social patří k produktu "Share on LinkedIn" (publikování), AllStat ho nepoužívá
            // a bez schváleného produktu LinkedIn kvůli němu odmítne CELÝ OAuth (unauthorized_scope_error).
            'default_scopes' => 'r_organization_social,rw_organization_admin',
            'auth_url' => 'https://www.linkedin.com/oauth/v2/authorization',
            'token_url' => 'https://www.linkedin.com/oauth/v2/accessToken',
            'api_base_url' => 'https://api.linkedin.com/rest',
            'docs_url' => 'https://learn.microsoft.com/linkedin/marketing/',
        ],
        [
            'provider_key' => 'google_ads',
            'name' => 'Google Ads',
            'category' => 'ppc',
            'supports_oauth' => 1,
            'default_scopes' => 'https://www.googleapis.com/auth/adwords',
            'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'api_base_url' => 'https://googleads.googleapis.com',
            'docs_url' => 'https://developers.google.com/google-ads/api/docs/oauth/overview',
        ],
        [
            'provider_key' => 'microsoft_ads',
            'name' => 'Microsoft Ads',
            'category' => 'ppc',
            'supports_oauth' => 1,
            'default_scopes' => 'profile email',
            'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'api_base_url' => 'https://reporting.api.bingads.microsoft.com',
            'docs_url' => 'https://learn.microsoft.com/en-us/advertising/guides/request-download-report?view=bingads-13',
        ],
        [
            // Reklamy v ChatGPT. Ads API key je vázaný na jeden reklamní účet, žádný OAuth.
            'provider_key' => 'openai_ads',
            'name' => 'OpenAI Ads',
            'category' => 'ppc',
            'supports_oauth' => 0,
            'default_scopes' => '',
            'auth_url' => '',
            'token_url' => '',
            'api_base_url' => 'https://api.ads.openai.com',
            'docs_url' => 'https://developers.openai.com/ads/reporting',
        ],
        [
            // TikTok API for Business. Vlastní OAuth (app_id, auth_code, hlavička Access-Token), aplikaci schvaluje TikTok.
            'provider_key' => 'tiktok_ads',
            'name' => 'TikTok Ads',
            'category' => 'ppc',
            'supports_oauth' => 1,
            'default_scopes' => '',
            'auth_url' => 'https://business-api.tiktok.com/portal/auth',
            'token_url' => 'https://business-api.tiktok.com/open_api/v1.3/oauth2/access_token/',
            'api_base_url' => 'https://business-api.tiktok.com',
            'docs_url' => 'https://business-api.tiktok.com/portal/docs',
        ],
        [
            // REST API e-shopu klíčem jen pro čtení (lib/woocommerce.php). Adresa obchodu je v property_id, api_base_url zůstává prázdné.
            'provider_key' => 'woocommerce',
            'name' => 'WooCommerce',
            'category' => 'shop',
            'supports_oauth' => 0,
            'default_scopes' => '',
            'auth_url' => '',
            'token_url' => '',
            'api_base_url' => '',
            'docs_url' => 'https://woocommerce.com/document/woocommerce-rest-api/',
        ],
        [
            'provider_key' => 'meta_ads',
            'name' => 'Meta Ads',
            'category' => 'ppc',
            'supports_oauth' => 1,
            'default_scopes' => 'ads_read,read_insights,business_management',
            'auth_url' => 'https://www.facebook.com/v25.0/dialog/oauth',
            'token_url' => 'https://graph.facebook.com/v25.0/oauth/access_token',
            'api_base_url' => 'https://graph.facebook.com/v25.0',
            'docs_url' => 'https://developers.facebook.com/docs/marketing-api',
        ],
        [
            // YouTube kanál: YouTube Data API v3 (stav kanálu, seznam videí, veřejné statistiky videí)
            // + YouTube Analytics API v2 (denní zhlédnutí, sledovaný čas, odběratelé, zdroje návštěvnosti,
            // demografie, per-video sledovaný čas). Stejný Google OAuth klient jako GA4/GSC.
            'provider_key' => 'youtube',
            'name' => 'YouTube',
            'category' => 'social',
            'supports_oauth' => 1,
            'default_scopes' => 'https://www.googleapis.com/auth/youtube.readonly https://www.googleapis.com/auth/yt-analytics.readonly',
            'auth_url' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_url' => 'https://oauth2.googleapis.com/token',
            'api_base_url' => 'https://youtubeanalytics.googleapis.com',
            'docs_url' => 'https://developers.google.com/youtube/analytics',
        ],
        [
            // E-mailový marketing e-shopů: kampaně, automatizace, připsané objednávky, listy a segmenty. Token z nastavení Leadhubu.
            'provider_key' => 'leadhub',
            'name' => 'Leadhub',
            'category' => 'email',
            'supports_oauth' => 0,
            'default_scopes' => '',
            'auth_url' => '',
            'token_url' => '',
            'api_base_url' => 'https://api.leadhub.co',
            'docs_url' => 'https://api.leadhub.co/docs',
        ],
        [
            // E-mailový marketing: kampaně, automatizace a seznamy kontaktů. API klíč z účtu Ecomail (Pro vývojáře).
            'provider_key' => 'ecomail',
            'name' => 'Ecomail',
            'category' => 'email',
            'supports_oauth' => 0,
            'default_scopes' => '',
            'auth_url' => '',
            'token_url' => '',
            'api_base_url' => 'https://api2.ecomailapp.cz',
            'docs_url' => 'https://docs.ecomail.cz/',
        ],
    ];
}

function allstat_provider_setup_guide(string $providerKey): array
{
    return match ($providerKey) {
        'ga4' => [
            'console_url' => 'https://console.cloud.google.com/',
            'console_label' => 'Google Cloud Console',
            'enable_apis' => ['Google Analytics Data API'],
            'property_id_format' => t('properties/123456789 (samotné číslo služby, prefix appka doplní)'),
            'property_id_where' => t('GA4 (analytics.google.com) → „Administrátor" (ozubené kolo vlevo dole) → „Nastavení služby" → úplně nahoře „ID služby" (číslo). POZOR: NEPLEŤ si s „ID měření" (G-XXXX) ani s „ID streamu".'),
            'pricing_note' => t('Zdarma do 200k tokenů na službu za den a 50k requestů na projekt za den.'),
            'token_note' => t('Konzole Google i přihlašování jsou česky. V návodu je u každého tlačítka i původní anglický název v závorce, kdyby ti Google ukázal anglické popisky. Po publikaci aplikace (krok 4) se při PRVNÍM připojení každého účtu jednou objeví obrazovka „Google tuto aplikaci neověřil". Je to normální (aplikace používá citlivé oprávnění a není verifikovaná Googlem) a bezpečné, protože je to vaše vlastní aplikace: klikni „Rozšířené" (Advanced) a „Přejít na (název vaší aplikace)". Varování jde později sundat verifikací v „Centru ověření", potřebuje zásady ochrany soukromí a ověřenou doménu a trvá řádově dny.'),
            'steps' => [
                t('V Google Cloud Console (console.cloud.google.com) nahoře v liště vytvoř nebo vyber projekt.'),
                t('„Rozhraní API a služby" (APIs & Services) → „Knihovna" (Library) → najdi a povol „Google Analytics Data API".'),
                t('Otevři „Přehled Google Auth" / „Google Auth Platform" (dřívější „OAuth consent screen"). Když ji zakládáš poprvé, vyplň název aplikace a kontaktní e-mail, typ uživatele nech „Externí" (External).'),
                t('V „Google Auth Platform" → „Publikum" (Audience) přepni „Stav publikování" na produkci tlačítkem „Publish app" a „Confirm". BEZ TOHO je aplikace v režimu „Testing", kde se přihlásí jen ručně přidaní „Testovací uživatelé" (jinak Google vrátí access_denied), a hlavně přihlašovací tokeny vyprší po 7 dnech, takže se napojení každý týden rozpadne.'),
                t('„Klienti" (Clients) → „Vytvořit klienta" (Create client), typ „Webová aplikace" (Web application). Do „Autorizované identifikátory URI přesměrování" (Authorized redirect URIs) vlož PŘESNĚ callback URL z rámečku nad tímto návodem (včetně https:// a domény).'),
                t('Zkopíruj „ID klienta" (Client ID) a „Tajný klíč klienta" (Client secret) do formuláře.'),
                t('V GA4 (analytics.google.com) → „Administrátor" → „Nastavení služby" → „ID služby" (samotné číslo, prefix „properties/" appka doplní sama).'),
                t('V GA4 → „Administrátor" → „Správa přístupu ke službě" ověř, že Google účet, kterým budeš dělat OAuth, má u té služby roli aspoň „Zobrazovatel" (Viewer). Bez toho se sice připojíš, ale nenačtou se žádná data.'),
                t('Ulož napojení a klikni „Spustit OAuth". Projdi přihlášení Google (jednou uvidíš „neověřená aplikace", viz poznámka nahoře: „Rozšířené" a „Přejít na (název vaší aplikace)"), potvrď přístup, tokeny se uloží.'),
                t('Klikni „Otestovat napojení", appka zavolá GA Data API a řekne, jestli vše sedí.'),
            ],
            'troubleshooting' => [
                t('„Přístup zablokován" / „Chyba 403: access_denied": aplikace je v režimu „Testing" a tvůj účet není mezi testery. Řešení: „Google Auth Platform" → „Publikum" → „Publish app" (doporučeno, tokeny pak nevyprší), nebo přidej účet do „Testovací uživatelé" (pozor, v testovacím režimu tokeny vyprší po 7 dnech a napojení se rozpadne).'),
                t('Připojení projde, ale nenačtou se žádná data: účet, kterým jsi autorizoval, nemá přístup k té GA4 službě. Přidej ho v GA4 → „Administrátor" → „Správa přístupu ke službě" jako „Zobrazovatel".'),
                t('„ID služby" musí být číslo (Property ID), ne „ID měření" (G-XXXX) ani „ID streamu".'),
            ],
        ],
        'youtube' => [
            'console_url' => 'https://console.cloud.google.com/',
            'console_label' => 'Google Cloud Console',
            'enable_apis' => ['YouTube Data API v3', 'YouTube Analytics API'],
            'property_id_format' => t('UCxxxxxxxxxxxxxxxxxxxxxx (ID kanálu, volitelné)'),
            'property_id_where' => t('YouTube Studio (studio.youtube.com) → „Nastavení" → „Kanál" → „Rozšířená nastavení" → „ID kanálu". Když pole necháš prázdné, použije se kanál účtu, kterým projdeš OAuth.'),
            'pricing_note' => t('Zdarma. YouTube Data API má kvótu 10 000 jednotek za den, jedno stažení dat spotřebuje řádově desítky jednotek.'),
            'token_note' => t('Používá se stejný OAuth klient jako u GA4 / Search Console (tlačítka „Převzít údaje z …"). POZOR, když má AllStat Google napojení ve DVOU projektech, ukáže se tlačítek víc a každé = jiný Google projekt: projekt typu „Interní" (Workspace) pustí jen účty té organizace (např. @vase-firma.cz), jiný účet dostane „Chyba 403: org_internal". Pro kanál spravovaný z Gmailu proto převezmi údaje z napojení, které jede přes externí publikovaný projekt (poznáš podle Client ID v bublině tlačítka), nebo se přihlas Workspace účtem, který je správcem kanálu. V TOM projektu, jehož klient se použije, musí být povolená YouTube Data API v3 a YouTube Analytics API. Přihlašuj se účtem, který je VLASTNÍK nebo SPRÁVCE kanálu; kanál na účtu značky (Brand Account): vyber při přihlášení účet s názvem kanálu, ne osobní. Při prvním připojení se jednou ukáže „Google tuto aplikaci neověřil": „Rozšířené" (Advanced) a „Přejít na (název vaší aplikace)".'),
            'steps' => [
                t('V Google Cloud Console (console.cloud.google.com) vyber projekt, jehož OAuth klienta pro YouTube použiješ (viz poznámka nahoře: u účtu Gmail ten externí publikovaný, ne interní Workspace).'),
                t('„Rozhraní API a služby" (APIs & Services) → „Knihovna" (Library) → najdi a povol „YouTube Data API v3" a potom stejně „YouTube Analytics API". Obě musí být zapnuté, jinak sync skončí chybou 403 „accessNotConfigured".'),
                t('„Google Auth Platform" → „Přístup k datům" (Data access) → „Přidat nebo odebrat rozsahy" (Add or remove scopes): přidej „…/auth/youtube.readonly" a „…/auth/yt-analytics.readonly" a ulož. (Jen kosmetika pro obrazovku souhlasu, rozsahy si appka žádá sama.)'),
                t('V AllStatu do formuláře vlož Client ID a Client secret (tlačítko „Převzít údaje" je zkopíruje z existujícího Google napojení) a ověř, že v OAuth klientovi je i callback URL z rámečku nad návodem.'),
                t('ID kanálu můžeš nechat prázdné. Vyplň ho jen tehdy, když má Google účet víc kanálů (YouTube Studio → Nastavení → Kanál → Rozšířená nastavení → ID kanálu).'),
                t('Ulož napojení a klikni „Spustit OAuth". Přihlas se Google účtem, který kanál vlastní nebo spravuje (u účtu značky vyber při přihlášení účet s názvem kanálu), potvrď obě oprávnění, tokeny se uloží.'),
                t('Klikni „Otestovat napojení", appka načte název kanálu a počet odběratelů. Pak „Stáhnout historii" (YouTube Analytics dává data zpětně za celou historii kanálu, AllStat bere 16 měsíců) a případně „Stáhnout aktuální data".'),
            ],
            'troubleshooting' => [
                t('„Přístup zablokován: aplikaci lze používat pouze v rámci organizace" / „Chyba 403: org_internal": převzatý Client ID patří internímu (Workspace) projektu a přihlašuješ se účtem mimo tu organizaci (např. Gmail). Řešení: „Převzít údaje z …" znovu, ale z napojení v externím projektu (jiné Client ID), a Spustit OAuth znovu; nebo se přihlas Workspace účtem (@vase-firma.cz), který je správcem kanálu.'),
                t('403 „accessNotConfigured" / „YouTube Data API v3 has not been used in project": v Cloud Console není povolené jedno z API (YouTube Data API v3, YouTube Analytics API) v projektu, jehož klienta používáš. Povol a zkus sync znovu.'),
                t('Test projde, ale ukáže cizí (osobní) kanál s 0 odběrateli: OAuth proběhl osobním účtem místo účtu značky. Spusť OAuth znovu a na obrazovce výběru účtu vyber účet s názvem kanálu, nebo vyplň ID kanálu.'),
                t('403 „forbidden" u YouTube Analytics: účet, kterým jsi autorizoval, není vlastník ani správce kanálu (Analytics vyžaduje oprávnění ke kanálu, veřejné statistiky nestačí). Přidej ho v YouTube Studio → Nastavení → Oprávnění.'),
                t('Data za poslední 2-3 dny jsou nižší: YouTube Analytics se doplňuje se zpožděním, denní sync poslední dny přepisuje.'),
            ],
        ],
        'gsc' => [
            'console_url' => 'https://console.cloud.google.com/',
            'console_label' => 'Google Cloud Console',
            'enable_apis' => ['Google Search Console API'],
            'property_id_format' => t('sc-domain:example.com  nebo  https://example.com/'),
            'property_id_where' => t('Search Console → „Nastavení" (Settings); přesnou adresu property zkopíruj jako Property ID'),
            'pricing_note' => t('Zdarma; limit cca 1 200 requestů/min na projekt.'),
            'steps' => [
                t('Stejný projekt jako GA4 (nebo nový) v Google Cloud Console.'),
                t('„Rozhraní API a služby" (APIs & Services) → „Knihovna" (Library) → povol „Google Search Console API".'),
                t('Publikaci aplikace (a případné testery) řeš stejně jako u GA4: „Google Auth Platform" → „Publikum" → „Publish app".'),
                t('Použij stejné OAuth údaje (Client ID a Client secret) jako pro GA4, nebo vytvoř nového klienta v „Klienti" se stejným redirect URI z patičky.'),
                t('V Search Console ověř, že tvůj Google účet má u dané property přístup.'),
                t('Property ID = přesná adresa property („sc-domain:..." pro doménovou property, „https://..." pro URL prefix).'),
                t('Ulož a spusť OAuth (stejné varování „neověřená aplikace" jako u GA4: „Rozšířené" a „Přejít na (název vaší aplikace)").'),
            ],
        ],
        'clarity' => [
            'console_url' => 'https://clarity.microsoft.com/',
            'console_label' => 'Microsoft Clarity',
            'enable_apis' => [],
            'property_id_format' => t('project-id (alfanumerický řetězec z URL projektu)'),
            'property_id_where' => 'Clarity → Settings → Setup → Project ID',
            'pricing_note' => t('Clarity API je zdarma, ale má limit 10 requestů/den/project (zatím beta).'),
            'steps' => [
                t('V Clarity otevři projekt → Settings → Data Export → Generate API token.'),
                t('Vlož token do pole Access token (Client ID/Secret jsou prázdné, Clarity nepoužívá OAuth).'),
                t('Project ID vlož do Property ID.'),
                t('OAuth tlačítko se nezobrazí, sync běží přes API token přímo.'),
            ],
        ],
        'openai_ads' => [
            'console_url' => 'https://ads.openai.com/',
            'console_label' => 'OpenAI Ads Manager',
            'enable_apis' => [],
            'property_id_format' => t('název nebo ID reklamního účtu (volitelné, jen pro přehled)'),
            'property_id_where' => t('Klíč je vázaný na jeden reklamní účet, AllStat čte výkon právě toho účtu.'),
            'pricing_note' => t('Reportingové API je součástí reklamního účtu, platí se jen reklama. Reklamy v ChatGPT běží v EU od srpna 2026 (bezplatná verze a Go).'),
            'steps' => [
                t('V OpenAI Ads Manager vytvoř API klíč Správce reklam (Ads Manager API key). Konverzní klíč (Conversions API) nestačí: slouží jen k odesílání událostí z webu a čtení výkonu vrátí HTTP 403.'),
                t('Klíč vlož do pole API klíč. Ukládá se šifrovaně, OAuth se nepoužívá.'),
                t('Do pole Účet můžeš napsat název účtu (nepovinné). Ulož a klikni „Otestovat napojení“.'),
                t('„Stáhnout historii“ natáhne denní výkon účtu a kampaní (API drží 365 dní). Pak běží denní synchronizace.'),
            ],
        ],
        'bing_wmt' => [
            'console_url' => 'https://www.bing.com/webmasters/',
            'console_label' => 'Bing Webmaster Tools',
            'enable_apis' => [],
            'property_id_format' => t('https://www.example.cz/ (adresa webu přesně jako v Bing Webmaster Tools)'),
            'property_id_where' => t('Bing Webmaster Tools → výběr webu vlevo nahoře. Adresa musí sedět i s https:// a lomítkem na konci, jak ji Bing ukazuje.'),
            'pricing_note' => t('API je zdarma. Jeden API klíč patří uživateli Bing a platí pro všechny jeho ověřené weby. Bing drží asi 6 měsíců historie, dotazy a stránky po týdnech; AllStat si starší data uchová sám.'),
            'steps' => [
                t('Přihlas se do Bing Webmaster Tools (bing.com/webmasters). Když web ještě nemáš, přidej ho; nejrychleji „Importovat ze Search Console“, ověření pak proběhne samo.'),
                t('Vpravo nahoře ozubené kolo „Nastavení“ → „Přístup k API“ (API Access) → „Klíč API“ → „Vygenerovat“ a klíč zkopíruj.'),
                t('Do pole Web vlož adresu webu přesně tak, jak ji ukazuje Bing Webmaster Tools, a do pole API klíč vložený klíč. OAuth se nepoužívá.'),
                t('Ulož a klikni „Otestovat napojení“. Pak „Stáhnout historii“: jedním voláním se načte vše, co Bing drží (zhruba 6 měsíců).'),
            ],
            'troubleshooting' => [
                t('„API klíč neplatí“: klíč se přegeneroval nebo smazal. Vygeneruj nový a ulož ho do napojení.'),
                t('„Web v účtu není“: adresa ve formuláři se liší od webu v Bing (http/https, www, lomítko na konci). Test vypíše weby, které účet má; zkopíruj adresu odtud.'),
            ],
        ],
        'google_business' => [
            'console_url' => 'https://console.cloud.google.com/',
            'console_label' => 'Google Cloud Console',
            'enable_apis' => ['Business Profile Performance API', 'My Business Account Management API', 'My Business Business Information API'],
            'property_id_format' => t('locations/1234567890 (volitelné)'),
            'property_id_where' => t('Nech prázdné: AllStat po přihlášení najde první profil firmy, který účet spravuje. Vyplň jen u účtu s víc profily.'),
            'pricing_note' => t('API je zdarma, ale Google k němu pouští až po schválení žádosti. Data zpětně za 18 měsíců, zpoždění několik dní.'),
            'approval' => t('Nejdřív požádej Google o přístup k API. Bez schválení má projekt kvótu 0 a synchronizace vrací chybu. V Google Cloud Console si zjisti číslo projektu a vyplň formulář „Application for Basic API Access“ (odkaz v návodu níže). Podmínky: profil firmy ověřený a aktivní aspoň 60 dní a s vyplněným webem. Schválení trvá řádově dny, přijde e-mailem.'),
            'token_note' => t('Používá se stejný OAuth klient jako u GA4 a Search Console (tlačítko „Převzít údaje z …“). Přihlas se účtem, který je vlastník nebo správce profilu firmy.'),
            'steps' => [
                t('Požádej o přístup k API: formulář „Application for Basic API Access“ na developers.google.com/my-business/content/prereqs, uveď číslo projektu z Google Cloud Console (Přehled projektu). Počkej na schválení.'),
                t('V Google Cloud Console ve stejném projektu povol „Business Profile Performance API“, „My Business Account Management API“ a „My Business Business Information API“ (Rozhraní API a služby → Knihovna).'),
                t('V AllStatu převezmi Client ID a Client secret z Google napojení (tlačítko „Převzít údaje“) a ověř, že OAuth klient má callback URL z rámečku nad návodem.'),
                t('Location ID nech prázdné, AllStat profil najde sám. Ulož a klikni „Spustit OAuth“, přihlas se účtem správce profilu a potvrď přístup.'),
                t('Klikni „Otestovat napojení“. Když hlásí kvótu 0 nebo chybu 403/429, Google ještě žádost neschválil. Po schválení „Stáhnout historii“ (18 měsíců).'),
            ],
            'troubleshooting' => [
                t('HTTP 429 / „quota“ / kvóta 0: projekt nemá schválený přístup k API. Podej nebo zkontroluj žádost „Application for Basic API Access“.'),
                t('„API has not been used in project“: v Cloud Console nejsou povolená všechna tři API. Povol je a zkus to znovu.'),
                t('„účet nespravuje žádný profil“: OAuth proběhl jiným Google účtem. Spusť OAuth znovu účtem správce profilu.'),
            ],
        ],
        'google_merchant' => [
            'console_url' => 'https://console.cloud.google.com/',
            'console_label' => 'Google Cloud Console',
            'enable_apis' => ['Merchant API'],
            'property_id_format' => '1234567890',
            'property_id_where' => t('Merchant Center (merchants.google.com) → číslo vpravo nahoře u názvu účtu. Jen číslice.'),
            'pricing_note' => t('API je zdarma. AllStat z Merchant Center jen čte. Stav feedu Google zpětně nedává, jeho vývoj se skládá z denních snímků ode dne napojení.'),
            'approval_title' => t('Před prvním použitím zaregistruj projekt.'),
            'approval' => t('Projekt Google Cloud je potřeba jednou zaregistrovat v Merchant Center (volání registerGcp, dělá ho správce účtu). AllStat registraci sám neprovádí, protože jde o zápis do účtu. Bez ní test napojení ohlásí, že projekt není zaregistrovaný.'),
            'token_note' => t('Používá se stejný OAuth klient jako u GA4 a Search Console (tlačítko „Převzít údaje z …“). Google u Merchant Center nenabízí oprávnění jen pro čtení, proto přihlášení žádá o správu účtu. AllStat volá jen čtecí metody a ostatní odmítne.'),
            'steps' => [
                t('V Google Cloud Console ve stejném projektu povol „Merchant API“ (Rozhraní API a služby → Knihovna).'),
                t('Na obrazovce souhlasu OAuth (Google Auth Platform → Data Access) přidej rozsah „https://www.googleapis.com/auth/content“.'),
                t('Správce účtu Merchant Center projekt jednou zaregistruje podle návodu developers.google.com/merchant/api/guides/quickstart (část Register as a developer).'),
                t('V Merchant Center (Nastavení → Lidé a přístup) ověř, že Google účet, kterým se přihlásíš, má roli „Přehled výkonu“ nebo správce.'),
                t('V AllStatu převezmi Client ID a Client secret z Google napojení (tlačítko „Převzít údaje“), vyplň Merchant Center ID, ulož a klikni „Spustit OAuth“.'),
                t('Klikni „Otestovat napojení“ a potom „Stáhnout historii“.'),
            ],
            'troubleshooting' => [
                t('„projekt není zaregistrovaný“: chybí registrace projektu Google Cloud v Merchant Center (krok 3).'),
                t('„chybí role Přehled výkonu“: přihlášený Google účet nemá v Merchant Center dost práv. Přidej mu roli, nebo spusť OAuth jiným účtem.'),
                t('Kliknutí nesedí na Search Console nebo GA4: každý zdroj měří jinak a čísla se překrývají, proto se nesčítají.'),
                t('Cena proti trhu chybí: Google ji dává jen účtům s dostatkem dat a zapnutými přehledy trhu.'),
            ],
        ],
        'tiktok_ads' => [
            'console_url' => 'https://business-api.tiktok.com/portal/apps',
            'console_label' => 'TikTok API for Business',
            'enable_apis' => [t('oprávnění Ads Management a Reporting')],
            'property_id_format' => t('Advertiser ID (číslo, volitelné)'),
            'property_id_where' => t('TikTok Ads Manager → účet vpravo nahoře. Když pole necháš prázdné, doplní se po OAuth (první účet, který inzerent autorizuje).'),
            'pricing_note' => t('API je zdarma. Report po dnech jde nejvýš po 30 dnech, AllStat okno dělí sám.'),
            'approval' => t('TikTok musí vaši vývojářskou aplikaci schválit (App review), teprve pak jde přihlásit skutečný reklamní účet. Registrace jako developer a schválení aplikace trvají řádově dny až týdny. Bez schválení OAuth neprojde nebo report vrátí chybu oprávnění.'),
            'token_note' => t('TikTok používá vlastní OAuth: App ID = Client ID, Secret = Client secret. Přihlašuje se účet, který má přístup k reklamnímu účtu (Business Center).'),
            'steps' => [
                t('Na business-api.tiktok.com se zaregistruj jako developer a vytvoř aplikaci („My Apps“ → „Create new“). Zaškrtni oprávnění pro reklamní účty a Reporting.'),
                t('Jako „Advertiser redirect URL“ vlož callback URL z rámečku nad návodem (přesně, včetně https://).'),
                t('Odešli aplikaci ke schválení a počkej, až ji TikTok schválí.'),
                t('Zkopíruj App ID do pole Client ID a Secret do pole Client secret. Ulož a klikni „Spustit OAuth“, přihlas se a vyber reklamní účty.'),
                t('„Otestovat napojení“ ukáže název a měnu účtu. Pak „Stáhnout historii“.'),
            ],
            'troubleshooting' => [
                t('Chyba oprávnění (code 40001): aplikace není schválená, nemá oprávnění Reporting, nebo ji inzerent neautorizoval.'),
                t('Token neplatí (code 40100/40105): spusť OAuth znovu.'),
            ],
        ],
        'seznam_wmt' => [
            'console_url' => 'https://reporter.seznam.cz/wm/',
            'console_label' => 'Seznam Webmaster (reporter.seznam.cz)',
            'enable_apis' => [],
            'property_id_format' => t('URL webu (např. https://www.example.cz), volitelné, jen pro přehled'),
            'property_id_where' => t('Klíč je vázaný na konkrétní web přidaný v reporter.seznam.cz'),
            'pricing_note' => t('API je zdarma. Limity: 5 dotazů/s, 100 dotazů/min na web. Vrací stav INDEXACE (kolik stránek je zaindexovaných / s chybou), ne kliknutí/dotazy.'),
            'steps' => [
                t('Přihlas se na reporter.seznam.cz a otevři svůj web (musí být ověřený).'),
                t('V nastavení webu najdi „Klíč k API" a vygeneruj/zkopíruj 40znakový klíč.'),
                t('Klíč vlož do pole API klíč. Client ID/Secret nech prázdné, Seznam nepoužívá OAuth.'),
                t('Do pole Web (URL) můžeš dát adresu webu (nepovinné). Ulož a spusť „Stáhnout historii", jedním voláním se natáhne celá historie indexace.'),
            ],
        ],
        'leadhub' => [
            'console_url' => 'https://app.leadhub.co/',
            'console_label' => 'Leadhub',
            'enable_apis' => [],
            'property_id_format' => t('název podniku v Leadhubu (volitelné, jen pro přehled)'),
            'property_id_where' => t('Token patří k jednomu podniku v Leadhubu, AllStat čte data právě toho podniku.'),
            'pricing_note' => t('API je součástí Leadhubu. Statistiky počítá Leadhub na pozadí, jedna kampaň trvá pár sekund, proto první stažení u účtu se stovkami kampaní dokončí až další běhy synchronizace.'),
            'steps' => [
                t('V Leadhubu otevři Nastavení → Leadhub API. Token vidí jen vlastník podniku. Když tam žádný není, požádej podporu Leadhubu tlačítkem „Zažádat o nový token“.'),
                t('U tokenu klikni na „detail“ → „Upravit“ a v poli Oprávnění nech nebo přidej: campaigns:read, segments:read, subscriptions:read, interest_lists:read, jobs:read a orders:read. Ulož. Stačí jeden token, i když ho už používá jiné napojení (například objednávky z e-shopu).'),
                t('„Zobrazit token“ a token zkopíruj do pole API token. Ukládá se šifrovaně.'),
                t('Atribuční model nech „24 h / 7 dní“, jako ukazuje Leadhub, nebo vyber delší okno. Ulož a klikni „Otestovat napojení“.'),
                t('„Stáhnout historii“ načte všechny odeslané kampaně a automatizace s jejich čísly, připsané objednávky, stav listů a segmentů. Pak běží denní synchronizace.'),
            ],
            'troubleshooting' => [
                t('„Token nemá oprávnění“: v Leadhubu u tokenu doplň chybějící oprávnění z kroku 2 a znovu otestuj.'),
                t('Tržby z kampaní se nesčítají: jedna objednávka se v Leadhubu připíše každé kampani, se kterou zákazník před nákupem pracoval. AllStat proto tržby za období počítá z připsaných objednávek a každou započte jen jednou.'),
                t('Vývoj odběratelů a segmentů vzniká až od napojení, Leadhub historii počtů nedává.'),
            ],
        ],
        'ecomail' => [
            'console_url' => 'https://www.ecomail.cz/',
            'console_label' => 'Ecomail',
            'enable_apis' => [],
            'property_id_format' => t('název účtu Ecomail (volitelné, jen pro přehled)'),
            'property_id_where' => t('API klíč patří k jednomu účtu Ecomail.'),
            'pricing_note' => t('API je součástí každého účtu Ecomail, limit 1 000 dotazů za minutu. Statistiky kampaní jdou zpětně nejvýš rok.'),
            'steps' => [
                t('V Ecomailu otevři Správa účtu → Pro vývojáře a zkopíruj API klíč. Nový klíč negeneruj, kvůli tomu by přestala fungovat jiná napojení, která ho používají.'),
                t('Klíč vlož do pole API klíč. Ukládá se šifrovaně.'),
                t('Ulož a klikni „Otestovat napojení“, pak „Stáhnout historii“: načtou se odeslané kampaně s jejich čísly, automatizace a stav seznamů kontaktů.'),
            ],
            'troubleshooting' => [
                t('„API klíč neplatí“: klíč se v Ecomailu změnil. Zkopíruj aktuální a ulož ho do napojení.'),
                t('Vývoj počtu odběratelů vzniká až od napojení, Ecomail historii počtů nedává.'),
            ],
        ],
        'woocommerce' => [
            'console_url' => 'https://woocommerce.com/document/woocommerce-rest-api/',
            'console_label' => t('Návod WooCommerce'),
            'enable_apis' => [],
            'property_id_format' => 'https://www.example.cz',
            'property_id_where' => t('Adresa, na které e-shop opravdu běží, po případném přesměrování (s www, nebo bez www).'),
            'pricing_note' => t('API je součástí WooCommerce, nic dalšího se neinstaluje. AllStat jen čte objednávky po stovkách s pauzou mezi nimi, e-shop tím nezatíží.'),
            'steps' => [
                t('V administraci e-shopu otevři WooCommerce → Nastavení → Pokročilé → REST API a klikni na „Přidat klíč“.'),
                t('Popis dej třeba AllStat, uživatele nech správce obchodu a oprávnění nastav na „Číst“. AllStat nic nezapisuje, víc práv mu nedávej.'),
                t('Klikni na „Generovat klíč API“ a hned zkopíruj Consumer key i Consumer secret. WooCommerce je ukáže jen jednou.'),
                t('Vyplň adresu e-shopu a oba klíče, ulož a klikni „Otestovat napojení“.'),
                t('„Stáhnout historii“ načte všechny objednávky. Je potřeba celá: podle první objednávky AllStat pozná, kdo je nový a kdo se vrací. Pak běží denní synchronizace.'),
            ],
            'troubleshooting' => [
                t('„Klíč nemá právo číst objednávky“: uživatel klíče musí být správce obchodu. Některé hostingy hlavičku Authorization zahodí, pak ji musí povolit.'),
                t('HTTP 403: požadavek zastavila ochrana webu (bezpečnostní plugin, Cloudflare). Povol v ní adresu /wp-json/wc/v3/ pro server AllStatu.'),
                t('AllStat neukládá jména, e-maily, adresy ani telefony. Zákazníka pozná podle otisku e-mailu, ze kterého se e-mail zpátky nedá přečíst. I otisk je ale osobní údaj: uveď AllStat v přehledu zpracování údajů e-shopu.'),
                t('Vymazání osobních údajů zákazníka v e-shopu se do AllStatu propíše při další synchronizaci.'),
            ],
        ],
        'facebook_pages', 'instagram_business', 'meta_ads' => [
            'console_url' => 'https://developers.facebook.com/apps/',
            'console_label' => 'Meta for Developers',
            'enable_apis' => $providerKey === 'meta_ads'
                ? ['Marketing API']
                : ($providerKey === 'instagram_business' ? [t('Instagram → „API setup with Facebook login" (NE „Instagram login")'), 'Facebook Login for Business'] : ['Pages API', 'Facebook Login for Business']),
            'property_id_format' => $providerKey === 'meta_ads' ? 'act_123456789' : ($providerKey === 'instagram_business' ? t('17841400000000000 (IG Business ID, appka ho najde sama přes propojenou stránku)') : t('Page ID (číselné)')),
            'property_id_where' => $providerKey === 'meta_ads'
                ? 'Ads Manager → Business Settings → Accounts → Ad accounts'
                : ($providerKey === 'instagram_business' ? t('Nemusíš hledat ručně, použij „Připojit Meta" (jedno přihlášení), appka IG najde přes FB stránku, ke které je propojený.') : 'Facebook Page → About → Page ID'),
            'pricing_note' => t('Graph API je zdarma; rate-limit per app/user. V Development módu funguje pro tvoje vlastní účty bez App Review (ten je až pro cizí účty v ostrém provozu).')
                . ($providerKey === 'instagram_business' ? t(' INSTAGRAM: účet musí být Business/Creator a PROPOJENÝ s FB stránkou, kterou spravuješ; scopes musí obsahovat instagram_basic + instagram_manage_insights, jinak se IG vůbec nenabídne.') : ''),
            'token_note' => $providerKey === 'instagram_business'
                ? t('Nejjednodušší cesta je „Připojit Meta" (bulk), jedno přihlášení připojí FB stránky i IG účty, nemusíš nic vyplňovat ručně. V Meta App použij produkt Instagram → „API setup with Facebook login".')
                : '',
            'steps' => [
                t('developers.facebook.com → Create App → typ Business.'),
                t('Add Product → „Facebook Login for Business" → Settings → vlož callback URL z patičky do Valid OAuth Redirect URIs.'),
                $providerKey === 'instagram_business'
                    ? t('Add Product → „Instagram" → otevři „API setup with Facebook login" (NE „Instagram login"). Tím se zpřístupní oprávnění instagram_basic + instagram_manage_insights.')
                    : t('Přidej příslušný produkt (Pages API / Marketing API).'),
                t('Settings → Basic → zkopíruj App ID (= Client ID) a App secret (= Client secret).'),
                $providerKey === 'instagram_business'
                    ? t('Ověř, že IG je Business/Creator a propojený s FB stránkou (Meta Business Suite). Pak použij „Připojit Meta", Property ID (IG ID) appka doplní sama.')
                    : t('Property ID vyplň podle formátu výše.'),
                t('V dev módu funguje jen pro role admin/developer; pro ostrý běh projdi App Review na vyžadované scopes.'),
                t('Ulož a spusť OAuth (nebo rovnou „Připojit Meta").'),
            ],
        ],
        'linkedin_company' => [
            'console_url' => 'https://www.linkedin.com/developers/apps',
            'console_label' => t('LinkedIn Developers, tady vytvoříš aplikaci'),
            'enable_apis' => [t('Community Management API (LinkedIn ji musí schválit, řádově dny)')],
            'property_id_format' => t('urn:li:organization:ČÍSLO   (např. urn:li:organization:12345678)'),
            'property_id_where' => t('Otevři svou LinkedIn stránku jako správce, v adrese je „.../company/ČÍSLO/" (potřebuješ to ČÍSELNÉ ID, ne název). Když v adrese vidíš jen název (např. /company/nazev-firmy/), číslo najdeš v aplikaci na linkedin.com/developers → tvoje app → záložka „Auth" v sekci propojené organizace. Můžeš sem vložit i jen samotné ČÍSLO, AllStat ho sám doplní na urn:li:organization:ČÍSLO.'),
            'pricing_note' => t('API je zdarma. ALE čtení statistik stránky vyžaduje, aby ti LinkedIn schválil produkt „Community Management API" (trvá pár dní). Než schválí: OAuth projde, ale statistiky vrátí chybu 403, to je normální, počkej na schválení.'),
            'approval' => t('Nejdřív požádej o produkt „Community Management API“ (LinkedIn Developers → tvoje aplikace → Products → Request access). Bez schválení statistiky vrací chybu 403. Schválení trvá řádově dny.'),
            'token_note' => t('Životnost přihlášení: LinkedIn access token platí 60 dní. Automatické obnovování (refresh token s platností 12 měsíců) dostaneš JEN po schválení produktu Community Management API, pak AllStat token obnovuje sám a ručně se přihlašuješ až ~1× ročně. Bez schváleného produktu refresh token nepřijde a OAuth musíš opakovat ručně každých ~60 dní.'),
            'field_map' => [
                'Web' => 'Vyber web, pod který tohle LinkedIn napojení patří.',
                'Služba' => 'Vyber „LinkedIn Company".',
                'Property / Site / Customer ID' => 'HLAVNÍ pole pro LinkedIn, vlož ID organizace ve tvaru urn:li:organization:ČÍSLO.',
                'Client ID' => 'Zkopíruj z LinkedIn app → záložka „Auth" → „Client ID".',
                'Client secret' => 'Zkopíruj z LinkedIn app → záložka „Auth" → „Primary Client Secret".',
                'OAuth scopes (jen smaž w_member_social)' => 'AllStat předvyplní r_organization_social, rw_organization_admin. Pokud ve scopes uvidíš i w_member_social, SMAŽ ho, patří k produktu „Share on LinkedIn" (publikování), AllStat ho nepoužívá a bez toho produktu LinkedIn celý OAuth odmítne (unauthorized_scope_error).',
                'Authorization URL / Token URL / API base URL' => 'Nech být, appka je předvyplní sama.',
                'Externí account ID' => 'Nech prázdné, LinkedIn ho nepoužívá (ID organizace patří do „Property / Site / Customer ID").',
            ],
            'steps' => [
                t('1) Na linkedin.com/developers dej „Create app", vyplň název a PŘIŘAĎ app ke své LinkedIn Company Page (povinné). Ulož.'),
                t('1b) OVĚŘ appku se stránkou: Settings → u propojené stránky „Verify" → vygenerovaný ověřovací odkaz musí otevřít a schválit SPRÁVCE (Super admin) té LinkedIn stránky. Když jsi správce ty, otevři odkaz sám a potvrď. Bez tohoto ověření ti LinkedIn neschválí Community Management API. Ověření je nevratné.'),
                t('2) V appce otevři záložku „Auth". Najdeš tam „Client ID" a „Primary Client Secret", ty za chvíli zkopíruješ sem do formuláře.'),
                t('3) Pořád v „Auth" → „OAuth 2.0 settings" → „Authorized redirect URLs" → „Add redirect URL" → vlož přesně callback URL z rámečku nad tímto návodem (vč. https:// a celé domény). Ulož.'),
                t('4) Záložka „Products" → u „Community Management API" dej „Request access" a vyplň formulář. LinkedIn schvaluje řádově dny, do té doby statistiky nepůjdou (OAuth ale projde). Teprve tento produkt dá scope na čtení statistik (r_organization_social) a zapne refresh token, aby AllStat token obnovoval sám (jinak musíš re-auth ručně po 60 dnech).'),
                t('5) Zjisti ČÍSELNÉ ID své stránky (viz „Kde najít Property ID" výše) a vlož ho do pole „Property / Site / Customer ID" jako urn:li:organization:ČÍSLO.'),
                t('6) Zkopíruj „Client ID" a „Primary Client Secret" z kroku 2 do polí „Client ID" a „Client secret" tady ve formuláři.'),
                t('7) Před spuštěním OAuth zkontroluj pole „OAuth scopes": nech jen r_organization_social, rw_organization_admin. Kdyby tam bylo i w_member_social, smaž ho, jinak LinkedIn OAuth odmítne (unauthorized_scope_error). Pak „Uložit napojení" a „Spustit OAuth" → přihlas se na LinkedIn a potvrď přístup. Tokeny se uloží samy.'),
                t('8) Dej „Otestovat napojení". Test teď kontroluje přímo statistiky organizace (ne profil), takže když projde, půjde i stahování dat. Dokud LinkedIn neschválí produkt Community Management API, uvidíš 403, to je v pořádku, po schválení test zopakuj.'),
            ],
            'troubleshooting' => [
                t('403 „ACCESS_DENIED … me.GET.NO_VERSION": tuhle hlášku vracel starší test napojení, volal profilový endpoint /v2/me, na který firemní (organization) token nemá oprávnění. Test už ho nepoužívá (kontroluje rovnou statistiky organizace), takže by se tahle konkrétní hláška neměla vracet. Pokud přesto vidíš 403, jde o některý z bodů níže.'),
                t('403 u statistik organizace: nejčastěji LinkedIn ještě neschválil produkt „Community Management API" (po žádosti řádově dny, do schválení je 403 normální, počkej). Další příčiny: nejsi správce (admin) té LinkedIn stránky; nebo OAuth proběhl bez scope r_organization_social, zkontroluj pole „OAuth scopes" a spusť OAuth znovu.'),
                t('400 / „Invalid organizationalEntity": špatné Property ID. Musí být přesně urn:li:organization:ČÍSLO (číselné ID stránky, ne název).'),
                t('401 / vypršelé přihlášení: token platí 60 dní a bez schváleného produktu se sám neobnovuje. Dej „Spustit OAuth" znovu.'),
                t('unauthorized_scope_error při OAuth: v poli „OAuth scopes" nech jen r_organization_social, rw_organization_admin a smaž w_member_social.'),
            ],
        ],
        'google_ads' => [
            'console_url' => 'https://console.cloud.google.com/',
            'console_label' => 'Google Cloud Console',
            'enable_apis' => ['Google Ads API'],
            'property_id_format' => t('1234567890 (Customer ID bez pomlček)'),
            'property_id_where' => t('Google Ads → vpravo nahoře vedle účtu'),
            'pricing_note' => t('Zdarma. Developer token už není potřeba (Google ho zrušil 9. 9. 2026), přístup teď určuje Google Cloud projekt OAuth klienta: nový projekt má úroveň Test (jen testovací účty), na skutečný účet je potřeba Explorer (2 880 operací/den) nebo Basic (15 000/den).'),
            'approval' => t('Nejdřív požádej o úroveň přístupu Explorer: Google Cloud Console → Google Ads API → Overview → „Upgrade access level“. Nový projekt smí jen na testovací účty, na skutečný účet až po schválení (obvykle do 10 pracovních dnů).'),
            'steps' => [
                t('Google Cloud Console → povol "Google Ads API", vytvoř OAuth client (Web), redirect URI z patičky.'),
                t('Google Cloud Console → Google Ads API → Overview → „Upgrade access level" → požádej o Explorer. Bez něj projekt smí jen na testovací účty, schválení trvá obvykle do 10 pracovních dnů.'),
                t('Client ID + Client Secret vlož do formuláře.'),
                t('Customer ID (bez pomlček) vlož do Property ID. Když účet spravuješ přes manažerský (MCC) účet, vyplň i MCC / Login customer ID.'),
                t('Ulož a spusť OAuth.'),
            ],
        ],
        'microsoft_ads' => [
            'console_url' => 'https://console.cloud.google.com/apis/credentials',
            'console_label' => 'Google Cloud Console',
            'enable_apis' => [],
            'property_id_format' => t('Číselné Account ID'),
            'property_id_where' => t('Microsoft Advertising → nastavení účtu → číslo účtu (Account ID). Customer ID je samostatné číslo zákazníka.'),
            'pricing_note' => t('Reporting API vyžaduje Developer Token. Dostupnost a limity závisejí na schváleném přístupu.'),
            'approval' => t('Nejdřív si vyžádej Developer Token v Microsoft Advertising Developer Portalu (developers.ads.microsoft.com). Bez schváleného tokenu Reporting API neodpovídá.'),
            'token_note' => t('Pro přihlášení Google účtem založ Google OAuth webovou aplikaci. Redirect URI je callback AllStatu. Google OAuth žádá profile, email a offline přístup; uživatel musí mít přístup k reklamnímu účtu. Varianta Microsoft Entra zůstává dostupná přes Pokročilé nastavení.'),
            'steps' => [
                t('V Google Cloud Console vytvoř OAuth client typu Web application a nastav přesnou adresu callbacku z AllStatu jako Authorized redirect URI.'),
                t('Vytvoř Client secret a zkopíruj Client ID. Developer Token vyžádej v Microsoft Advertising Developer Portalu (developers.ads.microsoft.com).'),
                t('Pro Microsoft Entra nastav Authorization URL https://login.microsoftonline.com/{tenant}/oauth2/v2.0/authorize a Token URL https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token. V obou použij stejný tenant: common, organizations, consumers, GUID nebo doménu.'),
                t('Vyplň Account ID, Customer ID, Client ID, Client secret a Developer Token. Ulož napojení a spusť OAuth.'),
                t('Otestuj napojení a potom stáhni historii. Údaje se ukládají v měně reklamního účtu.'),
            ],
        ],
        default => [],
    };
}

/**
 * Per-provider connection form: only the fields a given provider actually needs, with
 * provider-specific labels and short inline help. Everything else (endpoints, scopes, raw
 * tokens, status…) lives in the collapsed "Pokročilé nastavení" of source-edit.php.
 *
 * Field spec keys:
 *   name        POST/column name (or virtual name for config fields)
 *   label       visible label
 *   type        text | password
 *   placeholder optional placeholder
 *   help        short hint under the input
 *   required    informational only (rendered as "(nutné)"; not a hard HTML required – keeps
 *               partial saves / "Převzít údaje" flow working)
 *   secret      name of the *_enc column to check → shows "uloženo" placeholder, value stays blank
 *   config      stores this field into config_json[<key>] instead of a column
 *   secret_config  config field that is a secret (blank on edit = keep existing)
 *
 * connect: 'oauth' (Client ID/Secret + Spustit OAuth), 'token' (API klíč, bez OAuth) nebo
 *          'meta' (připojuje se přes "Připojit přes Meta").
 */
function allstat_provider_form_schema(string $providerKey): array
{
    $clientId = [
        'name' => 'client_id', 'label' => 'Client ID', 'type' => 'text',
        'help' => t('Z OAuth aplikace providera (viz „Podrobný návod" níže).'), 'required' => true,
    ];
    $googleClientId = [
        'name' => 'client_id', 'label' => 'Client ID (Google OAuth)', 'type' => 'text',
        'help' => t('Google Cloud Console → Credentials → OAuth client. Stejný pro GA4/GSC/Ads, u dalšího Google napojení použij tlačítko „Převzít údaje".'), 'required' => true,
    ];
    $clientSecret = [
        'name' => 'client_secret', 'label' => 'Client secret', 'type' => 'password',
        'secret' => 'client_secret_enc', 'help' => t('Ukládá se šifrovaně. Při úpravě nech prázdné pro zachování.'), 'required' => true,
    ];

    return match ($providerKey) {
        'ga4' => [
            'connect' => 'oauth',
            'intro' => t('Návštěvnost, zdroje, konverze a chování uživatelů z Google Analytics 4.'),
            'fields' => [
                ['name' => 'property_id', 'label' => 'GA4 Property ID', 'type' => 'text', 'placeholder' => '123456789',
                 'help' => t('Jen číslo: GA4 → Admin → Property settings → Property ID. NE Measurement ID (G-…) ani Stream ID. Prefix „properties/" doplní appka.'), 'required' => true],
                $googleClientId,
                $clientSecret,
            ],
        ],
        'gsc' => [
            'connect' => 'oauth',
            'intro' => t('Dotazy, prokliky, zobrazení a pozice ve vyhledávání z Google Search Console.'),
            'fields' => [
                ['name' => 'property_id', 'label' => 'Search Console property', 'type' => 'text', 'placeholder' => 'sc-domain:example.com',
                 'help' => t('Přesný siteUrl: „sc-domain:example.com" (doménová property) nebo „https://example.com/" (URL-prefix). Zkopíruj ze Search Console → Settings.'), 'required' => true],
                $googleClientId,
                $clientSecret,
            ],
        ],
        'google_ads' => [
            'connect' => 'oauth',
            'intro' => t('Útrata, prokliky, konverze a kampaně z Google Ads.'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Customer ID (bez pomlček)'), 'type' => 'text', 'placeholder' => '1234567890',
                 'help' => t('Číslo účtu z Google Ads (vpravo nahoře vedle názvu), bez pomlček.'), 'required' => true],
                $googleClientId,
                $clientSecret,
                ['name' => 'login_customer_id', 'label' => t('MCC / Login customer ID (volitelné)'), 'type' => 'text', 'config' => 'login_customer_id',
                 'help' => t('Jen pokud přistupuješ přes manažerský účet. Bez pomlček.'), 'required' => false],
            ],
        ],
        'microsoft_ads' => [
            'connect' => 'oauth',
            'intro' => t('Denní výkon účtu a kampaní Microsoft Ads.'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Account ID'), 'type' => 'text', 'placeholder' => '123456789',
                 'help' => t('Číselné ID reklamního účtu.'), 'required' => true],
                ['name' => 'customer_id', 'label' => t('Customer ID'), 'type' => 'text', 'config' => 'customer_id',
                 'help' => t('Číselné ID zákazníka, pod kterým je účet dostupný.'), 'required' => true],
                ['name' => 'report_timezone', 'label' => t('Časová zóna reportu'), 'type' => 'text', 'config' => 'report_timezone',
                 'placeholder' => 'BelgradeBratislavaBudapestLjubljanaPrague',
                 'help' => t('Výchozí je Praha. Pro účet v jiné zóně zadej hodnotu ReportTimeZone z dokumentace Microsoft Advertising.'), 'required' => false],
                ['name' => 'client_id', 'label' => 'Client ID (Google OAuth)', 'type' => 'text',
                 'help' => t('Google Cloud Console → Credentials → OAuth client typu Web application. Pro variantu Microsoft Entra nastav její URL v Pokročilém nastavení.'), 'required' => true],
                $clientSecret,
                ['name' => 'developer_token', 'label' => 'Developer Token', 'type' => 'password', 'config' => 'developer_token', 'secret_config' => true,
                 'help' => t('Ukládá se šifrovaně. Prázdné pole při úpravě zachová uloženou hodnotu.'), 'required' => true],
            ],
        ],
        'youtube' => [
            'connect' => 'oauth',
            'intro' => t('Statistiky YouTube kanálu: odběratelé, zhlédnutí, sledovaný čas, zdroje návštěvnosti, demografie a výkon jednotlivých videí.'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('ID kanálu'), 'type' => 'text', 'placeholder' => 'UCxxxxxxxxxxxxxxxxxxxxxx',
                 'help' => t('Nech prázdné, appka vezme kanál Google účtu, kterým projdeš OAuth (u kanálu na účtu značky vyber při přihlášení ten účet značky). Vyplň jen, když má účet víc kanálů: YouTube Studio → Nastavení → Kanál → Rozšířená nastavení → „ID kanálu" (začíná UC).'), 'required' => false],
                $googleClientId,
                $clientSecret,
            ],
        ],
        'clarity' => [
            'connect' => 'token',
            'intro' => t('Návštěvy a chování z Microsoft Clarity. (Heatmapy a nahrávky zůstávají v Clarity.)'),
            'fields' => [
                ['name' => 'property_id', 'label' => 'Clarity Project ID', 'type' => 'text', 'placeholder' => 'abcd1234ef',
                 'help' => 'Clarity → Settings → Overview / Setup → Project ID.', 'required' => true],
                ['name' => 'access_token', 'label' => 'API token', 'type' => 'password', 'secret' => 'access_token_enc',
                 'help' => t('Clarity → Settings → Data Export → Generate API token. Ukládá se šifrovaně. Clarity nepoužívá OAuth.'), 'required' => true],
            ],
        ],
        'openai_ads' => [
            'connect' => 'token',
            'intro' => t('Útrata, zobrazení, prokliky, konverze a kampaně reklam v ChatGPT (OpenAI Ads).'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Účet (název nebo ID)'), 'type' => 'text', 'placeholder' => 'Firma – ChatGPT',
                 'help' => t('Jen pro přehled, klíč je vázaný na jeden reklamní účet.'), 'required' => false],
                ['name' => 'access_token', 'label' => t('API klíč'), 'type' => 'password', 'secret' => 'access_token_enc',
                 'help' => t('Klíč Správce reklam (Ads Manager API key), ne konverzní klíč. Ukládá se šifrovaně.'), 'required' => true],
            ],
        ],
        'bing_wmt' => [
            'connect' => 'token',
            'intro' => t('Kliknutí, zobrazení, dotazy a stránky z vyhledávání Bing, procházení webu robotem, indexace a zpětné odkazy (Bing Webmaster Tools).'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Web (URL)'), 'type' => 'text', 'placeholder' => 'https://www.example.cz/',
                 'help' => t('Adresa webu přesně jako v Bing Webmaster Tools (včetně https:// a lomítka na konci).'), 'required' => true],
                ['name' => 'access_token', 'label' => t('API klíč'), 'type' => 'password', 'secret' => 'access_token_enc',
                 'help' => t('Bing Webmaster Tools → Nastavení → Přístup k API → Klíč API. Ukládá se šifrovaně.'), 'required' => true],
            ],
        ],
        'google_business' => [
            'connect' => 'oauth',
            'intro' => t('Zobrazení profilu firmy v Hledání a Mapách Google, kliknutí na web, telefonáty, trasy, rezervace a hledané výrazy (Google Business Profile).'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Location ID (volitelné)'), 'type' => 'text', 'placeholder' => 'locations/1234567890',
                 'help' => t('Nech prázdné, AllStat po přihlášení najde první profil firmy účtu. Vyplň jen u účtu s víc profily.'), 'required' => false],
                $googleClientId,
                $clientSecret,
            ],
        ],
        'google_merchant' => [
            'connect' => 'oauth',
            'intro' => t('Kliknutí a zobrazení produktů na Googlu (Nákupy, neplacené záznamy), nejlepší produkty a zdraví produktového feedu z Google Merchant Center. Jen čtení.'),
            'fields' => [
                ['name' => 'property_id', 'label' => 'Merchant Center ID', 'type' => 'text', 'placeholder' => '1234567890',
                 'help' => t('Číslo účtu z Merchant Center (vpravo nahoře u názvu účtu), jen číslice.'), 'required' => true],
                $googleClientId,
                $clientSecret,
            ],
        ],
        'tiktok_ads' => [
            'connect' => 'oauth',
            'intro' => t('Útrata, zobrazení, prokliky, konverze a kampaně z TikTok Ads.'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Advertiser ID (volitelné)'), 'type' => 'text', 'placeholder' => '7012345678901234567',
                 'help' => t('Číslo reklamního účtu. Když ho necháš prázdné, doplní se po OAuth.'), 'required' => false],
                ['name' => 'client_id', 'label' => 'App ID', 'type' => 'text',
                 'help' => t('TikTok API for Business → My Apps → tvoje aplikace → App ID.'), 'required' => true],
                ['name' => 'client_secret', 'label' => 'Secret', 'type' => 'password', 'secret' => 'client_secret_enc',
                 'help' => t('Ukládá se šifrovaně. Při úpravě nech prázdné pro zachování.'), 'required' => true],
            ],
        ],
        'seznam_wmt' => [
            'connect' => 'token',
            'intro' => t('Stav INDEXACE webu ve vyhledávači Seznam.cz (kolik stránek je zaindexovaných, obsahových, s chybou) a jeho vývoj v čase. Pozn.: Seznam Webmaster API nedává návštěvnost/dotazy, jen indexaci.'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Web (URL)'), 'type' => 'text', 'placeholder' => 'https://www.example.cz',
                 'help' => t('Web, ke kterému klíč patří, jen pro přehled (klíč je vázaný na konkrétní web).'), 'required' => false],
                ['name' => 'access_token', 'label' => t('API klíč'), 'type' => 'password', 'secret' => 'access_token_enc',
                 'help' => t('reporter.seznam.cz → tvůj web → Nastavení → „Klíč k API" (40 znaků). Ukládá se šifrovaně. Seznam nepoužívá OAuth.'), 'required' => true],
            ],
        ],
        'leadhub' => [
            'connect' => 'token',
            'intro' => t('Výkon e-mailových a SMS kampaní a automatizací z Leadhubu: doručení, otevření, prokliky, odhlášení, připsané objednávky a tržby, vývoj listů a segmentů.'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Podnik (název)'), 'type' => 'text', 'placeholder' => 'Můj e-shop',
                 'help' => t('Jen pro přehled, token patří k jednomu podniku.'), 'required' => false],
                ['name' => 'access_token', 'label' => t('API token'), 'type' => 'password', 'secret' => 'access_token_enc',
                 'help' => t('Leadhub → Nastavení → Leadhub API → Zobrazit token. Potřebná oprávnění jsou v návodu níže. Ukládá se šifrovaně.'), 'required' => true],
                ['name' => 'attribution_model', 'label' => t('Atribuční model'), 'type' => 'select', 'config' => 'attribution_model',
                 'options' => allstat_leadhub_attribution_models(),
                 'help' => t('Jak dlouho po otevření nebo prokliku se objednávka připíše kampani. Výchozí je stejný jako v Leadhubu.'), 'required' => false],
            ],
        ],
        'ecomail' => [
            'connect' => 'token',
            'intro' => t('Výkon e-mailových kampaní a automatizací z Ecomailu: doručení, otevření, prokliky, odhlášení, konverze a tržby, vývoj seznamů kontaktů.'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Účet (název)'), 'type' => 'text', 'placeholder' => 'firma.ecomailapp.cz',
                 'help' => t('Jen pro přehled, klíč patří k jednomu účtu.'), 'required' => false],
                ['name' => 'access_token', 'label' => t('API klíč'), 'type' => 'password', 'secret' => 'access_token_enc',
                 'help' => t('Ecomail → Správa účtu → Pro vývojáře. Ukládá se šifrovaně.'), 'required' => true],
            ],
        ],
        'woocommerce' => [
            'connect' => 'token',
            'intro' => t('Objednávky a tržby přímo z e-shopu, noví a vracející se zákazníci, jejich útrata za celou dobu a kontrola, kolik nákupů zachytil Google Analytics. Jen čtení, bez jmen a e-mailů zákazníků.'),
            'fields' => [
                ['name' => 'property_id', 'label' => t('Adresa e-shopu'), 'type' => 'text', 'placeholder' => 'https://www.example.cz',
                 'help' => t('Úvodní stránka e-shopu s WooCommerce. U existujícího napojení nejde změnit na jiný e-shop.'), 'required' => true],
                ['name' => 'client_id', 'label' => 'Consumer key', 'type' => 'text', 'placeholder' => 'ck_…',
                 'help' => t('WooCommerce → Nastavení → Pokročilé → REST API, klíč s oprávněním „Číst“.'), 'required' => true],
                ['name' => 'access_token', 'label' => 'Consumer secret', 'type' => 'password', 'secret' => 'access_token_enc',
                 'help' => t('Začíná na cs_. WooCommerce ho ukáže jen při vytvoření klíče. Ukládá se šifrovaně.'), 'required' => true],
                ['name' => 'paid_statuses', 'label' => t('Stavy, které se počítají jako nákup'), 'type' => 'text', 'config' => 'paid_statuses', 'placeholder' => 'processing, completed',
                 'help' => t('Nech prázdné pro výchozí: zpracovává se a dokončeno. Když prodáváš na převod a chceš počítat i nezaplacené, přidej on-hold; vlastní stavy napiš jejich kódem. Změna se projeví při další synchronizaci.'), 'required' => false],
            ],
        ],
        'facebook_pages', 'instagram_business', 'meta_ads' => [
            'connect' => 'meta',
            'intro' => match ($providerKey) {
                'meta_ads' => t('Reklamní výkon z Meta Ads (útrata, ROAS, kampaně, kreativy).'),
                'instagram_business' => t('Příspěvky, dosah, zapojení a sledující z Instagram Business účtu.'),
                default => t('Příspěvky, dosah, reakce a sledující z Facebook stránky.'),
            },
            'fields' => [
                ['name' => 'property_id',
                 'label' => $providerKey === 'meta_ads' ? 'Ad account ID' : ($providerKey === 'instagram_business' ? 'Instagram Business ID' : 'Page ID'),
                 'type' => 'text',
                 'placeholder' => $providerKey === 'meta_ads' ? 'act_123456789' : '123456789',
                 'help' => t('Obvykle vyplní „Připojit přes Meta" automaticky, ručně měnit není potřeba.'), 'required' => false],
            ],
        ],
        'linkedin_company' => [
            'connect' => 'oauth',
            'intro' => t('Statistiky firemní LinkedIn stránky. Vyžaduje schválení produktu Community Management API (do schválení vrací 403, to je normální).'),
            'fields' => [
                ['name' => 'property_id', 'label' => 'ID organizace (URN)', 'type' => 'text', 'placeholder' => 'urn:li:organization:12345678',
                 'help' => t('Ve tvaru urn:li:organization:ČÍSLO. Číslo najdeš v URL své stránky jako správce (/company/ČÍSLO/) nebo v LinkedIn Developers → tvoje app → Auth.'), 'required' => true],
                $clientId,
                $clientSecret,
                ['name' => 'scopes', 'label' => 'OAuth scopes', 'type' => 'text',
                 'help' => t('Nech POUZE: r_organization_social, rw_organization_admin. Kdyby tu bylo w_member_social, SMAŽ ho, jinak LinkedIn OAuth odmítne (unauthorized_scope_error).'), 'required' => false],
            ],
        ],
        default => [
            'connect' => 'oauth',
            'intro' => '',
            'fields' => [$clientId, $clientSecret],
        ],
    };
}

/**
 * Merge structured config inputs (currently Google Ads: login_customer_id)
 * into a config_json string, preserving an existing secret value when its field is left blank.
 * Returns the JSON string to store, '' to clear, or NULL when the provider has no structured
 * config (caller then leaves config_json untouched / handled by the raw textarea).
 */
function allstat_compose_config_json(string $providerKey, array $post, ?string $existingJson): ?string
{
    $schema = allstat_provider_form_schema($providerKey);
    $configFields = array_filter($schema['fields'] ?? [], static fn ($f) => !empty($f['config']));

    if (!$configFields) {
        return null;
    }

    $out = [];
    if ($existingJson !== null && $existingJson !== '') {
        $decoded = json_decode($existingJson, true);
        if (is_array($decoded)) {
            $out = $decoded;
        }
    }

    foreach ($configFields as $field) {
        $key = (string) $field['config'];
        $value = trim((string) ($post[$field['name']] ?? ''));

        if ($value !== '') {
            $out[$key] = $value;
        } elseif (empty($field['secret_config'])) {
            unset($out[$key]); // non-secret cleared → remove; secret blank → keep existing
        }
    }

    return $out ? json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '';
}

/** Atribuční modely Leadhubu (okno po otevření, okno po prokliku). Výchozí v24h7d je i výchozí Leadhubu. */
function allstat_leadhub_attribution_models(): array
{
    return [
        'v24h7d' => t('24 h po otevření, 7 dní po prokliku (výchozí)'),
        'v48h14d' => t('48 h po otevření, 14 dní po prokliku'),
        'v72h30d' => t('72 h po otevření, 30 dní po prokliku'),
        'v30d30d' => t('30 dní po otevření i prokliku'),
        'v30dn' => t('30 dní po otevření, prokliky se nepočítají'),
    ];
}

function allstat_provider_categories(): array
{
    return [
        'analytics' => t('Analytics'),
        'seo' => 'SEO',
        'social' => t('Social'),
        'ppc' => 'PPC',
        'email' => t('E-mail'),
        'shop' => t('E-shop'),
    ];
}

function allstat_provider_allowed_hosts(string $providerKey): array
{
    return match ($providerKey) {
        'ga4', 'gsc', 'google_ads' => [
            'accounts.google.com',
            'oauth2.googleapis.com',
            'analyticsdata.googleapis.com',
            'searchconsole.googleapis.com',
            'googleads.googleapis.com',
        ],
        'microsoft_ads' => [
            'accounts.google.com',
            'oauth2.googleapis.com',
            'login.microsoftonline.com',
            'reporting.api.bingads.microsoft.com',
            'reporting.api.sandbox.bingads.microsoft.com',
        ],
        'youtube' => [
            'accounts.google.com',
            'oauth2.googleapis.com',
            'www.googleapis.com',
            'youtubeanalytics.googleapis.com',
        ],
        'facebook_pages', 'instagram_business', 'meta_ads' => [
            'www.facebook.com',
            'graph.facebook.com',
        ],
        'linkedin_company' => [
            'www.linkedin.com',
            'api.linkedin.com',
        ],
        'clarity' => [
            'www.clarity.ms',
        ],
        'seznam_wmt' => [
            'reporter.seznam.cz',
        ],
        'openai_ads' => [
            'api.ads.openai.com',
        ],
        'bing_wmt' => [
            'ssl.bing.com',
        ],
        'google_business' => [
            'accounts.google.com',
            'oauth2.googleapis.com',
            'businessprofileperformance.googleapis.com',
        ],
        'google_merchant' => [
            'accounts.google.com',
            'oauth2.googleapis.com',
            'merchantapi.googleapis.com',
        ],
        'tiktok_ads' => [
            'business-api.tiktok.com',
        ],
        'leadhub' => [
            'api.leadhub.co',
        ],
        'ecomail' => [
            'api2.ecomailapp.cz',
        ],
        default => [],
    };
}

function allstat_provider_url_allowed(string $providerKey, ?string $url): bool
{
    $url = trim((string) $url);

    if ($url === '') {
        return true;
    }

    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));

    if ($scheme !== 'https' || $host === '') {
        return false;
    }

    return in_array($host, allstat_provider_allowed_hosts($providerKey), true);
}

/** OAuth endpointy určují identitu; nepovolíme smíchat Google autorizaci s Entra tokenem. */
function allstat_microsoft_ads_identity_provider(array $connection): ?string
{
    $auth = (string) ($connection['auth_url'] ?? '');
    $token = (string) ($connection['token_url'] ?? '');
    if ($auth === 'https://accounts.google.com/o/oauth2/v2/auth' && $token === 'https://oauth2.googleapis.com/token') {
        return 'Google';
    }
    $prefix = 'https://login.microsoftonline.com/';
    if (str_starts_with($auth, $prefix)
        && preg_match('#^https://login\.microsoftonline\.com/([A-Za-z0-9.-]+)/oauth2/v2\.0/authorize$#D', $auth, $matches) === 1
        && $token === $prefix . $matches[1] . '/oauth2/v2.0/token'
        && (in_array(strtolower($matches[1]), ['common', 'organizations', 'consumers'], true)
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $matches[1]) === 1
            || (filter_var($matches[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false && str_contains($matches[1], '.')))) {
        return 'Microsoft';
    }
    return null;
}

/** Reporting host must never be an OAuth host, even though both are allowed provider URLs. */
function allstat_microsoft_ads_api_base_allowed(?string $url): bool
{
    return in_array($url, [
        'https://reporting.api.bingads.microsoft.com',
        'https://reporting.api.sandbox.bingads.microsoft.com',
    ], true);
}

/**
 * Znovu ověří adresy uložené u napojení (auth_url, token_url, api_base_url) těsně před tím, než se na ně
 * pošle token nebo client secret. Formulář je kontroluje při uložení, ale v DB mohou být i ze starší verze
 * nebo z importu. Vrací null, když je vše v pořádku, jinak text chyby pro uživatele.
 */
function allstat_connection_urls_error(array $connection): ?string
{
    $providerKey = (string) ($connection['provider_key'] ?? '');

    foreach (['auth_url' => 'Authorization URL', 'token_url' => 'Token URL', 'api_base_url' => 'API Base URL'] as $field => $label) {
        if (!allstat_provider_url_allowed($providerKey, (string) ($connection[$field] ?? ''))) {
            return t('{label} u napojení nemíří přes HTTPS na povolenou doménu providera. Opravte ji v úpravě napojení.', ['label' => $label]);
        }
    }

    if ($providerKey === 'microsoft_ads' && allstat_microsoft_ads_identity_provider($connection) === null) {
        return t('Microsoft Ads: Authorization URL a Token URL musí být odpovídající oficiální dvojice Google nebo Microsoft OAuth.');
    }

    if ($providerKey === 'microsoft_ads' && !allstat_microsoft_ads_api_base_allowed((string) ($connection['api_base_url'] ?? ''))) {
        return t('Microsoft Ads: API Base URL musí být oficiální Reporting API host.');
    }

    return null;
}

/**
 * Compact inline SVG brand mark for the dashboard source picker (native <option> can't render SVG,
 * so the picker is a custom listbox). 16×16 rendering of a 24-grid, brand colours, aria-hidden.
 * Key 'overview' = the GA4+GSC overview entry; unknown provider keys get a neutral chart glyph.
 */
function allstat_provider_icon_svg(string $providerKey): string
{
    $svg = static fn (string $body): string => '<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false">' . $body . '</svg>';

    return match ($providerKey) {
        'overview' => $svg('<path d="M12 3 2.5 8 12 13l9.5-5z" fill="#2563eb"/><path d="m4.5 11.5-2 1L12 17.5l9.5-5-2-1L12 15z" fill="#60a5fa"/><path d="m4.5 16-2 1L12 22l9.5-5-2-1L12 20z" fill="#93c5fd"/>'),
        'ga4' => $svg('<rect x="16.5" y="3" width="5" height="18" rx="2.5" fill="#F9AB00"/><rect x="9.5" y="10" width="5" height="11" rx="2.5" fill="#E37400"/><circle cx="5" cy="18.5" r="2.5" fill="#E37400"/>'),
        'gsc' => $svg('<circle cx="10.5" cy="10.5" r="6" fill="none" stroke="#4285F4" stroke-width="2.6"/><path d="m15 15 5.5 5.5" stroke="#4285F4" stroke-width="2.6" stroke-linecap="round"/>'),
        // Clarity = modré trojúhelníkové „prisma" se třemi fasetami (světlá špička / střední klín /
        // tmavá základna); stroke v barvě výplně + round join = zakulacené rohy jako v originálu.
        'clarity' => $svg('<path d="M12 2.6 21.5 20.6H2.5z" fill="#3078E7" stroke="#3078E7" stroke-width="2.6" stroke-linejoin="round"/><path d="M7.1 11.7 19.2 15.7l2.3 4.9H2.5z" fill="#1B4DC1" stroke="#1B4DC1" stroke-width="2.6" stroke-linejoin="round"/><path d="M12 2.6 16.7 10.9 7.1 11.7z" fill="#9CC3F5" stroke="#9CC3F5" stroke-width="2.6" stroke-linejoin="round"/>'),
        'facebook_pages' => $svg('<path fill="#1877F2" d="M22 12a10 10 0 1 0-11.6 9.9v-7H7.9V12h2.5V9.8c0-2.5 1.5-3.9 3.8-3.9 1.1 0 2.2.2 2.2.2v2.5h-1.3c-1.2 0-1.6.8-1.6 1.6V12h2.8l-.4 2.9h-2.4v7A10 10 0 0 0 22 12z"/>'),
        'instagram_business' => $svg('<rect x="3" y="3" width="18" height="18" rx="5" fill="none" stroke="#E4405F" stroke-width="2.2"/><circle cx="12" cy="12" r="4" fill="none" stroke="#E4405F" stroke-width="2.2"/><circle cx="17.2" cy="6.8" r="1.4" fill="#E4405F"/>'),
        'linkedin_company' => $svg('<rect x="2.5" y="2.5" width="19" height="19" rx="3" fill="#0A66C2"/><rect x="6" y="10" width="2.8" height="8" fill="#fff"/><circle cx="7.4" cy="6.9" r="1.6" fill="#fff"/><path d="M11.5 10h2.7v1.2c.5-.8 1.4-1.4 2.7-1.4 2.1 0 3.1 1.3 3.1 3.6V18h-2.8v-4.1c0-1.1-.4-1.7-1.3-1.7-1 0-1.6.7-1.6 1.9V18h-2.8z" fill="#fff"/>'),
        'meta_ads' => $svg('<circle cx="7.5" cy="12" r="4.4" fill="none" stroke="#0081FB" stroke-width="2.2"/><circle cx="16.5" cy="12" r="4.4" fill="none" stroke="#0081FB" stroke-width="2.2"/>'),
        'google_ads' => $svg('<rect x="9.4" y="3.2" width="5.2" height="15.4" rx="2.6" transform="rotate(-30 12 11)" fill="#4285F4"/><rect x="9.4" y="3.2" width="5.2" height="15.4" rx="2.6" transform="rotate(30 12 11)" fill="#FBBC04"/><circle cx="5.4" cy="18.3" r="2.7" fill="#34A853"/>'),
        // OpenAI: černá „květina“ z šesti zaoblených článků (zjednodušeno na kruh se šestiúhelníkem).
        'openai_ads' => $svg('<circle cx="12" cy="12" r="10" fill="#0D0D0D"/><path d="M12 6.2 17 9.1v5.8L12 17.8 7 14.9V9.1z" fill="none" stroke="#fff" stroke-width="1.8" stroke-linejoin="round"/>'),
        'microsoft_ads' => $svg('<path d="M3 4h8l3 8-3 8H3l3-8z" fill="#00A4EF"/><path d="M14 4h7v16h-7l-3-8z" fill="#7FBA00"/>'),
        // Bing: zjednodušené „b“ s vlajkou v barvě Bing.
        'bing_wmt' => $svg('<path d="M6 2.5 10 4v12.2l5-2.9-2.3-1.1-1.5-3.6L18.5 11v4.6L10 20.5 6 18.3z" fill="#008373"/>'),
        // Business Profile: modrý obchod se stříškou.
        'google_business' => $svg('<path d="M3.5 9.5 5 4h14l1.5 5.5c0 1.4-1.1 2.5-2.5 2.5s-2.5-1.1-2.5-2.5c0 1.4-1.1 2.5-2.5 2.5S10.5 10.9 10.5 9.5C10.5 10.9 9.4 12 8 12S5.5 10.9 5.5 9.5c0 1.4-1 2.5-2 2.5" fill="#4285F4"/><path d="M5 12.5V20h14v-7.5" fill="none" stroke="#4285F4" stroke-width="2"/>'),
        // Merchant Center: cenovka v barvách Googlu.
        'google_merchant' => $svg('<path d="M3 4.5A1.5 1.5 0 0 1 4.5 3H11l10 10-8 8L3 11z" fill="#4285F4"/><path d="M21 13l-8 8-5-5 8-8z" fill="#34A853"/><circle cx="7.5" cy="7.5" r="1.8" fill="#fff"/>'),
        // TikTok: nota s posunutým azurovým a růžovým stínem.
        'tiktok_ads' => $svg('<path d="M13 3h3c.3 2 1.6 3.4 3.5 3.6v3c-1.3 0-2.5-.4-3.5-1.1v6.3a5 5 0 1 1-5-5v3a2 2 0 1 0 2 2z" fill="#25F4EE" transform="translate(-.8 -.6)"/><path d="M13 3h3c.3 2 1.6 3.4 3.5 3.6v3c-1.3 0-2.5-.4-3.5-1.1v6.3a5 5 0 1 1-5-5v3a2 2 0 1 0 2 2z" fill="#FE2C55" transform="translate(.8 .6)"/><path d="M13 3h3c.3 2 1.6 3.4 3.5 3.6v3c-1.3 0-2.5-.4-3.5-1.1v6.3a5 5 0 1 1-5-5v3a2 2 0 1 0 2 2z" fill="#111"/>'),
        'youtube' => $svg('<rect x="2" y="5" width="20" height="14" rx="4" fill="#FF0000"/><path d="M10 9v6l5-3z" fill="#fff"/>'),
        // Leadhub: zelená obálka se šipkou nahoru (růst z e-mailu).
        'leadhub' => $svg('<rect x="2.5" y="5" width="19" height="14" rx="2.5" fill="#16A34A"/><path d="m3.5 6.5 8.5 6.5 8.5-6.5" fill="none" stroke="#fff" stroke-width="1.8" stroke-linejoin="round"/>'),
        // Ecomail: tyrkysová obálka.
        'ecomail' => $svg('<rect x="2.5" y="5" width="19" height="14" rx="2.5" fill="#00A5A0"/><path d="m3.5 6.5 8.5 6.5 8.5-6.5" fill="none" stroke="#fff" stroke-width="1.8" stroke-linejoin="round"/>'),
        // WooCommerce: fialová nákupní taška.
        'woocommerce' => $svg('<path d="M4 8h16l1 13H3z" fill="#7F54B3"/><path d="M8 10.5V7a4 4 0 0 1 8 0v3.5" fill="none" stroke="#7F54B3" stroke-width="2" stroke-linecap="round"/><path d="M8 10.5V8h8v2.5" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round"/>'),
        'seznam_wmt' => $svg('<circle cx="12" cy="12" r="9.5" fill="#CC0000"/><path d="M15.6 8.4c-.8-.8-2-1.2-3.4-1.2-2.3 0-3.9 1.2-3.9 3 0 3.4 5.6 2.3 5.6 4.1 0 .7-.7 1.1-1.8 1.1-1.2 0-2.3-.5-3.1-1.3l-1.3 1.7c1.1 1 2.7 1.6 4.4 1.6 2.4 0 4-1.2 4-3 0-3.5-5.6-2.5-5.6-4.2 0-.6.6-1 1.6-1 1 0 1.9.4 2.6 1z" fill="#fff"/>'),
        default => $svg('<path d="M4 19V5m0 14h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><path d="m7 14 4-4 3 3 5-6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>'),
    };
}

/**
 * Bílé Facebook „f" pro modrá CTA tlačítka „Připojit přes Meta/Facebook" – lucide brandové ikony
 * odstranil, takže <i data-lucide="facebook"> se nevykresloval (prázdná mezera + console warning).
 */
function allstat_meta_button_icon(): string
{
    return '<svg viewBox="0 0 24 24" width="15" height="15" aria-hidden="true" focusable="false"><path fill="currentColor" d="M22 12a10 10 0 1 0-11.6 9.9v-7H7.9V12h2.5V9.8c0-2.5 1.5-3.9 3.8-3.9 1.1 0 2.2.2 2.2.2v2.5h-1.3c-1.2 0-1.6.8-1.6 1.6V12h2.8l-.4 2.9h-2.4v7A10 10 0 0 0 22 12z"/></svg>';
}
