<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/packing.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);

womgo_ensure_packing_schema($pdo);

$listId = womgo_parse_uuid_param($_GET['id'] ?? '');
$list = $listId !== null ? womgo_get_packing_list($pdo, $listId) : null;

if ($list === null) {
    header('Location: ' . ($user === null ? 'landing.php' : 'packing-lists.php'), true, 303);
    exit;
}

// Packing lists are open by default: anyone with the URL views read-only,
// only the owner can edit.
$isOwner = $user !== null && $list['user_id'] === $user['id'];
$canEdit = $isOwner;
$redirect = 'packing-list.php?id=' . rawurlencode($list['id']);

// Any signed-in user who can see this list may copy it into their own lists.
if ($user !== null && $_SERVER['REQUEST_METHOD'] === 'POST'
    && (string) ($_POST['action'] ?? '') === 'copy_shared') {
    $newId = $isOwner
        ? womgo_copy_packing_list($pdo, $list['id'], $user['id'])
        : womgo_copy_shared_packing_list($pdo, $list['id'], $user['id']);
    if ($newId !== null) {
        header('Location: packing-list.php?id=' . rawurlencode($newId), true, 303);
        exit;
    }
    header('Location: ' . $redirect, true, 303);
    exit;
}

if ($canEdit && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'rename_list') {
        womgo_rename_packing_list($pdo, $list['id'], $user['id'], (string) ($_POST['name'] ?? ''));
    } elseif ($action === 'reset') {
        womgo_reset_packing_list($pdo, $list['id'], $user['id']);
    } elseif ($action === 'add_section') {
        womgo_add_packing_section($pdo, $list['id'], $user['id'], (string) ($_POST['name'] ?? ''));
    } elseif ($action === 'rename_section') {
        $sid = womgo_parse_uuid_param($_POST['section_id'] ?? '');
        if ($sid !== null) {
            womgo_rename_packing_section($pdo, $sid, $user['id'], (string) ($_POST['name'] ?? ''));
        }
    } elseif ($action === 'delete_section') {
        $sid = womgo_parse_uuid_param($_POST['section_id'] ?? '');
        if ($sid !== null) {
            womgo_delete_packing_section($pdo, $sid, $user['id']);
        }
    } elseif ($action === 'add_item') {
        $sid = womgo_parse_uuid_param($_POST['section_id'] ?? '');
        if ($sid !== null) {
            womgo_add_packing_item($pdo, $sid, $user['id'], (string) ($_POST['name'] ?? ''));
            header('Location: ' . $redirect . '&focus=' . rawurlencode($sid), true, 303);
            exit;
        }
    } elseif ($action === 'rename_item') {
        $iid = womgo_parse_uuid_param($_POST['item_id'] ?? '');
        if ($iid !== null) {
            womgo_rename_packing_item($pdo, $iid, $user['id'], (string) ($_POST['name'] ?? ''));
        }
    } elseif ($action === 'delete_item') {
        $iid = womgo_parse_uuid_param($_POST['item_id'] ?? '');
        if ($iid !== null) {
            womgo_delete_packing_item($pdo, $iid, $user['id']);
        }
    }
    header('Location: ' . $redirect, true, 303);
    exit;
}

$sections = womgo_list_packing_sections($pdo, $list['id']);
$idAttr = womgo_h($list['id']);

$checkedTotal = 0;
foreach ($sections as $s) {
    foreach ($s['items'] as $it) {
        if ($it['is_checked']) {
            $checkedTotal++;
        }
    }
}

