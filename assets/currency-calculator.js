(function () {
    var dataEl = document.getElementById('currencyCalcData');
    var root = document.getElementById('currencyCalc');
    if (!dataEl || !root) {
        return;
    }

    var data;
    try {
        data = JSON.parse(dataEl.textContent || '{}');
    } catch (e) {
        return;
    }

    var labels = data.labels || {};
    var homeCurrency = data.homeCurrency || 'DKK';
    var liveRates = data.liveRates || {};
    var hasLiveRates = !!data.hasLiveRates;
    var storageKey = 'womgo_calculator_manual';
    var lastFromKey = 'womgo_calculator_from';
    var lastToKey = 'womgo_calculator_to';
    var defaultAmount = typeof data.defaultAmount === 'number' && data.defaultAmount > 0
        ? data.defaultAmount
        : 100;

    var amountInput = document.getElementById('currencyCalcAmount');
    var fromInput = document.getElementById('currencyCalcFrom');
    var toInput = document.getElementById('currencyCalcTo');
    var resultOutput = document.getElementById('currencyCalcResult');
    var rateEl = document.getElementById('currencyCalcRate');
    var swapBtn = document.getElementById('currencyCalcSwap');
    var codesList = document.getElementById('currencyCalcCodes');
    var manualPanel = document.getElementById('currencyCalcManual');
    var manualHint = document.getElementById('currencyCalcManualHint');
    var manualRateLabel = document.getElementById('currencyCalcManualRateLabel');
    var manualRateInput = document.getElementById('currencyCalcManualRate');
    var manualForm = document.getElementById('currencyCalcManualForm');
    var manualRemoveBtn = document.getElementById('currencyCalcManualRemove');
    var manualCurrency = null;

    function replaceParams(template, params) {
        var text = template || '';
        Object.keys(params).forEach(function (key) {
            text = text.split('{' + key + '}').join(params[key]);
        });
        return text;
    }

    function normalizeCode(value) {
        return String(value || '').trim().toUpperCase().replace(/[^A-Z]/g, '').slice(0, 3);
    }

    function parseAmount(value) {
        var normalized = String(value || '').trim().replace(/\s+/g, '').replace(',', '.');
        if (normalized === '') {
            return null;
        }
        var parsed = parseFloat(normalized);
        return isFinite(parsed) ? parsed : null;
    }

    function parseRate(value) {
        var parsed = parseAmount(value);
        return parsed !== null && parsed > 0 ? parsed : null;
    }

    function isPlaceholderAmount() {
        return String(amountInput.value || '').trim() === '';
    }

    function effectiveAmount() {
        if (isPlaceholderAmount()) {
            return defaultAmount;
        }
        return parseAmount(amountInput.value);
    }

    function manualStorageKey(currency) {
        return currency + ':' + homeCurrency;
    }

    function loadManualRates() {
        try {
            var raw = localStorage.getItem(storageKey);
            if (!raw) {
                return {};
            }
            var parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    function saveManualRates(rates) {
        try {
            localStorage.setItem(storageKey, JSON.stringify(rates));
        } catch (e) {
            // localStorage unavailable
        }
    }

    function getManualRate(currency) {
        var rates = loadManualRates();
        var stored = rates[manualStorageKey(currency)];
        if (stored === undefined || stored === null || stored === '') {
            return null;
        }
        return parseRate(stored);
    }

    function setManualRate(currency, rate) {
        var rates = loadManualRates();
        rates[manualStorageKey(currency)] = String(rate);
        saveManualRates(rates);
        ensureDatalistOption(currency);
    }

    function removeManualRate(currency) {
        var rates = loadManualRates();
        delete rates[manualStorageKey(currency)];
        saveManualRates(rates);
    }

    function hasLiveRate(currency) {
        return currency === 'EUR' || (hasLiveRates && liveRates[currency] !== undefined);
    }

    function ensureDatalistOption(code) {
        if (!codesList || !code) {
            return;
        }
        var existing = codesList.querySelector('option[value="' + code + '"]');
        if (!existing) {
            var option = document.createElement('option');
            option.value = code;
            codesList.appendChild(option);
        }
    }

    function loadManualCodesIntoDatalist() {
        var rates = loadManualRates();
        Object.keys(rates).forEach(function (key) {
            var parts = key.split(':');
            if (parts.length === 2 && parts[1] === homeCurrency) {
                ensureDatalistOption(parts[0]);
            }
        });
    }

    function convertViaLive(amount, fromCode, toCode) {
        if (!hasLiveRate(fromCode) || !hasLiveRate(toCode)) {
            return null;
        }
        var fromRate = liveRates[fromCode];
        var toRate = liveRates[toCode];
        if (!fromRate || !toRate || fromRate <= 0) {
            return null;
        }
        return amount * toRate / fromRate;
    }

    function convertToHome(amount, code) {
        if (code === homeCurrency) {
            return amount;
        }
        var manual = getManualRate(code);
        if (manual !== null) {
            return amount * manual;
        }
        return convertViaLive(amount, code, homeCurrency);
    }

    function convertFromHome(amount, code) {
        if (code === homeCurrency) {
            return amount;
        }
        var manual = getManualRate(code);
        if (manual !== null) {
            return amount / manual;
        }
        return convertViaLive(amount, homeCurrency, code);
    }

    function convert(amount, fromCode, toCode) {
        if (fromCode === toCode) {
            return amount;
        }
        var inHome = convertToHome(amount, fromCode);
        if (inHome === null) {
            return null;
        }
        return convertFromHome(inHome, toCode);
    }

    function rateSource(fromCode, toCode) {
        if (getManualRate(fromCode) !== null || getManualRate(toCode) !== null) {
            if (!hasLiveRate(fromCode) || !hasLiveRate(toCode)) {
                return 'manual';
            }
        }
        if (hasLiveRate(fromCode) && hasLiveRate(toCode)) {
            return 'live';
        }
        return null;
    }

    function unitRate(fromCode, toCode) {
        var converted = convert(1, fromCode, toCode);
        return converted !== null ? converted : null;
    }

    function formatAmount(amount, currency) {
        try {
            return new Intl.NumberFormat(data.locale || 'en-GB', {
                style: 'currency',
                currency: currency,
            }).format(amount);
        } catch (e) {
            return currency + ' ' + Number(amount).toFixed(2);
        }
    }

    function formatRate(rate) {
        try {
            return new Intl.NumberFormat(data.locale || 'en-GB', {
                minimumFractionDigits: 0,
                maximumFractionDigits: 6,
            }).format(rate);
        } catch (e) {
            return String(rate);
        }
    }

    function currencyNeedsManual(code) {
        return code.length === 3 && code !== homeCurrency && !hasLiveRate(code) && getManualRate(code) === null;
    }

    function getManualEditCurrency(fromCode, toCode) {
        if (fromCode !== homeCurrency && getManualRate(fromCode) !== null) {
            return fromCode;
        }
        if (toCode !== homeCurrency && getManualRate(toCode) !== null) {
            return toCode;
        }
        return null;
    }

    function populateManualPanel(currency) {
        manualCurrency = currency;
        if (!manualPanel) {
            return;
        }
        if (manualHint) {
            manualHint.textContent = replaceParams(labels.manualHint || '', {
                currency: currency,
                home: homeCurrency,
            });
        }
        if (manualRateLabel) {
            manualRateLabel.textContent = '1 ' + currency + ' =';
        }
        var existing = getManualRate(currency);
        if (manualRateInput) {
            manualRateInput.value = existing !== null ? String(existing) : '';
        }
        if (manualRemoveBtn) {
            manualRemoveBtn.hidden = existing === null;
        }
    }

    function openManualEditor(currency) {
        if (!currency) {
            return;
        }
        populateManualPanel(currency);
        if (manualPanel) {
            manualPanel.hidden = false;
        }
        if (manualRateInput) {
            manualRateInput.focus();
            manualRateInput.select();
        }
    }

    function updateManualPanel(fromCode, toCode) {
        var target = null;
        if (currencyNeedsManual(fromCode)) {
            target = fromCode;
        } else if (currencyNeedsManual(toCode)) {
            target = toCode;
        }

        if (!manualPanel) {
            return;
        }

        if (!target) {
            manualPanel.hidden = true;
            manualCurrency = null;
            return;
        }

        openManualEditor(target);
    }

    function update() {
        var amount = effectiveAmount();
        var fromCode = normalizeCode(fromInput.value);
        var toCode = normalizeCode(toInput.value);
        var usingPlaceholder = isPlaceholderAmount();

        fromInput.value = fromCode;
        toInput.value = toCode;

        try {
            localStorage.setItem(lastFromKey, fromCode);
            localStorage.setItem(lastToKey, toCode);
        } catch (e) {
            // ignore
        }

        updateManualPanel(fromCode, toCode);

        if (amount === null || fromCode.length !== 3 || toCode.length !== 3) {
            resultOutput.textContent = '—';
            resultOutput.classList.remove('currency-calc__result--placeholder');
            if (rateEl) {
                rateEl.hidden = true;
            }
            return;
        }

        var result = convert(amount, fromCode, toCode);
        if (result === null) {
            resultOutput.textContent = '—';
            resultOutput.classList.remove('currency-calc__result--placeholder');
            if (rateEl) {
                rateEl.hidden = false;
                rateEl.textContent = replaceParams(labels.rateUnavailable || '', {
                    currency: currencyNeedsManual(fromCode) ? fromCode : toCode,
                });
            }
            return;
        }

        resultOutput.textContent = formatAmount(result, toCode);
        resultOutput.classList.toggle('currency-calc__result--placeholder', usingPlaceholder);

        var rate = unitRate(fromCode, toCode);
        if (rateEl && rate !== null) {
            var source = rateSource(fromCode, toCode);
            var template = source === 'manual' ? labels.rateManual : labels.rateLive;
            var rateText = replaceParams(template || '', {
                from: fromCode,
                to: toCode,
                rate: formatRate(rate),
            });
            rateEl.hidden = false;
            rateEl.className = 'currency-calc__rate currency-calc__rate--' + (source || 'live');
            rateEl.innerHTML = '';
            if (source === 'manual') {
                var editCurrency = getManualEditCurrency(fromCode, toCode);
                var rateBtn = document.createElement('button');
                rateBtn.type = 'button';
                rateBtn.className = 'currency-calc__rate-btn';
                var rateLabel = document.createElement('span');
                rateLabel.textContent = rateText;
                rateBtn.appendChild(rateLabel);
                var rateIcon = document.createElement('span');
                rateIcon.className = 'currency-calc__rate-btn-icon';
                rateIcon.setAttribute('aria-hidden', 'true');
                rateIcon.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none"'
                    + ' stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">'
                    + '<path d="m9 18 6-6-6-6"/></svg>';
                rateBtn.appendChild(rateIcon);
                rateBtn.setAttribute(
                    'aria-label',
                    replaceParams(labels.manualTitle || 'Manual exchange rate', { currency: editCurrency || fromCode }),
                );
                rateBtn.addEventListener('click', function () {
                    if (editCurrency) {
                        openManualEditor(editCurrency);
                    }
                });
                rateEl.appendChild(rateBtn);
            } else {
                rateEl.textContent = rateText;
            }
        } else if (rateEl) {
            rateEl.hidden = true;
            rateEl.innerHTML = '';
        }
    }

    function restoreLastCurrencies() {
        try {
            var from = localStorage.getItem(lastFromKey);
            var to = localStorage.getItem(lastToKey);
            if (from) {
                fromInput.value = normalizeCode(from);
            }
            if (to) {
                toInput.value = normalizeCode(to);
            }
        } catch (e) {
            // ignore
        }
    }

    if (swapBtn) {
        swapBtn.addEventListener('click', function () {
            var from = fromInput.value;
            fromInput.value = toInput.value;
            toInput.value = from;
            update();
        });
    }

    [amountInput, fromInput, toInput].forEach(function (el) {
        if (!el) {
            return;
        }
        el.addEventListener('input', update);
        el.addEventListener('change', update);
    });

    if (manualForm) {
        manualForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!manualCurrency) {
                return;
            }
            var rate = parseRate(manualRateInput.value);
            if (rate === null) {
                manualRateInput.focus();
                return;
            }
            setManualRate(manualCurrency, rate);
            update();
        });
    }

    if (manualRemoveBtn) {
        manualRemoveBtn.addEventListener('click', function () {
            if (!manualCurrency) {
                return;
            }
            removeManualRate(manualCurrency);
            if (manualRateInput) {
                manualRateInput.value = '';
            }
            manualRemoveBtn.hidden = true;
            update();
        });
    }

    loadManualCodesIntoDatalist();
    restoreLastCurrencies();
    if (!toInput.value) {
        toInput.value = homeCurrency;
    }
    if (amountInput) {
        amountInput.setAttribute('placeholder', String(defaultAmount));
    }
    update();
    if (amountInput) {
        setTimeout(function () {
            amountInput.focus();
        }, 0);
    }
})();
