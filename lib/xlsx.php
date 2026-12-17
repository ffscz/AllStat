<?php

/**
 * Jednoduchý XLSX soubor s jedním nebo víc listy: tučné záhlaví, ukotvený první řádek, zapnutý filtr a formáty čísel.
 *
 * Nepotřebuje rozšíření zip. List se komprimuje a zapisuje po řádcích (nad 8 MB na disk), takže spotřeba paměti
 * neroste s počtem řádků. Texty jsou vždy textové buňky, nikdy vzorce: název „=1+1“ Excel nespočítá.
 */

/** Nejvíc řádků, které Excel na jednom listu otevře (včetně záhlaví). */
const ALLSTAT_XLSX_MAX_ROWS = 1048576;
/** Typ sloupce => číslo stylu v xl/styles.xml. 1 je záhlaví. */
const ALLSTAT_XLSX_STYLES = ['text' => 0, 'money' => 2, 'diff' => 3, 'percent' => 4, 'date' => 5, 'count' => 6];
/** Druh řádku v textu pod tabulkou => [číslo stylu, výška řádku v bodech]. */
const ALLSTAT_XLSX_NOTES = ['title' => [7, 24], 'head' => [8, 22], 'text' => [9, 18]];

function allstat_xlsx_text(string $text): string
{
    // Text tvaru _x0041_ by Excel přečetl jako znak A, proto se jeho podtržítko zapíše kódem.
    $text = preg_replace('/_(?=x[0-9A-Fa-f]{4}_)/', '_x005F_', $text) ?? '';
    // ENT_SUBSTITUTE opraví neplatné UTF-8; zbylé řídicí znaky XML nedovoluje vůbec a Excel by soubor odmítl.
    return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x{FFFE}\x{FFFF}]/u', '', htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) ?? '';
}

/** Jedna buňka; null a prázdný text = prázdná buňka. Procenta se předávají jako podíl (0,25 = 25 %), datum jako Y-m-d. */
function allstat_xlsx_cell(string $ref, mixed $value, string $type): string
{
    if ($value === null || $value === '') {
        return '';
    }
    if ($type === 'text') {
        return '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . allstat_xlsx_text((string) $value) . '</t></is></c>';
    }
    if ($type === 'date') {
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value, new DateTimeZone('UTC'));
        if ($day === false) { return ''; }
        $value = intdiv($day->getTimestamp(), 86400) + 25569; // 25569 = 1. 1. 1970 v číslování Excelu
    }

    // json_encode píše vždy desetinnou tečku a nejkratší přesný zápis.
    return '<c r="' . $ref . '" s="' . ALLSTAT_XLSX_STYLES[$type] . '"><v>' . json_encode(is_int($value) ? $value : (float) $value) . '</v></c>';
}

/**
 * Názvy listů, které Excel přijme: bez [ ] : * ? / \ a apostrofu, nejvýš 31 znaků, bez ohledu na velikost písmen každý jiný.
 *
 * @param list<string> $names
 * @return list<string>
 */
function allstat_xlsx_sheet_names(array $names): array
{
    $used = ['history' => true]; // tenhle název si Excel vyhrazuje
    $out = [];
    foreach ($names as $name) {
        $base = mb_substr(trim(preg_replace('#[\[\]:*?/\\\\\'\x00-\x1F]#u', ' ', $name) ?? ''), 0, 31);
        $base = trim($base) !== '' ? trim($base) : 'List';
        for ($unique = $base, $i = 2; isset($used[mb_strtolower($unique)]); $i++) {
            $unique = mb_substr($base, 0, 31 - strlen(" ($i)")) . " ($i)";
        }
        $used[mb_strtolower($unique)] = true;
        $out[] = $unique;
    }

    return $out;
}

/**
 * Sestaví soubor do dočasného úložiště. Řádky listu se čtou, až když na list přijde řada.
 *
 * @param non-empty-list<array{name: string, columns: list<array{label: string, width: int, type: string}>, rows: iterable<list<mixed>>, colors?: array{columns: list<string>, good: string, bad: string}, notes?: list<array{0: string, 1: string}>}> $sheets
 *        nejvýš 26 sloupců (A až Z), hodnoty řádku ve stejném pořadí jako sloupce. colors = podbarvení sloupců (třeba „I:J“) zeleně,
 *        když platí vzorec good, a červeně, když platí bad; vzorce jsou psané pro řádek 2. notes = podbarvený text pod tabulkou
 *        jako [druh, text], druhy viz ALLSTAT_XLSX_NOTES.
 * @return array{0: resource, 1: int, 2: list<int>} úložiště převinuté na začátek, velikost v bajtech, počty řádků listů bez záhlaví
 */
