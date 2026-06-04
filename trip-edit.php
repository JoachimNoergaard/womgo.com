<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/itinerary-digest.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: login.php', true, 303);
    exit;
}

$tripId = womgo_parse_uuid_param($_GET['id'] ?? '');
$existing = null;
$isOwner = false;
$participants = [];
$memberError = '';
$memberOk = '';
if ($tripId !== null) {
    $existing = womgo_require_trip_edit($pdo, $tripId, $user['id']);
    $isOwner = womgo_user_is_trip_owner($existing, $user['id']);
    $participants = womgo_list_trip_participants($pdo, $existing['id']);
}

$error = '';
$formName = $existing['name'] ?? '';
$formDestination = $existing['destination'] ?? '';
$formStart = $existing['start_date'] ?? '';
$formEnd = $existing['end_date'] ?? '';
$formDescription = $existing['description'] ?? '';
$formCustomLinkLabel = $existing['custom_link_label'] ?? '';
$formCustomLinkUrl = $existing['custom_link_url'] ?? '';
$formCustomLink2Label = $existing['custom_link_2_label'] ?? '';
$formCustomLink2Url = $existing['custom_link_2_url'] ?? '';
$existingImagePath = $existing['image_path'] ?? null;
$existingImageName = $existing['image_name'] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['trip_action'] ?? 'save');

    if ($action === 'delete' && $existing !== null && $isOwner) {
        $pdo->prepare('DELETE FROM trips WHERE id = ? AND owner_user_id = ?')
            ->execute([$existing['id'], $user['id']]);
        header('Location: index.php', true, 303);
        exit;
    }

    if ($action === 'add_member' && $existing !== null) {
        $inviteEmail = (string) ($_POST['member_email'] ?? '');
        $addResult = womgo_add_trip_member_by_email($pdo, $existing['id'], $user['id'], $inviteEmail);
        if ($addResult['error'] !== null) {
            $memberError = $addResult['error'];
        } elseif ($addResult['pending']) {
            $memberOk = 'Invitation saved. The trip will appear in their list when they sign up for womgo.';
        } else {
            $memberOk = 'Participant added. They will see this trip in their trip list.';
        }
        $participants = womgo_list_trip_participants($pdo, $existing['id']);
    } elseif ($action === 'remove_member' && $existing !== null) {
        $removeId = womgo_parse_uuid_param($_POST['member_user_id'] ?? '');
        if ($removeId !== null && womgo_remove_trip_member($pdo, $existing['id'], $user['id'], $removeId)) {
            $memberOk = 'Participant removed.';
        }
        $participants = womgo_list_trip_participants($pdo, $existing['id']);
    } elseif ($action === 'remove_invite' && $existing !== null) {
        $inviteId = (int) ($_POST['member_invite_id'] ?? 0);
        if (womgo_remove_trip_member_invite($pdo, $existing['id'], $user['id'], $inviteId)) {
            $memberOk = 'Invitation removed.';
        }
        $participants = womgo_list_trip_participants($pdo, $existing['id']);
    } elseif ($action === 'set_notifications' && $existing !== null) {
        $notifUserId = womgo_parse_uuid_param($_POST['notif_user_id'] ?? '') ?? $user['id'];
        $isParticipant = $notifUserId === (string) $existing['owner_user_id'];
        if (!$isParticipant) {
            foreach (womgo_list_trip_members($pdo, $existing['id']) as $m) {
                if ($m['user_id'] === $notifUserId) {
                    $isParticipant = true;
                    break;
                }
            }
        }
        if ($isParticipant) {
            $optIn = (string) ($_POST['digest_opt'] ?? 'in') !== 'out';
            try {
                if ($optIn) {
                    womgo_digest_opt_in($pdo, $notifUserId, $existing['id']);
                } else {
                    womgo_digest_opt_out($pdo, $notifUserId, $existing['id']);
                }
            } catch (PDOException $e) {
                // Opt-out table missing or unavailable; ignore so the page still loads.
            }
        }
        header('Location: trip-edit.php?id=' . rawurlencode($existing['id']) . '#participants', true, 303);
        exit;
    }

    if ($action !== 'save') {
        // member add/remove handled above; delete handled above
    } else {
    $formName = trim((string) ($_POST['name'] ?? ''));
    $formDestination = trim((string) ($_POST['destination'] ?? ''));
    $formStart = trim((string) ($_POST['start_date'] ?? ''));
    $formEnd = trim((string) ($_POST['end_date'] ?? ''));
    $formDescription = trim((string) ($_POST['description'] ?? ''));
    $formCustomLinkLabel = trim((string) ($_POST['custom_link_label'] ?? ''));
    $formCustomLinkUrl = trim((string) ($_POST['custom_link_url'] ?? ''));
    $formCustomLink2Label = trim((string) ($_POST['custom_link_2_label'] ?? ''));
    $formCustomLink2Url = trim((string) ($_POST['custom_link_2_url'] ?? ''));
    $removeImage = isset($_POST['remove_image']) && (string) $_POST['remove_image'] === '1';

    if ($formName === '') {
        $error = 'Please give the trip a name.';
    } else {
        $startNorm = $formStart === '' ? null : womgo_parse_date_input($formStart);
        if ($formStart !== '' && $startNorm === null) {
            $error = 'Start date is not a valid date.';
        }
        $endNorm = $formEnd === '' ? null : womgo_parse_date_input($formEnd);
        if ($error === '' && $formEnd !== '' && $endNorm === null) {
            $error = 'End date is not a valid date.';
        }
        if ($error === '' && $startNorm !== null && $endNorm !== null && $endNorm < $startNorm) {
            $error = 'End date can\'t be before the start date.';
        }
        $customLinkLabelNorm = null;
        $customLinkUrlNorm = null;
        $customLink2LabelNorm = null;
        $customLink2UrlNorm = null;
        if ($error === '') {
            $link1 = womgo_normalize_trip_custom_link_pair($formCustomLinkLabel, $formCustomLinkUrl, 'Custom link 1');
            if ($link1['error'] !== null) {
                $error = $link1['error'];
            } else {
                $customLinkLabelNorm = $link1['label'];
                $customLinkUrlNorm = $link1['url'];
            }
        }
        if ($error === '') {
            $link2 = womgo_normalize_trip_custom_link_pair($formCustomLink2Label, $formCustomLink2Url, 'Custom link 2');
            if ($link2['error'] !== null) {
                $error = $link2['error'];
            } else {
                $customLink2LabelNorm = $link2['label'];
                $customLink2UrlNorm = $link2['url'];
            }
        }

        if ($error === '') {
            require_once __DIR__ . '/includes/uploads.php';
            $imageRel = $existingImagePath;
            $imageName = $existingImageName;
            $imageMime = $existing !== null ? ($existing['image_mime'] ?? null) : null;
            $imageSize = $existing !== null ? ($existing['image_size'] ?? null) : null;

            if ($removeImage && is_string($existingImagePath) && $existingImagePath !== '') {
                womgo_unlink_upload_rel_path($existingImagePath);
                $imageRel = null;
                $imageName = null;
                $imageMime = null;
                $imageSize = null;
            }
            if (!$removeImage && isset($_FILES['trip_image']) && is_array($_FILES['trip_image']) && (int) ($_FILES['trip_image']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                try {
                    $stored = womgo_store_trip_cover_image($_FILES['trip_image']);
                    if (is_string($existingImagePath) && $existingImagePath !== '') {
                        womgo_unlink_upload_rel_path($existingImagePath);
                    }
                    $imageRel = $stored['rel_path'];
                    $imageName = $stored['original_name'];
                    $imageMime = $stored['mime'];
                    $imageSize = $stored['size'];
                } catch (Throwable $eUp) {
                    $error = 'Could not upload the image.';
                }
            }
        }

        if ($error === '') {
            if ($existing === null) {
                $savedTripId = womgo_uuid_v4();
                $pdo->prepare(
                    'INSERT INTO trips (id, owner_user_id, name, destination, start_date, end_date, description, custom_link_label, custom_link_url, custom_link_2_label, custom_link_2_url, image_path, image_name, image_mime, image_size)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $savedTripId,
                    $user['id'],
                    mb_substr($formName, 0, 160),
                    mb_substr($formDestination, 0, 200),
                    $startNorm,
                    $endNorm,
                    $formDescription === '' ? null : $formDescription,
                    $customLinkLabelNorm,
                    $customLinkUrlNorm,
                    $customLink2LabelNorm,
                    $customLink2UrlNorm,
                    $imageRel,
                    $imageName,
                    $imageMime,
                    $imageSize,
                ]);
            } else {
                $savedTripId = $existing['id'];
                $pdo->prepare(
                    'UPDATE trips
                     SET name = ?, destination = ?, start_date = ?, end_date = ?, description = ?,
                         custom_link_label = ?, custom_link_url = ?, custom_link_2_label = ?, custom_link_2_url = ?,
                         image_path = ?, image_name = ?, image_mime = ?, image_size = ?
                     WHERE id = ?'
                )->execute([
                    mb_substr($formName, 0, 160),
                    mb_substr($formDestination, 0, 200),
                    $startNorm,
                    $endNorm,
                    $formDescription === '' ? null : $formDescription,
                    $customLinkLabelNorm,
                    $customLinkUrlNorm,
                    $customLink2LabelNorm,
                    $customLink2UrlNorm,
                    $imageRel,
                    $imageName,
                    $imageMime,
                    $imageSize,
                    $existing['id'],
                ]);
            }

            header('Location: trip.php?id=' . rawurlencode($savedTripId), true, 303);
            exit;
        }
    }
    }
}

