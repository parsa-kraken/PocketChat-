<?php
require_once __DIR__ . '/system.php';
start_session();
try { ensure_private_storage(); } catch (Throwable $e) { json_out(['error'=>'PocketChat private storage is not ready. Open install.php and follow its DirectAdmin permissions check.'],500); }
if (!installed()) json_out(['error'=>'Not installed. Visit install.php'], 503);
try { init_schema(); cleanup_expired_messages(); } catch (Throwable $e) { json_out(['error'=>'Database initialization failed. Check PHP SQLite support and private folder permissions.'], 500); }
$action = $_GET['action'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'GET') require_csrf();

if ($action === 'bootstrap') {
    $u = current_user();
    if ($u) db()->prepare('UPDATE users SET last_seen=CURRENT_TIMESTAMP WHERE id=?')->execute([$u['id']]);
    $userCount = (int)db()->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $publicRegistration = setting('public_registration','1') === '1';
    json_out([
        'csrf'=>csrf_token(), 'user'=>$u, 'installed'=>true,
        'public_registration'=>$publicRegistration,
        'registration_available'=>($publicRegistration || $userCount===0),
        'first_run'=>($userCount===0),
        'https'=>is_https(), 'app_version'=>APP_VERSION
    ]);
}

if ($action === 'register' && $_SERVER['REQUEST_METHOD']==='POST') {
    if (!is_https()) json_out(['error'=>'HTTPS is required before creating an account. Enable the free SSL certificate in DirectAdmin.','code'=>'HTTPS_REQUIRED','message_fa'=>'برای ثبت‌نام، ابتدا گواهی SSL را در DirectAdmin فعال کنید و سایت را با HTTPS باز کنید.'],426);
    if (ip_is_banned()) json_out(['error'=>'This network address is blocked.'], 403);
    if (auth_rate_limited('register','registration')) json_out(['error'=>'Too many registration attempts. Try again in 10 minutes.','code'=>'RATE_LIMITED','message_fa'=>'تعداد درخواست‌های ثبت‌نام زیاد است. ۱۰ دقیقه دیگر دوباره تلاش کنید.'],429);
    record_auth_attempt('register','registration');
    $d=body(); $username=strtolower(trim((string)($d['username']??''))); $name=trim((string)($d['display_name']??'')); $pass=(string)($d['password']??'');
    if (!preg_match('/^[a-z0-9_]{3,24}$/',$username) || mb_strlen($name)<2 || mb_strlen($name)>60 || mb_strlen($pass)<12 || mb_strlen($pass)>200) json_out(['error'=>'Use a 3-24 character username, a 2-60 character display name and a password of 12-200 characters.'],422);

    $pdo = db();
    $transactionStarted = false;
    try {
        // Serialize simultaneous first registrations: exactly one account can become owner.
        $pdo->exec('BEGIN IMMEDIATE');
        $transactionStarted = true;
        $existingUsers = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $isFirstUser = ($existingUsers === 0);
        if (!$isFirstUser && setting('public_registration','1') !== '1') {
            $pdo->exec('ROLLBACK');
            $transactionStarted = false;
            json_out(['error'=>'Registration is currently closed by the administrator.'],403);
        }

        $role = $isFirstUser ? 'owner' : 'user';
        $status = $isFirstUser ? 'approved' : 'pending';
        $q=$pdo->prepare('INSERT INTO users(public_id,username,display_name,password_hash,role,status) VALUES(?,?,?,?,?,?)');
        $q->execute(['PC-'.strtoupper(bin2hex(random_bytes(5))),$username,$name,hash_password_value($pass),$role,$status]);
        $newId=(int)$pdo->lastInsertId();
        $pdo->exec('COMMIT');
        $transactionStarted = false;
    } catch(Throwable $e) {
        if ($transactionStarted) { try { $pdo->exec('ROLLBACK'); } catch (Throwable $ignored) {} }
        json_out(['error'=>'Username may already be taken, or the account could not be created.'],409);
    }

    if ($isFirstUser) {
        // The first account is the service owner and can use the app immediately.
        session_regenerate_id(true);
        register_user_session($newId);
        csrf_token();
        db()->prepare('INSERT INTO login_events(user_id,username,success,ip) VALUES(?,?,1,?)')->execute([$newId,$username,current_ip()]);
        json_out(['ok'=>true,'owner_created'=>true,'message'=>'حساب مالک ساخته شد؛ ورود شما انجام شد.']);
    }

    $admins=db()->query("SELECT id FROM users WHERE status='approved' AND role IN ('owner','admin')")->fetchAll();
    foreach($admins as $a) {
        try { create_notification((int)$a['id'],'join_request','New join request',$name.' (@'.$username.') requested access.',['user_id'=>$newId]); }
        catch (Throwable $ignored) {}
    }
    json_out(['ok'=>true,'message'=>'Registration submitted. An administrator must approve your account.','message_fa'=>'درخواست عضویت ثبت شد. پس از تأیید مدیر می‌توانید وارد شوید.']);
}

if ($action === 'login' && $_SERVER['REQUEST_METHOD']==='POST') {
    if (!is_https()) json_out(['error'=>'HTTPS is required before signing in. Enable the free SSL certificate in DirectAdmin.','code'=>'HTTPS_REQUIRED','message_fa'=>'برای ورود، ابتدا گواهی SSL را در DirectAdmin فعال کنید و سایت را با HTTPS باز کنید.'],426);
    if (ip_is_banned()) json_out(['error'=>'This network address is blocked.'], 403);
    $d=body(); $loginValue=trim((string)($d['username']??'')); $username=strtolower($loginValue); $lookupId=strtoupper($loginValue);
    if ($loginValue==='' || mb_strlen($loginValue)>80) json_out(['error'=>'Enter your username or Public ID.'],422);
    if (auth_rate_limited('login',$loginValue)) json_out(['error'=>'Too many failed sign-in attempts. Try again in 10 minutes.','code'=>'RATE_LIMITED','message_fa'=>'به‌دلیل چند تلاش ناموفق، ورود موقتاً محدود شده است. ۱۰ دقیقه دیگر دوباره تلاش کنید.'],429);
    $q=db()->prepare('SELECT * FROM users WHERE username=? COLLATE NOCASE OR UPPER(public_id)=? COLLATE NOCASE ORDER BY CASE WHEN username=? COLLATE NOCASE THEN 0 ELSE 1 END,id ASC LIMIT 1'); $q->execute([$loginValue,$lookupId,$loginValue]); $u=$q->fetch();
    $ok=$u && password_verify((string)($d['password']??''), $u['password_hash']);
    if (!$ok) {
        record_auth_attempt('login',$loginValue);
        db()->prepare('INSERT INTO login_events(user_id,username,success,ip) VALUES(?,?,0,?)')->execute([$u['id']??null,$username,current_ip()]);
        json_out(['error'=>'Invalid username / ID or password.','code'=>'INVALID_CREDENTIALS','message_fa'=>'نام کاربری یا شناسه و رمز عبور صحیح نیست.'],401);
    }
    // Recover legacy installs where the original first signup was stored as pending.
    // This is safe because promotion is limited to the oldest account and only when
    // the database has no owner; password verification above has already succeeded.
    if ($u['status']!=='blocked' && $u['role']!=='owner' && (int)db()->query("SELECT COUNT(*) FROM users WHERE role='owner'")->fetchColumn()===0 && promote_first_registered_user_to_owner((int)$u['id'])) {
        $fresh=db()->prepare('SELECT * FROM users WHERE id=?');
        $fresh->execute([(int)$u['id']]);
        $u=$fresh->fetch();
    }
    if ($u['status']==='blocked') json_out(['error'=>'این حساب مسدود شده است.','code'=>'ACCOUNT_BLOCKED']);
    if ($u['status']==='pending') json_out(['error'=>'انتظار برای تایید مدیر','code'=>'PENDING_APPROVAL','message_fa'=>'انتظار برای تایید مدیر'],403);
    if ($u['status']!=='approved') json_out(['error'=>'درخواست عضویت شما تایید نشده است.','code'=>'REGISTRATION_NOT_APPROVED'],403);
    clear_auth_attempts('login',$loginValue);
    $preferredAlgorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    $preferredOptions = $preferredAlgorithm === PASSWORD_BCRYPT ? ['cost'=>12] : [];
    if (password_needs_rehash($u['password_hash'], $preferredAlgorithm, $preferredOptions)) {
        db()->prepare('UPDATE users SET password_hash=? WHERE id=?')->execute([hash_password_value((string)$d['password']),(int)$u['id']]);
    }
    if ((int)($u['totp_enabled']??0)===1) {
        session_regenerate_id(true);
        $_SESSION['_pending_2fa_uid']=(int)$u['id'];
        $_SESSION['_pending_2fa_exp']=time()+300;
        csrf_token();
        json_out(['ok'=>true,'requires_2fa'=>true,'csrf'=>csrf_token(),'message'=>'Enter the 6-digit code from your authenticator app.']);
    }
    session_regenerate_id(true);
    register_user_session((int)$u['id']);
    csrf_token();
    db()->prepare('INSERT INTO login_events(user_id,username,success,ip) VALUES(?,?,1,?)')->execute([(int)$u['id'],$username,current_ip()]);
    json_out(['ok'=>true]);
}

