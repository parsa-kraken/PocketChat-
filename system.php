<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

// Keep the app compatible with shared hosts where mbstring is not enabled.
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $value, ?string $encoding = null): int {
        $count = preg_match_all('/./us', $value, $matches);
        return $count === false ? strlen($value) : $count;
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr(string $value, int $start, ?int $length = null, ?string $encoding = null): string {
        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) return $length === null ? substr($value, $start) : substr($value, $start, $length);
        return implode('', array_slice($chars, $start, $length));
    }
}

function is_https(): bool {
    // Direct Apache/LiteSpeed/PHP-FPM indicators. Do not treat HTTPS=0 as secure.
    $https = strtolower(trim((string)($_SERVER['HTTPS'] ?? '')));
    if (in_array($https, ['on', '1', 'true', 'https'], true)) return true;
    if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) return true;
    if (strtolower(trim((string)($_SERVER['REQUEST_SCHEME'] ?? ''))) === 'https') return true;

    $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $hostHeader = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    $host = trim(explode(':', $hostHeader)[0], '[]');
    // Browsers treat explicit localhost origins as secure contexts. A loopback
    // REMOTE_ADDR alone is not proof of HTTPS because reverse proxies also use it.
    if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)
        && in_array($remote, ['127.0.0.1', '::1'], true)) return true;

    // Only trust forwarded headers when the connecting peer is a configured
    // proxy or a private/loopback address (typical local hosting proxy). Public
    // clients cannot enable the HTTPS bypass by sending X-Forwarded-Proto.
    $trustedProxy = ($remote !== '' && in_array($remote, TRUSTED_PROXY_IPS, true));
    if (!$trustedProxy && $remote !== '' && filter_var($remote, FILTER_VALIDATE_IP)) {
        $trustedProxy = filter_var($remote, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }
    if ($trustedProxy) {
        $forwarded = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0] ?? ''));
        if ($forwarded === 'https') return true;
        $forwardedSsl = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '')));
        if (in_array($forwardedSsl, ['on', '1', 'true'], true)) return true;
        $frontEndHttps = strtolower(trim((string)($_SERVER['HTTP_FRONT_END_HTTPS'] ?? '')));
        if (in_array($frontEndHttps, ['on', '1', 'true'], true)) return true;
        $forwardedHeader = strtolower((string)($_SERVER['HTTP_FORWARDED'] ?? ''));
        if (preg_match('/(?:^|[,;\s])proto=https(?:$|[,;\s])/', $forwardedHeader)) return true;
    }
    return false;
}