// Show the trip owner at the top of the participants list.
if ($existing !== null) {
    $ownerId = (string) $existing['owner_user_id'];
    $ownerAlreadyListed = false;
    foreach ($participants as $p) {
        if (($p['user_id'] ?? '') === $ownerId) {
            $ownerAlreadyListed = true;
            break;
        }
    }
    if (!$ownerAlreadyListed) {
        $ost = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ? LIMIT 1');
        $ost->execute([$ownerId]);
        $ownerRow = $ost->fetch();
        if ($ownerRow !== false) {
            array_unshift($participants, [
                'user_id' => (string) $ownerRow['id'],
                'name' => (string) $ownerRow['name'],
                'email' => (string) $ownerRow['email'],
                'role' => 'owner',
                'created_at' => '',
                'status' => 'active',
                'invite_id' => null,
            ]);
        }
    }
}

// Per-participant "tomorrow's plan" opt-out status (default is opted in).
$digestOptOutByUser = [];
if ($existing !== null) {
    foreach ($participants as $p) {
        $uid = (string) ($p['user_id'] ?? '');
        if ($uid !== '' && ($p['status'] ?? 'active') === 'active' && !isset($digestOptOutByUser[$uid])) {
            $digestOptOutByUser[$uid] = womgo_digest_user_opted_out($pdo, $uid, $existing['id']);
        }
    }
}