if ($action === 'login_2fa' && $_SERVER['REQUEST_METHOD']==='POST') {
    if (!is_https()) json_out(['error'=>'HTTPS is required for verification.','code'=>'HTTPS_REQUIRED','message_fa'=>'برای تأیید ورود، اتصال امن HTTPS لازم است.'],426);
    $uid=(int)($_SESSION['_pending_2fa_uid']??0);
    if (!$uid || (int)($_SESSION['_pending_2fa_exp']??0)<time()) { unset($_SESSION['_pending_2fa_uid'],$_SESSION['_pending_2fa_exp']); json_out(['error'=>'The verification attempt expired. Sign in again.'],401); }
    if (ip_is_banned()) json_out(['error'=>'This network address is blocked.'],403);
    if (auth_rate_limited('twofa',(string)$uid)) json_out(['error'=>'Too many verification attempts. Try again in 10 minutes.','code'=>'RATE_LIMITED','message_fa'=>'تعداد تلاش‌های تأیید زیاد است. ۱۰ دقیقه دیگر دوباره تلاش کنید.'],429);
    $d=body(); $code=preg_replace('/\s+/','',(string)($d['code']??''));
    $q=db()->prepare("SELECT id,username,password_hash,totp_secret,status FROM users WHERE id=? AND totp_enabled=1"); $q->execute([$uid]); $u=$q->fetch();
    $valid=false;
    if ($u && $u['status']==='approved' && $u['totp_secret']) {
        $secret=open_secret((string)$u['totp_secret']);
        $valid=$secret!==false && verify_totp($secret,$code);
        if (!$valid && preg_match('/^[A-Z0-9-]{8,20}$/i',$code)) {
            $codes=db()->prepare('SELECT id,code_hash FROM totp_recovery_codes WHERE user_id=? AND used_at IS NULL'); $codes->execute([$uid]);
            foreach($codes->fetchAll() as $recovery) if(password_verify(strtoupper($code),(string)$recovery['code_hash'])) {
                $consume=db()->prepare('UPDATE totp_recovery_codes SET used_at=CURRENT_TIMESTAMP WHERE id=? AND used_at IS NULL');
                $consume->execute([$recovery['id']]);
                if($consume->rowCount()===1){$valid=true;break;}
            }
        }
    }
    if (!$valid) { record_auth_attempt('twofa',(string)$uid); json_out(['error'=>'Invalid verification code.'],401); }
    clear_auth_attempts('twofa',(string)$uid);
    unset($_SESSION['_pending_2fa_uid'],$_SESSION['_pending_2fa_exp']);
    session_regenerate_id(true); register_user_session($uid); csrf_token();
    db()->prepare('INSERT INTO login_events(user_id,username,success,ip) VALUES(?,?,1,?)')->execute([$uid,$u['username'],current_ip()]);
    json_out(['ok'=>true]);
}

if ($action === 'logout' && $_SERVER['REQUEST_METHOD']==='POST') {
    revoke_current_session();
    $_SESSION=[];
    if (ini_get('session.use_cookies')) { $p=session_get_cookie_params(); setcookie(session_name(),'',time()-42000,$p['path'],$p['domain']??'',$p['secure'],$p['httponly']); }
    session_destroy(); json_out(['ok'=>true]);
}

if ($action === 'privacy_policy') {
    header('Content-Type: text/html; charset=utf-8');header('Cache-Control: public, max-age=3600');
    echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PocketChat · Privacy Notice</title><style>body{font:16px/1.9 system-ui,sans-serif;max-width:850px;margin:36px auto;padding:0 20px;color:#202b3a;background:#f5f7fb}article{background:white;border:1px solid #dfe6ef;border-radius:18px;padding:24px;margin:18px 0}h1,h2{line-height:1.5}p{margin:.5em 0 1em}.en{direction:ltr;text-align:left;border-top:1px solid #e6ebf2;padding-top:20px;margin-top:24px;color:#475569}a{color:#2679d8}</style><main><h1>اطلاعیه حریم خصوصی PocketChat</h1><article><h2>چه اطلاعاتی نگهداری می‌شود؟</h2><p>این نسخه شناسه عمومی، نام کاربری، نام نمایشی، توضیحات و تصویر پروفایل، فهرست مخاطبین انتخاب‌شده توسط کاربر، عضویت گفتگوها، متن و فراداده پیام‌ها، فایل‌های پیوست، زمان ورود، شناسه نشست و نشانی IP مورد استفاده برای ورود و مدیریت امنیتی را ذخیره می‌کند.</p><h2>محتوای پیام و رمزنگاری</h2><p>ارتباط فقط در صورت فعال بودن HTTPS در مسیر مرورگر تا سرور رمز می‌شود. محتوای پیام در این نسخه به‌صورت خوانا در پایگاه‌داده سرور ذخیره می‌شود و رمزنگاری سرتاسری (E2EE) پیاده‌سازی نشده است؛ بنابراین افراد دارای دسترسی فنی به سرور ممکن است از نظر فنی قادر به مشاهده محتوای ذخیره‌شده باشند.</p><h2>مخاطبین و اشخاص ثالث</h2><p>دفترچه تلفن دستگاه به‌صورت خودکار بارگذاری یا همگام نمی‌شود؛ هر مخاطب فقط با اقدام مستقیم کاربر به فهرست افزوده می‌شود. هسته برنامه شامل SDK تبلیغاتی یا تحلیل‌گر ثالث نیست.</p><h2>دسترسی، خروجی و حذف</h2><p>کاربر می‌تواند از بخش تنظیمات خروجی JSON اطلاعات خود را دریافت و حساب خود را حذف کند. حذف، داده‌های زندهٔ مربوط در برنامه را حذف می‌کند؛ فایل‌های بکاپی که پیش‌تر توسط مدیر هاست یا مدیر برنامه دانلود شده‌اند، ممکن است تا حذف یا پایان دوره نگهداری بکاپ باقی بمانند.</p><h2>اطلاعاتی که مدیر سرویس باید تکمیل کند</h2><p>پیش از فعال‌سازی ثبت‌نام عمومی، مالک سرویس باید مدت واقعی نگهداری داده و بکاپ، کشور و شرکت میزبان، نشانی تماس برای درخواست‌های حریم خصوصی، مبنای پردازش و قوانین قابل اعمال را در این اطلاعیه/شرایط سرویس مشخص کند. این نسخه به‌تنهایی انطباق حقوقی با GDPR یا قوانین محلی را تضمین نمی‌کند.</p><div class="en"><h2>PocketChat Privacy Notice (English)</h2><p>This release stores account identifiers, profile information, user-selected contacts, conversation membership, message content and metadata, uploaded files, login timestamps, session identifiers and IP addresses used for authentication and security moderation.</p><p>HTTPS encrypts transport only. Message content is stored in readable form in the server database; end-to-end encryption is not implemented. A person with technical access to the hosting account may therefore be able to access stored messages.</p><p>Contacts are added manually; the device address book is not uploaded or synchronized automatically. The application core includes no advertising or analytics SDK. Users can export account data as JSON and delete their account from Settings. Previously downloaded server backups may retain deleted data until those backups are removed or expire.</p><p>Before public registration, the service operator must publish the actual retention period, hosting location/provider, privacy contact, legal basis and applicable terms. This notice does not by itself certify GDPR or other legal compliance.</p></div></article><p><a href="index.html">بازگشت به PocketChat</a></p></main></html>';
    exit;
}

// Avatars are served through an authenticated endpoint; files are outside the web root.
if ($action === 'avatar') {
    $me=require_user();
    $userId=(int)($_GET['user_id']??0);$conversationId=(int)($_GET['conversation_id']??0);$file=null;
    if($userId){
        $q=db()->prepare('SELECT avatar,avatar_visibility FROM users WHERE id=?');$q->execute([$userId]);$profile=$q->fetch();$file=$profile['avatar']??null;
        if($profile && $userId!==(int)$me['id'] && $profile['avatar_visibility']!=='everyone'){
            $allowed=$profile['avatar_visibility']==='contacts';$check=db()->prepare('SELECT 1 FROM contacts WHERE user_id=? AND contact_id=?');$check->execute([$userId,(int)$me['id']]);$isContact=(bool)$check->fetchColumn();
            if(!$allowed || !$isContact){http_response_code(404);exit;}
        }
    }elseif($conversationId){
        $q=db()->prepare('SELECT c.avatar FROM conversations c JOIN conversation_members m ON m.conversation_id=c.id WHERE c.id=? AND m.user_id=?');$q->execute([$conversationId,$me['id']]);$file=$q->fetchColumn();
    }
    if(!$file||!preg_match('/^[a-zA-Z0-9_.-]+$/',(string)$file)){http_response_code(404);exit;}
    $path=UPLOAD_DIR.'/'.basename((string)$file);if(!is_file($path)){http_response_code(404);exit;}
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($path);if(!in_array($mime,['image/jpeg','image/png','image/webp','image/gif'],true)){http_response_code(404);exit;}
    header('Content-Type: '.$mime);header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Content-Length',(string)filesize($path));readfile($path);exit;
}

$me=require_user();

if ($action === 'twofa_begin' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();if(auth_rate_limited('totp_setup',(string)$me['id']))json_out(['error'=>'Too many verification attempts. Try again in 10 minutes.'],429);
    $q=db()->prepare('SELECT password_hash FROM users WHERE id=?');$q->execute([(int)$me['id']]);$pw=(string)$q->fetchColumn();if(!password_verify((string)($d['password']??''),$pw)){record_auth_attempt('totp_setup',(string)$me['id']);json_out(['error'=>'Current password is incorrect.'],403);}
    if ((int)$me['totp_enabled']===1) json_out(['error'=>'Two-step verification is already enabled.'],409);
    clear_auth_attempts('totp_setup',(string)$me['id']);
    $secret=base32_encode_value(random_bytes(20));
    $_SESSION['_pending_totp_secret']=$secret;
    $_SESSION['_pending_totp_exp']=time()+600;
    $label=rawurlencode(APP_NAME.':'.$me['username']);
    $uri='otpauth://totp/'.$label.'?secret='.$secret.'&issuer='.rawurlencode(APP_NAME).'&algorithm=SHA1&digits=6&period=30';
    json_out(['ok'=>true,'secret'=>$secret,'otpauth_uri'=>$uri]);
}
if ($action === 'twofa_confirm' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); $secret=(string)($_SESSION['_pending_totp_secret']??'');
    if ($secret==='' || (int)($_SESSION['_pending_totp_exp']??0)<time()) json_out(['error'=>'The setup request expired. Start again.'],410);
    if(auth_rate_limited('totp_setup',(string)$me['id']))json_out(['error'=>'Too many verification attempts. Try again in 10 minutes.'],429);
    $pwq=db()->prepare('SELECT password_hash FROM users WHERE id=?');$pwq->execute([(int)$me['id']]);if (!password_verify((string)($d['password']??''),(string)$pwq->fetchColumn())) {record_auth_attempt('totp_setup',(string)$me['id']);json_out(['error'=>'Current password is incorrect.'],403);}
    if (!verify_totp($secret,(string)($d['code']??''))) {record_auth_attempt('totp_setup',(string)$me['id']);json_out(['error'=>'The code did not match. Check the time on your authenticator app.'],422);}
    clear_auth_attempts('totp_setup',(string)$me['id']);
    $recovery=[];
    db()->beginTransaction();
    try {
        db()->prepare('UPDATE users SET totp_secret=?,totp_enabled=1 WHERE id=?')->execute([seal_secret($secret),(int)$me['id']]);
        db()->prepare('DELETE FROM totp_recovery_codes WHERE user_id=?')->execute([(int)$me['id']]);
        for($i=0;$i<8;$i++){
            $code=strtoupper(bin2hex(random_bytes(5)));
            $recovery[]=$code;
            db()->prepare('INSERT INTO totp_recovery_codes(user_id,code_hash) VALUES(?,?)')->execute([(int)$me['id'],password_hash($code,PASSWORD_DEFAULT)]);
        }
        db()->commit();
    } catch(Throwable $e) { if(db()->inTransaction())db()->rollBack(); json_out(['error'=>'Could not enable two-step verification.'],500); }
    unset($_SESSION['_pending_totp_secret'],$_SESSION['_pending_totp_exp']);
    json_out(['ok'=>true,'recovery_codes'=>$recovery]);
}
if ($action === 'twofa_disable' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();if(auth_rate_limited('totp_disable',(string)$me['id']))json_out(['error'=>'Too many verification attempts. Try again in 10 minutes.'],429);
    $q=db()->prepare('SELECT password_hash,totp_secret FROM users WHERE id=?');$q->execute([(int)$me['id']]);$row=$q->fetch();
    $secret=$row && $row['totp_secret'] ? open_secret((string)$row['totp_secret']) : false;
    if(!$row || !password_verify((string)($d['password']??''),(string)$row['password_hash']) || $secret===false || !verify_totp($secret,(string)($d['code']??''))) {record_auth_attempt('totp_disable',(string)$me['id']);json_out(['error'=>'Password or verification code is incorrect.'],403);}
    clear_auth_attempts('totp_disable',(string)$me['id']);
    db()->prepare('UPDATE users SET totp_secret=NULL,totp_enabled=0 WHERE id=?')->execute([(int)$me['id']]);
    db()->prepare('DELETE FROM totp_recovery_codes WHERE user_id=?')->execute([(int)$me['id']]);
    json_out(['ok'=>true]);
}
if ($action === 'security_preferences' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();
    $read=!empty($d['read_receipts'])?1:0; $notifications=!empty($d['notifications_enabled'])?1:0; $preview=!empty($d['notification_preview'])?1:0;
    db()->prepare('UPDATE users SET read_receipts=?,notifications_enabled=?,notification_preview=? WHERE id=?')->execute([$read,$notifications,$preview,(int)$me['id']]);
    json_out(['ok'=>true,'read_receipts'=>$read,'notifications_enabled'=>$notifications,'notification_preview'=>$preview]);
}
if ($action === 'privacy_preferences' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();$allowed=['everyone','contacts','nobody'];
    $avatar=(string)($d['avatar_visibility']??$me['avatar_visibility']);$last=(string)($d['last_seen_visibility']??$me['last_seen_visibility']);$bio=(string)($d['bio_visibility']??$me['bio_visibility']);
    if(!in_array($avatar,$allowed,true)||!in_array($last,$allowed,true)||!in_array($bio,$allowed,true))json_out(['error'=>'Choose a valid visibility option.'],422);
    db()->prepare('UPDATE users SET avatar_visibility=?,last_seen_visibility=?,bio_visibility=? WHERE id=?')->execute([$avatar,$last,$bio,(int)$me['id']]);json_out(['ok'=>true,'avatar_visibility'=>$avatar,'last_seen_visibility'=>$last,'bio_visibility'=>$bio]);
}