/** Render a single packing item <li>. */
$renderPackingItem = function (array $it, string $sid, string $redirect) use ($canEdit): void {
    $iid = womgo_h($it['id']);
    ?>
            <li class="packing-item<?php echo $it['is_checked'] ? ' is-checked' : ''; ?>" data-item-id="<?php echo $iid; ?>">
                <label class="packing-check">
                    <input type="checkbox" class="packing-item-check" data-item-id="<?php echo $iid; ?>"
                           data-section-id="<?php echo $sid; ?>" <?php echo $it['is_checked'] ? 'checked' : ''; ?>
                           <?php echo $canEdit ? '' : 'disabled'; ?>>
                    <span class="packing-check__box" aria-hidden="true"></span>
                </label>
                <span class="packing-item__name"><?php echo womgo_h($it['name']); ?></span>
                <?php if ($canEdit) { ?>
                <button type="button" class="packing-icon-btn packing-item__edit packing-item-rename"
                        data-item-id="<?php echo $iid; ?>" data-name="<?php echo womgo_h($it['name']); ?>"
                        aria-label="<?php echo womgo_te('packing.edit_item'); ?>" title="<?php echo womgo_te('packing.edit_item'); ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 20h9"/>
                        <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                    </svg>
                </button>
                <form method="post" action="<?php echo womgo_h($redirect); ?>" class="packing-inline-form">
                    <input type="hidden" name="action" value="delete_item">
                    <input type="hidden" name="item_id" value="<?php echo $iid; ?>">
                    <button type="submit" class="packing-icon-btn packing-item__delete" aria-label="<?php echo womgo_te('packing.delete_item'); ?>" title="<?php echo womgo_te('packing.delete_item'); ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M18 6 6 18"/>
                            <path d="m6 6 12 12"/>
                        </svg>
                    </button>
                </form>
                <button type="button" class="packing-item__drag" aria-label="<?php echo womgo_te('trip.drag_reorder'); ?>" title="<?php echo womgo_te('trip.drag_reorder'); ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="9" cy="6" r="1"/><circle cx="15" cy="6" r="1"/>
                        <circle cx="9" cy="12" r="1"/><circle cx="15" cy="12" r="1"/>
                        <circle cx="9" cy="18" r="1"/><circle cx="15" cy="18" r="1"/>
                    </svg>
                </button>
                <?php } ?>
            </li>
    <?php
};

womgo_layout_start([
    'title' => womgo_t('packing.title_detail', ['name' => $list['name']]),
    'brandWordmark' => true,
]);
?>
<div class="page-header-row page-header-row--back-first packing-detail-head">
    <?php if ($user !== null) { ?>
    <a class="page-header-back" href="packing-lists.php" aria-label="<?php echo womgo_te('common.back'); ?>">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m15 18-6-6 6-6"/>
        </svg>
    </a>
    <?php } ?>
    <div>
        <h1 class="page-title packing-title">
            <span id="packingListName"><?php echo womgo_h($list['name']); ?></span>
            <?php if ($canEdit) { ?>
            <button type="button" class="packing-icon-btn" id="packingRenameBtn" aria-label="<?php echo womgo_te('packing.rename_list'); ?>" title="<?php echo womgo_te('packing.rename_list'); ?>">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 20h9"/>
                    <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                </svg>
            </button>
            <?php } ?>
        </h1>
        <?php if (!$canEdit) { ?>
        <p class="packing-readonly-note"><?php echo womgo_te('packing.readonly_note'); ?></p>
        <?php } ?>
    </div>
    <?php if ($canEdit) { ?>
    <div class="packing-detail-actions">
        <button type="button" class="btn secondary" id="packingShareBtn"
                data-share-url="<?php echo womgo_h('packing-list.php?id=' . rawurlencode($list['id'])); ?>"
                aria-label="<?php echo womgo_te('packing.copy_link'); ?>" title="<?php echo womgo_te('packing.copy_link_title'); ?>">
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/>
                <path d="M8.59 13.51l6.83 3.98"/><path d="M15.41 6.51l-6.82 3.98"/>
            </svg>
            <span id="packingShareLabel"><?php echo womgo_te('packing.copy_link'); ?></span>
        </button>
    </div>
    <?php } elseif ($user !== null) { ?>
    <div class="packing-detail-actions">
        <form method="post" action="<?php echo womgo_h($redirect); ?>">
            <input type="hidden" name="action" value="copy_shared">
            <button type="submit" class="btn">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="9" y="9" width="13" height="13" rx="2" ry="2"/>
                    <path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>
                </svg>
                <span><?php echo womgo_te('packing.copy_to_my_lists'); ?></span>
            </button>
        </form>
    </div>
    <?php } ?>
</div>

