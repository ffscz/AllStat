<?php

/**
 * Události (anotace) webu, 1.6.0: ručně zapsané události, které vysvětlují výkyvy v datech (spuštění kampaně,
 * změna webu, výpadek, svátek). Ukazují se jako značky v grafech, v reportu Analyzovat s AI a v MCP.
 * Obsah píšou uživatelé AllStatu, nejsou to data návštěvníků. Závisí na lib/helpers.php (t(), vzor neviditelných
 * znaků) a lib/database.php; oprávnění navíc na allstat_setting z lib/auth.php (bez něj vrací „zápis nepovolen“).
 * Načítá ji repository.php i admin/_bootstrap.php (správa nepotřebuje repository.php).
 */

const ALLSTAT_ANNOTATION_TITLE_MAX = 160;
const ALLSTAT_ANNOTATION_NOTE_MAX = 1000;
/** Nejdelší událost ve dnech (delší „události“ jsou spíš období, v grafu by zakryly vše). */
const ALLSTAT_ANNOTATION_MAX_DAYS = 366;
/** Pojistka proti zahlcení jednoho webu (graf, report pro AI). */
const ALLSTAT_ANNOTATION_MAX_PER_DOMAIN = 2000;

/** Kategorie událostí: klíč v DB, popisek přes t() v jazyce uživatele (report pro AI volá česky). */
function allstat_annotation_categories(): array
{
    return [
        'campaign' => t('Kampaň'),
        'content' => t('Obsah'),
        'website' => t('Změna webu'),
        'technical' => t('Technický problém'),
        'external' => t('Vnější vliv'),
        'other' => t('Ostatní'),
    ];
}

/** České popisky kategorií pro report Analyzovat s AI a MCP (obojí je jen česky, nezávisle na jazyku uživatele). */
function allstat_annotation_categories_cs(): array
{
    return ['campaign' => 'Kampaň', 'content' => 'Obsah', 'website' => 'Změna webu', 'technical' => 'Technický problém', 'external' => 'Vnější vliv', 'other' => 'Ostatní'];
}

/** Smí běžní uživatelé (role user) zapisovat události? Výchozí ne, zapíná správce v Nastavení. */
function allstat_annotations_users_can_edit(PDO $pdo): bool
{
    try {
        return allstat_setting($pdo, 'annotations.users_can_edit', '0') === '1';
    } catch (Throwable) {
        return false;
    }
}

/** Smí uživatel přidávat události (u webů, které vidí)? */
function allstat_annotation_can_add(PDO $pdo, array $user): bool
{
    return ($user['role'] ?? '') === 'admin' || allstat_annotations_users_can_edit($pdo);
}

/**
 * Smí uživatel upravit nebo smazat konkrétní událost? Správce vše, ostatní jen vlastní a jen se zapnutým nastavením.
 * $usersCanEdit = předem načtené nastavení (seznam ve správě), null = přečíst z DB.
 */
function allstat_annotation_can_edit(PDO $pdo, array $user, array $annotation, ?bool $usersCanEdit = null): bool
{
    if (($user['role'] ?? '') === 'admin') {
        return true;
    }

    return ($usersCanEdit ?? allstat_annotations_users_can_edit($pdo))
        && (int) ($annotation['created_by'] ?? 0) > 0
        && (int) $annotation['created_by'] === (int) ($user['id'] ?? 0);
}

/** Datum Y-m-d, jen platné kalendářní datum (2026-02-30 neprojde). */
function allstat_annotation_parse_date(mixed $value): ?string
{
    if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
        return null;
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

    return $date && $date->format('Y-m-d') === $value ? $value : null;
}