if ($action === 'sessions') {
    $hash=session_hash();
    $q=db()->prepare('SELECT id,user_agent,ip,created_at,last_activity_at,expires_at,session_hash FROM user_sessions WHERE user_id=? AND revoked_at IS NULL AND expires_at>CURRENT_TIMESTAMP ORDER BY last_activity_at DESC');
    $q->execute([(int)$me['id']]); $rows=$q->fetchAll();
    foreach($rows as &$row){$row['is_current']=hash_equals($hash,(string)$row['session_hash']);unset($row['session_hash']);}unset($row);
    json_out(['sessions'=>$rows]);
}
if ($action === 'session_revoke' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();$id=(int)($d['id']??0);$q=db()->prepare('SELECT id,session_hash FROM user_sessions WHERE id=? AND user_id=? AND revoked_at IS NULL');$q->execute([$id,(int)$me['id']]);$row=$q->fetch();
    if(!$row)json_out(['error'=>'Session not found.'],404);
    if(hash_equals(session_hash(),(string)$row['session_hash']))json_out(['error'=>'Use Sign out to close your current session.'],422);
    db()->prepare('UPDATE user_sessions SET revoked_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$id]);json_out(['ok'=>true]);
}

if ($action === 'account_export') {
    $profile=db()->prepare('SELECT public_id,username,display_name,bio,created_at,last_seen FROM users WHERE id=?');$profile->execute([(int)$me['id']]);
    $messages=db()->prepare('SELECT m.id,m.conversation_id,m.sender_id,m.body,m.attachment_name,m.created_at,c.type,c.title FROM messages m JOIN conversation_members cm ON cm.conversation_id=m.conversation_id AND cm.user_id=? JOIN conversations c ON c.id=m.conversation_id WHERE m.sender_id=? OR m.conversation_id IN (SELECT conversation_id FROM conversation_members WHERE user_id=?) ORDER BY m.id');
    $messages->execute([(int)$me['id'],(int)$me['id'],(int)$me['id']]);
    $contacts=db()->prepare('SELECT u.public_id,u.username,u.display_name FROM contacts c JOIN users u ON u.id=c.contact_id WHERE c.user_id=?');$contacts->execute([(int)$me['id']]);
    $payload=['exported_at'=>gmdate('c'),'profile'=>$profile->fetch(),'contacts'=>$contacts->fetchAll(),'messages'=>$messages->fetchAll(),'notice'=>'Attachments are listed by name; binary media is not embedded in this JSON export.'];
    header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="pocketchat-account-export.json"');header('Cache-Control: no-store');echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT);exit;
}

if ($action === 'account_delete' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();$q=db()->prepare('SELECT password_hash,totp_enabled,totp_secret,role FROM users WHERE id=?');$q->execute([(int)$me['id']]);$account=$q->fetch();
    if(!$account || !password_verify((string)($d['password']??''),(string)$account['password_hash']))json_out(['error'=>'Current password is incorrect.'],403);
    if((int)$account['totp_enabled']===1){$secret=$account['totp_secret']?open_secret((string)$account['totp_secret']):false;if($secret===false||!verify_totp($secret,(string)($d['code']??'')))json_out(['error'=>'A valid two-step verification code is required.'],403);}
    $uid=(int)$me['id'];$newOwnerId=(int)($d['new_owner_id']??0);
    if(($account['role']??'')==='owner'){if(!$newOwnerId)json_out(['error'=>'Before deleting the owner account, promote an administrator and select their user ID as the new owner.'],422);$q=db()->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='approved'");$q->execute([$newOwnerId]);if(!$q->fetch())json_out(['error'=>'The new owner must be an approved administrator.'],422);}
    $pdo=db();$pdo->beginTransaction();
    $filesToDelete=[];
    try{
        if(($account['role']??'')==='owner'){$pdo->prepare("UPDATE users SET role='owner' WHERE id=?")->execute([$newOwnerId]);}
        // Transfer owned rooms to an existing member when possible; otherwise delete them.
        $owned=$pdo->prepare('SELECT id FROM conversations WHERE owner_id=?');$owned->execute([$uid]);
        foreach($owned->fetchAll(PDO::FETCH_COLUMN) as $roomId){
            $next=$pdo->prepare('SELECT user_id FROM conversation_members WHERE conversation_id=? AND user_id<>? ORDER BY CASE role WHEN \'admin\' THEN 0 ELSE 1 END,joined_at LIMIT 1');$next->execute([(int)$roomId,$uid]);$newOwner=$next->fetchColumn();
            if($newOwner!==false){$pdo->prepare('UPDATE conversations SET owner_id=? WHERE id=?')->execute([(int)$newOwner,(int)$roomId]);$pdo->prepare("UPDATE conversation_members SET role='owner' WHERE conversation_id=? AND user_id=?")->execute([(int)$roomId,(int)$newOwner]);}
            else $pdo->prepare('DELETE FROM conversations WHERE id=?')->execute([(int)$roomId]);
        }
        $files=$pdo->prepare('SELECT attachment_path FROM messages WHERE sender_id=? AND attachment_path IS NOT NULL');$files->execute([$uid]);$filesToDelete=$files->fetchAll(PDO::FETCH_COLUMN);
        $pdo->prepare('DELETE FROM messages WHERE sender_id=?')->execute([$uid]);
        $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$uid]);
        $pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();json_out(['error'=>'Account deletion failed. No account data was intentionally removed.'],500);}
    foreach($filesToDelete as $file){$path=UPLOAD_DIR.'/'.basename((string)$file);if(is_file($path))@unlink($path);}
    revoke_current_session();$_SESSION=[];session_destroy();json_out(['ok'=>true,'deleted'=>true]);
}

