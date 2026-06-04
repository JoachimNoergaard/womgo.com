<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/trips.php';
require_once __DIR__ . '/includes/layout.php';

$pdo = womgo_pdo();
$return = womgo_safe_return_target((string) ($_GET['return'] ?? 'index.php'));

if (womgo_current_user_id() !== null) {
    header('Location: ' . $return, true, 303);
    exit;
}

$error = '';
$flashOk = '';
$verifyErr = (string) ($_GET['verify_err'] ?? '');
$loginLinkSentEmail = '';
$verifyNotYet = false;
$showRegisterPrompt = false;
$formLoginEmail = (string) ($_GET['email'] ?? '');

$pendingVerify = $_SESSION['womgo_pending_verify'] ?? null;
$awaitingLoginVerify = is_array($pendingVerify) && ($pendingVerify['kind'] ?? '') === 'login';
if ($awaitingLoginVerify) {
    $loginLinkSentEmail = (string) ($pendingVerify['email'] ?? '');
}

if (!empty($_SESSION['womgo_flash_login_cancelled'])) {
    $flashOk = 'Sign-in cancelled — you can try again with a different email.';
    unset($_SESSION['womgo_flash_login_cancelled']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['login_action'] ?? '');

    if ($action === 'send_link') {
        $formLoginEmail = trim((string) ($_POST['login_email'] ?? ''));
        $rememberDevice = womgo_post_wants_remember_device();
        if ($formLoginEmail === '' || filter_var($formLoginEmail, FILTER_VALIDATE_EMAIL) === false) {
            $error = 'Please enter a valid email address.';
        } else {
            $user = womgo_find_user_by_email($pdo, $formLoginEmail);
            if ($user === null) {
                $error = 'We don\'t have an account for that email yet.';
                $showRegisterPrompt = true;
            } else {
                try {
                    $issued = womgo_login_token_issue($pdo, $user['id'], $rememberDevice, $return);
                    $plain = $issued['plain'];
                    $send = womgo_login_token_send_email($user['email'], $user['name'], $plain);
                    if (!$send['ok']) {
                        $error = 'Could not send the email: ' . $send['error'];
                    } else {
                        $tokenId = $issued['id'];
                        $_SESSION['womgo_pending_verify'] = [
                            'kind' => 'login',
                            'id' => $tokenId,
                            'email' => $user['email'],
                            'return' => $return,
                        ];
                        $loginLinkSentEmail = $user['email'];
                        $awaitingLoginVerify = true;
                    }
                } catch (PDOException $e) {
                    $error = 'Could not save the sign-in token — please try again.';
                }
            }
        }
    } elseif ($action === 'verify_check') {
        $result = womgo_login_pending_verify_check($pdo);
        if (womgo_wants_json_response()) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($result['status'] === 'verified') {
            header('Location: ' . $result['redirect'], true, 303);
            exit;
        }
        $manualVerify = isset($_POST['verify_manual']);
        if ($result['status'] === 'pending') {
            if ($manualVerify) {
                $verifyNotYet = true;
            }
            $pv = $_SESSION['womgo_pending_verify'] ?? null;
            if (is_array($pv)) {
                $loginLinkSentEmail = (string) ($pv['email'] ?? $loginLinkSentEmail);
            }
        } elseif ($manualVerify) {
            $error = $result['message'];
        }
    } elseif ($action === 'cancel_login') {
        $pv = $_SESSION['womgo_pending_verify'] ?? null;
        if (is_array($pv) && ($pv['kind'] ?? '') === 'login') {
            unset($_SESSION['womgo_pending_verify']);
            $_SESSION['womgo_flash_login_cancelled'] = true;
        }
        header('Location: login.php?return=' . rawurlencode($return), true, 303);
        exit;
    }
}

