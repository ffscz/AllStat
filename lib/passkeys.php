<?php

/**
 * Passkeys (WebAuthn): přihlášení bez hesla a správa passkeys účtu.
 *
 * Rozbor dat autentikátoru a ověření podpisu (OpenSSL) dělá přibalená knihovna lbuchs/WebAuthn 2.2.0
 * (lib/vendor/lbuchs-webauthn, beze změny). Tady jsou kontroly navíc, které knihovna nedělá nebo dělá volněji:
 * přesná shoda origin s originem uloženým při registraci (knihovna bere jakoukoli doménu končící na RP ID),
 * crossOrigin a tokenBinding, jen attestation „none“ s prázdným attStmt, příznaky UP, UV, BE a BS, délka
 * credential ID, limity velikosti vstupů, jen klíče ES256 (P-256) a RS256 (2048 bitů), jednorázová výzva s platností.
 *
 * Passkey má jen účet se zapnutým 2FA a přidává se po zadání hesla a kódu z aplikace. Reset 2FA i smazání účtu
 * passkeys smažou (lib/users.php). Režim účtu (allstat_users.passkey_requires_totp): 0 = passkey stačí,
 * 1 = po passkey ještě kód z aplikace.
 */

const ALLSTAT_PASSKEY_MAX_PER_USER = 10;
/** Platnost výzvy v sekundách (přihlášení i přidání passkey). */
const ALLSTAT_PASSKEY_CHALLENGE_TTL = 300;
/** Kolik má prohlížeč času na ověření v zařízení (milisekundy, jen doporučení pro prohlížeč). */
const ALLSTAT_PASSKEY_TIMEOUT_MS = 180000;
const ALLSTAT_PASSKEY_NAME_MAX = 60;

/** Načte přibalenou knihovnu (bez Composeru, absolutní cesty, rodičovské třídy před potomky). */
function allstat_passkey_load_library(): void
{
    static $loaded = false;

    if ($loaded) {
        return;
    }

    $dir = __DIR__ . '/vendor/lbuchs-webauthn/src/';
    foreach ([
        'WebAuthnException.php', 'Binary/ByteBuffer.php', 'CBOR/CborDecoder.php', 'Attestation/AuthenticatorData.php',
        'Attestation/Format/FormatBase.php', 'Attestation/Format/None.php', 'Attestation/Format/AndroidKey.php',
        'Attestation/Format/AndroidSafetyNet.php', 'Attestation/Format/Apple.php', 'Attestation/Format/Packed.php',
        'Attestation/Format/Tpm.php', 'Attestation/Format/U2f.php', 'Attestation/AttestationObject.php', 'WebAuthn.php',
    ] as $file) {
        require_once $dir . $file;
    }

    $loaded = true;
}

function allstat_passkey_b64url_encode(string $binary): string
{
    return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
}

/**
 * Volání knihovny s chybami PHP převedenými na výjimku: vadný klíč nebo CBOR od prohlížeče nesmí vypsat varování
 * (rozbitý JSON, cesta k souboru při display_errors), jen skončit odmítnutím.
 */
function allstat_passkey_strict(callable $callback): mixed
{
    set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
        // Zastaralé volání v knihovně (nová verze PHP) nesmí zablokovat platná přihlášení, jen se nevypíše.
        if (($severity & (E_DEPRECATED | E_USER_DEPRECATED)) !== 0) {
            return true;
        }
        throw new ErrorException($message, 0, $severity, $file, $line);
    });

    try {
        return $callback();
    } finally {
        restore_error_handler();
    }
}

/** Přísné dekódování base64url (bez cizích znaků) s horní mezí délky výsledku. Null = neplatný vstup. */
function allstat_passkey_b64url_decode(mixed $value, int $maxBytes): ?string
{
    if (!is_string($value) || $value === '' || strlen($value) > intdiv($maxBytes * 4, 3) + 4
        || preg_match('/^[A-Za-z0-9_-]+={0,2}\z/', $value) !== 1) {
        return null;
    }

    $value = rtrim($value, '=');
    $binary = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);

    return $binary === false || $binary === '' || strlen($binary) > $maxBytes ? null : $binary;
}

