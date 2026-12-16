<?php

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Run: php tests/share-providers.php (bez databáze)
 * Hlídá pravidlo: každý zdroj v katalogu má v „Analyzovat s AI“ vlastní pokyny a vlastní sekce se vším, co AllStat
 * o napojení ukládá a ukazuje. Nový zdroj bez nich tímto testem neprojde. Obsah sekcí hlídá test daného zdroje.
 */
foreach (['helpers', 'i18n', 'database', 'oauth', 'providers', 'sync-engines', 'migrations', 'repository', 'share'] as $file) {
    $path = __DIR__ . '/../lib/' . $file . '.php';
    if (is_file($path)) { require_once $path; }
}

function check(bool $condition, string $message): void
{
    if (!$condition) { throw new RuntimeException($message); }
    echo "  ok  $message\n";
}

$build = new ReflectionFunction('allstat_share_build');
$code = implode('', array_slice(file((string) $build->getFileName()), $build->getStartLine() - 1, $build->getEndLine() - $build->getStartLine() + 1));
$generic = allstat_share_instructions('neznamy_zdroj', 1);
$missing = [];
$keys = array_column(allstat_default_providers(), 'provider_key');
check(count($keys) > 10, 'katalog zdrojů: ' . count($keys));
foreach ($keys as $key) {
    if (!str_contains($code, "'" . $key . "'")) { $missing[] = $key . ' (vlastní sekce v allstat_share_build)'; }
    if (allstat_share_instructions($key, 1) === $generic) { $missing[] = $key . ' (pokyny v allstat_share_instructions)'; }
    // Seznam Webmaster má jen stav indexace k datu, zpoždění denních dat se ho netýká.
    if ($key !== 'seznam_wmt' && allstat_share_source_info($key) === null) { $missing[] = $key . ' (zpoždění dat v allstat_share_source_info)'; }
}
check($missing === [], 'Analyzovat s AI zná každý zdroj' . ($missing ? ', chybí: ' . implode('; ', $missing) : ''));

echo "\nHotovo: všechny kontroly prošly.\n";
