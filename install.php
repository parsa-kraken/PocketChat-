<?php
declare(strict_types=1);
require_once __DIR__ . '/system.php';
if (!headers_sent()) header('Content-Type: text/html; charset=UTF-8');
start_session();

$requirements = [
    'PHP 8.1 or newer' => version_compare(PHP_VERSION, '8.1.0', '>='),
    'PDO extension' => extension_loaded('PDO'),
    'PDO_SQLite extension' => extension_loaded('pdo_sqlite'),
    'Fileinfo extension' => extension_loaded('fileinfo'),
    'OpenSSL extension' => extension_loaded('openssl'),
    'HTTPS enabled' => is_https(),
];
$storageError = '';
if (extension_loaded('pdo_sqlite') && is_writable(dirname(PRIVATE_DIR))) {
    try { ensure_private_storage(); }
    catch (Throwable $e) { $storageError = $e->getMessage(); }
} elseif (!is_writable(dirname(PRIVATE_DIR))) {
    $storageError = 'The folder above this website is not writable by PHP. Check the domain directory permissions in DirectAdmin.';
}
$requirements['Private release data directory writable'] = $storageError === '' && is_dir(APP_DATA_DIR) && is_writable(APP_DATA_DIR);

$alreadyOwned = false;
$existingAccountCount = 0;
if (is_file(DB_PATH) && extension_loaded('pdo_sqlite')) {
    try {
        $existingAccountCount = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $alreadyOwned = (int)db()->query("SELECT COUNT(*) FROM users WHERE role='owner'")->fetchColumn() > 0;
    } catch (Throwable $e) { $storageError = $storageError ?: 'The existing PocketChat database could not be opened. Check PDO_SQLite and private-folder permissions.'; }
}
if ($alreadyOwned) {
    http_response_code(200);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PocketChat already installed</title><body style="font:16px/1.6 system-ui;max-width:620px;margin:12vh auto;padding:24px;color:#172235"><h1>PocketChat is already installed</h1><p>This release already has an owner account. No data was changed. To start a new data set, install a newer PocketChat release package.</p><p><a href="index.html">Open PocketChat</a></p><p><strong>Security:</strong> Delete <code>install.php</code> from your DirectAdmin File Manager now.</p></body></html>';
    exit;
}
if (!$alreadyOwned && $existingAccountCount > 0) {
    http_response_code(200);
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>بازیابی مالک PocketChat</title><body style="font:16px/1.9 system-ui;max-width:680px;margin:10vh auto;padding:24px;color:#172235;background:#f3f6fb"><main style="background:#fff;border:1px solid #e1e7ef;border-radius:22px;padding:28px;box-shadow:0 16px 40px #18304a12"><h1>حساب‌های قبلی پیدا شدند</h1><p>در داده‌های همین نسخه ' . $existingAccountCount . ' حساب وجود دارد اما مالک ثبت نشده است. برای جلوگیری از ساخت مالک ناخواسته، ثبت‌نام تازه در این پایگاه‌داده غیرفعال است.</p><p>این وضعیت معمولاً به نصب ناقص همین نسخه اشاره دارد. برای شروع از داده کاملاً تازه، بسته نسخه جدیدتر PocketChat را نصب کن؛ هر نسخه جدید از فضای داده مستقل استفاده می‌کند و رمز نسخه قبلی را مطالبه نمی‌کند.</p><p><a style="display:inline-block;background:#347fe8;color:white;text-decoration:none;padding:11px 18px;border-radius:12px" href="index.html">رفتن به صفحه ورود</a></p><p style="color:#65758a;font-size:13px">اطلاعات نسخه‌های قبلی در فضای خصوصی جداگانه باقی می‌ماند و این نسخه از آن‌ها استفاده نمی‌کند.</p><p style="font-size:13px">پس از بررسی، فایل <b>install.php</b> را حذف کنید.</p></main></body></html>';
    exit;
}