/**
 * Relying party tohoto požadavku: RP ID = hostitel AllStatu bez portu, origin = https://hostitel[:port]. Passkey patří
 * celému hostiteli, ne cestě: při instalaci v podsložce (example.org/allstat) ho může vyvolat i jiný kód na example.org
 * (proto upozornění u volby režimu v admin/setup-2fa.php), nadřazená doména ani sousední subdomény ne. Hlavička Host slouží jen k nabídce prohlížeči a k registraci
 * (tam ji prohlížeč sám potvrdí v podepsaných datech); přihlášení se porovnává s RP ID a originem uloženými u passkey.
 * Mimo localhost je origin vždy https: WebAuthn jinde než v zabezpečeném kontextu nefunguje a za proxy s TLS by
 * $_SERVER['HTTPS'] chybělo. Null = passkey tu nejde použít (IP adresa nebo neplatný hostitel).
 *
 * @return array{id: string, origin: string}|null
 */
function allstat_passkey_rp(): ?array
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    if (strlen($host) > 260 || preg_match('/^(' . $label . '(?:\.' . $label . ')*)(?::(\d{1,5}))?$/', $host, $match) !== 1) {
        return null;
    }

    $id = $match[1];
    $port = isset($match[2]) ? (int) $match[2] : 0;

    if (filter_var($id, FILTER_VALIDATE_IP) !== false || $port > 65535) {
        return null;
    }

    $https = allstat_is_https();
    $scheme = ($id === 'localhost' && !$https) ? 'http' : 'https';
    $defaultPort = $scheme === 'https' ? 443 : 80;

    return ['id' => $id, 'origin' => $scheme . '://' . $id . ($port > 0 && $port !== $defaultPort ? ':' . $port : '')];
}

/** Je výzva ze session platná: 32 bajtů, nejvýš ALLSTAT_PASSKEY_CHALLENGE_TTL stará, případně pro tento účet. */
function allstat_passkey_state_valid(mixed $state, ?int $userId = null): bool
{
    if (!is_array($state) || !is_string($state['challenge'] ?? null) || strlen($state['challenge']) !== 32 || !is_int($state['created_at'] ?? null)) {
        return false;
    }

    $age = time() - $state['created_at'];

    return $age >= 0 && $age <= ALLSTAT_PASSKEY_CHALLENGE_TTL && ($userId === null || ($state['user_id'] ?? null) === $userId);
}

/** Název passkey od uživatele: bez řídicích znaků, nejvýš ALLSTAT_PASSKEY_NAME_MAX znaků, prázdný = výchozí. */
function allstat_passkey_normalize_name(mixed $name): string
{
    $name = is_string($name) ? trim((string) preg_replace('/[\p{C}]+/u', ' ', $name)) : '';
    $name = trim((string) preg_replace('/\s+/u', ' ', $name));

    if ($name === '') {
        return t('Passkey z {date}', ['date' => date('j. n. Y')]);
    }

    return mb_substr($name, 0, ALLSTAT_PASSKEY_NAME_MAX);
}

/**
 * Identifikátor účtu pro WebAuthn (user.id): 32 náhodných bajtů, bez e-mailu a jiných osobních údajů. Vznikne při
 * prvním passkey a zůstává stejný, aby šly passkeys v zařízení spárovat s účtem i po smazání a novém přidání.
 */
