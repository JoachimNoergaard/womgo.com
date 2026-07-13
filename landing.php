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
    $flashOk = womgo_t('login.cancelled');
    unset($_SESSION['womgo_flash_login_cancelled']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['login_action'] ?? '');

    if ($action === 'send_link') {
        $formLoginEmail = trim((string) ($_POST['login_email'] ?? ''));
        $rememberDevice = womgo_post_wants_remember_device();
        if ($formLoginEmail === '' || filter_var($formLoginEmail, FILTER_VALIDATE_EMAIL) === false) {
            $error = womgo_t('login.err_email');
        } else {
            $user = womgo_find_user_by_email($pdo, $formLoginEmail);
            if ($user === null) {
                $error = womgo_t('login.err_no_account');
                $showRegisterPrompt = true;
            } else {
                try {
                    $issued = womgo_login_token_issue($pdo, $user['id'], $rememberDevice, $return);
                    $plain = $issued['plain'];
                    $send = womgo_login_token_send_email($user['email'], $user['name'], $plain, womgo_user_locale_for_id($pdo, $user['id']) ?? womgo_locale());
                    if (!$send['ok']) {
                        $error = womgo_t('login.err_send', ['error' => $send['error']]);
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
                    $error = womgo_t('login.err_token');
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
        header('Location: landing.php?return=' . rawurlencode($return), true, 303);
        exit;
    }
}

$landingHref = 'landing.php?return=' . rawurlencode($return);
$landingHrefEsc = htmlspecialchars($landingHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$returnQ = htmlspecialchars(rawurlencode($return), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$registerHref = 'register.php?return=' . rawurlencode($return);
$registerHrefEsc = htmlspecialchars($registerHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$registerWithEmailHref = $formLoginEmail !== ''
    ? $registerHref . '&email=' . rawurlencode($formLoginEmail) . '&from=login'
    : $registerHref;
$registerWithEmailHrefEsc = htmlspecialchars($registerWithEmailHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

womgo_layout_start([
    'title' => womgo_t('landing.title'),
    'bodyClass' => 'auth-page login-page landing-page ' . womgo_auth_background_class(),
    'hideHeader' => true,
]);
?>
<div class="landing-shell">
    <section class="landing-intro" aria-labelledby="landing-title">
        <div class="landing-brand">
            <?php echo womgo_brand_lockup_html('auth'); ?>
        </div>
        <h1 class="landing-title" id="landing-title"><?php echo womgo_te('landing.title'); ?></h1>
        <p class="landing-lead"><?php echo womgo_te('landing.lead'); ?></p>
        <ul class="landing-features">
            <li><?php echo womgo_te('landing.feature_trips'); ?></li>
            <li><?php echo womgo_te('landing.feature_packing'); ?></li>
            <li><?php echo womgo_te('landing.feature_currency'); ?></li>
        </ul>
    </section>

    <section class="auth-card landing-auth" id="sign-in" aria-labelledby="landing-sign-in-heading">
        <?php if ($flashOk !== '') {
            womgo_flash('ok', $flashOk);
        } ?>
        <?php if ($verifyErr === 'expired') {
            womgo_flash('err', womgo_t('login.err_link_expired'));
        } elseif ($verifyErr === 'used') {
            womgo_flash('err', womgo_t('login.err_link_used'));
        } elseif ($verifyErr === 'invalid') {
            womgo_flash('err', womgo_t('login.err_link_invalid'));
        } elseif ($verifyErr === 'conflict') {
            womgo_flash('err', womgo_t('login.err_link_conflict'));
        } ?>

        <?php if ($error !== '') {
            womgo_flash('err', $error);
        } ?>

        <?php if ($awaitingLoginVerify) {
            $verifyPollDurationMs = (int) WOMGO_LOGIN_TOKEN_TTL_MINUTES * 60 * 1000;
            ?>
        <h2 class="auth-title" id="landing-sign-in-heading"><?php echo womgo_te('login.check_email'); ?></h2>
        <p class="auth-sub"><?php echo womgo_t('login.sent_to', ['email' => '<strong>' . womgo_h($loginLinkSentEmail) . '</strong>']); ?></p>
        <p class="auth-hint auth-verify-poll-status" id="authVerifyPollStatus" aria-live="polite"><?php echo womgo_te('login.waiting'); ?></p>

        <form method="post" action="<?php echo $landingHrefEsc; ?>" id="authVerifyPollForm"
            data-verify-poll-duration-ms="<?php echo $verifyPollDurationMs; ?>"
            data-verify-poll-interval-ms="5000"
            style="margin:0 0 0.75rem">
            <input type="hidden" name="login_action" value="verify_check">
            <button class="btn block" type="submit" name="verify_manual" value="1"><?php echo womgo_te('login.clicked'); ?></button>
        </form>
        <?php if ($verifyNotYet) {
            womgo_flash('err', womgo_t('login.not_seen'));
        } ?>
        <p class="auth-hint"><?php echo womgo_t('login.expires', [
            'minutes' => (int) WOMGO_LOGIN_TOKEN_TTL_MINUTES,
            'link' => '<a href="' . $landingHrefEsc . '">' . womgo_te('login.try_again') . '</a>',
        ]); ?></p>

        <form method="post" action="<?php echo $landingHrefEsc; ?>" style="margin:0.75rem 0 0">
            <input type="hidden" name="login_action" value="cancel_login">
            <button type="submit" class="btn secondary block"><?php echo womgo_te('login.use_different'); ?></button>
        </form>
        <?php } else { ?>
        <h2 class="auth-title" id="landing-sign-in-heading"><?php echo womgo_te('login.heading'); ?></h2>
        <p class="auth-sub"><?php echo womgo_te('login.subtitle'); ?></p>
        <form method="post" action="<?php echo $landingHrefEsc; ?>" novalidate>
            <input type="hidden" name="login_action" value="send_link">
            <div class="field">
                <label for="login_email"><?php echo womgo_te('login.email_label'); ?></label>
                <input type="email" id="login_email" name="login_email" required maxlength="255"
                    autocomplete="email" inputmode="email"
                    value="<?php echo womgo_h($formLoginEmail); ?>"
                    placeholder="you@example.com" autofocus>
            </div>
            <div class="field">
                <label class="check-row">
                    <input type="checkbox" name="stay_logged_in" value="1">
                    <span><?php echo womgo_te('login.keep_signed_in'); ?></span>
                </label>
            </div>
            <?php if ($showRegisterPrompt) { ?>
                <div class="auth-register-offer">
                    <p><?php echo womgo_t('login.no_account_for', ['email' => '<strong>' . womgo_h($formLoginEmail) . '</strong>']); ?></p>
                    <a class="btn secondary block" href="<?php echo $registerWithEmailHrefEsc; ?>"><?php echo womgo_te('login.create_with_email'); ?></a>
                </div>
            <?php } ?>
            <button class="btn block" type="submit"><?php echo womgo_te('login.send_link'); ?></button>
        </form>
        <p class="auth-hint" style="margin-top:1rem"><?php echo womgo_t('login.new_here', ['link' => '<a href="' . $registerHrefEsc . '">' . womgo_te('login.create_account') . '</a>']); ?></p>
        <?php } ?>
    </section>
</div>
<?php
$loginScripts = ['assets/auth-remember.js'];
if (isset($_GET['signed_out'])) {
    $loginScripts[] = 'assets/sign-out-cleanup.js';
}
if ($awaitingLoginVerify) {
    $loginScripts[] = 'assets/auth-verify-poll.js';
}
womgo_layout_end(['scripts' => $loginScripts]);
