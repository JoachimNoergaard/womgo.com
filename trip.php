<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';
require_once __DIR__ . '/includes/uploads.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);

$tripId = womgo_parse_uuid_param($_GET['id'] ?? '');
if ($tripId === null) {
    http_response_code(404);
    echo womgo_te('trip.not_found');
    exit;
}
$trip = womgo_require_trip_view($pdo, $tripId);
$items = womgo_list_trip_items($pdo, $trip['id']);
$scheduledDates = womgo_itinerary_scheduled_dates($trip, $items);
$ignoredWarningKeys = womgo_list_trip_ignored_warning_keys($pdo, $trip['id']);
$missingAccommodationNights = womgo_trip_filter_ignored_missing_accommodation_nights(
    womgo_trip_nights_missing_accommodation($trip, $items, $scheduledDates),
    $ignoredWarningKeys,
);
$scheduleOverlaps = womgo_trip_filter_ignored_schedule_overlaps(
    womgo_trip_schedule_timed_overlaps($items),
    $ignoredWarningKeys,
);
$tripHasWarnings = $missingAccommodationNights !== [] || $scheduleOverlaps !== [];

$canEdit = $user !== null && womgo_user_can_edit_trip($pdo, $trip['id'], $user['id']);

$mapPoints = womgo_trip_map_points($trip);
$hasMapPoints = $mapPoints !== [];
$linkedMapItemIds = [];
foreach ($mapPoints as $mp) {
    if (($mp['item_id'] ?? '') !== '') {
        $linkedMapItemIds[(string) $mp['item_id']] = true;
    }
}
// Itinerary items (excluding transport) offered as labels when editing the map.
$mapItemChoices = [];
foreach ($items as $it) {
    if ((string) ($it['item_type'] ?? '') === 'transport') {
        continue;
    }
    $mapItemChoices[] = ['id' => (string) $it['id'], 'title' => (string) $it['title']];
}

$idQ = rawurlencode($trip['id']);
$tripReturn = 'trip.php?id=' . $idQ;

// Notes & tips (and their file attachments) are edited inline on this page.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $canEdit) {
    $notesAction = (string) ($_POST['notes_action'] ?? '');
    $notesReturn = $tripReturn . '#tripGeneralNotes';

    if ($notesAction === 'save_notes') {
        $newNotes = trim((string) ($_POST['general_notes'] ?? ''));
        $pdo->prepare('UPDATE trips SET general_notes = ? WHERE id = ?')
            ->execute([$newNotes === '' ? null : $newNotes, $trip['id']]);
        womgo_store_trip_note_attachments($pdo, $trip['id'], $_FILES['note_attachments'] ?? null);
        header('Location: ' . $notesReturn, true, 303);
        exit;
    }

    if ($notesAction === 'remove_attachment') {
        $attId = (int) ($_POST['attachment_id'] ?? 0);
        if ($attId > 0) {
            $att = womgo_get_trip_attachment_with_owner($pdo, $attId);
            if ($att !== null && $att['trip_id'] === $trip['id']) {
                womgo_unlink_upload_rel_path((string) $att['file_path']);
                $pdo->prepare('DELETE FROM trip_attachments WHERE id = ? AND trip_id = ?')
                    ->execute([$attId, $trip['id']]);
            }
        }
        header('Location: ' . $notesReturn, true, 303);
        exit;
    }

    if ($notesAction === 'rename_attachment') {
        $attId = (int) ($_POST['attachment_id'] ?? 0);
        if ($attId > 0) {
            $att = womgo_get_trip_attachment_with_owner($pdo, $attId);
            if ($att !== null && $att['trip_id'] === $trip['id']) {
                $newName = womgo_attachment_renamed_display_name(
                    (string) $att['original_name'],
                    (string) ($_POST['new_name'] ?? '')
                );
                if ($newName !== null) {
                    $pdo->prepare('UPDATE trip_attachments SET original_name = ? WHERE id = ? AND trip_id = ?')
                        ->execute([$newName, $attId, $trip['id']]);
                }
            }
        }
        header('Location: ' . $notesReturn, true, 303);
        exit;
    }
}

womgo_layout_start([
    'title' => $trip['name'] . ' — womgo',
    'og' => womgo_trip_open_graph_meta($trip),
    'brandWordmark' => true,
    'brandWatermark' => true,
]);
?>
<div class="trip-hero">
    <?php if (is_string($trip['image_path'] ?? null) && (string) $trip['image_path'] !== '') { ?>
        <div style="margin:-0.3rem 0 1rem">
            <img src="<?php echo womgo_h('file.php?kind=trip_image&trip=' . rawurlencode($trip['id'])); ?>"
                 alt="<?php echo womgo_te('trip.image_alt'); ?>"
                 style="width:100%;max-height:320px;object-fit:cover;border-radius:0.85rem;border:1px solid rgba(255,255,255,0.25);box-shadow:var(--shadow-md)">
        </div>
    <?php } ?>
    <div class="trip-hero-head">
        <h1><?php echo womgo_h($trip['name']); ?></h1>
        <div class="trip-hero-head-actions">
            <?php if ($tripHasWarnings) { ?>
            <button type="button" class="trip-accommodation-warn-btn" id="tripWarningsBtn"
                aria-label="<?php echo womgo_te('trip.issues_show'); ?>"
                aria-haspopup="dialog" aria-controls="tripWarningsDialog">
                <span aria-hidden="true">⚠</span>
            </button>
            <?php } ?>
            <?php if ($hasMapPoints || $canEdit) { ?>
            <button type="button" class="trip-hero-edit-btn trip-hero-map-btn" id="tripMapBtn"
                aria-label="<?php echo $canEdit ? womgo_te('trip.map_show_edit') : womgo_te('trip.map_show'); ?>" aria-haspopup="dialog" aria-controls="tripMapDialog">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M9 18l-6 3V6l6-3 6 3 6-3v15l-6 3-6-3z"/>
                    <path d="M9 3v15"/>
                    <path d="M15 6v15"/>
                </svg>
            </button>
            <?php } ?>
            <?php if ($canEdit) { ?>
            <a class="trip-hero-edit-btn" href="trip-edit.php?id=<?php echo $idQ; ?>" aria-label="<?php echo womgo_te('trip.edit_trip'); ?>">
                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 20h9"/>
                    <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                </svg>
            </a>
            <?php } ?>
        </div>
    </div>
    <div class="trip-hero-meta">
        <?php if ($trip['destination'] !== '') { ?>
            <p class="trip-hero-destination"><?php echo womgo_h($trip['destination']); ?></p>
        <?php } ?>
        <p class="trip-hero-dates"><?php echo womgo_h(womgo_trip_date_range_label($trip['start_date'], $trip['end_date'])); ?></p>
    </div>
    <?php if ($trip['description'] !== null && $trip['description'] !== '') { ?>
    <p class="trip-description"><?php echo nl2br(womgo_h($trip['description'])); ?></p>
    <?php } ?>
    <?php
    $customLinks = womgo_trip_custom_links_list($trip);
    if ($customLinks !== [] || $canEdit) { ?>
    <div class="trip-hero-footer">
        <?php if ($customLinks !== []) { ?>
        <div class="trip-hero-footer-start">
            <?php foreach ($customLinks as $customLink) { ?>
            <a class="btn ghost trip-hero-custom" href="<?php echo womgo_h($customLink['url']); ?>"
               target="_blank" rel="noopener noreferrer"><?php echo womgo_h($customLink['label']); ?></a>
            <?php } ?>
        </div>
        <?php } ?>
        <?php if ($canEdit) { ?>
        <a class="btn trip-hero-add" href="item-edit.php?trip=<?php echo $idQ; ?>"><?php echo womgo_te('common.add'); ?></a>
        <?php } ?>
    </div>
    <?php } ?>
</div>

<?php if ($tripHasWarnings) { ?>
<dialog class="trip-accommodation-dialog" id="tripWarningsDialog" aria-labelledby="tripWarningsDialogTitle"
        data-trip-id="<?php echo womgo_h($trip['id']); ?>"
        data-ignore-url="trip-warning-ignore.php">
    <div class="trip-accommodation-dialog__inner">
        <h2 id="tripWarningsDialogTitle" class="trip-accommodation-dialog__title"><?php echo womgo_te('trip.issues_title'); ?></h2>
        <?php if ($missingAccommodationNights !== []) { ?>
        <div class="trip-warnings-section" id="tripWarningsMissingAccommodation" data-warning-section="missing_accommodation">
            <h3 class="trip-warnings-section-title"><?php echo womgo_te('trip.missing_accommodation'); ?></h3>
            <ul class="trip-accommodation-dialog__dates">
                <?php foreach ($missingAccommodationNights as $nightYmd) {
                    $warningKey = womgo_trip_warning_key_missing_accommodation($nightYmd);
                    ?>
                <li class="trip-warning-item" data-warning-key="<?php echo womgo_h($warningKey); ?>">
                    <span class="trip-warning-item__main">
                        <?php if ($canEdit) { ?>
                        <a href="item-edit.php?trip=<?php echo $idQ; ?>&amp;date=<?php echo rawurlencode($nightYmd); ?>"><?php echo womgo_h(womgo_fmt_date($nightYmd)); ?></a>
                        · <a href="#" class="trip-warning-ignore-link" data-warning-key="<?php echo womgo_h($warningKey); ?>"><?php echo womgo_te('trip.ignore'); ?></a>
                        <?php } else { ?>
                        <?php echo womgo_h(womgo_fmt_date($nightYmd)); ?>
                        <?php } ?>
                    </span>
                </li>
                <?php } ?>
            </ul>
        </div>
        <?php } ?>
        <?php if ($scheduleOverlaps !== []) { ?>
        <div class="trip-warnings-section" id="tripWarningsScheduleOverlaps" data-warning-section="schedule_overlaps">
            <h3 class="trip-warnings-section-title<?php echo $missingAccommodationNights !== [] ? ' trip-warnings-section-title--spaced' : ''; ?>"><?php echo womgo_te('trip.schedule_overlaps'); ?></h3>
            <ul class="trip-accommodation-dialog__dates trip-warnings-overlaps">
                <?php foreach ($scheduleOverlaps as $overlap) {
                    $warningKey = womgo_trip_warning_key_schedule_overlap($overlap['first_id'], $overlap['second_id']);
                    ?>
                <li class="trip-warning-item" data-warning-key="<?php echo womgo_h($warningKey); ?>">
                    <span class="trip-warning-item__main">
                        <?php echo womgo_trip_schedule_overlap_description_html($overlap, $canEdit); ?>
                        <?php if ($canEdit) { ?>
                        · <a href="#" class="trip-warning-ignore-link" data-warning-key="<?php echo womgo_h($warningKey); ?>"><?php echo womgo_te('trip.ignore'); ?></a>
                        <?php } ?>
                    </span>
                </li>
                <?php } ?>
            </ul>
        </div>
        <?php } ?>
        <div class="trip-accommodation-dialog__actions">
            <button type="button" class="btn secondary" id="tripWarningsDialogClose"><?php echo womgo_te('common.close'); ?></button>
        </div>
    </div>
</dialog>
<?php } ?>