function allstat_passkey_user_handle(PDO $pdo, int $userId): string
{
    $read = static fn (): string => (string) $pdo->query('SELECT passkey_user_handle FROM allstat_users WHERE id = ' . $userId)->fetchColumn();
    $hex = $read();

    if (preg_match('/^[0-9a-f]{64}$/', $hex) !== 1) {
        $pdo->prepare('UPDATE allstat_users SET passkey_user_handle = ? WHERE id = ? AND passkey_user_handle IS NULL')
            ->execute([bin2hex(random_bytes(32)), $userId]);
        $hex = $read();
    }

    if (preg_match('/^[0-9a-f]{64}$/', $hex) !== 1) {
        throw new RuntimeException('Passkey: identifikátor účtu se nepodařilo uložit.');
    }

    return (string) hex2bin($hex);
}

/** @return list<array<string, mixed>> passkeys účtu od nejstaršího */
function allstat_passkey_list(PDO $pdo, int $userId): array
{
    return allstat_fetch_all($pdo, 'SELECT id, name, credential_id, backup_eligible, backed_up, created_at, last_used_at FROM allstat_passkeys WHERE user_id = ? ORDER BY created_at, id', [$userId]);
}

function allstat_passkey_count(PDO $pdo, int $userId): int
{
    return (int) (allstat_fetch_one($pdo, 'SELECT COUNT(*) AS c FROM allstat_passkeys WHERE user_id = ?', [$userId])['c'] ?? 0);
}

/** Má aspoň jeden aktivní účet passkey? Jen kvůli tlačítku na přihlašovací stránce, o konkrétním účtu nic neříká. */
function allstat_passkey_any(PDO $pdo): bool
{
    try {
        return (bool) $pdo->query('SELECT 1 FROM allstat_passkeys p JOIN allstat_users u ON u.id = p.user_id WHERE u.is_active = 1 LIMIT 1')->fetchColumn();
    } catch (Throwable) {
        return false;
    }
}

/**
 * Volby pro navigator.credentials.create() a stav do session. Passkey se ukládá v zařízení (resident key), aby šlo
 * přihlášení bez zadání e-mailu; ověření uživatele (otisk, obličej, PIN) je povinné; attestation none.
 *
 * @param array{id: string, origin: string} $rp
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function allstat_passkey_registration_options(PDO $pdo, array $config, array $user, array $rp, string $name): array
{
    $userId = (int) $user['id'];
    $challenge = random_bytes(32);
    $exclude = array_map(static fn (array $row): array => ['type' => 'public-key', 'id' => (string) $row['credential_id']], allstat_passkey_list($pdo, $userId));
    $email = (string) ($user['email'] ?? '');

    $options = [
        'rp' => ['name' => (string) ($config['app']['name'] ?? 'AllStat'), 'id' => $rp['id']],
        'user' => [
            'id' => allstat_passkey_b64url_encode(allstat_passkey_user_handle($pdo, $userId)),
            'name' => $email,
            'displayName' => trim((string) ($user['name'] ?? '')) !== '' ? (string) $user['name'] : $email,
        ],
        'challenge' => allstat_passkey_b64url_encode($challenge),
        'pubKeyCredParams' => [['type' => 'public-key', 'alg' => -7], ['type' => 'public-key', 'alg' => -257]],
        'timeout' => ALLSTAT_PASSKEY_TIMEOUT_MS,
        'attestation' => 'none',
        'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
        'excludeCredentials' => $exclude,
    ];
    $state = ['challenge' => $challenge, 'created_at' => time(), 'user_id' => $userId, 'rp_id' => $rp['id'], 'origin' => $rp['origin'], 'name' => $name];

    return [$options, $state];
}

/**
 * Volby pro navigator.credentials.get() a stav do session. allowCredentials je prázdné: passkey si vybere uživatel
 * v zařízení, takže odpověď neprozradí, jestli účet existuje nebo má passkey.
 *
 * @param array{id: string, origin: string} $rp
 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
 */
function allstat_passkey_login_options(array $rp): array
{
    $challenge = random_bytes(32);

    return [
        ['challenge' => allstat_passkey_b64url_encode($challenge), 'rpId' => $rp['id'], 'timeout' => ALLSTAT_PASSKEY_TIMEOUT_MS, 'userVerification' => 'required', 'allowCredentials' => []],
        ['challenge' => $challenge, 'created_at' => time()],
    ];
}