function allstat_xlsx_build(array $sheets): array
{
    $file = fopen('php://temp/maxmemory:8388608', 'w+b');
    $columnCounts = array_map(static fn (array $sheet): int => count($sheet['columns']), $sheets);
    if ($file === false || $sheets === [] || min($columnCounts) < 1 || max($columnCounts) > 26) {
        throw new RuntimeException('XLSX: nejde otevřít dočasné úložiště, nebo nesedí počet listů či sloupců.');
    }
    $deflate = function_exists('deflate_init'); // bez zlib se soubor uloží nekomprimovaný
    $method = $deflate ? 8 : 0;
    $now = getdate();
    $dos = pack('vv', ($now['hours'] << 11) | ($now['minutes'] << 5) | intdiv($now['seconds'], 2), (($now['year'] - 1980) << 9) | ($now['mon'] << 5) | $now['mday']);
    $offset = 0;
    $directory = '';
    $entries = 0;
    $write = static function (string $bytes) use ($file, &$offset): void {
        if ($bytes !== '' && fwrite($file, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('XLSX: nejde zapsat do dočasného úložiště.');
        }
        $offset += strlen($bytes);
    };
    /** Soubor v archivu: $produce dostane funkci na zápis částí. Velikosti a součet se do hlavičky doplní až nakonec. */
    $entry = static function (string $name, callable $produce) use ($file, $write, $deflate, $method, $dos, &$offset, &$directory, &$entries): void {
        $start = $offset;
        $write("PK\x03\x04" . pack('vvv', 20, 0x0800, $method) . $dos . pack('VVVvv', 0, 0, 0, strlen($name), 0) . $name);
        $dataStart = $offset;
        $size = 0;
        $hash = hash_init('crc32b');
        $context = $deflate ? deflate_init(ZLIB_ENCODING_RAW, ['level' => 6]) : null;
        $produce(static function (string $part) use ($write, $context, $hash, &$size): void {
            $size += strlen($part);
            hash_update($hash, $part);
            $write($context !== null ? (string) deflate_add($context, $part, ZLIB_NO_FLUSH) : $part);
        });
        if ($context !== null) { $write((string) deflate_add($context, '', ZLIB_FINISH)); }
        $sums = pack('VVV', hexdec(hash_final($hash)), $offset - $dataStart, $size);
        fseek($file, $start + 14);
        fwrite($file, $sums);
        fseek($file, 0, SEEK_END);
        $directory .= "PK\x01\x02" . pack('vvvv', 20, 20, 0x0800, $method) . $dos . $sums . pack('vvvvvVV', strlen($name), 0, 0, 0, 0, 0, $start) . $name;
        $entries++;
    };
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $package = 'http://schemas.openxmlformats.org/package/2006';
    $type = 'application/vnd.openxmlformats-officedocument.spreadsheetml.';
    $overrides = $list = $relations = '';
    foreach (allstat_xlsx_sheet_names(array_column($sheets, 'name')) as $i => $name) {
        $n = $i + 1;
        $overrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="' . $type . 'worksheet+xml"/>';
        $list .= '<sheet name="' . allstat_xlsx_text($name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $relations .= '<Relationship Id="rId' . $n . '" Type="' . $office . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
    }

    $static = [
        '[Content_Types].xml' => '<Types xmlns="' . $package . '/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="' . $type . 'sheet.main+xml"/>' . $overrides . '<Override PartName="/xl/styles.xml" ContentType="' . $type . 'styles+xml"/></Types>',
        '_rels/.rels' => '<Relationships xmlns="' . $package . '/relationships"><Relationship Id="rId1" Type="' . $office . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<workbook xmlns="' . $main . '" xmlns:r="' . $office . '"><sheets>' . $list . '</sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="' . $package . '/relationships">' . $relations . '<Relationship Id="rId' . (count($sheets) + 1) . '" Type="' . $office . '/styles" Target="styles.xml"/></Relationships>',
        'xl/styles.xml' => '<styleSheet xmlns="' . $main . '"><numFmts count="2"><numFmt numFmtId="164" formatCode="+#,##0.00;-#,##0.00;0.00"/><numFmt numFmtId="165" formatCode="+0.0%;-0.0%;0.0%"/></numFmts>'
            . '<fonts count="5"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><b/><sz val="12"/><name val="Calibri"/></font><font><sz val="12"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFF4D6"/><bgColor indexed="64"/></patternFill></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="10"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . implode('', array_map(static fn (int $format): string => '<xf numFmtId="' . $format . '" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>', [4, 164, 165, 14, 3]))
            . implode('', array_map(static fn (int $font): string => '<xf numFmtId="0" fontId="' . $font . '" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment vertical="center"/></xf>', [2, 3, 4]))
            . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '<dxfs count="2">' . implode('', array_map(static fn (array $c): string => '<dxf><font><color rgb="FF' . $c[0] . '"/></font><fill><patternFill patternType="solid"><fgColor rgb="FF' . $c[1] . '"/><bgColor rgb="FF' . $c[1] . '"/></patternFill></fill></dxf>', [['006100', 'C6EFCE'], ['9C0006', 'FFC7CE']])) . '</dxfs></styleSheet>',
    ];
    foreach ($static as $name => $content) {
        $entry($name, static fn (callable $put) => $put($xml . $content));
    }

    $counts = [];
    foreach ($sheets as $index => $sheet) {
        ['columns' => $columns, 'rows' => $rows] = $sheet;
        $colors = $sheet['colors'] ?? null;
        $notes = $sheet['notes'] ?? [];
        $count = 0;
        $entry('xl/worksheets/sheet' . ($index + 1) . '.xml', static function (callable $put) use ($xml, $main, $columns, $rows, $index, $colors, $notes, &$count): void {
            $letters = range('A', 'Z');
            $widths = '';
            $head = '';
            foreach ($columns as $i => $column) {
                $widths .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . $column['width'] . '" customWidth="1"/>';
                $head .= '<c r="' . $letters[$i] . '1" s="1" t="inlineStr"><is><t>' . allstat_xlsx_text($column['label']) . '</t></is></c>';
            }
            $put($xml . '<worksheet xmlns="' . $main . '"><sheetViews><sheetView' . ($index === 0 ? ' tabSelected="1"' : '') . ' workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>' . $widths . '</cols><sheetData><row r="1">' . $head . '</row>');
            $buffer = '';
            foreach ($rows as $row) {
                $line = ++$count + 1;
                if ($line > ALLSTAT_XLSX_MAX_ROWS) {
                    throw new RuntimeException('XLSX: řádků je víc, než Excel na jednom listu otevře.');
                }
                $buffer .= '<row r="' . $line . '">';
                foreach ($columns as $i => $column) {
                    $buffer .= allstat_xlsx_cell($letters[$i] . $line, $row[$i] ?? null, $column['type']);
                }
                $buffer .= '</row>';
                if (strlen($buffer) > 65536) { $put($buffer); $buffer = ''; }
            }
            foreach ($notes as $i => [$kind, $note]) {
                $line = $count + 3 + $i; // mezi tabulkou a textem je prázdný řádek, filtr text neskryje ani nepřeřadí
                [$style, $height] = ALLSTAT_XLSX_NOTES[$kind];
                $buffer .= '<row r="' . $line . '" ht="' . $height . '" customHeight="1"><c r="A' . $line . '" s="' . $style . '" t="inlineStr"><is><t>' . allstat_xlsx_text($note) . '</t></is></c>';
                foreach (array_slice($letters, 1, count($columns) - 1) as $letter) { // prázdné buňky jen nesou podbarvení, text přes ně přeteče
                    $buffer .= '<c r="' . $letter . $line . '" s="' . $style . '"/>';
                }
                $buffer .= '</row>';
            }
            $format = '';
            if ($colors !== null && $count > 0) {
                $range = implode(' ', array_map(static fn (string $c): string => str_replace(':', '2:', strpos($c, ':') ? $c : "$c:$c") . ($count + 1), $colors['columns']));
                $format = '<conditionalFormatting sqref="' . $range . '">';
                foreach ([$colors['good'], $colors['bad']] as $i => $formula) {
                    $format .= '<cfRule type="expression" dxfId="' . $i . '" priority="' . ($i + 1) . '"><formula>' . allstat_xlsx_text($formula) . '</formula></cfRule>';
                }
                $format .= '</conditionalFormatting>';
            }
            $put($buffer . '</sheetData><autoFilter ref="A1:' . $letters[count($columns) - 1] . ($count + 1) . '"/>' . $format . '</worksheet>');
        });
        $counts[] = $count;
    }

    $directoryStart = $offset;
    $write($directory);
    $write("PK\x05\x06" . pack('vvvvVVv', 0, 0, $entries, $entries, strlen($directory), $directoryStart, 0));
    rewind($file);

    return [$file, $offset, $counts];
}

/** Pošle sestavený soubor ke stažení. Nic dalšího se po něm už vypsat nesmí. @param resource $file */
function allstat_xlsx_send($file, int $size, string $filename): void
{
    while (ob_get_level() > 0) { ob_end_clean(); }
    @ini_set('zlib.output_compression', '0'); // jinak by nesedělo Content-Length
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . (preg_replace('/[^A-Za-z0-9._-]+/', '-', $filename) ?? 'allstat.xlsx') . '"');
    header('Content-Length: ' . $size);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    fpassthru($file);
    fclose($file);
}