<?php if ($items === []) { ?>
<div class="trips-empty">
    <h2><?php echo womgo_te('trip.empty_title'); ?></h2>
    <p><?php echo womgo_te('trip.empty_body'); ?></p>
</div>
<?php } else {
    $groups = [];
    foreach ($items as $it) {
        $key = $it['item_date'] ?? '';
        $groups[$key] = $groups[$key] ?? [];
        $groups[$key][] = $it;
    }
    $daySections = [];
    foreach ($scheduledDates as $dateKey) {
        $daySections[] = ['date' => $dateKey, 'list' => $groups[$dateKey] ?? []];
    }
    $daySections[] = ['date' => '', 'list' => $groups[''] ?? []];
    $todayYmd = womgo_today_ymd();
    $lastTripDay = womgo_trip_last_day_ymd($trip, $scheduledDates);
    $collapsePastDays = $lastTripDay !== null && $todayYmd <= $lastTripDay;
    $pastDayCount = 0;
    foreach ($scheduledDates as $d) {
        if ($d !== '' && $d < $todayYmd) {
            $pastDayCount++;
        }
    }

    /**
     * @param array{id:string,item_time:?string,item_type:string,transport_mode:?string,flight_number:?string,title:string,location:string,website:?string,rating:?int,review_notes:?string,notes:?string,in_google_wallet:bool} $it
     */
    $renderItineraryItem = static function (array $it) use ($pdo, $canEdit, $linkedMapItemIds): void {
        $itIdQ = rawurlencode($it['id']);
        $timeLabel = $it['item_time'] !== null ? womgo_fmt_time($it['item_time']) : '';
        $type = (string) ($it['item_type'] ?? 'activity');
        $mode = $it['transport_mode'] ?? null;
        $typeLabel = match ($type) {
            'transport' => womgo_t('type.transport'),
            'accommodation' => womgo_t('type.accommodation'),
            'restaurant' => womgo_t('type.restaurant'),
            'other' => womgo_t('type.other'),
            default => womgo_t('type.activity'),
        };
        $typeBadge = match ($type) {
            'transport' => 'transport',
            'accommodation' => 'accommodation',
            'restaurant' => 'restaurant',
            'other' => 'other',
            default => 'activity',
        };
        $badgeMarkup = '';
        if ($type === 'transport' && is_string($mode) && $mode !== '') {
            $badgeMarkup = womgo_transport_badge_markup($mode);
        }
        if ($badgeMarkup === '') {
            $badgeMarkup = womgo_item_type_badge_markup($typeBadge, $typeLabel);
        }
        $atts = womgo_list_item_attachments($pdo, (string) $it['id']);
        $itemRating = $it['rating'] ?? null;
        $reviewNotes = trim((string) ($it['review_notes'] ?? ''));
        $website = trim((string) ($it['website'] ?? ''));
        $websiteLabel = $website === '' ? '' : rtrim((string) preg_replace('~^https?://(www\.)?~i', '', $website), '/');
        // Activity, eat & drink and accommodation items always show a star rating
        // an editor can click to leave a quick review.
        $isRateable = in_array($type, ['activity', 'restaurant', 'accommodation'], true);
        $canRate = $canEdit && $isRateable;
        $inGoogleWallet = !empty($it['in_google_wallet']);
        $showGoogleWallet = $inGoogleWallet && womgo_is_android_client();
        $isMapLinked = isset($linkedMapItemIds[(string) $it['id']]);
        $hasBodyContent = $it['location'] !== ''
            || $website !== ''
            || $canRate
            || $itemRating !== null
            || $reviewNotes !== ''
            || ($it['notes'] !== null && $it['notes'] !== '')
            || $showGoogleWallet
            || $isMapLinked
            || $atts !== [];
        $durationLabel = womgo_fmt_duration($it['duration_minutes'] ?? null);
        $summarySubtitleHtml = '';
        if ($type === 'accommodation') {
            $stay = womgo_accommodation_stay_subtitle($it['item_date'] ?? null, $it['item_end_date'] ?? null);
            if ($stay !== '') {
                $summarySubtitleHtml = womgo_h($stay);
            }
        } else {
            $subtitleParts = [];
            if ($type === 'transport' && $mode === 'flight') {
                $flightNumber = womgo_normalize_flight_number((string) ($it['flight_number'] ?? ''));
                if ($flightNumber !== null) {
                    $statusUrl = womgo_trip_com_flight_status_url($flightNumber);
                    $subtitleParts[] = '<a href="' . womgo_h($statusUrl) . '" target="_blank" rel="noopener noreferrer"'
                        . ' onclick="event.stopPropagation();">' . womgo_h($flightNumber) . '</a>';
                }
            }
            if (($type === 'transport' || $type === 'activity' || $type === 'other' || $type === 'restaurant') && $durationLabel !== '') {
                $subtitleParts[] = womgo_h($durationLabel);
            }
            $summarySubtitleHtml = implode('<span class="itinerary-item-summary-sep" aria-hidden="true"> · </span>', $subtitleParts);
        }
        $dragAttr = $canEdit ? ' draggable="true"' : '';
        ?>
            <li class="itinerary-item-row" data-item-id="<?php echo womgo_h($it['id']); ?>" data-item-type="<?php echo womgo_h($type); ?>"<?php echo $dragAttr; ?>>
                <details class="itinerary-item<?php echo $hasBodyContent ? '' : ' itinerary-item--no-expand'; ?>">
                    <summary class="itinerary-item-summary">
                        <?php if ($canEdit) { ?>
                        <span class="itinerary-drag-handle" title="<?php echo womgo_te('trip.drag_reorder'); ?>" aria-hidden="true">⠿</span>
                        <?php } ?>
                        <span class="itinerary-item-time<?php echo $timeLabel === '' ? ' empty' : ''; ?>"
                            <?php if ($timeLabel === '') { ?>aria-hidden="true"<?php } ?>>
                            <?php if ($timeLabel !== '') {
                                echo womgo_h($timeLabel);
                            } ?>
                        </span>
                        <span class="itinerary-item-summary-title">
                            <span class="itinerary-item-summary-title-text"><?php echo womgo_h($it['title']); ?></span>
                            <?php if ($summarySubtitleHtml !== '') { ?>
                            <span class="itinerary-item-summary-until"><?php echo $summarySubtitleHtml; ?></span>
                            <?php } ?>
                        </span>
                        <?php if ($isMapLinked) { ?>
                        <button type="button" class="itinerary-item-map-btn" data-item-id="<?php echo womgo_h($it['id']); ?>"
                                aria-label="<?php echo womgo_te('trip.show_on_map'); ?>" title="<?php echo womgo_te('trip.show_on_map'); ?>" onclick="event.stopPropagation();">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M9 18l-6 3V6l6-3 6 3 6-3v15l-6 3-6-3z"/>
                                <path d="M9 3v15"/>
                                <path d="M15 6v15"/>
                            </svg>
                        </button>
                        <?php } ?>
                        <?php echo $badgeMarkup; ?>
                        <?php if ($canEdit) { ?>
                        <a class="itinerary-item-edit" href="item-edit.php?id=<?php echo $itIdQ; ?>"
                           aria-label="<?php echo womgo_te('trip.edit_item'); ?>" title="<?php echo womgo_te('common.edit'); ?>"
                           onclick="event.stopPropagation();">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M12 20h9"/>
                                <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                            </svg>
                        </a>
                        <?php } ?>
                    </summary>
                    <?php if ($hasBodyContent) { ?>
                    <div class="itinerary-item-body">
                        <?php if ($it['location'] !== '') {
                            $locText = (string) $it['location'];
                            $directUrl = womgo_location_direct_url($locText);
                            $locUrl = $directUrl ?? womgo_google_maps_url($locText);
                            $locTitle = $directUrl !== null ? womgo_t('trip.open_link') : womgo_t('trip.open_in_maps');
                            ?>
                            <p class="itinerary-item-location">
                                <span class="itinerary-item-location-pin" aria-hidden="true"><?php echo womgo_icon_svg('map-pin', 17); ?></span>
                                <span class="itinerary-item-location-text">
                                <?php if ($locUrl !== '') { ?>
                                    <a href="<?php echo womgo_h($locUrl); ?>" target="_blank" rel="noopener noreferrer"
                                       title="<?php echo womgo_h($locTitle); ?>"><?php echo womgo_h($locText); ?></a>
                                <?php } else {
                                    echo womgo_h($locText);
                                } ?>
                                </span>
                            </p>
                        <?php } ?>
                        <?php if ($website !== '') { ?>
                            <p class="itinerary-item-website" data-item-website="<?php echo womgo_h($it['id']); ?>">
                                <span class="itinerary-item-website-icon" aria-hidden="true"><?php echo womgo_icon_svg('globe', 17); ?></span>
                                <span class="itinerary-item-website-text">
                                    <a href="<?php echo womgo_h($website); ?>" target="_blank" rel="noopener noreferrer"
                                       title="<?php echo womgo_te('trip.open_website'); ?>"><?php echo womgo_h($websiteLabel); ?></a>
                                </span>
                            </p>
                        <?php } ?>
                        <?php if ($it['notes'] !== null && $it['notes'] !== '') { ?>
                            <p class="itinerary-item-notes"><?php echo womgo_format_text_with_links((string) $it['notes']); ?></p>
                        <?php } ?>
                        <?php if ($showGoogleWallet || $atts !== []) { ?>
                            <p class="hint"><?php echo womgo_te('trip.attachments'); ?></p>
                            <ul class="itinerary-item-attachments">
                                <?php if ($showGoogleWallet) {
                                    $walletUrl = womgo_google_wallet_app_url();
                                    ?>
                                <li>
                                    <a class="itinerary-attachment-link itinerary-google-wallet-link"
                                       href="<?php echo womgo_h($walletUrl); ?>"
                                       target="_blank" rel="noopener noreferrer"
                                       aria-label="<?php echo womgo_te('trip.open_in_wallet'); ?>"
                                       data-tooltip="Google Wallet">
                                        <span class="itinerary-attachment-icon" aria-hidden="true"><?php echo womgo_icon_svg('google-wallet', 20); ?></span>
                                        <span class="itinerary-attachment-name">Google Wallet</span>
                                    </a>
                                </li>
                                <?php } ?>
                                <?php foreach ($atts as $a) {
                                    $attName = (string) $a['original_name'];
                                    $attLabel = womgo_truncate_label($attName, 15);
                                    $attMime = $a['mime_type'] ?? null;
                                    $viewMeta = womgo_attachment_view_meta(is_string($attMime) ? $attMime : null, $attName);
                                    $attHref = 'file.php?kind=item_attachment&id=' . rawurlencode((string) $a['id']);
                                    ?>
                                    <li>
                                        <a class="itinerary-attachment-link"
                                           href="<?php echo womgo_h($attHref); ?>"
                                           data-attachment-view="<?php echo womgo_h($viewMeta['kind']); ?>"
                                           <?php if ($viewMeta['target_blank']) { ?>target="_blank" rel="noopener noreferrer" <?php } ?>
                                           aria-label="<?php echo womgo_te('trip.open_attachment', ['name' => $attName]); ?>"
                                           data-tooltip="<?php echo womgo_h($attName); ?>">
                                            <span class="itinerary-attachment-icon" aria-hidden="true">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none"
                                                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                    <path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/>
                                                    <path d="M14 2v4a2 2 0 0 0 2 2h4"/>
                                                </svg>
                                            </span>
                                            <span class="itinerary-attachment-name"><?php echo womgo_h($attLabel); ?></span>
                                        </a>
                                    </li>
                                <?php } ?>
                            </ul>
                        <?php } ?>
                        <?php if ($canRate || $itemRating !== null || $reviewNotes !== '') { ?>
                        <div class="itinerary-item-rating-block">
                            <?php if ($canRate) { ?>
                            <span class="itinerary-item-rate" role="group"
                                aria-label="<?php echo womgo_te('trip.rate_this_item', ['title' => $it['title']]); ?>"
                                data-item-id="<?php echo womgo_h($it['id']); ?>"
                                data-item-title="<?php echo womgo_h($it['title']); ?>"
                                data-rating="<?php echo $itemRating !== null ? (int) $itemRating : ''; ?>"
                                data-review-notes="<?php echo womgo_h($reviewNotes); ?>"
                                data-location="<?php echo womgo_h((string) $it['location']); ?>">
                                <?php for ($s = 1; $s <= 5; $s++) {
                                    $on = $itemRating !== null && $s <= $itemRating;
                                    ?>
                                <button type="button"
                                    class="itinerary-item-rate__star<?php echo $on ? ' is-on' : ''; ?>"
                                    data-rating="<?php echo $s; ?>"
                                    aria-pressed="<?php echo $on ? 'true' : 'false'; ?>"
                                    aria-label="<?php echo $s === 1 ? womgo_te('trip.rate_one_star') : womgo_te('trip.rate_n_stars', ['n' => $s]); ?>">
                                    <span aria-hidden="true">★</span>
                                </button>
                                <?php } ?>
                            </span>
                            <?php } elseif ($itemRating !== null) { ?>
                            <p class="itinerary-item-rating"><?php echo womgo_star_rating_markup($itemRating); ?></p>
                            <?php } ?>
                            <?php if ($reviewNotes !== '') { ?>
                            <p class="itinerary-item-review" data-item-review="<?php echo womgo_h($it['id']); ?>"><?php echo nl2br(womgo_h($reviewNotes)); ?></p>
                            <?php } ?>
                        </div>
                        <?php } ?>
                    </div>
                    <?php } ?>
                </details>
            </li>
        <?php
    };
    ?>
<div id="itinerary-root" class="itinerary-root<?php echo $canEdit ? '' : ' itinerary-root--readonly'; ?>"
     data-trip-id="<?php echo womgo_h($trip['id']); ?>"
     data-reorder-url="trip-items-reorder.php"
     data-can-edit="<?php echo $canEdit ? '1' : '0'; ?>"
     data-today="<?php echo womgo_h($todayYmd); ?>"
     data-collapse-past="<?php echo $collapsePastDays && $pastDayCount > 0 ? '1' : '0'; ?>"
     data-past-day-count="<?php echo (int) $pastDayCount; ?>">
    <div class="itinerary-type-filters" role="group" aria-label="<?php echo womgo_te('trip.filter_by_type'); ?>">
        <button type="button" class="itinerary-type-filter badge badge-transport is-on"
                data-type="transport" aria-pressed="true"><?php echo womgo_item_type_filter_button_content('transport', womgo_t('type.transport')); ?></button>
        <button type="button" class="itinerary-type-filter badge badge-accommodation is-on"
                data-type="accommodation" aria-pressed="true"><?php echo womgo_item_type_filter_button_content('accommodation', womgo_t('type.accommodation')); ?></button>
        <button type="button" class="itinerary-type-filter badge badge-restaurant is-on"
                data-type="restaurant" aria-pressed="true"><?php echo womgo_item_type_filter_button_content('restaurant', womgo_t('type.restaurant')); ?></button>
        <button type="button" class="itinerary-type-filter badge badge-activity is-on"
                data-type="activity" aria-pressed="true"><?php echo womgo_item_type_filter_button_content('activity', womgo_t('type.activity')); ?></button>
        <button type="button" class="itinerary-type-filter badge badge-other is-on"
                data-type="other" aria-pressed="true"><?php echo womgo_item_type_filter_button_content('other', womgo_t('type.other')); ?></button>
    </div>
    <p class="itinerary-filter-empty hint" hidden><?php echo womgo_te('trip.filter_empty'); ?></p>
    <?php if ($canEdit) { ?>
    <p class="itinerary-reorder-status" hidden></p>
    <?php } ?>
    <?php
    $pastToggleRendered = false;
    foreach ($daySections as $section) {
        $dateKey = $section['date'];
        $list = $section['list'];
        $isToday = $dateKey !== '' && $dateKey === $todayYmd;
        $isPastDay = $dateKey !== '' && $dateKey < $todayYmd;
        if (!$pastToggleRendered && $collapsePastDays && $pastDayCount > 0 && !$isPastDay) {
            $pastToggleRendered = true;
            ?>
    <p class="itinerary-past-toggle-row">
        <button type="button" class="itinerary-past-toggle" id="itineraryPastToggle" aria-expanded="false">
            <?php echo $pastDayCount === 1 ? womgo_te('trip.show_past_one') : womgo_te('trip.show_past_many', ['n' => $pastDayCount]); ?>
        </button>
    </p>
            <?php
        }
        $dayClasses = 'itinerary-day';
        if ($isToday) {
            $dayClasses .= ' itinerary-day--today';
        }
        if ($isPastDay) {
            $dayClasses .= ' itinerary-day--past';
        }
        ?>
    <div class="<?php echo womgo_h($dayClasses); ?>" data-date="<?php echo womgo_h($dateKey); ?>">
        <div class="itinerary-day-head">
            <?php if ($dateKey === '') { ?>
                <h3><?php echo womgo_te('trip.unscheduled'); ?></h3>
                <?php if ($canEdit) { ?>
                <a class="btn ghost itinerary-day-add" href="item-edit.php?trip=<?php echo $idQ; ?>"><?php echo womgo_te('common.add'); ?></a>
                <?php } ?>
            <?php } else {
                $label = womgo_fmt_date($dateKey, $dateKey);
                ?>
                <h3><?php echo womgo_h($label); ?></h3>
                <?php if ($canEdit) { ?>
                <a class="btn ghost itinerary-day-add" href="item-edit.php?trip=<?php echo $idQ; ?>&date=<?php echo rawurlencode($dateKey); ?>"><?php echo womgo_te('common.add'); ?></a>
                <?php } ?>
            <?php } ?>
        </div>
        <ul class="itinerary-list">
            <?php foreach ($list as $it) {
                $renderItineraryItem($it);
            } ?>
        </ul>
    </div>
    <?php } ?>
</div>
<?php }

