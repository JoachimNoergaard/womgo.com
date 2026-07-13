<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';
require_once __DIR__ . '/includes/uploads.php';
require_once __DIR__ . '/includes/itinerary-digest.php';
require_once __DIR__ . '/includes/rating-reminder.php';
require_once __DIR__ . '/includes/settle-link.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: landing.php', true, 303);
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
            $memberOk = womgo_t('tripedit.invite_saved');
        } else {
            $memberOk = womgo_t('tripedit.member_added');
        }
        if ($addResult['error'] === null) {
            // Mirror the new participant into the linked Settle group, if any.
            womgo_settle_sync_trip_participants($pdo, $existing);
        }
        $participants = womgo_list_trip_participants($pdo, $existing['id']);
    } elseif ($action === 'remove_member' && $existing !== null) {
        $removeId = womgo_parse_uuid_param($_POST['member_user_id'] ?? '');
        if ($removeId !== null && womgo_remove_trip_member($pdo, $existing['id'], $user['id'], $removeId)) {
            $memberOk = womgo_t('tripedit.member_removed');
        }
        $participants = womgo_list_trip_participants($pdo, $existing['id']);
    } elseif ($action === 'remove_invite' && $existing !== null) {
        $inviteId = (int) ($_POST['member_invite_id'] ?? 0);
        if (womgo_remove_trip_member_invite($pdo, $existing['id'], $user['id'], $inviteId)) {
            $memberOk = womgo_t('tripedit.invite_removed');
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
            $digestOptIn = (string) ($_POST['digest_opt'] ?? 'in') !== 'out';
            $ratingReminderOptIn = (string) ($_POST['rating_reminder_opt'] ?? 'in') !== 'out';
            try {
                if ($digestOptIn) {
                    womgo_digest_opt_in($pdo, $notifUserId, $existing['id']);
                } else {
                    womgo_digest_opt_out($pdo, $notifUserId, $existing['id']);
                }
                if ($ratingReminderOptIn) {
                    womgo_rating_reminder_opt_in($pdo, $notifUserId, $existing['id']);
                } else {
                    womgo_rating_reminder_opt_out($pdo, $notifUserId, $existing['id']);
                }
            } catch (PDOException $e) {
                // Opt-out tables missing or unavailable; ignore so the page still loads.
            }
        }
        header('Location: trip-edit.php?id=' . rawurlencode($existing['id']) . '#participants', true, 303);
        exit;
    } elseif ($action === 'create_settle_group' && $existing !== null) {
        $link1Set = trim((string) ($existing['custom_link_url'] ?? '')) !== '';
        $link2Set = trim((string) ($existing['custom_link_2_url'] ?? '')) !== '';
        if ($link1Set && $link2Set) {
            $error = womgo_t('tripedit.settle_err_no_slot');
        } elseif (!womgo_settle_available()) {
            $error = womgo_t('tripedit.settle_err_unavailable');
        } else {
            $groupId = womgo_settle_create_group_for_trip($pdo, $existing);
            if ($groupId === null) {
                $error = womgo_t('tripedit.settle_err_create');
            } else {
                $settleUrl = womgo_settle_group_url($groupId);
                $settleLabel = mb_substr(womgo_t('tripedit.settle_link_label'), 0, 80);
                if (!$link1Set) {
                    $pdo->prepare('UPDATE trips SET custom_link_label = ?, custom_link_url = ? WHERE id = ?')
                        ->execute([$settleLabel, $settleUrl, $existing['id']]);
                } else {
                    $pdo->prepare('UPDATE trips SET custom_link_2_label = ?, custom_link_2_url = ? WHERE id = ?')
                        ->execute([$settleLabel, $settleUrl, $existing['id']]);
                }
                header('Location: trip-edit.php?id=' . rawurlencode($existing['id']) . '#customLinks', true, 303);
                exit;
            }
        }
    }

    if ($action !== 'save') {
        // member add/remove handled above; delete handled above
    } else {
    $formName = trim((string) ($_POST['name'] ?? ''));
    $formDestination = trim((string) ($_POST['destination'] ?? ''));
    $formStart = trim((string) ($_POST['start_date'] ?? ''));
    $formEnd = trim((string) ($_POST['end_date'] ?? ''));
    if (isset($_POST['no_dates'])) {
        $formStart = '';
        $formEnd = '';
    }
    $formDescription = trim((string) ($_POST['description'] ?? ''));
    $formCustomLinkLabel = trim((string) ($_POST['custom_link_label'] ?? ''));
    $formCustomLinkUrl = trim((string) ($_POST['custom_link_url'] ?? ''));
    $formCustomLink2Label = trim((string) ($_POST['custom_link_2_label'] ?? ''));
    $formCustomLink2Url = trim((string) ($_POST['custom_link_2_url'] ?? ''));
    $removeImage = isset($_POST['remove_image']) && (string) $_POST['remove_image'] === '1';

    if ($formName === '') {
        $error = womgo_t('tripedit.err_name');
    } else {
        $startNorm = $formStart === '' ? null : womgo_parse_date_input($formStart);
        if ($formStart !== '' && $startNorm === null) {
            $error = womgo_t('tripedit.err_start');
        }
        $endNorm = $formEnd === '' ? null : womgo_parse_date_input($formEnd);
        if ($error === '' && $formEnd !== '' && $endNorm === null) {
            $error = womgo_t('tripedit.err_end');
        }
        if ($error === '' && $startNorm !== null && $endNorm !== null && $endNorm < $startNorm) {
            $error = womgo_t('tripedit.err_end_before');
        }
        $customLinkLabelNorm = null;
        $customLinkUrlNorm = null;
        $customLink2LabelNorm = null;
        $customLink2UrlNorm = null;
        if ($error === '') {
            $link1 = womgo_normalize_trip_custom_link_pair($formCustomLinkLabel, $formCustomLinkUrl, womgo_t('tripedit.custom_link_1'));
            if ($link1['error'] !== null) {
                $error = $link1['error'];
            } else {
                $customLinkLabelNorm = $link1['label'];
                $customLinkUrlNorm = $link1['url'];
            }
        }
        if ($error === '') {
            $link2 = womgo_normalize_trip_custom_link_pair($formCustomLink2Label, $formCustomLink2Url, womgo_t('tripedit.custom_link_2'));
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
                    $error = womgo_t('tripedit.err_image');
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

            header('Location: ' . womgo_trip_page_href($savedTripId, ['offlineRefresh' => true]), true, 303);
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

// Per-participant email opt-out status (default is opted in).
$digestOptOutByUser = [];
$ratingReminderOptOutByUser = [];
if ($existing !== null) {
    foreach ($participants as $p) {
        $uid = (string) ($p['user_id'] ?? '');
        if ($uid !== '' && ($p['status'] ?? 'active') === 'active' && !isset($digestOptOutByUser[$uid])) {
            $digestOptOutByUser[$uid] = womgo_digest_user_opted_out($pdo, $uid, $existing['id']);
            $ratingReminderOptOutByUser[$uid] = womgo_rating_reminder_user_opted_out($pdo, $uid, $existing['id']);
        }
    }
}

$isEditing = $existing !== null;
$pageTitle = $isEditing ? womgo_t('tripedit.page_title_edit') : womgo_t('tripedit.page_title_new');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string) ($_POST['trip_action'] ?? 'save') === 'save') {
    $noDatesChecked = isset($_POST['no_dates']);
} else {
    $noDatesChecked = $isEditing && $formStart === '' && $formEnd === '';
}

$showCustomLink1 = trim($formCustomLinkLabel) !== '' || trim($formCustomLinkUrl) !== '';
$showCustomLink2 = trim($formCustomLink2Label) !== '' || trim($formCustomLink2Url) !== '';
if ($showCustomLink2) {
    $showCustomLink1 = true;
}
$showCustomLinkAdd = !$showCustomLink1 || !$showCustomLink2;

// Settle expense-splitting group: shown for saved trips whenever a custom-link
// slot is free (even if the other slot already links to a Settle group).
$savedLink1Set = $isEditing && trim((string) ($existing['custom_link_url'] ?? '')) !== '';
$savedLink2Set = $isEditing && trim((string) ($existing['custom_link_2_url'] ?? '')) !== '';
$hasSettleGroupLink = $isEditing && (
    womgo_settle_url_is_group((string) ($existing['custom_link_url'] ?? ''))
    || womgo_settle_url_is_group((string) ($existing['custom_link_2_url'] ?? ''))
);
$showSettleGroupBtn = $isEditing
    && womgo_settle_available()
    && (!$savedLink1Set || !$savedLink2Set);

womgo_layout_start([
    'title' => $pageTitle,
    'brandWordmark' => true,
    'brandWatermark' => true,
    'dataTripId' => $isEditing ? (string) $existing['id'] : '',
]);
?>
<div class="page-header-row page-header-row--back-first">
    <a class="page-header-back" href="<?php echo $isEditing ? 'trip.php?id=' . womgo_h(rawurlencode($existing['id'])) : 'index.php'; ?>" aria-label="<?php echo womgo_te('tripedit.back'); ?>">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m15 18-6-6 6-6"/>
        </svg>
    </a>
    <div>
        <h1 class="page-title"><?php echo $isEditing ? womgo_te('tripedit.heading_edit') : womgo_te('tripedit.heading_new'); ?></h1>
    </div>
</div>

<?php if ($error !== '') {
    womgo_flash('err', $error);
} ?>

<div class="card card-lg">
    <form class="trip-edit-form" id="trip-edit-form" method="post" action="trip-edit.php<?php echo $isEditing ? '?id=' . womgo_h(rawurlencode($existing['id'])) : ''; ?>" novalidate enctype="multipart/form-data">
        <div class="field">
            <label for="name"><?php echo womgo_te('tripedit.name'); ?></label>
            <input type="text" id="name" name="name" required maxlength="160"
                value="<?php echo womgo_h($formName); ?>"
                placeholder="<?php echo womgo_te('tripedit.name_ph'); ?>">
        </div>
        <div class="field trip-edit-image-field">
            <label for="trip_image"><?php echo womgo_te('tripedit.image'); ?></label>
            <?php
            $showExistingImage = $isEditing
                && is_string($existingImagePath)
                && $existingImagePath !== ''
                && !(isset($_POST['remove_image']) && (string) $_POST['remove_image'] === '1');
            ?>
            <?php if ($showExistingImage) { ?>
                <div class="trip-edit-image-preview" id="tripEditImagePreview">
                    <img src="<?php echo womgo_h('file.php?kind=trip_image&trip=' . rawurlencode($existing['id']) . '&v=' . substr(md5((string) ($existingImagePath ?? '')), 0, 10)); ?>"
                         alt="<?php echo womgo_te('tripedit.image'); ?>">
                    <div class="trip-edit-image-actions">
                        <button type="button" class="trip-edit-image-btn" id="tripEditImageEdit"
                                aria-label="<?php echo womgo_te('tripedit.change_image'); ?>" title="<?php echo womgo_te('tripedit.change_image'); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 20h9"/>
                                <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                            </svg>
                        </button>
                        <button type="button" class="trip-edit-image-btn trip-edit-image-btn--danger" id="tripEditImageRemove"
                                aria-label="<?php echo womgo_te('tripedit.remove_image'); ?>" title="<?php echo womgo_te('tripedit.remove_image'); ?>">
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
                <input type="file" id="trip_image" name="trip_image" accept="image/*" class="trip-edit-file-input">
                <div class="trip-edit-file-control">
                    <label for="trip_image" class="btn secondary trip-edit-file-btn">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                            <polyline points="17 8 12 3 7 8"/>
                            <line x1="12" x2="12" y1="3" y2="15"/>
                        </svg>
                        <?php echo womgo_te('tripedit.choose_image'); ?>
                    </label>
                    <span class="trip-edit-file-name" id="tripEditFileName"><?php echo womgo_te('tripedit.no_file'); ?></span>
                </div>
            </div>
            <p class="hint" style="margin:0.4rem 0 0"><?php echo womgo_te('tripedit.image_hint'); ?></p>
        </div>
        <div class="field">
            <label for="destination"><?php echo womgo_te('tripedit.destination'); ?></label>
            <input type="text" id="destination" name="destination" maxlength="200"
                value="<?php echo womgo_h($formDestination); ?>"
                placeholder="<?php echo womgo_te('tripedit.destination_ph'); ?>">
        </div>
        <div class="field-grid" id="tripEditDateGrid">
            <div class="field">
                <label for="start_date"><?php echo womgo_te('tripedit.start_date'); ?></label>
                <input type="date" id="start_date" name="start_date" lang="<?php echo womgo_h(womgo_date_input_lang()); ?>"
                    value="<?php echo womgo_h($formStart); ?>"<?php echo $noDatesChecked ? ' disabled' : ''; ?>>
            </div>
            <div class="field">
                <label for="end_date"><?php echo womgo_te('tripedit.end_date'); ?></label>
                <input type="date" id="end_date" name="end_date" lang="<?php echo womgo_h(womgo_date_input_lang()); ?>"
                    value="<?php echo womgo_h($formEnd); ?>"<?php echo $noDatesChecked ? ' disabled' : ''; ?>>
            </div>
        </div>
        <div class="field" style="margin-bottom:1rem">
            <label class="check-row">
                <input type="checkbox" id="no_dates" name="no_dates" value="1"<?php echo $noDatesChecked ? ' checked' : ''; ?>>
                <span><?php echo womgo_te('tripedit.no_dates'); ?></span>
            </label>
        </div>
        <div class="field trip-edit-notes">
            <label for="description"><?php echo womgo_te('tripedit.description'); ?></label>
            <textarea id="description" name="description" rows="4"
                placeholder="<?php echo womgo_te('tripedit.description_ph'); ?>"><?php echo womgo_h($formDescription); ?></textarea>
        </div>
        <div class="trip-edit-custom-links" id="customLinks">
            <h2 class="section-title" style="margin-top:0.5rem"><?php echo womgo_te('tripedit.custom_links'); ?></h2>
            <p class="hint" style="margin:0 0 0.75rem"><?php echo womgo_te('tripedit.custom_links_hint'); ?></p>

            <div class="field-grid trip-edit-custom-link-block<?php echo $showCustomLink1 ? '' : ' is-hidden'; ?>" id="tripEditCustomLink1">
                <div class="field">
                    <label for="custom_link_label"><?php echo womgo_te('tripedit.link1_name'); ?></label>
                    <input type="text" id="custom_link_label" name="custom_link_label" maxlength="80"
                        value="<?php echo womgo_h($formCustomLinkLabel); ?>"
                        placeholder="<?php echo womgo_te('tripedit.link1_name_ph'); ?>">
                </div>
                <div class="field">
                    <label for="custom_link_url"><?php echo womgo_te('tripedit.url'); ?></label>
                    <input type="url" id="custom_link_url" name="custom_link_url" maxlength="500"
                        value="<?php echo womgo_h($formCustomLinkUrl); ?>"
                        placeholder="https://…"
                        inputmode="url" autocomplete="url">
                </div>
            </div>
            <div class="field-grid trip-edit-custom-link-block trip-edit-link-2<?php echo $showCustomLink2 ? '' : ' is-hidden'; ?>" id="tripEditCustomLink2">
                <div class="field">
                    <label for="custom_link_2_label"><?php echo womgo_te('tripedit.link2_name'); ?></label>
                    <input type="text" id="custom_link_2_label" name="custom_link_2_label" maxlength="80"
                        value="<?php echo womgo_h($formCustomLink2Label); ?>"
                        placeholder="<?php echo womgo_te('tripedit.link2_name_ph'); ?>">
                </div>
                <div class="field">
                    <label for="custom_link_2_url"><?php echo womgo_te('tripedit.url'); ?></label>
                    <input type="url" id="custom_link_2_url" name="custom_link_2_url" maxlength="500"
                        value="<?php echo womgo_h($formCustomLink2Url); ?>"
                        placeholder="https://…"
                        inputmode="url" autocomplete="url">
                </div>
            </div>
            <p class="trip-edit-custom-link-add-wrap<?php echo $showCustomLinkAdd ? '' : ' is-hidden'; ?>" id="tripEditCustomLinkAddWrap">
                <button type="button" class="trip-edit-custom-link-add" id="tripEditCustomLinkAdd">
                    <?php echo $showCustomLink1 ? womgo_te('tripedit.add_another_link') : womgo_te('tripedit.add_link'); ?>
                </button>
            </p>
            <?php if ($showSettleGroupBtn) { ?>
            <p class="trip-edit-custom-link-add-wrap">
                <button type="submit" form="tripSettleGroupForm" class="trip-edit-custom-link-add">
                    <?php echo womgo_te('tripedit.settle_create_btn'); ?>
                </button>
            </p>
            <?php } elseif ($hasSettleGroupLink) { ?>
            <p class="hint trip-edit-settle-linked" style="margin:0.75rem 0 0"><?php echo womgo_te('tripedit.settle_linked_note'); ?></p>
            <?php } ?>
        </div>
        <div class="btn-row trip-edit-submit">
            <button class="btn" type="submit" id="trip-edit-save-btn"
                data-shortcut-title="<?php echo womgo_h(womgo_t('itemedit.save_shortcut')); ?>"><?php echo $isEditing ? womgo_te('tripedit.save_changes') : womgo_te('tripedit.create_trip'); ?></button>
            <a class="btn secondary" href="<?php echo $isEditing ? 'trip.php?id=' . womgo_h(rawurlencode($existing['id'])) : 'index.php'; ?>"><?php echo womgo_te('common.cancel'); ?></a>
        </div>
    </form>
</div>

<?php if ($showSettleGroupBtn) { ?>
<form method="post" id="tripSettleGroupForm"
      action="trip-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>#customLinks"
      onsubmit="return confirm(<?php echo womgo_h(json_encode(womgo_t('tripedit.settle_confirm'), JSON_UNESCAPED_UNICODE)); ?>);">
    <input type="hidden" name="trip_action" value="create_settle_group">
</form>
<?php } ?>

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
    var checkbox = document.getElementById('no_dates');
    var startInput = document.getElementById('start_date');
    var endInput = document.getElementById('end_date');
    if (!checkbox || !startInput || !endInput) {
        return;
    }
    function apply() {
        var dreaming = checkbox.checked;
        [startInput, endInput].forEach(function (input) {
            input.disabled = dreaming;
            if (dreaming) {
                input.value = '';
            }
            input.closest('.field').classList.toggle('is-disabled', dreaming);
        });
    }
    checkbox.addEventListener('change', apply);
    apply();
})();
</script>