function send_security_headers(): void {
    if (headers_sent()) return;
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; object-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
    header('Cross-Origin-Opener-Policy: same-origin');
    if (is_https()) header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
send_security_headers();

/**
 * Prepare a clean, version-isolated private data directory.
 *
 * Each distributed release points to its own APP_DATA_GENERATION. This is an
 * intentional fresh-install policy requested for this deployment: new code
 * never silently reuses an older release's accounts, messages, uploads or key.
 * Previous release directories are left private and untouched; they are not
 * backed up, migrated, copied or opened by this release.
 */
function ensure_private_storage(): void {
    static $done = false;
    if ($done) return;

    $publicRoot = realpath($_SERVER['DOCUMENT_ROOT'] ?? __DIR__) ?: (realpath(__DIR__) ?: __DIR__);
    $privateCandidate = PRIVATE_DIR;
    $parent = dirname($privateCandidate);
    if (!is_dir($parent) || !is_writable($parent)) {
        throw new RuntimeException('PocketChat needs write access to the directory above this website so it can create a private data folder. Check the domain directory permissions in DirectAdmin.');
    }
    if (!is_dir($privateCandidate) && !@mkdir($privateCandidate, 0700, true)) {
        throw new RuntimeException('Cannot create PocketChat private data folder. Check the directory permissions in DirectAdmin.');
    }
    @chmod($privateCandidate, 0700);
    $privateReal = realpath($privateCandidate) ?: $privateCandidate;
    $publicPrefix = rtrim($publicRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (str_starts_with($privateReal . DIRECTORY_SEPARATOR, $publicPrefix)) {
        throw new RuntimeException('Private data folder must be outside the public web root.');
    }

    // APP_DATA_DIR is release-specific. Never copy/migrate the old chat.sqlite
    // or uploads folder into it: that would reintroduce the old password/login.
    if (!is_dir(APP_DATA_DIR) && !@mkdir(APP_DATA_DIR, 0700, true)) {
        throw new RuntimeException('Cannot create this release private data folder. Check DirectAdmin folder permissions.');
    }
    @chmod(APP_DATA_DIR, 0700);

    $dataReal = realpath(APP_DATA_DIR) ?: APP_DATA_DIR;
    if (!str_starts_with($dataReal . DIRECTORY_SEPARATOR, $privateReal . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('PocketChat release data folder must remain inside the private data directory.');
    }
    if (str_starts_with($dataReal . DIRECTORY_SEPARATOR, $publicPrefix)) {
        throw new RuntimeException('PocketChat release data folder must be outside the public web root.');
    }

    if (!is_dir(UPLOAD_DIR) && !@mkdir(UPLOAD_DIR, 0700, true)) {
        throw new RuntimeException('Cannot create the release uploads directory. Check DirectAdmin folder permissions.');
    }
    @chmod(UPLOAD_DIR, 0700);

    $done = true;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    if (!extension_loaded('pdo_sqlite')) {
        http_response_code(500);
        exit('PDO_SQLite is not enabled on this hosting account. Enable it in DirectAdmin PHP Settings.');
    }
    ensure_private_storage();
    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    if (is_file(DB_PATH)) @chmod(DB_PATH, 0600);
    return $pdo;
}

function installed(): bool {
    try {
        ensure_private_storage();
        if (!is_file(DB_PATH)) return false;
        return (int)db()->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn() > 0;
    } catch (Throwable $e) { return false; }
}

function start_session(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.gc_maxlifetime', (string)SESSION_IDLE_SECONDS);
    ini_set('session.cache_limiter', 'nocache');
    session_name(SESSION_NAME . '_' . str_replace('.', '_', APP_VERSION));
    session_set_cookie_params([
        'lifetime' => 0,
        'httponly' => true,
        'secure' => is_https(),
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

function json_out(array $data, int $status=200): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function body(): array {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    return is_array($data) ? $data : $_POST;
}

function csrf_token(): string {
    start_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function require_csrf(): void {
    start_session();
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!$token || !hash_equals($_SESSION['csrf'] ?? '', $token)) json_out(['error'=>'Invalid CSRF token. Refresh the page and try again.'], 419);
}

function current_ip(): string {
    // REMOTE_ADDR is intentionally used instead of user-controlled forwarding headers.
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
}

function ip_is_banned(?string $ip=null): bool {
    $ip = $ip ?? current_ip();
    if ($ip === '') return false;
    $q = db()->prepare('SELECT 1 FROM ip_bans WHERE ip=? LIMIT 1');
    $q->execute([$ip]);
    return (bool)$q->fetchColumn();
}

function session_hash(): string {
    start_session();
    return hash('sha256', session_id());
}

function register_user_session(int $userId): void {
    $hash = session_hash();
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 240);
    $ip = current_ip();
    db()->prepare('INSERT INTO user_sessions(user_id,session_hash,user_agent,ip,created_at,last_activity_at,expires_at) VALUES(?,?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,datetime(\'now\', ?))')
        ->execute([$userId,$hash,$ua,$ip,'+' . SESSION_ABSOLUTE_SECONDS . ' seconds']);
    $_SESSION['uid'] = $userId;
    $_SESSION['_session_hash'] = $hash;
    $_SESSION['_session_touch'] = time();
}

/**
 * Safely recover the initial owner on older installations where the first
 * signup was incorrectly left in the pending state. Only the oldest account
 * may claim ownership, only when no owner currently exists, and only after
 * that account has proved its password in the login flow.
 */
function promote_first_registered_user_to_owner(int $userId): bool {
    $pdo = db();
    $transactionStarted = false;
    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $transactionStarted = true;

        $ownerCount = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='owner'")->fetchColumn();
        if ($ownerCount > 0) {
            $pdo->exec('COMMIT');
            $transactionStarted = false;
            return false;
        }

        $first = $pdo->query('SELECT id, status FROM users ORDER BY id ASC LIMIT 1')->fetch();
        if (!$first || (int)$first['id'] !== $userId || !in_array($first['status'], ['pending','approved'], true)) {
            $pdo->exec('ROLLBACK');
            $transactionStarted = false;
            return false;
        }

        $update = $pdo->prepare("UPDATE users SET role='owner', status='approved' WHERE id=? AND status IN ('pending','approved') AND role<>'owner'");
        $update->execute([$userId]);
        $promoted = $update->rowCount() === 1;
        $pdo->exec('COMMIT');
        $transactionStarted = false;
        return $promoted;
    } catch (Throwable $e) {
        if ($transactionStarted) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {}
        }
        return false;
    }
}

function revoke_current_session(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) start_session();
    $hash = $_SESSION['_session_hash'] ?? session_hash();
    if (!empty($_SESSION['uid'])) {
        db()->prepare('UPDATE user_sessions SET revoked_at=CURRENT_TIMESTAMP WHERE session_hash=? AND user_id=? AND revoked_at IS NULL')
            ->execute([$hash,(int)$_SESSION['uid']]);
    }
}

function current_user(): ?array {
    start_session();
    if (empty($_SESSION['uid'])) return null;
    if (ip_is_banned()) { revoke_current_session(); unset($_SESSION['uid']); return null; }
    $hash = $_SESSION['_session_hash'] ?? session_hash();
    $s = db()->prepare("SELECT id,user_id,last_activity_at,expires_at,revoked_at FROM user_sessions WHERE session_hash=? AND user_id=? LIMIT 1");
    $s->execute([$hash,(int)$_SESSION['uid']]);
    $session = $s->fetch();
    if (!$session || $session['revoked_at'] !== null || strtotime($session['expires_at']) < time() || strtotime($session['last_activity_at']) < time() - SESSION_IDLE_SECONDS) {
        if ($session) db()->prepare('UPDATE user_sessions SET revoked_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$session['id']]);
        unset($_SESSION['uid'], $_SESSION['_session_hash']);
        return null;
    }
    if (time() - (int)($_SESSION['_session_touch'] ?? 0) >= 300) {
        db()->prepare('UPDATE user_sessions SET last_activity_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$session['id']]);
        $_SESSION['_session_touch'] = time();
    }
    $q = db()->prepare("SELECT id,public_id,username,display_name,bio,role,status,avatar,created_at,last_seen,totp_enabled,read_receipts,notifications_enabled,notification_preview,avatar_visibility,last_seen_visibility,bio_visibility FROM users WHERE id=?");
    $q->execute([$_SESSION['uid']]);
    $u = $q->fetch();
    if (!$u || $u['status'] !== 'approved') return null;
    return $u;
}

function require_user(): array {
    $u = current_user();
    if (!$u) json_out(['error'=>'Authentication required or this session has expired. Please sign in again.'], 401);
    return $u;
}

function require_admin(): array {
    $u = require_user();
    if (!in_array($u['role'], ['owner','admin'], true)) json_out(['error'=>'Administrator access required.'], 403);
    return $u;
}

function require_owner(): array {
    $u = require_user();
    if ($u['role'] !== 'owner') json_out(['error'=>'Only the owner can perform this action.'], 403);
    return $u;
}

function setting(string $key, string $default=''): string {
    $q = db()->prepare('SELECT value FROM app_settings WHERE key=?');
    $q->execute([$key]);
    $v = $q->fetchColumn();
    return $v === false ? $default : (string)$v;
}

function set_setting(string $key, string $value): void {
    $q = db()->prepare('INSERT INTO app_settings(key,value) VALUES(?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value');
    $q->execute([$key,$value]);
}

function ensure_column(string $table, string $column, string $definition): bool {
    $allowedTables = ['users','conversations','conversation_members','messages'];
    if (!in_array($table,$allowedTables,true) || !preg_match('/^[a-zA-Z0-9_]+$/',$column)) throw new RuntimeException('Invalid migration field.');
    $cols = db()->query('PRAGMA table_info(' . $table . ')')->fetchAll();
    foreach ($cols as $col) if ($col['name'] === $column) return false;
    db()->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
    return true;
}

function init_schema(): void {
    static $initialized = false;
    if ($initialized) return;
    $sql = [
    "CREATE TABLE IF NOT EXISTS users (
      id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT UNIQUE NOT NULL,
      username TEXT UNIQUE NOT NULL, display_name TEXT NOT NULL,
      password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'user',
      status TEXT NOT NULL DEFAULT 'pending', avatar TEXT,
      bio TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, last_seen TEXT,
      totp_secret TEXT, totp_enabled INTEGER NOT NULL DEFAULT 0,
      read_receipts INTEGER NOT NULL DEFAULT 1,
      notifications_enabled INTEGER NOT NULL DEFAULT 1,
      notification_preview INTEGER NOT NULL DEFAULT 0,
      avatar_visibility TEXT NOT NULL DEFAULT 'everyone',
      last_seen_visibility TEXT NOT NULL DEFAULT 'contacts',
      bio_visibility TEXT NOT NULL DEFAULT 'everyone'
    )",
    "CREATE TABLE IF NOT EXISTS conversations (
      id INTEGER PRIMARY KEY AUTOINCREMENT, type TEXT NOT NULL CHECK(type IN ('direct','group','channel')),
      title TEXT, description TEXT NOT NULL DEFAULT '', avatar TEXT, owner_id INTEGER NOT NULL,
      disappearing_seconds INTEGER NOT NULL DEFAULT 0,
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(owner_id) REFERENCES users(id)
    )",
    "CREATE TABLE IF NOT EXISTS conversation_members (
      conversation_id INTEGER NOT NULL, user_id INTEGER NOT NULL,
      role TEXT NOT NULL DEFAULT 'member', joined_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      last_read_message_id INTEGER NOT NULL DEFAULT 0,
      PRIMARY KEY(conversation_id,user_id),
      FOREIGN KEY(conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS messages (
      id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER NOT NULL,
      sender_id INTEGER NOT NULL, body TEXT NOT NULL DEFAULT '', attachment_name TEXT,
      attachment_path TEXT, attachment_mime TEXT, attachment_size INTEGER,
      client_nonce TEXT, reply_to_id INTEGER, edited_at TEXT, is_deleted INTEGER NOT NULL DEFAULT 0,
      expires_at TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
      FOREIGN KEY(sender_id) REFERENCES users(id),
      FOREIGN KEY(reply_to_id) REFERENCES messages(id) ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS login_events (
      id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, username TEXT NOT NULL,
      success INTEGER NOT NULL, ip TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS app_settings (key TEXT PRIMARY KEY, value TEXT NOT NULL)",
    "CREATE TABLE IF NOT EXISTS notifications (
      id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, type TEXT NOT NULL,
      title TEXT NOT NULL, body TEXT NOT NULL DEFAULT '', payload TEXT NOT NULL DEFAULT '{}',
      is_read INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS contacts (
      user_id INTEGER NOT NULL, contact_id INTEGER NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY(user_id,contact_id),
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY(contact_id) REFERENCES users(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS user_blocks (
      user_id INTEGER NOT NULL, blocked_user_id INTEGER NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY(user_id,blocked_user_id),
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY(blocked_user_id) REFERENCES users(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS muted_conversations (
      user_id INTEGER NOT NULL, conversation_id INTEGER NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY(user_id,conversation_id),
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY(conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS folders (
      id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL,
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS conversation_folders (
      user_id INTEGER NOT NULL, conversation_id INTEGER NOT NULL, folder_id INTEGER NOT NULL,
      PRIMARY KEY(user_id,conversation_id),
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY(conversation_id) REFERENCES conversations(id) ON DELETE CASCADE,
      FOREIGN KEY(folder_id) REFERENCES folders(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS ip_bans (
      id INTEGER PRIMARY KEY AUTOINCREMENT, ip TEXT NOT NULL UNIQUE, reason TEXT NOT NULL DEFAULT '',
      banned_by INTEGER, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(banned_by) REFERENCES users(id) ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS user_sessions (
      id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, session_hash TEXT NOT NULL UNIQUE,
      user_agent TEXT NOT NULL DEFAULT '', ip TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      last_activity_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, expires_at TEXT NOT NULL, revoked_at TEXT,
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS auth_attempts (
      id INTEGER PRIMARY KEY AUTOINCREMENT, action TEXT NOT NULL, ip_hash TEXT NOT NULL,
      subject_hash TEXT NOT NULL, attempted_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS totp_recovery_codes (
      id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, code_hash TEXT NOT NULL,
      used_at TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS message_receipts (
      message_id INTEGER NOT NULL, user_id INTEGER NOT NULL, delivered_at TEXT, read_at TEXT,
      PRIMARY KEY(message_id,user_id),
      FOREIGN KEY(message_id) REFERENCES messages(id) ON DELETE CASCADE,
      FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS conversation_events (
      id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER NOT NULL,
      event_type TEXT NOT NULL, message_id INTEGER NOT NULL,
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(conversation_id) REFERENCES conversations(id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS abuse_reports (
      id INTEGER PRIMARY KEY AUTOINCREMENT, reporter_id INTEGER NOT NULL, target_user_id INTEGER,
      message_id INTEGER, reason TEXT NOT NULL, details TEXT NOT NULL DEFAULT '',
      status TEXT NOT NULL DEFAULT 'open', handled_by INTEGER,
      created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, resolved_at TEXT,
      FOREIGN KEY(reporter_id) REFERENCES users(id) ON DELETE CASCADE,
      FOREIGN KEY(target_user_id) REFERENCES users(id) ON DELETE SET NULL,
      FOREIGN KEY(handled_by) REFERENCES users(id) ON DELETE SET NULL
    )",
    "CREATE INDEX IF NOT EXISTS idx_messages_conv_id ON messages(conversation_id,id)",
    "CREATE INDEX IF NOT EXISTS idx_users_status ON users(status)",
    "CREATE INDEX IF NOT EXISTS idx_notifications_user_id ON notifications(user_id,id)",
    "CREATE INDEX IF NOT EXISTS idx_members_user ON conversation_members(user_id,conversation_id)",
    "CREATE INDEX IF NOT EXISTS idx_sessions_user ON user_sessions(user_id,revoked_at)",
    "CREATE INDEX IF NOT EXISTS idx_auth_attempts ON auth_attempts(action,ip_hash,subject_hash,attempted_at)",
    "CREATE INDEX IF NOT EXISTS idx_receipts_user ON message_receipts(user_id,message_id)",
    "CREATE INDEX IF NOT EXISTS idx_events_conversation ON conversation_events(conversation_id,id)",
    "CREATE INDEX IF NOT EXISTS idx_reports_status ON abuse_reports(status,created_at)"
    ];
    foreach ($sql as $s) db()->exec($s);

    // Non-destructive schema upgrades for existing PocketChat installations.
    ensure_column('users', 'bio', "TEXT NOT NULL DEFAULT ''");
    ensure_column('users', 'totp_secret', 'TEXT');
    ensure_column('users', 'totp_enabled', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column('users', 'read_receipts', 'INTEGER NOT NULL DEFAULT 1');
    ensure_column('users', 'notifications_enabled', 'INTEGER NOT NULL DEFAULT 1');
    ensure_column('users', 'notification_preview', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column('users', 'avatar_visibility', "TEXT NOT NULL DEFAULT 'everyone'");
    ensure_column('users', 'last_seen_visibility', "TEXT NOT NULL DEFAULT 'contacts'");
    ensure_column('users', 'bio_visibility', "TEXT NOT NULL DEFAULT 'everyone'");
    ensure_column('conversations', 'description', "TEXT NOT NULL DEFAULT ''");
    ensure_column('conversations', 'avatar', 'TEXT');
    ensure_column('conversations', 'disappearing_seconds', 'INTEGER NOT NULL DEFAULT 0');
    if (ensure_column('conversation_members', 'last_read_message_id', 'INTEGER NOT NULL DEFAULT 0')) {
        db()->exec('UPDATE conversation_members SET last_read_message_id = COALESCE((SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=conversation_members.conversation_id),0)');
    }
    ensure_column('messages', 'client_nonce', 'TEXT');
    ensure_column('messages', 'reply_to_id', 'INTEGER');
    ensure_column('messages', 'edited_at', 'TEXT');
    ensure_column('messages', 'is_deleted', 'INTEGER NOT NULL DEFAULT 0');
    ensure_column('messages', 'expires_at', 'TEXT');
    db()->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_messages_sender_nonce ON messages(sender_id,client_nonce) WHERE client_nonce IS NOT NULL AND client_nonce <> ''");
    set_setting('public_registration', setting('public_registration', '1'));
    // The global owner account must never remain stuck in a pending/blocked state.
    db()->exec("UPDATE users SET status='approved' WHERE role='owner' AND status<>'approved'");
    set_setting('schema_version', '7');
    $initialized = true;
}

function create_notification(int $userId, string $type, string $title, string $message, array $payload=[]): void {
    $prefs = db()->prepare('SELECT notifications_enabled,notification_preview FROM users WHERE id=?');
    $prefs->execute([$userId]);
    $p = $prefs->fetch();
    if (!$p || (int)$p['notifications_enabled'] !== 1) return;
    if ((int)$p['notification_preview'] !== 1 && $type === 'message') $message = 'New message';
    $q = db()->prepare('INSERT INTO notifications(user_id,type,title,body,payload) VALUES(?,?,?,?,?)');
    $q->execute([$userId,$type,$title,$message,json_encode($payload, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
}

function is_blocked_between(int $a, int $b): bool {
    $q = db()->prepare('SELECT 1 FROM user_blocks WHERE (user_id=? AND blocked_user_id=?) OR (user_id=? AND blocked_user_id=?) LIMIT 1');
    $q->execute([$a,$b,$b,$a]);
    return (bool)$q->fetchColumn();
}

function is_muted(int $userId, int $conversationId): bool {
    $q = db()->prepare('SELECT 1 FROM muted_conversations WHERE user_id=? AND conversation_id=?');
    $q->execute([$userId,$conversationId]);
    return (bool)$q->fetchColumn();
}

function hash_password_value(string $password): string {
    if (defined('PASSWORD_ARGON2ID')) {
        $hash = password_hash($password, PASSWORD_ARGON2ID);
        if ($hash !== false) return $hash;
    }
    return password_hash($password, PASSWORD_BCRYPT, ['cost'=>12]);
}

function rate_limit_subject(string $value): string {
    return hash('sha256', strtolower(trim($value)));
}

function auth_rate_limited(string $action, string $subject, int $limit=AUTH_RATE_MAX_ATTEMPTS): bool {
    $window = '-' . AUTH_RATE_WINDOW_SECONDS . ' seconds';
    $ipHash = hash('sha256', current_ip());
    $q = db()->prepare("SELECT COUNT(*) FROM auth_attempts WHERE action=? AND ip_hash=? AND subject_hash=? AND attempted_at >= datetime('now', ?)");
    $q->execute([$action,$ipHash,rate_limit_subject($subject),$window]);
    return (int)$q->fetchColumn() >= $limit;
}

function record_auth_attempt(string $action, string $subject): void {
    db()->prepare('INSERT INTO auth_attempts(action,ip_hash,subject_hash) VALUES(?,?,?)')
        ->execute([$action,hash('sha256',current_ip()),rate_limit_subject($subject)]);
    // Keep the rate-limit table bounded on low-cost shared hosting.
    db()->exec("DELETE FROM auth_attempts WHERE attempted_at < datetime('now','-2 days')");
}

function clear_auth_attempts(string $action, string $subject): void {
    db()->prepare('DELETE FROM auth_attempts WHERE action=? AND ip_hash=? AND subject_hash=?')
        ->execute([$action,hash('sha256',current_ip()),rate_limit_subject($subject)]);
}

function base32_encode_value(string $data): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    foreach (str_split($data) as $char) $bits .= str_pad(decbin(ord($char)),8,'0',STR_PAD_LEFT);
    $out='';
    foreach (str_split($bits,5) as $chunk) $out .= $alphabet[bindec(str_pad($chunk,5,'0'))];
    return $out;
}

function base32_decode_value(string $value): string|false {
    $value = strtoupper(preg_replace('/[^A-Z2-7]/','',$value) ?? '');
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits='';
    foreach (str_split($value) as $char) { $pos=strpos($alphabet,$char); if($pos===false)return false; $bits.=str_pad(decbin($pos),5,'0',STR_PAD_LEFT); }
    $out='';
    foreach (str_split($bits,8) as $chunk) { if(strlen($chunk)===8)$out.=chr(bindec($chunk)); }
    return $out;
}

function totp_code(string $secret, ?int $timestamp=null): string|false {
    $key=base32_decode_value($secret); if($key===false || $key==='')return false;
    $counter=(int)floor(($timestamp??time())/30);
    $binaryCounter=pack('N2',($counter>>32)&0xffffffff,$counter&0xffffffff);
    $hash=hash_hmac('sha1',$binaryCounter,$key,true); $offset=ord(substr($hash,-1))&0x0f;
    $value=((ord($hash[$offset])&0x7f)<<24)|((ord($hash[$offset+1])&0xff)<<16)|((ord($hash[$offset+2])&0xff)<<8)|(ord($hash[$offset+3])&0xff);
    return str_pad((string)($value%1000000),6,'0',STR_PAD_LEFT);
}

function verify_totp(string $secret, string $code): bool {
    $code=preg_replace('/\D/','',$code) ?? '';
    if(!preg_match('/^\d{6}$/',$code))return false;
    foreach([-30,0,30] as $drift){$expected=totp_code($secret,time()+$drift);if($expected!==false && hash_equals($expected,$code))return true;}
    return false;
}

function app_encryption_key(): string {
    ensure_private_storage();
    if (!is_file(APP_KEY_PATH)) {
        $key=random_bytes(32);
        $written=@file_put_contents(APP_KEY_PATH,$key,LOCK_EX);
        if($written!==32)throw new RuntimeException('Cannot create PocketChat private encryption key. Check private folder permissions.');
        @chmod(APP_KEY_PATH,0600);
    }
    $key=@file_get_contents(APP_KEY_PATH);
    if($key===false || strlen($key)!==32)throw new RuntimeException('PocketChat private encryption key is missing or invalid. Restore it from a backup before continuing.');
    return $key;
}

function seal_secret(string $plain): string {
    $key=app_encryption_key(); $iv=random_bytes(12); $tag='';
    $cipher=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,'PocketChat:v1');
    if($cipher===false)throw new RuntimeException('Could not protect this account secret.');
    return 'v1:' . base64_encode($iv.$tag.$cipher);
}

function open_secret(string $sealed): string|false {
    if(!str_starts_with($sealed,'v1:'))return false;
    $raw=base64_decode(substr($sealed,3),true); if($raw===false || strlen($raw)<29)return false;
    $iv=substr($raw,0,12); $tag=substr($raw,12,16); $cipher=substr($raw,28);
    return openssl_decrypt($cipher,'aes-256-gcm',app_encryption_key(),OPENSSL_RAW_DATA,$iv,$tag,'PocketChat:v1');
}

function record_message_event(int $conversationId, string $type, int $messageId): void {
    db()->prepare('INSERT INTO conversation_events(conversation_id,event_type,message_id) VALUES(?,?,?)')->execute([$conversationId,$type,$messageId]);
}

function cleanup_expired_messages(): void {
    start_session();
    $last=(int)($_SESSION['_last_expiry_cleanup']??0);
    if(time()-$last<300)return;
    $_SESSION['_last_expiry_cleanup']=time();
    $q=db()->query("SELECT id,conversation_id,attachment_path FROM messages WHERE expires_at IS NOT NULL AND expires_at<=CURRENT_TIMESTAMP ORDER BY id LIMIT 100");
    foreach($q->fetchAll() as $row){
        $mid=(int)$row['id'];
        record_message_event((int)$row['conversation_id'],'expire',$mid);
        if(!empty($row['attachment_path'])){
            $path=UPLOAD_DIR.'/'.basename((string)$row['attachment_path']);
            if(is_file($path))@unlink($path);
        }
        db()->prepare('DELETE FROM messages WHERE id=?')->execute([$mid]);
    }
}

function image_upload(string $field, string $prefix='img'): string {
    if (!isset($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) throw new RuntimeException('Choose an image first.');
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > 8 * 1024 * 1024) throw new RuntimeException('Image upload failed or exceeds 8 MB.');
    if (!is_uploaded_file($f['tmp_name'])) throw new RuntimeException('Invalid uploaded file.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $exts = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif'];
    if (!isset($exts[$mime]) || !@getimagesize($f['tmp_name'])) throw new RuntimeException('Only JPG, PNG, WEBP and GIF images are allowed.');
    ensure_private_storage();
    $name = $prefix . '_' . bin2hex(random_bytes(16)) . '.' . $exts[$mime];
    if (!move_uploaded_file($f['tmp_name'], UPLOAD_DIR . '/' . $name)) throw new RuntimeException('Cannot save image.');
    @chmod(UPLOAD_DIR . '/' . $name,0600);
    return $name;
}