<div class="packing-sections" data-list-id="<?php echo $idAttr; ?>">
    <?php foreach ($sections as $s) {
        $sid = womgo_h($s['id']);
        $itemCount = count($s['items']);
        $checkedItems = 0;
        foreach ($s['items'] as $it) {
            if ($it['is_checked']) {
                $checkedItems++;
            }
        }
        ?>
    <section class="packing-section<?php echo $s['is_checked'] ? ' is-checked' : ''; ?>" data-section-id="<?php echo $sid; ?>">
        <div class="packing-section__head">
            <button type="button" class="packing-section__toggle" data-section-id="<?php echo $sid; ?>"
                    aria-expanded="true" aria-label="<?php echo womgo_te('packing.collapse_section'); ?>" title="<?php echo womgo_te('packing.collapse_section'); ?>">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m6 9 6 6 6-6"/>
                </svg>
            </button>
            <label class="packing-check">
                <input type="checkbox" class="packing-section-check" data-section-id="<?php echo $sid; ?>"
                    <?php echo $s['is_checked'] ? 'checked' : ''; ?> <?php echo $canEdit ? '' : 'disabled'; ?>>
                <span class="packing-check__box" aria-hidden="true"></span>
            </label>
            <h2 class="packing-section__name"><?php echo womgo_h($s['name']); ?></h2>
            <span class="packing-section__count"><?php echo $checkedItems; ?>/<?php echo $itemCount; ?></span>
            <?php if ($canEdit) { ?>
            <div class="packing-section__actions">
                <button type="button" class="packing-icon-btn packing-section-rename"
                        data-section-id="<?php echo $sid; ?>" data-name="<?php echo womgo_h($s['name']); ?>"
                        aria-label="<?php echo womgo_te('packing.edit_section'); ?>" title="<?php echo womgo_te('packing.edit_section'); ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" width="15" height="15" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 20h9"/>
                        <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                    </svg>
                </button>
                <button type="button" class="packing-icon-btn packing-section__drag" aria-label="<?php echo womgo_te('packing.drag_section'); ?>" title="<?php echo womgo_te('packing.drag_section'); ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <circle cx="9" cy="6" r="1"/><circle cx="15" cy="6" r="1"/>
                        <circle cx="9" cy="12" r="1"/><circle cx="15" cy="12" r="1"/>
                        <circle cx="9" cy="18" r="1"/><circle cx="15" cy="18" r="1"/>
                    </svg>
                </button>
            </div>
            <?php } ?>
        </div>

        <ul class="packing-items" data-role="active" data-section-id="<?php echo $sid; ?>">
            <?php foreach ($s['items'] as $it) {
                if ($it['is_checked']) {
                    continue;
                }
                $renderPackingItem($it, $sid, $redirect);
            } ?>
        </ul>

        <?php if ($canEdit) { ?>
        <form method="post" action="<?php echo womgo_h($redirect); ?>" class="packing-add-item">
            <input type="hidden" name="action" value="add_item">
            <input type="hidden" name="section_id" value="<?php echo $sid; ?>">
            <input type="text" name="name" maxlength="200" placeholder="<?php echo womgo_te('packing.add_item_ph'); ?>" autocomplete="off" required>
            <button type="submit" class="btn secondary"><?php echo womgo_te('packing.add'); ?></button>
        </form>
        <?php } ?>
    </section>
    <?php } ?>

    <?php if ($sections === []) { ?>
    <p class="hint" style="margin:0 0 1rem"><?php echo $canEdit
        ? womgo_te('packing.empty_sections')
        : womgo_te('packing.empty_list'); ?></p>
    <?php } ?>

    <?php if ($canEdit) { ?>
    <form method="post" action="<?php echo womgo_h($redirect); ?>" class="packing-add-section">
        <input type="hidden" name="action" value="add_section">
        <input type="text" name="name" maxlength="160" placeholder="<?php echo womgo_te('packing.add_section_ph'); ?>" autocomplete="off" required>
        <button type="submit" class="btn"><?php echo womgo_te('packing.add_section'); ?></button>
    </form>
    <?php } ?>

    <section class="packing-section packing-checked-section" id="packingCheckedSection"<?php echo $checkedTotal === 0 ? ' hidden' : ''; ?>>
        <div class="packing-section__head">
            <h2 class="packing-section__name"><?php echo womgo_te('packing.checked_off'); ?></h2>
            <span class="packing-section__count" id="packingCheckedCount"><?php echo $checkedTotal; ?></span>
            <?php if ($canEdit) { ?>
            <form method="post" action="<?php echo womgo_h($redirect); ?>" class="packing-checked-reset"
                  onsubmit="return confirm(<?php echo womgo_h(json_encode(womgo_t('packing.confirm_reset'), JSON_UNESCAPED_UNICODE)); ?>);">
                <input type="hidden" name="action" value="reset">
                <button type="submit" class="packing-reset-link" id="packingResetBtn"><?php echo womgo_te('packing.reset_all'); ?></button>
            </form>
            <?php } ?>
        </div>
        <ul class="packing-items packing-items--checked" id="packingCheckedList">
            <?php
            $checkedItemsFlat = [];
            foreach ($sections as $s) {
                foreach ($s['items'] as $it) {
                    if ($it['is_checked']) {
                        $checkedItemsFlat[] = ['item' => $it, 'sid' => $s['id']];
                    }
                }
            }
            // Most recently checked (updated) items first.
            usort($checkedItemsFlat, static function (array $a, array $b): int {
                return strcmp((string) $b['item']['updated_at'], (string) $a['item']['updated_at']);
            });
            foreach ($checkedItemsFlat as $entry) {
                $renderPackingItem($entry['item'], womgo_h($entry['sid']), $redirect);
            } ?>
        </ul>
    </section>