/** Text bez řídicích znaků a neviditelných značek, zkrácený na $max znaků; konce řádků jen u poznámky. */
function allstat_annotation_clean_text(mixed $value, int $max, bool $multiline): string
{
    $text = is_scalar($value) ? (string) $value : '';
    if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
    $text = str_replace(["\r\n", "\r", "\u{2028}", "\u{2029}"], "\n", $text);
    // Neviditelné znaky (obousměrné řízení, nulové šířky, blok tagů pro skryté pokyny) a řídicí znaky kromě
    // konce řádku: text jde do reportu pro AI a do MCP, kde by nesl obsah, který člověk ve správě nevidí.
    $text = (string) preg_replace(allstat_invisible_chars_pattern(), '', $text);
    $text = (string) preg_replace('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u', '', $text);
    $text = $multiline
        ? (string) preg_replace("/\n{3,}/", "\n\n", (string) preg_replace('/[ \t]+/u', ' ', $text))
        : (string) preg_replace('/\s+/u', ' ', $text);

    return trim(mb_substr(trim($text), 0, $max));
}

/**
 * Ověří vstup formuláře. Vrací [chyba|null, čistá data]; datum „do“ prázdné nebo stejné jako „od“ = jednodenní událost.
 *
 * @return array{0: ?string, 1: array{date_from: string, date_to: ?string, title: string, note: string, category: string}}
 */
function allstat_annotation_clean_input(array $input): array
{
    $clean = [
        'date_from' => (string) (allstat_annotation_parse_date($input['date_from'] ?? null) ?? ''),
        'date_to' => null,
        'title' => allstat_annotation_clean_text($input['title'] ?? '', ALLSTAT_ANNOTATION_TITLE_MAX, false),
        'note' => allstat_annotation_clean_text($input['note'] ?? '', ALLSTAT_ANNOTATION_NOTE_MAX, true),
        'category' => is_string($input['category'] ?? null) && isset(allstat_annotation_categories()[$input['category']]) ? $input['category'] : 'other',
    ];
    if ($clean['date_from'] === '') {
        return [t('Zadej datum události.'), $clean];
    }
    $rawTo = is_string($input['date_to'] ?? null) ? trim($input['date_to']) : '';
    if ($rawTo !== '') {
        $to = allstat_annotation_parse_date($rawTo);
        if ($to === null) {
            return [t('Datum konce není platné.'), $clean];
        }
        if ($to < $clean['date_from']) {
            return [t('Konec události nesmí být před začátkem.'), $clean];
        }
        $days = (int) (new DateTimeImmutable($clean['date_from']))->diff(new DateTimeImmutable($to))->days + 1;
        if ($days > ALLSTAT_ANNOTATION_MAX_DAYS) {
            return [t('Událost může trvat nejvýš {days} dní.', ['days' => ALLSTAT_ANNOTATION_MAX_DAYS]), $clean];
        }
        $clean['date_to'] = $to === $clean['date_from'] ? null : $to;
    }
    if ($clean['title'] === '') {
        return [t('Zadej název události.'), $clean];
    }

    return [null, $clean];
}

/** Řádek z DB do jednotného tvaru (datum konce vždy vyplněné, kategorie s popiskem). */
function allstat_annotation_hydrate(array $row): array
{
    $categories = allstat_annotation_categories();
    $category = isset($categories[$row['category'] ?? '']) ? (string) $row['category'] : 'other';
    $from = (string) $row['date_from'];
    $to = ($row['date_to'] ?? null) !== null && (string) $row['date_to'] !== '' ? (string) $row['date_to'] : $from;

    return [
        'id' => (int) $row['id'],
        'domain_id' => (int) $row['domain_id'],
        'date_from' => $from,
        'date_to' => $to,
        'title' => (string) $row['title'],
        'note' => (string) ($row['note'] ?? ''),
        'category' => $category,
        'category_label' => $categories[$category],
        'created_by' => ($row['created_by'] ?? null) !== null ? (int) $row['created_by'] : null,
        'author' => (string) ($row['author'] ?? ''),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'updated_at' => (string) ($row['updated_at'] ?? ''),
    ];
}

/**
 * Události webu, které zasahují do období [$start, $end] (i jen částí), od nejstarší. Při víc než $limit
 * událostech zůstanou ty nejnovější (starší se vynechají). Tabulka nemusí existovat (rozpracovaná aktualizace),
 * pak prázdný seznam.
 */