if ($action === 'users') {
    $term=trim((string)($_GET['q']??''));
    if ($term==='') json_out(['users'=>[]]);
    $like='%'.$term.'%';
    $q=db()->prepare("SELECT u.id,u.public_id,u.username,u.display_name,
      CASE WHEN u.bio_visibility='everyone' OR EXISTS(SELECT 1 FROM contacts bc WHERE bc.user_id=u.id AND bc.contact_id=?) THEN u.bio ELSE '' END AS bio,
      CASE WHEN u.avatar_visibility='everyone' OR EXISTS(SELECT 1 FROM contacts ac WHERE ac.user_id=u.id AND ac.contact_id=?) THEN u.avatar ELSE NULL END AS avatar,
      CASE WHEN u.last_seen_visibility='everyone' OR EXISTS(SELECT 1 FROM contacts lc WHERE lc.user_id=u.id AND lc.contact_id=?) THEN u.last_seen ELSE NULL END AS last_seen,
      EXISTS(SELECT 1 FROM contacts c WHERE c.user_id=? AND c.contact_id=u.id) AS is_contact,
      EXISTS(SELECT 1 FROM user_blocks b WHERE b.user_id=? AND b.blocked_user_id=u.id) AS is_blocked
      FROM users u WHERE u.status='approved' AND u.id<>? AND (
        UPPER(u.public_id)=UPPER(?) OR CAST(u.id AS TEXT)=? OR u.username LIKE ? OR u.display_name LIKE ? OR u.public_id LIKE ?
      ) ORDER BY CASE WHEN UPPER(u.public_id)=UPPER(?) OR CAST(u.id AS TEXT)=? THEN 0 ELSE 1 END, u.display_name LIMIT 60");
    $q->execute([$me['id'],$me['id'],$me['id'],$me['id'],$me['id'],$me['id'],$term,$term,$like,$like,$like,$term,$term]);
    json_out(['users'=>$q->fetchAll()]);
}

if ($action === 'profile_update' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); $name=trim((string)($d['display_name']??'')); $username=strtolower(trim((string)($d['username']??''))); $publicId=strtoupper(trim((string)($d['public_id']??''))); $bio=trim((string)($d['bio']??''));
    if (mb_strlen($name)<2 || mb_strlen($name)>60) json_out(['error'=>'Display name must be 2-60 characters.'],422);
    if (!preg_match('/^[a-z0-9_]{3,24}$/',$username)) json_out(['error'=>'Username must be 3-24 letters, numbers or underscores.'],422);
    if (!preg_match('/^[A-Z0-9_-]{3,32}$/',$publicId)) json_out(['error'=>'ID must be 3-32 letters, numbers, underscores or hyphens.'],422);
    if (mb_strlen($bio)>240) json_out(['error'=>'Description can be up to 240 characters.'],422);
    try {
        $q=db()->prepare('UPDATE users SET display_name=?,username=?,public_id=?,bio=? WHERE id=?');
        $q->execute([$name,$username,$publicId,$bio,$me['id']]);
        json_out(['ok'=>true,'user'=>current_user()]);
    } catch(Throwable $e) { json_out(['error'=>'Username or ID is already in use.'],409); }
}

if ($action === 'upload_avatar' && $_SERVER['REQUEST_METHOD']==='POST') {
    try {
        $target=(string)($_POST['target']??'user');
        $file=image_upload('avatar', $target==='conversation'?'room':'user');
        if ($target==='user') {
            $q=db()->prepare('UPDATE users SET avatar=? WHERE id=?'); $q->execute([$file,$me['id']]);
            json_out(['ok'=>true,'avatar'=>'api.php?action=avatar&user_id='.$me['id']]);
        }
        $cid=(int)($_POST['conversation_id']??0);
        $q=db()->prepare("SELECT m.role FROM conversation_members m WHERE m.conversation_id=? AND m.user_id=?"); $q->execute([$cid,$me['id']]); $member=$q->fetch();
        if (!$member || !in_array($member['role'],['owner','admin'],true)) { @unlink(UPLOAD_DIR.'/'.$file); json_out(['error'=>'Only room owners and admins can change its picture.'],403); }
        $q=db()->prepare('UPDATE conversations SET avatar=? WHERE id=?'); $q->execute([$file,$cid]);
        json_out(['ok'=>true,'avatar'=>'api.php?action=avatar&conversation_id='.$cid]);
    } catch(Throwable $e) { json_out(['error'=>$e->getMessage()],422); }
}

if ($action === 'contacts') {
    $q=db()->prepare("SELECT u.id,u.public_id,u.username,u.display_name,
      CASE WHEN u.bio_visibility='everyone' OR (u.bio_visibility='contacts' AND EXISTS(SELECT 1 FROM contacts pc WHERE pc.user_id=u.id AND pc.contact_id=c.user_id)) THEN u.bio ELSE '' END AS bio,
      CASE WHEN u.avatar_visibility='everyone' OR (u.avatar_visibility='contacts' AND EXISTS(SELECT 1 FROM contacts ac WHERE ac.user_id=u.id AND ac.contact_id=c.user_id)) THEN u.avatar ELSE NULL END AS avatar,
      CASE WHEN u.last_seen_visibility='everyone' OR (u.last_seen_visibility='contacts' AND EXISTS(SELECT 1 FROM contacts lc WHERE lc.user_id=u.id AND lc.contact_id=c.user_id)) THEN u.last_seen ELSE NULL END AS last_seen
      FROM contacts c JOIN users u ON u.id=c.contact_id WHERE c.user_id=? ORDER BY u.display_name");
    $q->execute([$me['id']]); json_out(['contacts'=>$q->fetchAll()]);
}
if ($action === 'contact_add' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); $id=(int)($d['user_id']??0);
    if (!$id || $id===$me['id']) json_out(['error'=>'Select a valid user.'],422);
    $q=db()->prepare("SELECT id FROM users WHERE id=? AND status='approved'"); $q->execute([$id]); if(!$q->fetch()) json_out(['error'=>'User not found.'],404);
    db()->prepare('INSERT OR IGNORE INTO contacts(user_id,contact_id) VALUES(?,?)')->execute([$me['id'],$id]);
    json_out(['ok'=>true]);
}
if ($action === 'contact_remove' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); db()->prepare('DELETE FROM contacts WHERE user_id=? AND contact_id=?')->execute([$me['id'],(int)($d['user_id']??0)]); json_out(['ok'=>true]);
}

