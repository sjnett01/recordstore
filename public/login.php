<?php
require __DIR__.'/app-bootstrap.php';
if (user()) redirect('account.php');
if(isset($_GET['favourite'])){
    $pending=(int)($_GET['favourite']??0);
    if($pending>0)$_SESSION['pending_favourite_track']=$pending;
}
if (isset($_GET['next'])) {
    $next = (string)$_GET['next'];
    $basePath = rtrim(asset_url(''), '/');
    if ($basePath !== '' && str_starts_with($next, $basePath.'/')) {
        $next = substr($next, strlen($basePath));
    }
    if ($next !== '' && !str_contains($next, '://') && !str_starts_with($next, '//')
        && !str_contains($next, "\\") && !preg_match('/[\x00-\x1f\x7f]/', $next)) {
        $_SESSION['login_next'] = ltrim($next, '/');
    }
}

$err = '';
$notice = '';
$stage = 'email';
$email = strtolower(trim((string)($_POST['email'] ?? ($_SESSION['otp_login_email'] ?? ''))));
$hasMfa = false;

function login_account(string $email): ?array {
    global $pdo;
    $st = $pdo->prepare('SELECT id,is_admin,email_verified_at,disabled_at,banned_at,password_hash,admin_2fa_enabled,admin_2fa_secret FROM users WHERE email=? LIMIT 1');
    $st->execute([$email]);
    return $st->fetch() ?: null;
}

function login_account_available(?array $account): bool {
    return $account && !empty($account['email_verified_at']) && empty($account['disabled_at']) && empty($account['banned_at']);
}

function login_admin_mfa(?array $account): bool {
    return !empty($account['is_admin']) && (int)$account['admin_2fa_enabled'] === 1;
}

function complete_login(array $account, string $method, bool $mfaVerified = false): never {
    global $pdo;
    session_regenerate_id(true);
    unset($_SESSION['otp_login_email'], $_SESSION['pending_admin_login'], $_SESSION['admin_2fa_verified'], $_SESSION['admin_2fa_return']);
    $id = (int)$account['id'];
    if ($mfaVerified) $_SESSION['admin_2fa_verified'] = 1;
    $_SESSION['user_id'] = $id;
    record_user_session($id);
    save_pending_favourite($id);
    $pdo->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([$id]);
    audit_event('login_success', $id, ['method'=>$method]);
    $destination = $_SESSION['login_next'] ?? (!empty($account['is_admin']) ? 'admin.php' : 'account.php');
    unset($_SESSION['login_next']);
    redirect($destination);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    unset($_SESSION['pending_admin_login']);
} else {
    require_csrf();
    $action = (string)($_POST['action'] ?? 'next');
    try {
        if (login_rate_limited()) {
            http_response_code(429);
            throw new RuntimeException('Too many sign-in attempts. Please wait 15 minutes and try again.');
        }

        if (in_array($action, ['verify_authenticator', 'send_recovery', 'verify_recovery'], true)) {
            $pending = $_SESSION['pending_admin_login'] ?? [];
            $email = (string)($pending['email'] ?? '');
            $account = $email !== '' ? login_account($email) : null;
            if (($pending['expires'] ?? 0) <= time() || !login_account_available($account)
                || !login_admin_mfa($account) || (int)$account['id'] !== ($pending['id'] ?? null)
                || !hash_equals((string)($pending['state'] ?? ''), hash('sha256', $account['password_hash']."\n".$account['admin_2fa_secret']))) {
                unset($_SESSION['pending_admin_login']);
                throw new RuntimeException('Your sign-in attempt has expired. Please start again.');
            }
            $stage = isset($pending['challenge_id']) ? 'recovery' : 'authenticator';
            $code = (string)($_POST['code'] ?? '');
            if ($action === 'verify_authenticator') {
                $stage = 'authenticator';
                if (!preg_match('/^[0-9]{6}$/D', $code) || empty($account['admin_2fa_secret']) || !totp_verify($account['admin_2fa_secret'], $code)) {
                    throw new RuntimeException('That authenticator code is not valid.');
                }
                if (($_POST['trust_device'] ?? '') === '1') {
                    try {
                        remember_admin_device($account);
                    } catch (Throwable $e) {
                        error_log('Could not remember an administrator device.');
                    }
                }
                complete_login($account, 'password_authenticator', true);
            }
            if ($action === 'send_recovery') {
                $challengeId = null;
                if (!request_email_otp($email, 'login', null, $challengeId) || $challengeId === null) {
                    throw new RuntimeException('Could not send a recovery code. Please start again.');
                }
                $_SESSION['pending_admin_login']['challenge_id'] = $challengeId;
                $stage = 'recovery';
                $notice = 'A 6-digit recovery code has been sent.';
            } else {
                $challengeId = $pending['challenge_id'] ?? null;
                if ($challengeId === null || !verify_email_otp($email, 'login', $code, $challengeId)) {
                    throw new RuntimeException('That recovery code is invalid or has expired.');
                }
                complete_login($account, 'password_email_recovery', true);
            }
        } else {
            unset($_SESSION['pending_admin_login']);
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Enter a valid email address.');
            }
            $account = login_account($email);
            $hasMfa = login_account_available($account) && login_admin_mfa($account);
            $_SESSION['otp_login_email'] = $email;

            if ($action === 'next') {
                if ($account && empty($account['email_verified_at'])) {
                    throw new RuntimeException('This account has not been verified. Please complete email verification before signing in.');
                }
                if (login_account_available($account) && !empty($account['is_admin'])) {
                    $stage = $hasMfa ? 'password' : 'admin_choice';
                } else {
                    request_email_otp($email, 'login');
                    $stage = 'verify';
                    $notice = 'If an account exists for that address, a 6-digit sign-in code has been sent.';
                }
            } elseif (in_array($action, ['send_otp', 'resend', 'verify'], true)) {
                if ($hasMfa) {
                    $stage = 'password';
                    throw new RuntimeException('Enter your password to continue.');
                }
                $stage = 'verify';
                if ($action === 'verify') {
                    if (!login_account_available($account) || !verify_email_otp($email, 'login', (string)($_POST['code'] ?? ''))) {
                        throw new RuntimeException('That code is invalid or has expired. Request a new code and try again.');
                    }
                    complete_login($account, 'otp');
                }
                request_email_otp($email, 'login');
                $notice = 'If an account exists for that address, a 6-digit sign-in code has been sent.';
            } elseif (in_array($action, ['show_password', 'admin_password'], true)) {
                if (!login_account_available($account) || empty($account['is_admin'])) {
                    throw new RuntimeException('Password sign-in is available to administrators only.');
                }
                $stage = 'password';
                if ($action === 'admin_password') {
                    $password = (string)($_POST['password'] ?? '');
                    if (empty($account['password_hash']) || !password_verify($password, $account['password_hash'])) {
                        usleep(250000);
                        throw new RuntimeException('Invalid administrator password.');
                    }
                    if (!$hasMfa) complete_login($account, 'password');
                    if (admin_device_is_trusted($account)) complete_login($account, 'password_trusted_device', true);
                    session_regenerate_id(true);
                    $_SESSION['pending_admin_login'] = [
                        'email' => $email,
                        'id' => (int)$account['id'],
                        'expires' => time() + 600,
                        'state' => hash('sha256', $account['password_hash']."\n".$account['admin_2fa_secret']),
                    ];
                    $stage = 'authenticator';
                }
            }
        }
    } catch (Throwable $e) {
        audit_event('login_failed', null, ['method'=>$action,'email'=>$email]);
        $err = $e->getMessage();
    }
}

