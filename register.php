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
$formName = '';
$formEmail = trim((string) ($_GET['email'] ?? ''));
if ($formEmail !== '' && filter_var($formEmail, FILTER_VALIDATE_EMAIL) === false) {
    $formEmail = '';
}
$formEmailFromLogin = $formEmail !== '' && (string) ($_GET['from'] ?? '') === 'login';
$focusNameField = $formEmail !== '';
$verificationSentEmail = '';
$verifyNotYet = false;

$pendingVerify = $_SESSION['womgo_pending_verify'] ?? null;
$awaitingRegisterVerify = is_array($pendingVerify) && ($pendingVerify['kind'] ?? '') === 'register';
if ($awaitingRegisterVerify) {
    $verificationSentEmail = (string) ($pendingVerify['email'] ?? '');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['register_action'] ?? '');

    if ($action === 'send_link') {
        $formName = trim((string) ($_POST['name'] ?? ''));
        $formEmail = trim((string) ($_POST['email'] ?? ''));
        $rememberDevice = womgo_post_wants_remember_device();

        if ($formName === '') {
            $error = womgo_t('register.err_name');
        } elseif ($formEmail === '' || filter_var($formEmail, FILTER_VALIDATE_EMAIL) === false) {
            $error = womgo_t('register.err_email');
        } else {
            $emailNorm = womgo_normalize_email($formEmail);
            $existing = womgo_find_user_by_email($pdo, $emailNorm);
            if ($existing !== null) {
                try {
                    $pdo->prepare('UPDATE users SET name = ? WHERE id = ? AND name = \'\'')->execute([
                        mb_substr($formName, 0, 120),
                        $existing['id'],
                    ]);
                    $issued = womgo_login_token_issue($pdo, $existing['id'], $rememberDevice, $return);
                    $send = womgo_login_token_send_email($existing['email'], $existing['name'] !== '' ? $existing['name'] : $formName, $issued['plain'], womgo_user_locale_for_id($pdo, $existing['id']) ?? womgo_locale());
                    if (!$send['ok']) {
                        $error = womgo_t('register.err_send', ['error' => $send['error']]);
                    } else {
                        $tokenId = $issued['id'];
                        $_SESSION['womgo_pending_verify'] = [
                            'kind' => 'login',
                            'id' => $tokenId,
                            'email' => $existing['email'],
                            'return' => $return,
                        ];
                        $loginHref = 'landing.php?return=' . rawurlencode($return);
                        header('Location: ' . $loginHref, true, 303);
                        exit;
                    }
                } catch (PDOException $e) {
                    $error = womgo_t('register.err_save_account');
                }
            } else {
                try {
                    $issued = womgo_pending_registration_issue($pdo, $formName, $emailNorm, $rememberDevice, $return);
                    $send = womgo_pending_registration_send_email($emailNorm, $formName, $issued['plain'], womgo_locale());
                    if (!$send['ok']) {
                        $error = womgo_t('register.err_send', ['error' => $send['error']]);
                    } else {
                        $pendingId = $issued['id'];
                        $_SESSION['womgo_pending_verify'] = [
                            'kind' => 'register',
                            'id' => $pendingId,
                            'email' => $emailNorm,
                            'return' => $return,
                        ];
                        $verificationSentEmail = $emailNorm;
                        $awaitingRegisterVerify = true;
                    }
                } catch (PDOException $e) {
                    $error = womgo_t('register.err_save_registration');
                }
            }
        }
    } elseif ($action === 'verify_check') {
        $result = womgo_register_pending_verify_check($pdo);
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
                $verificationSentEmail = (string) ($pv['email'] ?? $verificationSentEmail);
            }
        } elseif ($manualVerify) {
            $error = $result['message'];
        }
    } elseif ($action === 'cancel') {
        $pv = $_SESSION['womgo_pending_verify'] ?? null;
        if (is_array($pv) && ($pv['kind'] ?? '') === 'register') {
            unset($_SESSION['womgo_pending_verify']);
        }
        header('Location: register.php?return=' . rawurlencode($return), true, 303);
        exit;
    }
}