if ($action === 'create_conversation' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); $type=$d['type']??'group'; $title=trim((string)($d['title']??'')); $ids=array_values(array_unique(array_filter(array_map('intval',$d['user_ids']??[]),fn($v)=>$v>0 && $v!==$me['id'])));
    if (!in_array($type,['group','channel','direct'],true)) json_out(['error'=>'Invalid conversation type.'],422);
    if ($type!=='direct' && mb_strlen($title)<2) json_out(['error'=>'Group or channel name is required.'],422);
    if ($type==='direct' && count($ids)!==1) json_out(['error'=>'Choose one user.'],422);
    if ($type==='direct') {
        $peer=$ids[0];
        $q=db()->prepare("SELECT id FROM users WHERE id=? AND status='approved'"); $q->execute([$peer]); if(!$q->fetch()) json_out(['error'=>'User not found.'],404);
        if (is_blocked_between((int)$me['id'],$peer)) json_out(['error'=>'This conversation is unavailable because one of the users has blocked the other.'],403);
        $q=db()->prepare("SELECT c.id FROM conversations c JOIN conversation_members a ON a.conversation_id=c.id AND a.user_id=? JOIN conversation_members b ON b.conversation_id=c.id AND b.user_id=? WHERE c.type='direct' AND (SELECT COUNT(*) FROM conversation_members z WHERE z.conversation_id=c.id)=2 LIMIT 1");
        $q->execute([$me['id'],$peer]); $existing=$q->fetchColumn();
        if ($existing) json_out(['ok'=>true,'conversation_id'=>(int)$existing,'existing'=>true]);
    }
    $pdo=db(); $pdo->beginTransaction();
    try {
        $q=$pdo->prepare('INSERT INTO conversations(type,title,owner_id) VALUES(?,?,?)'); $q->execute([$type,$title?:null,$me['id']]); $cid=(int)$pdo->lastInsertId();
        $m=$pdo->prepare('INSERT INTO conversation_members(conversation_id,user_id,role) VALUES(?,?,?)'); $m->execute([$cid,$me['id'],'owner']);
        foreach($ids as $id){
            $check=$pdo->prepare("SELECT id FROM users WHERE id=? AND status='approved'"); $check->execute([$id]);
            if($check->fetch()) { $m->execute([$cid,$id,'member']); if ($type!=='direct') create_notification($id,'room_invite','Added to '.$title,'You were added to a '.$type.'.',['conversation_id'=>$cid]); }
        }
        $pdo->commit(); json_out(['ok'=>true,'conversation_id'=>$cid]);
    } catch(Throwable $e) { if($pdo->inTransaction())$pdo->rollBack(); json_out(['error'=>'Could not create conversation.'],500); }
}

if ($action === 'conversations') {
    $q=db()->prepare("SELECT c.id,c.type,c.title,c.description,c.avatar,c.created_at,c.disappearing_seconds,
      CASE WHEN c.type='direct' THEN COALESCE(peer.display_name,'Unknown user') ELSE c.title END AS display_title,
      peer.id AS peer_id,peer.public_id AS peer_public_id,peer.username AS peer_username,CASE WHEN peer.avatar_visibility='everyone' OR EXISTS(SELECT 1 FROM contacts pac WHERE pac.user_id=peer.id AND pac.contact_id=?) THEN peer.avatar ELSE NULL END AS peer_avatar,CASE WHEN peer.bio_visibility='everyone' OR EXISTS(SELECT 1 FROM contacts pbc WHERE pbc.user_id=peer.id AND pbc.contact_id=?) THEN peer.bio ELSE '' END AS peer_bio,
      EXISTS(SELECT 1 FROM contacts ct WHERE ct.user_id=? AND ct.contact_id=peer.id) AS is_contact,
      (SELECT m.body FROM messages m WHERE m.conversation_id=c.id ORDER BY m.id DESC LIMIT 1) AS last_message,
      (SELECT m.created_at FROM messages m WHERE m.conversation_id=c.id ORDER BY m.id DESC LIMIT 1) AS last_message_at,
      EXISTS(SELECT 1 FROM muted_conversations mc WHERE mc.user_id=? AND mc.conversation_id=c.id) AS is_muted,
      (SELECT cf.folder_id FROM conversation_folders cf WHERE cf.user_id=? AND cf.conversation_id=c.id LIMIT 1) AS folder_id,
      (SELECT COUNT(*) FROM messages unread JOIN conversation_members read_state ON read_state.conversation_id=unread.conversation_id AND read_state.user_id=? WHERE unread.conversation_id=c.id AND unread.id>read_state.last_read_message_id AND unread.sender_id<>?) AS unread_count
      FROM conversations c JOIN conversation_members mine ON mine.conversation_id=c.id AND mine.user_id=?
      LEFT JOIN conversation_members other ON other.conversation_id=c.id AND other.user_id<>? AND c.type='direct'
      LEFT JOIN users peer ON peer.id=other.user_id
      ORDER BY COALESCE(last_message_at,c.created_at) DESC,c.id DESC");
    $q->execute([$me['id'],$me['id'],$me['id'],$me['id'],$me['id'],$me['id'],$me['id'],$me['id'],$me['id']]); json_out(['conversations'=>$q->fetchAll()]);
}

if ($action === 'conversation_update' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); $cid=(int)($d['conversation_id']??0); $title=trim((string)($d['title']??'')); $description=trim((string)($d['description']??''));
    $q=db()->prepare("SELECT c.type,m.role FROM conversations c JOIN conversation_members m ON m.conversation_id=c.id WHERE c.id=? AND m.user_id=?"); $q->execute([$cid,$me['id']]); $room=$q->fetch();
    if (!$room || !in_array($room['role'],['owner','admin'],true)) json_out(['error'=>'Only room owners and admins can edit this room.'],403);
    if ($room['type']==='direct') json_out(['error'=>'Direct chat details cannot be edited here.'],422);
    if (mb_strlen($title)<2 || mb_strlen($title)>80 || mb_strlen($description)>300) json_out(['error'=>'Check the title and description lengths.'],422);
    db()->prepare('UPDATE conversations SET title=?,description=? WHERE id=?')->execute([$title,$description,$cid]); json_out(['ok'=>true]);
}

if ($action === 'messages') {
    $cid=(int)($_GET['conversation_id']??0);
    $q=db()->prepare('SELECT 1 FROM conversation_members WHERE conversation_id=? AND user_id=?');$q->execute([$cid,$me['id']]);if(!$q->fetch())json_out(['error'=>'Conversation not found.'],404);
    $q=db()->prepare('SELECT c.type FROM conversations c WHERE c.id=?');$q->execute([$cid]);$type=$q->fetchColumn();
    if($type==='direct'){
        $q=db()->prepare('SELECT user_id FROM conversation_members WHERE conversation_id=? AND user_id<>? LIMIT 1');$q->execute([$cid,$me['id']]);$peer=(int)$q->fetchColumn();
        if($peer && is_blocked_between((int)$me['id'],$peer))json_out(['error'=>'Messaging is unavailable because one of the users has blocked the other.'],403);
    }
    $after=max(0,(int)($_GET['after']??0));$eventAfter=max(0,(int)($_GET['event_after']??0));
    $baseSelect="SELECT m.id,m.body,m.attachment_name,m.attachment_mime,m.attachment_size,m.created_at,m.edited_at,m.is_deleted,m.reply_to_id,m.expires_at,u.id AS sender_id,u.display_name,u.public_id,u.avatar,
      (SELECT COUNT(*) FROM message_receipts mr WHERE mr.message_id=m.id AND mr.delivered_at IS NOT NULL) AS delivered_count,
      (SELECT COUNT(*) FROM message_receipts mr WHERE mr.message_id=m.id AND mr.read_at IS NOT NULL) AS read_count,
      (SELECT COUNT(*) FROM message_receipts mr WHERE mr.message_id=m.id) AS recipient_count
      FROM messages m JOIN users u ON u.id=m.sender_id ";
    if($after===0){
        $q=db()->prepare($baseSelect.'WHERE m.conversation_id=? ORDER BY m.id DESC LIMIT 100');$q->execute([$cid]);$messages=array_reverse($q->fetchAll());
        $q=db()->prepare('SELECT COALESCE(MAX(id),0) FROM conversation_events WHERE conversation_id=?');$q->execute([$cid]);$eventCursor=(int)$q->fetchColumn();
    }else{
        $q=db()->prepare($baseSelect.'WHERE m.conversation_id=? AND m.id>? ORDER BY m.id ASC LIMIT 100');$q->execute([$cid,$after]);$messages=$q->fetchAll();
        $q=db()->prepare('SELECT id,event_type,message_id,created_at FROM conversation_events WHERE conversation_id=? AND id>? ORDER BY id ASC LIMIT 150');$q->execute([$cid,$eventAfter]);$eventRows=$q->fetchAll();$events=[];$eventCursor=$eventAfter;
        foreach($eventRows as $event){
            $eventCursor=max($eventCursor,(int)$event['id']);
            $mq=db()->prepare($baseSelect.'WHERE m.id=? AND m.conversation_id=?');$mq->execute([(int)$event['message_id'],$cid]);
            $events[]=['id'=>(int)$event['id'],'type'=>$event['event_type'],'message_id'=>(int)$event['message_id'],'message'=>$mq->fetch()?:null];
        }
    }
    // A successful fetch is a delivery acknowledgement for the messages this user can see.
    $latestFetched=[];foreach($messages as $m)$latestFetched[]=(int)$m['id'];
    if($latestFetched){
        $placeholders=implode(',',array_fill(0,count($latestFetched),'?'));
        $params=array_merge([(int)$me['id']],$latestFetched);
        db()->prepare("UPDATE message_receipts SET delivered_at=COALESCE(delivered_at,CURRENT_TIMESTAMP) WHERE user_id=? AND message_id IN ($placeholders)")->execute($params);
    }
    // Mark the conversation read based on the latest server-side message, not only
    // messages returned by this poll. This also clears unread state when a user
    // returns to an already-open chat after the tab was in the background.
    $markRead=($_GET['mark_read']??'1')==='1';
    if($markRead){
        $latestQ=db()->prepare('SELECT COALESCE(MAX(id),0) FROM messages WHERE conversation_id=?');$latestQ->execute([$cid]);$latest=(int)$latestQ->fetchColumn();
        if($latest>0){
            db()->prepare('UPDATE conversation_members SET last_read_message_id=MAX(last_read_message_id,?) WHERE conversation_id=? AND user_id=?')->execute([$latest,$cid,(int)$me['id']]);
            if((int)$me['read_receipts']===1){
                db()->prepare("UPDATE message_receipts SET read_at=COALESCE(read_at,CURRENT_TIMESTAMP),delivered_at=COALESCE(delivered_at,CURRENT_TIMESTAMP) WHERE user_id=? AND message_id IN (SELECT id FROM messages WHERE conversation_id=? AND sender_id<>? AND id<=?)")->execute([(int)$me['id'],$cid,(int)$me['id'],$latest]);
            }
        }
    }
    $rq=db()->prepare("SELECT m.id AS message_id,(SELECT COUNT(*) FROM message_receipts r WHERE r.message_id=m.id AND r.delivered_at IS NOT NULL) AS delivered_count,(SELECT COUNT(*) FROM message_receipts r WHERE r.message_id=m.id AND r.read_at IS NOT NULL) AS read_count,(SELECT COUNT(*) FROM message_receipts r WHERE r.message_id=m.id) AS recipient_count FROM messages m WHERE m.conversation_id=? AND m.sender_id=? ORDER BY m.id DESC LIMIT 100");$rq->execute([$cid,(int)$me['id']]);$receipts=$rq->fetchAll();
    $response=['messages'=>$messages,'event_cursor'=>$eventCursor??0,'events'=>$events??[],'receipts'=>$receipts];json_out($response);
}

