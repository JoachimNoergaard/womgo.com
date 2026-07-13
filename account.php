<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/users.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: landing.php?return=' . rawurlencode('account.php'), true, 303);
    exit;
}

$userId = (string) $user['id'];
$error = '';
$formName = (string) $user['name'];
$formEmail = (string) $user['email'];
$formPhone = (string) ($user['phone'] ?? '');
$pendingEmail = womgo_user_pending_email_change();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['account_action'] ?? '');
    if ($action === 'cancel_email_change' && $pendingEmail !== null) {
        womgo_email_change_token_cancel($pdo, $pendingEmail['id'], $userId);
        womgo_user_clear_pending_email_change();
        header('Location: account.php?flash=email_cancelled', true, 303);
        exit;
    }
    if ($action === 'save') {
        $formName = trim((string) ($_POST['name'] ?? ''));
        $formEmail = trim((string) ($_POST['email'] ?? ''));
        $formPhone = trim((string) ($_POST['phone'] ?? ''));

        $profileResult = womgo_user_update_name_and_phone($pdo, $userId, $formName, $formPhone);
        if (!$profileResult['ok']) {
            $error = $profileResult['error'];
        } elseif ($formEmail === '' || filter_var($formEmail, FILTER_VALIDATE_EMAIL) === false) {
            $error = womgo_t('account.err_email');
        } else {
            $newEmailNorm = womgo_user_normalize_email($formEmail);
            $currentEmailNorm = womgo_user_normalize_email((string) $user['email']);

            if ($newEmailNorm === $currentEmailNorm) {
                $GLOBALS['womgo_cached_user_row'] = null;
                header('Location: account.php?flash=saved', true, 303);
                exit;
            }

            $existing = womgo_user_find_by_email($pdo, $newEmailNorm);
            if ($existing !== null && $existing['id'] !== $userId) {
                $error = womgo_t('account.err_email_in_use');
            } else {
                try {
                    $issued = womgo_email_change_token_issue($pdo, $userId, $newEmailNorm);
                } catch (Throwable $e) {
                    $error = womgo_t('account.err_email_token');
                    $issued = null;
                }
                if ($issued !== null) {
                    $send = womgo_email_change_send_email(
                        $newEmailNorm,
                        $formName,
                        $issued['plain'],
                        $user['locale'] ?? null
                    );
                    if (!$send['ok']) {
                        $error = womgo_t('account.err_email_send', ['error' => (string) ($send['error'] ?? '')]);
                    } else {
                        $_SESSION['womgo_pending_email_change'] = [
                            'id' => $issued['id'],
                            'email' => $newEmailNorm,
                        ];
                        $GLOBALS['womgo_cached_user_row'] = null;
                        header('Location: account.php?flash=email_pending&email=' . rawurlencode($newEmailNorm), true, 303);
                        exit;
                    }
                }
            }
        }
    }
}

$user = womgo_current_user_row($pdo);
if ($user !== null) {
    if ($error === '') {
        $formName = (string) $user['name'];
        $formPhone = (string) ($user['phone'] ?? '');
    }
    $formEmail = (string) $user['email'];
}
$pendingEmail = womgo_user_pending_email_change();

$flash = (string) ($_GET['flash'] ?? '');
$flashEmail = trim((string) ($_GET['email'] ?? ''));
$verifyErr = (string) ($_GET['verify_err'] ?? '');

womgo_layout_start([
    'title' => womgo_t('account.page_title'),
    'brandWordmark' => true,
]);
?>
<div class="page-header-row">
    <div>
        <h1 class="page-title"><?php echo womgo_te('account.page_heading'); ?></h1>
        <p class="page-subtitle"><?php echo womgo_te('account.intro'); ?></p>
    </div>
</div>

<?php
if ($flash === 'saved') {
    womgo_flash('ok', womgo_t('account.saved'));
} elseif ($flash === 'email_pending' && $flashEmail !== '') {
    womgo_flash('ok', womgo_t('account.email_pending', ['email' => $flashEmail]));
} elseif ($flash === 'email_changed') {
    womgo_flash('ok', womgo_t('account.email_changed'));
} elseif ($flash === 'email_cancelled') {
    womgo_flash('ok', womgo_t('account.email_cancelled'));
} elseif ($verifyErr !== '') {
    $verifyKey = 'account.verify_err_' . $verifyErr;
    $verifyMsg = womgo_t($verifyKey);
    if ($verifyMsg === $verifyKey) {
        $verifyMsg = womgo_t('account.verify_err_invalid');
    }
    womgo_flash('err', $verifyMsg);
} elseif ($error !== '') {
    womgo_flash('err', $error);
}

if ($pendingEmail !== null && $flash !== 'email_pending') {
    echo '<p class="flash flash-ok">' . womgo_h(womgo_t('account.email_pending', ['email' => $pendingEmail['email']])) . '</p>';
}
?>

<div class="card card-lg">
    <form method="post" action="account.php">
        <input type="hidden" name="account_action" value="save">
        <div class="field">
            <label for="accountName"><?php echo womgo_te('register.your_name'); ?></label>
            <input type="text" id="accountName" name="name" required maxlength="120" autocomplete="name"
                value="<?php echo womgo_h($formName); ?>">
        </div>
        <div class="field">
            <label for="accountEmail"><?php echo womgo_te('register.email'); ?></label>
            <input type="email" id="accountEmail" name="email" required maxlength="255" autocomplete="email"
                value="<?php echo womgo_h($formEmail); ?>">
            <?php if ($pendingEmail !== null) { ?>
            <p class="hint" style="margin:0.35rem 0 0"><?php echo womgo_te('account.email_pending_hint'); ?></p>
            <?php } else { ?>
            <p class="hint" style="margin:0.35rem 0 0"><?php echo womgo_te('account.email_change_hint'); ?></p>
            <?php } ?>
        </div>
        <div class="field">
            <label for="accountPhone"><?php echo womgo_te('account.phone'); ?>
                <span class="muted" style="font-weight:400"> <?php echo womgo_te('account.phone_optional'); ?></span>
            </label>
            <input type="tel" id="accountPhone" name="phone" maxlength="32" inputmode="tel" autocomplete="tel"
                placeholder="<?php echo womgo_h(womgo_t('account.phone_placeholder')); ?>"
                value="<?php echo womgo_h($formPhone); ?>">
            <p class="hint" style="margin:0.35rem 0 0"><?php echo womgo_te('account.phone_hint'); ?></p>
        </div>
        <div class="btn-row">
            <button type="submit" class="btn"><?php echo womgo_te('common.save'); ?></button>
            <a class="btn secondary" href="index.php"><?php echo womgo_te('common.cancel'); ?></a>
        </div>
    </form>
</div>

<?php if ($pendingEmail !== null) { ?>
<div class="card card-lg" style="margin-top:1rem">
    <form method="post" action="account.php">
        <input type="hidden" name="account_action" value="cancel_email_change">
        <p class="hint" style="margin-top:0"><?php echo womgo_te('account.email_cancel_intro'); ?></p>
        <button type="submit" class="btn secondary"><?php echo womgo_te('account.email_cancel'); ?></button>
    </form>
</div>
<?php } ?>

<div class="card card-lg" style="margin-top:1rem">
    <a class="btn secondary block" href="logout.php"><?php echo womgo_te('account.sign_out'); ?></a>
</div>
<?php
womgo_layout_end();