$returnQ = htmlspecialchars(rawurlencode($return), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$loginHref = 'landing.php?return=' . rawurlencode($return);
if ($formEmail !== '') {
    $loginHref .= '&email=' . rawurlencode($formEmail);
}
$loginHrefEsc = htmlspecialchars($loginHref, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

womgo_layout_start([
    'title' => womgo_t('register.title'),
    'bodyClass' => 'auth-page login-page ' . womgo_auth_background_class(),
    'hideHeader' => true,
]);
?>
<div class="auth-shell">
    <div class="auth-card">
        <div class="auth-brand auth-brand--wordmark">
            <?php echo womgo_brand_lockup_html('auth'); ?>
        </div>

        <?php if ($error !== '') {
            womgo_flash('err', $error);
        } elseif ($formEmailFromLogin && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            womgo_flash('ok', womgo_t('register.email_prefilled'));
        } ?>

        <?php if ($awaitingRegisterVerify) {
            $verifyPollDurationMs = (int) WOMGO_PENDING_REGISTRATION_TTL_MINUTES * 60 * 1000;
            ?>
        <h1 class="auth-title"><?php echo womgo_te('register.check_email_title'); ?></h1>
        <p class="auth-sub"><?php echo womgo_t('register.check_email_body', ['email' => '<strong>' . womgo_h($verificationSentEmail) . '</strong>']); ?></p>
        <p class="auth-hint auth-verify-poll-status" id="authVerifyPollStatus" aria-live="polite"><?php echo womgo_te('register.waiting'); ?></p>

        <form method="post" action="register.php?return=<?php echo $returnQ; ?>" id="authVerifyPollForm"
            data-verify-poll-duration-ms="<?php echo $verifyPollDurationMs; ?>"
            data-verify-poll-interval-ms="5000"
            style="margin:0 0 0.75rem">
            <input type="hidden" name="register_action" value="verify_check">
            <button class="btn block" type="submit" name="verify_manual" value="1"><?php echo womgo_te('register.clicked_link'); ?></button>
        </form>
        <?php if ($verifyNotYet) {
            womgo_flash('err', womgo_t('register.not_seen_yet'));
        } ?>
        <p class="auth-hint"><?php echo womgo_t('register.link_expires', [
            'minutes' => (int) WOMGO_PENDING_REGISTRATION_TTL_MINUTES,
            'link' => '<a href="' . htmlspecialchars('register.php?return=' . rawurlencode($return), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '">' . womgo_te('register.try_again') . '</a>',
        ]); ?></p>

        <form method="post" action="register.php?return=<?php echo $returnQ; ?>" style="margin:0.75rem 0 0">
            <input type="hidden" name="register_action" value="cancel">
            <button type="submit" class="btn secondary block"><?php echo womgo_te('register.use_different'); ?></button>
        </form>
        <?php } else { ?>
        <h1 class="auth-title"><?php echo womgo_te('register.title'); ?></h1>
        <p class="auth-sub"><?php echo womgo_te('register.intro'); ?></p>
        <form method="post" action="register.php?return=<?php echo $returnQ; ?>" novalidate>
            <input type="hidden" name="register_action" value="send_link">
            <div class="field">
                <label for="name"><?php echo womgo_te('register.your_name'); ?></label>
                <input type="text" id="name" name="name" required maxlength="120"
                    autocomplete="name"
                    value="<?php echo womgo_h($formName); ?>"
                    placeholder="<?php echo womgo_te('register.name_ph'); ?>"<?php echo $focusNameField ? ' autofocus' : ''; ?>>
            </div>
            <div class="field">
                <label for="email"><?php echo womgo_te('register.email'); ?></label>
                <input type="email" id="email" name="email" required maxlength="255"
                    autocomplete="email" inputmode="email"
                    value="<?php echo womgo_h($formEmail); ?>"
                    placeholder="you@example.com"<?php echo $focusNameField ? '' : ' autofocus'; ?>>
            </div>
            <div class="field">
                <label class="check-row">
                    <input type="checkbox" name="stay_logged_in" value="1">
                    <span><?php echo womgo_te('register.keep_signed_in'); ?></span>
                </label>
            </div>
            <button class="btn block" type="submit"><?php echo womgo_te('register.send_link'); ?></button>
        </form>
        <p class="auth-hint" style="margin-top:1rem"><?php echo womgo_t('register.have_account', ['link' => '<a href="' . $loginHrefEsc . '">' . womgo_te('nav.sign_in') . '</a>']); ?></p>
        <?php } ?>
    </div>
</div>
<?php
$registerScripts = ['assets/auth-remember.js'];
if ($awaitingRegisterVerify) {
    $registerScripts[] = 'assets/auth-verify-poll.js';
}
womgo_layout_end(['scripts' => $registerScripts]);
