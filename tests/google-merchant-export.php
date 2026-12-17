<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/google-merchant-export.php [počet produktů pro měření, výchozí 25000]
 * Export všech produktů z Merchant Center do XLSX: obsah, řazení, zvláštní znaky, listy podle feedů a zemí, izolace
 * napojení a spotřeba. Stažení cen trhu podle zemí jede proti podvrženým odpovědím Merchant API, ven nic nejde.
 * Založí si dočasnou databázi ze schema.sql a migrací a na konci ji smaže. Soubor čte vlastním čtením ZIPu,
 * rozšíření zip nepotřebuje. ALLSTAT_TEST_KEEP=<cesta> uloží malý soubor k ruční kontrole v Excelu.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
require_once __DIR__ . '/../lib/oauth.php';
require_once __DIR__ . '/../lib/sync-engines.php';
require_once __DIR__ . '/../lib/migrations.php';
require_once __DIR__ . '/../lib/repository.php';

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

/** Soubory archivu podle centrálního adresáře; ověří i lokální hlavičky, velikosti a CRC. */
function unzip(string $zip): array
{
    $end = unpack('vdisk/vcd/ventriesDisk/ventries/Vsize/Voffset', $zip, strlen($zip) - 18);
    $out = [];
    $p = $end['offset'];
    for ($i = 0; $i < $end['entries']; $i++) {
        $e = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vname/vextra/vcomment/vdisk/vattr/Vext/Voffset', $zip, $p);
        $name = substr($zip, $p + 46, $e['name']);
        $l = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vpacked/Vsize/vname/vextra', $zip, $e['offset']);
        check($e['sig'] === 0x02014b50 && $l['sig'] === 0x04034b50 && [$l['crc'], $l['packed'], $l['size']] === [$e['crc'], $e['packed'], $e['size']], "ZIP: hlavičky $name sedí");
        $raw = substr($zip, $e['offset'] + 30 + $l['name'] + $l['extra'], $e['packed']);
        $data = $e['method'] === 8 ? gzinflate($raw) : $raw;
        check(strlen($data) === $e['size'] && crc32($data) === $e['crc'], "ZIP: obsah $name sedí");
        $out[$name] = $data;
        $p += 46 + $e['name'] + $e['extra'] + $e['comment'];
    }

    return $out;
}

/** Řádky listu jako [sloupec => hodnota]. */
function sheet(string $xml): array
{
    $doc = new DOMDocument();
    check($doc->loadXML($xml), 'list je platné XML');
    $rows = [];
    foreach ($doc->getElementsByTagName('row') as $row) {
        $cells = [];
        foreach ($row->getElementsByTagName('c') as $c) { $cells[rtrim($c->getAttribute('r'), '0123456789')] = $c->textContent; }
        $rows[] = $cells;
    }

    return $rows;
}