/**
 * Kontrola clientDataJSON (kroky 7 až 12 registrace a 10 až 14 přihlášení podle WebAuthn): typ, výzva, přesná shoda
 * origin, žádné vložení do cizí stránky (crossOrigin, topOrigin), token binding nepoužíváme. Vrací důvod chyby nebo null.
 */
function allstat_passkey_check_client_data(string $json, string $type, string $challenge, string $origin): ?string
{
    $data = json_decode($json, true, 16);

    if (!is_array($data)) {
        return 'client_data';
    }
    if (($data['type'] ?? null) !== $type) {
        return 'type';
    }

    $received = allstat_passkey_b64url_decode($data['challenge'] ?? null, 64);
    if ($received === null || !hash_equals($challenge, $received)) {
        return 'challenge';
    }
    if (!is_string($data['origin'] ?? null) || !hash_equals($origin, $data['origin'])) {
        return 'origin';
    }
    if ((array_key_exists('crossOrigin', $data) && $data['crossOrigin'] !== false) || array_key_exists('topOrigin', $data)) {
        return 'cross_origin';
    }
    if (array_key_exists('tokenBinding', $data) && (!is_array($data['tokenBinding']) || ($data['tokenBinding']['status'] ?? null) === 'present')) {
        return 'token_binding';
    }

    return null;
}

/**
 * Kontrola authenticatorData: otisk RP ID, přítomnost a ověření uživatele (UP, UV), smysluplné příznaky zálohy
 * (BS bez BE nejde), u registrace přiložená data klíče (AT), u přihlášení naopak bez nich. Vrací důvod chyby nebo null.
 *
 * @param array{be?: bool} $out příznak BE pro uložení nebo porovnání
 */
function allstat_passkey_check_authenticator_data(string $authData, string $rpId, bool $registration, ?array &$out = null): ?string
{
    if (strlen($authData) < 37) {
        return 'auth_data';
    }
    if (!hash_equals(hash('sha256', $rpId, true), substr($authData, 0, 32))) {
        return 'rp_id';
    }

    $flags = ord($authData[32]);
    $out = ['be' => ($flags & 0x08) !== 0, 'bs' => ($flags & 0x10) !== 0];

    if (($flags & 0x01) === 0) {
        return 'user_present';
    }
    if (($flags & 0x04) === 0) {
        return 'user_verified';
    }
    if (!$out['be'] && $out['bs']) {
        return 'backup_flags';
    }
    if ($registration !== (($flags & 0x40) !== 0)) {
        return 'attested_data';
    }

    return null;
}

/**
 * Ověří odpověď prohlížeče na přidání passkey a uloží ho. $state je stav z allstat_passkey_registration_options, už
 * vyjmutý ze session (jednorázový). $input je PublicKeyCredential ve tvaru toJSON(): id, rawId, type,
 * response.clientDataJSON a response.attestationObject (base64url).
 *
 * @return array{ok: bool, message: string, reason?: string, id?: int}
 */
