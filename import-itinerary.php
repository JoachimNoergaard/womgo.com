<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);

$tripIdParam = womgo_parse_uuid_param($_GET['trip'] ?? '');
$trip = $tripIdParam !== null ? womgo_get_trip($pdo, $tripIdParam) : null;
$canImport = $trip !== null && $user !== null && womgo_user_can_edit_trip($pdo, $trip['id'], $user['id']);

$selfHref = 'import-itinerary.php' . ($trip !== null ? '?trip=' . rawurlencode($trip['id']) : '');

/**
 * Parse and validate an import payload (a JSON array of items, or an object
 * with an `items` array). Returns a structured result so the page can show a
 * preview and import only the rows that are valid.
 *
 * @return array{error:?string,rows:list<array{ok:bool,error:?string,raw:mixed,data:array<string,mixed>}>}
 */
function womgo_import_parse(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return ['error' => womgo_t('import.err_empty'), 'rows' => []];
    }
    try {
        $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        return ['error' => womgo_t('import.err_json', ['error' => $e->getMessage()]), 'rows' => []];
    }
    if (is_array($decoded) && isset($decoded['items']) && is_array($decoded['items'])) {
        $decoded = $decoded['items'];
    }
    if (!is_array($decoded) || $decoded === [] || array_keys($decoded) !== range(0, count($decoded) - 1)) {
        return ['error' => womgo_t('import.err_expected_array'), 'rows' => []];
    }
    if (count($decoded) > 200) {
        return ['error' => womgo_t('import.err_too_many'), 'rows' => []];
    }

    $rows = [];
    foreach ($decoded as $entry) {
        $rows[] = womgo_import_normalize_entry($entry);
    }

    return ['error' => null, 'rows' => $rows];
}

/**
 * @param mixed $entry
 * @return array{ok:bool,error:?string,raw:mixed,data:array<string,mixed>}
 */
function womgo_import_normalize_entry($entry): array
{
    $fail = static function (string $msg) use ($entry): array {
        return ['ok' => false, 'error' => $msg, 'raw' => $entry, 'data' => []];
    };
    if (!is_array($entry)) {
        return $fail(womgo_t('import.err_each_object'));
    }

    $title = trim((string) ($entry['title'] ?? ''));
    if ($title === '') {
        return $fail(womgo_t('import.err_missing_title'));
    }

    $type = womgo_normalize_item_type((string) ($entry['type'] ?? 'activity'));
    if ($type === null) {
        return $fail(womgo_t('import.err_invalid_type', ['allowed' => implode(', ', womgo_item_types())]));
    }

    $date = null;
    if (($entry['date'] ?? '') !== '') {
        $date = womgo_parse_date_input((string) $entry['date']);
        if ($date === null) {
            return $fail(womgo_t('import.err_invalid_date'));
        }
    }

    $time = null;
    if (($entry['time'] ?? '') !== '') {
        $time = womgo_parse_time_input((string) $entry['time']);
        if ($time === null) {
            return $fail(womgo_t('import.err_invalid_time'));
        }
    }

    $endDate = null;
    if ($type === 'accommodation') {
        if (($entry['end_date'] ?? '') !== '') {
            $endDate = womgo_parse_date_input((string) $entry['end_date']);
            if ($endDate === null) {
                return $fail(womgo_t('import.err_invalid_end_date'));
            }
        } elseif ($date !== null) {
            $endDate = womgo_date_add_days($date, 1);
        }
        if ($date !== null && $endDate !== null && $endDate < $date) {
            return $fail(womgo_t('import.err_end_before'));
        }
    }

    $transportMode = null;
    $flightNumber = null;
    if ($type === 'transport') {
        $transportMode = womgo_normalize_transport_mode((string) ($entry['transport_mode'] ?? ''));
        if ($transportMode === null) {
            return $fail(womgo_t('import.err_transport_mode', ['allowed' => implode(', ', womgo_transport_modes())]));
        }
        if ($transportMode === 'flight' && ($entry['flight_number'] ?? '') !== '') {
            $flightNumber = womgo_normalize_flight_number((string) $entry['flight_number']);
            if ($flightNumber === null) {
                return $fail(womgo_t('import.err_flight_number'));
            }
        }
    }

    $duration = null;
    if ($type !== 'accommodation' && ($entry['duration_minutes'] ?? null) !== null && $entry['duration_minutes'] !== '') {
        if (!is_numeric($entry['duration_minutes'])) {
            return $fail(womgo_t('import.err_duration_number'));
        }
        $duration = (int) $entry['duration_minutes'];
        if ($duration < 0 || $duration > (999 * 60 + 59)) {
            return $fail(womgo_t('import.err_duration_range'));
        }
    }

    $location = trim((string) ($entry['location'] ?? ''));
    $notes = trim((string) ($entry['notes'] ?? ''));
    $priceParsed = womgo_parse_item_price_input(
        (string) ($entry['price_amount'] ?? ''),
        (string) ($entry['price_currency'] ?? '')
    );
    if ($priceParsed['error'] !== '') {
        return $fail($priceParsed['error']);
    }

    return [
        'ok' => true,
        'error' => null,
        'raw' => $entry,
        'data' => [
            'date' => $date,
            'end_date' => $endDate,
            'time' => $time,
            'duration' => $duration,
            'type' => $type,
            'transport_mode' => $transportMode,
            'flight_number' => $flightNumber,
            'title' => $title,
            'location' => $location,
            'notes' => $notes,
            'price_amount' => $priceParsed['amount'],
            'price_currency' => $priceParsed['currency'],
        ],
    ];
}

