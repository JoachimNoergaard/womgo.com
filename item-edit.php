<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';
require_once __DIR__ . '/includes/uploads.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);
if ($user === null) {
    header('Location: login.php', true, 303);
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
        echo 'Itinerary item not found.';
        exit;
    }
    $trip = womgo_require_trip_edit($pdo, $existing['trip_id'], $user['id']);
} elseif ($tripIdParam !== null) {
    $trip = womgo_require_trip_edit($pdo, $tripIdParam, $user['id']);
} else {
    http_response_code(400);
    echo 'Missing trip or item id.';
    exit;
}

$prefillDate = null;
if ($existing === null) {
    $rawPrefill = (string) ($_GET['date'] ?? '');
    if ($rawPrefill !== '') {
        $prefillDate = womgo_parse_date_input($rawPrefill);
    }
}

$formDate = $existing['item_date'] ?? ($prefillDate ?? ($trip['start_date'] ?? ''));
$formEndDate = $existing['item_end_date'] ?? '';
$formTime = $existing['item_time'] !== null ? substr((string) $existing['item_time'], 0, 5) : '';
$formType = $existing['item_type'] ?? 'activity';
if ($existing === null && $formDate !== '' && $formEndDate === '' && womgo_normalize_item_type((string) $formType) === 'accommodation') {
    $autoEnd = womgo_date_add_days($formDate, 1);
    if ($autoEnd !== null) {
        $formEndDate = $autoEnd;
    }
}
$formTransportMode = $existing['transport_mode'] ?? '';
$formFlightNumber = $existing['flight_number'] ?? '';
$formTitle = $existing['title'] ?? '';
$formLocation = $existing['location'] ?? '';
$formWebsite = $existing['website'] ?? '';
$formRating = $existing['rating'] ?? null;
$formNotes = $existing['notes'] ?? '';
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
        header('Location: trip.php?id=' . rawurlencode($trip['id']), true, 303);
        exit;
    }

    if ($action === 'rename_attachment' && $existing !== null) {
        $attId = (int) ($_POST['attachment_id'] ?? 0);
        if ($attId > 0) {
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
            ? (int) $_POST['remove_attachment']
            : (int) ($_POST['attachment_id'] ?? 0);
        if ($attId > 0) {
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
    $formRating = $existing['rating'] ?? null;
    $formNotes = trim((string) ($_POST['notes'] ?? ''));
    if (womgo_is_ios_client()) {
        $formInGoogleWallet = $existing !== null && !empty($existing['in_google_wallet']);
    } else {
        $formInGoogleWallet = isset($_POST['in_google_wallet']) && (string) $_POST['in_google_wallet'] === '1';
    }
    $formDurationHours = trim((string) ($_POST['duration_hours'] ?? ''));
    $formDurationMinutes = trim((string) ($_POST['duration_minutes'] ?? ''));

    if ($formTitle === '') {
        $error = 'Please give the itinerary item a title.';
    } else {
        $typeNorm = womgo_normalize_item_type($formType);
        if ($typeNorm === null) {
            $error = 'Please choose a valid type.';
        }
        $dateNorm = $formDate === '' ? null : womgo_parse_date_input($formDate);
        if ($error === '' && $formDate !== '' && $dateNorm === null) {
            $error = 'That date is not valid.';
        }
        $timeNorm = null;
        if ($error === '' && $formTime !== '') {
            $timeNorm = womgo_parse_time_input($formTime);
            if ($timeNorm === null) {
                $error = 'That time is not valid.';
            }
        }
        $transportModeNorm = null;
        if ($error === '' && $typeNorm === 'transport') {
            $transportModeNorm = womgo_normalize_transport_mode($formTransportMode);
            if ($transportModeNorm === null) {
                $error = 'Please choose a transport mode.';
            }
        }
        $flightNumberNorm = null;
        if ($error === '' && $typeNorm === 'transport' && $transportModeNorm === 'flight' && $formFlightNumber !== '') {
            $flightNumberNorm = womgo_normalize_flight_number($formFlightNumber);
            if ($flightNumberNorm === null) {
                $error = 'Flight number is not valid (e.g. DE6632).';
            }
        }
        $websiteNorm = null;
        if ($error === '' && $formWebsite !== '') {
            $websiteNorm = womgo_normalize_external_url($formWebsite);
            if ($websiteNorm === null) {
                $error = 'Website link is not valid (e.g. https://example.com).';
            }
        }
        $endDateNorm = null;
        if ($error === '' && $typeNorm === 'accommodation') {
            $endDateNorm = $formEndDate === '' ? null : womgo_parse_date_input($formEndDate);
            if ($existing === null && $dateNorm !== null && $endDateNorm === null) {
                $endDateNorm = womgo_date_add_days($dateNorm, 1);
            }
            if ($formEndDate !== '' && $endDateNorm === null) {
                $error = 'End date is not valid.';
            }
            if ($error === '' && $dateNorm !== null && $endDateNorm !== null && $endDateNorm < $dateNorm) {
                $error = 'End date can\'t be before the check-in date.';
            }
        }
        $durationNorm = null;
        if ($error === '' && $typeNorm !== 'accommodation') {
            try {
                $durationNorm = womgo_parse_duration_minutes($formDurationHours, $formDurationMinutes);
            } catch (InvalidArgumentException $e) {
                $error = 'Duration is not valid (use hours 0–999 and minutes 0–59).';
            }
        }

        if ($error === '') {
            $itemIdToAttach = $existing['id'] ?? null;
            $justAddedType = null;
            if ($existing === null) {
                $newId = womgo_uuid_v4();
                $justAddedType = $typeNorm;
                $maxSt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 AS next_sort FROM trip_items WHERE trip_id = ?');
                $maxSt->execute([$trip['id']]);
                $nextSort = (int) ($maxSt->fetchColumn() ?: 0);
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
                $itemIdToAttach = $newId;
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

            if ($itemIdToAttach !== null) {
                womgo_set_trip_item_website($pdo, $itemIdToAttach, $trip['id'], $websiteNorm);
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
                                'INSERT INTO item_attachments (item_id, file_path, original_name, mime_type, file_size)
                                 VALUES (?, ?, ?, ?, ?)'
                            )->execute([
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

            $redirect = 'trip.php?id=' . rawurlencode($trip['id']);
            if ($justAddedType !== null) {
                $redirect .= '&added_type=' . rawurlencode($justAddedType);
            }
            header('Location: ' . $redirect, true, 303);
            exit;
        }
    }
}

$isEditing = $existing !== null;
$isNewItem = !$isEditing;

womgo_layout_start([
    'title' => ($isEditing ? 'Edit itinerary item' : 'Add to itinerary') . ' — ' . $trip['name'] . ' — womgo',
    'brandWordmark' => true,
    'brandWatermark' => true,
]);
?>
<div class="page-header-row page-header-row--back-first">
    <a class="page-header-back" href="trip.php?id=<?php echo womgo_h(rawurlencode($trip['id'])); ?>" aria-label="Back">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m15 18-6-6 6-6"/>
        </svg>
    </a>
    <div>
        <h1 class="page-title"><?php echo $isEditing ? 'Edit itinerary item' : 'Add to itinerary'; ?></h1>
        <p class="page-subtitle">For <a href="trip.php?id=<?php echo womgo_h(rawurlencode($trip['id'])); ?>"><?php echo womgo_h($trip['name']); ?></a></p>
    </div>
</div>

<?php if ($error !== '') {
    womgo_flash('err', $error);
} ?>

<div class="card card-lg">
    <form id="item-edit-form" method="post" action="item-edit.php<?php echo $isEditing ? '?id=' . womgo_h(rawurlencode($existing['id'])) : '?trip=' . womgo_h(rawurlencode($trip['id'])); ?>" novalidate enctype="multipart/form-data">
        <div class="field">
            <label for="title">Title</label>
            <input type="text" id="title" name="title" required maxlength="200"
                value="<?php echo womgo_h($formTitle); ?>"
                placeholder="e.g. Flight to Lisbon, Dinner at Belcanto" autofocus>
        </div>
        <?php
        $selType = womgo_normalize_item_type((string) $formType) ?? 'activity';
        ?>
        <div class="field">
            <label for="item_type">Type</label>
            <select id="item_type" name="item_type" required>
                <?php
                $typeOptions = [
                    'transport' => 'Transport',
                    'accommodation' => 'Accommodation',
                    'restaurant' => 'Eat and drink',
                    'activity' => 'Activity',
                    'other' => 'Other',
                ];
                foreach ($typeOptions as $k => $label) {
                    $sel = $selType === $k ? ' selected' : '';
                    echo '<option value="' . womgo_h($k) . '"' . $sel . '>' . womgo_h($label) . '</option>';
                }
                ?>
            </select>
        </div>
        <div class="field" id="transportModeField" style="<?php echo ($selType === 'transport') ? '' : 'display:none'; ?>">
            <label for="transport_mode">Transport mode</label>
            <select id="transport_mode" name="transport_mode">
                <?php
                $modeLabels = [
                    'own_car' => 'Own car',
                    'flight' => 'Flight',
                    'ferry' => 'Ferry',
                    'train' => 'Train',
                    'bicycle' => 'Bicycle',
                    'rented_car' => 'Rented car',
                    'taxi' => 'Taxi',
                    'other' => 'Other',
                ];
                $selMode = womgo_normalize_transport_mode((string) $formTransportMode) ?? '';
                echo '<option value="">Choose…</option>';
                foreach ($modeLabels as $k => $label) {
                    $sel = $selMode === $k ? ' selected' : '';
                    echo '<option value="' . womgo_h($k) . '"' . $sel . '>' . womgo_h($label) . '</option>';
                }
                ?>
            </select>
            <p class="hint" style="margin:0.4rem 0 0">Only required for transport items.</p>
        </div>
        <div class="field" id="flightNumberField" style="<?php echo ($selType === 'transport' && $selMode === 'flight') ? '' : 'display:none'; ?>">
            <label for="flight_number">Flight number</label>
            <input type="text" id="flight_number" name="flight_number" maxlength="16"
                value="<?php echo womgo_h((string) $formFlightNumber); ?>"
                placeholder="e.g. DE6632" autocapitalize="characters" spellcheck="false">
            <p class="hint" style="margin:0.4rem 0 0">Optional. Shown as a link to flight status on the trip page.</p>
        </div>
        <div class="field-grid">
            <div class="field">
                <label for="item_date" id="itemDateLabel">Date</label>
                <input type="date" id="item_date" name="item_date"
                    value="<?php echo womgo_h((string) $formDate); ?>">
            </div>
            <div class="field">
                <label for="item_time">Time</label>
                <input type="time" id="item_time" name="item_time"
                    value="<?php echo womgo_h($formTime); ?>">
            </div>
        </div>
        <div class="field" id="accommodationEndField" style="<?php echo ($selType === 'accommodation') ? '' : 'display:none'; ?>">
            <label for="item_end_date">End date</label>
            <input type="date" id="item_end_date" name="item_end_date"
                value="<?php echo womgo_h((string) $formEndDate); ?>">            
        </div>
        <div class="field item-edit-duration" id="durationField" style="<?php echo ($selType === 'accommodation') ? 'display:none' : ''; ?>">
            <label>Duration <span class="muted" style="font-weight:400">(optional)</span></label>
            <div class="field-grid field-grid--duration">
                <div class="field">
                    <label for="duration_hours" class="label-like">Hours</label>
                    <input type="number" id="duration_hours" name="duration_hours" min="0" max="999" step="1"
                        inputmode="numeric" placeholder="0"
                        value="<?php echo womgo_h($formDurationHours); ?>">
                </div>
                <div class="field">
                    <label for="duration_minutes" class="label-like">Minutes</label>
                    <input type="number" id="duration_minutes" name="duration_minutes" min="0" max="59" step="1"
                        inputmode="numeric" placeholder="0"
                        value="<?php echo womgo_h($formDurationMinutes); ?>">
                </div>
            </div>
            <p class="hint" style="margin:0.4rem 0 0">How long this takes — leave blank if not relevant.</p>
        </div>
        <div class="field">
            <label for="location">Location</label>
            <input type="text" id="location" name="location" maxlength="200"
                value="<?php echo womgo_h($formLocation); ?>"
                placeholder="Address, neighborhood, or simply a name">
        </div>
        <div class="field">
            <label for="website">Website</label>
            <input type="url" id="website" name="website" maxlength="500" inputmode="url"
                value="<?php echo womgo_h($formWebsite); ?>"
                placeholder="https://example.com">
            <p class="hint" style="margin:0.4rem 0 0">Optional — link to the place, booking page, or menu.</p>
        </div>
        <div class="field">
            <label for="notes">Your notes</label>
            <textarea id="notes" name="notes" rows="4"
                placeholder="Booking reference, links, reminders..."><?php echo womgo_h($formNotes); ?></textarea>
        </div>
        <div class="item-attachments-section">
            <h2 class="section-title">Attachments</h2>
            <?php if (!womgo_is_ios_client()) { ?>
            <div class="field" style="margin-bottom:0.75rem">
                <label class="check-row">
                    <input type="checkbox" name="in_google_wallet" value="1"<?php echo $formInGoogleWallet ? ' checked' : ''; ?>>
                    <span>Ticket or voucher is in Google Wallet</span>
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
                        data-rename-form="item-edit-rename-attachment-<?php echo (int) $a['id']; ?>"
                        data-current-name="<?php echo womgo_h((string) $a['original_name']); ?>">Rename</button>
                    <button type="submit" class="btn ghost attachment-remove"
                        form="item-edit-remove-attachment-<?php echo (int) $a['id']; ?>" formnovalidate
                        onclick="return confirm('Remove this attachment?');">Remove</button>
                </li>
                <?php } ?>
            </ul>
            <?php } ?>
            <div class="field" style="margin-bottom:0">
                <label for="attachments"><?php echo $isEditing ? 'Add attachments' : 'Upload files'; ?></label>
                <input type="file" id="attachments" name="attachments[]" multiple>
                <p class="hint" style="margin:0.4rem 0 0">You can attach any file type (PDFs, tickets, images, etc.).</p>
            </div>
        </div>
        <div class="btn-row item-edit-submit">
            <button class="btn" type="submit"><?php echo $isEditing ? 'Save changes' : 'Add to itinerary'; ?></button>
            <a class="btn secondary" href="trip.php?id=<?php echo womgo_h(rawurlencode($trip['id'])); ?>">Cancel</a>
        </div>
    </form>
    <?php if ($isEditing && $existingAttachments !== []) {
        foreach ($existingAttachments as $a) { ?>
    <form id="item-edit-remove-attachment-<?php echo (int) $a['id']; ?>" method="post"
        action="item-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>" hidden>
        <input type="hidden" name="remove_attachment" value="<?php echo (int) $a['id']; ?>">
    </form>
    <form id="item-edit-rename-attachment-<?php echo (int) $a['id']; ?>" method="post"
        action="item-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>" hidden>
        <input type="hidden" name="item_action" value="rename_attachment">
        <input type="hidden" name="attachment_id" value="<?php echo (int) $a['id']; ?>">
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
                dateLabel.textContent = isAccommodation ? 'Check-in' : 'Date';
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

    document.querySelectorAll('.attachment-rename').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var form = document.getElementById(btn.getAttribute('data-rename-form'));
            var current = btn.getAttribute('data-current-name') || '';
            if (!form) {
                return;
            }
            var next = window.prompt('Rename file', current);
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
    <h2 style="font-size:1rem;margin:0 0 0.5rem;color:#991b1b">Remove from itinerary</h2>
    <p class="hint" style="margin:0 0 0.75rem">Delete it from the trip's itinerary. This can't be undone.</p>
    <form method="post" action="item-edit.php?id=<?php echo womgo_h(rawurlencode($existing['id'])); ?>"
        onsubmit="return confirm('Remove this item from the itinerary?');">
        <input type="hidden" name="item_action" value="delete">
        <button class="btn danger" type="submit">Delete from itinerary</button>
    </form>
</div>
<?php } ?>
<?php
womgo_layout_end(['scripts' => ['assets/attachment-view.js']]);