function allstat_passkey_register_verify(PDO $pdo, array $config, int $userId, mixed $state, array $input): array
{
    $fail = static fn (string $reason, ?string $message = null): array => [
        'ok' => false,
        'reason' => $reason,
        'message' => $message ?? t('Passkey se nepodařilo přidat. Zkuste to prosím znovu.'),
    ];

    if (!allstat_passkey_state_valid($state, $userId) || !is_string($state['rp_id'] ?? null) || !is_string($state['origin'] ?? null)) {
        return $fail('challenge', t('Platnost žádosti vypršela. Zkuste přidat passkey znovu.'));
    }

    $user = allstat_fetch_one($pdo, 'SELECT * FROM allstat_users WHERE id = ? AND is_active = 1', [$userId]);
    if (!$user || !allstat_user_has_totp($user)) {
        return $fail('no_totp', t('Passkey jde přidat jen k účtu se zapnutým 2FA.'));
    }
    if (allstat_passkey_count($pdo, $userId) >= ALLSTAT_PASSKEY_MAX_PER_USER) {
        return $fail('limit', t('Účet už má nejvíc {count} passkeys. Některý smažte a zkuste to znovu.', ['count' => ALLSTAT_PASSKEY_MAX_PER_USER]));
    }

    $response = is_array($input['response'] ?? null) ? $input['response'] : [];
    $credentialId = allstat_passkey_b64url_decode($input['rawId'] ?? null, 1023);
    $clientDataJson = allstat_passkey_b64url_decode($response['clientDataJSON'] ?? null, 4096);
    $attestation = allstat_passkey_b64url_decode($response['attestationObject'] ?? null, 4096);

    if (($input['type'] ?? null) !== 'public-key' || $credentialId === null || $clientDataJson === null || $attestation === null
        || ($input['id'] ?? null) !== allstat_passkey_b64url_encode($credentialId)) {
        return $fail('input');
    }
    if (strlen($credentialId) < 16) {
        return $fail('credential_id');
    }

    $clientError = allstat_passkey_check_client_data($clientDataJson, 'webauthn.create', $state['challenge'], $state['origin']);
    if ($clientError !== null) {
        return $fail($clientError);
    }

    allstat_passkey_load_library();

    try {
        $decoded = allstat_passkey_strict(static fn () => \lbuchs\WebAuthn\CBOR\CborDecoder::decode($attestation));
    } catch (Throwable) {
        return $fail('cbor');
    }

    // Jen „none“ s prázdným attStmt: certifikáty výrobců (packed, tpm, android, apple) nepotřebujeme a jejich ověření
    // je nejsložitější část knihovny. Prohlížeče při attestation: 'none' posílají právě tenhle tvar.
    $authData = is_array($decoded) && ($decoded['authData'] ?? null) instanceof \lbuchs\WebAuthn\Binary\ByteBuffer ? $decoded['authData']->getBinaryString() : null;
    if (!is_array($decoded) || ($decoded['fmt'] ?? null) !== 'none' || ($decoded['attStmt'] ?? null) !== [] || $authData === null) {
        return $fail('attestation');
    }

    $flags = null;
    $authError = allstat_passkey_check_authenticator_data($authData, $state['rp_id'], true, $flags);
    if ($authError !== null) {
        return $fail($authError);
    }

    try {
        $webauthn = new \lbuchs\WebAuthn\WebAuthn((string) ($config['app']['name'] ?? 'AllStat'), $state['rp_id'], ['none']);
        $data = allstat_passkey_strict(static fn () => $webauthn->processCreate($clientDataJson, $attestation, $state['challenge'], true, true, false, false));
    } catch (Throwable) {
        return $fail('verify');
    }

    $storedId = (string) $data->credentialId;
    if (strlen($storedId) < 16 || strlen($storedId) > 1023 || !hash_equals($storedId, $credentialId)) {
        return $fail('credential_id');
    }

    $publicKey = (string) $data->credentialPublicKey;
    $key = openssl_pkey_get_public($publicKey);
    $details = $key !== false ? openssl_pkey_get_details($key) : false;
    $keyOk = is_array($details) && (
        ($details['type'] === OPENSSL_KEYTYPE_EC && ($details['ec']['curve_name'] ?? '') === 'prime256v1')
        || ($details['type'] === OPENSSL_KEYTYPE_RSA && (int) $details['bits'] === 2048)
    );
    if (!$keyOk) {
        return $fail('key_type');
    }

    $aaguid = bin2hex((string) $data->AAGUID);
    $name = allstat_passkey_normalize_name($state['name'] ?? '');

    try {
        $pdo->prepare('INSERT INTO allstat_passkeys (user_id, credential_hash, credential_id, public_key, sign_count, rp_id, origin, name, aaguid, backup_eligible, backed_up) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $userId, hash('sha256', $credentialId), allstat_passkey_b64url_encode($credentialId), $publicKey, (int) ($data->signatureCounter ?? 0),
                $state['rp_id'], $state['origin'], $name, preg_match('/^0+$/', $aaguid) === 1 ? null : $aaguid, $flags['be'] ? 1 : 0, $flags['bs'] ? 1 : 0,
            ]);
    } catch (PDOException $exception) {
        if ((string) $exception->getCode() === '23000') {
            return $fail('duplicate', t('Tento passkey už je k účtu přidaný.'));
        }
        throw $exception;
    }

    $id = (int) $pdo->lastInsertId();
    allstat_audit($pdo, $userId, $userId, 'passkey_added', $name);

    return ['ok' => true, 'message' => t('Passkey „{name}“ je přidaný.', ['name' => $name]), 'id' => $id];
}