/**
 * Insert the valid rows into a trip's itinerary. Returns how many were added.
 *
 * @param list<array{ok:bool,error:?string,raw:mixed,data:array<string,mixed>}> $rows
 */
function womgo_import_insert_rows(PDO $pdo, string $tripId, array $rows): int
{
    $maxSt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), -1) + 1 AS next_sort FROM trip_items WHERE trip_id = ?');
    $maxSt->execute([$tripId]);
    $nextSort = (int) ($maxSt->fetchColumn() ?: 0);

    $ins = $pdo->prepare(
        'INSERT INTO trip_items (id, trip_id, item_date, item_end_date, item_time, duration_minutes, item_type, transport_mode, flight_number, title, location, rating, notes, in_google_wallet, sort_order)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?)'
    );
    $count = 0;
    foreach ($rows as $row) {
        if (!($row['ok'] ?? false)) {
            continue;
        }
        $d = $row['data'];
        $itemId = womgo_uuid_v4();
        $ins->execute([
            $itemId,
            $tripId,
            $d['date'],
            $d['end_date'],
            $d['time'],
            $d['duration'],
            $d['type'],
            $d['transport_mode'],
            $d['flight_number'],
            mb_substr((string) $d['title'], 0, 200),
            mb_substr((string) $d['location'], 0, 200),
            null,
            $d['notes'] === '' ? null : $d['notes'],
            $nextSort,
        ]);
        womgo_set_trip_item_price(
            $pdo,
            $itemId,
            $tripId,
            $d['price_amount'] ?? null,
            $d['price_currency'] ?? null
        );
        $nextSort++;
        $count++;
    }
    return $count;
}

$payload = '';
$parse = null;
$importedCount = 0;