if ($action === 'send' && $_SERVER['REQUEST_METHOD']==='POST') {
    $cid=(int)($_POST['conversation_id']??0);$message=trim((string)($_POST['message']??''));$clientNonce=trim((string)($_POST['client_nonce']??''));$replyTo=(int)($_POST['reply_to_id']??0);
    if($clientNonce!==''&&!preg_match('/^[a-zA-Z0-9-]{16,80}$/',$clientNonce))json_out(['error'=>'Invalid message request identifier.'],422);
    if(!preg_match('//u',$message) || str_contains($message,"\0"))json_out(['error'=>'Message text is not valid UTF-8.'],422);
    if(mb_strlen($message)>10000)json_out(['error'=>'Message is too long.'],422);
    $q=db()->prepare('SELECT cm.role,c.type,c.disappearing_seconds FROM conversation_members cm JOIN conversations c ON c.id=cm.conversation_id WHERE cm.conversation_id=? AND cm.user_id=?');$q->execute([$cid,$me['id']]);$membership=$q->fetch();
    if(!$membership)json_out(['error'=>'You are not a member of this conversation.'],403);
    if($clientNonce!==''){$existing=db()->prepare('SELECT id FROM messages WHERE sender_id=? AND client_nonce=? LIMIT 1');$existing->execute([$me['id'],$clientNonce]);$existingId=$existing->fetchColumn();if($existingId)json_out(['ok'=>true,'id'=>(int)$existingId,'duplicate'=>true]);}
    if($membership['type']==='channel'&&!in_array($membership['role'],['owner','admin'],true))json_out(['error'=>'Only channel administrators can post messages.'],403);
    if($membership['type']==='direct'){$q=db()->prepare('SELECT user_id FROM conversation_members WHERE conversation_id=? AND user_id<>? LIMIT 1');$q->execute([$cid,$me['id']]);$peer=(int)$q->fetchColumn();if($peer&&is_blocked_between((int)$me['id'],$peer))json_out(['error'=>'You cannot message this user.'],403);}
    if($replyTo){$q=db()->prepare('SELECT 1 FROM messages WHERE id=? AND conversation_id=?');$q->execute([$replyTo,$cid]);if(!$q->fetch())json_out(['error'=>'The replied message does not exist in this conversation.'],422);}
    $attachment=null;$mime=null;$size=null;$original=null;
    if(isset($_FILES['file'])&&$_FILES['file']['error']!==UPLOAD_ERR_NO_FILE){
        $f=$_FILES['file'];if($f['error']!==UPLOAD_ERR_OK||$f['size']>MAX_UPLOAD_BYTES||!is_uploaded_file($f['tmp_name']))json_out(['error'=>'Upload failed or file exceeds 25 MB.'],422);
        $mime=(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
        $allowed=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif','video/mp4'=>'mp4','video/webm'=>'webm','application/pdf'=>'pdf','text/plain'=>'txt'];
        if(!isset($allowed[$mime]))json_out(['error'=>'File type not allowed.'],415);
        if(str_starts_with($mime,'image/')&&!@getimagesize($f['tmp_name']))json_out(['error'=>'The image file is invalid.'],415);
        ensure_private_storage();$name=bin2hex(random_bytes(16)).'.'.$allowed[$mime];
        if(!move_uploaded_file($f['tmp_name'],UPLOAD_DIR.'/'.$name))json_out(['error'=>'Cannot save upload.'],500);
        @chmod(UPLOAD_DIR.'/'.$name,0600);$attachment=$name;$original=trim(preg_replace('/[\x00-\x1F\x7F]/u','',(string)$f['name'])??'file');$original=mb_substr(basename($original),0,180);$size=(int)$f['size'];
    }
    if($message===''&&!$attachment)json_out(['error'=>'Empty message.'],422);
    $expires=(int)$membership['disappearing_seconds'];
    $pdo=db();
    try{
        $pdo->beginTransaction();
        $q=$pdo->prepare("INSERT INTO messages(conversation_id,sender_id,body,attachment_name,attachment_path,attachment_mime,attachment_size,client_nonce,reply_to_id,expires_at) VALUES(?,?,?,?,?,?,?,?,?,CASE WHEN ?>0 THEN datetime('now','+'||?||' seconds') ELSE NULL END)");
        $q->execute([$cid,$me['id'],$message,$original,$attachment,$mime,$size,$clientNonce!==''?$clientNonce:null,$replyTo?:null,$expires,$expires]);
        $mid=(int)$pdo->lastInsertId();
        $members=$pdo->prepare('SELECT user_id FROM conversation_members WHERE conversation_id=? AND user_id<>?');$members->execute([$cid,$me['id']]);$recipients=$members->fetchAll(PDO::FETCH_COLUMN);
        $receipt=$pdo->prepare('INSERT OR IGNORE INTO message_receipts(message_id,user_id) VALUES(?,?)');
        foreach($recipients as $recipient)$receipt->execute([$mid,(int)$recipient]);
        record_message_event($cid,'message',$mid);
        $pdo->commit();
    }catch(PDOException $e){if($pdo->inTransaction())$pdo->rollBack();if($attachment)@unlink(UPLOAD_DIR.'/'.$attachment);if($clientNonce!==''){$existing=db()->prepare('SELECT id FROM messages WHERE sender_id=? AND client_nonce=? LIMIT 1');$existing->execute([$me['id'],$clientNonce]);$existingId=$existing->fetchColumn();if($existingId)json_out(['ok'=>true,'id'=>(int)$existingId,'duplicate'=>true]);}throw $e;}
    catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();if($attachment)@unlink(UPLOAD_DIR.'/'.$attachment);json_out(['error'=>'Message could not be saved. Try again.'],500);}
    foreach($recipients as $recipient){$recipient=(int)$recipient;if(is_muted($recipient,$cid))continue;$preview=$message!==''?mb_substr($message,0,110):'Sent an attachment';create_notification($recipient,'message',$me['display_name'],$preview,['conversation_id'=>$cid,'message_id'=>$mid,'sender_id'=>$me['id']]);}
    json_out(['ok'=>true,'id'=>$mid]);
}