/**
 * Ověří přihlášení passkey. $state je stav z allstat_passkey_login_options, už vyjmutý ze session (jednorázový).
 * $input je PublicKeyCredential ve tvaru toJSON(): id, rawId, type, response.clientDataJSON,
 * response.authenticatorData, response.signature, response.userHandle (base64url).
 * Chyba vrací jen interní důvod pro audit; uživatel dostane vždy stejnou hlášku.
 *
 * @return array{ok: bool, reason?: string, user?: array<string, mixed>|null, passkey_id?: int}
 */
function allstat_passkey_login_verify(PDO $pdo, mixed $state, array $input): array
{
    $fail = static fn (string $reason, ?array $user = null): array => ['ok' => false, 'reason' => $reason, 'user' => $user];

    if (!allstat_passkey_state_valid($state)) {
        return $fail('challenge');
    }

    $response = is_array($input['response'] ?? null) ? $input['response'] : [];
    $credentialId = allstat_passkey_b64url_decode($input['rawId'] ?? null, 1023);
    $clientDataJson = allstat_passkey_b64url_decode($response['clientDataJSON'] ?? null, 4096);
    $authData = allstat_passkey_b64url_decode($response['authenticatorData'] ?? null, 1024);
    $signature = allstat_passkey_b64url_decode($response['signature'] ?? null, 1024);
    $userHandle = allstat_passkey_b64url_decode($response['userHandle'] ?? null, 64);

    if (($input['type'] ?? null) !== 'public-key' || $credentialId === null || strlen($credentialId) < 16 || $clientDataJson === null
        || $authData === null || $signature === null || ($input['id'] ?? null) !== allstat_passkey_b64url_encode($credentialId)) {
        return $fail('input');
    }

    $row = allstat_fetch_one($pdo, 'SELECT p.*, u.passkey_user_handle FROM allstat_passkeys p JOIN allstat_users u ON u.id = p.user_id WHERE p.credential_hash = ? AND u.is_active = 1', [hash('sha256', $credentialId)]);
    if (!$row || !hash_equals((string) $row['credential_id'], allstat_passkey_b64url_encode($credentialId))) {
        return $fail('unknown');
    }

    $userId = (int) $row['user_id'];
    $user = allstat_fetch_one($pdo, 'SELECT * FROM allstat_users WHERE id = ? AND is_active = 1', [$userId]);
    if (!$user) {
        return $fail('unknown');
    }

    // Passkey uložený v zařízení vrací identifikátor účtu; musí patřit vlastníkovi tohoto passkey.
    $storedHandle = preg_match('/^[0-9a-f]{64}$/', (string) $row['passkey_user_handle']) === 1 ? (string) hex2bin((string) $row['passkey_user_handle']) : '';
    if ($userHandle === null || $storedHandle === '' || !hash_equals($storedHandle, $userHandle)) {
        return $fail('user_handle', $user);
    }
    if (!allstat_user_has_totp($user)) {
        return $fail('no_totp', $user);
    }

    $clientError = allstat_passkey_check_client_data($clientDataJson, 'webauthn.get', $state['challenge'], (string) $row['origin']);
    if ($clientError !== null) {
        return $fail($clientError, $user);
    }

    $flags = null;
    $authError = allstat_passkey_check_authenticator_data($authData, (string) $row['rp_id'], false, $flags);
    if ($authError !== null) {
        return $fail($authError, $user);
    }
    // Způsobilost k záloze (BE) je trvalá vlastnost passkey, změna znamená jiný klíč nebo podvrh.
    if ($flags['be'] !== ((int) $row['backup_eligible'] === 1)) {
        return $fail('backup_flags', $user);
    }

    allstat_passkey_load_library();
    $previousCount = (int) $row['sign_count'];

    try {
        $webauthn = new \lbuchs\WebAuthn\WebAuthn('AllStat', (string) $row['rp_id'], ['none']);
        allstat_passkey_strict(static fn () => $webauthn->processGet($clientDataJson, $authData, $signature, (string) $row['public_key'], $state['challenge'], $previousCount, true, true));
    } catch (\lbuchs\WebAuthn\WebAuthnException $exception) {
        $reason = $exception->getCode() === \lbuchs\WebAuthn\WebAuthnException::SIGNATURE_COUNTER ? 'counter' : 'signature';
        return $fail($reason, $user);
    } catch (Throwable) {
        return $fail('signature', $user);
    }

    // Počítadlo podpisů: nenulové musí růst (jinak možná kopie klíče). Podmíněný UPDATE projde jen jednomu ze
    // souběžných přihlášení stejným podpisem. Synchronizované passkeys mají počítadlo trvale 0.
    $count = (int) unpack('N', substr($authData, 33, 4))[1];
    if ($count > 0 || $previousCount > 0) {
        $statement = $pdo->prepare('UPDATE allstat_passkeys SET sign_count = ?, backed_up = ?, last_used_at = NOW() WHERE id = ? AND sign_count < ?');
        $statement->execute([$count, $flags['bs'] ? 1 : 0, (int) $row['id'], $count]);
        if ($statement->rowCount() !== 1) {
            return $fail('counter', $user);
        }
    } else {
        $pdo->prepare('UPDATE allstat_passkeys SET backed_up = ?, last_used_at = NOW() WHERE id = ?')->execute([$flags['bs'] ? 1 : 0, (int) $row['id']]);
    }

    return ['ok' => true, 'user' => $user, 'passkey_id' => (int) $row['id']];
}