if ($canImport && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['import_action'] ?? 'preview');
    $payload = (string) ($_POST['payload'] ?? '');
    $parse = womgo_import_parse($payload);

    // Add a single suggestion (used by the per-item "Add" buttons). Responds
    // with JSON so the preview page can update in place without a reload.
    if ($action === 'import_one') {
        header('Content-Type: application/json; charset=utf-8');
        if ($parse['error'] !== null) {
            echo json_encode(['ok' => false, 'error' => $parse['error']]);
            exit;
        }
        $idx = (int) ($_POST['item_index'] ?? -1);
        $rows = $parse['rows'];
        if (!isset($rows[$idx])) {
            echo json_encode(['ok' => false, 'error' => womgo_t('import.err_item_unavailable')]);
            exit;
        }
        if (!$rows[$idx]['ok']) {
            echo json_encode(['ok' => false, 'error' => (string) $rows[$idx]['error']]);
            exit;
        }
        $added = womgo_import_insert_rows($pdo, $trip['id'], [$rows[$idx]]);
        echo json_encode(['ok' => true, 'imported' => $added]);
        exit;
    }

    if ($action === 'import' && $parse['error'] === null) {
        $importedCount = womgo_import_insert_rows($pdo, $trip['id'], $parse['rows']);
        header('Location: trip.php?id=' . rawurlencode($trip['id']) . '&imported=' . $importedCount, true, 303);
        exit;
    }
}

$exampleJson = <<<'JSON'
[
  {
    "type": "transport",
    "transport_mode": "flight",
    "flight_number": "DE6632",
    "title": "Flight to Lisbon",
    "date": "2026-07-01",
    "time": "09:40",
    "duration_minutes": 165,
    "location": "Copenhagen Airport (CPH)",
    "notes": "Seats 14A/14B. Boarding 09:00."
  },
  {
    "type": "accommodation",
    "title": "Hotel Bairro Alto",
    "date": "2026-07-01",
    "end_date": "2026-07-04",
    "location": "Praça Luís de Camões 2, Lisbon"
  },
  {
    "type": "restaurant",
    "title": "Dinner at Time Out Market",
    "date": "2026-07-01",
    "time": "19:30"
  },
  {
    "type": "activity",
    "title": "Tram 28 sightseeing",
    "date": "2026-07-02",
    "time": "10:00",
    "duration_minutes": 90
  }
]
JSON;

womgo_layout_start([
    'title' => womgo_t('import.title'),
    'brandWordmark' => true,
]);
?>
<div class="page-header-row page-header-row--back-first">
    <a class="page-header-back" href="<?php echo $trip !== null ? 'trip.php?id=' . womgo_h(rawurlencode($trip['id'])) : 'index.php'; ?>" aria-label="<?php echo womgo_te('common.back'); ?>">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m15 18-6-6 6-6"/>
        </svg>
    </a>
    <div>
        <h1 class="page-title"><?php echo womgo_te('import.heading'); ?></h1>
        <p class="page-subtitle">
            <?php if ($trip !== null) { ?>
                <?php echo womgo_t('import.subtitle_trip', ['name' => '<strong>' . womgo_h($trip['name']) . '</strong>']); ?>
            <?php } else { ?>
                <?php echo womgo_te('import.subtitle_notrip'); ?>
            <?php } ?>
        </p>
    </div>
</div>