$isEditing = $existing !== null;
$pageTitle = $isEditing ? 'Edit trip — womgo' : 'New trip — womgo';

$showCustomLink1 = trim($formCustomLinkLabel) !== '' || trim($formCustomLinkUrl) !== '';
$showCustomLink2 = trim($formCustomLink2Label) !== '' || trim($formCustomLink2Url) !== '';
if ($showCustomLink2) {
    $showCustomLink1 = true;
}
$showCustomLinkAdd = !$showCustomLink1 || !$showCustomLink2;

womgo_layout_start([
    'title' => $pageTitle,
    'brandWordmark' => true,
    'brandWatermark' => true,
]);
?>
<div class="page-header-row page-header-row--back-first">
    <a class="page-header-back" href="<?php echo $isEditing ? 'trip.php?id=' . womgo_h(rawurlencode($existing['id'])) : 'index.php'; ?>" aria-label="Back">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m15 18-6-6 6-6"/>
        </svg>
    </a>
    <div>
        <h1 class="page-title"><?php echo $isEditing ? 'Edit trip' : 'New trip'; ?></h1>
    </div>
</div>

<?php if ($error !== '') {
    womgo_flash('err', $error);
} ?>

<div class="card card-lg">
    <form class="trip-edit-form" method="post" action="trip-edit.php<?php echo $isEditing ? '?id=' . womgo_h(rawurlencode($existing['id'])) : ''; ?>" novalidate enctype="multipart/form-data">
        <div class="field">
            <label for="name">Trip name</label>
            <input type="text" id="name" name="name" required maxlength="160"
                value="<?php echo womgo_h($formName); ?>"
                placeholder="e.g. Lisbon weekend, Tokyo 2026">
        </div>
        <div class="field trip-edit-image-field">
            <label for="trip_image">Trip image</label>
            <?php
            $showExistingImage = $isEditing
                && is_string($existingImagePath)
                && $existingImagePath !== ''
                && !(isset($_POST['remove_image']) && (string) $_POST['remove_image'] === '1');
            ?>
            <?php if ($showExistingImage) { ?>
                <div class="trip-edit-image-preview" id="tripEditImagePreview">
                    <img src="<?php echo womgo_h('file.php?kind=trip_image&trip=' . rawurlencode($existing['id'])); ?>"
                         alt="Trip image">
                    <div class="trip-edit-image-actions">
                        <button type="button" class="trip-edit-image-btn" id="tripEditImageEdit"
                                aria-label="Change image" title="Change image">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 20h9"/>
                                <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                            </svg>
                        </button>
                        <button type="button" class="trip-edit-image-btn trip-edit-image-btn--danger" id="tripEditImageRemove"
                                aria-label="Remove image" title="Remove image">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M3 6h18"/>
                                <path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/>
                                <path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/>
                                <line x1="10" x2="10" y1="11" y2="17"/>
                                <line x1="14" x2="14" y1="11" y2="17"/>
                            </svg>
                        </button>
                    </div>
                </div>
                <input type="hidden" name="remove_image" id="remove_image" value="0">
            <?php } ?>
            <div class="trip-edit-image-upload<?php echo $showExistingImage ? ' trip-edit-image-upload--hidden' : ''; ?>" id="tripEditImageUpload">
                <input type="file" id="trip_image" name="trip_image" accept="image/*">
            </div>
            <p class="hint" style="margin:0.4rem 0 0">JPG, PNG, WebP, etc. Images wider than 1024px are scaled down automatically.</p>
        </div>
        <div class="field">
            <label for="destination">Destination</label>
            <input type="text" id="destination" name="destination" maxlength="200"
                value="<?php echo womgo_h($formDestination); ?>"
                placeholder="City, country, or anywhere">
        </div>
        <div class="field-grid">
            <div class="field">
                <label for="start_date">Start date</label>
                <input type="date" id="start_date" name="start_date"
                    value="<?php echo womgo_h($formStart); ?>">
            </div>
            <div class="field">
                <label for="end_date">End date</label>
                <input type="date" id="end_date" name="end_date"
                    value="<?php echo womgo_h($formEnd); ?>">
            </div>
        </div>
        <div class="field trip-edit-notes">
            <label for="description">Description</label>
            <textarea id="description" name="description" rows="4"
                placeholder="Travel partners, packing reminders, anything you want to remember"><?php echo womgo_h($formDescription); ?></textarea>
        </div>
        <div class="trip-edit-custom-links">
            <h2 class="section-title" style="margin-top:0.5rem">Custom links</h2>
            <p class="hint" style="margin:0 0 0.75rem">Add up to two optional buttons in the trip header.</p>

            <div class="field-grid trip-edit-custom-link-block<?php echo $showCustomLink1 ? '' : ' is-hidden'; ?>" id="tripEditCustomLink1">
                <div class="field">
                    <label for="custom_link_label">Link 1: Name</label>
                    <input type="text" id="custom_link_label" name="custom_link_label" maxlength="80"
                        value="<?php echo womgo_h($formCustomLinkLabel); ?>"
                        placeholder="e.g. Photo album">
                </div>
                <div class="field">
                    <label for="custom_link_url">URL</label>
                    <input type="url" id="custom_link_url" name="custom_link_url" maxlength="500"
                        value="<?php echo womgo_h($formCustomLinkUrl); ?>"
                        placeholder="https://…"
                        inputmode="url" autocomplete="url">
                </div>
            </div>
            <div class="field-grid trip-edit-custom-link-block trip-edit-link-2<?php echo $showCustomLink2 ? '' : ' is-hidden'; ?>" id="tripEditCustomLink2">
                <div class="field">
                    <label for="custom_link_2_label">Link 2: Name</label>
                    <input type="text" id="custom_link_2_label" name="custom_link_2_label" maxlength="80"
                        value="<?php echo womgo_h($formCustomLink2Label); ?>"
                        placeholder="e.g. Expense sharing">
                </div>
                <div class="field">
                    <label for="custom_link_2_url">URL</label>
                    <input type="url" id="custom_link_2_url" name="custom_link_2_url" maxlength="500"
                        value="<?php echo womgo_h($formCustomLink2Url); ?>"
                        placeholder="https://…"
                        inputmode="url" autocomplete="url">
                </div>
            </div>
            <p class="trip-edit-custom-link-add-wrap<?php echo $showCustomLinkAdd ? '' : ' is-hidden'; ?>" id="tripEditCustomLinkAddWrap">
                <button type="button" class="trip-edit-custom-link-add" id="tripEditCustomLinkAdd">
                    <?php echo $showCustomLink1 ? 'Add another custom link' : 'Add custom link'; ?>
                </button>
            </p>
        </div>
        <div class="btn-row trip-edit-submit">
            <button class="btn" type="submit"><?php echo $isEditing ? 'Save changes' : 'Create trip'; ?></button>
            <a class="btn secondary" href="<?php echo $isEditing ? 'trip.php?id=' . womgo_h(rawurlencode($existing['id'])) : 'index.php'; ?>">Cancel</a>
        </div>
    </form>