$dbName = 'allstat_test_gmcx_' . getmypid();
$pdo = new PDO(getenv('ALLSTAT_TEST_DSN') ?: 'mysql:host=127.0.0.1;charset=utf8mb4', getenv('ALLSTAT_TEST_USER') ?: 'root', getenv('ALLSTAT_TEST_PASS') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("CREATE DATABASE `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_czech_ci");
try {
    $pdo->exec("USE `$dbName`");
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach (array_filter(array_map('trim', preg_split('/;\s*$/m', (string) file_get_contents(__DIR__ . '/../schema.sql')) ?: [])) as $sql) { $pdo->exec($sql); }
    $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    allstat_migrate($pdo);
    $pdo->exec("INSERT INTO domains (id, name, url) VALUES (901, 'Test', 'https://test.example')");

    $insert = $pdo->prepare("INSERT INTO gmc_products (domain_id, connection_id, product_key, offer_id, language, feed_label, title, status, source_kind, availability, expires_on, price, currency, benchmark_price, benchmark_country, checked_on)
        VALUES (901, ?, ?, ?, 'cs', 'CZ', ?, ?, ?, 'IN_STOCK', '2026-12-31', ?, 'CZK', ?, 'CZ', '2026-12-17')");
    $add = static fn (int $cid, string $id, string $title, ?float $price, ?float $market, string $kind = 'own', string $status = 'eligible') => $insert->execute([$cid, 'cs~CZ~' . $id, $id, $title, $status, $kind, $price, $market]);
    $add(1, 'a1', 'Levnější _x0041_', 80, 100);
    $add(1, 'a2', '=HYPERLINK("http://x")', 150, 100);
    $add(1, 'a3', "Žluťoučký & <b>kůň</b> \"5 l\"\x0B 😀", 8144, 4996.45);
    $add(1, 'a4', 'Bez ceny trhu', 10.5, null, 'own', 'disapproved');
    $add(1, 'a5', '', null, 100);
    $add(1, 'a6', 'Našel Google', 5, 1, 'found');
    $add(2, 'b1', 'Cizí napojení', 1, 1);

    echo "Malý export\n";
    [$file, $size, $count] = allstat_gmc_export_products($pdo, 1);
    $zip = (string) stream_get_contents($file);
    check(strlen($zip) === $size && $count === 5, 'velikost a počet řádků sedí, bez produktů od Googlu a cizího napojení');
    $files = unzip($zip);
    foreach ($files as $name => $content) { check((new DOMDocument())->loadXML($content), "$name je platné XML"); }
    $rows = sheet($files['xl/worksheets/sheet2.xml']);
    check(array_column($rows, 'B') === ['ID produktu', 'a3', 'a2', 'a1', 'a5', 'a4'], 'řazení: od nejdražších proti trhu, pak neporovnatelné podle názvu');
    check($rows[1]['A'] === 'Žluťoučký & <b>kůň</b> "5 l" 😀', 'diakritika, značky, uvozovky i emoji zůstanou, řídicí znak zmizí');
    check($rows[2]['A'] === '=HYPERLINK("http://x")' && !str_contains($files['xl/worksheets/sheet2.xml'], '<f>'), 'text začínající = není vzorec');
    check([$rows[1]['G'], $rows[1]['H'], $rows[1]['I'], $rows[1]['J']] === ['8144.0', '4996.45', '3147.55', '0.63'] || [(float) $rows[1]['G'], (float) $rows[1]['H'], (float) $rows[1]['I'], (float) $rows[1]['J']] === [8144.0, 4996.45, 3147.55, 0.63], 'ceny a rozdíl jsou čísla');
    check($rows[3]['A'] === 'Levnější _x005F_x0041_', 'zápis _x0041_ Excel nepřečte jako znak A');
    check(!isset($rows[5]['H'], $rows[5]['I'], $rows[5]['J']) && !isset($rows[4]['G']) && !isset($rows[4]['I']) && $rows[4]['A'] === 'a5', 'bez ceny je buňka prázdná, bez názvu se ukáže ID');
    check($rows[1]['L'] === '46387', 'datum 31. 12. 2026 je číslo dne Excelu');
    check(str_contains($files['xl/worksheets/sheet2.xml'], '<autoFilter ref="A1:M6"/>'), 'filtr pokrývá všechny řádky');
    check(str_contains($files['xl/workbook.xml'], '<sheet name="CZ"') && substr_count($files['xl/workbook.xml'], '<sheet ') === 2, 'jeden feed bez dalších zemí: souhrn a list CZ');
    check(str_contains($files['xl/worksheets/sheet2.xml'], '<conditionalFormatting sqref="G2:G6 I2:J6"><cfRule type="expression" dxfId="0" priority="1"><formula>AND($G2&gt;0,$H2&gt;0,$G2&lt;$H2*0.99)</formula>'), 'ceny pod trhem zeleně, nad trhem červeně, přes všechny řádky');
    $notes = array_column(array_slice(sheet($files['xl/worksheets/sheet1.xml']), 2), 'A');
    check($notes[0] === 'Jak to číst' && count($notes) === 11 && in_array('Proč u produktu chybí cena trhu', $notes, true) && str_contains($files['xl/worksheets/sheet1.xml'], '<autoFilter ref="A1:K2"/>') && str_contains($files['xl/worksheets/sheet1.xml'], '<row r="4" ht="24" customHeight="1"><c r="A4" s="7"') && str_contains($files['xl/worksheets/sheet1.xml'], '<c r="K14" s="9"/></row></sheetData>'), 'vysvětlivky jsou pod souhrnem, mimo filtr');
    check(allstat_gmc_export_products($pdo, 999)[2] === 0, 'prázdné napojení vrátí jen záhlaví');

    echo "Stažení a listy podle zemí\n";
    $money = static fn (float $v, string $c): array => ['amountMicros' => (string) (int) round($v * 1000000), 'currencyCode' => $c];
    $api = static function (array $products, array $prices, bool $pricesFail = false): void {
        $GLOBALS['allstat_http_mock'] = static function (string $method, string $url, array $headers, ?string $body) use ($products, $prices, $pricesFail): array {
            $ok = static fn (array $json): array => ['status' => 200, 'json' => $json, 'body' => '', 'headers' => []];
            if (str_contains($url, '/dataSources')) { return $ok(['dataSources' => [['name' => 'ds/1', 'input' => 'API'], ['name' => 'ds/2', 'input' => 'AUTOFEED']]]); }
            if (str_contains($url, '/products/v1/')) {
                return $ok(['products' => array_values(array_map(static fn (array $p): array => ['offerId' => $p['offerId'], 'contentLanguage' => $p['languageCode'], 'feedLabel' => $p['feedLabel'], 'dataSource' => $p['ds']] + (isset($p['texts']) ? ['productStatus' => ['itemLevelIssues' => $p['texts']]] : []), array_filter($products, static fn (array $p): bool => $p['ds'] !== '')))]);
            }
            if (str_contains((string) $body, 'price_competitiveness_product_view')) {
                return $pricesFail ? ['status' => 403, 'json' => ['error' => ['message' => 'zakázáno']], 'body' => '', 'headers' => []] : $ok(['results' => array_map(static fn (array $r): array => ['priceCompetitivenessProductView' => $r], $prices)]);
            }

            return $ok(['results' => array_map(static fn (array $p): array => ['productView' => $p], $products)]);
        };
    };
    $product = static fn (string $lang, string $label, string $id, string $title, ?array $price, string $ds = 'ds/1'): array => ['id' => "$lang~$label~$id", 'offerId' => $id, 'feedLabel' => $label, 'languageCode' => $lang, 'title' => $title, 'price' => $price, 'availability' => 'IN_STOCK', 'aggregatedReportingContextStatus' => 'ELIGIBLE', 'ds' => $ds];
    $market = static fn (string $id, string $country, float $own, float $benchmark, string $c): array => ['id' => $id, 'reportCountryCode' => $country, 'price' => $money($own, $c), 'benchmarkPrice' => $money($benchmark, $c)];
    $products = [
        $product('cs', 'CZ', 'p1', 'Hnojivo', $money(100, 'CZK')), $product('cs', 'CZ', 'p2', 'Nůžky', $money(200, 'CZK')), $product('cs', 'CZ', 'p3', 'Bez ceny', null),
        $product('de', 'DE', 'p1', 'Dünger', $money(5, 'EUR')), $product('de', 'CH', 'p1', 'Dünger CH', $money(6, 'CHF')), $product('fr', 'CH', 'p1', 'Engrais', $money(7, 'CHF')), $product('fr', 'CH', 'p2', 'Sécateur', $money(8, 'EUR')),
        $product('cs', 'CZ', 'f1', 'Našel Google', $money(9, 'CZK'), 'ds/2'), $product('en', 'US', 'u1', 'Found, not listed yet', $money(1, 'EUR'), ''),
    ];
    $prices = [
        $market('cs~CZ~p1', 'CZ', 100, 80, 'CZK'), $market('cs~CZ~p1', 'DE', 100, 120, 'CZK'), $market('cs~CZ~p1', 'SK', 100, 90, 'CZK'), $market('cs~CZ~p2', 'SK', 200, 300, 'CZK'), $market('cs~CZ~p2', 'SK', 200, 999, 'CZK'),
        $market('de~DE~p1', 'DE', 5, 4, 'EUR'), $market('de~DE~p1', 'AT', 5, 5, 'EUR'), $market('cs~CZ~f1', 'SK', 9, 1, 'CZK'), $market('en~US~u1', 'US', 1, 2, 'EUR'), $market('cs~CZ~pryc', 'SK', 9, 1, 'CZK'),
        ['id' => 'cs~CZ~p2', 'reportCountryCode' => 'PL', 'price' => $money(200, 'CZK'), 'benchmarkPrice' => $money(40, 'PLN')],
    ];
    $connection = ['id' => 4, 'domain_id' => 901, 'source_id' => (int) $pdo->query("SELECT id FROM data_sources WHERE provider_key = 'google_merchant'")->fetchColumn()];
    $sync = static fn (): array => allstat_gmc_sync_feed($pdo, $connection, 'token', '1', '2026-12-17');
    $stored = static fn (): array => $pdo->query("SELECT CONCAT(country, ' ', product_key, ' ', price, ' ', benchmark_price, ' ', currency) FROM gmc_product_prices WHERE connection_id = 4 ORDER BY country, product_key")->fetchAll(PDO::FETCH_COLUMN);
    $api($products, $prices);
    check($sync()['products'] === 7, 'vlastních je 7 produktů: nalezený Googlem ani ten, který ještě není v seznamu, se nepočítá');
    check($stored() === ['AT de~DE~p1 5.00 5.00 EUR', 'DE cs~CZ~p1 100.00 120.00 CZK', 'SK cs~CZ~p1 100.00 90.00 CZK', 'SK cs~CZ~p2 200.00 300.00 CZK'], 'ceny dalších zemí: jen vlastní produkty, bez domácí země, jiné měny a opakovaného řádku');
    check((float) $pdo->query("SELECT benchmark_price FROM gmc_products WHERE connection_id = 4 AND product_key = 'cs~CZ~p1'")->fetchColumn() === 80.0, 'u produktu zůstává cena trhu z domácí země');

    [$file, $size, $count] = allstat_gmc_export_products($pdo, 4);
    $zip = (string) stream_get_contents($file);
    if ($keep = getenv('ALLSTAT_TEST_KEEP')) { file_put_contents($keep, $zip); }
    $files = unzip($zip);
    foreach ($files as $name => $content) { check((new DOMDocument())->loadXML($content), "$name je platné XML"); }
    preg_match_all('/<sheet name="([^"]+)"/', $files['xl/workbook.xml'], $m);
    $names = array_map('html_entity_decode', $m[1]);
    $slovakia = allstat_gmc_country_label('SK');
    check($count === 7 && array_slice($names, 0, 6) === ['Souhrn', 'CZ', 'DE', 'CH de', 'CH fr EUR', 'CH fr CHF'], 'listy: souhrn, pak feedy podle štítku, jazyka a měny (české řazení, CH je za H)');
    check($names[6] === $slovakia && array_slice($names, 7) === [allstat_gmc_country_label('AT'), allstat_gmc_country_label('DE')], 'další země jsou za feedy, nejdřív ta s nejvíc produkty');
    $sheets = [];
    foreach ($names as $i => $name) { $sheets[$name] = sheet($files['xl/worksheets/sheet' . ($i + 1) . '.xml']); }
    check(count($sheets['Souhrn']) === 9 + 12 && array_slice(array_column($sheets['Souhrn'], 'A'), 0, 9) === ['List', ...array_slice($names, 1)], 'souhrn jmenuje všechny listy ve stejném pořadí');
    check([$sheets['Souhrn'][1]['F'], $sheets['Souhrn'][1]['H'], $sheets['Souhrn'][1]['I'], $sheets['Souhrn'][1]['J']] === ['3', '1', '1', '0'], 'souhrn feedu CZ: 3 produkty včetně toho bez ceny, 1 porovnatelný a dražší');
    check([$sheets['Souhrn'][6]['F'], $sheets['Souhrn'][6]['H'], $sheets['Souhrn'][6]['I'], $sheets['Souhrn'][6]['J']] === ['2', '2', '1', '1'], 'souhrn Slovenska: 2 produkty, 1 dražší, 1 levnější');
    check(array_column($sheets['CZ'], 'B') === ['ID produktu', 'p1', 'p3', 'p2'] && !isset($sheets['CZ'][2]['K']), 'produkt bez ceny je na listu svého feedu');
    check($sheets['DE'][1]['A'] === 'Dünger' && $sheets['DE'][1]['K'] === 'EUR' && (float) $sheets['DE'][1]['H'] === 4.0, 'německý feed má německý název a eura');
    check(array_column($sheets[$slovakia], 'B') === ['ID produktu', 'p1', 'p2'] && array_map('floatval', array_slice(array_column($sheets[$slovakia], 'H'), 1)) === [90.0, 300.0], 'Slovensko má vlastní cenu trhu a řazení od nejdražších');
    check(allstat_xlsx_sheet_names(['A/B', 'a:b', 'History', "'", str_repeat('x', 40), str_repeat('x', 40)]) === ['A B', 'a b (2)', 'History (2)', 'List', str_repeat('x', 31), str_repeat('x', 27) . ' (2)'], 'názvy listů jsou platné a každý jiný');

    echo "Vysvětlení problémů\n";
    $mismatch = 'missing_shipping_mismatch_of_shipping_method_and_offer_currency';
    $foundIssue = static fn (string $code, array $countries): array => ['type' => ['code' => $code, 'canonicalAttribute' => 'n:shipping'], 'severity' => ['aggregatedSeverity' => 'DISAPPROVED', 'severityPerReportingContext' => [['disapprovedCountries' => $countries]]], 'resolution' => 'MERCHANT_ACTION'];
    $withIssues = $products;
    $withIssues[7]['itemIssues'] = [$foundIssue($mismatch, ['DE', 'AT']), $foundIssue('neco_noveho', [])];
    $withIssues[7]['texts'] = [['code' => 'neco_noveho', 'attribute' => 'color', 'description' => 'Missing color', 'detail' => '', 'documentation' => ''], ['code' => 'neco_noveho', 'attribute' => 'shipping', 'description' => 'Something new', 'detail' => 'Fix the <b>value</b>', 'documentation' => 'https://support.google.com/merchants/answer/123'], ['code' => 'cizi_odkaz', 'description' => 'X', 'detail' => '', 'documentation' => 'https://example.com/x']];
    $api($withIssues, $prices);
    $sync();
    $texts = allstat_gmc_issue_texts($pdo, 4);
    $guide = allstat_gmc_issue_guide('neco_noveho|shipping', $texts);
    check([$guide['title'], $guide['why'], $guide['url']] === ['Something new', 'Fix the <b>value</b>', 'https://support.google.com/merchants/answer/123'] && str_contains($guide['fix'], 'nápovědě Googlu'), 'ostatní kódy mají popis a odkaz přímo od Googlu');
    check($texts['cizi_odkaz|']['url'] === '' && allstat_gmc_issue_guide('neco_noveho|color', $texts)['title'] === 'Missing color' && allstat_gmc_issue_guide('neco_noveho|size', $texts)['title'] === 'Neco noveho (size)' && allstat_gmc_issue_guide('cizi_odkaz|size', $texts)['title'] === 'X' && allstat_gmc_issue_texts($pdo, 999) === [], 'popis patří ke správnému poli, cizí odkaz se zahodí a jiné napojení popisy nevidí');
    allstat_gmc_store_issue_texts($pdo, 998, array_fill_keys(array_map(static fn (int $n): string => "kod_$n|", range(1, 500)), ['title' => str_repeat('ž', 150), 'detail' => str_repeat('ž', 400), 'url' => '']));
    check(($n = count(allstat_gmc_issue_texts($pdo, 998))) > 20 && $n < 500, 'příliš mnoho popisů se zkrátí, aby se do databáze vešly');
    $day = (string) $pdo->query('SELECT MAX(checked_on) FROM gmc_products WHERE connection_id = 4')->fetchColumn();
    $all = allstat_get_gmc_issue_details($pdo, 4, $day);
    $details = $all['found'];
    check(array_keys($details) === ["$mismatch|shipping", 'neco_noveho|shipping'] && $details["$mismatch|shipping"]['countries'] === ['DE' => 1, 'AT' => 1] && $details["$mismatch|shipping"]['currencies'] === ['CZK' => 1] && $details["$mismatch|shipping"]['products'][0]['offer_id'] === 'f1', 'u problému je měna, země i konkrétní produkt');
    check($all['own'] === [], 'vlastní produkty bez problému nic nehlásí');
    $click = $pdo->prepare("INSERT INTO gmc_product_daily (domain_id, connection_id, metric_date, offer_id, title, marketing_method, currency, clicks) VALUES (901, ?, ?, ?, 'T', 'ORGANIC', 'CZK', 1)");
    foreach ([[4, 'f1'], [4, 'uz_neni'], [996, 'x1']] as [$cid, $offer]) { $click->execute([$cid, $day, $offer]); }
    $origin = [];
    foreach ([4, 996] as $cid) { foreach (allstat_get_gmc_top_products($pdo, $cid, $day, $day) as $p) { $origin[$p['offer_id']] = [$p['status'], $p['found'], $p['missing']]; } }
    check($origin['f1'] === ['', true, false] && $origin['uz_neni'] === ['', false, true] && $origin['x1'] === ['', false, false], 'nejlepší produkty: nalezený, chybějící, a bez staženého feedu nic netvrdí');
    $pdo->exec('DELETE FROM gmc_product_daily WHERE connection_id IN (4, 996)');
    check(allstat_get_gmc_issue_details($pdo, 4, '2020-01-01') === ['own' => [], 'found' => []], 'ke staršímu snímku se dnešní produkty neukážou');
    $pdo->exec("DELETE FROM allstat_settings WHERE setting_key = 'gmc.issue_details.4'");
    check(allstat_get_gmc_issue_details($pdo, 4, $day) == $all, 'před první synchronizací se souhrn spočítá z produktů stejně');
    $big = [];
    for ($i = 0; $i < 400; $i++) { for ($k = 0; $k < 10; $k++) { allstat_gmc_add_issue_detail($big, ['title' => str_repeat('ž', 255), 'offer_id' => "p$k", 'language' => 'cs', 'currency' => 'CZK'], [['code' => "kod_$i", 'attribute' => '', 'countries' => ['CZ']]]); } }
    allstat_gmc_store_issue_details($pdo, 997, $day, ['own' => $big, 'found' => $details]);
    $saved = allstat_get_gmc_issue_details($pdo, 997, $day);
    check(count($saved['own']) > 50 && count($saved['found']) === 2, 'velký souhrn se zkrátí, aby se do databáze vešel');
    check(allstat_gmc_issue_guide("$mismatch|shipping")['title'] === 'Doprava je v jiné měně než cena produktu' && str_contains(allstat_gmc_issue_guide('neco_noveho|shipping')['why'], 'vysvětlení neposlal'), 'známý kód má vysvětlení, bez popisu od Googlu to přizná');
    [$file, , $count] = allstat_gmc_export_found($pdo, 4);
    $files = unzip((string) stream_get_contents($file));
    $rows = sheet($files['xl/worksheets/sheet1.xml']);
    check($count === 2 && count($rows) === 3 && (bool) array_filter($rows, static fn (array $r): bool => ($r['B'] ?? '') === 'f1' && str_contains($r['H'] ?? '', 'jiné měně') && ($r['J'] ?? '') === 'DE AT' && str_contains($r['K'] ?? '', 'support.google.com')), 'seznam nalezených produktů: jen nalezené, s problémem, opravou a zeměmi');
    check(allstat_gmc_export_found($pdo, 999)[2] === 0, 'bez nalezených produktů vrátí jen záhlaví');

    $api($products, $prices, true);
    $note = $sync()['note'];
    check($stored() === [] && str_contains($note, 'ceny trhu se nestáhly') && allstat_gmc_export_products($pdo, 4)[2] === 7, 'bez cen trhu od Googlu staré ceny nezůstanou, hlášení to řekne a export funguje');
    $api([...$products, $product('pl', 'PL', 'n1', 'Neznámý zdroj', $money(1, 'PLN'), 'ds/9')], $prices);
    check($sync()['products'] === 8, 'produkt z nevypsaného zdroje zůstává mezi vlastními');
    $pdo->exec('RENAME TABLE gmc_product_prices TO gmc_product_prices_x');
    check($sync()['products'] === 8, 'synchronizace projde i před migrací nové tabulky');
    $pdo->exec('RENAME TABLE gmc_product_prices_x TO gmc_product_prices');
    $api([], []);
    try { $sync(); $failed = false; } catch (RuntimeException) { $failed = true; }
    check($failed && (int) $pdo->query('SELECT COUNT(*) FROM gmc_products WHERE connection_id = 4')->fetchColumn() === 10, 'prázdná odpověď nechá poslední známý stav');
    unset($GLOBALS['allstat_http_mock']);

    $n = max(1, (int) ($argv[1] ?? 25000));
    echo "Export $n produktů\n";
    $pdo->beginTransaction();
    for ($i = 1; $i <= $n; $i++) { $add(3, 'gla_' . $i, 'Hnojivo Greenmaster ProLite Autumn 06-05-10 č. ' . $i . ' ' . md5((string) $i), 100 + $i % 9000, $i % 3 ? 100 + $i * 7 % 9000 : null); }
    $pdo->exec("INSERT INTO gmc_product_prices (connection_id, country, product_key, domain_id, price, benchmark_price, currency) SELECT 3, c.c, product_key, 901, price, benchmark_price + 5, 'CZK' FROM gmc_products JOIN (SELECT 'DE' AS c UNION SELECT 'SK' UNION SELECT 'AT' UNION SELECT 'PL' UNION SELECT 'HU' UNION SELECT 'BE' UNION SELECT 'NL' UNION SELECT 'DK' UNION SELECT 'FR' UNION SELECT 'IT') c WHERE connection_id = 3 AND benchmark_price > 0");
    $pdo->commit();
    $before = memory_get_usage();
    if (function_exists('memory_reset_peak_usage')) { memory_reset_peak_usage(); } // až od PHP 8.2
    $started = microtime(true);
    [$file, $size, $count] = allstat_gmc_export_products($pdo, 3);
    $seconds = microtime(true) - $started;
    $peak = (memory_get_peak_usage() - $before) / 1048576;
    check($count === $n, sprintf('%d produktů a dalších 10 zemí, %.2f s, %.2f MB soubor, paměť +%.1f MB', $count, $seconds, $size / 1048576, $peak));
    check($peak < 64 + $n / 1000, 'paměť zůstává nízko');
    $started = microtime(true);
    allstat_get_gmc_price_comparison($pdo, 3, 10);
    check(microtime(true) - $started < 2, sprintf('karta Cena proti trhu na stránce: %.0f ms', (microtime(true) - $started) * 1000));
    echo "Hotovo: všechny kontroly prošly.\n";
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `$dbName`");
}
