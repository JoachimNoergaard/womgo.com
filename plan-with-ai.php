<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/trips.php';

$pdo = womgo_pdo();
$user = womgo_current_user_row($pdo);

$tripIdParam = womgo_parse_uuid_param($_GET['trip'] ?? '');
$trip = $tripIdParam !== null ? womgo_get_trip($pdo, $tripIdParam) : null;

$baseUrl = womgo_public_base_url();
$tripUrl = $trip !== null ? $baseUrl . '/trip.php?id=' . rawurlencode($trip['id']) : '';
$formatUrl = $baseUrl . '/itinerary-format.php';
$importHref = 'import-itinerary.php' . ($trip !== null ? '?trip=' . rawurlencode($trip['id']) : '');
if ($trip !== null) {
    $backHref = 'trip.php?id=' . rawurlencode($trip['id']);
} else {
    $qBack = array_filter([
        'dest' => trim((string) ($_GET['dest'] ?? '')),
        'start' => trim((string) ($_GET['start'] ?? '')),
        'end' => trim((string) ($_GET['end'] ?? '')),
        'duration' => trim((string) ($_GET['duration'] ?? '')),
        'desc' => trim((string) ($_GET['desc'] ?? '')),
    ], static fn ($v) => $v !== '');
    $backHref = $qBack !== [] ? 'plan-trip-ai.php?' . http_build_query($qBack) : 'index.php';
}

$tripName = $trip !== null ? (string) $trip['name'] : '';
$tripDest = $trip !== null ? trim((string) ($trip['destination'] ?? '')) : '';
$tripStart = $trip !== null ? (string) ($trip['start_date'] ?? '') : '';
$tripEnd = $trip !== null ? (string) ($trip['end_date'] ?? '') : '';

// The "plan a trip with AI" questionnaire seeds the prompt with a destination,
// optional dates / free-text duration and a description. These can arrive both
// when no trip exists yet and alongside a freshly created trip (?trip=...).
$qDest = trim((string) ($_GET['dest'] ?? ''));
$qStart = trim((string) ($_GET['start'] ?? ''));
$qEnd = trim((string) ($_GET['end'] ?? ''));
$qDuration = trim((string) ($_GET['duration'] ?? ''));
$qDesc = trim((string) ($_GET['desc'] ?? ''));

// Build a suggested, editable prompt the traveller can paste into any AI assistant.
$lines = [];
$lines[] = womgo_t('planai.prompt_intro');
$lines[] = '';
// Show the trip name only for the "plan with AI from an existing trip" flow;
// the questionnaire flow uses an explicit destination line instead.
if ($tripName !== '' && $qDest === '') {
    $intro = womgo_t('planai.prompt_trip', ['name' => $tripName]);
    if ($tripDest !== '') {
        $intro .= ' (' . $tripDest . ')';
    }
    $lines[] = $intro;
}
if ($qDest !== '') {
    $lines[] = womgo_t('planai.prompt_destination', ['dest' => $qDest]);
}
if ($tripStart !== '') {
    $dates = $tripStart . ($tripEnd !== '' ? ' ' . womgo_t('planai.prompt_dates_to') . ' ' . $tripEnd : '');
    $lines[] = womgo_t('planai.prompt_dates', ['dates' => $dates]);
} elseif ($qStart !== '') {
    $dates = $qStart . ($qEnd !== '' ? ' ' . womgo_t('planai.prompt_dates_to') . ' ' . $qEnd : '');
    $lines[] = womgo_t('planai.prompt_dates', ['dates' => $dates]);
} elseif ($qDuration !== '') {
    $lines[] = womgo_t('planai.prompt_duration', ['duration' => $qDuration]);
}
if ($qDesc !== '') {
    $lines[] = womgo_t('planai.prompt_desc', ['desc' => $qDesc]);
}
if ($tripUrl !== '') {
    $lines[] = womgo_t('planai.prompt_trip_page', ['url' => $tripUrl]);
}
$lines[] = '';
$lines[] = womgo_t('planai.prompt_please_suggest');
$lines[] = womgo_t('planai.prompt_things');
$lines[] = womgo_t('planai.prompt_sleep');
$lines[] = womgo_t('planai.prompt_eat');
$lines[] = '';
$lines[] = womgo_t('planai.prompt_json');
$lines[] = $formatUrl;
$lines[] = '';
$lines[] = womgo_t('planai.prompt_language');
$lines[] = womgo_t('planai.prompt_only_json');

$prompt = implode("\n", $lines);

womgo_layout_start([
    'title' => womgo_t('planai.title'),
    'brandWordmark' => true,
]);
?>
<div class="page-header-row page-header-row--back-first">
    <a class="page-header-back" href="<?php echo womgo_h($backHref); ?>" aria-label="<?php echo womgo_te('common.back'); ?>">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m15 18-6-6 6-6"/>
        </svg>
    </a>
    <div>
        <h1 class="page-title"><?php echo womgo_te('trip.plan_with_ai'); ?></h1>
        <p class="page-subtitle">
            <?php echo womgo_t('planai.subtitle'); ?>
        </p>
    </div>
</div>

<div class="card card-lg">
    <ol class="plan-ai-steps">
        <li><?php echo womgo_te('planai.step1'); ?></li>
        <li><?php echo womgo_te('planai.step2'); ?></li>
        <li><?php echo womgo_t('planai.step3', ['link' => '<a href="' . womgo_h($importHref) . '">' . womgo_te('planai.step3_link') . '</a>']); ?></li>
    </ol>

    <div class="field" style="margin-top:1.25rem">
        <label for="aiPrompt"><?php echo womgo_te('planai.suggested_prompt'); ?></label>
        <textarea id="aiPrompt" rows="15" spellcheck="false"
                  style="width:100%;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:0.9rem"><?php echo womgo_h($prompt); ?></textarea>
    </div>
    <div class="btn-row" style="margin-top:0.75rem">
        <button type="button" class="btn" id="aiPromptCopy"><?php echo womgo_te('planai.copy_prompt'); ?></button>
        <a class="btn secondary" href="<?php echo womgo_h($importHref); ?>"><?php echo womgo_te('planai.go_to_import'); ?></a>
    </div>
    <p class="hint" style="margin:1rem 0 0">
        <?php echo womgo_t('planai.hint', ['link' => '<a href="' . womgo_h($formatUrl) . '" target="_blank" rel="noopener">' . womgo_te('planai.hint_link') . '</a>']); ?>
    </p>
</div>

<script>
(function () {
    var btn = document.getElementById('aiPromptCopy');
    var ta = document.getElementById('aiPrompt');
    if (!btn || !ta) { return; }
    btn.addEventListener('click', function () {
        var done = function () {
            var orig = btn.getAttribute('data-label') || btn.textContent;
            btn.setAttribute('data-label', orig);
            btn.textContent = <?php echo json_encode(womgo_t('planai.copied'), JSON_UNESCAPED_UNICODE); ?>;
            setTimeout(function () { btn.textContent = btn.getAttribute('data-label'); }, 1500);
        };
        ta.focus();
        ta.select();
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(ta.value).then(done, function () {
                try { document.execCommand('copy'); done(); } catch (e) {}
            });
        } else {
            try { document.execCommand('copy'); done(); } catch (e) {}
        }
    });
})();
</script>
<?php
womgo_layout_end();
