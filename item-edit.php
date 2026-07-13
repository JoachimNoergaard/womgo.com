<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';
require_once __DIR__ . '/includes/uploads.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: landing.php', true, 303);
    exit;
}

$itemId = womgo_parse_uuid_param($_GET['id'] ?? '');
$tripIdParam = womgo_parse_uuid_param($_GET['trip'] ?? '');

$existing = null;
$trip = null;

if ($itemId !== null) {
    $existing = womgo_get_trip_item($pdo, $itemId);
    if ($existing === null) {
        http_response_code(404);
        echo womgo_te('itemedit.not_found');
        exit;
    }
    $trip = womgo_require_trip_edit($pdo, $existing['trip_id'], $user['id']);
} elseif ($tripIdParam !== null) {
    $trip = womgo_require_trip_edit($pdo, $tripIdParam, $user['id']);
} else {
    http_response_code(400);
    echo womgo_te('itemedit.missing_id');
    exit;
}

$prefillDate = null;
$prefillSection = null;
if ($existing === null) {
    $rawPrefill = (string) ($_GET['date'] ?? '');
    if ($rawPrefill !== '') {
        $prefillDate = womgo_parse_date_input($rawPrefill);
    }
    $rawSection = womgo_parse_uuid_param($_GET['section'] ?? '');
    if ($rawSection !== null) {
        $sec = womgo_get_itinerary_section($pdo, $rawSection);
        if ($sec !== null && $sec['trip_id'] === $trip['id']) {
            $prefillSection = $rawSection;
        }
    }
}

$formDate = $existing !== null
    ? ($existing['item_date'] ?? '')
    : ($prefillDate ?? ($prefillSection === null ? ($trip['start_date'] ?? '') : ''));
$formEndDate = $existing !== null ? ($existing['item_end_date'] ?? '') : '';
$formTime = ($existing !== null && $existing['item_time'] !== null)
    ? substr((string) $existing['item_time'], 0, 5)
    : '';