$returnQ = htmlspecialchars(rawurlencode($return), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$registerHref = 'register.php?return=' . rawurlencode($return);
$registerHrefEsc = htmlspecialchars($registerHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$registerWithEmailHref = $formLoginEmail !== ''
    ? $registerHref . '&email=' . rawurlencode($formLoginEmail) . '&from=login'
    : $registerHref;
$registerWithEmailHrefEsc = htmlspecialchars($registerWithEmailHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

womgo_layout_start([
    'title' => 'Sign in — womgo',
    'bodyClass' => 'auth-page login-page ' . womgo_auth_background_class(),
    'hideHeader' => true,
]);
?>
<div class="auth-shell">
    <div class="auth-card">
        <div class="auth-brand auth-brand--wordmark">
            <?php echo womgo_brand_lockup_html('auth'); ?>
        </div>

        <?php if ($flashOk !== '') {
            womgo_flash('ok', $flashOk);
        } ?>
        <?php if ($verifyErr === 'expired') {
            womgo_flash('err', 'That sign-in link has expired — please request a new one below.');
        } elseif ($verifyErr === 'used') {
            womgo_flash('err', 'That sign-in link has already been used.');
        } elseif ($verifyErr === 'invalid') {
            womgo_flash('err', 'That sign-in link is not valid.');
        } elseif ($verifyErr === 'conflict') {
            womgo_flash('err', 'That email is already linked to another account.');
        } ?>

        <?php if ($error !== '') {
            womgo_flash('err', $error);
        } ?>

        <?php if ($awaitingLoginVerify) {
            $verifyPollDurationMs = (int) WOMGO_LOGIN_TOKEN_TTL_MINUTES * 60 * 1000;
            ?>
        <h1 class="auth-title">Check your email</h1>
        <p class="auth-sub">We sent a sign-in link to <strong><?php echo womgo_h($loginLinkSentEmail); ?></strong>. Open it on your phone or any device — keep this page open on your computer and we'll sign you in here automatically.</p>
        <p class="auth-hint auth-verify-poll-status" id="authVerifyPollStatus" aria-live="polite">Waiting for you to open the link…</p>

        <form method="post" action="login.php?return=<?php echo $returnQ; ?>" id="authVerifyPollForm"
            data-verify-poll-duration-ms="<?php echo $verifyPollDurationMs; ?>"
            data-verify-poll-interval-ms="5000"
            style="margin:0 0 0.75rem">
            <input type="hidden" name="login_action" value="verify_check">
            <button class="btn block" type="submit" name="verify_manual" value="1">I've clicked the link</button>
        </form>
        <?php if ($verifyNotYet) {
            womgo_flash('err', 'We haven\'t seen the link being opened yet. Open the email and click the button, then try again.');
        } ?>
        <p class="auth-hint">The link expires after <?php echo (int) WOMGO_LOGIN_TOKEN_TTL_MINUTES; ?> minutes. Didn't get the email? Check spam, or
            <a href="<?php echo htmlspecialchars('login.php?return=' . rawurlencode($return), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>">try again</a>.</p>

        <form method="post" action="login.php?return=<?php echo $returnQ; ?>" style="margin:0.75rem 0 0">
            <input type="hidden" name="login_action" value="cancel_login">
            <button type="submit" class="btn secondary block">Use a different email</button>
        </form>
        <?php } else { ?>
        <h1 class="auth-title">Sign in to plan your next trip</h1>
        <p class="auth-sub">Enter your email and we'll send you a sign-in link.</p>
        <form method="post" action="login.php?return=<?php echo $returnQ; ?>" novalidate>
            <input type="hidden" name="login_action" value="send_link">
            <div class="field">
                <label for="login_email">Email address</label>
                <input type="email" id="login_email" name="login_email" required maxlength="255"
                    autocomplete="email" inputmode="email"
                    value="<?php echo womgo_h($formLoginEmail); ?>"
                    placeholder="you@example.com" autofocus>
            </div>
            <div class="field">
                <label class="check-row">
                    <input type="checkbox" name="stay_logged_in" value="1">
                    <span>Keep me signed in on this device</span>
                </label>
            </div>
            <?php if ($showRegisterPrompt) { ?>
                <div class="auth-register-offer">
                    <p>No account for <strong><?php echo womgo_h($formLoginEmail); ?></strong> yet.</p>
                    <a class="btn secondary block" href="<?php echo $registerWithEmailHrefEsc; ?>">Create account with this email</a>
                </div>
            <?php } ?>
            <button class="btn block" type="submit">Send me a sign-in link</button>
        </form>
        <p class="auth-hint" style="margin-top:1rem">New to womgo? <a href="<?php echo $registerHrefEsc; ?>">Create an account</a>.</p>
        <?php } ?>
    </div>
</div>
<?php
$loginScripts = ['assets/auth-remember.js'];
if ($awaitingLoginVerify) {
    $loginScripts[] = 'assets/auth-verify-poll.js';
}
womgo_layout_end(['scripts' => $loginScripts]);
