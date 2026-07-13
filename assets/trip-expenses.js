(function () {
    var dataEl = document.getElementById('tripExpensesData');
    var amountBtn = document.getElementById('tripExpensesAmountBtn');
    var amountText = document.getElementById('tripExpensesAmountText');
    var dialog = document.getElementById('tripExpensesDialog');
    if (!dataEl || !amountBtn || !amountText || !dialog) {
        return;
    }

    var data;
    try {
        data = JSON.parse(dataEl.textContent || '{}');
    } catch (e) {
        return;
    }

    var labels = data.labels || {};
    var displayCurrency = data.displayCurrency || data.defaultCurrency || 'DKK';
    var hasConverted = parseFloat(data.totalDkk || '0') > 0;
    var unconvertedCodes = Object.keys(data.unconverted || {}).sort();
    var hasUnconverted = unconvertedCodes.length > 0;
    if (!data.tripId || (!hasConverted && !hasUnconverted)) {
        return;
    }

    var tableBody = document.getElementById('tripExpensesTableBody');
    var totalCell = document.getElementById('tripExpensesTotalCell');
    var closeBtn = document.getElementById('tripExpensesDialogClose');
    var fxDialog = document.getElementById('tripExpensesFxDialog');
    var fxTitle = document.getElementById('tripExpensesFxTitle');
    var fxForm = document.getElementById('tripExpensesFxForm');
    var fxHint = document.getElementById('tripExpensesFxHint');
    var fxRateLabel = document.getElementById('tripExpensesFxRateLabel');
    var fxRateInput = document.getElementById('tripExpensesFxRate');
    var fxToCurrency = document.getElementById('tripExpensesFxToCurrency');
    var fxRemoveBtn = document.getElementById('tripExpensesFxRemove');
    var fxCancelBtn = document.getElementById('tripExpensesFxCancel');
    var fxListPanel = document.getElementById('tripExpensesFxListPanel');
    var fxList = document.getElementById('tripExpensesFxList');
    var fxListCancelBtn = document.getElementById('tripExpensesFxListCancel');
    var fxListSaveBtn = document.getElementById('tripExpensesFxListSave');
    var fxFromCurrency = null;
    var fxListEntries = [];
    var storagePrefix = 'womgo_expense_fx_';
    var INFO_ICON = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24"'
        + ' fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"'
        + ' aria-hidden="true"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/></svg>';

    function storageKey() {
        return storagePrefix + data.tripId;
    }

    function loadCustomRates() {
        try {
            var raw = localStorage.getItem(storageKey());
            if (!raw) {
                return {};
            }
            var parsed = JSON.parse(raw);
            return parsed && typeof parsed === 'object' ? parsed : {};
        } catch (e) {
            return {};
        }
    }

    function saveCustomRates(rates) {
        try {
            localStorage.setItem(storageKey(), JSON.stringify(rates));
        } catch (e) {
            // localStorage unavailable
        }
    }

    function rateStorageKey(fromCurrency) {
        return fromCurrency + ':' + displayCurrency;
    }

    function getCustomRate(fromCurrency) {
        var rates = loadCustomRates();
        var stored = rates[rateStorageKey(fromCurrency)];
        if (stored === undefined || stored === null || stored === '') {
            return null;
        }
        var value = parseFloat(String(stored).replace(',', '.'));
        return isFinite(value) && value > 0 ? value : null;
    }

    function setCustomRate(fromCurrency, rate) {
        var rates = loadCustomRates();
        rates[rateStorageKey(fromCurrency)] = String(rate);
        saveCustomRates(rates);
    }

    function removeCustomRate(fromCurrency) {
        var rates = loadCustomRates();
        delete rates[rateStorageKey(fromCurrency)];
        saveCustomRates(rates);
    }

    function replaceParams(template, params) {
        var text = template || '';
        Object.keys(params).forEach(function (key) {
            text = text.split('{' + key + '}').join(params[key]);
        });
        return text;
    }

    function convertDkk(dkkAmount, currency) {
        var dkk = parseFloat(dkkAmount);
        if (!isFinite(dkk) || dkk <= 0) {
            return null;
        }
        if (currency === 'DKK') {
            return dkk;
        }
        var rates = data.rates || {};
        if (!rates.DKK || !rates[currency]) {
            return null;
        }
        return dkk * rates[currency] / rates.DKK;
    }

    function convertForeignToDisplay(amount, fromCurrency) {
        var value = parseFloat(amount);
        if (!isFinite(value) || value <= 0) {
            return null;
        }
        if (fromCurrency === displayCurrency) {
            return value;
        }
        var customRate = getCustomRate(fromCurrency);
        if (customRate !== null) {
            return value * customRate;
        }
        return null;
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

    function buildBreakdown(dkkAmount, foreignByCode) {
        var displayTotal = 0;
        var hasDisplay = false;
        var unconverted = [];
        var manual = [];

        if (dkkAmount) {
            var convertedDkk = convertDkk(dkkAmount, displayCurrency);
            if (convertedDkk !== null) {
                displayTotal += convertedDkk;
                hasDisplay = true;
            }
        }

        Object.keys(foreignByCode).sort().forEach(function (code) {
            var amount = parseFloat(foreignByCode[code]);
            var rate = getCustomRate(code);
            var convertedForeign = convertForeignToDisplay(amount, code);
            if (rate !== null && convertedForeign !== null) {
                displayTotal += convertedForeign;
                hasDisplay = true;
                manual.push({
                    currency: code,
                    foreignAmount: amount,
                    rate: rate,
                });
            } else {
                unconverted.push({
                    amount: amount,
                    currency: code,
                });
            }
        });

        return {
            displayTotal: hasDisplay ? displayTotal : null,
            unconverted: unconverted,
            manual: manual,
        };
    }

    function getTypeBreakdown(type) {
        return buildBreakdown(
            data.byType && data.byType[type],
            (data.unconvertedByType && data.unconvertedByType[type]) || {},
        );
    }

    function getTotalBreakdown() {
        return buildBreakdown(data.totalDkk, data.unconverted || {});
    }

    function appendPlus(container) {
        var separator = document.createElement('span');
        separator.className = 'trip-expenses-dialog__plus';
        separator.setAttribute('aria-hidden', 'true');
        separator.textContent = ' + ';
        container.appendChild(separator);
    }

    function appendFxTrigger(container, amount, currency) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'trip-expenses-dialog__fx-trigger';
        button.textContent = formatAmount(amount, currency);
        button.setAttribute(
            'aria-label',
            replaceParams(labels.expensesFxSetRate || 'Set exchange rate for {currency}', {
                currency: currency,
            }),
        );
        button.addEventListener('click', function () {
            openFxDialog(currency);
        });
        container.appendChild(button);
    }

    function appendInfoButton(container, manualEntries) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'trip-expenses-dialog__fx-info';
        button.innerHTML = INFO_ICON;
        button.setAttribute('aria-label', labels.expensesFxEditRates || 'Edit exchange rates');
        button.addEventListener('click', function () {
            openFxListDialog(manualEntries);
        });
        container.appendChild(button);
    }

    function renderBreakdownValue(container, breakdown, showInfoIcon) {
        container.innerHTML = '';
        var wrap = document.createElement('span');
        wrap.className = 'trip-expenses-dialog__value';

        if (breakdown.manual.length > 0) {
            if (showInfoIcon) {
                appendInfoButton(wrap, breakdown.manual);
            }

            if (breakdown.displayTotal !== null) {
                var amountEl = document.createElement('span');
                amountEl.className = 'trip-expenses-dialog__amount';
                amountEl.textContent = formatAmount(breakdown.displayTotal, displayCurrency);
                wrap.appendChild(amountEl);
            }

            breakdown.unconverted.forEach(function (item, index) {
                if (breakdown.displayTotal !== null || index > 0) {
                    appendPlus(wrap);
                }
                appendFxTrigger(wrap, item.amount, item.currency);
            });
        } else {
            var hasLeading = false;
            if (breakdown.displayTotal !== null) {
                var displayEl = document.createElement('span');
                displayEl.className = 'trip-expenses-dialog__amount';
                displayEl.textContent = formatAmount(breakdown.displayTotal, displayCurrency);
                wrap.appendChild(displayEl);
                hasLeading = true;
            }

            breakdown.unconverted.forEach(function (item) {
                if (hasLeading) {
                    appendPlus(wrap);
                }
                appendFxTrigger(wrap, item.amount, item.currency);
                hasLeading = true;
            });
        }

        container.appendChild(wrap);
    }

    function formatHeaderSummary() {
        var breakdown = getTotalBreakdown();
        if (breakdown.manual.length > 0 && breakdown.unconverted.length === 0 && breakdown.displayTotal !== null) {
            return formatAmount(breakdown.displayTotal, displayCurrency);
        }

        var parts = [];
        if (breakdown.displayTotal !== null) {
            parts.push(formatAmount(breakdown.displayTotal, displayCurrency));
        }
        breakdown.unconverted.forEach(function (item) {
            parts.push(formatAmount(item.amount, item.currency));
        });
        return parts.join(' + ');
    }

    function appendTypeRow(type, breakdown) {
        var row = document.createElement('tr');
        var labelCell = document.createElement('th');
        labelCell.scope = 'row';
        labelCell.className = 'trip-expenses-dialog__type-cell';

        if (data.typeIcons && data.typeIcons[type]) {
            var iconWrap = document.createElement('span');
            iconWrap.className = 'badge-type-icon trip-expenses-dialog__type-icon trip-expenses-dialog__type-icon--' + type;
            iconWrap.setAttribute('aria-hidden', 'true');
            iconWrap.innerHTML = data.typeIcons[type];
            labelCell.appendChild(iconWrap);
        }

        var labelWrap = document.createElement('span');
        labelWrap.className = 'trip-expenses-dialog__type-label';
        labelWrap.textContent = (data.typeLabels && data.typeLabels[type]) || type;
        labelCell.appendChild(labelWrap);

        var valueCell = document.createElement('td');
        renderBreakdownValue(valueCell, breakdown, true);

        row.appendChild(labelCell);
        row.appendChild(valueCell);
        tableBody.appendChild(row);
    }

    function renderBreakdown() {
        if (!tableBody || !totalCell) {
            return;
        }

        tableBody.innerHTML = '';
        (data.typeOrder || []).forEach(function (type) {
            var breakdown = getTypeBreakdown(type);
            if (breakdown.displayTotal === null && breakdown.unconverted.length === 0) {
                return;
            }
            appendTypeRow(type, breakdown);
        });

        renderBreakdownValue(totalCell, getTotalBreakdown(), false);
    }

    function renderHeader() {
        amountText.textContent = formatHeaderSummary();
    }

    function showFxPanel(mode) {
        if (fxForm) {
            fxForm.hidden = mode !== 'single';
        }
        if (fxListPanel) {
            fxListPanel.hidden = mode !== 'list';
        }
    }

    function closeFxDialog() {
        if (!fxDialog) {
            return;
        }
        if (typeof fxDialog.close === 'function') {
            fxDialog.close();
        } else {
            fxDialog.removeAttribute('open');
        }
        fxFromCurrency = null;
        fxListEntries = [];
        showFxPanel('single');
    }

    function openFxDialog(fromCurrency) {
        if (!fxDialog || !fxRateInput) {
            return;
        }

        fxFromCurrency = fromCurrency;
        showFxPanel('single');
        if (fxTitle) {
            fxTitle.textContent = labels.expensesFxTitle || 'Exchange rate';
        }
        if (fxHint) {
            fxHint.textContent = replaceParams(labels.expensesFxHint || '', {
                from: fromCurrency,
                to: displayCurrency,
            });
            fxHint.hidden = false;
        }
        if (fxRateLabel) {
            fxRateLabel.textContent = '1 ' + fromCurrency + ' =';
        }
        if (fxToCurrency) {
            fxToCurrency.textContent = displayCurrency;
        }

        var existingRate = getCustomRate(fromCurrency);
        fxRateInput.value = existingRate !== null ? String(existingRate) : '';
        if (fxRemoveBtn) {
            fxRemoveBtn.hidden = existingRate === null;
        }

        if (typeof fxDialog.showModal === 'function') {
            fxDialog.showModal();
        } else {
            fxDialog.setAttribute('open', '');
        }
        fxRateInput.focus();
        fxRateInput.select();
    }

    function buildFxListRow(entry) {
        var item = document.createElement('div');
        item.className = 'trip-expenses-fx-dialog__list-item';
        item.dataset.currency = entry.currency;

        var amount = document.createElement('p');
        amount.className = 'trip-expenses-fx-dialog__list-amount';
        amount.textContent = formatAmount(entry.foreignAmount, entry.currency);
        item.appendChild(amount);

        var row = document.createElement('div');
        row.className = 'trip-expenses-fx-dialog__rate-row';

        var label = document.createElement('label');
        label.className = 'trip-expenses-fx-dialog__rate-label';
        label.textContent = '1 ' + entry.currency + ' =';

        var input = document.createElement('input');
        input.type = 'text';
        input.className = 'trip-expenses-fx-dialog__rate-input';
        input.inputMode = 'decimal';
        input.autocomplete = 'off';
        input.value = String(entry.rate);
        input.setAttribute('aria-label', '1 ' + entry.currency + ' =');

        var toCurrency = document.createElement('span');
        toCurrency.className = 'trip-expenses-fx-dialog__to-currency';
        toCurrency.textContent = displayCurrency;

        row.appendChild(label);
        row.appendChild(input);
        row.appendChild(toCurrency);
        item.appendChild(row);

        var removeBtn = document.createElement('button');
        removeBtn.type = 'button';
        removeBtn.className = 'trip-expenses-fx-dialog__list-remove';
        removeBtn.textContent = labels.expensesFxRemove || 'Remove rate';
        removeBtn.addEventListener('click', function () {
            item.dataset.remove = '1';
            item.hidden = true;
        });
        item.appendChild(removeBtn);

        return item;
    }

    function openFxListDialog(manualEntries) {
        if (!fxDialog || !fxList) {
            return;
        }

        fxListEntries = manualEntries.slice();
        showFxPanel('list');
        if (fxTitle) {
            fxTitle.textContent = labels.expensesFxListTitle || 'Exchange rates';
        }
        if (fxHint) {
            fxHint.hidden = true;
        }

        fxList.innerHTML = '';
        manualEntries.forEach(function (entry) {
            fxList.appendChild(buildFxListRow(entry));
        });

        if (typeof fxDialog.showModal === 'function') {
            fxDialog.showModal();
        } else {
            fxDialog.setAttribute('open', '');
        }

        var firstInput = fxList.querySelector('.trip-expenses-fx-dialog__rate-input');
        if (firstInput) {
            firstInput.focus();
            firstInput.select();
        }
    }

    function parseRateInput(value) {
        var normalized = String(value || '').trim().replace(/\s+/g, '').replace(',', '.');
        if (normalized === '') {
            return null;
        }
        var parsed = parseFloat(normalized);
        return isFinite(parsed) && parsed > 0 ? parsed : null;
    }

    function saveFxList() {
        if (!fxList) {
            return false;
        }

        var items = fxList.querySelectorAll('.trip-expenses-fx-dialog__list-item');
        var valid = true;

        items.forEach(function (item) {
            var currency = item.dataset.currency || '';
            if (!currency || item.dataset.remove === '1') {
                removeCustomRate(currency);
                return;
            }

            var input = item.querySelector('.trip-expenses-fx-dialog__rate-input');
            var rate = input ? parseRateInput(input.value) : null;
            if (rate === null) {
                valid = false;
                if (input) {
                    input.focus();
                }
                return;
            }
            setCustomRate(currency, rate);
        });

        return valid;
    }

    renderHeader();
    renderBreakdown();

    amountBtn.addEventListener('click', function () {
        if (typeof dialog.showModal === 'function') {
            dialog.showModal();
        } else {
            dialog.setAttribute('open', '');
        }
    });

    if (closeBtn) {
        closeBtn.addEventListener('click', function () {
            if (typeof dialog.close === 'function') {
                dialog.close();
            } else {
                dialog.removeAttribute('open');
            }
        });
    }

    dialog.addEventListener('click', function (e) {
        if (e.target === dialog) {
            if (typeof dialog.close === 'function') {
                dialog.close();
            } else {
                dialog.removeAttribute('open');
            }
        }
    });

    dialog.addEventListener('cancel', function (e) {
        e.preventDefault();
        if (typeof dialog.close === 'function') {
            dialog.close();
        } else {
            dialog.removeAttribute('open');
        }
    });

    if (fxForm) {
        fxForm.addEventListener('submit', function (e) {
            e.preventDefault();
            if (!fxFromCurrency) {
                return;
            }
            var rate = parseRateInput(fxRateInput.value);
            if (rate === null) {
                fxRateInput.focus();
                return;
            }
            setCustomRate(fxFromCurrency, rate);
            closeFxDialog();
            renderHeader();
            renderBreakdown();
        });
    }

    if (fxCancelBtn) {
        fxCancelBtn.addEventListener('click', closeFxDialog);
    }

    if (fxRemoveBtn) {
        fxRemoveBtn.addEventListener('click', function () {
            if (!fxFromCurrency) {
                return;
            }
            removeCustomRate(fxFromCurrency);
            closeFxDialog();
            renderHeader();
            renderBreakdown();
        });
    }

    if (fxListCancelBtn) {
        fxListCancelBtn.addEventListener('click', closeFxDialog);
    }

    if (fxListSaveBtn) {
        fxListSaveBtn.addEventListener('click', function () {
            if (!saveFxList()) {
                return;
            }
            closeFxDialog();
            renderHeader();
            renderBreakdown();
        });
    }

    if (fxDialog) {
        fxDialog.addEventListener('click', function (e) {
            if (e.target === fxDialog) {
                closeFxDialog();
            }
        });
        fxDialog.addEventListener('cancel', function (e) {
            e.preventDefault();
            closeFxDialog();
        });
    }
})();