$formType = $existing !== null ? ($existing['item_type'] ?? 'activity') : 'activity';
if ($existing === null && $formDate !== '' && $formEndDate === '' && womgo_normalize_item_type((string) $formType) === 'accommodation') {
    $autoEnd = womgo_date_add_days($formDate, 1);
    if ($autoEnd !== null) {
        $formEndDate = $autoEnd;
    }
}
$formTransportMode = $existing !== null ? ($existing['transport_mode'] ?? '') : '';
$formFlightNumber = $existing !== null ? ($existing['flight_number'] ?? '') : '';
$formTitle = $existing !== null ? ($existing['title'] ?? '') : '';
$formLocation = $existing !== null ? ($existing['location'] ?? '') : '';
$formWebsite = $existing !== null ? ($existing['website'] ?? '') : '';
$formRating = $existing !== null ? ($existing['rating'] ?? null) : null;
$formNotes = $existing !== null ? ($existing['notes'] ?? '') : '';
$formPriceAmount = $existing !== null ? womgo_format_price_amount_for_input($existing['price_amount'] ?? null) : '';
$formPriceCurrency = $existing !== null ? (string) ($existing['price_currency'] ?? '') : '';
if ($formPriceCurrency === '') {
    $formPriceCurrency = womgo_trip_last_price_currency(
        $pdo,
        $trip['id'],
        $existing !== null ? $existing['id'] : null
    ) ?? '';
}
$formInGoogleWallet = $existing !== null && !empty($existing['in_google_wallet']);
$durationParts = womgo_duration_form_parts(
    $existing !== null ? ($existing['duration_minutes'] ?? null) : null
);
$formDurationHours = $durationParts['hours'];
$formDurationMinutes = $durationParts['minutes'];
$error = '';
$existingAttachments = $existing !== null ? womgo_list_item_attachments($pdo, $existing['id']) : [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['item_action'] ?? 'save');

    if ($action === 'delete' && $existing !== null) {
        foreach ($existingAttachments as $a) {
            womgo_unlink_upload_rel_path((string) $a['file_path']);
        }
        $pdo->prepare('DELETE FROM trip_items WHERE id = ? AND trip_id = ?')
            ->execute([$existing['id'], $trip['id']]);
        header('Location: ' . womgo_trip_page_href($trip['id'], ['offlineRefresh' => true]), true, 303);
        exit;
    }

    if ($action === 'rename_attachment' && $existing !== null) {
        $attId = womgo_parse_uuid_param($_POST['attachment_id'] ?? '');
        if ($attId !== null) {
            $att = womgo_get_attachment_with_owner($pdo, $attId);
            if ($att !== null
                && $att['item_id'] === $existing['id']
                && $att['trip_id'] === $trip['id']
                && womgo_user_can_edit_trip($pdo, $trip['id'], $user['id'])
            ) {
                $newName = womgo_attachment_renamed_display_name(
                    (string) $att['original_name'],
                    (string) ($_POST['new_name'] ?? '')
                );
                if ($newName !== null) {
                    $pdo->prepare('UPDATE item_attachments SET original_name = ? WHERE id = ? AND item_id = ?')
                        ->execute([$newName, $attId, $existing['id']]);
                }
            }
        }
        header('Location: item-edit.php?id=' . rawurlencode($existing['id']), true, 303);
        exit;
    }

    if (($action === 'delete_attachment' || isset($_POST['remove_attachment'])) && $existing !== null) {
        $attId = isset($_POST['remove_attachment'])
            ? womgo_parse_uuid_param((string) $_POST['remove_attachment'])
            : womgo_parse_uuid_param($_POST['attachment_id'] ?? '');
        if ($attId !== null) {
            $att = womgo_get_attachment_with_owner($pdo, $attId);
            if ($att !== null
                && $att['item_id'] === $existing['id']
                && $att['trip_id'] === $trip['id']
                && womgo_user_can_edit_trip($pdo, $trip['id'], $user['id'])
            ) {
                womgo_unlink_upload_rel_path((string) $att['file_path']);
                $pdo->prepare('DELETE FROM item_attachments WHERE id = ? AND item_id = ?')
                    ->execute([$attId, $existing['id']]);
            }
        }
        header('Location: item-edit.php?id=' . rawurlencode($existing['id']), true, 303);
        exit;
    }

    $formDate = trim((string) ($_POST['item_date'] ?? ''));
    $formEndDate = trim((string) ($_POST['item_end_date'] ?? ''));
    $formTime = trim((string) ($_POST['item_time'] ?? ''));
    $formType = trim((string) ($_POST['item_type'] ?? ''));
    $formTransportMode = trim((string) ($_POST['transport_mode'] ?? ''));
    $formFlightNumber = trim((string) ($_POST['flight_number'] ?? ''));
    $formTitle = trim((string) ($_POST['title'] ?? ''));
    $formLocation = trim((string) ($_POST['location'] ?? ''));
    $formWebsite = trim((string) ($_POST['website'] ?? ''));
    // Ratings are managed from the trip page; preserve any existing rating here.
    $formRating = $existing !== null ? ($existing['rating'] ?? null) : null;
    $formNotes = trim((string) ($_POST['notes'] ?? ''));
    $formPriceAmount = trim((string) ($_POST['price_amount'] ?? ''));
    $formPriceCurrency = trim((string) ($_POST['price_currency'] ?? ''));
    if (womgo_is_ios_client()) {
        $formInGoogleWallet = $existing !== null && !empty($existing['in_google_wallet']);
    } else {
        $formInGoogleWallet = isset($_POST['in_google_wallet']) && (string) $_POST['in_google_wallet'] === '1';
    }
    $formDurationHours = trim((string) ($_POST['duration_hours'] ?? ''));
    $formDurationMinutes = trim((string) ($_POST['duration_minutes'] ?? ''));
    $formSectionId = trim((string) ($_POST['section_id'] ?? ''));

    if ($formTitle === '') {
        $error = womgo_t('itemedit.err_title');
    } else {
        $typeNorm = womgo_normalize_item_type($formType);
        if ($typeNorm === null) {
            $error = womgo_t('itemedit.err_type');
        }
        $dateNorm = $formDate === '' ? null : womgo_parse_date_input($formDate);
        if ($error === '' && $formDate !== '' && $dateNorm === null) {
            $error = womgo_t('itemedit.err_date');
        }
        $timeNorm = null;
        if ($error === '' && $formTime !== '') {
            $timeNorm = womgo_parse_time_input($formTime);
            if ($timeNorm === null) {
                $error = womgo_t('itemedit.err_time');
            }
        }
        $transportModeNorm = null;
        if ($error === '' && $typeNorm === 'transport') {
            $transportModeNorm = womgo_normalize_transport_mode($formTransportMode);
            if ($transportModeNorm === null) {
                $error = womgo_t('itemedit.err_mode');
            }
        }
        $flightNumberNorm = null;
        if ($error === '' && $typeNorm === 'transport' && $transportModeNorm === 'flight' && $formFlightNumber !== '') {
            $flightNumberNorm = womgo_normalize_flight_number($formFlightNumber);
            if ($flightNumberNorm === null) {
                $error = womgo_t('itemedit.err_flight');
            }
        }
        $websiteNorm = null;
        if ($error === '' && $formWebsite !== '') {
            $websiteNorm = womgo_normalize_external_url($formWebsite);
            if ($websiteNorm === null) {
                $error = womgo_t('itemedit.err_website');
            }
        }
        $priceNorm = ['amount' => null, 'currency' => null, 'error' => ''];
        if ($error === '') {
            $priceNorm = womgo_parse_item_price_input($formPriceAmount, $formPriceCurrency);
            if ($priceNorm['error'] !== '') {
                $error = $priceNorm['error'];
            }
        }
        $endDateNorm = null;
        if ($error === '' && $typeNorm === 'accommodation') {
            $endDateNorm = $formEndDate === '' ? null : womgo_parse_date_input($formEndDate);
            if ($existing === null && $dateNorm !== null && $endDateNorm === null) {
                $endDateNorm = womgo_date_add_days($dateNorm, 1);
            }
            if ($formEndDate !== '' && $endDateNorm === null) {
                $error = womgo_t('itemedit.err_end_date');
            }
            if ($error === '' && $dateNorm !== null && $endDateNorm !== null && $endDateNorm < $dateNorm) {
                $error = womgo_t('itemedit.err_end_before');
            }
        }
        $durationNorm = null;
        if ($error === '' && $typeNorm !== 'accommodation') {
            try {
                $durationNorm = womgo_parse_duration_minutes($formDurationHours, $formDurationMinutes);
            } catch (InvalidArgumentException $e) {
                $error = womgo_t('itemedit.err_duration');
            }
        }

        if ($error === '') {
            $itemIdToAttach = $existing['id'] ?? null;
            $justAddedType = null;
            $sectionNorm = null;
            if (womgo_itinerary_sections_ready($pdo)) {
                $parsedSection = womgo_parse_uuid_param($formSectionId);
                if ($parsedSection !== null) {
                    $sec = womgo_get_itinerary_section($pdo, $parsedSection);
                    if ($sec !== null && $sec['trip_id'] === $trip['id']) {
                        $sectionNorm = $parsedSection;
                    }
                } elseif ($existing !== null) {
                    $existingSection = $existing['section_id'] ?? null;
                    if (is_string($existingSection) && $existingSection !== '') {
                        $sectionNorm = $existingSection;
                    }
                }
            }
            if ($existing === null) {
                $newId = womgo_uuid_v4();
                $justAddedType = $typeNorm;
                womgo_bump_trip_item_sort_orders_for_top_insert($pdo, $trip['id'], $dateNorm, $sectionNorm);
                $nextSort = 0;
                if (womgo_itinerary_sections_ready($pdo)) {
                    $pdo->prepare(
                        'INSERT INTO trip_items (id, trip_id, section_id, item_date, item_end_date, item_time, duration_minutes, item_type, transport_mode, flight_number, title, location, rating, notes, in_google_wallet, sort_order)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $newId,
                        $trip['id'],
                        $sectionNorm,
                        $dateNorm,
                        $endDateNorm,
                        $timeNorm,
                        $durationNorm,
                        $typeNorm,
                        $typeNorm === 'transport' ? $transportModeNorm : null,
                        $typeNorm === 'transport' && $transportModeNorm === 'flight' ? $flightNumberNorm : null,
                        mb_substr($formTitle, 0, 200),
                        mb_substr($formLocation, 0, 200),
                        $formRating,
                        $formNotes === '' ? null : $formNotes,
                        $formInGoogleWallet ? 1 : 0,
                        $nextSort,
                    ]);
                } else {
                    $pdo->prepare(
                        'INSERT INTO trip_items (id, trip_id, item_date, item_end_date, item_time, duration_minutes, item_type, transport_mode, flight_number, title, location, rating, notes, in_google_wallet, sort_order)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $newId,
                        $trip['id'],
                        $dateNorm,
                        $endDateNorm,
                        $timeNorm,
                        $durationNorm,
                        $typeNorm,
                        $typeNorm === 'transport' ? $transportModeNorm : null,
                        $typeNorm === 'transport' && $transportModeNorm === 'flight' ? $flightNumberNorm : null,
                        mb_substr($formTitle, 0, 200),
                        mb_substr($formLocation, 0, 200),
                        $formRating,
                        $formNotes === '' ? null : $formNotes,
                        $formInGoogleWallet ? 1 : 0,
                        $nextSort,
                    ]);
                }
                $itemIdToAttach = $newId;
            } else {
                if (womgo_itinerary_sections_ready($pdo)) {
                    $pdo->prepare(
                        'UPDATE trip_items
                         SET section_id = ?, item_date = ?, item_end_date = ?, item_time = ?, duration_minutes = ?, item_type = ?, transport_mode = ?, flight_number = ?, title = ?, location = ?, rating = ?, notes = ?, in_google_wallet = ?
                         WHERE id = ? AND trip_id = ?'
                    )->execute([
                        $sectionNorm,
                        $dateNorm,
                        $endDateNorm,
                        $timeNorm,
                        $durationNorm,
                        $typeNorm,
                        $typeNorm === 'transport' ? $transportModeNorm : null,
                        $typeNorm === 'transport' && $transportModeNorm === 'flight' ? $flightNumberNorm : null,
                        mb_substr($formTitle, 0, 200),
                        mb_substr($formLocation, 0, 200),
                        $formRating,
                        $formNotes === '' ? null : $formNotes,
                        $formInGoogleWallet ? 1 : 0,
                        $existing['id'],
                        $trip['id'],
                    ]);
                } else {
                    $pdo->prepare(
                        'UPDATE trip_items
                         SET item_date = ?, item_end_date = ?, item_time = ?, duration_minutes = ?, item_type = ?, transport_mode = ?, flight_number = ?, title = ?, location = ?, rating = ?, notes = ?, in_google_wallet = ?
                         WHERE id = ? AND trip_id = ?'
                    )->execute([
                        $dateNorm,
                        $endDateNorm,
                        $timeNorm,
                        $durationNorm,
                        $typeNorm,
                        $typeNorm === 'transport' ? $transportModeNorm : null,
                        $typeNorm === 'transport' && $transportModeNorm === 'flight' ? $flightNumberNorm : null,
                        mb_substr($formTitle, 0, 200),
                        mb_substr($formLocation, 0, 200),
                        $formRating,
                        $formNotes === '' ? null : $formNotes,
                        $formInGoogleWallet ? 1 : 0,
                        $existing['id'],
                        $trip['id'],
                    ]);
                }
            }

            if ($itemIdToAttach !== null) {
                womgo_set_trip_item_website($pdo, $itemIdToAttach, $trip['id'], $websiteNorm);
                womgo_set_trip_item_price($pdo, $itemIdToAttach, $trip['id'], $priceNorm['amount'], $priceNorm['currency']);
            }

            // Handle attachments upload (any file type). Only store if upload succeeded.
            if (isset($_FILES['attachments']) && is_array($_FILES['attachments']) && $itemIdToAttach !== null) {
                $names = $_FILES['attachments']['name'] ?? null;
                $tmpNames = $_FILES['attachments']['tmp_name'] ?? null;
                $errors = $_FILES['attachments']['error'] ?? null;
                $sizes = $_FILES['attachments']['size'] ?? null;
                if (is_array($names) && is_array($tmpNames) && is_array($errors)) {
                    $n = count($names);
                    for ($i = 0; $i < $n; $i++) {
                        $err = (int) ($errors[$i] ?? UPLOAD_ERR_NO_FILE);
                        if ($err === UPLOAD_ERR_NO_FILE) {
                            continue;
                        }
                        $fileArr = [
                            'name' => (string) ($names[$i] ?? 'file'),
                            'tmp_name' => (string) ($tmpNames[$i] ?? ''),
                            'error' => $err,
                            'size' => is_array($sizes) ? ($sizes[$i] ?? null) : null,
                        ];
                        try {
                            $stored = womgo_store_uploaded_file($fileArr, 'item-attachments');
                            $pdo->prepare(
                                'INSERT INTO item_attachments (id, item_id, file_path, original_name, mime_type, file_size)
                                 VALUES (?, ?, ?, ?, ?, ?)'
                            )->execute([
                                womgo_uuid_v4(),
                                $itemIdToAttach,
                                $stored['rel_path'],
                                $stored['original_name'],
                                $stored['mime'],
                                $stored['size'],
                            ]);
                        } catch (Throwable $eUp) {
                            // Best-effort: ignore single-file failures.
                        }
                    }
                }
            }

            $redirect = womgo_trip_page_href($trip['id'], [
                'offlineRefresh' => true,
                'query' => $justAddedType !== null ? ['added_type' => $justAddedType] : [],
            ]);
            header('Location: ' . $redirect, true, 303);
            exit;
        }
    }
}