$error = '';
$token = csrf_token();
$canInstall = $requirements['PHP 8.1 or newer'] && $requirements['PDO extension'] && $requirements['PDO_SQLite extension'] && $requirements['Fileinfo extension'] && $requirements['OpenSSL extension'] && $requirements['Private release data directory writable'] && $storageError === '';
if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    try {
        if (!$canInstall) throw new RuntimeException('Fix the requirements shown below before installing.');
        if (!is_https()) throw new RuntimeException('HTTPS is required before creating the owner account. Enable the free SSL certificate in DirectAdmin first.');
        if (!hash_equals($token, (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('The setup token expired. Reload this page and try again.');
        $username = strtolower(trim((string)($_POST['username'] ?? '')));
        $display = trim((string)($_POST['display_name'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        if (!preg_match('/^[a-zA-Z0-9_]{3,24}$/', $username)) throw new RuntimeException('Username must be 3-24 letters, numbers or underscores.');
        if (mb_strlen($display) < 2 || mb_strlen($display) > 60 || mb_strlen($password) < 12 || mb_strlen($password) > 200) throw new RuntimeException('Display name must be 2-60 characters and password 12-200 characters.');
        init_schema();
        if ((int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) throw new RuntimeException('Accounts already exist in this database. The installer will not overwrite them.');
        $stmt = db()->prepare("INSERT INTO users(public_id,username,display_name,password_hash,role,status) VALUES(?,?,?,?, 'owner','approved')");
        $stmt->execute(['PC-' . strtoupper(bin2hex(random_bytes(5))), $username, $display, hash_password_value($password)]);
        app_encryption_key();
        set_setting('privacy_policy_version', '1');
        set_setting('installed_version', APP_VERSION);
        header('Location: index.html?installed=1');
        exit;
    } catch (Throwable $e) { $error = $e->getMessage(); }
}
function state(bool $ok): string { return $ok ? '<span class="ok">Ready</span>' : '<span class="bad">Required</span>'; }
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>PocketChat · Setup</title>
<style>
:root{color-scheme:light}*{box-sizing:border-box}body{font:15px/1.55 system-ui,-apple-system,Segoe UI,sans-serif;background:#f1f5fa;color:#172235;display:grid;place-items:center;min-height:100vh;margin:0;padding:24px}.card{width:min(560px,100%);background:#fff;border:1px solid #dce5ef;border-radius:22px;padding:30px;box-shadow:0 16px 48px #18304a12}.brand{display:flex;align-items:center;gap:12px}.brand img{width:42px;height:42px;border-radius:12px}.brand h1{font-size:23px;margin:0}.muted{color:#66758a}.checks{margin:22px 0;padding:14px 16px;background:#f7f9fc;border-radius:14px}.check{display:flex;justify-content:space-between;gap:12px;padding:6px 0;border-bottom:1px solid #e8edf4}.check:last-child{border:0}.ok{color:#15803d;font-weight:650}.bad{color:#b45309;font-weight:650}.warning,.error{padding:12px 14px;border-radius:12px;margin:14px 0}.warning{background:#fff7e6;color:#875900}.error{background:#fff1f0;color:#a52218}label{display:block;font-weight:600;margin:12px 0 5px}input{width:100%;padding:13px;border:1px solid #ced8e5;border-radius:11px;font:inherit}button{width:100%;border:0;background:#287fe4;color:#fff;padding:14px;border-radius:11px;font:inherit;font-weight:700;margin-top:18px;cursor:pointer}button:disabled{opacity:.45;cursor:not-allowed}.note{font-size:13px;color:#68778a;margin-top:16px}.okbox{background:#edf8f1;color:#17653b;padding:12px;border-radius:12px}
</style>
</head>
<body>
<main class="card">
  <div class="brand"><img src="assets/logo.webp" alt=""><div><h1>PocketChat setup</h1><div class="muted">Fresh release setup · No Composer, Node.js or MySQL</div></div></div>
  <p class="muted">Create the first account for this release. It becomes the owner and can approve new users and appoint administrators.</p>
  <div class="okbox">این نسخه با داده‌های مستقل نصب می‌شود؛ کاربران و رمزهای نسخه قبلی استفاده نمی‌شوند. ثبت‌نام اول مالک جدید را می‌سازد.</div>
  <div class="checks">
    <?php foreach ($requirements as $label => $ok): ?><div class="check"><span><?=htmlspecialchars($label, ENT_QUOTES, 'UTF-8')?></span><?=state((bool)$ok)?></div><?php endforeach; ?>
  </div>
  <?php if (!$requirements['HTTPS enabled']): ?><div class="warning">Enable the free SSL certificate first: DirectAdmin → Account Manager → SSL Certificates → Let's Encrypt. Sign-in and registration are blocked over plain HTTP.</div><?php endif; ?>
  <?php if ($storageError): ?><div class="error"><?=htmlspecialchars($storageError, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>
  <?php if ($error): ?><div class="error"><?=htmlspecialchars($error, ENT_QUOTES, 'UTF-8')?></div><?php endif; ?>
  <form method="post" autocomplete="off">
    <input type="hidden" name="csrf" value="<?=htmlspecialchars($token, ENT_QUOTES, 'UTF-8')?>">
    <label for="display_name">Display name</label><input id="display_name" name="display_name" maxlength="60" required>
    <label for="username">Username</label><input id="username" name="username" minlength="3" maxlength="24" pattern="[A-Za-z0-9_]+" required>
    <label for="password">Password (12+ characters)</label><input id="password" type="password" name="password" minlength="12" maxlength="200" autocomplete="new-password" required>
    <button type="submit" <?=!$canInstall?'disabled':''?>>Create owner account</button>
  </form>
  <div class="note">Database and uploaded files are stored in a private folder outside the website's public directory. Existing PocketChat data is migrated there automatically during an update. Keep this page until setup succeeds, then delete <b>install.php</b>.</div>
</main>
</body></html>
