<?php
declare(strict_types=1);

/**
 * Mailqivo standalone public 1x1 open-tracking pixel collector & event feed.
 * Zero external dependencies: PHP 8+ with PDO SQLite.
 *
 * Configuration:
 *   1. Environment variables: TRACKING_SHARED_SECRET (required, >= 32 bytes),
 *      TRACKING_DB_PATH (optional, defaults to __DIR__/data/tracking.sqlite),
 *      TRACKING_TRUST_PROXY (optional, "1" to read first X-Forwarded-For IP).
 *   2. Or an adjacent config.php returning:
 *      ['secret' => '...', 'db_path' => '...', 'trust_proxy' => false]
 */

$configFile = __DIR__ . '/config.php';
$fileConfig = is_file($configFile) ? (require $configFile) : [];
if (!is_array($fileConfig)) {
    $fileConfig = [];
}

$secret = (string) (getenv('TRACKING_SHARED_SECRET') ?: ($fileConfig['secret'] ?? ''));
$dbPath = (string) (getenv('TRACKING_DB_PATH') ?: ($fileConfig['db_path'] ?? (__DIR__ . '/data/tracking.sqlite')));
$trustProxyEnv = getenv('TRACKING_TRUST_PROXY');
$trustProxy = $trustProxyEnv !== false
    ? $trustProxyEnv === '1'
    : !empty($fileConfig['trust_proxy']);

function base64UrlDecode(string $input): ?string
{
    $remainder = strlen($input) % 4;
    if ($remainder !== 0) {
        $input .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode(strtr($input, '-_', '+/'), true);
    return $decoded === false ? null : $decoded;
}

function base64UrlEncode(string $binary): string
{
    return rtrim(strtr(base64_encode($binary), '+/', '-_'), '=');
}

function readAuthorizationHeader(): string
{
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        return (string) $_SERVER['HTTP_AUTHORIZATION'];
    }
    if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        return (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                return (string) $value;
            }
        }
    }
    return '';
}

function openDatabase(string $dbPath): PDO
{
    $dir = dirname($dbPath);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA busy_timeout = 3000;');
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS open_events (
            seq INTEGER PRIMARY KEY AUTOINCREMENT,
            tracking_id TEXT NOT NULL,
            ts TEXT NOT NULL,
            ip TEXT,
            ua TEXT NOT NULL DEFAULT ""
        )'
    );
    return $pdo;
}

function outputGif(): void
{
    static $gif = null;
    if ($gif === null) {
        $gif = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==', true);
    }
    http_response_code(200);
    header('Content-Type: image/gif');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
    header('Content-Length: ' . strlen((string) $gif));
    echo $gif;
}

function clientIp(bool $trustProxy): ?string
{
    $candidates = [];
    if ($trustProxy && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']);
        if (!empty($parts[0])) {
            $candidates[] = trim($parts[0]);
        }
    }
    if (!empty($_SERVER['REMOTE_ADDR'])) {
        $candidates[] = trim((string) $_SERVER['REMOTE_ADDR']);
    }
    foreach ($candidates as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }
    }
    return null;
}

if (isset($_GET['events']) && (string) $_GET['events'] === '1') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if (strlen($secret) < 32) {
        http_response_code(500);
        echo json_encode(['error' => 'TRACKING_SHARED_SECRET is not configured']);
        exit;
    }

    $auth = readAuthorizationHeader();
    if (!preg_match('/^Bearer\s+(.+)$/i', $auth, $matches) || !hash_equals($secret, trim($matches[1]))) {
        http_response_code(401);
        echo json_encode(['error' => 'Unauthorized']);
        exit;
    }

    $after = isset($_GET['after']) ? (int) $_GET['after'] : 0;
    if ($after < 0) {
        $after = 0;
    }

    try {
        $pdo = openDatabase($dbPath);
        // The identifier belongs to this SQLite database and survives collector redeployments.
        $pdo->exec('CREATE TABLE IF NOT EXISTS feed_identity (singleton INTEGER PRIMARY KEY CHECK (singleton = 1), id TEXT NOT NULL)');
        $feedId = $pdo->query('SELECT id FROM feed_identity WHERE singleton = 1')->fetchColumn();
        if ($feedId === false) {
            $pdo->exec("INSERT OR IGNORE INTO feed_identity VALUES (1, lower(hex(randomblob(16))))");
            $feedId = $pdo->query('SELECT id FROM feed_identity WHERE singleton = 1')->fetchColumn();
        }
        $stmt = $pdo->prepare(
            'SELECT seq, tracking_id AS id, ts, ip, ua
             FROM open_events
             WHERE seq > :after
             ORDER BY seq ASC
             LIMIT 100'
        );
        $stmt->bindValue(':after', $after, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        $events = [];
        foreach ($rows as $row) {
            $item = [
                'seq' => (int) $row['seq'],
                'id' => (string) $row['id'],
                'ts' => (string) $row['ts'],
                'ua' => (string) $row['ua'],
            ];
            if ($row['ip'] !== null && $row['ip'] !== '') {
                $item['ip'] = (string) $row['ip'];
            }
            $events[] = $item;
        }
        http_response_code(200);
        echo json_encode(['feed_id' => $feedId, 'events' => $events], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Failed to read events']);
    }
    exit;
}

// Pixel request: always return 1x1 transparent GIF even if token is absent/invalid.
$token = isset($_GET['t']) ? (string) $_GET['t'] : '';
if ($token !== '' && strlen($secret) >= 32) {
    $parts = explode('.', $token, 2);
    if (count($parts) === 2) {
        [$payloadB64, $sigB64] = $parts;
        $expectedSig = base64UrlEncode(hash_hmac('sha256', $payloadB64, $secret, true));
        if (hash_equals($expectedSig, $sigB64)) {
            $decodedJson = base64UrlDecode($payloadB64);
            $payload = $decodedJson !== null ? json_decode($decodedJson, true) : null;
            $uuidPattern = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i';
            if (
                is_array($payload)
                && ($payload['v'] ?? null) === 1
                && isset($payload['id'])
                && is_string($payload['id'])
                && preg_match($uuidPattern, $payload['id']) === 1
            ) {
                try {
                    $pdo = openDatabase($dbPath);
                    $stmt = $pdo->prepare(
                        'INSERT INTO open_events (tracking_id, ts, ip, ua)
                         VALUES (:id, :ts, :ip, :ua)'
                    );
                    $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1024);
                    $stmt->execute([
                        ':id' => strtolower($payload['id']),
                        ':ts' => gmdate('Y-m-d\TH:i:s\Z'),
                        ':ip' => clientIp($trustProxy),
                        ':ua' => $ua,
                    ]);
                } catch (Throwable $e) {
                    error_log('Mailqivo could not persist an open tracking event.');
                }
            }
        }
    }
}

outputGif();