$isEditing = $existing !== null;
$isNewItem = !$isEditing;

womgo_layout_start([
    'title' => ($isEditing ? womgo_t('itemedit.title_edit') : womgo_t('itemedit.title_add')) . ' — ' . $trip['name'] . ' — womgo',
    'brandWordmark' => true,
    'brandWatermark' => true,
    'dataTripId' => $trip['id'],
]);
?>
<div class="page-header-row page-header-row--back-first">
    <a class="page-header-back" href="trip.php?id=<?php echo womgo_h(rawurlencode($trip['id'])); ?>" aria-label="<?php echo womgo_h(womgo_t('common.back')); ?>">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m15 18-6-6 6-6"/>
        </svg>
    </a>
    <div>
        <h1 class="page-title"><?php echo womgo_te($isEditing ? 'itemedit.title_edit' : 'itemedit.title_add'); ?></h1>
        <p class="page-subtitle"><?php echo womgo_t('itemedit.for', ['link' => '<a href="trip.php?id=' . womgo_h(rawurlencode($trip['id'])) . '">' . womgo_h($trip['name']) . '</a>']); ?></p>
    </div>
</div>

<?php if ($error !== '') {
    womgo_flash('err', $error);
} ?>

<div class="card card-lg">
    <form id="item-edit-form" method="post" action="item-edit.php<?php echo $isEditing ? '?id=' . womgo_h(rawurlencode($existing['id'])) : '?trip=' . womgo_h(rawurlencode($trip['id'])); ?>" novalidate enctype="multipart/form-data">
        <?php if ($prefillSection !== null && $existing === null) { ?>
        <input type="hidden" name="section_id" value="<?php echo womgo_h($prefillSection); ?>">
        <?php } elseif ($isEditing && is_string($existing['section_id'] ?? null) && ($existing['section_id'] ?? '') !== '') { ?>
        <input type="hidden" name="section_id" value="<?php echo womgo_h((string) $existing['section_id']); ?>">
        <?php } ?>
        <div class="field">
            <label for="title"><?php echo womgo_te('itemedit.field_title'); ?></label>
            <input type="text" id="title" name="title" required maxlength="200"
                value="<?php echo womgo_h($formTitle); ?>"
                placeholder="<?php echo womgo_h(womgo_t('itemedit.title_ph')); ?>" autofocus>
        </div>
        <?php
        $selType = womgo_normalize_item_type((string) $formType) ?? 'activity';
        ?>
        <div class="field">
            <label for="item_type"><?php echo womgo_te('itemedit.type'); ?></label>
            <select id="item_type" name="item_type" required>
                <?php
                $typeOptions = [
                    'transport' => womgo_t('type.transport'),
                    'accommodation' => womgo_t('type.accommodation'),
                    'restaurant' => womgo_t('type.restaurant'),
                    'activity' => womgo_t('type.activity'),
                    'other' => womgo_t('type.other'),
                ];
                foreach ($typeOptions as $k => $label) {
                    $sel = $selType === $k ? ' selected' : '';
                    echo '<option value="' . womgo_h($k) . '"' . $sel . '>' . womgo_h($label) . '</option>';
                }
                ?>
            </select>
        </div>
        <div class="field" id="transportModeField" style="<?php echo ($selType === 'transport') ? '' : 'display:none'; ?>">
            <label for="transport_mode"><?php echo womgo_te('itemedit.transport_mode'); ?></label>
            <select id="transport_mode" name="transport_mode">
                <?php
                $modeLabels = [
                    'own_car' => womgo_t('itemedit.mode_own_car'),
                    'flight' => womgo_t('itemedit.mode_flight'),
                    'ferry' => womgo_t('itemedit.mode_ferry'),
                    'train' => womgo_t('itemedit.mode_train'),
                    'bus' => womgo_t('itemedit.mode_bus'),
                    'bicycle' => womgo_t('itemedit.mode_bicycle'),
                    'rented_car' => womgo_t('itemedit.mode_rented_car'),
                    'taxi' => womgo_t('itemedit.mode_taxi'),
                    'other' => womgo_t('itemedit.mode_other'),
                ];
                $selMode = womgo_normalize_transport_mode((string) $formTransportMode) ?? '';
                echo '<option value="">' . womgo_h(womgo_t('itemedit.choose')) . '</option>';
                foreach ($modeLabels as $k => $label) {
                    $sel = $selMode === $k ? ' selected' : '';
                    echo '<option value="' . womgo_h($k) . '"' . $sel . '>' . womgo_h($label) . '</option>';
                }
                ?>
            </select>
            <p class="hint" style="margin:0.4rem 0 0"><?php echo womgo_te('itemedit.mode_hint'); ?></p>
        </div>
        <div class="field" id="flightNumberField" style="<?php echo ($selType === 'transport' && $selMode === 'flight') ? '' : 'display:none'; ?>">
            <label for="flight_number"><?php echo womgo_te('itemedit.flight_number'); ?></label>
            <input type="text" id="flight_number" name="flight_number" maxlength="16"
                value="<?php echo womgo_h((string) $formFlightNumber); ?>"
                placeholder="<?php echo womgo_h(womgo_t('itemedit.flight_ph')); ?>" autocapitalize="characters" spellcheck="false">
            <p class="hint" style="margin:0.4rem 0 0"><?php echo womgo_te('itemedit.flight_hint'); ?></p>
        </div>
        <div class="field-grid">
            <div class="field">
                <label for="item_date" id="itemDateLabel"><?php echo womgo_te('itemedit.date'); ?></label>
                <input type="date" id="item_date" name="item_date" lang="<?php echo womgo_h(womgo_date_input_lang()); ?>"
                    value="<?php echo womgo_h((string) $formDate); ?>">
            </div>
            <div class="field">
                <label for="item_time"><?php echo womgo_te('itemedit.time'); ?></label>
                <input type="time" id="item_time" name="item_time"
                    value="<?php echo womgo_h($formTime); ?>">
            </div>
        </div>
        <div class="field" id="accommodationEndField" style="<?php echo ($selType === 'accommodation') ? '' : 'display:none'; ?>">
            <label for="item_end_date"><?php echo womgo_te('itemedit.end_date'); ?></label>
            <input type="date" id="item_end_date" name="item_end_date" lang="<?php echo womgo_h(womgo_date_input_lang()); ?>"
                value="<?php echo womgo_h((string) $formEndDate); ?>">            
        </div>
        <div class="field item-edit-duration" id="durationField" style="<?php echo ($selType === 'accommodation') ? 'display:none' : ''; ?>">
            <label><?php echo womgo_te('itemedit.duration'); ?> <span class="muted" style="font-weight:400"><?php echo womgo_te('itemedit.optional'); ?></span></label>
            <div class="field-grid field-grid--duration">
                <div class="field">
                    <label for="duration_hours" class="label-like"><?php echo womgo_te('itemedit.hours'); ?></label>
                    <input type="number" id="duration_hours" name="duration_hours" min="0" max="999" step="1"
                        inputmode="numeric" placeholder="0"
                        value="<?php echo womgo_h($formDurationHours); ?>">
                </div>
                <div class="field">
                    <label for="duration_minutes" class="label-like"><?php echo womgo_te('itemedit.minutes'); ?></label>
                    <input type="number" id="duration_minutes" name="duration_minutes" min="0" max="59" step="1"
                        inputmode="numeric" placeholder="0"
                        value="<?php echo womgo_h($formDurationMinutes); ?>">
                </div>
            </div>
            <p class="hint" style="margin:0.4rem 0 0"><?php echo womgo_te('itemedit.duration_hint'); ?></p>
        </div>
        <div class="field">
            <label for="location"><?php echo womgo_te('itemedit.location'); ?></label>
            <input type="text" id="location" name="location" maxlength="200"
                value="<?php echo womgo_h($formLocation); ?>"
                placeholder="<?php echo womgo_h(womgo_t('itemedit.location_ph')); ?>">
        </div>
        <div class="field">
            <label for="website"><?php echo womgo_te('itemedit.website'); ?></label>
            <input type="url" id="website" name="website" maxlength="500" inputmode="url"
                value="<?php echo womgo_h($formWebsite); ?>"
                placeholder="https://example.com">
            <p class="hint" style="margin:0.4rem 0 0"><?php echo womgo_te('itemedit.website_hint'); ?></p>
        </div>
        <div class="field">
            <label for="notes"><?php echo womgo_te('itemedit.notes'); ?></label>
            <textarea id="notes" name="notes" rows="4"
                placeholder="<?php echo womgo_h(womgo_t('itemedit.notes_ph')); ?>"><?php echo womgo_h($formNotes); ?></textarea>
        </div>
        <div class="field">
            <label for="price_amount"><?php echo womgo_te('itemedit.price'); ?></label>
            <div class="price-field-row">
                <input type="text" id="price_amount" name="price_amount" class="price-field-row__amount"
                    inputmode="decimal" autocomplete="off"
                    value="<?php echo womgo_h($formPriceAmount); ?>"
                    placeholder="<?php echo womgo_h(in_array(womgo_locale(), ['da', 'fr'], true) ? '0,00' : '0.00'); ?>">
                <input type="text" id="price_currency" name="price_currency" class="price-field-row__currency"
                    maxlength="3" autocapitalize="characters" autocomplete="off" spellcheck="false"
                    aria-label="<?php echo womgo_te('itemedit.price_currency'); ?>"
                    value="<?php echo womgo_h(strtoupper($formPriceCurrency)); ?>"
                    placeholder="EUR">
            </div>
            <p class="hint" style="margin:0.4rem 0 0"><?php echo womgo_te('itemedit.price_hint'); ?></p>
        </div>
        <div class="item-attachments-section" id="itemAttachmentsSection"
             data-label-drop="<?php echo womgo_h(womgo_t('trip.drop_attachments')); ?>">
            <h2 class="section-title"><?php echo womgo_te('itemedit.attachments'); ?></h2>
            <?php if (!womgo_is_ios_client()) { ?>
            <div class="field" style="margin-bottom:0.75rem">
                <label class="check-row">
                    <input type="checkbox" name="in_google_wallet" value="1"<?php echo $formInGoogleWallet ? ' checked' : ''; ?>>
                    <span><?php echo womgo_te('itemedit.in_wallet'); ?></span>
                </label>
            </div>
            <?php } ?>
            <?php if ($isEditing && $existingAttachments !== []) { ?>
            <ul class="attachment-existing-list">
                <?php foreach ($existingAttachments as $a) {
                    $href = 'file.php?kind=item_attachment&id=' . rawurlencode((string) $a['id']);
                    $label = (string) $a['original_name'];
                    $attMime = $a['mime_type'] ?? null;
                    $viewMeta = womgo_attachment_view_meta(is_string($attMime) ? $attMime : null, $label);
                    ?>
                <li class="attachment-existing-row">
                    <a href="<?php echo womgo_h($href); ?>"
                        data-attachment-view="<?php echo womgo_h($viewMeta['kind']); ?>"
                        <?php if ($viewMeta['target_blank']) { ?>target="_blank" rel="noopener noreferrer" <?php } ?>><?php echo womgo_h($label); ?></a>
                    <button type="button" class="btn ghost attachment-rename"
                        data-rename-form="item-edit-rename-attachment-<?php echo womgo_h($a['id']); ?>"
                        data-current-name="<?php echo womgo_h((string) $a['original_name']); ?>"><?php echo womgo_te('common.rename'); ?></button>
                    <button type="submit" class="btn ghost attachment-remove"
                        form="item-edit-remove-attachment-<?php echo womgo_h($a['id']); ?>" formnovalidate
                        onclick="return confirm('<?php echo womgo_h(womgo_t('itemedit.confirm_remove_attachment')); ?>');"><?php echo womgo_te('common.remove'); ?></button>
                </li>
                <?php } ?>
            </ul>
            <?php } ?>
            <div class="field" style="margin-bottom:0">
                <label for="attachments">
                    <span class="item-attach-label item-attach-label--default"><?php echo womgo_te($isEditing ? 'itemedit.add_attachments' : 'itemedit.upload_files'); ?></span>
                    <span class="item-attach-label item-attach-label--desktop"><?php echo womgo_te($isEditing ? 'itemedit.add_attachments_desktop' : 'itemedit.upload_files_desktop'); ?></span>
                </label>
                <input type="file" id="attachments" name="attachments[]" multiple class="trip-edit-file-input">
                <div class="trip-edit-file-control">
                    <label for="attachments" class="btn secondary trip-edit-file-btn">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                            <polyline points="17 8 12 3 7 8"/>
                            <line x1="12" x2="12" y1="3" y2="15"/>
                        </svg>
                        <?php echo womgo_te('itemedit.choose_files'); ?>
                    </label>
                    <span class="trip-edit-file-name" id="itemEditFileName"><?php echo womgo_te('itemedit.no_files'); ?></span>
                </div>
                <p class="hint" style="margin:0.4rem 0 0"><?php echo womgo_te('itemedit.attach_hint'); ?></p>
            </div>
        </div>
        <div class="btn-row item-edit-submit">
            <button class="btn" type="submit" id="item-edit-save-btn"
                data-shortcut-title="<?php echo womgo_h(womgo_t('itemedit.save_shortcut')); ?>"><?php echo womgo_te($isEditing ? 'tripedit.save_changes' : 'itemedit.add_to_itinerary'); ?></button>
            <a class="btn secondary" href="trip.php?id=<?php echo womgo_h(rawurlencode($trip['id'])); ?>"><?php echo womgo_te('common.cancel'); ?></a>
        </div>
    </form>
    <?php if ($isEditing && $existingAttachments !== []) {
        foreach ($existingAttachments as $a) { ?>
    <form id="item-edit-remove-attachment-<?php echo womgo_h($a['id']); ?>" method="post"
        action="item-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>" hidden>
        <input type="hidden" name="remove_attachment" value="<?php echo womgo_h($a['id']); ?>">
    </form>
    <form id="item-edit-rename-attachment-<?php echo womgo_h($a['id']); ?>" method="post"
        action="item-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>" hidden>
        <input type="hidden" name="item_action" value="rename_attachment">
        <input type="hidden" name="attachment_id" value="<?php echo womgo_h($a['id']); ?>">
        <input type="hidden" name="new_name" value="">
    </form>
    <?php }
    } ?>