$generalNotes = trim((string) ($trip['general_notes'] ?? ''));
$tripNoteAttachments = womgo_list_trip_attachments($pdo, $trip['id']);
if ($canEdit) { ?>
<p class="trip-plan-ai">
    <a class="plan-ai-link" href="plan-with-ai.php?trip=<?php echo $idQ; ?>">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z"/>
            <path d="M20 3v4"/><path d="M22 5h-4"/><path d="M4 17v2"/><path d="M5 18H3"/>
        </svg>
        <span><?php echo womgo_te('trip.plan_with_ai'); ?></span>
    </a>
</p>
<?php }
if ($generalNotes !== '' || $tripNoteAttachments !== [] || $canEdit) { ?>
<section class="trip-general-notes card" id="tripGeneralNotes" aria-labelledby="tripGeneralNotesHeading">
    <div class="trip-general-notes-head">
        <h2 class="section-title" id="tripGeneralNotesHeading"><?php echo womgo_te('trip.notes_tips'); ?></h2>
        <?php if ($canEdit) { ?>
        <button type="button" class="btn ghost trip-general-notes-edit" id="tripNotesEditBtn"><?php echo womgo_te('common.edit'); ?></button>
        <?php } ?>
    </div>
    <div class="trip-general-notes-view" id="tripNotesView">
        <?php if ($generalNotes !== '') { ?>
        <div class="trip-general-notes-body"><?php echo nl2br(womgo_h($generalNotes)); ?></div>
        <?php } elseif ($canEdit && $tripNoteAttachments === []) { ?>
        <p class="hint trip-general-notes-empty"><?php echo womgo_te('trip.notes_empty'); ?></p>
        <?php } ?>
        <?php if ($tripNoteAttachments !== []) { ?>
        <ul class="trip-general-notes-files attachment-existing-list">
            <?php foreach ($tripNoteAttachments as $a) {
                $href = 'file.php?kind=trip_attachment&id=' . rawurlencode((string) $a['id']);
                $label = (string) $a['original_name'];
                $attMime = $a['mime_type'] ?? null;
                $viewMeta = womgo_attachment_view_meta(is_string($attMime) ? $attMime : null, $label);
                $displayLabel = $label;
                $dot = strrpos($displayLabel, '.');
                if ($dot !== false && $dot > 0) {
                    $displayLabel = substr($displayLabel, 0, $dot);
                }
                ?>
            <li class="attachment-existing-row">
                <a href="<?php echo womgo_h($href); ?>"
                    data-attachment-view="<?php echo womgo_h($viewMeta['kind']); ?>"
                    <?php if ($viewMeta['target_blank']) { ?>target="_blank" rel="noopener noreferrer" <?php } ?>><?php echo womgo_h($displayLabel); ?></a>
            </li>
            <?php } ?>
        </ul>
        <?php } ?>
    </div>
    <?php if ($canEdit) { ?>
    <form class="trip-general-notes-edit-form" id="tripNotesEditForm" method="post"
          action="trip.php?id=<?php echo $idQ; ?>" enctype="multipart/form-data" hidden>
        <input type="hidden" name="notes_action" value="save_notes">
        <div class="field">
            <label for="general_notes" class="visually-hidden"><?php echo womgo_te('trip.notes_tips'); ?></label>
            <textarea id="general_notes" name="general_notes" rows="5"
                placeholder="<?php echo womgo_te('trip.notes_placeholder'); ?>"><?php echo womgo_h($generalNotes); ?></textarea>
        </div>
        <div class="trip-edit-note-attachments">
            <?php if ($tripNoteAttachments !== []) { ?>
            <ul class="attachment-existing-list">
                <?php foreach ($tripNoteAttachments as $a) {
                    $href = 'file.php?kind=trip_attachment&id=' . rawurlencode((string) $a['id']);
                    $label = (string) $a['original_name'];
                    $attMime = $a['mime_type'] ?? null;
                    $viewMeta = womgo_attachment_view_meta(is_string($attMime) ? $attMime : null, $label);
                    ?>
                <li class="attachment-existing-row">
                    <a href="<?php echo womgo_h($href); ?>"
                        data-attachment-view="<?php echo womgo_h($viewMeta['kind']); ?>"
                        <?php if ($viewMeta['target_blank']) { ?>target="_blank" rel="noopener noreferrer" <?php } ?>><?php echo womgo_h($label); ?></a>
                    <button type="button" class="btn ghost attachment-rename"
                        data-rename-form="trip-notes-rename-attachment-<?php echo (int) $a['id']; ?>"
                        data-current-name="<?php echo womgo_h((string) $a['original_name']); ?>"><?php echo womgo_te('common.rename'); ?></button>
                    <button type="submit" class="btn ghost attachment-remove"
                        form="trip-notes-remove-attachment-<?php echo (int) $a['id']; ?>" formnovalidate
                        onclick="return confirm(<?php echo womgo_h(json_encode(womgo_t('trip.remove_file_confirm'), JSON_UNESCAPED_UNICODE)); ?>);"><?php echo womgo_te('common.remove'); ?></button>
                </li>
                <?php } ?>
            </ul>
            <?php } ?>
            <button type="button" class="trip-add-participant-link" id="tripAttachBtn"
                    aria-haspopup="dialog" aria-controls="tripAttachDialog">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48"/>
                </svg>
                <span><?php echo womgo_te('trip.attach_files'); ?></span>
                <span class="trip-attach-count" id="tripAttachCount" hidden></span>
            </button>

            <dialog class="trip-notif-dialog" id="tripAttachDialog" aria-labelledby="tripAttachTitle">
                <div class="trip-notif-dialog__inner">
                    <div class="trip-notif-dialog__head">
                        <h2 id="tripAttachTitle" class="trip-notif-dialog__title"><?php echo womgo_te('trip.attach_files'); ?></h2>
                        <button type="button" class="trip-notif-dialog__close" id="tripAttachClose" aria-label="<?php echo womgo_te('common.close'); ?>">&times;</button>
                    </div>
                    <input type="file" id="note_attachments" name="note_attachments[]" multiple class="trip-edit-file-input">
                    <div class="trip-edit-file-control">
                        <label for="note_attachments" class="btn secondary trip-edit-file-btn">
                            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                                 stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                                <polyline points="17 8 12 3 7 8"/>
                                <line x1="12" x2="12" y1="3" y2="15"/>
                            </svg>
                            <?php echo womgo_te('trip.choose_files'); ?>
                        </label>
                        <span class="trip-edit-file-name" id="tripAttachFileName"><?php echo womgo_te('trip.no_files'); ?></span>
                    </div>
                    <p class="hint" style="margin:0.6rem 0 0"><?php echo womgo_te('trip.attach_hint'); ?></p>
                    <div class="btn-row" style="margin-top:1rem;justify-content:flex-end">
                        <button type="button" class="btn" id="tripAttachDone"><?php echo womgo_te('common.done'); ?></button>
                    </div>
                </div>
            </dialog>
        </div>
        <div class="btn-row trip-general-notes-edit-actions">
            <button class="btn" type="submit"><?php echo womgo_te('common.save'); ?></button>
            <button type="button" class="btn secondary" id="tripNotesCancelBtn"><?php echo womgo_te('common.cancel'); ?></button>
        </div>
    </form>
    <?php foreach ($tripNoteAttachments as $a) { ?>
    <form id="trip-notes-remove-attachment-<?php echo (int) $a['id']; ?>" method="post"
        action="trip.php?id=<?php echo $idQ; ?>" hidden>
        <input type="hidden" name="notes_action" value="remove_attachment">
        <input type="hidden" name="attachment_id" value="<?php echo (int) $a['id']; ?>">
    </form>
    <form id="trip-notes-rename-attachment-<?php echo (int) $a['id']; ?>" method="post"
        action="trip.php?id=<?php echo $idQ; ?>" hidden>
        <input type="hidden" name="notes_action" value="rename_attachment">
        <input type="hidden" name="attachment_id" value="<?php echo (int) $a['id']; ?>">
        <input type="hidden" name="new_name" value="">
    </form>
    <?php } ?>
    <script>
    (function () {
        var editBtn = document.getElementById('tripNotesEditBtn');
        var view = document.getElementById('tripNotesView');
        var form = document.getElementById('tripNotesEditForm');
        var cancelBtn = document.getElementById('tripNotesCancelBtn');
        if (!editBtn || !view || !form) { return; }

        function showEdit() {
            view.hidden = true;
            form.hidden = false;
            editBtn.hidden = true;
            var ta = document.getElementById('general_notes');
            if (ta) { ta.focus(); }
        }
        function showView() {
            form.hidden = true;
            view.hidden = false;
            editBtn.hidden = false;
        }
        editBtn.addEventListener('click', showEdit);
        if (cancelBtn) { cancelBtn.addEventListener('click', showView); }
        if (location.hash === '#general_notes' || location.hash === '#tripGeneralNotes') { showEdit(); }

        var attachBtn = document.getElementById('tripAttachBtn');
        var dlg = document.getElementById('tripAttachDialog');
        if (attachBtn && dlg) {
            var closeBtn = document.getElementById('tripAttachClose');
            var doneBtn = document.getElementById('tripAttachDone');
            var fileEl = document.getElementById('note_attachments');
            var countEl = document.getElementById('tripAttachCount');
            var fileNameEl = document.getElementById('tripAttachFileName');
            var fileNameDefault = fileNameEl ? fileNameEl.textContent : '';
            var openDlg = function () {
                if (typeof dlg.showModal === 'function') { dlg.showModal(); }
                else { dlg.setAttribute('open', ''); }
            };
            var closeDlg = function () {
                if (typeof dlg.close === 'function') { dlg.close(); }
                else { dlg.removeAttribute('open'); }
            };
            var updateCount = function () {
                if (!fileEl) { return; }
                var n = fileEl.files ? fileEl.files.length : 0;
                var oneLabel = <?php echo json_encode(womgo_t('trip.file_selected_one'), JSON_UNESCAPED_SLASHES); ?>;
                var manyLabel = <?php echo json_encode(womgo_t('trip.file_selected_many'), JSON_UNESCAPED_SLASHES); ?>;
                if (countEl) {
                    if (n > 0) {
                        countEl.textContent = n === 1 ? oneLabel : manyLabel.replace('{n}', n);
                        countEl.hidden = false;
                    } else {
                        countEl.hidden = true;
                    }
                }
                if (fileNameEl) {
                    if (n === 0) {
                        fileNameEl.textContent = fileNameDefault;
                    } else if (n === 1) {
                        fileNameEl.textContent = fileEl.files[0].name;
                    } else {
                        fileNameEl.textContent = manyLabel.replace('{n}', n);
                    }
                }
            };
            attachBtn.addEventListener('click', openDlg);
            if (closeBtn) { closeBtn.addEventListener('click', closeDlg); }
            if (doneBtn) { doneBtn.addEventListener('click', closeDlg); }
            if (fileEl) { fileEl.addEventListener('change', updateCount); }
            dlg.addEventListener('click', function (e) { if (e.target === dlg) { closeDlg(); } });
            dlg.addEventListener('cancel', function (e) { e.preventDefault(); closeDlg(); });
        }

        document.querySelectorAll('#tripGeneralNotes .attachment-rename').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var formId = btn.getAttribute('data-rename-form');
                var current = btn.getAttribute('data-current-name') || '';
                var renameForm = document.getElementById(formId);
                if (!renameForm) { return; }
                var next = window.prompt(<?php echo json_encode(womgo_t('trip.rename_file'), JSON_UNESCAPED_SLASHES); ?>, current);
                if (next === null) { return; }
                next = next.trim();
                if (next === '' || next === current) { return; }
                var input = renameForm.querySelector('input[name="new_name"]');
                if (input) { input.value = next; }
                renameForm.submit();
            });
        });
    })();
    </script>
    <?php } ?>