/**
 * Přihlásí ověřený účet. Session se vyprázdní a dostane nové id (nic nezůstane z dřívějšího přihlášení na stejném
 * prohlížeči). Passkey není heslo: user_authed_at = 0, takže souhlas s připojením AI a podobné akce chtějí heslo.
 * Vrací true, když účet chce po passkey ještě kód z aplikace (pak login-2fa.php).
 */
function allstat_passkey_complete_login(PDO $pdo, array $user, int $passkeyId): bool
{
    $userId = (int) $user['id'];
    $requiresTotp = (int) ($user['passkey_requires_totp'] ?? 0) === 1 && allstat_user_has_totp($user);

    $_SESSION = [];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['user_last_seen'] = time();
    $_SESSION['user_id'] = $userId;
    allstat_session_bind($user);
    $_SESSION['user_authed_at'] = 0;
    $_SESSION['totp_verified'] = !$requiresTotp;
    $_SESSION['totp_action_verified_at'] = 0;
    $_SESSION['totp_login_at'] = 0;

    $pdo->prepare('UPDATE allstat_users SET last_login_at = NOW() WHERE id = ?')->execute([$userId]);
    allstat_record_login_attempt($pdo, allstat_request_ip(), (string) $user['email'], true);
    allstat_audit($pdo, $userId, $userId, 'login_passkey_ok', $passkeyId . ($requiresTotp ? ' +totp' : ''));

    return $requiresTotp;
}

