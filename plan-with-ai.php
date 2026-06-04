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
$backHref = $trip !== null ? 'trip.php?id=' . rawurlencode($trip['id']) : 'index.php';

$tripName = $trip !== null ? (string) $trip['name'] : '';
$tripDest = $trip !== null ? trim((string) ($trip['destination'] ?? '')) : '';
$tripStart = $trip !== null ? (string) ($trip['start_date'] ?? '') : '';
$tripEnd = $trip !== null ? (string) ($trip['end_date'] ?? '') : '';

// Build a suggested, editable prompt the traveller can paste into any AI assistant.
$lines = [];
$lines[] = "I'm planning a trip and I'd like your help putting together an itinerary.";
$lines[] = '';
if ($tripName !== '') {
    $intro = 'Trip: ' . $tripName;
    if ($tripDest !== '') {
        $intro .= ' (' . $tripDest . ')';
    }
    $lines[] = $intro;
}
if ($tripStart !== '') {
    $lines[] = 'Dates: ' . $tripStart . ($tripEnd !== '' ? ' to ' . $tripEnd : '');
}
if ($tripUrl !== '') {
    $lines[] = 'Trip page (open it for more details): ' . $tripUrl;
}
$lines[] = '';
$lines[] = 'Please suggest:';
$lines[] = '- Things to do (sightseeing, activities, day trips)';
$lines[] = '- Places to sleep (accommodation)';
$lines[] = '- Places to eat and drink (restaurants, cafes, bars)';
$lines[] = '';
$lines[] = 'Return your suggestions as JSON that exactly follows the import format described in this file:';
$lines[] = $formatUrl;
$lines[] = '';
$lines[] = 'Return only the JSON (no extra commentary) so I can paste it straight into womgo.';

$prompt = implode("\n", $lines);

womgo_layout_start([
    'title' => 'Let AI help you plan the trip — womgo',
    'brandWordmark' => true,
]);
?>
<div class="page-header-row page-header-row--back-first">
    <a class="page-header-back" href="<?php echo womgo_h($backHref); ?>" aria-label="Back">
        <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="m15 18-6-6 6-6"/>
        </svg>
    </a>
    <div>
        <h1 class="page-title">Let AI help you plan the trip</h1>
        <p class="page-subtitle">
            Ask your favourite AI assistant (ChatGPT, Claude, Gemini, …) <br/>to suggest things to do and
            places to sleep and eat, then import its answer into your trip.
        </p>
    </div>
</div>

<div class="card card-lg">
    <ol class="plan-ai-steps">
        <li>Copy the prompt below — tweak it first if you like.</li>
        <li>Paste it into your favourite AI assistant and let it reply.</li>
        <li>Copy the JSON it returns and <a href="<?php echo womgo_h($importHref); ?>">import it into your trip</a>.</li>
    </ol>

    <div class="field" style="margin-top:1.25rem">
        <label for="aiPrompt">Suggested prompt</label>
        <textarea id="aiPrompt" rows="15" spellcheck="false"
                  style="width:100%;font-family:ui-monospace,Menlo,Consolas,monospace;font-size:0.9rem"><?php echo womgo_h($prompt); ?></textarea>
    </div>
    <div class="btn-row" style="margin-top:0.75rem">
        <button type="button" class="btn" id="aiPromptCopy">Copy prompt</button>
        <a class="btn secondary" href="<?php echo womgo_h($importHref); ?>">Go to import</a>
    </div>
    <p class="hint" style="margin:1rem 0 0">
        The prompt points the AI at a plain-text
        <a href="<?php echo womgo_h($formatUrl); ?>" target="_blank" rel="noopener">data format file</a>
        that tells it exactly how to structure its answer for importing.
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
            btn.textContent = 'Copied!';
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