</section>
<?php } ?>

<?php if ($canEdit && $items !== []) { ?>
<dialog class="item-rating-dialog" id="itemRatingDialog" aria-labelledby="itemRatingDialogTitle">
    <div class="item-rating-dialog__inner">
        <div class="item-rating-dialog__head">
            <h2 id="itemRatingDialogTitle" class="item-rating-dialog__title"><?php echo womgo_te('trip.rate_this'); ?></h2>
            <button type="button" class="item-rating-dialog__close" id="itemRatingClose" aria-label="<?php echo womgo_te('common.close'); ?>">&times;</button>
        </div>
        <p class="item-rating-dialog__subtitle" id="itemRatingSubtitle"></p>
        <div class="star-rating-input item-rating-dialog__stars" id="itemRatingStars" role="group" aria-label="<?php echo womgo_te('trip.star_rating'); ?>">
            <?php for ($s = 1; $s <= 5; $s++) { ?>
            <button type="button" class="star-rating-input__star-btn" data-rating="<?php echo $s; ?>"
                aria-label="<?php echo $s === 1 ? womgo_te('trip.star_one') : womgo_te('trip.star_many', ['n' => $s]); ?>">
                <span aria-hidden="true">&#9733;</span>
            </button>
            <?php } ?>
        </div>
        <div class="field item-rating-dialog__field">
            <label for="itemRatingNotes"><?php echo womgo_te('trip.review_notes'); ?></label>
            <textarea id="itemRatingNotes" rows="3" maxlength="<?php echo (int) WOMGO_REVIEW_NOTES_MAX; ?>"
                placeholder="<?php echo womgo_te('trip.review_placeholder'); ?>"></textarea>
            <p class="item-rating-dialog__counter">
                <span id="itemRatingCount">0</span> / <?php echo (int) WOMGO_REVIEW_NOTES_MAX; ?> · <?php echo womgo_te('trip.review_counter_suffix'); ?>
            </p>
        </div>
        <div class="field item-rating-dialog__field">
            <label for="itemRatingLocation"><?php echo womgo_te('trip.address_location'); ?></label>
            <input type="text" id="itemRatingLocation" maxlength="200"
                placeholder="<?php echo womgo_te('trip.address_placeholder'); ?>">
            <p class="item-rating-dialog__hint"><?php echo womgo_te('trip.address_hint'); ?></p>
        </div>
        <p class="item-rating-dialog__error" id="itemRatingError" hidden></p>
        <div class="btn-row item-rating-dialog__actions">
            <button type="button" class="btn" id="itemRatingSave"><?php echo womgo_te('common.save'); ?></button>
            <button type="button" class="btn secondary" id="itemRatingCancel"><?php echo womgo_te('common.cancel'); ?></button>
            <button type="button" class="btn ghost item-rating-dialog__remove" id="itemRatingRemove"><?php echo womgo_te('trip.remove_rating'); ?></button>
        </div>
    </div>
</dialog>
<script>
(function () {
    var dlg = document.getElementById('itemRatingDialog');
    var root = document.getElementById('itinerary-root');
    if (!dlg || !root) { return; }

    var saveUrl = 'item-rating-save.php';
    var locationPinSvg = <?php echo json_encode(womgo_icon_svg('map-pin', 17), JSON_UNESCAPED_SLASHES); ?>;
    var subtitleEl = document.getElementById('itemRatingSubtitle');
    var starsWrap = document.getElementById('itemRatingStars');
    var starBtns = starsWrap ? starsWrap.querySelectorAll('.star-rating-input__star-btn') : [];
    var notesEl = document.getElementById('itemRatingNotes');
    var locInput = document.getElementById('itemRatingLocation');
    var countEl = document.getElementById('itemRatingCount');
    var errorEl = document.getElementById('itemRatingError');
    var saveBtn = document.getElementById('itemRatingSave');
    var cancelBtn = document.getElementById('itemRatingCancel');
    var removeBtn = document.getElementById('itemRatingRemove');
    var closeBtn = document.getElementById('itemRatingClose');

    var activeRateEl = null;
    var activeItemId = null;
    var currentRating = null;
    var busy = false;

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function openDlg() {
        if (typeof dlg.showModal === 'function') { dlg.showModal(); }
        else { dlg.setAttribute('open', ''); }
    }
    function closeDlg() {
        if (typeof dlg.close === 'function') { dlg.close(); }
        else { dlg.removeAttribute('open'); }
    }

    function setError(msg) {
        if (!errorEl) { return; }
        errorEl.textContent = msg || '';
        errorEl.hidden = !msg;
    }

    function syncDialogStars() {
        starBtns.forEach(function (btn) {
            var n = parseInt(btn.getAttribute('data-rating') || '0', 10);
            var on = currentRating !== null && n <= currentRating;
            btn.classList.toggle('is-on', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        if (removeBtn) { removeBtn.hidden = !(activeRateEl && activeRateEl.getAttribute('data-rating')); }
    }

    function syncCount() {
        if (!countEl || !notesEl) { return; }
        countEl.textContent = String(notesEl.value.length);
    }

    function paintRate(rateEl, rating) {
        rateEl.setAttribute('data-rating', rating === null ? '' : String(rating));
        rateEl.querySelectorAll('.itinerary-item-rate__star').forEach(function (btn) {
            var n = parseInt(btn.getAttribute('data-rating') || '0', 10);
            var on = rating !== null && n <= rating;
            btn.classList.toggle('is-on', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    function ensureBody(row) {
        var body = row.querySelector('.itinerary-item-body');
        if (body) { return body; }
        var details = row.querySelector('details.itinerary-item');
        if (!details) { return null; }
        body = document.createElement('div');
        body.className = 'itinerary-item-body';
        details.appendChild(body);
        details.classList.remove('itinerary-item--no-expand');
        return body;
    }

    function updateBodyReview(itemId, notes) {
        var row = root.querySelector('.itinerary-item-row[data-item-id="' + itemId + '"]');
        if (!row) { return; }
        var existing = row.querySelector('.itinerary-item-review[data-item-review="' + itemId + '"]');
        if (notes === '') {
            if (existing) { existing.remove(); }
            return;
        }
        var html = escapeHtml(notes).replace(/\n/g, '<br>');
        if (existing) { existing.innerHTML = html; return; }
        var p = document.createElement('p');
        p.className = 'itinerary-item-review';
        p.setAttribute('data-item-review', itemId);
        p.innerHTML = html;
        // Keep the review directly under the stars at the bottom of the item.
        var rateEl = row.querySelector('.itinerary-item-rate');
        var block = row.querySelector('.itinerary-item-rating-block');
        if (rateEl) {
            rateEl.insertAdjacentElement('afterend', p);
        } else if (block) {
            block.appendChild(p);
        } else {
            var body = ensureBody(row);
            if (body) { body.appendChild(p); }
        }
    }

    function locationDirectUrl(loc) {
        var s = loc.trim();
        if (s === '') { return null; }
        if (!/^https?:\/\//i.test(s)) {
            if (/^www\.[^\s]+\.[^\s]+/i.test(s)) {
                s = 'https://' + s;
            } else {
                return null;
            }
        }
        if (/\s/.test(s)) { return null; }
        try {
            var u = new URL(s);
            if ((u.protocol === 'http:' || u.protocol === 'https:') && u.hostname.indexOf('.') !== -1) {
                return u.href;
            }
        } catch (e) {}
        return null;
    }

    function updateBodyLocation(itemId, loc) {
        var row = root.querySelector('.itinerary-item-row[data-item-id="' + itemId + '"]');
        if (!row) { return; }
        var existing = row.querySelector('.itinerary-item-location');
        loc = loc.trim();
        if (loc === '') {
            if (existing) { existing.remove(); }
            return;
        }
        var direct = locationDirectUrl(loc);
        var url = direct || ('https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(loc));
        var title = direct ? <?php echo json_encode(womgo_t('trip.open_link'), JSON_UNESCAPED_SLASHES); ?> : <?php echo json_encode(womgo_t('trip.open_in_maps'), JSON_UNESCAPED_SLASHES); ?>;
        var textHtml = '<a href="' + escapeHtml(url) + '" target="_blank" rel="noopener noreferrer" title="'
            + escapeHtml(title) + '">' + escapeHtml(loc) + '</a>';
        if (existing) {
            var textEl = existing.querySelector('.itinerary-item-location-text');
            if (textEl) { textEl.innerHTML = textHtml; }
            return;
        }
        var body = ensureBody(row);
        if (!body) { return; }
        var p = document.createElement('p');
        p.className = 'itinerary-item-location';
        p.innerHTML = '<span class="itinerary-item-location-pin" aria-hidden="true">' + locationPinSvg + '</span>'
            + '<span class="itinerary-item-location-text">' + textHtml + '</span>';
        body.insertBefore(p, body.firstChild);
    }

    function openForRate(rateEl, prefillRating) {
        activeRateEl = rateEl;
        activeItemId = rateEl.getAttribute('data-item-id') || '';
        var stored = rateEl.getAttribute('data-rating');
        currentRating = prefillRating || (stored ? parseInt(stored, 10) : null);
        if (!(currentRating >= 1 && currentRating <= 5)) { currentRating = null; }
        if (subtitleEl) { subtitleEl.textContent = rateEl.getAttribute('data-item-title') || ''; }
        if (notesEl) { notesEl.value = rateEl.getAttribute('data-review-notes') || ''; }
        if (locInput) { locInput.value = rateEl.getAttribute('data-location') || ''; }
        setError('');
        syncDialogStars();
        syncCount();
        openDlg();
        if (notesEl) { setTimeout(function () { notesEl.focus(); }, 60); }
    }

    starBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var n = parseInt(btn.getAttribute('data-rating') || '0', 10);
            currentRating = currentRating === n ? null : n;
            syncDialogStars();
        });
        btn.addEventListener('mouseenter', function () {
            var hover = parseInt(btn.getAttribute('data-rating') || '0', 10);
            starBtns.forEach(function (b) {
                var bn = parseInt(b.getAttribute('data-rating') || '0', 10);
                b.classList.toggle('is-hover', bn <= hover);
            });
        });
    });
    if (starsWrap) {
        starsWrap.addEventListener('mouseleave', function () {
            starBtns.forEach(function (b) { b.classList.remove('is-hover'); });
        });
    }

    if (notesEl) { notesEl.addEventListener('input', syncCount); }

    function persist(rating, notes) {
        if (busy || !activeItemId) { return; }
        var location = locInput ? locInput.value : '';
        busy = true;
        setError('');
        if (saveBtn) { saveBtn.disabled = true; }
        fetch(saveUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            body: JSON.stringify({ item_id: activeItemId, rating: rating, review_notes: notes, location: location })
        }).then(function (r) {
            return r.json().catch(function () { return { ok: false }; });
        }).then(function (res) {
            if (!res || !res.ok) {
                setError((res && res.error) || <?php echo json_encode(womgo_t('trip.could_not_save'), JSON_UNESCAPED_SLASHES); ?>);
                return;
            }
            if (activeRateEl) {
                paintRate(activeRateEl, res.rating === null || res.rating === undefined ? null : res.rating);
                activeRateEl.setAttribute('data-review-notes', res.review_notes || '');
                activeRateEl.setAttribute('data-location', res.location || '');
            }
            updateBodyReview(activeItemId, res.review_notes || '');
            updateBodyLocation(activeItemId, res.location || '');
            closeDlg();
        }).catch(function () {
            setError(<?php echo json_encode(womgo_t('trip.could_not_save'), JSON_UNESCAPED_SLASHES); ?>);
        }).finally(function () {
            busy = false;
            if (saveBtn) { saveBtn.disabled = false; }
        });
    }

    if (saveBtn) {
        saveBtn.addEventListener('click', function () {
            if (currentRating === null) {
                setError(<?php echo json_encode(womgo_t('trip.pick_rating'), JSON_UNESCAPED_SLASHES); ?>);
                return;
            }
            persist(currentRating, notesEl ? notesEl.value : '');
        });
    }
    if (removeBtn) {
        removeBtn.addEventListener('click', function () {
            persist(null, '');
        });
    }
    if (cancelBtn) { cancelBtn.addEventListener('click', closeDlg); }
    if (closeBtn) { closeBtn.addEventListener('click', closeDlg); }
    dlg.addEventListener('click', function (e) { if (e.target === dlg) { closeDlg(); } });
    dlg.addEventListener('cancel', function (e) { e.preventDefault(); closeDlg(); });

    root.querySelectorAll('.itinerary-item-rate').forEach(function (rateEl) {
        rateEl.querySelectorAll('.itinerary-item-rate__star').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                // Keep the click from toggling the <details> or selecting the row.
                e.preventDefault();
                e.stopPropagation();
                var n = parseInt(btn.getAttribute('data-rating') || '0', 10);
                openForRate(rateEl, n >= 1 && n <= 5 ? n : null);
            });
        });
    });
})();
</script>
<?php } ?>
<?php
$scripts = ['assets/trip-scroll-restore.js', 'assets/attachment-view.js'];
if ($items !== []) {
    $scripts[] = 'assets/trip-itinerary.js';
}
if ($tripHasWarnings) { ?>
<script>
(function () {
    var btn = document.getElementById('tripWarningsBtn');
    var dlg = document.getElementById('tripWarningsDialog');
    var closeBtn = document.getElementById('tripWarningsDialogClose');
    if (!btn || !dlg) {
        return;
    }

    var tripId = dlg.dataset.tripId || '';
    var ignoreUrl = dlg.dataset.ignoreUrl || 'trip-warning-ignore.php';

    function syncWarningsUi() {
        var items = dlg.querySelectorAll('.trip-warning-item');
        if (items.length === 0) {
            btn.hidden = true;
            dlg.close();
            return;
        }
        dlg.querySelectorAll('.trip-warnings-section').forEach(function (section) {
            var sectionItems = section.querySelectorAll('.trip-warning-item');
            section.hidden = sectionItems.length === 0;
        });
    }

    btn.addEventListener('click', function () {
        dlg.showModal();
    });
    if (closeBtn) {
        closeBtn.addEventListener('click', function () {
            dlg.close();
        });
    }
    dlg.addEventListener('click', function (e) {
        if (e.target === dlg) {
            dlg.close();
        }
    });
    dlg.addEventListener('cancel', function (e) {
        e.preventDefault();
        dlg.close();
    });

    dlg.querySelectorAll('.trip-warning-ignore-link').forEach(function (ignoreLink) {
        ignoreLink.addEventListener('click', function (e) {
            e.preventDefault();
            var warningKey = ignoreLink.getAttribute('data-warning-key') || '';
            if (warningKey === '' || tripId === '' || ignoreLink.classList.contains('is-busy')) {
                return;
            }
            ignoreLink.classList.add('is-busy');
            fetch(ignoreUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ trip_id: tripId, warning_key: warningKey }),
            })
                .then(function (res) { return res.json(); })
                .then(function (data) {
                    if (!data || !data.ok) {
                        ignoreLink.classList.remove('is-busy');
                        return;
                    }
                    var row = ignoreLink.closest('.trip-warning-item');
                    if (row) {
                        row.remove();
                    }
                    syncWarningsUi();
                })
                .catch(function () {
                    ignoreLink.classList.remove('is-busy');
                });
        });
    });
})();
</script>
<?php }