</div>

<?php if ($isEditing && is_string($existingImagePath) && $existingImagePath !== '') { ?>
<script>
(function () {
    var preview = document.getElementById('tripEditImagePreview');
    var uploadWrap = document.getElementById('tripEditImageUpload');
    var fileInput = document.getElementById('trip_image');
    var removeInput = document.getElementById('remove_image');
    var editBtn = document.getElementById('tripEditImageEdit');
    var removeBtn = document.getElementById('tripEditImageRemove');
    if (!preview || !uploadWrap || !fileInput || !removeInput || !editBtn || !removeBtn) {
        return;
    }

    function showUpload() {
        preview.hidden = true;
        uploadWrap.classList.remove('trip-edit-image-upload--hidden');
    }

    function showPreview() {
        preview.hidden = false;
        uploadWrap.classList.add('trip-edit-image-upload--hidden');
    }

    editBtn.addEventListener('click', function () {
        fileInput.click();
    });

    removeBtn.addEventListener('click', function () {
        removeInput.value = '1';
        fileInput.value = '';
        showUpload();
    });

    fileInput.addEventListener('change', function () {
        if (!fileInput.files || fileInput.files.length === 0) {
            return;
        }
        removeInput.value = '0';
        var img = preview.querySelector('img');
        if (img && window.URL && URL.createObjectURL) {
            img.src = URL.createObjectURL(fileInput.files[0]);
        }
        showPreview();
    });
})();
</script>
<?php } ?>