</div>
<script>
(function () {
    var typeSel = document.getElementById('item_type');
    var transportWrap = document.getElementById('transportModeField');
    var modeSel = document.getElementById('transport_mode');
    var flightNumberWrap = document.getElementById('flightNumberField');
    var flightNumberInput = document.getElementById('flight_number');
    var accommodationWrap = document.getElementById('accommodationEndField');
    var durationWrap = document.getElementById('durationField');
    var endDateInput = document.getElementById('item_end_date');
    var startDateInput = document.getElementById('item_date');
    var durationHoursInput = document.getElementById('duration_hours');
    var durationMinutesInput = document.getElementById('duration_minutes');
    var dateLabel = document.getElementById('itemDateLabel');
    var isNewItem = <?php echo $isNewItem ? 'true' : 'false'; ?>;
    var labelCheckin = <?php echo json_encode(womgo_t('itemedit.checkin')); ?>;
    var labelDate = <?php echo json_encode(womgo_t('itemedit.date')); ?>;
    var promptRenameFile = <?php echo json_encode(womgo_t('trip.rename_file')); ?>;

    function addDaysYmd(ymd, days) {
        var parts = String(ymd || '').split('-');
        if (parts.length !== 3) {
            return '';
        }
        var y = parseInt(parts[0], 10);
        var m = parseInt(parts[1], 10);
        var d = parseInt(parts[2], 10);
        if (isNaN(y) || isNaN(m) || isNaN(d)) {
            return '';
        }
        var dt = new Date(Date.UTC(y, m - 1, d));
        dt.setUTCDate(dt.getUTCDate() + days);
        return dt.toISOString().slice(0, 10);
    }

    function syncAccommodationEndFromStart() {
        if (!isNewItem || !endDateInput || !startDateInput || !typeSel) {
            return;
        }
        if (String(typeSel.value || '') !== 'accommodation') {
            return;
        }
        var start = String(startDateInput.value || '').trim();
        if (start === '') {
            return;
        }
        endDateInput.value = addDaysYmd(start, 1);
    }

    if (typeSel) {
        function syncItemTypeFields() {
            var type = String(typeSel.value || '');
            var isTransport = type === 'transport';
            var isAccommodation = type === 'accommodation';
            var isFlight = isTransport && modeSel && String(modeSel.value || '') === 'flight';
            if (transportWrap) {
                transportWrap.style.display = isTransport ? '' : 'none';
            }
            if (!isTransport && modeSel) {
                try { modeSel.value = ''; } catch (e) {}
            }
            if (flightNumberWrap) {
                flightNumberWrap.style.display = isFlight ? '' : 'none';
            }
            if (!isFlight && flightNumberInput) {
                try { flightNumberInput.value = ''; } catch (e) {}
            }
            if (accommodationWrap) {
                accommodationWrap.style.display = isAccommodation ? '' : 'none';
            }
            if (!isAccommodation && endDateInput) {
                try { endDateInput.value = ''; } catch (e) {}
            } else if (isAccommodation && isNewItem) {
                syncAccommodationEndFromStart();
            }
            if (durationWrap) {
                durationWrap.style.display = isAccommodation ? 'none' : '';
            }
            if (isAccommodation) {
                try {
                    if (durationHoursInput) { durationHoursInput.value = ''; }
                    if (durationMinutesInput) { durationMinutesInput.value = ''; }
                } catch (e) {}
            }
            if (dateLabel) {
                dateLabel.textContent = isAccommodation ? labelCheckin : labelDate;
            }
        }
        typeSel.addEventListener('change', syncItemTypeFields);
        if (modeSel) {
            modeSel.addEventListener('change', syncItemTypeFields);
        }
        syncItemTypeFields();
    }

    if (startDateInput) {
        startDateInput.addEventListener('change', syncAccommodationEndFromStart);
    }

    var attachInput = document.getElementById('attachments');
    var attachNameEl = document.getElementById('itemEditFileName');
    var attachSection = document.getElementById('itemAttachmentsSection');
    if (attachInput && attachNameEl) {
        var attachDefaultText = attachNameEl.textContent;
        var attachManyTpl = <?php echo json_encode(womgo_t('itemedit.files_count'), JSON_UNESCAPED_UNICODE); ?>;

        function syncAttachFileName() {
            var n = attachInput.files ? attachInput.files.length : 0;
            if (n === 0) {
                attachNameEl.textContent = attachDefaultText;
            } else if (n === 1) {
                attachNameEl.textContent = attachInput.files[0].name;
            } else {
                attachNameEl.textContent = attachManyTpl.replace('{n}', String(n));
            }
        }

        function addFilesToAttachInput(files) {
            if (!files || files.length === 0) {
                return;
            }
            var dt = new DataTransfer();
            if (attachInput.files) {
                Array.prototype.forEach.call(attachInput.files, function (file) {
                    dt.items.add(file);
                });
            }
            Array.prototype.forEach.call(files, function (file) {
                dt.items.add(file);
            });
            attachInput.files = dt.files;
            syncAttachFileName();
        }

        attachInput.addEventListener('change', syncAttachFileName);

        if (attachSection) {
            var labelDrop = attachSection.getAttribute('data-label-drop') || 'Drop files to attach';

            function hasFiles(dataTransfer) {
                return dataTransfer && dataTransfer.types
                    && Array.prototype.indexOf.call(dataTransfer.types, 'Files') !== -1;
            }

            function clearDropTarget() {
                attachSection.classList.remove('is-attachment-drop-target');
                var hint = attachSection.querySelector('.item-attachment-drop-hint');
                if (hint) {
                    hint.remove();
                }
            }

            function setDropTarget() {
                attachSection.classList.add('is-attachment-drop-target');
                if (!attachSection.querySelector('.item-attachment-drop-hint')) {
                    var hint = document.createElement('div');
                    hint.className = 'item-attachment-drop-hint';
                    hint.setAttribute('aria-hidden', 'true');
                    hint.textContent = labelDrop;
                    attachSection.appendChild(hint);
                }
            }

            attachSection.addEventListener('dragenter', function (e) {
                if (!hasFiles(e.dataTransfer)) {
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                setDropTarget();
            });
            attachSection.addEventListener('dragover', function (e) {
                if (!hasFiles(e.dataTransfer)) {
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                e.dataTransfer.dropEffect = 'copy';
                setDropTarget();
            });
            attachSection.addEventListener('dragleave', function (e) {
                if (!attachSection.contains(e.relatedTarget)) {
                    clearDropTarget();
                }
            });
            attachSection.addEventListener('drop', function (e) {
                if (!hasFiles(e.dataTransfer)) {
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                clearDropTarget();
                addFilesToAttachInput(e.dataTransfer.files);
            });
            document.addEventListener('dragend', clearDropTarget);
        }
    }

    var saveBtn = document.getElementById('item-edit-save-btn');
    var itemEditForm = document.getElementById('item-edit-form');
    if (saveBtn) {
        var shortcutTpl = saveBtn.getAttribute('data-shortcut-title') || '';
        var modKey = /Mac|iPhone|iPad|iPod/.test(navigator.platform) ? '⌘' : 'Ctrl';
        saveBtn.title = shortcutTpl.replace('{key}', modKey);
    }
    document.addEventListener('keydown', function (ev) {
        if (!(ev.ctrlKey || ev.metaKey) || (ev.key !== 's' && ev.key !== 'S')) {
            return;
        }
        if (!itemEditForm) {
            return;
        }
        ev.preventDefault();
        if (typeof itemEditForm.requestSubmit === 'function') {
            itemEditForm.requestSubmit();
        } else {
            itemEditForm.submit();
        }
    });

    document.querySelectorAll('.attachment-rename').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = document.getElementById(btn.getAttribute('data-rename-form'));
            var current = btn.getAttribute('data-current-name') || '';
            if (!form) {
                return;
            }
            var next = window.prompt(promptRenameFile, current);
            if (next === null) {
                return;
            }
            next = next.trim();
            if (next === '' || next === current) {
                return;
            }
            var input = form.querySelector('input[name="new_name"]');
            if (input) {
                input.value = next;
            }
            form.submit();
        });
    });
})();
</script>
<?php if ($isEditing) { ?>
<div class="card" style="margin-top:1.25rem;border-color:#fecaca;background:#fff7f7">
    <h2 style="font-size:1rem;margin:0 0 0.5rem;color:#991b1b"><?php echo womgo_te('itemedit.danger_title'); ?></h2>
    <p class="hint" style="margin:0 0 0.75rem"><?php echo womgo_te('itemedit.danger_hint'); ?></p>
    <form method="post" action="item-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>"
        onsubmit="return confirm('<?php echo womgo_h(womgo_t('itemedit.confirm_delete')); ?>');">
        <input type="hidden" name="item_action" value="delete">
        <button class="btn danger" type="submit"><?php echo womgo_te('itemedit.delete_btn'); ?></button>
    </form>
</div>
<?php } ?>
<?php
womgo_layout_end(['scripts' => ['assets/attachment-view.js', 'assets/offline-edit-flag.js']]);