<?php if ($canImport) { ?>
<div class="card card-lg">
    <?php if ($parse !== null && $parse['error'] !== null) {
        womgo_flash('err', $parse['error']);
    } ?>
    <form method="post" action="<?php echo womgo_h($selfHref); ?>">
        <input type="hidden" name="import_action" value="preview">
        <div class="field">
            <label for="payload"><?php echo womgo_te('import.data_label'); ?></label>
            <textarea id="payload" name="payload" rows="12" spellcheck="false"
                      style="width:100%;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:0.9rem"
                      placeholder="<?php echo womgo_te('import.payload_ph'); ?>"><?php echo womgo_h($payload); ?></textarea>
        </div>
        <div class="btn-row" style="margin-top:0.75rem">
            <button type="submit" class="btn"><?php echo womgo_te('import.preview_btn'); ?></button>
            <a class="btn secondary" href="trip.php?id=<?php echo womgo_h(rawurlencode($trip['id'])); ?>"><?php echo womgo_te('common.cancel'); ?></a>
        </div>
    </form>

    <?php if ($parse !== null && $parse['error'] === null) {
        $validCount = 0;
        foreach ($parse['rows'] as $r) {
            if ($r['ok']) {
                $validCount++;
            }
        }
        ?>
    <div class="import-preview" style="margin-top:1.5rem" id="importPreview"
         data-self-href="<?php echo womgo_h($selfHref); ?>">
        <h2 class="section-title" style="margin:0 0 0.5rem"><?php echo womgo_te('import.preview_title'); ?></h2>
        <p class="hint" style="margin:0 0 0.75rem"><?php echo womgo_te('import.ready_summary', ['valid' => (int) $validCount, 'total' => count($parse['rows'])]); ?></p>
        <textarea id="importPayload" hidden><?php echo womgo_h($payload); ?></textarea>
        <ul class="import-preview-list">
            <?php foreach ($parse['rows'] as $i => $r) { ?>
            <li class="import-preview-item<?php echo $r['ok'] ? '' : ' import-preview-item--bad'; ?>">
                <?php if ($r['ok']) {
                    $d = $r['data'];
                    $meta = [];
                    if ($d['date'] !== null) { $meta[] = womgo_h((string) $d['date']) . ($d['time'] !== null ? ' ' . womgo_h(substr((string) $d['time'], 0, 5)) : ''); }
                    $meta[] = womgo_h((string) $d['type']);
                    if ($d['location'] !== '') { $meta[] = womgo_h((string) $d['location']); }
                    ?>
                    <div class="import-preview-main">
                        <strong><?php echo womgo_h((string) $d['title']); ?></strong>
                        <span class="muted"><?php echo implode(' · ', $meta); ?></span>
                    </div>
                    <button type="button" class="import-add-one" data-index="<?php echo (int) $i; ?>"><?php echo womgo_te('import.add'); ?></button>
                <?php } else { ?>
                    <div class="import-preview-main">
                        <strong><?php echo womgo_te('import.item_skipped', ['n' => (int) $i + 1]); ?></strong>
                        <span class="import-preview-error"><?php echo womgo_h((string) $r['error']); ?></span>
                    </div>
                <?php } ?>
            </li>
            <?php } ?>
        </ul>
        <?php if ($validCount > 0) { ?>
        <form method="post" action="<?php echo womgo_h($selfHref); ?>" style="margin-top:1rem">
            <input type="hidden" name="import_action" value="import">
            <input type="hidden" name="payload" value="<?php echo womgo_h($payload); ?>">
            <button type="submit" class="btn"><?php echo womgo_te('import.import_all', ['n' => (int) $validCount]); ?></button>
        </form>
        <?php } ?>
    </div>
    <script>
    (function () {
        var preview = document.getElementById('importPreview');
        var payloadEl = document.getElementById('importPayload');
        if (!preview || !payloadEl) { return; }
        var selfHref = preview.getAttribute('data-self-href') || window.location.href;

        preview.querySelectorAll('.import-add-one').forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (btn.disabled) { return; }
                btn.disabled = true;
                var orig = btn.textContent;
                btn.textContent = <?php echo json_encode(womgo_t('import.adding'), JSON_UNESCAPED_UNICODE); ?>;

                var body = new FormData();
                body.append('import_action', 'import_one');
                body.append('payload', payloadEl.value);
                body.append('item_index', btn.getAttribute('data-index') || '');

                fetch(selfHref, {
                    method: 'POST',
                    body: body,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin'
                }).then(function (res) {
                    return res.json();
                }).then(function (data) {
                    if (data && data.ok) {
                        btn.textContent = <?php echo json_encode(womgo_t('import.added'), JSON_UNESCAPED_UNICODE); ?>;
                        btn.classList.add('is-added');
                        var li = btn.closest('.import-preview-item');
                        if (li) { li.classList.add('import-preview-item--added'); }
                    } else {
                        btn.disabled = false;
                        btn.textContent = orig;
                        window.alert((data && data.error) ? data.error : <?php echo json_encode(womgo_t('import.could_not_add'), JSON_UNESCAPED_UNICODE); ?>);
                    }
                }).catch(function () {
                    btn.disabled = false;
                    btn.textContent = orig;
                    window.alert(<?php echo json_encode(womgo_t('import.could_not_add'), JSON_UNESCAPED_UNICODE); ?>);
                });
            });
        });
    })();
    </script>
    <?php } ?>