function allstat_annotations_for_range(PDO $pdo, int $domainId, string $start, string $end, int $limit = 200): array
{
    try {
        $rows = allstat_fetch_all($pdo, '
            SELECT a.*, COALESCE(NULLIF(u.name, \'\'), u.email) AS author
            FROM allstat_annotations a
            LEFT JOIN allstat_users u ON u.id = a.created_by
            WHERE a.domain_id = ? AND a.date_from <= ? AND COALESCE(a.date_to, a.date_from) >= ?
            ORDER BY a.date_from DESC, a.id DESC
            LIMIT ' . max(1, min(ALLSTAT_ANNOTATION_MAX_PER_DOMAIN, $limit)), [$domainId, $end, $start]);
    } catch (Throwable) {
        return [];
    }

    return array_map('allstat_annotation_hydrate', array_reverse($rows));
}

/** Všechny události webu pro správu, nejnovější nahoře; volitelně jen jeden rok. */
function allstat_annotations_for_domain(PDO $pdo, int $domainId, ?int $year = null): array
{
    $where = 'a.domain_id = ?';
    $params = [$domainId];
    if ($year !== null) {
        $where .= ' AND a.date_from <= ? AND COALESCE(a.date_to, a.date_from) >= ?';
        $params[] = $year . '-12-31';
        $params[] = $year . '-01-01';
    }
    try {
        $rows = allstat_fetch_all($pdo, "
            SELECT a.*, COALESCE(NULLIF(u.name, ''), u.email) AS author
            FROM allstat_annotations a
            LEFT JOIN allstat_users u ON u.id = a.created_by
            WHERE $where
            ORDER BY a.date_from DESC, a.id DESC
            LIMIT " . ALLSTAT_ANNOTATION_MAX_PER_DOMAIN, $params);
    } catch (Throwable) {
        return [];
    }

    return array_map('allstat_annotation_hydrate', $rows);
}

/** Roky, ve kterých má web nějakou událost (filtr ve správě), od nejnovějšího. */
function allstat_annotation_years(PDO $pdo, int $domainId): array
{
    try {
        $rows = allstat_fetch_all($pdo, 'SELECT DISTINCT YEAR(date_from) AS y FROM allstat_annotations WHERE domain_id = ? ORDER BY y DESC', [$domainId]);
    } catch (Throwable) {
        return [];
    }

    return array_map(static fn (array $r): int => (int) $r['y'], $rows);
}

function allstat_annotation_get(PDO $pdo, int $id, int $domainId): ?array
{
    try {
        $row = allstat_fetch_one($pdo, '
            SELECT a.*, COALESCE(NULLIF(u.name, \'\'), u.email) AS author
            FROM allstat_annotations a
            LEFT JOIN allstat_users u ON u.id = a.created_by
            WHERE a.id = ? AND a.domain_id = ?', [$id, $domainId]);
    } catch (Throwable) {
        return null;
    }

    return $row ? allstat_annotation_hydrate($row) : null;
}

/**
 * Uloží novou nebo upravenou událost webu. Oprávnění kontroluje volající (allstat_annotation_can_add/can_edit).
 *
 * @return array{ok: bool, id: int, message: string}
 */
function allstat_annotation_save(PDO $pdo, int $domainId, ?int $id, array $input, int $userId): array
{
    $fail = static fn (string $message): array => ['ok' => false, 'id' => (int) $id, 'message' => $message];
    if (!allstat_fetch_one($pdo, 'SELECT id FROM domains WHERE id = ?', [$domainId])) {
        return $fail(t('Web neexistuje.'));
    }
    if ($id !== null && !allstat_annotation_get($pdo, $id, $domainId)) {
        return $fail(t('Událost neexistuje nebo patří jinému webu.'));
    }
    [$error, $clean] = allstat_annotation_clean_input($input);
    if ($error !== null) {
        return $fail($error);
    }

    try {
        if ($id !== null) {
            $pdo->prepare('UPDATE allstat_annotations SET date_from = ?, date_to = ?, title = ?, note = ?, category = ? WHERE id = ? AND domain_id = ?')
                ->execute([$clean['date_from'], $clean['date_to'], $clean['title'], $clean['note'] !== '' ? $clean['note'] : null, $clean['category'], $id, $domainId]);

            return ['ok' => true, 'id' => $id, 'message' => t('Událost byla uložena.')];
        }
        $count = (int) (allstat_fetch_one($pdo, 'SELECT COUNT(*) AS n FROM allstat_annotations WHERE domain_id = ?', [$domainId])['n'] ?? 0);
        if ($count >= ALLSTAT_ANNOTATION_MAX_PER_DOMAIN) {
            return $fail(t('Web může mít nejvýš {count} událostí. Nejdřív některé starší smaž.', ['count' => ALLSTAT_ANNOTATION_MAX_PER_DOMAIN]));
        }
        $pdo->prepare('INSERT INTO allstat_annotations (domain_id, date_from, date_to, title, note, category, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$domainId, $clean['date_from'], $clean['date_to'], $clean['title'], $clean['note'] !== '' ? $clean['note'] : null, $clean['category'], $userId > 0 ? $userId : null]);

        return ['ok' => true, 'id' => (int) $pdo->lastInsertId(), 'message' => t('Událost byla přidána.')];
    } catch (Throwable $e) {
        error_log('AllStat annotation save: ' . $e->getMessage());

        return $fail(t('Událost se nepodařilo uložit.'));
    }
}

/** Smaže událost webu; false když neexistuje nebo patří jinému webu. */
function allstat_annotation_delete(PDO $pdo, int $id, int $domainId): bool
{
    try {
        $statement = $pdo->prepare('DELETE FROM allstat_annotations WHERE id = ? AND domain_id = ?');
        $statement->execute([$id, $domainId]);

        return $statement->rowCount() > 0;
    } catch (Throwable) {
        return false;
    }
}

/** Popisek data události: „3. 12. 2026“ nebo „3. 12. – 7. 12. 2026“ (přes rok i s rokem začátku). */
function allstat_annotation_date_label(array $annotation): string
{
    $from = new DateTimeImmutable($annotation['date_from']);
    $to = new DateTimeImmutable($annotation['date_to']);
    $dm = static fn (DateTimeImmutable $d): string => $d->format('j. n.');
    if ($annotation['date_from'] === $annotation['date_to']) {
        return $dm($from) . ' ' . $from->format('Y');
    }

    return ($from->format('Y') === $to->format('Y') ? $dm($from) : $dm($from) . ' ' . $from->format('Y')) . ' – ' . $dm($to) . ' ' . $to->format('Y');
}

/** Události pro graf a seznam pod ním (JS v assets/js/app.js): jen co je potřeba, bez autora a časů. */
function allstat_annotations_chart_payload(array $annotations): array
{
    return array_map(static fn (array $a): array => [
        'id' => $a['id'],
        'from' => $a['date_from'],
        'to' => $a['date_to'],
        'title' => $a['title'],
        'note' => $a['note'],
        'category' => $a['category'],
        'categoryLabel' => $a['category_label'],
        'by' => $a['created_by'],
    ], $annotations);
}

/**
 * Události, které mohou vysvětlit změnu v okně [$start, $end] (MCP detect_changes, upozornění): zasahují do okna
 * (timing in_window), nebo skončily nejvýš $spanDays dní před ním (ended_before_window, typicky pokles po konci
 * kampaně). $annotations = výběr allstat_annotations_for_range od ($start − $spanDays) do $end.
 *
 * @return list<array> události z $annotations s klíčem timing
 */
function allstat_annotations_near_window(array $annotations, string $start, string $end, int $spanDays): array
{
    $before = (new DateTimeImmutable($start))->modify('-' . max(1, $spanDays) . ' days')->format('Y-m-d');
    $out = [];
    foreach ($annotations as $a) {
        $during = $a['date_from'] <= $end && $a['date_to'] >= $start;
        if ($during || ($a['date_to'] < $start && $a['date_to'] >= $before)) {
            $out[] = $a + ['timing' => $during ? 'in_window' : 'ended_before_window'];
        }
    }

    return $out;
}
