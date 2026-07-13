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
$lines[] = 'Return a JSON object with an "items" array. Each item is a JSON object using the fields below:';
$lines[] = ' ';
$lines[] = 'Fields:';
$lines[] = 'title            (required) Short name of the item.';
$lines[] = 'type             One of: transport, accommodation, restaurant, activity, other. Defaults to "activity".';
$lines[] = 'date             Day of the item as YYYY-MM-DD.';
$lines[] = 'time             Start time as HH:MM (24-hour).';
$lines[] = 'end_date         Check-out date for "accommodation" items (YYYY-MM-DD).';
$lines[] = 'duration_minutes Length in minutes (ignored for accommodation).';
$lines[] = 'transport_mode   Required when type is "transport". One of: ' . implode(', ', womgo_transport_modes()) . '.';
$lines[] = 'flight_number    For flights, e.g. DE6632.';
$lines[] = 'location         Address or place name.';
$lines[] = 'notes            Free-text notes.';
$lines[] = 'price_amount     Optional price as a number, e.g. 49.50.';
$lines[] = 'price_currency   Optional ISO currency code when price_amount is set. One of: ' . implode(', ', womgo_price_currencies()) . '.';
$lines[] = ' ';
$lines[] = 'Rules';
$lines[] = '- Use only the allowed "type" and "transport_mode" values listed above.';
$lines[] = '- Dates must be ISO format YYYY-MM-DD; times must be 24-hour HH:MM.';
$lines[] = '- Use "restaurant" for places to eat and drink, "accommodation" for places to sleep, and "activity" for things to do.';
$lines[] = '- Return ONLY the JSON (no commentary, no Markdown code fences) so it can be pasted straight into the womgo import box.';
$lines[] = '';
$lines[] = womgo_t('planai.prompt_language');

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
    <div class="btn-row plan-ai-prompt-actions" style="margin-top:0.75rem">
        <button type="button" class="btn" id="aiPromptOpen"
                aria-haspopup="dialog" aria-controls="aiPromptDialog"><?php echo womgo_te('planai.prompt_btn'); ?></button>
        <a class="btn secondary" href="<?php echo womgo_h($importHref); ?>"><?php echo womgo_te('planai.go_to_import'); ?></a>
    </div>
    <p class="hint" style="margin:1rem 0 0">
        <?php echo womgo_t('planai.hint', ['link' => '<a href="' . womgo_h($formatUrl) . '" target="_blank" rel="noopener">' . womgo_te('planai.hint_link') . '</a>']); ?>
    </p>
</div>

<dialog class="plan-ai-prompt-dialog" id="aiPromptDialog" aria-labelledby="aiPromptDialogTitle">
    <div class="plan-ai-prompt-dialog__inner">
        <div class="plan-ai-prompt-dialog__head">
            <h2 id="aiPromptDialogTitle" class="plan-ai-prompt-dialog__title"><?php echo womgo_te('planai.prompt_dialog_title'); ?></h2>
            <button type="button" class="plan-ai-prompt-dialog__close" id="aiPromptDialogClose" aria-label="<?php echo womgo_te('common.close'); ?>">&times;</button>
        </div>
        <p class="hint plan-ai-prompt-dialog__hint"><?php echo womgo_te('planai.prompt_dialog_hint'); ?></p>
        <div class="plan-ai-prompt-dialog__actions">
            <button type="button" class="btn" id="aiPromptDialogCopy"><?php echo womgo_te('planai.copy_prompt'); ?></button>
            <button type="button" class="btn secondary" id="aiPromptDialogChatGpt"><?php echo womgo_te('planai.open_chatgpt'); ?></button>
            <button type="button" class="btn secondary" id="aiPromptDialogGemini"><?php echo womgo_te('planai.copy_open_gemini'); ?></button>
        </div>
    </div>
</dialog>

<script>
(function () {
    var ta = document.getElementById('aiPrompt');
    var openBtn = document.getElementById('aiPromptOpen');
    var dialog = document.getElementById('aiPromptDialog');
    var closeBtn = document.getElementById('aiPromptDialogClose');
    var copyBtn = document.getElementById('aiPromptDialogCopy');
    var chatGptBtn = document.getElementById('aiPromptDialogChatGpt');
    var geminiBtn = document.getElementById('aiPromptDialogGemini');
    if (!ta || !dialog) { return; }

    function promptText() {
        return ta.value;
    }

    function openDialog() {
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
        }
    }

    function closeDialog() {
        if (typeof dialog.close === 'function') {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
        }
    }

    function openExternal(url) {
        // A synthesized anchor click is more reliable than window.open on
        // mobile, where the popup form is often blocked. Append it to the
        // dialog so it isn't inert while the modal is open.
        var a = document.createElement('a');
        a.href = url;
        a.target = '_blank';
        a.rel = 'noopener noreferrer';
        dialog.appendChild(a);
        a.click();
        a.remove();
    }

    function openChatGpt() {
        openExternal('https://chatgpt.com/?q=' + encodeURIComponent(promptText()));
    }

    function legacyCopy() {
        ta.focus();
        ta.select();
        try { document.execCommand('copy'); } catch (e) {}
    }

    function copyPrompt() {
        // Prefer the async Clipboard API without moving focus, so it doesn't
        // pop the on-screen keyboard or steal the tap that opens Gemini.
        if (navigator.clipboard && navigator.clipboard.writeText) {
            return navigator.clipboard.writeText(promptText()).catch(function () {
                legacyCopy();
            });
        }
        legacyCopy();
        return Promise.resolve();
    }

    function flashCopied(btn) {
        if (!btn) { return; }
        if (!btn.getAttribute('data-label')) {
            btn.setAttribute('data-label', btn.textContent);
        }
        btn.textContent = <?php echo json_encode(womgo_t('planai.copied'), JSON_UNESCAPED_UNICODE); ?>;
        setTimeout(function () { btn.textContent = btn.getAttribute('data-label'); }, 1500);
    }

    var GEMINI_URL = 'https://gemini.google.com/';

    function isAndroid() {
        return /Android/i.test(navigator.userAgent);
    }

    function openGemini() {
        // Leave the in-app/PWA webview: assign the top window so mobile opens
        // the system browser (or the Gemini app via universal link / intent).
        closeDialog();
        legacyCopy();

        if (isAndroid()) {
            var fallback = encodeURIComponent(GEMINI_URL);
            window.location.href =
                'intent://gemini.google.com/#Intent;'
                + 'scheme=https;'
                + 'action=android.intent.action.VIEW;'
                + 'category=android.intent.category.BROWSABLE;'
                + 'S.browser_fallback_url=' + fallback + ';'
                + 'end';
            return;
        }

        window.location.href = GEMINI_URL;
    }

    if (openBtn) {
        openBtn.addEventListener('click', openDialog);
    }

    if (closeBtn) {
        closeBtn.addEventListener('click', closeDialog);
    }

    dialog.addEventListener('cancel', function (e) {
        e.preventDefault();
        closeDialog();
    });

    function closeDialogSoon() {
        setTimeout(closeDialog, 500);
    }

    if (copyBtn) {
        copyBtn.addEventListener('click', function () {
            copyPrompt().then(function () { flashCopied(copyBtn); });
            closeDialogSoon();
        });
    }

    if (chatGptBtn) {
        chatGptBtn.addEventListener('click', function () {
            openChatGpt();
            closeDialogSoon();
        });
    }

    if (geminiBtn) {
        geminiBtn.addEventListener('click', function () {
            openGemini();
            closeDialogSoon();
        });
    }
})();
</script>
<?php
womgo_layout_end();