layout_header('Login'); ?>
<form class="auth panel otp-auth" method="post" data-no-async>
  <span class="kicker">SIGN IN</span>
  <h1>Welcome back</h1>
  <?php if ($err): ?><p class="error"><?=e($err)?></p><?php endif; ?>
  <?php if ($notice): ?><p class="success"><?=e($notice)?></p><?php endif; ?>

  <?php if ($stage === 'email'): ?>
    <p class="muted">Enter your email address to continue.</p>
    <label>Email address<input name="email" type="email" value="<?=e($email)?>" autocomplete="email" required autofocus></label>
    <input type="hidden" name="action" value="next">
    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <button class="button">Next</button>

  <?php elseif ($stage === 'admin_choice'): ?>
    <input type="hidden" name="email" value="<?=e($email)?>">
    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <p class="muted">Administrator account recognised for <strong><?=e($email)?></strong>.</p>
    <p>Choose how you want to sign in.</p>
    <div class="auth-choice-grid">
      <button class="button" type="submit" name="action" value="send_otp">Send email code</button>
      <button class="button secondary" type="submit" name="action" value="show_password">Use password</button>
    </div>
    <p class="otp-actions"><a href="<?=e(url('login.php'))?>">Use another email</a></p>

  <?php elseif ($stage === 'password'): ?>
    <input type="hidden" name="email" value="<?=e($email)?>">
    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <p class="muted">Signing in as <strong><?=e($email)?></strong></p>
    <label>Password<input name="password" type="password" autocomplete="current-password" required autofocus></label>
    <button class="button" type="submit" name="action" value="admin_password">Sign in with password</button>
    <div class="otp-actions">
      <?php if (!$hasMfa): ?><button class="link-button" type="submit" name="action" value="send_otp" formnovalidate>Use email code instead</button><?php endif; ?>
      <a href="<?=e(url('login.php'))?>">Use another email</a>
    </div>


  <?php elseif ($stage === 'authenticator' || $stage === 'recovery'): ?>
    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <?php if ($stage === 'authenticator'): ?>
      <p class="muted">Enter the six-digit code from your authenticator app.</p>
      <label>Authenticator code<input class="otp-code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus></label>
      <label class="check"><input type="checkbox" name="trust_device" value="1"> Trust this browser for 30 days</label>
      <small>Use this only on a device you control. You’ll still need your password.</small>
      <button class="button" name="action" value="verify_authenticator">Verify &amp; sign in</button>
    <?php else: ?>
      <p class="muted">Enter the six-digit recovery code sent to <strong><?=e($email)?></strong>.</p>
      <label>Email recovery code<input class="otp-code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus></label>
      <button class="button" name="action" value="verify_recovery">Verify &amp; sign in</button>
    <?php endif; ?>
    <div class="otp-actions">
      <button class="link-button" name="action" value="send_recovery" formnovalidate><?= $stage === 'authenticator' ? 'Don’t have access to my authenticator?' : 'Send a new recovery code' ?></button>
      <a href="<?=e(url('login.php'))?>">Start again</a>
    </div>
  <?php else: ?>
    <input type="hidden" name="email" value="<?=e($email)?>">
    <input type="hidden" name="csrf" value="<?=e(csrf_token())?>">
    <p class="muted">Enter the 6-digit code sent to <strong><?=e($email)?></strong>.</p>
    <label>6-digit code<input class="otp-code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" placeholder="000000" required autofocus></label>
    <button class="button" type="submit" name="action" value="verify">Verify &amp; sign in</button>
    <div class="otp-actions">
      <button class="link-button" type="submit" name="action" value="resend" formnovalidate>Send a new code</button>
      <a href="<?=e(url('login.php'))?>">Use another email</a>
    </div>
  <?php endif; ?>

  <p>New to <?=e(site_name())?>? <a href="<?=e(url('register.php'))?>">Create account</a></p>
</form>
<?php layout_footer();