</div>

<script>
// Collapse / expand sections (available to everyone, persisted per list).
(function () {
    var listId = <?php echo json_encode((string) $list['id']); ?>;
    var storeKey = 'womgo.packing.collapsed.' + listId;

    function loadCollapsed() {
        try {
            var raw = window.localStorage.getItem(storeKey);
            var arr = raw ? JSON.parse(raw) : [];
            return Array.isArray(arr) ? arr : [];
        } catch (_) { return []; }
    }
    function saveCollapsed(ids) {
        try { window.localStorage.setItem(storeKey, JSON.stringify(ids)); } catch (_) {}
    }

    var collapsed = loadCollapsed();
    function setSection(section, isCollapsed, persist) {
        var sid = section.getAttribute('data-section-id');
        var toggle = section.querySelector('.packing-section__toggle');
        section.classList.toggle('is-collapsed', isCollapsed);
        if (toggle) {
            toggle.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
            toggle.setAttribute('aria-label', isCollapsed ? <?php echo json_encode(womgo_t('packing.expand_section'), JSON_UNESCAPED_UNICODE); ?> : <?php echo json_encode(womgo_t('packing.collapse_section'), JSON_UNESCAPED_UNICODE); ?>);
            toggle.setAttribute('title', isCollapsed ? <?php echo json_encode(womgo_t('packing.expand_section'), JSON_UNESCAPED_UNICODE); ?> : <?php echo json_encode(womgo_t('packing.collapse_section'), JSON_UNESCAPED_UNICODE); ?>);
        }
        if (!persist) { return; }
        var i = collapsed.indexOf(sid);
        if (isCollapsed && i === -1) { collapsed.push(sid); }
        else if (!isCollapsed && i !== -1) { collapsed.splice(i, 1); }
        saveCollapsed(collapsed);
    }

    document.querySelectorAll('.packing-section[data-section-id]').forEach(function (section) {
        var sid = section.getAttribute('data-section-id');
        if (collapsed.indexOf(sid) !== -1) { setSection(section, true, false); }
        var toggle = section.querySelector('.packing-section__toggle');
        if (toggle) {
            toggle.addEventListener('click', function () {
                setSection(section, !section.classList.contains('is-collapsed'), true);
            });
        }
    });
})();
</script>