<script>
(function () {
    var link1 = document.getElementById('tripEditCustomLink1');
    var link2 = document.getElementById('tripEditCustomLink2');
    var addWrap = document.getElementById('tripEditCustomLinkAddWrap');
    var addBtn = document.getElementById('tripEditCustomLinkAdd');
    if (!link1 || !link2 || !addWrap || !addBtn) {
        return;
    }

    function isVisible(el) {
        return el && !el.classList.contains('is-hidden');
    }

    function showBlock(el) {
        el.classList.remove('is-hidden');
    }

    function hideBlock(el) {
        el.classList.add('is-hidden');
    }

    function syncAddLink() {
        if (isVisible(link1) && isVisible(link2)) {
            hideBlock(addWrap);
            return;
        }
        showBlock(addWrap);
        addBtn.textContent = isVisible(link1) ? 'Add another custom link' : 'Add custom link';
    }

    addBtn.addEventListener('click', function () {
        if (!isVisible(link1)) {
            showBlock(link1);
            var firstInput = link1.querySelector('input');
            if (firstInput) {
                firstInput.focus();
            }
        } else if (!isVisible(link2)) {
            showBlock(link2);
            var secondInput = link2.querySelector('input');
            if (secondInput) {
                secondInput.focus();
            }
        }
        syncAddLink();
    });

    syncAddLink();
})();
</script>