if ($action === 'message_edit' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();$id=(int)($d['message_id']??0);$text=trim((string)($d['body']??''));
    if($text===''||mb_strlen($text)>10000||!preg_match('//u',$text))json_out(['error'=>'Message must contain 1-10,000 valid characters.'],422);
    $q=db()->prepare('SELECT conversation_id,created_at FROM messages WHERE id=? AND sender_id=? AND is_deleted=0');$q->execute([$id,(int)$me['id']]);$row=$q->fetch();
    if(!$row)json_out(['error'=>'Message not found or cannot be edited.'],404);
    if(strtotime($row['created_at'])<time()-900)json_out(['error'=>'Messages can only be edited for 15 minutes after sending.'],403);
    db()->prepare('UPDATE messages SET body=?,edited_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$text,$id]);record_message_event((int)$row['conversation_id'],'edit',$id);json_out(['ok'=>true]);
}
if ($action === 'message_delete' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();$id=(int)($d['message_id']??0);$q=db()->prepare('SELECT conversation_id,attachment_path FROM messages WHERE id=? AND sender_id=? AND is_deleted=0');$q->execute([$id,(int)$me['id']]);$row=$q->fetch();
    if(!$row)json_out(['error'=>'Message not found or cannot be deleted.'],404);
    db()->prepare("UPDATE messages SET body='This message was deleted',attachment_name=NULL,attachment_path=NULL,attachment_mime=NULL,attachment_size=NULL,is_deleted=1 WHERE id=?")->execute([$id]);
    if(!empty($row['attachment_path'])){$path=UPLOAD_DIR.'/'.basename((string)$row['attachment_path']);if(is_file($path))@unlink($path);}
    record_message_event((int)$row['conversation_id'],'delete',$id);json_out(['ok'=>true]);
}
if ($action === 'disappearing_update' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();$cid=(int)($d['conversation_id']??0);$seconds=(int)($d['seconds']??0);
    if(!in_array($seconds,[0,86400,604800,2592000],true))json_out(['error'=>'Choose off, 24 hours, 7 days or 30 days.'],422);
    $q=db()->prepare('SELECT c.type,m.role FROM conversations c JOIN conversation_members m ON m.conversation_id=c.id WHERE c.id=? AND m.user_id=?');$q->execute([$cid,(int)$me['id']]);$room=$q->fetch();
    if(!$room)json_out(['error'=>'Conversation not found.'],404);
    if($room['type']!=='direct'&&!in_array($room['role'],['owner','admin'],true))json_out(['error'=>'Only group administrators can change this setting.'],403);
    db()->prepare('UPDATE conversations SET disappearing_seconds=? WHERE id=?')->execute([$seconds,$cid]);json_out(['ok'=>true,'seconds'=>$seconds]);
}

if ($action === 'mute_conversation' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); $cid=(int)($d['conversation_id']??0); $mute=!empty($d['muted']);
    $q=db()->prepare('SELECT 1 FROM conversation_members WHERE conversation_id=? AND user_id=?'); $q->execute([$cid,$me['id']]); if(!$q->fetch())json_out(['error'=>'Conversation not found.'],404);
    if($mute)db()->prepare('INSERT OR IGNORE INTO muted_conversations(user_id,conversation_id) VALUES(?,?)')->execute([$me['id'],$cid]);
    else db()->prepare('DELETE FROM muted_conversations WHERE user_id=? AND conversation_id=?')->execute([$me['id'],$cid]);
    json_out(['ok'=>true,'muted'=>$mute]);
}
if ($action === 'block_user' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); $id=(int)($d['user_id']??0); if(!$id || $id===$me['id'])json_out(['error'=>'Invalid user.'],422);
    $q=db()->prepare("SELECT id FROM users WHERE id=? AND status='approved'"); $q->execute([$id]); if(!$q->fetch())json_out(['error'=>'User not found.'],404);
    db()->prepare('INSERT OR IGNORE INTO user_blocks(user_id,blocked_user_id) VALUES(?,?)')->execute([$me['id'],$id]); json_out(['ok'=>true]);
}
if ($action === 'unblock_user' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); db()->prepare('DELETE FROM user_blocks WHERE user_id=? AND blocked_user_id=?')->execute([$me['id'],(int)($d['user_id']??0)]); json_out(['ok'=>true]);
}
if ($action === 'blocks') {
    $q=db()->prepare('SELECT u.id,u.public_id,u.username,u.display_name,u.avatar,b.created_at FROM user_blocks b JOIN users u ON u.id=b.blocked_user_id WHERE b.user_id=? ORDER BY b.created_at DESC'); $q->execute([$me['id']]); json_out(['users'=>$q->fetchAll()]);
}

if ($action === 'folders') {
    $q=db()->prepare('SELECT id,name FROM folders WHERE user_id=? ORDER BY name'); $q->execute([$me['id']]); json_out(['folders'=>$q->fetchAll()]);
}
if ($action === 'folder_create' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); $name=trim((string)($d['name']??'')); if(mb_strlen($name)<1 || mb_strlen($name)>32)json_out(['error'=>'Folder name must be 1-32 characters.'],422);
    $q=db()->prepare('INSERT INTO folders(user_id,name) VALUES(?,?)'); $q->execute([$me['id'],$name]); json_out(['ok'=>true,'id'=>(int)db()->lastInsertId()]);
}
if ($action === 'folder_delete' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); db()->prepare('DELETE FROM folders WHERE id=? AND user_id=?')->execute([(int)($d['folder_id']??0),$me['id']]); json_out(['ok'=>true]);
}
if ($action === 'folder_assign' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); $cid=(int)($d['conversation_id']??0); $fid=(int)($d['folder_id']??0);
    $q=db()->prepare('SELECT 1 FROM conversation_members WHERE conversation_id=? AND user_id=?');$q->execute([$cid,$me['id']]);if(!$q->fetch())json_out(['error'=>'Conversation not found.'],404);
    if($fid===0) db()->prepare('DELETE FROM conversation_folders WHERE user_id=? AND conversation_id=?')->execute([$me['id'],$cid]);
    else { $q=db()->prepare('SELECT 1 FROM folders WHERE id=? AND user_id=?');$q->execute([$fid,$me['id']]);if(!$q->fetch())json_out(['error'=>'Folder not found.'],404); db()->prepare('INSERT INTO conversation_folders(user_id,conversation_id,folder_id) VALUES(?,?,?) ON CONFLICT(user_id,conversation_id) DO UPDATE SET folder_id=excluded.folder_id')->execute([$me['id'],$cid,$fid]); }
    json_out(['ok'=>true]);
}

if ($action === 'unread_count') {
    $q=db()->prepare('SELECT COUNT(*) FROM messages m JOIN conversation_members cm ON cm.conversation_id=m.conversation_id WHERE cm.user_id=? AND m.id>cm.last_read_message_id AND m.sender_id<>?');
    $q->execute([$me['id'],$me['id']]);
    $pending=0;
    if (in_array($me['role'],['owner','admin'],true)) {
        $pending=(int)db()->query("SELECT COUNT(*) FROM users WHERE status='pending'")->fetchColumn();
    }
    json_out(['unread_count'=>(int)$q->fetchColumn(),'pending_requests'=>$pending]);
}

if ($action === 'notifications') {
    $after=(int)($_GET['after']??0);
    if ($after===0) { $q=db()->prepare('SELECT id,type,title,body,payload,is_read,created_at FROM notifications WHERE user_id=? ORDER BY id DESC LIMIT 50'); }
    else { $q=db()->prepare('SELECT id,type,title,body,payload,is_read,created_at FROM notifications WHERE user_id=? AND id>? ORDER BY id ASC LIMIT 50'); }
    $after===0 ? $q->execute([$me['id']]) : $q->execute([$me['id'],$after]); $rows=$q->fetchAll();
    foreach($rows as &$row){$row['payload']=json_decode($row['payload']?:'{}',true)?:[];} unset($row);
    $q=db()->prepare('SELECT COUNT(*) FROM notifications WHERE user_id=? AND is_read=0');$q->execute([$me['id']]); $unread=(int)$q->fetchColumn();
    $q=db()->prepare('SELECT COALESCE(MAX(id),0) FROM notifications WHERE user_id=?');$q->execute([$me['id']]); $latest=(int)$q->fetchColumn();
    json_out(['notifications'=>$rows,'unread_count'=>$unread,'latest_id'=>$latest]);
}
if ($action === 'notification_read' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body(); if(!empty($d['all'])) db()->prepare('UPDATE notifications SET is_read=1 WHERE user_id=?')->execute([$me['id']]);
    else db()->prepare('UPDATE notifications SET is_read=1 WHERE user_id=? AND id=?')->execute([$me['id'],(int)($d['id']??0)]);
    json_out(['ok'=>true]);
}

if ($action === 'report_create' && $_SERVER['REQUEST_METHOD']==='POST') {
    $d=body();$target=(int)($d['target_user_id']??0);$messageId=(int)($d['message_id']??0);$reason=trim((string)($d['reason']??''));$details=trim((string)($d['details']??''));
    $allowed=['spam','harassment','impersonation','illegal_content','other'];
    if(!in_array($reason,$allowed,true)||mb_strlen($details)>1000)json_out(['error'=>'Choose a valid reason and keep details under 1,000 characters.'],422);
    if($target===(int)$me['id'])json_out(['error'=>'You cannot report your own account.'],422);
    if($messageId){$q=db()->prepare('SELECT sender_id,conversation_id FROM messages WHERE id=?');$q->execute([$messageId]);$message=$q->fetch();if(!$message)json_out(['error'=>'The reported message was not found.'],404);$q=db()->prepare('SELECT 1 FROM conversation_members WHERE conversation_id=? AND user_id=?');$q->execute([(int)$message['conversation_id'],(int)$me['id']]);if(!$q->fetch())json_out(['error'=>'You cannot report a message outside your conversations.'],403);if(!$target)$target=(int)$message['sender_id'];}
    if($target){$q=db()->prepare("SELECT id FROM users WHERE id=? AND status='approved'");$q->execute([$target]);if(!$q->fetch())json_out(['error'=>'Reported user not found.'],404);}
    if(!$target&&!$messageId)json_out(['error'=>'Select a user or a message to report.'],422);
    $q=db()->prepare('INSERT INTO abuse_reports(reporter_id,target_user_id,message_id,reason,details) VALUES(?,?,?,?,?)');$q->execute([(int)$me['id'],$target?:null,$messageId?:null,$reason,$details]);$reportId=(int)db()->lastInsertId();
    foreach(db()->query("SELECT id FROM users WHERE role IN ('owner','admin') AND status='approved'")->fetchAll(PDO::FETCH_COLUMN) as $admin)create_notification((int)$admin,'abuse_report','New abuse report','A new report needs review.',['report_id'=>$reportId]);
    json_out(['ok'=>true,'message'=>'Report submitted to the administrators.']);
}