<?php if ($canEdit) { ?>
<dialog class="trip-notif-dialog" id="packingRenameDialog" aria-labelledby="packingRenameTitle">
    <div class="trip-notif-dialog__inner">
        <div class="trip-notif-dialog__head">
            <h2 id="packingRenameTitle" class="trip-notif-dialog__title"><?php echo womgo_te('packing.rename'); ?></h2>
            <button type="button" class="trip-notif-dialog__close" id="packingRenameClose" aria-label="<?php echo womgo_te('common.close'); ?>">&times;</button>
        </div>
        <form method="post" action="<?php echo womgo_h($redirect); ?>" id="packingRenameForm">
            <input type="hidden" name="action" id="packingRenameAction" value="rename_list">
            <input type="hidden" name="section_id" id="packingRenameSectionId" value="">
            <input type="hidden" name="item_id" id="packingRenameItemId" value="">
            <div class="field" style="margin-bottom:0.75rem">
                <label for="packingRenameInput"><?php echo womgo_te('packing.name'); ?></label>
                <input type="text" id="packingRenameInput" name="name" required maxlength="200" autocomplete="off">
            </div>
            <div class="btn-row" style="margin-top:1rem;justify-content:flex-end">
                <button type="button" class="btn secondary" id="packingRenameCancel"><?php echo womgo_te('common.cancel'); ?></button>
                <button type="submit" class="btn"><?php echo womgo_te('common.save'); ?></button>
            </div>
        </form>
        <form method="post" action="<?php echo womgo_h($redirect); ?>" id="packingDeleteSectionForm" hidden
              style="margin-top:1rem;border-top:1px solid var(--border, rgba(0,0,0,0.1));padding-top:1rem">
            <input type="hidden" name="action" value="delete_section">
            <input type="hidden" name="section_id" id="packingDeleteSectionId" value="">
            <button type="submit" class="btn danger block"><?php echo womgo_te('packing.delete_section'); ?></button>
        </form>
    </div>
</dialog>
<script>
(function () {
    var listId = <?php echo json_encode((string) $list['id']); ?>;

    // After adding an item the page reloads; put focus back on that section's
    // input so the user can keep adding without reaching for the mouse.
    (function () {
        var focusSid = new URLSearchParams(window.location.search).get('focus');
        if (!focusSid) { return; }
        var input = document.querySelector('.packing-section[data-section-id="' + focusSid + '"] .packing-add-item input[name="name"]');
        if (input) {
            input.focus();
            input.scrollIntoView({ block: 'center' });
        }
    })();

    // --- Checkbox toggles (persist immediately) -------------------------------
    function postToggle(kind, id, checked) {
        return fetch('packing-toggle.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ kind: kind, id: id, checked: checked })
        }).then(function (r) { return r.ok ? r.json() : { ok: false }; });
    }

    var checkedSection = document.getElementById('packingCheckedSection');
    var checkedList = document.getElementById('packingCheckedList');
    var checkedCount = document.getElementById('packingCheckedCount');

    function sectionElById(sid) {
        return document.querySelector('.packing-section[data-section-id="' + sid + '"]');
    }
    function activeListById(sid) {
        return document.querySelector('.packing-items[data-role="active"][data-section-id="' + sid + '"]');
    }
    function setSectionVisual(sectionEl, checked) {
        if (sectionEl) { sectionEl.classList.toggle('is-checked', checked); }
    }
    function setItemVisual(itemEl, checked) {
        if (itemEl) { itemEl.classList.toggle('is-checked', checked); }
    }
    function updateSectionCount(sid) {
        var boxes = document.querySelectorAll('.packing-item-check[data-section-id="' + sid + '"]');
        var total = boxes.length;
        var done = 0;
        boxes.forEach(function (b) { if (b.checked) { done++; } });
        var sectionEl = sectionElById(sid);
        var countEl = sectionEl ? sectionEl.querySelector('.packing-section__count') : null;
        if (countEl) { countEl.textContent = done + '/' + total; }
        // When all items in the section are checked off, move the whole section
        // (header included) down next to the "Checked off" block.
        if (sectionEl) {
            sectionEl.classList.toggle('packing-section--done', total > 0 && done === total);
        }
    }

    // Move an item into the shared "Checked off" section, or back to its section.
    function moveItem(itemEl, checked, sid) {
        if (!itemEl) { return; }
        if (checked) {
            if (checkedList) { checkedList.insertBefore(itemEl, checkedList.firstChild); }
        } else {
            var ul = activeListById(sid);
            if (ul) { ul.appendChild(itemEl); }
        }
        refreshCheckedSection();
    }
    function refreshCheckedSection() {
        if (!checkedSection || !checkedList) { return; }
        var n = checkedList.children.length;
        checkedSection.hidden = n === 0;
        if (checkedCount) { checkedCount.textContent = String(n); }
    }

    var resetBtn = document.getElementById('packingResetBtn');
    function refreshResetState() {
        if (!resetBtn) { return; }
        var anyChecked = false;
        document.querySelectorAll('.packing-item-check, .packing-section-check').forEach(function (b) {
            if (b.checked) { anyChecked = true; }
        });
        resetBtn.disabled = !anyChecked;
    }

    // --- Celebration when the entire list is packed --------------------------
    function isWholeListPacked() {
        var boxes = document.querySelectorAll('.packing-item-check');
        if (boxes.length === 0) { return false; }
        for (var i = 0; i < boxes.length; i++) {
            if (!boxes[i].checked) { return false; }
        }
        return true;
    }

    var celebrateText = <?php echo json_encode(womgo_t('packing.celebrate'), JSON_UNESCAPED_UNICODE); ?>;
    var celebrateEmojis = ['\uD83C\uDF89', '\uD83C\uDF8A', '\u2728', '\uD83E\uDD73', '\uD83E\uDDF3', '\uD83D\uDC4F', '\u2B50'];

    function launchConfetti() {
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (reduce) { return; }
        var layer = document.createElement('div');
        layer.className = 'packing-confetti-layer';
        var count = 42;
        for (var i = 0; i < count; i++) {
            var piece = document.createElement('span');
            piece.className = 'packing-confetti';
            piece.textContent = celebrateEmojis[Math.floor(Math.random() * celebrateEmojis.length)];
            piece.style.left = (Math.random() * 100) + 'vw';
            piece.style.fontSize = (1 + Math.random() * 1.6).toFixed(2) + 'rem';
            piece.style.animationDuration = (2 + Math.random() * 1.8).toFixed(2) + 's';
            piece.style.animationDelay = (Math.random() * 0.6).toFixed(2) + 's';
            layer.appendChild(piece);
        }
        document.body.appendChild(layer);
        setTimeout(function () { layer.remove(); }, 4800);
    }

    function celebrate() {
        launchConfetti();
        var banner = document.createElement('div');
        banner.className = 'packing-celebrate-banner';
        banner.setAttribute('role', 'status');
        banner.textContent = '\uD83C\uDF89 ' + celebrateText;
        document.body.appendChild(banner);
       // setTimeout(function () { banner.remove(); }, 5450);
    }

    var wholeListPacked = false;
    function maybeCelebrate() {
        var packed = isWholeListPacked();
        if (packed && !wholeListPacked) { celebrate(); }
        wholeListPacked = packed;
    }

    document.querySelectorAll('.packing-section-check').forEach(function (box) {
        box.addEventListener('change', function () {
            var sid = box.getAttribute('data-section-id');
            var sectionEl = box.closest('.packing-section');
            var checked = box.checked;
            document.querySelectorAll('.packing-item-check[data-section-id="' + sid + '"]').forEach(function (ib) {
                ib.checked = checked;
                var li = ib.closest('.packing-item');
                setItemVisual(li, checked);
                moveItem(li, checked, sid);
            });
            setSectionVisual(sectionEl, checked);
            updateSectionCount(sid);
            refreshResetState();
            maybeCelebrate();
            postToggle('section', sid, checked).then(function (res) {
                if (!res.ok) { box.checked = !checked; refreshResetState(); maybeCelebrate(); }
            });
        });
    });

    document.querySelectorAll('.packing-item-check').forEach(function (box) {
        box.addEventListener('change', function () {
            var checked = box.checked;
            var sid = box.getAttribute('data-section-id');
            var itemEl = box.closest('.packing-item');
            setItemVisual(itemEl, checked);
            moveItem(itemEl, checked, sid);
            updateSectionCount(sid);
            refreshResetState();
            maybeCelebrate();
            postToggle('item', box.getAttribute('data-item-id'), checked).then(function (res) {
                if (!res.ok) {
                    box.checked = !checked;
                    setItemVisual(itemEl, !checked);
                    moveItem(itemEl, !checked, sid);
                    updateSectionCount(sid);
                    refreshResetState();
                    maybeCelebrate();
                    return;
                }
                var sectionEl = sectionElById(sid);
                var sectionBox = sectionEl ? sectionEl.querySelector('.packing-section-check') : null;
                if (sectionBox) { sectionBox.checked = !!res.section_checked; }
                setSectionVisual(sectionEl, !!res.section_checked);
            });
        });
    });

    // Reflect the initial checked state on load (positions fully-checked
    // sections next to the "Checked off" block and sets the reset button state).
    document.querySelectorAll('.packing-section[data-section-id]').forEach(function (sec) {
        updateSectionCount(sec.getAttribute('data-section-id'));
    });
    refreshResetState();
    // Seed the "already packed" flag so we only celebrate on the transition to
    // fully packed, not on every page load of an already-complete list.
    wholeListPacked = isWholeListPacked();

    // --- Drag to reorder items within a section ------------------------------
    function persistOrder(listEl) {
        var sid = listEl.getAttribute('data-section-id');
        var order = [];
        listEl.querySelectorAll('.packing-item').forEach(function (li) {
            order.push(li.getAttribute('data-item-id'));
        });
        fetch('packing-reorder.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ section_id: sid, order: order })
        });
    }

    function getDragAfterElement(listEl, y) {
        var els = Array.prototype.slice.call(
            listEl.querySelectorAll('.packing-item:not(.packing-item--dragging)')
        );
        var closest = { offset: -Infinity, el: null };
        els.forEach(function (child) {
            var box = child.getBoundingClientRect();
            var offset = y - box.top - box.height / 2;
            if (offset < 0 && offset > closest.offset) {
                closest = { offset: offset, el: child };
            }
        });
        return closest.el;
    }

    var dragEl = null;
    document.querySelectorAll('.packing-items[data-role="active"]').forEach(function (listEl) {
        listEl.addEventListener('dragstart', function (e) {
            var li = e.target.closest && e.target.closest('.packing-item');
            if (!li || !li.draggable) { return; }
            dragEl = li;
            li.classList.add('packing-item--dragging');
            if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                try { e.dataTransfer.setData('text/plain', li.getAttribute('data-item-id')); } catch (_) {}
            }
        });
        listEl.addEventListener('dragover', function (e) {
            if (!dragEl || dragEl.parentNode !== listEl) { return; }
            e.preventDefault();
            var after = getDragAfterElement(listEl, e.clientY);
            if (after == null) {
                listEl.appendChild(dragEl);
            } else if (after !== dragEl) {
                listEl.insertBefore(dragEl, after);
            }
        });
        listEl.addEventListener('drop', function (e) {
            if (dragEl) { e.preventDefault(); }
        });
        listEl.addEventListener('dragend', function () {
            if (!dragEl) { return; }
            var finished = dragEl;
            dragEl.classList.remove('packing-item--dragging');
            dragEl.draggable = false;
            dragEl = null;
            if (finished.parentNode === listEl) {
                persistOrder(listEl);
            }
        });
    });

    // Only start a drag when the handle is grabbed (not the whole row).
    document.querySelectorAll('.packing-item__drag').forEach(function (handle) {
        handle.addEventListener('pointerdown', function () {
            var li = handle.closest('.packing-item');
            if (li) { li.draggable = true; }
        });
        handle.addEventListener('pointerup', function () {
            var li = handle.closest('.packing-item');
            setTimeout(function () {
                if (li && !li.classList.contains('packing-item--dragging')) { li.draggable = false; }
            }, 0);
        });
    });

    // --- Drag to reorder whole sections --------------------------------------
    var sectionsWrap = document.querySelector('.packing-sections');
    if (sectionsWrap) {
        var realSections = function () {
            return Array.prototype.slice.call(
                sectionsWrap.querySelectorAll('.packing-section[data-section-id]')
            );
        };
        var addSectionForm = sectionsWrap.querySelector('.packing-add-section');

        function persistSectionOrder() {
            var order = realSections().map(function (sec) { return sec.getAttribute('data-section-id'); });
            fetch('packing-reorder.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ kind: 'section', list_id: listId, order: order })
            });
        }

        function sectionAfterElement(y) {
            var els = realSections().filter(function (sec) {
                return !sec.classList.contains('packing-section--dragging');
            });
            var closest = { offset: -Infinity, el: null };
            els.forEach(function (sec) {
                var box = sec.getBoundingClientRect();
                var offset = y - box.top - box.height / 2;
                if (offset < 0 && offset > closest.offset) {
                    closest = { offset: offset, el: sec };
                }
            });
            return closest.el;
        }

        var dragSec = null;
        sectionsWrap.addEventListener('dragstart', function (e) {
            var sec = e.target.closest && e.target.closest('.packing-section[data-section-id]');
            if (!sec || !sec.draggable) { return; }
            dragSec = sec;
            sec.classList.add('packing-section--dragging');
            if (e.dataTransfer) {
                e.dataTransfer.effectAllowed = 'move';
                try { e.dataTransfer.setData('text/plain', sec.getAttribute('data-section-id')); } catch (_) {}
            }
        });
        sectionsWrap.addEventListener('dragover', function (e) {
            if (!dragSec) { return; }
            e.preventDefault();
            var after = sectionAfterElement(e.clientY);
            if (after == null) {
                // Keep sections above the "add section" form / checked-off block.
                if (addSectionForm) { sectionsWrap.insertBefore(dragSec, addSectionForm); }
            } else if (after !== dragSec) {
                sectionsWrap.insertBefore(dragSec, after);
            }
        });
        sectionsWrap.addEventListener('drop', function (e) {
            if (dragSec) { e.preventDefault(); }
        });
        sectionsWrap.addEventListener('dragend', function () {
            if (!dragSec) { return; }
            dragSec.classList.remove('packing-section--dragging');
            dragSec.draggable = false;
            dragSec = null;
            persistSectionOrder();
        });

        document.querySelectorAll('.packing-section__drag').forEach(function (handle) {
            handle.addEventListener('pointerdown', function () {
                var sec = handle.closest('.packing-section');
                if (sec) { sec.draggable = true; }
            });
            handle.addEventListener('pointerup', function () {
                var sec = handle.closest('.packing-section');
                setTimeout(function () {
                    if (sec && !sec.classList.contains('packing-section--dragging')) { sec.draggable = false; }
                }, 0);
            });
        });
    }

    // --- Rename dialog (list + sections) -------------------------------------
    var dlg = document.getElementById('packingRenameDialog');
    var titleEl = document.getElementById('packingRenameTitle');
    var actionEl = document.getElementById('packingRenameAction');
    var sectionIdEl = document.getElementById('packingRenameSectionId');
    var itemIdEl = document.getElementById('packingRenameItemId');
    var input = document.getElementById('packingRenameInput');
    var deleteForm = document.getElementById('packingDeleteSectionForm');
    var deleteSectionId = document.getElementById('packingDeleteSectionId');

    function openRename(kind, opts) {
        sectionIdEl.value = '';
        itemIdEl.value = '';
        if (deleteForm) { deleteForm.hidden = true; }
        if (kind === 'section') {
            actionEl.value = 'rename_section';
            sectionIdEl.value = opts.id;
            titleEl.textContent = <?php echo json_encode(womgo_t('packing.edit_section'), JSON_UNESCAPED_UNICODE); ?>;
            if (deleteForm && deleteSectionId) {
                deleteSectionId.value = opts.id;
                deleteForm.hidden = false;
                deleteForm.onsubmit = function () {
                    return confirm(<?php echo json_encode(womgo_t('packing.confirm_delete_section'), JSON_UNESCAPED_UNICODE); ?>.replace('{name}', opts.name || ''));
                };
            }
        } else if (kind === 'item') {
            actionEl.value = 'rename_item';
            itemIdEl.value = opts.id;
            titleEl.textContent = <?php echo json_encode(womgo_t('packing.edit_item'), JSON_UNESCAPED_UNICODE); ?>;
        } else {
            actionEl.value = 'rename_list';
            titleEl.textContent = <?php echo json_encode(womgo_t('packing.rename_list'), JSON_UNESCAPED_UNICODE); ?>;
        }
        input.value = opts.name || '';
        if (typeof dlg.showModal === 'function') { dlg.showModal(); } else { dlg.setAttribute('open', ''); }
        setTimeout(function () { input.focus(); input.select(); }, 30);
    }
    function closeRename() {
        if (typeof dlg.close === 'function') { dlg.close(); } else { dlg.removeAttribute('open'); }
    }

    var renameBtn = document.getElementById('packingRenameBtn');
    if (renameBtn) {
        renameBtn.addEventListener('click', function () {
            openRename('list', { name: document.getElementById('packingListName').textContent.trim() });
        });
    }
    document.querySelectorAll('.packing-item-rename').forEach(function (b) {
        b.addEventListener('click', function () {
            openRename('item', { id: b.getAttribute('data-item-id'), name: b.getAttribute('data-name') });
        });
    });
    document.querySelectorAll('.packing-section-rename').forEach(function (b) {
        b.addEventListener('click', function () {
            openRename('section', { id: b.getAttribute('data-section-id'), name: b.getAttribute('data-name') });
        });
    });
    var cancel = document.getElementById('packingRenameCancel');
    var closeBtn = document.getElementById('packingRenameClose');
    if (cancel) { cancel.addEventListener('click', closeRename); }
    if (closeBtn) { closeBtn.addEventListener('click', closeRename); }
    dlg.addEventListener('click', function (e) { if (e.target === dlg) { closeRename(); } });
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); closeRename(); });

    // --- Copy link button ----------------------------------------------------
    var shareBtn = document.getElementById('packingShareBtn');
    if (shareBtn) {
        var shareLabel = document.getElementById('packingShareLabel');
        shareBtn.addEventListener('click', function () {
            var rel = shareBtn.getAttribute('data-share-url') || window.location.pathname;
            var url;
            try { url = new URL(rel, window.location.href).href; } catch (_) { url = rel; }
            var done = function () {
                if (!shareLabel) { return; }
                var prev = shareLabel.textContent;
                shareLabel.textContent = <?php echo json_encode(womgo_t('packing.copied'), JSON_UNESCAPED_UNICODE); ?>;
                setTimeout(function () { shareLabel.textContent = prev; }, 1500);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(done, function () {
                    window.prompt(<?php echo json_encode(womgo_t('packing.copy_this_link'), JSON_UNESCAPED_UNICODE); ?>, url);
                });
            } else {
                window.prompt(<?php echo json_encode(womgo_t('packing.copy_this_link'), JSON_UNESCAPED_UNICODE); ?>, url);
            }
        });
    }
})();
</script>
<?php } ?>
<?php
womgo_layout_end();