</div>
<?php } elseif ($trip !== null && $user === null) { ?>
<div class="card card-lg">
    <p><?php echo womgo_te('import.signin_needed'); ?></p>
    <div class="btn-row" style="margin-top:0.75rem">
        <a class="btn" href="landing.php?return=<?php echo womgo_h(rawurlencode($selfHref)); ?>"><?php echo womgo_te('nav.sign_in'); ?></a>
    </div>
</div>
<?php } elseif ($trip !== null) { ?>
<div class="card card-lg">
    <p><?php echo womgo_te('import.edit_needed'); ?></p>
</div>
<?php } ?>

<details class="card card-lg import-format-details" style="margin-top:1.25rem">
    <summary class="import-format-summary">
        <span class="section-title"><?php echo womgo_te('import.data_format'); ?></span>
    </summary>
    <p class="hint" style="margin:1rem 0">
        <?php echo womgo_t('import.format_intro'); ?>
    </p>
    <?php
    $typeListHtml = '<code>' . implode('</code>, <code>', array_map('womgo_h', womgo_item_types())) . '</code>';
    $modeListHtml = '<code>' . implode('</code>, <code>', array_map('womgo_h', womgo_transport_modes())) . '</code>';
    $currencyListHtml = '<code>' . implode('</code>, <code>', array_map('womgo_h', womgo_price_currencies())) . '</code>';
    ?>
    <div class="import-fields">
        <table class="import-table">
            <thead>
                <tr><th><?php echo womgo_te('import.th_field'); ?></th><th><?php echo womgo_te('import.th_required'); ?></th><th><?php echo womgo_te('import.th_desc'); ?></th></tr>
            </thead>
            <tbody>
                <tr><td><code>title</code></td><td><?php echo womgo_te('import.req_yes'); ?></td><td><?php echo womgo_te('import.desc_title'); ?></td></tr>
                <tr><td><code>type</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_t('import.desc_type', ['list' => $typeListHtml]); ?></td></tr>
                <tr><td><code>date</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_t('import.desc_date'); ?></td></tr>
                <tr><td><code>time</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_t('import.desc_time'); ?></td></tr>
                <tr><td><code>end_date</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_t('import.desc_end_date'); ?></td></tr>
                <tr><td><code>duration_minutes</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_te('import.desc_duration'); ?></td></tr>
                <tr><td><code>transport_mode</code></td><td><?php echo womgo_te('import.req_transport'); ?></td><td><?php echo womgo_t('import.desc_transport_mode', ['list' => $modeListHtml]); ?></td></tr>
                <tr><td><code>flight_number</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_t('import.desc_flight_number'); ?></td></tr>
                <tr><td><code>location</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_te('import.desc_location'); ?></td></tr>
                <tr><td><code>notes</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_te('import.desc_notes'); ?></td></tr>
                <tr><td><code>price_amount</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_te('import.desc_price_amount'); ?></td></tr>
                <tr><td><code>price_currency</code></td><td><?php echo womgo_te('import.req_no'); ?></td><td><?php echo womgo_t('import.desc_price_currency', ['list' => $currencyListHtml]); ?></td></tr>
            </tbody>
        </table>
    </div>
    <h3 style="margin:1.25rem 0 0.5rem;font-size:1rem"><?php echo womgo_te('import.example'); ?></h3>
    <pre class="import-example"><?php echo womgo_h($exampleJson); ?></pre>
    <p class="hint" style="margin:1rem 0 0">
        <?php echo womgo_t('import.tip'); ?>
    </p>
</details>
<?php
womgo_layout_end();