if ($action === 'admin_reports') {
    require_admin();
    $rows=db()->query("SELECT r.id,r.reason,r.details,r.status,r.created_at,r.resolved_at,
      reporter.display_name AS reporter_name,reporter.public_id AS reporter_public_id,
      target.display_name AS target_name,target.public_id AS target_public_id,m.body AS reported_message
      FROM abuse_reports r JOIN users reporter ON reporter.id=r.reporter_id
      LEFT JOIN users target ON target.id=r.target_user_id LEFT JOIN messages m ON m.id=r.message_id
      ORDER BY CASE r.status WHEN 'open' THEN 0 ELSE 1 END,r.created_at DESC LIMIT 200")->fetchAll();json_out(['reports'=>$rows]);
}
if ($action === 'admin_report_update' && $_SERVER['REQUEST_METHOD']==='POST') {
    require_admin();$d=body();$id=(int)($d['id']??0);$status=(string)($d['status']??'');if(!in_array($status,['open','reviewing','resolved','dismissed'],true))json_out(['error'=>'Invalid report status.'],422);
    db()->prepare('UPDATE abuse_reports SET status=?,handled_by=?,resolved_at=CASE WHEN ? IN (\'resolved\',\'dismissed\') THEN CURRENT_TIMESTAMP ELSE NULL END WHERE id=?')->execute([$status,(int)$me['id'],$status,$id]);json_out(['ok'=>true]);
}
if ($action === 'admin_health') {
    require_admin();
    $privateOk=is_dir(APP_DATA_DIR)&&is_writable(APP_DATA_DIR)&&is_dir(UPLOAD_DIR)&&is_writable(UPLOAD_DIR);$docRoot=realpath($_SERVER['DOCUMENT_ROOT']??__DIR__)?:realpath(__DIR__);$privateReal=realpath(PRIVATE_DIR)?:PRIVATE_DIR;
    $privateOutside=$docRoot && !str_starts_with($privateReal.DIRECTORY_SEPARATOR,rtrim($docRoot,DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR);
    $size=0;if(is_dir(UPLOAD_DIR)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(UPLOAD_DIR,FilesystemIterator::SKIP_DOTS)) as $f)if($f->isFile())$size+=$f->getSize();}
    json_out(['app_version'=>APP_VERSION,'data_generation'=>APP_DATA_GENERATION,'php_version'=>PHP_VERSION,'https'=>is_https(),'pdo_sqlite'=>extension_loaded('pdo_sqlite'),'fileinfo'=>extension_loaded('fileinfo'),'openssl'=>extension_loaded('openssl'),'sodium'=>extension_loaded('sodium'),'private_storage_writable'=>$privateOk,'private_storage_outside_web_root'=>(bool)$privateOutside,'database_exists'=>is_file(DB_PATH),'upload_bytes'=>$size,'upload_max_filesize'=>(string)ini_get('upload_max_filesize'),'post_max_size'=>(string)ini_get('post_max_size'),'memory_limit'=>(string)ini_get('memory_limit')]);
}
if ($action === 'admin_backup') {
    require_admin();
    if(!class_exists('PharData'))json_out(['error'=>'This PHP hosting account does not provide PharData. Use DirectAdmin backup for a full account backup.'],501);
    $pdo=db();$backupId='pocketchat-backup-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(3));$tmp=PRIVATE_DIR.'/'.$backupId.'.tar';$snapshot=PRIVATE_DIR.'/'.$backupId.'.sqlite';
    try{
        $pdo->exec('PRAGMA wal_checkpoint(FULL)');$pdo->exec('VACUUM INTO '.$pdo->quote($snapshot));
        $archive=new PharData($tmp);$archive->addFile($snapshot,'database/chat.sqlite');
        if(is_file(APP_KEY_PATH))$archive->addFile(APP_KEY_PATH,'secrets/.app-key');
        if(is_dir(UPLOAD_DIR)){foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(UPLOAD_DIR,FilesystemIterator::SKIP_DOTS)) as $f){if($f->isFile()){$relative=substr($f->getPathname(),strlen(UPLOAD_DIR)+1);$archive->addFile($f->getPathname(),'uploads/'.$relative);}}}
        unset($archive);@unlink($snapshot);
        header('Content-Type: application/x-tar');header('Content-Disposition: attachment; filename="'.$backupId.'.tar"');header('Content-Length: '.filesize($tmp));header('Cache-Control: no-store');readfile($tmp);@unlink($tmp);exit;
    }catch(Throwable $e){@unlink($tmp);@unlink($snapshot);json_out(['error'=>'Backup could not be generated. Use DirectAdmin account backup and include the private .pocketchat_private folder.'],500);}
}

if ($action === 'admin_users') {
    require_admin(); $rows=db()->query("SELECT u.id,u.public_id,u.username,u.display_name,u.role,u.status,u.created_at,u.last_seen,
      (SELECT le.ip FROM login_events le WHERE le.user_id=u.id AND le.success=1 AND le.ip IS NOT NULL AND le.ip<>'' ORDER BY le.id DESC LIMIT 1) AS last_ip
      FROM users u ORDER BY CASE u.status WHEN 'pending' THEN 0 ELSE 1 END,u.created_at DESC")->fetchAll(); json_out(['users'=>$rows]);
}
if ($action === 'admin_action' && $_SERVER['REQUEST_METHOD']==='POST') {
    $admin=require_admin(); $d=body(); $id=(int)($d['id']??0);
    if (array_key_exists('status',$d)) {
        $status=$d['status']; if (!in_array($status,['approved','pending','rejected'],true)) json_out(['error'=>'Account blocking is performed by IP address. Invalid status.'],422);
        if ($id===(int)$admin['id']) json_out(['error'=>'You cannot change your own account status here.'],403);
        $target=db()->prepare('SELECT role FROM users WHERE id=?'); $target->execute([$id]); $targetRole=$target->fetchColumn();
        if ($targetRole===false || $targetRole==='owner') json_out(['error'=>'User not found or cannot be moderated.'],404);
        if ($admin['role']==='admin' && $targetRole==='admin') json_out(['error'=>'Administrators cannot moderate another administrator.'],403);
        db()->prepare('UPDATE users SET status=? WHERE id=?')->execute([$status,$id]);
        if($status!=='approved')db()->prepare('UPDATE user_sessions SET revoked_at=CURRENT_TIMESTAMP WHERE user_id=? AND revoked_at IS NULL')->execute([$id]);
        json_out(['ok'=>true]);
    }
    if (array_key_exists('role',$d)) {
        if ($admin['role']!=='owner') json_out(['error'=>'Only the owner can assign administrators.'],403);
        $role=$d['role']; if(!in_array($role,['user','admin'],true))json_out(['error'=>'Invalid role.'],422);
        db()->prepare("UPDATE users SET role=? WHERE id=? AND role<>'owner'")->execute([$role,$id]); json_out(['ok'=>true]);
    }
    json_out(['error'=>'No action supplied.'],422);
}
if ($action === 'admin_ip_bans') {
    require_admin(); $rows=db()->query('SELECT id,ip,reason,created_at FROM ip_bans ORDER BY created_at DESC')->fetchAll(); json_out(['bans'=>$rows]);
}
if ($action === 'admin_ip_ban' && $_SERVER['REQUEST_METHOD']==='POST') {
    $admin=require_admin(); $d=body(); $ip=trim((string)($d['ip']??'')); $reason=trim((string)($d['reason']??''));
    if(!filter_var($ip,FILTER_VALIDATE_IP))json_out(['error'=>'Enter a valid IPv4 or IPv6 address.'],422);
    if($ip===current_ip())json_out(['error'=>'You cannot block the IP address currently used by your own session.'],422);
    db()->prepare('INSERT INTO ip_bans(ip,reason,banned_by) VALUES(?,?,?) ON CONFLICT(ip) DO UPDATE SET reason=excluded.reason,banned_by=excluded.banned_by')->execute([$ip,$reason,$admin['id']]); json_out(['ok'=>true]);
}
if ($action === 'admin_ip_unban' && $_SERVER['REQUEST_METHOD']==='POST') {
    require_admin(); $d=body(); db()->prepare('DELETE FROM ip_bans WHERE id=?')->execute([(int)($d['id']??0)]); json_out(['ok'=>true]);
}
if ($action === 'admin_settings') {
    require_admin(); json_out(['public_registration'=>setting('public_registration','1')==='1']);
}
if ($action === 'admin_settings_update' && $_SERVER['REQUEST_METHOD']==='POST') {
    require_admin(); $d=body(); set_setting('public_registration',!empty($d['public_registration'])?'1':'0'); json_out(['ok'=>true]);
}

if ($action === 'download') {
    $id=(int)($_GET['id']??0); $q=db()->prepare('SELECT m.* FROM messages m JOIN conversation_members cm ON cm.conversation_id=m.conversation_id WHERE m.id=? AND cm.user_id=?'); $q->execute([$id,$me['id']]); $m=$q->fetch();
    if(!$m || !$m['attachment_path']) { http_response_code(404); exit; }
    $path=UPLOAD_DIR.'/'.basename((string)$m['attachment_path']); if(!is_file($path)){http_response_code(404);exit;}
    header('Content-Type: '.$m['attachment_mime']); header('X-Content-Type-Options: nosniff'); header('Content-Disposition: attachment; filename="'.rawurlencode((string)$m['attachment_name']).'"'); header('Content-Length: '.filesize($path)); readfile($path); exit;
}
json_out(['error'=>'Unknown action.'],404);
