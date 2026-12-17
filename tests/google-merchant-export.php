<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/google-merchant-export.php [počet produktů pro měření, výchozí 25000]
 * Export všech produktů z Merchant Center do XLSX: obsah, řazení, zvláštní znaky, izolace napojení a spotřeba.
 * Založí si dočasnou databázi ze schema.sql a migrací a na konci ji smaže. Soubor čte vlastním čtením ZIPu,
 * rozšíření zip nepotřebuje. ALLSTAT_TEST_KEEP=<cesta> uloží malý soubor k ruční kontrole v Excelu.
 */
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/database.php';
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
    if ($keep = getenv('ALLSTAT_TEST_KEEP')) { file_put_contents($keep, $zip); }
    $files = unzip($zip);
    foreach ($files as $name => $content) { check((new DOMDocument())->loadXML($content), "$name je platné XML"); }
    $rows = sheet($files['xl/worksheets/sheet1.xml']);
    check(array_column($rows, 'B') === ['ID produktu', 'a3', 'a2', 'a1', 'a5', 'a4'], 'řazení: od nejdražších proti trhu, pak neporovnatelné podle názvu');
    check($rows[1]['A'] === 'Žluťoučký & <b>kůň</b> "5 l" 😀', 'diakritika, značky, uvozovky i emoji zůstanou, řídicí znak zmizí');
    check($rows[2]['A'] === '=HYPERLINK("http://x")' && !str_contains($files['xl/worksheets/sheet1.xml'], '<f>'), 'text začínající = není vzorec');
    check([$rows[1]['G'], $rows[1]['H'], $rows[1]['I'], $rows[1]['J']] === ['8144.0', '4996.45', '3147.55', '0.63'] || [(float) $rows[1]['G'], (float) $rows[1]['H'], (float) $rows[1]['I'], (float) $rows[1]['J']] === [8144.0, 4996.45, 3147.55, 0.63], 'ceny a rozdíl jsou čísla');
    check($rows[3]['A'] === 'Levnější _x005F_x0041_', 'zápis _x0041_ Excel nepřečte jako znak A');
    check(!isset($rows[5]['H'], $rows[5]['I'], $rows[5]['J']) && !isset($rows[4]['G']) && !isset($rows[4]['I']) && $rows[4]['A'] === 'a5', 'bez ceny je buňka prázdná, bez názvu se ukáže ID');
    check($rows[1]['L'] === '46387', 'datum 31. 12. 2026 je číslo dne Excelu');
    check(str_contains($files['xl/worksheets/sheet1.xml'], '<autoFilter ref="A1:M6"/>'), 'filtr pokrývá všechny řádky');
    check(allstat_gmc_export_products($pdo, 999)[2] === 0, 'prázdné napojení vrátí jen záhlaví');

    $n = max(1, (int) ($argv[1] ?? 25000));
    echo "Export $n produktů\n";
    $pdo->beginTransaction();
    for ($i = 1; $i <= $n; $i++) { $add(3, 'gla_' . $i, 'Hnojivo Greenmaster ProLite Autumn 06-05-10 č. ' . $i . ' ' . md5((string) $i), 100 + $i % 9000, $i % 3 ? 100 + $i * 7 % 9000 : null); }
    $pdo->commit();
    $before = memory_get_usage();
    if (function_exists('memory_reset_peak_usage')) { memory_reset_peak_usage(); } // až od PHP 8.2
    $started = microtime(true);
    [$file, $size, $count] = allstat_gmc_export_products($pdo, 3);
    $seconds = microtime(true) - $started;
    $peak = (memory_get_peak_usage() - $before) / 1048576;
    check($count === $n, sprintf('%d řádků, %.2f s, %.2f MB soubor, paměť +%.1f MB', $count, $seconds, $size / 1048576, $peak));
    check($peak < 64 + $n / 1000, 'paměť zůstává nízko');
    $started = microtime(true);
    allstat_get_gmc_price_comparison($pdo, 3, 10);
    check(microtime(true) - $started < 2, sprintf('karta Cena proti trhu na stránce: %.0f ms', (microtime(true) - $started) * 1000));
    echo "Hotovo: všechny kontroly prošly.\n";
} finally {
    $pdo->exec("DROP DATABASE IF EXISTS `$dbName`");
}