<script>
(function () {
    var fileInput = document.getElementById('trip_image');
    var nameEl = document.getElementById('tripEditFileName');
    if (!fileInput || !nameEl) {
        return;
    }
    var defaultText = nameEl.textContent;
    fileInput.addEventListener('change', function () {
        if (fileInput.files && fileInput.files.length > 0) {
            nameEl.textContent = fileInput.files[0].name;
        } else {
            nameEl.textContent = defaultText;
        }
    });
})();
</script>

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
        addBtn.textContent = isVisible(link1) ? <?php echo json_encode(womgo_t('tripedit.add_another_link'), JSON_UNESCAPED_UNICODE); ?> : <?php echo json_encode(womgo_t('tripedit.add_link'), JSON_UNESCAPED_UNICODE); ?>;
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
    <h2 class="section-title" style="margin-top:0"><?php echo womgo_te('tripedit.share_title'); ?></h2>
    <p class="hint" style="margin:0 0 0.75rem"><?php echo womgo_te('tripedit.share_hint'); ?></p>
    <div class="trip-share-link">
        <input type="text" id="tripShareUrl" class="trip-share-link-input" readonly
               value="<?php echo womgo_h($tripUrl); ?>"
               aria-label="<?php echo womgo_te('tripedit.share_link_label'); ?>">
        <button type="button" class="trip-share-copy" id="tripShareCopyBtn"
                aria-label="<?php echo womgo_te('tripedit.copy_link'); ?>" title="<?php echo womgo_te('tripedit.copy_link'); ?>">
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
                btn.setAttribute('aria-label', ok ? <?php echo json_encode(womgo_t('tripedit.copied'), JSON_UNESCAPED_UNICODE); ?> : <?php echo json_encode(womgo_t('tripedit.copy_link'), JSON_UNESCAPED_UNICODE); ?>);
                btn.title = ok ? <?php echo json_encode(womgo_t('tripedit.copied'), JSON_UNESCAPED_UNICODE); ?> : <?php echo json_encode(womgo_t('tripedit.copy_link'), JSON_UNESCAPED_UNICODE); ?>;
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

    <h2 id="participants" class="section-title" style="margin-top:2rem"><?php echo womgo_te('tripedit.participants'); ?></h2>
    <p class="hint" style="margin:0.75rem 0"><?php echo womgo_te('tripedit.participants_hint1'); ?>
    <br><br><?php echo womgo_te('tripedit.participants_hint2'); ?>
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
            $memberRatingOptedOut = $memberUserId !== '' && !empty($ratingReminderOptOutByUser[$memberUserId]);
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
                    data-rating-opted-out="<?php echo $memberRatingOptedOut ? '1' : '0'; ?>"
                    aria-haspopup="dialog" aria-controls="tripMemberDialog">
                <span class="trip-member-name">
                    <?php echo womgo_h($label); ?>
                    <?php if ($isPending) { ?>
                    <span class="trip-member-pending"><?php echo womgo_te('tripedit.pending'); ?></span>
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
    <p class="hint" style="margin:0 0 0.75rem"><?php echo womgo_te('tripedit.no_participants'); ?></p>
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
        <span><?php echo womgo_te('tripedit.add_participant'); ?></span>
    </button>

    <dialog class="trip-notif-dialog" id="tripAddMemberDialog" aria-labelledby="tripAddMemberTitle">
        <form method="post" action="trip-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>#participants"
              class="trip-notif-dialog__inner">
            <div class="trip-notif-dialog__head">
                <h2 id="tripAddMemberTitle" class="trip-notif-dialog__title"><?php echo womgo_te('tripedit.add_participant'); ?></h2>
                <button type="button" class="trip-notif-dialog__close" id="tripAddMemberClose" aria-label="<?php echo womgo_te('common.close'); ?>">&times;</button>
            </div>
            <p class="hint" style="margin:0 0 1rem"><?php echo womgo_te('tripedit.participants_hint1'); ?></p>
            <input type="hidden" name="trip_action" value="add_member">
            <div class="field" style="margin-bottom:0.75rem">
                <label for="member_email"><?php echo womgo_te('tripedit.email'); ?></label>
                <input type="email" id="member_email" name="member_email" required maxlength="255"
                       placeholder="friend@example.com" autocomplete="email">
            </div>
            <div class="btn-row" style="margin-top:1rem;justify-content:flex-end">
                <button type="button" class="btn secondary" id="tripAddMemberCancel"><?php echo womgo_te('common.cancel'); ?></button>
                <button type="submit" class="btn"><?php echo womgo_te('tripedit.invite'); ?></button>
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
                <h2 id="tripMemberTitle" class="trip-notif-dialog__title"><?php echo womgo_te('tripedit.participant'); ?></h2>
                <button type="button" class="trip-notif-dialog__close" id="tripMemberClose" aria-label="<?php echo womgo_te('common.close'); ?>">&times;</button>
            </div>
            <p class="trip-member-dialog-email" id="tripMemberEmail" style="margin:0 0 0.25rem"></p>
            <p class="hint" id="tripMemberRole" style="margin:0 0 1rem" hidden></p>

            <form method="post" action="trip-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>#participants"
                  id="tripMemberNotifForm">
                <p class="hint" style="margin:0 0 0.75rem"><?php echo womgo_t('tripedit.notif_choose', ['who' => '<span id="tripMemberWho">' . womgo_te('tripedit.this_participant') . '</span>']); ?></p>
                <input type="hidden" name="trip_action" value="set_notifications">
                <input type="hidden" name="notif_user_id" id="tripMemberNotifUserId" value="">
                <p class="trip-notif-section-title"><?php echo womgo_te('tripedit.notif_digest_heading'); ?></p>
                <label class="trip-notif-option">
                    <input type="radio" name="digest_opt" value="in" id="tripMemberNotifIn" checked>
                    <span><strong><?php echo womgo_te('tripedit.notif_in_title'); ?></strong><br>
                        <span class="hint"><?php echo womgo_te('tripedit.notif_in_desc'); ?></span></span>
                </label>
                <label class="trip-notif-option">
                    <input type="radio" name="digest_opt" value="out" id="tripMemberNotifOut">
                    <span><strong><?php echo womgo_te('tripedit.notif_out_title'); ?></strong><br>
                        <span class="hint"><?php echo womgo_te('tripedit.notif_out_desc'); ?></span></span>
                </label>
                <p class="trip-notif-section-title" style="margin-top:1rem"><?php echo womgo_te('tripedit.notif_rating_heading'); ?></p>
                <label class="trip-notif-option">
                    <input type="radio" name="rating_reminder_opt" value="in" id="tripMemberRatingIn" checked>
                    <span><strong><?php echo womgo_te('tripedit.notif_rating_in_title'); ?></strong><br>
                        <span class="hint"><?php echo womgo_te('tripedit.notif_rating_in_desc'); ?></span></span>
                </label>
                <label class="trip-notif-option">
                    <input type="radio" name="rating_reminder_opt" value="out" id="tripMemberRatingOut">
                    <span><strong><?php echo womgo_te('tripedit.notif_rating_out_title'); ?></strong><br>
                        <span class="hint"><?php echo womgo_te('tripedit.notif_rating_out_desc'); ?></span></span>
                </label>
                <div class="btn-row" style="margin-top:1rem;justify-content:flex-end">
                    <button type="submit" class="btn"><?php echo womgo_te('tripedit.save_notifications'); ?></button>
                </div>
            </form>

            <form method="post" action="trip-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>"
                  id="tripMemberRemoveForm" class="trip-member-remove-form" style="margin-top:1rem">
                <input type="hidden" name="trip_action" id="tripMemberRemoveAction" value="remove_member">
                <input type="hidden" name="member_user_id" id="tripMemberRemoveUserId" value="">
                <input type="hidden" name="member_invite_id" id="tripMemberRemoveInviteId" value="">
                <button type="submit" class="btn danger block"><?php echo womgo_te('tripedit.remove_participant'); ?></button>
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
        var ratingInRadio = document.getElementById('tripMemberRatingIn');
        var ratingOutRadio = document.getElementById('tripMemberRatingOut');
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
                var name = btn.getAttribute('data-name') || <?php echo json_encode(womgo_t('tripedit.participant'), JSON_UNESCAPED_UNICODE); ?>;
                var email = btn.getAttribute('data-email') || '';
                var role = btn.getAttribute('data-role') || 'active';
                var userId = btn.getAttribute('data-user-id') || '';
                var inviteId = btn.getAttribute('data-invite-id') || '0';
                var optedOut = btn.getAttribute('data-opted-out') === '1';
                var ratingOptedOut = btn.getAttribute('data-rating-opted-out') === '1';

                if (titleEl) { titleEl.textContent = name; }
                if (emailEl) { emailEl.textContent = email; }
                if (roleEl) {
                    if (role === 'owner') { roleEl.textContent = <?php echo json_encode(womgo_t('tripedit.trip_owner'), JSON_UNESCAPED_UNICODE); ?>; roleEl.hidden = false; }
                    else if (role === 'pending') { roleEl.textContent = <?php echo json_encode(womgo_t('tripedit.invitation_pending'), JSON_UNESCAPED_UNICODE); ?>; roleEl.hidden = false; }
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
                    if (ratingInRadio) { ratingInRadio.checked = !ratingOptedOut; }
                    if (ratingOutRadio) { ratingOutRadio.checked = ratingOptedOut; }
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
                        var tpl = pending
                            ? <?php echo json_encode(womgo_t('tripedit.confirm_remove_invite'), JSON_UNESCAPED_UNICODE); ?>
                            : <?php echo json_encode(womgo_t('tripedit.confirm_remove_member'), JSON_UNESCAPED_UNICODE); ?>;
                        return confirm(tpl.replace('{name}', name));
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
    <h2 style="font-size:1rem;margin:0 0 0.5rem;color:#991b1b"><?php echo womgo_te('tripedit.danger_zone'); ?></h2>
    <p class="hint" style="margin:0 0 0.75rem"><?php echo womgo_te('tripedit.danger_hint'); ?></p>
    <form method="post" action="trip-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>"
        onsubmit="return confirm(<?php echo womgo_h(json_encode(womgo_t('tripedit.confirm_delete', ['name' => $existing['name']]), JSON_UNESCAPED_UNICODE)); ?>);">
        <input type="hidden" name="trip_action" value="delete">
        <button class="btn danger" type="submit"><?php echo womgo_te('tripedit.delete_trip'); ?></button>
    </form>
</div>
<?php }

?>
<script>
(function () {
    var form = document.getElementById('trip-edit-form');
    var saveBtn = document.getElementById('trip-edit-save-btn');
    if (!form) {
        return;
    }
    if (saveBtn) {
        var shortcutTpl = saveBtn.getAttribute('data-shortcut-title') || '';
        var modKey = /Mac|iPhone|iPad|iPod/.test(navigator.platform) ? '⌘' : 'Ctrl';
        saveBtn.title = shortcutTpl.replace('{key}', modKey);
    }
    document.addEventListener('keydown', function (ev) {
        if (!(ev.ctrlKey || ev.metaKey) || (ev.key !== 's' && ev.key !== 'S')) {
            return;
        }
        var openDialog = document.querySelector('dialog[open]');
        if (openDialog && openDialog.contains(document.activeElement)) {
            return;
        }
        ev.preventDefault();
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(saveBtn || undefined);
        } else {
            form.submit();
        }
    });
})();
</script>
<?php
womgo_layout_end(['scripts' => ['assets/attachment-view.js', 'assets/offline-edit-flag.js']]);
