<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/packing.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: login.php?return=' . rawurlencode('packing-lists.php'), true, 303);
    exit;
}

womgo_ensure_packing_schema($pdo);

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'create') {
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($name === '') {
            $error = 'Give your packing list a name.';
        } else {
            $newId = womgo_create_packing_list($pdo, $user['id'], $name);
            if ($newId !== null) {
                header('Location: packing-list.php?id=' . rawurlencode($newId), true, 303);
                exit;
            }
            $error = 'Could not create the list. Please try again.';
        }
    } elseif ($action === 'delete') {
        $listId = womgo_parse_uuid_param($_POST['list_id'] ?? '');
        if ($listId !== null) {
            womgo_delete_packing_list($pdo, $listId, $user['id']);
        }
        header('Location: packing-lists.php', true, 303);
        exit;
    } elseif ($action === 'copy') {
        $listId = womgo_parse_uuid_param($_POST['list_id'] ?? '');
        $newId = $listId !== null ? womgo_copy_packing_list($pdo, $listId, $user['id']) : null;
        if ($newId !== null) {
            header('Location: packing-list.php?id=' . rawurlencode($newId), true, 303);
            exit;
        }
        header('Location: packing-lists.php', true, 303);
        exit;
    }
}

$lists = womgo_list_packing_lists($pdo, $user['id']);

womgo_layout_start([
    'title' => 'Packing lists — womgo',
    'brandWordmark' => true,
]);
?>
<div class="page-header-row">
    <div>
        <h1 class="page-title">Packing lists</h1>
        <p class="page-subtitle">Build reusable checklists with sections and items, and tick things off as you pack.</p>
    </div>
    <button type="button" class="btn" id="packingNewBtn" aria-haspopup="dialog" aria-controls="packingNewDialog">+ New list</button>
</div>

<?php if ($error !== '') {
    womgo_flash('err', $error);
} ?>

<?php if ($lists === []) { ?>
<div class="trips-empty">
    <h2>No packing lists yet</h2>
    <p>Create a list for your next trip — group items into sections like “Clothes”, “Toiletries” or “Documents”.</p>
    <p style="margin-top:1rem"><button type="button" class="btn" id="packingNewBtnEmpty">Create my first list</button></p>
</div>
<?php } else { ?>
<ul class="packing-lists">
    <?php foreach ($lists as $l) {
        $idQ = rawurlencode($l['id']);
        $total = $l['item_count'];
        $done = $l['checked_count'];
        $pct = $total > 0 ? (int) round($done / $total * 100) : 0;
        ?>
    <li class="packing-list-card">
        <a class="packing-list-card__main" href="packing-list.php?id=<?php echo $idQ; ?>">
            <h2 class="packing-list-card__name"><?php echo womgo_h($l['name']); ?></h2>
            <p class="packing-list-card__meta">
                <?php echo (int) $l['section_count']; ?> section<?php echo $l['section_count'] === 1 ? '' : 's'; ?>
                · <?php echo $done; ?>/<?php echo $total; ?> packed
            </p>
            <span class="packing-progress" aria-hidden="true">
                <span class="packing-progress__bar" style="width:<?php echo $pct; ?>%"></span>
            </span>
        </a>
        <div class="packing-list-card__actions">
            <form method="post" action="packing-lists.php" class="packing-inline-form">
                <input type="hidden" name="action" value="copy">
                <input type="hidden" name="list_id" value="<?php echo womgo_h($l['id']); ?>">
                <button type="submit" class="packing-icon-btn" aria-label="Copy list" title="Copy list">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                        <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
                    </svg>
                </button>
            </form>
            <form method="post" action="packing-lists.php" class="packing-inline-form"
                  onsubmit="return confirm('Delete the list &quot;<?php echo womgo_h(addslashes($l['name'])); ?>&quot; and all its items?');">
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="list_id" value="<?php echo womgo_h($l['id']); ?>">
                <button type="submit" class="packing-icon-btn" aria-label="Delete list" title="Delete list">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M3 6h18"/>
                        <path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
                        <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
                        <line x1="10" x2="10" y1="11" y2="17"/>
                        <line x1="14" x2="14" y1="11" y2="17"/>
                    </svg>
                </button>
            </form>
        </div>
    </li>
    <?php } ?>
</ul>
<?php } ?>

<dialog class="trip-notif-dialog" id="packingNewDialog" aria-labelledby="packingNewTitle">
    <form method="post" action="packing-lists.php" class="trip-notif-dialog__inner">
        <div class="trip-notif-dialog__head">
            <h2 id="packingNewTitle" class="trip-notif-dialog__title">New packing list</h2>
            <button type="button" class="trip-notif-dialog__close" id="packingNewClose" aria-label="Close">&times;</button>
        </div>
        <input type="hidden" name="action" value="create">
        <div class="field" style="margin-bottom:0.75rem">
            <label for="packing_list_name">List name</label>
            <input type="text" id="packing_list_name" name="name" required maxlength="160"
                   placeholder="e.g. Summer holiday" autocomplete="off">
        </div>
        <div class="btn-row" style="margin-top:1rem;justify-content:flex-end">
            <button type="button" class="btn secondary" id="packingNewCancel">Cancel</button>
            <button type="submit" class="btn">Create list</button>
        </div>
    </form>
</dialog>
<script>
(function () {
    var dlg = document.getElementById('packingNewDialog');
    if (!dlg) { return; }
    var openers = [document.getElementById('packingNewBtn'), document.getElementById('packingNewBtnEmpty')];
    var input = document.getElementById('packing_list_name');
    function open() {
        if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
        if (input) { setTimeout(function () { input.focus(); }, 30); }
    }
    function close() {
        if (typeof dlg.close === 'function') { dlg.close(); } else { dlg.removeAttribute('open'); }
    }
    openers.forEach(function (b) { if (b) { b.addEventListener('click', open); } });
    var cancel = document.getElementById('packingNewCancel');
    var closeBtn = document.getElementById('packingNewClose');
    if (cancel) { cancel.addEventListener('click', close); }
    if (closeBtn) { closeBtn.addEventListener('click', close); }
    dlg.addEventListener('click', function (e) { if (e.target === dlg) { close(); } });
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
})();
</script>
<?php
womgo_layout_end();