<?php if ($isEditing) {
    $tripUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http')
        . '://' . ($_SERVER['HTTP_HOST'] ?? 'womgo.com')
        . '/trip.php?id=' . rawurlencode($existing['id']);
    ?>
<div class="card" style="margin-top:1.25rem">
    <h2 class="section-title" style="margin-top:0">Share this trip</h2>
    <p class="hint" style="margin:0 0 0.75rem">Anyone with this link can view the itinerary. Participants can edit and invite others.</p>
    <div class="trip-share-link">
        <input type="text" id="tripShareUrl" class="trip-share-link-input" readonly
               value="<?php echo womgo_h($tripUrl); ?>"
               aria-label="Trip share link">
        <button type="button" class="trip-share-copy" id="tripShareCopyBtn"
                aria-label="Copy link" title="Copy link">
            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
            </svg>
        </button>
    </div>
    <script>
    (function () {
        var btn = document.getElementById('tripShareCopyBtn');
        var input = document.getElementById('tripShareUrl');
        if (!btn || !input) {
            return;
        }
        input.addEventListener('click', function () {
            input.select();
        });
        btn.addEventListener('click', function () {
            var text = input.value;
            function markCopied(ok) {
                btn.classList.toggle('is-copied', ok);
                btn.setAttribute('aria-label', ok ? 'Copied' : 'Copy link');
                btn.title = ok ? 'Copied' : 'Copy link';
            }
            function fallbackCopy() {
                input.focus();
                input.select();
                try {
                    markCopied(document.execCommand('copy'));
                } catch (e) {
                    markCopied(false);
                }
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () {
                    markCopied(true);
                    setTimeout(function () { markCopied(false); }, 2000);
                }).catch(fallbackCopy);
            } else {
                fallbackCopy();
                setTimeout(function () { markCopied(false); }, 2000);
            }
        });
    })();
    </script>

    <h2 id="participants" class="section-title" style="margin-top:2rem">Participants</h2>
    <p class="hint" style="margin:0.75rem 0">Invite someone by email. If they do not have a womgo account yet, the trip will show up for them when they sign up.
    <br><br>Participants will receive an email the day before each day with items on the itinerary to be reminded of what to do the next day.
    </p>
    <?php if ($memberError !== '') {
        womgo_flash('err', $memberError);
    }
    if ($memberOk !== '') {
        womgo_flash('ok', $memberOk);
    } ?>
    <?php if ($participants !== []) { ?>
    <ul class="trip-members-list">
        <?php foreach ($participants as $m) {
            $isPending = ($m['status'] ?? 'active') === 'pending';
            $isOwnerRow = ($m['role'] ?? '') === 'owner';
            $label = $m['name'] !== '' ? $m['name'] : $m['email'];
            $memberUserId = (string) ($m['user_id'] ?? '');
            $memberOptedOut = $memberUserId !== '' && !empty($digestOptOutByUser[$memberUserId]);
            $rowRole = $isOwnerRow ? 'owner' : ($isPending ? 'pending' : 'active');
            ?>
        <li>
            <button type="button" class="trip-member-row trip-member-open"
                    data-name="<?php echo womgo_h($label); ?>"
                    data-email="<?php echo womgo_h($m['email']); ?>"
                    data-role="<?php echo $rowRole; ?>"
                    data-user-id="<?php echo womgo_h($memberUserId); ?>"
                    data-invite-id="<?php echo (int) ($m['invite_id'] ?? 0); ?>"
                    data-opted-out="<?php echo $memberOptedOut ? '1' : '0'; ?>"
                    aria-haspopup="dialog" aria-controls="tripMemberDialog">
                <span class="trip-member-name">
                    <?php echo womgo_h($label); ?>
                    <?php if ($isPending) { ?>
                    <span class="trip-member-pending">Pending</span>
                    <?php } ?>
                </span>
                <svg class="trip-member-chevron" xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"
                     fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m9 18 6-6-6-6"/>
                </svg>
            </button>
        </li>
        <?php } ?>
    </ul>
    <?php } else { ?>
    <p class="hint" style="margin:0 0 0.75rem">No participants yet.</p>
    <?php } ?>
    <button type="button" class="trip-add-participant-link" id="tripAddMemberBtn"
            aria-haspopup="dialog" aria-controls="tripAddMemberDialog">
        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
            <circle cx="9" cy="7" r="4"/>
            <line x1="19" y1="8" x2="19" y2="14"/>
            <line x1="22" y1="11" x2="16" y2="11"/>
        </svg>
        <span>Add participant</span>
    </button>

    <dialog class="trip-notif-dialog" id="tripAddMemberDialog" aria-labelledby="tripAddMemberTitle">
        <form method="post" action="trip-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>#participants"
              class="trip-notif-dialog__inner">
            <div class="trip-notif-dialog__head">
                <h2 id="tripAddMemberTitle" class="trip-notif-dialog__title">Add participant</h2>
                <button type="button" class="trip-notif-dialog__close" id="tripAddMemberClose" aria-label="Close">&times;</button>
            </div>
            <p class="hint" style="margin:0 0 1rem">Invite someone by email. If they do not have a womgo account yet, the trip will show up for them when they sign up.</p>
            <input type="hidden" name="trip_action" value="add_member">
            <div class="field" style="margin-bottom:0.75rem">
                <label for="member_email">Email address</label>
                <input type="email" id="member_email" name="member_email" required maxlength="255"
                       placeholder="friend@example.com" autocomplete="email">
            </div>
            <div class="btn-row" style="margin-top:1rem;justify-content:flex-end">
                <button type="button" class="btn secondary" id="tripAddMemberCancel">Cancel</button>
                <button type="submit" class="btn">Invite</button>
            </div>
        </form>
    </dialog>
    <script>
    (function () {
        var btn = document.getElementById('tripAddMemberBtn');
        var dlg = document.getElementById('tripAddMemberDialog');
        if (!btn || !dlg) { return; }
        var closeBtn = document.getElementById('tripAddMemberClose');
        var cancelBtn = document.getElementById('tripAddMemberCancel');
        var emailEl = document.getElementById('member_email');
        function open() {
            if (typeof dlg.showModal === 'function') { dlg.showModal(); }
            else { dlg.setAttribute('open', ''); }
            if (emailEl) { setTimeout(function () { emailEl.focus(); }, 0); }
        }
        function close() {
            if (typeof dlg.close === 'function') { dlg.close(); }
            else { dlg.removeAttribute('open'); }
        }
        btn.addEventListener('click', open);
        if (closeBtn) { closeBtn.addEventListener('click', close); }
        if (cancelBtn) { cancelBtn.addEventListener('click', close); }
        dlg.addEventListener('click', function (e) { if (e.target === dlg) { close(); } });
        dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
        <?php if ($memberError !== '') { ?>
        open();
        <?php } ?>
    })();
    </script>

    <dialog class="trip-notif-dialog" id="tripMemberDialog" aria-labelledby="tripMemberTitle">
        <div class="trip-notif-dialog__inner">
            <div class="trip-notif-dialog__head">
                <h2 id="tripMemberTitle" class="trip-notif-dialog__title">Participant</h2>
                <button type="button" class="trip-notif-dialog__close" id="tripMemberClose" aria-label="Close">&times;</button>
            </div>
            <p class="trip-member-dialog-email" id="tripMemberEmail" style="margin:0 0 0.25rem"></p>
            <p class="hint" id="tripMemberRole" style="margin:0 0 1rem" hidden></p>

            <form method="post" action="trip-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>#participants"
                  id="tripMemberNotifForm">
                <p class="hint" style="margin:0 0 0.75rem">Choose whether <span id="tripMemberWho">this participant</span> receives the daily reminder email the evening before each day that has planned items.</p>
                <input type="hidden" name="trip_action" value="set_notifications">
                <input type="hidden" name="notif_user_id" id="tripMemberNotifUserId" value="">
                <label class="trip-notif-option">
                    <input type="radio" name="digest_opt" value="in" id="tripMemberNotifIn" checked>
                    <span><strong>Receive tomorrow’s plan emails</strong><br>
                        <span class="hint">A reminder the evening before each day with items.</span></span>
                </label>
                <label class="trip-notif-option">
                    <input type="radio" name="digest_opt" value="out" id="tripMemberNotifOut">
                    <span><strong>Don’t send these emails</strong><br>
                        <span class="hint">Can be turned back on here at any time.</span></span>
                </label>
                <div class="btn-row" style="margin-top:1rem;justify-content:flex-end">
                    <button type="submit" class="btn">Save notifications</button>
                </div>
            </form>

            <form method="post" action="trip-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>"
                  id="tripMemberRemoveForm" class="trip-member-remove-form" style="margin-top:1rem">
                <input type="hidden" name="trip_action" id="tripMemberRemoveAction" value="remove_member">
                <input type="hidden" name="member_user_id" id="tripMemberRemoveUserId" value="">
                <input type="hidden" name="member_invite_id" id="tripMemberRemoveInviteId" value="">
                <button type="submit" class="btn danger block">Remove participant</button>
            </form>
        </div>
    </dialog>
    <script>
    (function () {
        var dlg = document.getElementById('tripMemberDialog');
        if (!dlg) { return; }
        var closeBtn = document.getElementById('tripMemberClose');
        var titleEl = document.getElementById('tripMemberTitle');
        var emailEl = document.getElementById('tripMemberEmail');
        var roleEl = document.getElementById('tripMemberRole');
        var whoEl = document.getElementById('tripMemberWho');
        var notifForm = document.getElementById('tripMemberNotifForm');
        var notifUserId = document.getElementById('tripMemberNotifUserId');
        var inRadio = document.getElementById('tripMemberNotifIn');
        var outRadio = document.getElementById('tripMemberNotifOut');
        var removeForm = document.getElementById('tripMemberRemoveForm');
        var removeAction = document.getElementById('tripMemberRemoveAction');
        var removeUserId = document.getElementById('tripMemberRemoveUserId');
        var removeInviteId = document.getElementById('tripMemberRemoveInviteId');

        function open() {
            if (typeof dlg.showModal === 'function') { dlg.showModal(); }
            else { dlg.setAttribute('open', ''); }
        }
        function close() {
            if (typeof dlg.close === 'function') { dlg.close(); }
            else { dlg.removeAttribute('open'); }
        }

        document.querySelectorAll('.trip-member-open').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var name = btn.getAttribute('data-name') || 'Participant';
                var email = btn.getAttribute('data-email') || '';
                var role = btn.getAttribute('data-role') || 'active';
                var userId = btn.getAttribute('data-user-id') || '';
                var inviteId = btn.getAttribute('data-invite-id') || '0';
                var optedOut = btn.getAttribute('data-opted-out') === '1';

                if (titleEl) { titleEl.textContent = name; }
                if (emailEl) { emailEl.textContent = email; }
                if (roleEl) {
                    if (role === 'owner') { roleEl.textContent = 'Trip owner'; roleEl.hidden = false; }
                    else if (role === 'pending') { roleEl.textContent = 'Invitation pending'; roleEl.hidden = false; }
                    else { roleEl.hidden = true; }
                }

                // Notifications: available for active members and the owner.
                var canNotify = role !== 'pending' && userId !== '';
                if (notifForm) { notifForm.hidden = !canNotify; }
                if (canNotify) {
                    if (notifUserId) { notifUserId.value = userId; }
                    if (whoEl) { whoEl.textContent = name; }
                    if (inRadio) { inRadio.checked = !optedOut; }
                    if (outRadio) { outRadio.checked = optedOut; }
                }

                // Remove: everyone except the owner.
                var canRemove = role !== 'owner';
                if (removeForm) { removeForm.hidden = !canRemove; }
                if (canRemove) {
                    var pending = role === 'pending';
                    if (removeAction) { removeAction.value = pending ? 'remove_invite' : 'remove_member'; }
                    if (removeUserId) { removeUserId.value = pending ? '' : userId; }
                    if (removeInviteId) { removeInviteId.value = pending ? inviteId : '0'; }
                    removeForm.onsubmit = function () {
                        return confirm('Remove ' + name + (pending ? ' invitation' : ' as a participant') + '?');
                    };
                }

                open();
            });
        });

        if (closeBtn) { closeBtn.addEventListener('click', close); }
        dlg.addEventListener('click', function (e) { if (e.target === dlg) { close(); } });
        dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(); });
    })();
    </script>
</div>
<?php } ?>

<?php if ($isEditing && $isOwner) { ?>
<div class="card" style="margin-top:1.25rem;border-color:#fecaca;background:#fff7f7">
    <h2 style="font-size:1rem;margin:0 0 0.5rem;color:#991b1b">Danger zone</h2>
    <p class="hint" style="margin:0 0 0.75rem">Deleting a trip also removes all its planned items. This can't be undone.</p>
    <form method="post" action="trip-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>"
        onsubmit="return confirm('Delete &quot;<?php echo womgo_h(addslashes($existing['name'])); ?>&quot; and all its plans?');">
        <input type="hidden" name="trip_action" value="delete">
        <button class="btn danger" type="submit">Delete this trip</button>
    </form>
</div>
<?php }

?>
<?php
womgo_layout_end(['scripts' => ['assets/attachment-view.js']]);