/**
 * Nepovedené přihlášení passkey: do auditu s důvodem a do limitu pokusů z IP (stejně jako chybné heslo). Prošlá nebo
 * chybějící výzva (dialog otevřený přes 5 minut, druhá záložka) se nezapisuje: bez platné výzvy nejde nic zkoušet,
 * v limitu by zamykala ostatní za sdílenou IP a audit by bez limitu mohl plnit kdokoli. Účtu se neúspěch připíše
 * jen u počítadla (platný podpis, možná kopie klíče); ostatní důvody může vyvolat kdokoli, kdo zná ID passkey.
 */
function allstat_passkey_record_failure(PDO $pdo, array $result): void
{
    $reason = (string) ($result['reason'] ?? 'unknown');
    if ($reason === 'challenge') {
        return;
    }
    $user = $reason === 'counter' && is_array($result['user'] ?? null) ? $result['user'] : null;

    allstat_record_login_attempt($pdo, allstat_request_ip(), $user ? (string) $user['email'] : null, false);
    allstat_audit($pdo, null, $user ? (int) $user['id'] : null, 'login_passkey_failed', $reason);
}

function allstat_passkey_rename(PDO $pdo, int $userId, int $id, mixed $name): bool
{
    $name = allstat_passkey_normalize_name($name);
    $statement = $pdo->prepare('UPDATE allstat_passkeys SET name = ? WHERE id = ? AND user_id = ?');
    $statement->execute([$name, $id, $userId]);
    $exists = (bool) allstat_fetch_one($pdo, 'SELECT 1 AS x FROM allstat_passkeys WHERE id = ? AND user_id = ?', [$id, $userId]);

    if ($exists) {
        allstat_audit($pdo, $userId, $userId, 'passkey_renamed', $id . ': ' . $name);
    }

    return $exists;
}

function allstat_passkey_delete(PDO $pdo, int $userId, int $id): bool
{
    $statement = $pdo->prepare('DELETE FROM allstat_passkeys WHERE id = ? AND user_id = ?');
    $statement->execute([$id, $userId]);

    if ($statement->rowCount() !== 1) {
        return false;
    }

    allstat_audit($pdo, $userId, $userId, 'passkey_deleted', (string) $id);
    // Přihlášení odebraným passkey (třeba ze ztraceného zařízení) skončí; vlastní session zůstane.
    allstat_user_bump_session_epoch($pdo, $userId);

    return true;
}

/** Smaže všechny passkeys účtu (reset 2FA, smazání účtu). Vrací počet smazaných. */
function allstat_passkeys_delete_all(PDO $pdo, ?int $actorId, int $userId): int
{
    try {
        $statement = $pdo->prepare('DELETE FROM allstat_passkeys WHERE user_id = ?');
        $statement->execute([$userId]);
    } catch (PDOException $exception) {
        if (!allstat_table_exists($pdo, 'allstat_passkeys')) {
            return 0;
        }
        throw $exception;
    }

    $deleted = $statement->rowCount();
    if ($deleted > 0) {
        allstat_audit($pdo, $actorId, $userId, 'passkeys_deleted_all', (string) $deleted);
    }

    return $deleted;
}

/** Režim přihlášení passkey pro účet: false = passkey stačí, true = po passkey ještě kód z aplikace. */
function allstat_passkey_set_requires_totp(PDO $pdo, int $userId, bool $requiresTotp): void
{
    $pdo->prepare('UPDATE allstat_users SET passkey_requires_totp = ? WHERE id = ?')->execute([$requiresTotp ? 1 : 0, $userId]);
    allstat_user_bump_session_epoch($pdo, $userId);
    allstat_audit($pdo, $userId, $userId, 'passkey_mode', $requiresTotp ? 'passkey+totp' : 'passkey');
}