if ($hasMapPoints || $canEdit) {
    $mapPointsJson = json_encode($mapPoints, JSON_UNESCAPED_UNICODE);
    if ($mapPointsJson === false) {
        $mapPointsJson = '[]';
    }
    ?>
<dialog class="trip-map-dialog" id="tripMapDialog" aria-labelledby="tripMapDialogTitle">
    <div class="trip-map-dialog__inner">
        <div class="trip-map-dialog__head">
            <h2 id="tripMapDialogTitle" class="trip-map-dialog__title"><?php echo womgo_te('trip.map_title'); ?></h2>
            <div class="trip-map-dialog__head-actions">
                <?php if ($canEdit) { ?>
                <button type="button" class="trip-map-dialog__edit-toggle" id="tripMapEditToggle"
                        aria-pressed="false" aria-label="<?php echo womgo_te('trip.map_edit'); ?>" title="<?php echo womgo_te('trip.map_edit'); ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none"
                         stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                        <path d="M12 20h9"/>
                        <path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L7 19l-4 1 1-4Z"/>
                    </svg>
                    <span class="trip-map-dialog__edit-label"><?php echo womgo_te('common.done'); ?></span>
                </button>
                <?php } ?>
                <button type="button" class="trip-map-dialog__close" id="tripMapDialogClose" aria-label="<?php echo womgo_te('common.close'); ?>">&times;</button>
            </div>
        </div>
        <?php if ($canEdit) { ?>
        <div class="trip-edit-map-search" id="tripMapSearchWrap" hidden>
            <input type="text" id="tripMapSearch" class="trip-edit-map-search-input"
                placeholder="<?php echo womgo_te('trip.map_search_placeholder'); ?>" autocomplete="off">
            <button type="button" class="btn secondary" id="tripMapSearchBtn"><?php echo womgo_te('common.search'); ?></button>
            <ul class="trip-edit-map-search-results" id="tripMapResults" hidden></ul>
        </div>
        <?php } ?>
        <div class="trip-map-dialog__canvas" id="tripMapView" data-points="<?php echo womgo_h($mapPointsJson); ?>"></div>
        <?php if ($canEdit) { ?>
        <div id="tripMapEditHints" hidden>
            <div class="trip-edit-map-actions" style="margin-top:0.6rem">
                <span class="hint" id="tripMapCount"></span>
            </div>
            <p class="hint" style="margin:0.4rem 0 0"><?php echo womgo_te('trip.map_edit_hint'); ?></p>
        </div>
        <?php } ?>
    </div>
</dialog>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css"
    integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"
    integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script>
(function () {
    var btn = document.getElementById('tripMapBtn');
    var dlg = document.getElementById('tripMapDialog');
    var closeBtn = document.getElementById('tripMapDialogClose');
    var view = document.getElementById('tripMapView');
    if (!btn || !dlg || !view || typeof L === 'undefined') {
        return;
    }

    var canEdit = <?php echo $canEdit ? 'true' : 'false'; ?>;
    var tripId = <?php echo json_encode((string) $trip['id']); ?>;
    var tripItems = <?php echo json_encode($mapItemChoices, JSON_UNESCAPED_UNICODE) ?: '[]'; ?>;
    var countEl = document.getElementById('tripMapCount');
    var T = <?php echo json_encode([
        'no_pointers' => womgo_t('trip.map_no_pointers'),
        'one_pointer' => womgo_t('trip.map_one_pointer'),
        'many_pointers' => womgo_t('trip.map_many_pointers'),
        'saved' => womgo_t('trip.map_saved_suffix'),
        'error' => womgo_t('trip.map_error_suffix'),
        'open_in_itinerary' => womgo_t('trip.map_open_in_itinerary'),
        'link_item_option' => womgo_t('trip.map_link_item_option'),
        'add_items_first' => womgo_t('trip.map_add_items_first'),
        'label_placeholder' => womgo_t('trip.map_label_placeholder'),
        'save' => womgo_t('common.save'),
        'remove' => womgo_t('common.remove'),
        'no_places' => womgo_t('trip.map_no_places'),
        'edit_map' => womgo_t('trip.map_edit'),
        'done_editing' => womgo_t('trip.map_done_editing'),
    ], JSON_UNESCAPED_SLASHES); ?>;

    function escapeHtml(s) {
        return String(s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function itemRow(itemId) {
        if (!itemId) {
            return null;
        }
        return document.querySelector('.itinerary-item-row[data-item-id="' + itemId + '"]');
    }

    function openItineraryItem(itemId) {
        var row = itemRow(itemId);
        if (!row) {
            return;
        }
        closeDlg();
        var details = row.querySelector('details.itinerary-item');
        if (details) {
            details.open = true;
        }
        setTimeout(function () {
            row.scrollIntoView({ behavior: 'smooth', block: 'center' });
            row.classList.add('itinerary-item-row--flash');
            setTimeout(function () { row.classList.remove('itinerary-item-row--flash'); }, 2000);
        }, 60);
    }

    var points = [];
    try {
        var parsed = JSON.parse(view.getAttribute('data-points') || '[]');
        if (Array.isArray(parsed)) {
            points = parsed;
        }
    } catch (e) {}

    function pinIcon(color) {
        return L.divIcon({
            className: 'trip-map-pin',
            html: '<svg width="26" height="38" viewBox="0 0 24 36" xmlns="http://www.w3.org/2000/svg">'
                + '<path d="M12 0C5.4 0 0 5.4 0 12c0 9 12 24 12 24s12-15 12-24C24 5.4 18.6 0 12 0z" fill="' + color + '" stroke="#fff" stroke-width="1.5"/>'
                + '<circle cx="12" cy="12" r="4.5" fill="#fff"/></svg>',
            iconSize: [26, 38],
            iconAnchor: [13, 38],
            popupAnchor: [0, -34]
        });
    }
    var defaultPin = pinIcon('#2b6cb0');
    var redPin = pinIcon('#e03131');

    var map = null;
    var markerList = [];
    var editing = false;

    function updateCount(status) {
        if (!countEl) { return; }
        var n = markerList.length;
        var base = n === 0 ? T.no_pointers : (n === 1 ? T.one_pointer : T.many_pointers.replace('{n}', n));
        if (status === 'saved') { base += ' · ' + T.saved; }
        else if (status === 'error') { base += ' · ' + T.error; }
        countEl.textContent = base;
    }

    var persistTimer = null;
    function persistPoints() {
        var payload = markerList.map(function (m) {
            var ll = m.getLatLng();
            var out = { lat: Math.round(ll.lat * 1e6) / 1e6, lng: Math.round(ll.lng * 1e6) / 1e6 };
            if (m._womgoLabel) { out.label = m._womgoLabel; }
            if (m._pointItemId) { out.item_id = m._pointItemId; }
            return out;
        });
        fetch('trip-map-save.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ trip_id: tripId, map_points: JSON.stringify(payload) })
        }).then(function (r) {
            return r.ok ? r.json() : { ok: false };
        }).then(function (res) {
            updateCount(res && res.ok ? 'saved' : 'error');
        }).catch(function () {
            updateCount('error');
        });
    }
    function scheduleSave() {
        updateCount();
        if (persistTimer) { clearTimeout(persistTimer); }
        persistTimer = setTimeout(persistPoints, 400);
    }

    function viewPopupHtml(label, itemId, linkable) {
        var html = '<div class="trip-map-view-popup">';
        if (label && String(label).trim() !== '') {
            html += '<div class="trip-map-view-popup-label">' + escapeHtml(String(label)) + '</div>';
        }
        if (linkable) {
            html += '<button type="button" class="trip-map-view-popup-link" data-item-id="' + escapeHtml(itemId) + '">' + escapeHtml(T.open_in_itinerary) + '</button>';
        }
        html += '</div>';
        return html;
    }

    function editPopupHtml(marker) {
        var label = marker._womgoLabel || '';
        var itemId = marker._pointItemId || '';
        var picker;
        if (tripItems.length > 0) {
            var opts = '<option value="">' + escapeHtml(T.link_item_option) + '</option>';
            tripItems.forEach(function (it) {
                var sel = it.id === itemId ? ' selected' : '';
                opts += '<option value="' + escapeHtml(it.id) + '"' + sel + '>' + escapeHtml(it.title) + '</option>';
            });
            picker = '<select class="trip-map-popup-select">' + opts + '</select>';
        } else {
            picker = '<p class="trip-map-popup-hint">' + escapeHtml(T.add_items_first) + '</p>';
        }
        return '<div class="trip-map-popup">' +
            '<input type="text" class="trip-map-popup-input" maxlength="120" placeholder="' + escapeHtml(T.label_placeholder) + '" value="' + escapeHtml(label) + '">' +
            picker +
            '<div class="trip-map-popup-actions">' +
            '<button type="button" class="trip-map-popup-save">' + escapeHtml(T.save) + '</button>' +
            '<button type="button" class="trip-map-popup-remove">' + escapeHtml(T.remove) + '</button>' +
            '</div>' +
            '</div>';
    }

    function bindEditPopup(marker) {
        marker.bindPopup(editPopupHtml(marker));
        marker.on('popupopen', function (e) {
            var node = e.popup.getElement();
            if (!node) { return; }
            // Leaflet only checks the immediate click target for its disable-click
            // flag, so clicks on popup children (inputs/buttons) still reach the map
            // and drop a stray pointer. Stop clicks from bubbling out of the popup.
            if (!node._womgoClickStopped) {
                node._womgoClickStopped = true;
                L.DomEvent.disableClickPropagation(node);
                node.addEventListener('click', function (ev) { ev.stopPropagation(); });
                node.addEventListener('dblclick', function (ev) { ev.stopPropagation(); });
            }
            var inputEl = node.querySelector('.trip-map-popup-input');
            var selectEl = node.querySelector('.trip-map-popup-select');
            var saveBtn = node.querySelector('.trip-map-popup-save');
            var removeBtn = node.querySelector('.trip-map-popup-remove');
            if (selectEl) {
                selectEl.addEventListener('change', function () {
                    if (selectEl.value !== '' && inputEl) {
                        inputEl.value = selectEl.options[selectEl.selectedIndex].text;
                    }
                });
            }
            function commit() {
                marker._womgoLabel = (inputEl ? inputEl.value : '').trim().slice(0, 120);
                marker._pointItemId = selectEl ? selectEl.value : (marker._pointItemId || '');
                marker.setPopupContent(editPopupHtml(marker));
                scheduleSave();
                // Defer closing so the popup stays attached while Leaflet finishes
                // handling this click; otherwise the map fires a click and drops a
                // stray pointer at the cursor.
                setTimeout(function () { marker.closePopup(); }, 0);
            }
            if (saveBtn) { saveBtn.addEventListener('click', commit); }
            if (inputEl) {
                inputEl.addEventListener('keydown', function (ev) {
                    if (ev.key === 'Enter') { ev.preventDefault(); commit(); }
                });
                setTimeout(function () { inputEl.focus(); }, 0);
            }
            if (removeBtn) {
                removeBtn.addEventListener('click', function () {
                    markerList = markerList.filter(function (m) { return m !== marker; });
                    scheduleSave();
                    setTimeout(function () { map.removeLayer(marker); }, 0);
                });
            }
        });
    }

    function addMarker(lat, lng, label, itemId) {
        var m = L.marker([lat, lng], { icon: defaultPin, draggable: editing }).addTo(map);
        m._womgoLabel = label || '';
        m._pointItemId = itemId || '';
        if (editing) {
            m.on('dragend', scheduleSave);
            bindEditPopup(m);
        } else {
            var linkable = m._pointItemId && itemRow(m._pointItemId);
            if ((m._womgoLabel && m._womgoLabel.trim() !== '') || linkable) {
                m.bindPopup(viewPopupHtml(m._womgoLabel, m._pointItemId, linkable));
            }
        }
        markerList.push(m);
        return m;
    }

    function ensureMap() {
        if (map) {
            return;
        }
        map = L.map(view);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors'
        }).addTo(map);
        points.forEach(function (p) {
            if (!p || typeof p.lat !== 'number' || typeof p.lng !== 'number') {
                return;
            }
            addMarker(p.lat, p.lng, typeof p.label === 'string' ? p.label : '', typeof p.item_id === 'string' ? p.item_id : '');
        });
        map.on('popupopen', function (e) {
            var node = e.popup.getElement();
            if (!node) { return; }
            var link = node.querySelector('.trip-map-view-popup-link');
            if (link) {
                link.addEventListener('click', function () {
                    openItineraryItem(link.getAttribute('data-item-id'));
                });
            }
        });
        if (markerList.length > 0) {
            var group = L.featureGroup(markerList);
            map.fitBounds(group.getBounds().pad(0.3));
            if (markerList.length === 1) {
                map.setView(markerList[0].getLatLng(), 13);
            }
        } else {
            map.setView([20, 0], 2);
        }
        setupLongPress();
        if (canEdit) {
            setupEditorControls();
        }
        updateCount();
    }

    // Press-and-hold on the map (in edit mode) drops a new pointer. Using pointer
    // events covers both mouse and touch; a plain click no longer adds pointers.
    function setupLongPress() {
        var LONG_PRESS_MS = 500;
        var MOVE_TOLERANCE = 10; // px before the press is treated as a pan/scroll
        var timer = null;
        var start = null;

        function cancel() {
            if (timer) { clearTimeout(timer); timer = null; }
            start = null;
        }

        view.addEventListener('pointerdown', function (ev) {
            if (!editing) { return; }
            if (ev.pointerType === 'mouse' && ev.button !== 0) { return; }
            if (ev.target && ev.target.closest
                && (ev.target.closest('.leaflet-marker-icon') || ev.target.closest('.leaflet-popup'))) {
                return;
            }
            cancel();
            start = { x: ev.clientX, y: ev.clientY, ev: ev };
            timer = setTimeout(function () {
                timer = null;
                if (!start) { return; }
                var latlng = map.mouseEventToLatLng(start.ev);
                start = null;
                var m = addMarker(latlng.lat, latlng.lng, '', '');
                scheduleSave();
                m.openPopup();
            }, LONG_PRESS_MS);
        });
        view.addEventListener('pointermove', function (ev) {
            if (!start) { return; }
            var dx = ev.clientX - start.x;
            var dy = ev.clientY - start.y;
            if (dx * dx + dy * dy > MOVE_TOLERANCE * MOVE_TOLERANCE) { cancel(); }
        });
        view.addEventListener('pointerup', cancel);
        view.addEventListener('pointercancel', cancel);
        view.addEventListener('pointerleave', cancel);
    }

    function highlightItem(itemId) {
        var target = null;
        markerList.forEach(function (m) {
            var isMatch = itemId && m._pointItemId === itemId;
            m.setIcon(isMatch ? redPin : defaultPin);
            if (isMatch) {
                target = m;
                if (m.setZIndexOffset) { m.setZIndexOffset(1000); }
            } else if (m.setZIndexOffset) {
                m.setZIndexOffset(0);
            }
        });
        if (target) {
            map.setView(target.getLatLng(), 15);
            target.openPopup();
        }
    }

    var editorControlsReady = false;
    function setupEditorControls() {
        if (editorControlsReady) { return; }
        editorControlsReady = true;
        var searchInput = document.getElementById('tripMapSearch');
        var searchBtn = document.getElementById('tripMapSearchBtn');
        var resultsEl = document.getElementById('tripMapResults');
        var searchSeq = 0;

        function hideResults() {
            if (resultsEl) { resultsEl.hidden = true; resultsEl.innerHTML = ''; }
        }
        function renderResults(list) {
            if (!resultsEl) { return; }
            resultsEl.innerHTML = '';
            if (!list.length) {
                var li = document.createElement('li');
                li.className = 'trip-edit-map-search-empty';
                li.textContent = T.no_places;
                resultsEl.appendChild(li);
                resultsEl.hidden = false;
                return;
            }
            list.forEach(function (place) {
                var li = document.createElement('li');
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'trip-edit-map-search-result';
                b.textContent = place.display_name;
                b.addEventListener('click', function () {
                    var lat = parseFloat(place.lat);
                    var lng = parseFloat(place.lon);
                    if (isNaN(lat) || isNaN(lng)) { return; }
                    var label = (place.display_name || '').split(',')[0].trim().slice(0, 120);
                    var m = addMarker(lat, lng, label, '');
                    scheduleSave();
                    map.setView([lat, lng], 14);
                    m.openPopup();
                    hideResults();
                    if (searchInput) { searchInput.value = ''; }
                });
                li.appendChild(b);
                resultsEl.appendChild(li);
            });
            resultsEl.hidden = false;
        }
        function runSearch() {
            if (!searchInput) { return; }
            var q = searchInput.value.trim();
            if (q === '') { hideResults(); return; }
            var seq = ++searchSeq;
            var url = 'https://nominatim.openstreetmap.org/search?format=json&limit=6&addressdetails=0&q=' + encodeURIComponent(q);
            fetch(url, { headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : []; })
                .then(function (data) {
                    if (seq !== searchSeq) { return; }
                    renderResults(Array.isArray(data) ? data : []);
                })
                .catch(function () {
                    if (seq !== searchSeq) { return; }
                    hideResults();
                });
        }
        if (searchBtn) { searchBtn.addEventListener('click', runSearch); }
        if (searchInput) {
            searchInput.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter') { ev.preventDefault(); runSearch(); }
            });
        }
        document.addEventListener('click', function (e) {
            if (resultsEl && !resultsEl.hidden) {
                var within = e.target.closest && e.target.closest('.trip-edit-map-search');
                if (!within) { hideResults(); }
            }
        });
    }

    function openDlg(highlightId) {
        if (typeof dlg.showModal === 'function') {
            dlg.showModal();
        } else {
            dlg.setAttribute('open', '');
        }
        ensureMap();
        if (editing) {
            setMode(false);
        }
        setTimeout(function () {
            if (map) {
                map.invalidateSize();
                highlightItem(highlightId || null);
            }
        }, 150);
    }
    function closeDlg() {
        if (typeof dlg.close === 'function') {
            dlg.close();
        } else {
            dlg.removeAttribute('open');
        }
    }

    function rebuildMarkers() {
        if (!map) { return; }
        var data = markerList.map(function (m) {
            var ll = m.getLatLng();
            return { lat: ll.lat, lng: ll.lng, label: m._womgoLabel || '', item_id: m._pointItemId || '' };
        });
        markerList.forEach(function (m) { map.removeLayer(m); });
        markerList = [];
        data.forEach(function (p) { addMarker(p.lat, p.lng, p.label, p.item_id); });
    }

    var editToggle = document.getElementById('tripMapEditToggle');
    var searchWrap = document.getElementById('tripMapSearchWrap');
    var editHints = document.getElementById('tripMapEditHints');

    function setMode(edit) {
        editing = edit;
        rebuildMarkers();
        if (searchWrap) { searchWrap.hidden = !edit; }
        if (editHints) { editHints.hidden = !edit; }
        if (editToggle) {
            editToggle.setAttribute('aria-pressed', edit ? 'true' : 'false');
            editToggle.setAttribute('aria-label', edit ? T.done_editing : T.edit_map);
            editToggle.setAttribute('title', edit ? T.done_editing : T.edit_map);
            editToggle.classList.toggle('is-active', edit);
        }
        if (map) { setTimeout(function () { map.invalidateSize(); }, 50); }
        updateCount();
    }

    if (editToggle) {
        editToggle.addEventListener('click', function () { setMode(!editing); });
    }

    btn.addEventListener('click', function () { openDlg(); });
    document.querySelectorAll('.itinerary-item-map-btn').forEach(function (b) {
        b.addEventListener('click', function () {
            openDlg(b.getAttribute('data-item-id'));
        });
    });
    if (closeBtn) {
        closeBtn.addEventListener('click', closeDlg);
    }
    dlg.addEventListener('click', function (e) {
        if (e.target === dlg) {
            closeDlg();
        }
    });
    dlg.addEventListener('cancel', function (e) {
        e.preventDefault();
        closeDlg();
    });

    if (window.location.hash === '#map') {
        openDlg();
    }
})();
</script>
<?php }
womgo_layout_end(['scripts' => $scripts]);
