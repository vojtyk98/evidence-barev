<?php
// Evidence barev – centrální API. Vyžaduje PHP 8.1+ s rozšířením pdo_sqlite.
declare(strict_types=1);

const APP_VERSION = '2.0';
const COOKIE = 'barvy_session';
const CODE_RE = '/^[A-Z0-9-]{4,32}$/';

final class ApiError extends Exception
{
    public function __construct(string $message, public int $status = 400)
    {
        parent::__construct($message);
    }
}

function fail(string $message, int $status = 400): never
{
    throw new ApiError($message, $status);
}

function send(mixed $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

set_exception_handler(function (Throwable $e): void {
    if ($e instanceof ApiError) {
        http_response_code($e->status);
        echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        return;
    }
    error_log('evidence-barev: ' . $e);
    http_response_code(500);
    echo json_encode(['error' => 'Chyba serveru. Podrobnosti jsou v logu serveru.'], JSON_UNESCAPED_UNICODE);
});

$config = require __DIR__ . '/config.php';

if (!extension_loaded('pdo_sqlite')) {
    fail('Na serveru chybí rozšíření PHP pdo_sqlite.', 500);
}
if (!extension_loaded('mbstring')) {
    fail('Na serveru chybí rozšíření PHP mbstring.', 500);
}

// ---------------------------------------------------------------- databáze

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    global $config;
    $dir = $config['data_dir'];
    if (!is_dir($dir) && !@mkdir($dir, 0770, true)) {
        fail('Nelze vytvořit složku pro data (' . $dir . '). Zkontrolujte oprávnění.', 500);
    }
    if (!is_writable($dir)) {
        fail('Do složky pro data nelze zapisovat (' . $dir . '). Zkontrolujte oprávnění.', 500);
    }
    $pdo = new PDO('sqlite:' . $dir . '/evidence-barev.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    migrate($pdo);
    return $pdo;
}

function migrate(PDO $pdo): void
{
    $version = (int)$pdo->query('PRAGMA user_version')->fetchColumn();
    if ($version < 1) {
        migrateV1($pdo);
    }
    if ($version < 2) {
        // Storno vážení: voided = záznam byl stornován, void_of = tento záznam je storno jiného.
        $pdo->exec('BEGIN IMMEDIATE');
        $cols = array_column($pdo->query('PRAGMA table_info(weighings)')->fetchAll(), 'name');
        if (!in_array('voided', $cols, true)) {
            $pdo->exec('ALTER TABLE weighings ADD COLUMN voided INTEGER NOT NULL DEFAULT 0');
            $pdo->exec('ALTER TABLE weighings ADD COLUMN void_of INTEGER');
        }
        $pdo->exec('PRAGMA user_version = 2');
        $pdo->exec('COMMIT');
    }
    if ($version < 3) {
        // Povrch a provedení barvy, typ vážení (před/po lakování…) a číselníky pro výběrová pole.
        $pdo->exec('BEGIN IMMEDIATE');
        $cols = array_column($pdo->query('PRAGMA table_info(items)')->fetchAll(), 'name');
        if (!in_array('surface', $cols, true)) {
            $pdo->exec("ALTER TABLE items ADD COLUMN surface TEXT NOT NULL DEFAULT ''");
            $pdo->exec("ALTER TABLE items ADD COLUMN finish TEXT NOT NULL DEFAULT ''");
            $pdo->exec('ALTER TABLE weighings ADD COLUMN kind TEXT');
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS options (kind TEXT NOT NULL, value TEXT NOT NULL COLLATE NOCASE, PRIMARY KEY (kind, value))');
        $seed = $pdo->prepare('INSERT OR IGNORE INTO options (kind, value) VALUES (?, ?)');
        foreach (['surface' => ['lesk', 'pololesk', 'mat'], 'finish' => ['PE', 'EP', 'PUR']] as $kind => $values) {
            foreach ($values as $v) {
                $seed->execute([$kind, $v]);
            }
        }
        $pdo->exec("INSERT OR IGNORE INTO options (kind, value) SELECT 'brand', brand FROM items WHERE brand <> ''");
        $pdo->exec("INSERT OR IGNORE INTO options (kind, value) SELECT 'location', location FROM items WHERE location <> ''");
        $pdo->exec('PRAGMA user_version = 3');
        $pdo->exec('COMMIT');
    }
    if ($version < 4) {
        // Rozpracované vážení „před lakováním“, čeká na vážení „po“.
        $pdo->exec('BEGIN IMMEDIATE');
        $cols = array_column($pdo->query('PRAGMA table_info(items)')->fetchAll(), 'name');
        if (!in_array('pending_before', $cols, true)) {
            $pdo->exec('ALTER TABLE items ADD COLUMN pending_before REAL');
            $pdo->exec("ALTER TABLE items ADD COLUMN pending_by TEXT NOT NULL DEFAULT ''");
            $pdo->exec("ALTER TABLE items ADD COLUMN pending_at TEXT NOT NULL DEFAULT ''");
        }
        $pdo->exec('PRAGMA user_version = 4');
        $pdo->exec('COMMIT');
    }
}

// Uloží hodnoty výběrových polí do číselníku, aby se příště nabízely.
function rememberOptions(array $values): void
{
    $stmt = db()->prepare('INSERT OR IGNORE INTO options (kind, value) VALUES (?, ?)');
    foreach ($values as $kind => $v) {
        if ($v !== '') {
            $stmt->execute([$kind, $v]);
        }
    }
}

function migrateV1(PDO $pdo): void
{
    $pdo->exec(<<<SQL
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL UNIQUE COLLATE NOCASE,
            pin_hash TEXT NOT NULL,
            role TEXT NOT NULL CHECK (role IN ('admin', 'user')),
            active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS sessions (
            token_hash TEXT PRIMARY KEY,
            user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
            expires_at INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS items (
            id TEXT PRIMARY KEY,
            code TEXT NOT NULL UNIQUE COLLATE NOCASE,
            name TEXT NOT NULL,
            paint_code TEXT NOT NULL DEFAULT '',
            brand TEXT NOT NULL DEFAULT '',
            location TEXT NOT NULL DEFAULT '',
            weight REAL NOT NULL,
            minimum REAL NOT NULL DEFAULT 0,
            notes TEXT NOT NULL DEFAULT '',
            swatch TEXT NOT NULL DEFAULT '#758a7b',
            archived INTEGER NOT NULL DEFAULT 0,
            rev INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS weighings (
            id INTEGER PRIMARY KEY,
            item_id TEXT NOT NULL REFERENCES items(id),
            date TEXT NOT NULL,
            weight REAL NOT NULL,
            delta REAL,
            note TEXT NOT NULL DEFAULT '',
            user_name TEXT NOT NULL DEFAULT ''
        );
        CREATE INDEX IF NOT EXISTS weighings_item ON weighings(item_id, date);
        CREATE TABLE IF NOT EXISTS login_failures (
            ip TEXT NOT NULL,
            name TEXT NOT NULL,
            at INTEGER NOT NULL
        );
        CREATE TABLE IF NOT EXISTS meta (key TEXT PRIMARY KEY, value TEXT NOT NULL);
        INSERT OR IGNORE INTO meta (key, value) VALUES ('last_backup', '');
        PRAGMA user_version = 1;
        SQL);
}

function now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

function newId(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function newCode(): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $stmt = db()->prepare('SELECT 1 FROM items WHERE code = ?');
    do {
        $code = 'BAR-';
        for ($i = 0; $i < 6; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $stmt->execute([$code]);
    } while ($stmt->fetchColumn());
    return $code;
}

// ---------------------------------------------------------------- automatické zálohy

function maybeBackup(): void
{
    global $config;
    $today = gmdate('Y-m-d');
    try {
        $claim = db()->prepare("UPDATE meta SET value = ? WHERE key = 'last_backup' AND value <> ?");
        $claim->execute([$today, $today]);
        if ($claim->rowCount() === 0) {
            return; // dnes už zálohováno
        }
        $dir = $config['backup_dir'];
        if (!is_dir($dir) && !@mkdir($dir, 0770, true)) {
            throw new RuntimeException('Nelze vytvořit složku pro zálohy: ' . $dir);
        }
        $file = $dir . '/evidence-barev_' . $today . '.sqlite';
        if (!file_exists($file)) {
            db()->prepare('VACUUM INTO ?')->execute([$file]);
        }
        $files = glob($dir . '/evidence-barev_*.sqlite') ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - (int)$config['backup_keep'])) as $old) {
            @unlink($old);
        }
    } catch (Throwable $e) {
        error_log('evidence-barev: záloha selhala: ' . $e->getMessage());
        db()->prepare("UPDATE meta SET value = '' WHERE key = 'last_backup'")->execute();
    }
}

// ---------------------------------------------------------------- přihlášení

function isHttps(): bool
{
    global $config;
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return $config['trust_proxy'] && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
}

function cookiePath(): string
{
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    return rtrim($dir, '/') . '/';
}

function setSessionCookie(string $value, int $expires): void
{
    setcookie(COOKIE, $value, [
        'expires' => $expires,
        'path' => cookiePath(),
        'secure' => isHttps(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function tokenHash(string $token): string
{
    return hash('sha256', $token);
}

function currentUser(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $token = $_COOKIE[COOKIE] ?? '';
    $user = null;
    if (is_string($token) && $token !== '') {
        $stmt = db()->prepare('SELECT u.id, u.name, u.role FROM sessions s JOIN users u ON u.id = s.user_id
            WHERE s.token_hash = ? AND s.expires_at > ? AND u.active = 1');
        $stmt->execute([tokenHash($token), time()]);
        $user = $stmt->fetch() ?: null;
        if ($user) {
            $user['id'] = (int)$user['id'];
        }
    }
    return $user;
}

function requireUser(): array
{
    return currentUser() ?? fail('Přihlášení vypršelo. Přihlaste se prosím znovu.', 401);
}

function requireAdmin(): array
{
    $user = requireUser();
    if ($user['role'] !== 'admin') {
        fail('Tuto akci může provést jen správce.', 403);
    }
    return $user;
}

function startSession(int $userId): void
{
    global $config;
    $token = bin2hex(random_bytes(32));
    $expires = time() + 86400 * (int)$config['session_days'];
    db()->prepare('INSERT INTO sessions (token_hash, user_id, expires_at) VALUES (?, ?, ?)')
        ->execute([tokenHash($token), $userId, $expires]);
    db()->prepare('DELETE FROM sessions WHERE expires_at < ?')->execute([time()]);
    setSessionCookie($token, $expires);
}

function publicUser(?array $u): ?array
{
    return $u ? ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role']] : null;
}

// ---------------------------------------------------------------- vstupy

function body(): array
{
    static $data = null;
    if ($data === null) {
        $data = json_decode(file_get_contents('php://input') ?: '{}', true);
        if (!is_array($data)) {
            fail('Neplatný požadavek.');
        }
    }
    return $data;
}

function str(array $src, string $key, int $max, bool $required = false, string $label = ''): string
{
    $v = $src[$key] ?? '';
    if (!is_string($v) && !is_int($v) && !is_float($v)) {
        fail('Neplatná hodnota pole ' . ($label ?: $key) . '.');
    }
    $v = trim((string)$v);
    if ($required && $v === '') {
        fail('Vyplňte pole ' . ($label ?: $key) . '.');
    }
    if (mb_strlen($v) > $max) {
        fail('Pole ' . ($label ?: $key) . ' je příliš dlouhé (max. ' . $max . ' znaků).');
    }
    return $v;
}

function num(array $src, string $key, string $label, ?float $default = null): float
{
    $v = $src[$key] ?? null;
    if (($v === null || $v === '') && $default !== null) {
        return $default;
    }
    if (is_string($v)) {
        $v = str_replace(',', '.', trim($v));
    }
    if (!is_numeric($v) || !is_finite((float)$v) || (float)$v < 0 || (float)$v > 1e6) {
        fail('Pole ' . $label . ' musí být nezáporné číslo.');
    }
    return round((float)$v, 3);
}

// Ochrana proti hádání PINu: 10 chyb na jméno za 15 min, 30 chyb na jméno za 24 h, 20 chyb z jedné IP za 15 min.
function checkLoginLimit(string $name): void
{
    $now = time();
    db()->prepare('DELETE FROM login_failures WHERE at < ?')->execute([$now - 86400]);
    $stmt = db()->prepare('SELECT
        (SELECT COUNT(*) FROM login_failures WHERE ip = ? AND at >= ?),
        (SELECT COUNT(*) FROM login_failures WHERE name = ? COLLATE NOCASE AND at >= ?),
        (SELECT COUNT(*) FROM login_failures WHERE name = ? COLLATE NOCASE)');
    $stmt->execute([clientIp(), $now - 900, $name, $now - 900, $name]);
    [$byIp, $byName, $byNameDay] = array_map('intval', $stmt->fetch(PDO::FETCH_NUM));
    if ($byIp >= 20 || $byName >= 10) {
        fail('Příliš mnoho neúspěšných pokusů. Zkuste to znovu za 15 minut.', 429);
    }
    if ($byNameDay >= 30) {
        fail('Příliš mnoho neúspěšných pokusů. Přihlášení je zablokované do zítřka, nebo ho odblokuje správce nastavením nového PINu.', 429);
    }
}

function recordLoginFailure(string $name): void
{
    db()->prepare('INSERT INTO login_failures (ip, name, at) VALUES (?, ?, ?)')->execute([clientIp(), $name, time()]);
}

function clientIp(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

function validPin(string $pin): string
{
    if (!preg_match('/^\d{4,8}$/', $pin)) {
        fail('PIN musí mít 4 až 8 číslic.');
    }
    return $pin;
}

function itemOut(array $r): array
{
    return [
        'id' => $r['id'],
        'name' => $r['name'],
        'paintCode' => $r['paint_code'],
        'brand' => $r['brand'],
        'surface' => $r['surface'] ?? '',
        'finish' => $r['finish'] ?? '',
        'code' => $r['code'],
        'location' => $r['location'],
        'weight' => (float)$r['weight'],
        'minimum' => (float)$r['minimum'],
        'notes' => $r['notes'],
        'swatch' => $r['swatch'],
        'rev' => (int)$r['rev'],
        'pending' => isset($r['pending_before']) ? [
            'weight' => (float)$r['pending_before'], 'by' => $r['pending_by'], 'at' => $r['pending_at'],
        ] : null,
        'updatedAt' => $r['updated_at'],
        'lastDate' => $r['last_date'] ?? null,
    ];
}

function loadItem(string $id): array
{
    $stmt = db()->prepare('SELECT i.*, (SELECT MAX(date) FROM weighings w WHERE w.item_id = i.id) AS last_date FROM items i WHERE i.id = ? AND i.archived = 0');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: fail('Položka nebyla nalezena. Možná ji mezitím někdo vyřadil.', 404);
}

function addWeighing(string $itemId, float $weight, ?float $delta, string $note, string $userName, ?string $date = null, ?string $kind = null): void
{
    db()->prepare('INSERT INTO weighings (item_id, date, weight, delta, note, user_name, kind) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$itemId, $date ?? now(), $weight, $delta, $note, $userName, $kind]);
}

// ---------------------------------------------------------------- směrování

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string)($_GET['action'] ?? '');

if ($method === 'POST') {
    // Ochrana proti CSRF: požadavek musí přijít z aplikace (vlastní hlavička + JSON).
    if (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'evidence-barev'
        || !str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        fail('Neplatný požadavek.', 400);
    }
} elseif ($method !== 'GET') {
    fail('Nepodporovaná metoda.', 405);
}

if (currentUser()) {
    maybeBackup();
}

switch ("$method $action") {

    case 'GET state':
        $count = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        send(['needsSetup' => $count === 0, 'user' => publicUser(currentUser()), 'version' => APP_VERSION]);

    case 'POST setup':
        $b = body();
        $name = str($b, 'name', 40, true, 'Jméno');
        $pin = validPin((string)($b['pin'] ?? ''));
        $pdo = db();
        $pdo->exec('BEGIN IMMEDIATE');
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0) {
            $pdo->exec('ROLLBACK');
            fail('Aplikace už je nastavená. Přihlaste se.', 409);
        }
        $pdo->prepare("INSERT INTO users (name, pin_hash, role, created_at) VALUES (?, ?, 'admin', ?)")
            ->execute([$name, password_hash($pin, PASSWORD_DEFAULT), now()]);
        $id = (int)$pdo->lastInsertId();
        $pdo->exec('COMMIT');
        startSession($id);
        send(['user' => ['id' => $id, 'name' => $name, 'role' => 'admin']]);

    case 'POST login':
        $b = body();
        $name = str($b, 'name', 40, true, 'Jméno');
        $pin = (string)($b['pin'] ?? '');
        checkLoginLimit($name);
        $stmt = db()->prepare('SELECT * FROM users WHERE name = ? AND active = 1');
        $stmt->execute([$name]);
        $u = $stmt->fetch();
        // I pro neexistující jméno se ověřuje hash, aby podle doby odpovědi nešlo poznat, která jména existují.
        $ok = password_verify($pin, $u ? $u['pin_hash'] : password_hash($pin, PASSWORD_DEFAULT)) && $u;
        if (!$u || !$ok) {
            recordLoginFailure($name);
            fail('Nesprávné jméno nebo PIN.', 401);
        }
        db()->prepare('DELETE FROM login_failures WHERE name = ? COLLATE NOCASE')->execute([$name]);
        startSession((int)$u['id']);
        send(['user' => ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role']]]);

    case 'POST logout':
        $token = $_COOKIE[COOKIE] ?? '';
        if (is_string($token) && $token !== '') {
            db()->prepare('DELETE FROM sessions WHERE token_hash = ?')->execute([tokenHash($token)]);
        }
        setSessionCookie('', time() - 3600);
        send(['ok' => true]);

    case 'POST change_pin':
        $user = requireUser();
        $b = body();
        checkLoginLimit($user['name']);
        $stmt = db()->prepare('SELECT pin_hash FROM users WHERE id = ?');
        $stmt->execute([$user['id']]);
        if (!password_verify((string)($b['oldPin'] ?? ''), (string)$stmt->fetchColumn())) {
            recordLoginFailure($user['name']);
            fail('Současný PIN není správný.');
        }
        $pin = validPin((string)($b['newPin'] ?? ''));
        db()->prepare('UPDATE users SET pin_hash = ? WHERE id = ?')->execute([password_hash($pin, PASSWORD_DEFAULT), $user['id']]);
        db()->prepare('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?')
            ->execute([$user['id'], tokenHash((string)$_COOKIE[COOKIE])]);
        send(['ok' => true]);

    case 'GET items':
        requireUser();
        $rows = db()->query('SELECT i.*, (SELECT MAX(date) FROM weighings w WHERE w.item_id = i.id) AS last_date
            FROM items i WHERE archived = 0 ORDER BY name COLLATE NOCASE')->fetchAll();
        send(['items' => array_map('itemOut', $rows), 'serverTime' => now()]);

    case 'GET history':
        requireUser();
        $stmt = db()->prepare('SELECT id, date, weight, delta, note, user_name, voided, void_of, kind FROM weighings WHERE item_id = ? ORDER BY date DESC, id DESC LIMIT 500');
        $stmt->execute([(string)($_GET['id'] ?? '')]);
        send(['history' => array_map(fn($h) => [
            'id' => (int)$h['id'],
            'kind' => $h['kind'],
            'voided' => (bool)$h['voided'],
            'voidOf' => $h['void_of'] === null ? null : (int)$h['void_of'],
            'date' => $h['date'],
            'weight' => (float)$h['weight'],
            'delta' => $h['delta'] === null ? null : (float)$h['delta'],
            'note' => $h['note'],
            'user' => $h['user_name'],
        ], $stmt->fetchAll())]);

    case 'POST item_save':
        $user = requireUser();
        $b = body();
        $id = str($b, 'id', 64);
        $data = [
            'name' => str($b, 'name', 80, true, 'Název barvy'),
            'paint_code' => str($b, 'paintCode', 40, false, 'Kód barvy'),
            'brand' => str($b, 'brand', 60, false, 'Výrobce'),
            'location' => str($b, 'location', 50, false, 'Umístění'),
            'weight' => num($b, 'weight', 'Aktuální zůstatek'),
            'minimum' => num($b, 'minimum', 'Minimum', 0),
            'notes' => str($b, 'notes', 300, false, 'Poznámka'),
            'surface' => str($b, 'surface', 40, false, 'Povrch'),
            'finish' => str($b, 'finish', 40, false, 'Provedení'),
        ];
        $code = mb_strtoupper(str($b, 'code', 32, false, 'Kód štítku'));
        $pdo = db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($code === '') {
                $code = newCode();
            } elseif (!preg_match(CODE_RE, $code)) {
                fail('Kód štítku může obsahovat jen písmena bez diakritiky, čísla a pomlčku (4–32 znaků).');
            }
            $dup = $pdo->prepare('SELECT id FROM items WHERE code = ? AND id <> ?');
            $dup->execute([$code, $id]);
            if ($dup->fetchColumn()) {
                fail('Kód štítku ' . $code . ' už používá jiná položka.', 409);
            }
            $ts = now();
            if ($id !== '') {
                $prev = loadItem($id);
                if (isset($b['rev']) && (int)$b['rev'] !== (int)$prev['rev']) {
                    fail('Položku mezitím změnil někdo jiný (úprava nebo vážení). Zavřete formulář a otevřete ji znovu.', 409);
                }
                $pdo->prepare('UPDATE items SET name=?, paint_code=?, brand=?, location=?, weight=?, minimum=?, notes=?, surface=?, finish=?, code=?, updated_at=?, rev=rev+1 WHERE id=?')
                    ->execute([...array_values($data), $code, $ts, $id]);
                if (abs($data['weight'] - (float)$prev['weight']) > 1e-9) {
                    addWeighing($id, $data['weight'], round((float)$prev['weight'] - $data['weight'], 3), 'Úprava při editaci', $user['name'], $ts, 'edit');
                }
            } else {
                $id = newId();
                $pdo->prepare('INSERT INTO items (name, paint_code, brand, location, weight, minimum, notes, surface, finish, code, id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([...array_values($data), $code, $id, $ts, $ts]);
                addWeighing($id, $data['weight'], null, 'Počáteční stav', $user['name'], $ts, 'init');
            }
            rememberOptions(['brand' => $data['brand'], 'location' => $data['location'], 'surface' => $data['surface'], 'finish' => $data['finish']]);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        send(['item' => itemOut(loadItem($id))]);

    case 'POST weigh':
        $user = requireUser();
        $b = body();
        $note = str($b, 'note', 120, false, 'Poznámka');
        // Doplnění: zadává se přidané množství. Vážení: zadává se zjištěný zůstatek a účel (před/po lakování, kontrola).
        $refill = ($b['kind'] ?? '') === 'refill';
        $kind = $refill ? 'refill' : (in_array($b['kind'] ?? '', ['before', 'after', 'check'], true) ? $b['kind'] : 'check');
        $amount = $refill ? num($b, 'amount', 'Doplněné množství') : 0.0;
        if ($refill && $amount <= 0) {
            fail('Zadejte, kolik kg barvy přibylo.');
        }
        $weight = $refill ? 0.0 : num($b, 'weight', 'Zjištěný zůstatek');
        $pdo = db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $item = loadItem(str($b, 'id', 64, true));
            if ($refill) {
                $weight = round((float)$item['weight'] + $amount, 3);
            }
            $delta = round((float)$item['weight'] - $weight, 3);
            $ts = now();
            $pdo->prepare('UPDATE items SET weight = ?, updated_at = ?, rev = rev + 1 WHERE id = ?')->execute([$weight, $ts, $item['id']]);
            addWeighing($item['id'], $weight, $delta, $note, $user['name'], $ts, $kind);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        send(['item' => itemOut(loadItem($item['id'])), 'delta' => $delta]);

    case 'POST paint_before':
    case 'POST paint_after':
    case 'POST paint_cancel':
        // Lakování: vážení „před“ se podrží u barvy, po vážení „po“ se rozdíl odečte ze skladu.
        $user = requireUser();
        $b = body();
        $pdo = db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $item = loadItem(str($b, 'id', 64, true));
            $ts = now();
            $delta = null;
            if ($action === 'paint_before') {
                $w = num($b, 'weight', 'Hmotnost před');
                if ($item['pending_before'] !== null) {
                    fail('Barva už má zapsané vážení před (' . $item['pending_by'] . '). Nejdřív zadejte vážení po, nebo rozpracované vážení zrušte.', 409);
                }
                $pdo->prepare('UPDATE items SET pending_before = ?, pending_by = ?, pending_at = ?, updated_at = ?, rev = rev + 1 WHERE id = ?')
                    ->execute([$w, $user['name'], $ts, $ts, $item['id']]);
            } elseif ($action === 'paint_after') {
                $w = num($b, 'weight', 'Hmotnost po');
                if ($item['pending_before'] === null) {
                    fail('U barvy chybí vážení před. Nejdřív zvažte barvu před lakováním.', 409);
                }
                $before = (float)$item['pending_before'];
                if ($w > $before + 1e-9) {
                    fail('Hmotnost po (' . $w . ' kg) je vyšší než před (' . $before . ' kg). Zkontrolujte vážení.');
                }
                $delta = round($before - $w, 3);
                $stock = max(0.0, round((float)$item['weight'] - $delta, 3));
                $pdo->prepare('UPDATE items SET weight = ?, pending_before = NULL, pending_by = \'\', pending_at = \'\', updated_at = ?, rev = rev + 1 WHERE id = ?')
                    ->execute([$stock, $ts, $item['id']]);
                $note = 'Před ' . $before . ' kg, po ' . $w . ' kg' . ($item['pending_by'] !== $user['name'] ? ' (před vážil ' . $item['pending_by'] . ')' : '');
                addWeighing($item['id'], $stock, round((float)$item['weight'] - $stock, 3), $note, $user['name'], $ts, 'after');
            } else {
                $pdo->prepare('UPDATE items SET pending_before = NULL, pending_by = \'\', pending_at = \'\', updated_at = ?, rev = rev + 1 WHERE id = ?')
                    ->execute([$ts, $item['id']]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        send(['item' => itemOut(loadItem($item['id'])), 'used' => $delta]);

    case 'POST weigh_void':
        // Storno chybného vážení: jen poslední záznam položky, vrátí zůstatek na hodnotu před ním.
        $user = requireAdmin();
        $wid = (int)(body()['id'] ?? 0);
        $pdo = db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $pdo->prepare('SELECT * FROM weighings WHERE id = ?');
            $stmt->execute([$wid]);
            $w = $stmt->fetch() ?: fail('Záznam vážení nebyl nalezen.', 404);
            $item = loadItem($w['item_id']);
            $stmt = $pdo->prepare('SELECT id FROM weighings WHERE item_id = ? ORDER BY date DESC, id DESC LIMIT 1');
            $stmt->execute([$item['id']]);
            if ((int)$stmt->fetchColumn() !== (int)$w['id']) {
                fail('Stornovat lze jen poslední záznam vážení. Mezitím mohl někdo vážit, otevřete detail znovu.', 409);
            }
            if ($w['voided'] || $w['void_of'] !== null || $w['delta'] === null) {
                fail('Tento záznam nelze stornovat.');
            }
            if (abs((float)$item['weight'] - (float)$w['weight']) > 1e-6) {
                fail('Zůstatek položky neodpovídá poslednímu vážení, storno nelze provést.', 409);
            }
            $restore = round((float)$w['weight'] + (float)$w['delta'], 3);
            $ts = now();
            $pdo->prepare('UPDATE weighings SET voided = 1 WHERE id = ?')->execute([$wid]);
            $pdo->prepare('UPDATE items SET weight = ?, updated_at = ?, rev = rev + 1 WHERE id = ?')->execute([$restore, $ts, $item['id']]);
            $pdo->prepare('INSERT INTO weighings (item_id, date, weight, delta, note, user_name, void_of, kind) VALUES (?, ?, ?, ?, ?, ?, ?, \'void\')')
                ->execute([$item['id'], $ts, $restore, round((float)$w['weight'] - $restore, 3), 'Storno chybného vážení', $user['name'], $wid]);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        send(['item' => itemOut(loadItem($item['id']))]);

    case 'GET consumption':
        // Spotřeba za období. Nezapočítává počáteční stavy, stornované záznamy ani storna.
        requireUser();
        $from = strtotime((string)($_GET['from'] ?? ''));
        $to = strtotime((string)($_GET['to'] ?? ''));
        if ($from === false || $to === false || $to <= $from) {
            fail('Neplatné období.');
        }
        $stmt = db()->prepare("SELECT i.id, i.name, i.code, i.paint_code, i.brand, i.archived,
                SUM(CASE WHEN w.delta > 0 THEN w.delta ELSE 0 END) AS used,
                SUM(CASE WHEN w.delta < 0 THEN -w.delta ELSE 0 END) AS added,
                COUNT(*) AS n
            FROM weighings w JOIN items i ON i.id = w.item_id
            WHERE w.date >= ? AND w.date < ? AND w.delta IS NOT NULL AND w.voided = 0 AND w.void_of IS NULL
            GROUP BY i.id ORDER BY used DESC, i.name COLLATE NOCASE");
        $stmt->execute([gmdate('Y-m-d\TH:i:s\Z', $from), gmdate('Y-m-d\TH:i:s\Z', $to)]);
        send(['rows' => array_map(fn($r) => [
            'id' => $r['id'], 'name' => $r['name'], 'code' => $r['code'], 'paintCode' => $r['paint_code'],
            'brand' => $r['brand'], 'archived' => (bool)$r['archived'],
            'used' => round((float)$r['used'], 3), 'added' => round((float)$r['added'], 3), 'count' => (int)$r['n'],
        ], $stmt->fetchAll())]);

    case 'GET options':
        requireUser();
        $out = ['surface' => [], 'finish' => [], 'brand' => [], 'location' => []];
        foreach (db()->query('SELECT kind, value FROM options ORDER BY value COLLATE NOCASE') as $r) {
            if (isset($out[$r['kind']])) {
                $out[$r['kind']][] = $r['value'];
            }
        }
        send(['options' => $out]);

    case 'POST item_archive':
        requireAdmin();
        $item = loadItem(str(body(), 'id', 64, true));
        db()->prepare('UPDATE items SET archived = 1, updated_at = ?, rev = rev + 1 WHERE id = ?')->execute([now(), $item['id']]);
        send(['ok' => true]);

    case 'GET export':
        requireAdmin();
        $items = db()->query('SELECT * FROM items WHERE archived = 0 ORDER BY name COLLATE NOCASE')->fetchAll();
        $hist = db()->prepare('SELECT date, weight, delta, note, user_name, kind FROM weighings WHERE item_id = ? ORDER BY date DESC, id DESC');
        $out = [];
        foreach ($items as $r) {
            $hist->execute([$r['id']]);
            $item = itemOut($r);
            unset($item['rev'], $item['updatedAt'], $item['lastDate']);
            $item['history'] = array_map(fn($h) => [
                'date' => $h['date'], 'weight' => (float)$h['weight'],
                'delta' => $h['delta'] === null ? null : (float)$h['delta'],
                'note' => $h['note'], 'user' => $h['user_name'], 'kind' => $h['kind'],
            ], $hist->fetchAll());
            $out[] = $item;
        }
        header('Content-Disposition: attachment; filename="evidence-barev-zaloha_' . date('Y-m-d_Hi') . '.json"');
        send(['app' => 'evidence-barev', 'format' => 1, 'exportedAt' => now(), 'count' => count($out), 'items' => $out]);

    case 'POST import':
        $user = requireAdmin();
        $list = body()['items'] ?? null;
        if (!is_array($list) || !array_is_list($list) || count($list) === 0) {
            fail('Soubor neobsahuje žádné položky.');
        }
        if (count($list) > 5000) {
            fail('Najednou lze importovat nejvýše 5000 položek.');
        }
        $pdo = db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $added = 0;
            $skipped = [];
            $seen = [];
            $exists = $pdo->prepare('SELECT 1 FROM items WHERE code = ?');
            $idExists = $pdo->prepare('SELECT 1 FROM items WHERE id = ?');
            // Bez kódu štítku se za stejnou barvu považuje shodný název + kód barvy + výrobce (ochrana před dvojím importem).
            $sameType = $pdo->prepare('SELECT code FROM items WHERE archived = 0 AND name = ? COLLATE NOCASE AND paint_code = ? COLLATE NOCASE AND brand = ? COLLATE NOCASE AND surface = ? COLLATE NOCASE AND finish = ? COLLATE NOCASE');
            $seenType = [];
            foreach ($list as $i => $x) {
                $row = is_array($x) && isset($x['row']) && is_int($x['row']) ? 'Řádek ' . $x['row'] : 'Položka č. ' . ($i + 1);
                if (!is_array($x)) {
                    fail($row . ' je neplatná.');
                }
                $name = str($x, 'name', 80, true, 'Název (' . $row . ')');
                $paint = str($x, 'paintCode', 40, false, 'Kód barvy (' . $row . ')');
                $brand = str($x, 'brand', 60, false, 'Výrobce (' . $row . ')');
                $surface = str($x, 'surface', 40, false, 'Povrch (' . $row . ')');
                $finish = str($x, 'finish', 40, false, 'Provedení (' . $row . ')');
                $location = str($x, 'location', 50, false, 'Umístění (' . $row . ')');
                $code = mb_strtoupper(str($x, 'code', 32, false, 'Kód štítku (' . $row . ')'));
                if ($code === '') {
                    $typeKey = mb_strtolower($name . "\n" . $paint . "\n" . $brand . "\n" . $surface . "\n" . $finish);
                    if (isset($seenType[$typeKey])) {
                        fail($row . ': barva „' . $name . '“ je v souboru vícekrát (' . $seenType[$typeKey] . '). Sloučte řádky do jednoho.');
                    }
                    $seenType[$typeKey] = $row;
                    $sameType->execute([$name, $paint, $brand, $surface, $finish]);
                    if ($dupCode = $sameType->fetchColumn()) {
                        $skipped[] = $name . ' (' . $dupCode . ')';
                        continue;
                    }
                    $code = newCode();
                } elseif (!preg_match(CODE_RE, $code)) {
                    fail($row . ' (' . $name . ') má neplatný kód štítku.');
                }
                if (isset($seen[$code])) {
                    fail('Kód ' . $code . ' je v souboru vícekrát.');
                }
                $seen[$code] = true;
                $exists->execute([$code]);
                if ($exists->fetchColumn()) {
                    $skipped[] = $code;
                    continue;
                }
                $id = is_string($x['id'] ?? null) && $x['id'] !== '' && mb_strlen($x['id']) <= 64 ? $x['id'] : newId();
                $idExists->execute([$id]);
                if ($idExists->fetchColumn()) {
                    $id = newId();
                }
                $swatch = is_string($x['swatch'] ?? null) && preg_match('/^#[0-9a-f]{3,8}$/i', $x['swatch']) ? $x['swatch'] : '#758a7b';
                $ts = now();
                $pdo->prepare('INSERT INTO items (id, code, name, paint_code, brand, location, weight, minimum, notes, swatch, surface, finish, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$id, $code, $name, $paint, $brand, $location,
                        num($x, 'weight', 'Hmotnost (' . $row . ')'), num($x, 'minimum', 'Minimum (' . $row . ')', 0),
                        str($x, 'notes', 300, false, 'Poznámka (' . $row . ')'), $swatch, $surface, $finish, $ts, $ts]);
                rememberOptions(['brand' => $brand, 'location' => $location, 'surface' => $surface, 'finish' => $finish]);
                $history = is_array($x['history'] ?? null) ? $x['history'] : [];
                $n = 0;
                foreach ($history as $h) {
                    if (!is_array($h) || !isset($h['date'], $h['weight']) || !is_numeric($h['weight']) || strtotime((string)$h['date']) === false) {
                        continue;
                    }
                    $delta = isset($h['delta']) && is_numeric($h['delta']) ? (float)$h['delta'] : null;
                    addWeighing($id, (float)$h['weight'], $delta, mb_substr(trim((string)($h['note'] ?? '')), 0, 300),
                        mb_substr(trim((string)($h['user'] ?? '')), 0, 40), gmdate('Y-m-d\TH:i:s\Z', strtotime((string)$h['date'])),
                        in_array($h['kind'] ?? null, ['init', 'before', 'after', 'check', 'refill', 'edit', 'void'], true) ? $h['kind'] : null);
                    $n++;
                }
                if ($n === 0) {
                    addWeighing($id, num($x, 'weight', 'Hmotnost'), null, str($x, 'importNote', 60) ?: 'Import', $user['name'], $ts, 'init');
                }
                $added++;
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        send(['added' => $added, 'skipped' => $skipped]);

    case 'GET users':
        requireAdmin();
        $rows = db()->query('SELECT id, name, role, active, created_at FROM users ORDER BY name COLLATE NOCASE')->fetchAll();
        send(['users' => array_map(fn($u) => ['id' => (int)$u['id'], 'name' => $u['name'], 'role' => $u['role'], 'active' => (bool)$u['active']], $rows)]);

    case 'POST user_save':
        $me = requireAdmin();
        $b = body();
        $id = (int)($b['id'] ?? 0);
        $name = str($b, 'name', 40, true, 'Jméno');
        $role = ($b['role'] ?? '') === 'admin' ? 'admin' : 'user';
        $active = !empty($b['active']) ? 1 : 0;
        $pin = (string)($b['pin'] ?? '');
        $pdo = db();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $dup = $pdo->prepare('SELECT 1 FROM users WHERE name = ? AND id <> ?');
            $dup->execute([$name, $id]);
            if ($dup->fetchColumn()) {
                fail('Uživatel se jménem ' . $name . ' už existuje.', 409);
            }
            if ($id) {
                $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
                $stmt->execute([$id]);
                $prev = $stmt->fetch() ?: fail('Uživatel nebyl nalezen.', 404);
                if ($prev['role'] === 'admin' && $prev['active'] && ($role !== 'admin' || !$active)) {
                    $admins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND active = 1")->fetchColumn();
                    if ($admins <= 1) {
                        fail('Musí zůstat alespoň jeden aktivní správce.');
                    }
                }
                $pdo->prepare('UPDATE users SET name = ?, role = ?, active = ? WHERE id = ?')->execute([$name, $role, $active, $id]);
                if ($pin !== '') {
                    $pdo->prepare('UPDATE users SET pin_hash = ? WHERE id = ?')->execute([password_hash(validPin($pin), PASSWORD_DEFAULT), $id]);
                    $pdo->prepare('DELETE FROM login_failures WHERE name = ? COLLATE NOCASE OR name = ? COLLATE NOCASE')->execute([$prev['name'], $name]);
                }
                if ($pin !== '' || !$active || $role !== $prev['role']) {
                    $pdo->prepare('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?')
                        ->execute([$id, tokenHash((string)($_COOKIE[COOKIE] ?? ''))]);
                }
            } else {
                $pdo->prepare('INSERT INTO users (name, pin_hash, role, active, created_at) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$name, password_hash(validPin($pin), PASSWORD_DEFAULT), $role, $active, now()]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
        send(['ok' => true]);

    default:
        fail('Neznámá akce.', 404);
}
