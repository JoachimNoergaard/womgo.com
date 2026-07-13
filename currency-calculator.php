<?php

declare(strict_types=1);

require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

$homeCurrency = womgo_resolve_display_currency();
$eurRates = womgo_eur_base_exchange_rates();
$liveCodes = womgo_live_exchange_rate_codes();
$locale = womgo_intl_locale();
$intlLocale = womgo_locale() === 'da' ? 'da-DK' : (womgo_locale() === 'fr' ? 'fr-FR' : 'en-GB');

$labels = [
    'amount' => womgo_t('calc.amount'),
    'from' => womgo_t('calc.from'),
    'to' => womgo_t('calc.to'),
    'result' => womgo_t('calc.result'),
    'swap' => womgo_t('calc.swap'),
    'rateLive' => womgo_t('calc.rate_live'),
    'rateManual' => womgo_t('calc.rate_manual'),
    'rateUnavailable' => womgo_t('calc.rate_unavailable'),
    'manualTitle' => womgo_t('calc.manual_title'),
    'manualHint' => womgo_t('calc.manual_hint'),
    'manualSave' => womgo_t('calc.manual_save'),
    'manualRemove' => womgo_t('calc.manual_remove'),
    'ratesOffline' => womgo_t('calc.rates_offline'),
    'homeCurrency' => womgo_t('calc.home_currency'),
];

$config = [
    'homeCurrency' => $homeCurrency,
    'liveRates' => $eurRates ?? [],
    'liveCodes' => $liveCodes,
    'popularCodes' => womgo_display_currency_codes(),
    'locale' => $intlLocale,
    'hasLiveRates' => $eurRates !== null,
    'defaultAmount' => 100,
    'labels' => $labels,
];

womgo_layout_start([
    'title' => womgo_t('calc.title'),
    'brandWordmark' => true,
]);
?>
<div class="page-header-row">
    <div>
        <h1 class="page-title"><?php echo womgo_te('calc.heading'); ?></h1>
        <p class="page-subtitle" style="margin-bottom: 0;"><?php echo womgo_te('calc.subtitle'); ?></p>
    </div>
</div>

<?php if ($eurRates === null) { ?>
<p class="currency-calc-offline-note" role="status"><?php echo womgo_te('calc.rates_offline'); ?></p>
<?php } ?>

<div class="currency-calc" id="currencyCalc">
    <div class="currency-calc__panel">
        <div class="field">
            <label for="currencyCalcAmount"><?php echo womgo_te('calc.amount'); ?></label>
            <input type="text" id="currencyCalcAmount" class="currency-calc__amount"
                inputmode="decimal" autocomplete="off" placeholder="100" autofocus>
        </div>

        <div class="currency-calc__row">
            <div class="field currency-calc__currency-field">
                <label for="currencyCalcFrom"><?php echo womgo_te('calc.from'); ?></label>
                <input type="text" id="currencyCalcFrom" class="currency-calc__currency"
                    maxlength="3" autocapitalize="characters" autocomplete="off" spellcheck="false"
                    list="currencyCalcCodes" value="EUR">
            </div>
            <button type="button" class="currency-calc__swap" id="currencyCalcSwap"
                aria-label="<?php echo womgo_te('calc.swap'); ?>" title="<?php echo womgo_te('calc.swap'); ?>">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none"
                     stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="m16 3 4 4-4 4"/><path d="M20 7H4"/><path d="m8 21-4-4 4-4"/><path d="M4 17h16"/>
                </svg>
            </button>
            <div class="field currency-calc__currency-field">
                <label for="currencyCalcTo"><?php echo womgo_te('calc.to'); ?></label>
                <input type="text" id="currencyCalcTo" class="currency-calc__currency"
                    maxlength="3" autocapitalize="characters" autocomplete="off" spellcheck="false"
                    list="currencyCalcCodes" value="<?php echo womgo_h($homeCurrency); ?>">
            </div>
        </div>

        <datalist id="currencyCalcCodes">
            <?php foreach ($liveCodes as $code) { ?>
            <option value="<?php echo womgo_h($code); ?>"></option>
            <?php } ?>
        </datalist>

        <div class="currency-calc__result-wrap">
            <span class="currency-calc__result-label"><?php echo womgo_te('calc.result'); ?></span>
            <output class="currency-calc__result" id="currencyCalcResult" for="currencyCalcAmount currencyCalcFrom currencyCalcTo">—</output>
        </div>

        <p class="currency-calc__rate" id="currencyCalcRate" hidden></p>
    </div>

    <div class="currency-calc__manual" id="currencyCalcManual" hidden>
        <h2 class="currency-calc__manual-title" id="currencyCalcManualTitle"><?php echo womgo_te('calc.manual_title'); ?></h2>
        <p class="currency-calc__manual-hint" id="currencyCalcManualHint"></p>
        <form id="currencyCalcManualForm" class="currency-calc__manual-form">
            <div class="currency-calc__manual-rate-row">
                <label for="currencyCalcManualRate" class="currency-calc__manual-rate-label" id="currencyCalcManualRateLabel"></label>
                <input type="text" id="currencyCalcManualRate" class="currency-calc__manual-rate-input"
                    inputmode="decimal" autocomplete="off">
                <span class="currency-calc__manual-to" id="currencyCalcManualTo"><?php echo womgo_h($homeCurrency); ?></span>
            </div>
            <div class="currency-calc__manual-actions">
                <button type="button" class="btn ghost" id="currencyCalcManualRemove" hidden><?php echo womgo_te('calc.manual_remove'); ?></button>
                <button type="submit" class="btn"><?php echo womgo_te('calc.manual_save'); ?></button>
            </div>
        </form>
    </div>
</div>

<script type="application/json" id="currencyCalcData"><?php
    echo json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?></script>
<?php
womgo_layout_end(['scripts' => ['assets/currency-calculator.js']]);
