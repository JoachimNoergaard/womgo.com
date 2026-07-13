(function () {
    const root = document.getElementById('itinerary-root');
    if (!root) {
        return;
    }

    const tripId = root.dataset.tripId || '';
    const reorderUrl = root.dataset.reorderUrl || 'trip-items-reorder.php';
    const sectionReorderUrl = root.dataset.sectionReorderUrl || 'trip-sections-reorder.php';
    const canEdit = root.dataset.canEdit === '1';
    const filterStorageKey = 'womgo-itinerary-type-filter-' + tripId;
    const pastStorageKey = 'womgo-itinerary-show-past-' + tripId;
    const earlierStorageKey = 'womgo-itinerary-show-earlier-' + tripId;
    const collapsePast = root.dataset.collapsePast === '1';
    const pastDayCount = parseInt(root.dataset.pastDayCount || '0', 10) || 0;
    const focusDate = root.dataset.focusDate || '';
    const ratingExpandUntil = root.dataset.ratingExpandUntil || '';
    const earlierDayCount = parseInt(root.dataset.earlierDayCount || '0', 10) || 0;
    const labelShowPastOne = root.dataset.labelShowPastOne || 'Show 1 past day';
    const labelShowPastMany = root.dataset.labelShowPastMany || 'Show {n} past days';
    const labelHidePastOne = root.dataset.labelHidePastOne || 'Hide past day';
    const labelHidePastMany = root.dataset.labelHidePastMany || 'Hide past days';
    const labelShowEarlierOne = root.dataset.labelShowEarlierOne || 'Show 1 earlier day';
    const labelShowEarlierMany = root.dataset.labelShowEarlierMany || 'Show {n} earlier days';
    const labelHideEarlierOne = root.dataset.labelHideEarlierOne || 'Hide earlier day';
    const labelHideEarlierMany = root.dataset.labelHideEarlierMany || 'Hide earlier days';
    const labelCollapseSection = root.dataset.labelCollapseSection || 'Collapse section';
    const labelExpandSection = root.dataset.labelExpandSection || 'Expand section';
    const labelAdd = root.dataset.labelAdd || '+ Add';
    const todayYmd = root.dataset.today || '';
    const sectionCollapseStorageKey = 'womgo-itinerary-section-collapsed-' + tripId;
    const allTypes = ['transport', 'accommodation', 'restaurant', 'activity', 'other'];
    let activeTypes = new Set(allTypes);
    let showPastDays = false;
    let showEarlierDays = false;
    let draggedRow = null;
    let dragFromHandle = false;
    let draggedSection = null;
    let dragSectionFromHandle = false;
    let saveTimer = null;
    let saving = false;
    let pendingSave = false;
    let sectionSaveTimer = null;
    let sectionSaving = false;
    let pendingSectionSave = false;

    function getLists() {
        return Array.from(root.querySelectorAll('.itinerary-list'));
    }

    function visibleItemSelector() {
        return ':scope > li.itinerary-item-row:not([hidden])';
    }

    function loadTypeFilters() {
        try {
            const raw = sessionStorage.getItem(filterStorageKey);
            if (raw === null) {
                return;
            }
            const parsed = JSON.parse(raw);
            if (!Array.isArray(parsed)) {
                return;
            }
            const next = parsed.filter((t) => typeof t === 'string' && allTypes.includes(t));
            if (next.length > 0) {
                activeTypes = new Set(next);
            }
        } catch (e) {
            // ignore invalid stored state
        }
    }

    function saveTypeFilters() {
        try {
            sessionStorage.setItem(filterStorageKey, JSON.stringify([...activeTypes]));
        } catch (e) {
            // ignore quota / private mode
        }
    }

    function applyAddedTypeFromUrl() {
        const params = new URLSearchParams(window.location.search);
        const addedType = params.get('added_type');
        if (!addedType || !allTypes.includes(addedType)) {
            return;
        }
        if (!activeTypes.has(addedType)) {
            activeTypes.add(addedType);
            saveTypeFilters();
        }
    }

    function cleanAddedTypeFromUrl() {
        const url = new URL(window.location.href);
        if (!url.searchParams.has('added_type')) {
            return;
        }
        url.searchParams.delete('added_type');
        const next = url.pathname + url.search + url.hash;
        history.replaceState(null, '', next);
    }

    function loadEarlierDaysPreference() {
        if (earlierDayCount <= 0) {
            showEarlierDays = false;
            return;
        }
        try {
            showEarlierDays = sessionStorage.getItem(earlierStorageKey) === '1';
        } catch (e) {
            showEarlierDays = false;
        }
    }

    function saveEarlierDaysPreference() {
        if (earlierDayCount <= 0) {
            return;
        }
        try {
            sessionStorage.setItem(earlierStorageKey, showEarlierDays ? '1' : '0');
        } catch (e) {
            // ignore quota / private mode
        }
    }

    function loadPastDaysPreference() {
        if (!collapsePast) {
            showPastDays = true;
            return;
        }
        try {
            showPastDays = sessionStorage.getItem(pastStorageKey) === '1';
        } catch (e) {
            showPastDays = false;
        }
    }

    function savePastDaysPreference() {
        if (!collapsePast) {
            return;
        }
        try {
            sessionStorage.setItem(pastStorageKey, showPastDays ? '1' : '0');
        } catch (e) {
            // ignore quota / private mode
        }
    }

    function syncPastToggleButton() {
        const btn = document.getElementById('itineraryPastToggle');
        if (!btn) {
            return;
        }
        const n = pastDayCount;
        const label = showPastDays
            ? (n === 1 ? labelHidePastOne : labelHidePastMany)
            : (n === 1 ? labelShowPastOne : labelShowPastMany.replace('{n}', String(n)));
        btn.textContent = label;
        btn.setAttribute('aria-expanded', showPastDays ? 'true' : 'false');
    }

    function syncEarlierToggleButton() {
        const btn = document.getElementById('itineraryEarlierToggle');
        if (!btn) {
            return;
        }
        const n = earlierDayCount;
        const label = showEarlierDays
            ? (n === 1 ? labelHideEarlierOne : labelHideEarlierMany)
            : (n === 1 ? labelShowEarlierOne : labelShowEarlierMany.replace('{n}', String(n)));
        btn.textContent = label;
        btn.setAttribute('aria-expanded', showEarlierDays ? 'true' : 'false');
    }

    function isEarlierDayCollapsed(day) {
        return earlierDayCount > 0 && day.classList.contains('itinerary-day--earlier') && !showEarlierDays;
    }

    function isPastDayCollapsed(day) {
        const date = day.getAttribute('data-date') || '';
        if (focusDate && date !== '' && date >= focusDate) {
            return false;
        }
        return collapsePast && day.classList.contains('itinerary-day--past') && !showPastDays;
    }

    function expandUnratedItemsForRating() {
        if (!focusDate || !ratingExpandUntil) {
            return;
        }
        root.querySelectorAll('.itinerary-item-row[data-unrated="1"]').forEach((row) => {
            const itemDate = row.getAttribute('data-item-date') || '';
            if (itemDate === '' || itemDate < focusDate || itemDate > ratingExpandUntil) {
                return;
            }
            const details = row.querySelector('details.itinerary-item');
            if (details) {
                details.open = true;
            }
        });
    }

    function syncFilterButtons() {
        root.querySelectorAll('.itinerary-type-filter').forEach((btn) => {
            const type = btn.getAttribute('data-type');
            if (!type) {
                return;
            }
            const on = activeTypes.has(type);
            btn.classList.toggle('is-on', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    function applyTypeFilters() {
        root.querySelectorAll('.itinerary-item-row').forEach((row) => {
            const type = row.getAttribute('data-item-type') || 'activity';
            row.hidden = !activeTypes.has(type);
        });
        root.querySelectorAll('.itinerary-day').forEach((day) => {
            const visible = day.querySelectorAll('.itinerary-list > li.itinerary-item-row:not([hidden])').length;
            const isNamedSection = day.classList.contains('itinerary-section');
            day.hidden = isEarlierDayCollapsed(day) || isPastDayCollapsed(day) || (!isNamedSection && visible === 0);
        });
        root.querySelectorAll('.itinerary-section').forEach((section) => {
            section.querySelectorAll('.itinerary-section-date').forEach((dateEl) => {
                const all = dateEl.querySelectorAll('.itinerary-list > li.itinerary-item-row').length;
                const visible = dateEl.querySelectorAll('.itinerary-list > li.itinerary-item-row:not([hidden])').length;
                const date = dateEl.getAttribute('data-date') || '';
                const isFocusOrLater = focusDate && date !== '' && date >= focusDate;
                const pastCollapsed = collapsePast && !showPastDays && !isFocusOrLater
                    && dateEl.classList.contains('itinerary-section-date--past');
                dateEl.hidden = pastCollapsed || (all > 0 && visible === 0);
            });
            const anyDateVisible = Array.from(section.querySelectorAll('.itinerary-section-date')).some((d) => !d.hidden);
            const totalDates = section.querySelectorAll('.itinerary-section-date').length;
            section.hidden = totalDates > 0 && !anyDateVisible;
        });
        const emptyEl = root.querySelector('.itinerary-filter-empty');
        if (emptyEl) {
            const anyVisible = root.querySelector('.itinerary-item-row:not([hidden])') !== null;
            emptyEl.hidden = anyVisible;
        }
    }

    function getDragAfterElement(list, y) {
        const rows = Array.from(list.querySelectorAll(visibleItemSelector() + ':not(.is-dragging)'));
        let closest = { offset: Number.NEGATIVE_INFINITY, element: null };
        for (const child of rows) {
            const box = child.getBoundingClientRect();
            const offset = y - box.top - box.height / 2;
            if (offset < 0 && offset > closest.offset) {
                closest = { offset, element: child };
            }
        }
        return closest.element;
    }

    function reconcileItemSectionPlacement(row) {
        const sectionEl = row.closest('.itinerary-section[data-section-id]');
        if (!sectionEl) {
            return;
        }
        const currentDateEl = row.closest('.itinerary-section-date');
        if (!currentDateEl) {
            return;
        }
        const containerDate = currentDateEl.getAttribute('data-date') || '';
        const itemDate = row.getAttribute('data-item-date') || '';
        if (containerDate !== '') {
            row.setAttribute('data-item-date', containerDate);
        }
        const targetDate = containerDate !== '' ? containerDate : itemDate;
        if (targetDate === '' || currentDateEl.getAttribute('data-date') === targetDate) {
            return;
        }
        const list = ensureSectionDateGroup(sectionEl, targetDate);
        if (list) {
            list.appendChild(row);
        }
    }

    function formatSectionDateLabel(dateKey) {
        const dayHead = document.getElementById('itinerary-day-' + dateKey);
        const dayLabel = dayHead?.querySelector('.itinerary-day-head h3')?.textContent?.trim();
        if (dayLabel) {
            return dayLabel;
        }
        const existing = root.querySelector(
            '.itinerary-section-date[data-date="' + dateKey + '"] .itinerary-section-date-head h4',
        );
        const existingLabel = existing?.textContent?.trim();
        if (existingLabel) {
            return existingLabel;
        }
        try {
            const locale = document.documentElement.lang || 'en';
            const parts = dateKey.split('-').map((part) => parseInt(part, 10));
            if (parts.length !== 3 || parts.some((part) => Number.isNaN(part))) {
                return dateKey;
            }
            const dt = new Date(parts[0], parts[1] - 1, parts[2]);
            return new Intl.DateTimeFormat(locale, { weekday: 'short', day: 'numeric', month: 'short' }).format(dt);
        } catch (e) {
            return dateKey;
        }
    }

    function sectionDateGroupClasses(dateKey) {
        let classes = 'itinerary-section-date';
        if (dateKey !== '' && dateKey === todayYmd) {
            classes += ' itinerary-section-date--today';
        }
        const isPastDay = dateKey !== '' && dateKey < todayYmd;
        const isOnOrAfterFocus = focusDate !== '' && dateKey >= focusDate;
        if (isPastDay && !isOnOrAfterFocus) {
            classes += ' itinerary-section-date--past';
        }
        return classes;
    }

    function insertSectionDateGroup(sectionBody, dateEl, dateKey) {
        const groups = Array.from(sectionBody.querySelectorAll('.itinerary-section-date[data-date]'));
        for (const el of groups) {
            const existingDate = el.getAttribute('data-date') || '';
            if (existingDate === '') {
                continue;
            }
            if (existingDate > dateKey) {
                sectionBody.insertBefore(dateEl, el);
                return;
            }
        }
        sectionBody.appendChild(dateEl);
    }

    // Returns the single itinerary list that belongs to a drop zone (a day
    // card or a section's date group).
    function zoneList(zone) {
        return zone ? zone.querySelector(':scope > ul.itinerary-list') : null;
    }

    // Bind drag handlers to the list's PARENT block (the day card or
    // section-date group) rather than the <ul> itself. The list of a day/date
    // group with a single item is only one row tall, leaving its date header
    // and surrounding padding as dead zones where drops are rejected. Treating
    // the whole block as the drop target removes those dead zones.
    function bindItineraryListDrag(list) {
        if (!canEdit) {
            return;
        }
        const zone = list.parentElement;
        if (!zone || zone.dataset.dragBound === '1') {
            return;
        }
        zone.dataset.dragBound = '1';
        zone.addEventListener('dragover', onDragOver);
        zone.addEventListener('dragenter', onDragEnter);
        zone.addEventListener('dragleave', onDragLeave);
        zone.addEventListener('drop', onDrop);
    }

    function ensureSectionDateGroup(sectionEl, dateKey) {
        if (dateKey === '') {
            const undatedEl = sectionEl.querySelector('.itinerary-section-date[data-date=""]');
            if (undatedEl) {
                return undatedEl.querySelector('.itinerary-list');
            }
            // No undated group yet: create one (rendered without a date head,
            // matching the server markup) so an undated item can drop here.
            const body = sectionEl.querySelector('.itinerary-section-body');
            if (!body) {
                return null;
            }
            const groupEl = document.createElement('div');
            groupEl.className = 'itinerary-section-date';
            groupEl.setAttribute('data-date', '');
            const undatedList = document.createElement('ul');
            undatedList.className = 'itinerary-list';
            groupEl.appendChild(undatedList);
            body.appendChild(groupEl);
            bindItineraryListDrag(undatedList);
            return undatedList;
        }
        let dateEl = sectionEl.querySelector('.itinerary-section-date[data-date="' + dateKey + '"]');
        if (dateEl) {
            return dateEl.querySelector('.itinerary-list');
        }
        const sectionId = sectionEl.getAttribute('data-section-id') || '';
        const body = sectionEl.querySelector('.itinerary-section-body');
        if (!body) {
            return null;
        }
        dateEl = document.createElement('div');
        dateEl.className = sectionDateGroupClasses(dateKey);
        dateEl.setAttribute('data-date', dateKey);

        const head = document.createElement('div');
        head.className = 'itinerary-section-date-head';
        const title = document.createElement('h4');
        title.textContent = formatSectionDateLabel(dateKey);
        head.appendChild(title);
        if (canEdit) {
            const add = document.createElement('a');
            add.className = 'itinerary-section-add-btn';
            add.href = 'item-edit.php?trip=' + encodeURIComponent(tripId)
                + '&section=' + encodeURIComponent(sectionId)
                + '&date=' + encodeURIComponent(dateKey);
            add.setAttribute('aria-label', labelAdd);
            add.setAttribute('title', labelAdd);
            add.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14"/><path d="M5 12h14"/></svg>';
            head.appendChild(add);
        }
        dateEl.appendChild(head);

        const list = document.createElement('ul');
        list.className = 'itinerary-list';
        dateEl.appendChild(list);
        insertSectionDateGroup(body, dateEl, dateKey);
        bindItineraryListDrag(list);
        return list;
    }

    function resolveSectionDropTarget(sectionEl, row) {
        const itemDate = row.getAttribute('data-item-date') || '';
        return ensureSectionDateGroup(sectionEl, itemDate);
    }

    function expandNamedSection(sectionEl) {
        if (!sectionEl.classList.contains('is-collapsed')) {
            return;
        }
        sectionEl.classList.remove('is-collapsed');
        const toggle = sectionEl.querySelector('.itinerary-section-toggle');
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'true');
            toggle.setAttribute('aria-label', labelCollapseSection);
            toggle.setAttribute('title', labelCollapseSection);
        }
    }

    function clearSectionHeadDropHints() {
        root.querySelectorAll('.itinerary-section-head--drop-hint').forEach((head) => {
            head.classList.remove('itinerary-section-head--drop-hint');
        });
    }

    function onSectionHeadDragOver(e) {
        if (!draggedRow || draggedSection) {
            return;
        }
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
    }

    function onSectionHeadDragEnter(e) {
        if (!draggedRow || draggedSection) {
            return;
        }
        e.preventDefault();
        e.currentTarget.classList.add('itinerary-section-head--drop-hint');
    }

    function onSectionHeadDragLeave(e) {
        const head = e.currentTarget;
        if (!head.contains(e.relatedTarget)) {
            head.classList.remove('itinerary-section-head--drop-hint');
        }
    }

    function onSectionHeadDrop(e) {
        e.preventDefault();
        const head = e.currentTarget;
        head.classList.remove('itinerary-section-head--drop-hint');
        if (!draggedRow || draggedSection) {
            return;
        }
        const sectionEl = head.closest('.itinerary-section[data-section-id]');
        if (!sectionEl) {
            return;
        }
        const list = resolveSectionDropTarget(sectionEl, draggedRow);
        if (list) {
            const itemDate = draggedRow.getAttribute('data-item-date') || '';
            list.appendChild(draggedRow);
            if (itemDate !== '') {
                draggedRow.setAttribute('data-item-date', itemDate);
            }
        }
        expandNamedSection(sectionEl);
        reconcileItemSectionPlacement(draggedRow);
    }

    function collectOrder() {
        const sections = [];
        root.querySelectorAll('.itinerary-section[data-section-id]').forEach((sectionEl) => {
            const sectionId = sectionEl.getAttribute('data-section-id');
            if (!sectionId) {
                return;
            }
            const itemsByDate = new Map();
            sectionEl.querySelectorAll('.itinerary-section-date[data-date]').forEach((dateEl) => {
                const containerDate = dateEl.getAttribute('data-date') || '';
                dateEl.querySelectorAll('.itinerary-list > li.itinerary-item-row').forEach((li) => {
                    const itemId = li.getAttribute('data-item-id');
                    if (!itemId) {
                        return;
                    }
                    let effectiveDate = containerDate;
                    if (effectiveDate === '') {
                        effectiveDate = li.getAttribute('data-item-date') || '';
                    }
                    const key = effectiveDate === '' ? '' : effectiveDate;
                    if (!itemsByDate.has(key)) {
                        itemsByDate.set(key, []);
                    }
                    itemsByDate.get(key).push(itemId);
                });
            });
            itemsByDate.forEach((items, dateKey) => {
                sections.push({
                    section_id: sectionId,
                    date: dateKey === '' ? null : dateKey,
                    items,
                });
            });
        });
        root.querySelectorAll('.itinerary-day[data-date]:not(.itinerary-section)').forEach((block) => {
            const rawDate = block.getAttribute('data-date');
            const date = rawDate === '' || rawDate === null ? null : rawDate;
            const items = Array.from(block.querySelectorAll('.itinerary-list > li.itinerary-item-row'))
                .map((li) => li.getAttribute('data-item-id'))
                .filter(Boolean);
            sections.push({ date, section_id: null, items });
        });
        return sections;
    }

    function getNamedSections() {
        const wrap = document.getElementById('itinerary-sections');
        if (!wrap) {
            return [];
        }
        return Array.from(wrap.querySelectorAll('.itinerary-section[data-section-id]'));
    }

    function getSectionAfterElement(y) {
        const sections = getNamedSections().filter((section) => !section.classList.contains('is-section-dragging'));
        let closest = { offset: Number.NEGATIVE_INFINITY, element: null };
        for (const section of sections) {
            const box = section.getBoundingClientRect();
            const offset = y - box.top - box.height / 2;
            if (offset < 0 && offset > closest.offset) {
                closest = { offset, element: section };
            }
        }
        return closest.element;
    }

    function collectSectionOrder() {
        return getNamedSections()
            .map((section) => section.getAttribute('data-section-id'))
            .filter(Boolean);
    }

    async function saveSectionOrder() {
        if (sectionSaving) {
            pendingSectionSave = true;
            return;
        }
        sectionSaving = true;
        setStatus('Saving…', false);
        try {
            const res = await fetch(sectionReorderUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ trip_id: tripId, order: collectSectionOrder() }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Could not save order');
            }
            setStatus('', false);
            if (window.womgoOffline && typeof window.womgoOffline.refreshIfSaved === 'function') {
                window.womgoOffline.refreshIfSaved();
            }
        } catch (err) {
            setStatus(err instanceof Error ? err.message : 'Could not save order', true);
        } finally {
            sectionSaving = false;
            if (pendingSectionSave) {
                pendingSectionSave = false;
                saveSectionOrder();
            }
        }
    }

    function queueSectionSave() {
        if (sectionSaveTimer !== null) {
            clearTimeout(sectionSaveTimer);
        }
        sectionSaveTimer = setTimeout(() => {
            sectionSaveTimer = null;
            saveSectionOrder();
        }, 350);
    }

    function setStatus(message, isError) {
        const el = root.querySelector('.itinerary-reorder-status');
        if (!el) {
            return;
        }
        el.textContent = message;
        el.hidden = message === '';
        el.classList.toggle('itinerary-reorder-status--err', Boolean(isError));
    }

    async function saveOrder() {
        if (saving) {
            pendingSave = true;
            return;
        }
        saving = true;
        setStatus('Saving…', false);
        try {
            const res = await fetch(reorderUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ trip_id: tripId, order: collectOrder() }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok || !data.ok) {
                throw new Error(data.error || 'Could not save order');
            }
            setStatus('', false);
            if (window.womgoOffline && typeof window.womgoOffline.refreshIfSaved === 'function') {
                window.womgoOffline.refreshIfSaved();
            }
        } catch (err) {
            setStatus(err instanceof Error ? err.message : 'Could not save order', true);
        } finally {
            saving = false;
            if (pendingSave) {
                pendingSave = false;
                saveOrder();
            }
        }
    }

    function queueSave() {
        if (saveTimer !== null) {
            clearTimeout(saveTimer);
        }
        saveTimer = setTimeout(() => {
            saveTimer = null;
            saveOrder();
        }, 350);
    }

    function onDragOver(e) {
        if (!draggedRow || draggedSection) {
            return;
        }
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        const list = zoneList(e.currentTarget);
        if (!list) {
            return;
        }
        const hasOthers = list.querySelector(':scope > li.itinerary-item-row:not(.is-dragging)') !== null;
        if (!hasOthers) {
            // Empty target (or only contains the item being dragged): allow a
            // drop here, but don't yank the row in just because the cursor
            // passed over it. The actual move happens on drop.
            return;
        }
        const after = getDragAfterElement(list, e.clientY);
        if (after === null) {
            list.appendChild(draggedRow);
        } else {
            list.insertBefore(draggedRow, after);
        }
    }

    function onDrop(e) {
        if (!draggedRow || draggedSection) {
            return;
        }
        e.preventDefault();
        const list = zoneList(e.currentTarget);
        if (list) {
            // For empty/edge targets the hover handler intentionally left the
            // row in place, so move it here now.
            if (!list.contains(draggedRow)) {
                list.appendChild(draggedRow);
            }
            list.classList.remove('itinerary-list--drop-hint');
        }
    }

    function onDragEnter(e) {
        if (!draggedRow || draggedSection) {
            return;
        }
        e.preventDefault();
        const list = zoneList(e.currentTarget);
        if (list) {
            list.classList.add('itinerary-list--drop-hint');
        }
    }

    function onDragLeave(e) {
        const zone = e.currentTarget;
        if (!zone.contains(e.relatedTarget)) {
            const list = zoneList(zone);
            if (list) {
                list.classList.remove('itinerary-list--drop-hint');
            }
        }
    }

    function clearDragFromHandle() {
        dragFromHandle = false;
        dragSectionFromHandle = false;
        if (!draggedSection) {
            root.querySelectorAll('.itinerary-section[data-section-id]').forEach((s) => {
                s.draggable = false;
            });
        }
    }

    function placeDraggedRowInZone(zone, clientY) {
        if (!draggedRow) {
            return;
        }
        const list = zoneList(zone);
        if (!list) {
            return;
        }
        root.querySelectorAll('.itinerary-list--drop-hint').forEach((l) => {
            l.classList.remove('itinerary-list--drop-hint');
        });
        list.classList.add('itinerary-list--drop-hint');
        const after = getDragAfterElement(list, clientY);
        if (after === null) {
            list.appendChild(draggedRow);
        } else {
            list.insertBefore(draggedRow, after);
        }
    }

    // The browser's native HTML5 drag-and-drop (dragstart/dragover/drop) is
    // unreliable across devices: it never fires for touch, and on desktop it is
    // finicky about which element you grab. We replace it with a single
    // pointer-events implementation that works identically for mouse, touch and
    // pen, driving the same reorder/save logic. Dragging is initiated only from
    // the drag handle (which has touch-action:none), so normal scrolling and
    // text selection over items keep working.
    function setupPointerDrag(row, handle) {
        let dragging = false;
        let startX = 0;
        let startY = 0;
        let lastClientY = 0;
        let scrollRAF = null;
        let activePointerId = null;
        let holdTimer = null;
        let didMove = false;
        let sectionHeadTarget = null;
        const THRESHOLD = 6;
        // Press-and-hold on the handle lifts the item (shows the "picked up"
        // state) before any movement, like a mobile reorder.
        const HOLD_MS = 200;

        function autoScrollTick() {
            scrollRAF = null;
            if (!dragging) {
                return;
            }
            // Only scroll once the item is actually being moved — never for a
            // stationary press-and-hold (which would otherwise jump the page
            // when the handle sits near a viewport edge).
            if (didMove) {
                const margin = 72;
                const speed = 14;
                if (lastClientY < margin) {
                    window.scrollBy(0, -speed);
                } else if (lastClientY > window.innerHeight - margin) {
                    window.scrollBy(0, speed);
                }
            }
            scrollRAF = requestAnimationFrame(autoScrollTick);
        }

        function begin() {
            if (holdTimer !== null) {
                clearTimeout(holdTimer);
                holdTimer = null;
            }
            dragging = true;
            draggedRow = row;
            row.classList.add('is-dragging');
            root.classList.add('itinerary-root--dragging');
            // Light haptic feedback on devices that support it, to reinforce
            // that the item is now picked up.
            if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function') {
                navigator.vibrate(15);
            }
            if (scrollRAF === null) {
                scrollRAF = requestAnimationFrame(autoScrollTick);
            }
        }

        function end() {
            window.removeEventListener('pointermove', onMove);
            window.removeEventListener('pointerup', end);
            window.removeEventListener('pointercancel', end);
            if (holdTimer !== null) {
                clearTimeout(holdTimer);
                holdTimer = null;
            }
            if (activePointerId !== null) {
                try {
                    handle.releasePointerCapture(activePointerId);
                } catch (err) {
                    // pointer already released
                }
                activePointerId = null;
            }
            if (scrollRAF !== null) {
                cancelAnimationFrame(scrollRAF);
                scrollRAF = null;
            }
            if (!dragging) {
                return;
            }
            dragging = false;
            row.classList.remove('is-dragging');
            // If released on a section header, move the item into that section,
            // keeping its date (placed under the matching date group, or the
            // undated group when the item has no date).
            if (sectionHeadTarget) {
                const sectionEl = sectionHeadTarget.closest('.itinerary-section[data-section-id]');
                if (sectionEl) {
                    const list = resolveSectionDropTarget(sectionEl, row);
                    if (list) {
                        list.appendChild(row);
                    }
                    expandNamedSection(sectionEl);
                    didMove = true;
                }
            }
            sectionHeadTarget = null;
            clearSectionHeadDropHints();
            reconcileItemSectionPlacement(row);
            draggedRow = null;
            root.classList.remove('itinerary-root--dragging');
            root.querySelectorAll('.itinerary-list--drop-hint').forEach((l) => {
                l.classList.remove('itinerary-list--drop-hint');
            });
            // Only persist if the item actually moved (a plain press-and-release
            // that lifted but didn't reposition shouldn't trigger a save).
            if (didMove) {
                queueSave();
            }
        }

        function onMove(e) {
            lastClientY = e.clientY;
            if (!dragging) {
                const dx = e.clientX - startX;
                const dy = e.clientY - startY;
                if (dx * dx + dy * dy < THRESHOLD * THRESHOLD) {
                    return;
                }
                begin();
            }
            // Stop page scrolling / text selection while dragging.
            e.preventDefault();
            didMove = true;
            // Hide the lifted row for the hit-test so we find what's underneath
            // it. Restored synchronously, so it never visibly flickers.
            row.style.visibility = 'hidden';
            const el = document.elementFromPoint(e.clientX, e.clientY);
            row.style.visibility = '';
            if (!el) {
                return;
            }
            // Dropping onto a section header drops the item into that section
            // (keeping its date). Highlight the header and defer the actual move
            // to release, so the row doesn't jump while merely passing over it.
            const head = el.closest('.itinerary-section-head');
            if (head && head.closest('.itinerary-section[data-section-id]')) {
                sectionHeadTarget = head;
                root.querySelectorAll('.itinerary-list--drop-hint').forEach((l) => {
                    l.classList.remove('itinerary-list--drop-hint');
                });
                clearSectionHeadDropHints();
                head.classList.add('itinerary-section-head--drop-hint');
                return;
            }
            sectionHeadTarget = null;
            clearSectionHeadDropHints();
            const zone = el.closest('.itinerary-day, .itinerary-section-date');
            if (zone) {
                placeDraggedRowInZone(zone, e.clientY);
            }
        }

        handle.addEventListener('pointerdown', (e) => {
            // Primary button / single contact only.
            if (e.button !== undefined && e.button !== 0) {
                return;
            }
            e.preventDefault();
            activePointerId = e.pointerId;
            startX = e.clientX;
            startY = e.clientY;
            lastClientY = e.clientY;
            dragging = false;
            didMove = false;
            // Lift the item after a short hold even if the pointer hasn't moved,
            // so it visibly looks picked up before dragging.
            if (holdTimer !== null) {
                clearTimeout(holdTimer);
            }
            holdTimer = setTimeout(() => {
                holdTimer = null;
                if (!dragging) {
                    begin();
                }
            }, HOLD_MS);
            // Capture keeps touch gestures glued to the handle; we still listen
            // on window so mouse moves (which have no implicit capture) and any
            // capture failures are covered.
            try {
                handle.setPointerCapture(activePointerId);
            } catch (err) {
                // capture unsupported; window listeners still catch moves
            }
            window.addEventListener('pointermove', onMove);
            window.addEventListener('pointerup', end);
            window.addEventListener('pointercancel', end);
        });
    }

    function openItemEdit(row) {
        const id = row.getAttribute('data-item-id');
        if (!id) {
            return;
        }
        // Persist scroll the same way trip-scroll-restore expects, so returning
        // from the editor keeps the position.
        try {
            const tid = new URLSearchParams(window.location.search).get('id');
            if (tid) {
                sessionStorage.setItem(
                    'womgo-trip-scroll-' + tid,
                    JSON.stringify({ y: window.scrollY, at: Date.now() }),
                );
            }
        } catch (e) {
            // ignore quota / private mode
        }
        window.location.href = 'item-edit.php?id=' + encodeURIComponent(id);
    }

    // Press-and-hold the item header to jump straight into edit mode (touch + mouse).
    function setupLongPressEdit(row) {
        const surface = row.querySelector('.itinerary-item-summary');
        if (!surface) {
            return;
        }
        const LONG_PRESS_MS = 500;
        const MOVE_TOLERANCE = 10;
        let timer = null;
        let startX = 0;
        let startY = 0;
        let triggered = false;

        function cancel() {
            if (timer !== null) {
                clearTimeout(timer);
                timer = null;
            }
        }

        function onControl(target) {
            return target && target.closest && target.closest('a, button, .itinerary-drag-handle');
        }

        function start(x, y, target) {
            if (onControl(target)) {
                return;
            }
            triggered = false;
            startX = x;
            startY = y;
            cancel();
            timer = setTimeout(() => {
                timer = null;
                triggered = true;
                openItemEdit(row);
            }, LONG_PRESS_MS);
        }

        function move(x, y) {
            if (timer === null) {
                return;
            }
            const dx = x - startX;
            const dy = y - startY;
            if (dx * dx + dy * dy > MOVE_TOLERANCE * MOVE_TOLERANCE) {
                cancel();
            }
        }

        surface.addEventListener('touchstart', (e) => {
            if (e.touches.length !== 1) {
                cancel();
                return;
            }
            const t = e.touches[0];
            start(t.clientX, t.clientY, e.target);
        }, { passive: true });
        surface.addEventListener('touchmove', (e) => {
            if (e.touches.length) {
                const t = e.touches[0];
                move(t.clientX, t.clientY);
            }
        }, { passive: true });
        surface.addEventListener('touchend', cancel);
        surface.addEventListener('touchcancel', cancel);

        surface.addEventListener('mousedown', (e) => {
            if (e.button !== 0) {
                return;
            }
            start(e.clientX, e.clientY, e.target);
        });
        surface.addEventListener('mousemove', (e) => move(e.clientX, e.clientY));
        surface.addEventListener('mouseup', cancel);
        surface.addEventListener('mouseleave', cancel);

        // Swallow the click that fires right after a long press so the item
        // doesn't also toggle open/selected as we navigate away.
        surface.addEventListener('click', (e) => {
            if (triggered) {
                e.preventDefault();
                e.stopPropagation();
                triggered = false;
            }
        }, true);

        // Stop the native long-press menu from interrupting the hold, but leave
        // real controls (links, buttons) right-clickable.
        surface.addEventListener('contextmenu', (e) => {
            if (!onControl(e.target)) {
                e.preventDefault();
            }
        });
    }

    loadTypeFilters();
    applyAddedTypeFromUrl();
    loadEarlierDaysPreference();
    loadPastDaysPreference();
    syncFilterButtons();
    syncEarlierToggleButton();
    syncPastToggleButton();
    applyTypeFilters();
    expandUnratedItemsForRating();
    cleanAddedTypeFromUrl();

    function scrollToFocusDay() {
        if (!focusDate) {
            return;
        }
        const el = document.getElementById('itinerary-day-' + focusDate);
        if (el && !el.hidden) {
            el.scrollIntoView({ block: 'start', behavior: 'auto' });
        }
    }

    function revealItemRow(row) {
        if (!row) {
            return;
        }
        const itemDate = row.getAttribute('data-item-date') || '';
        const day = row.closest('.itinerary-day[data-date]');
        if (day && isEarlierDayCollapsed(day)) {
            showEarlierDays = true;
            saveEarlierDaysPreference();
            syncEarlierToggleButton();
            applyTypeFilters();
        }
        if (day && isPastDayCollapsed(day)) {
            showPastDays = true;
            savePastDaysPreference();
            syncPastToggleButton();
            applyTypeFilters();
        }
        const sectionDate = row.closest('.itinerary-section-date[data-date]');
        if (sectionDate && sectionDate.classList.contains('itinerary-section-date--past')) {
            const isFocusOrLater = focusDate && itemDate !== '' && itemDate >= focusDate;
            if (collapsePast && !showPastDays && !isFocusOrLater) {
                showPastDays = true;
                savePastDaysPreference();
                syncPastToggleButton();
                applyTypeFilters();
            }
        }
        const section = row.closest('.itinerary-section[data-section-id]');
        if (section) {
            expandNamedSection(section);
        }
    }

    function scrollToItineraryItem(itemId) {
        if (!itemId) {
            return false;
        }
        const row = root.querySelector('.itinerary-item-row[data-item-id="' + itemId + '"]');
        if (!row) {
            return false;
        }
        revealItemRow(row);
        const details = row.querySelector('details.itinerary-item');
        if (details) {
            details.open = true;
        }
        requestAnimationFrame(function () {
            row.scrollIntoView({ behavior: 'smooth', block: 'center' });
            row.classList.add('itinerary-item-row--flash');
            setTimeout(function () {
                row.classList.remove('itinerary-item-row--flash');
            }, 2000);
        });
        return true;
    }

    window.womgoScrollToItineraryItem = scrollToItineraryItem;

    function scrollToHashItem() {
        const match = window.location.hash.match(/^#itinerary-item-(.+)$/);
        if (!match) {
            return;
        }
        scrollToItineraryItem(decodeURIComponent(match[1]));
    }

    if (focusDate) {
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                if (window.location.hash.indexOf('#itinerary-item-') === 0) {
                    scrollToHashItem();
                } else {
                    scrollToFocusDay();
                }
            });
        });
    } else if (window.location.hash.indexOf('#itinerary-item-') === 0) {
        requestAnimationFrame(function () {
            requestAnimationFrame(scrollToHashItem);
        });
    }

    const earlierToggle = document.getElementById('itineraryEarlierToggle');
    if (earlierToggle) {
        earlierToggle.addEventListener('click', () => {
            showEarlierDays = !showEarlierDays;
            saveEarlierDaysPreference();
            syncEarlierToggleButton();
            applyTypeFilters();
            expandUnratedItemsForRating();
        });
    }

    const pastToggle = document.getElementById('itineraryPastToggle');
    if (pastToggle) {
        pastToggle.addEventListener('click', () => {
            showPastDays = !showPastDays;
            savePastDaysPreference();
            syncPastToggleButton();
            applyTypeFilters();
            expandUnratedItemsForRating();
        });
    }

    root.querySelectorAll('.itinerary-type-filter').forEach((btn) => {
        btn.addEventListener('click', () => {
            const type = btn.getAttribute('data-type');
            if (!type || !allTypes.includes(type)) {
                return;
            }
            if (activeTypes.has(type)) {
                activeTypes.delete(type);
            } else {
                activeTypes.add(type);
            }
            saveTypeFilters();
            syncFilterButtons();
            applyTypeFilters();
            expandUnratedItemsForRating();
        });
    });

    if (canEdit) {
    getLists().forEach((list) => {
        bindItineraryListDrag(list);
    });

    window.addEventListener('mouseup', clearDragFromHandle);
    window.addEventListener('touchend', clearDragFromHandle);

    root.querySelectorAll('.itinerary-item-row').forEach((row) => {
        const handle = row.querySelector('.itinerary-drag-handle');
        if (!handle) {
            return;
        }

        // Disable native HTML5 drag on items; reordering is handled entirely by
        // the pointer-events implementation below so it behaves identically on
        // mouse and touch.
        row.draggable = false;

        handle.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
        });

        setupPointerDrag(row, handle);
    });

    root.querySelectorAll('.itinerary-section-head').forEach((head) => {
        head.addEventListener('dragover', onSectionHeadDragOver);
        head.addEventListener('dragenter', onSectionHeadDragEnter);
        head.addEventListener('dragleave', onSectionHeadDragLeave);
        head.addEventListener('drop', onSectionHeadDrop);
    });

    const sectionsWrap = document.getElementById('itinerary-sections');
    if (sectionsWrap) {
        sectionsWrap.querySelectorAll('.itinerary-section-drag-handle').forEach((handle) => {
            handle.addEventListener('mousedown', (e) => {
                e.stopPropagation();
                dragSectionFromHandle = true;
                const section = handle.closest('.itinerary-section[data-section-id]');
                if (section) {
                    section.draggable = true;
                }
            });
            handle.addEventListener('touchstart', (e) => {
                e.stopPropagation();
                dragSectionFromHandle = true;
                const section = handle.closest('.itinerary-section[data-section-id]');
                if (section) {
                    section.draggable = true;
                }
            }, { passive: true });
            handle.addEventListener('click', (e) => {
                e.preventDefault();
                e.stopPropagation();
            });
        });

        sectionsWrap.addEventListener('dragstart', (e) => {
            if (draggedRow) {
                return;
            }
            const section = e.target.closest('.itinerary-section[data-section-id]');
            if (!section || !dragSectionFromHandle) {
                e.preventDefault();
                return;
            }
            draggedSection = section;
            section.classList.add('is-section-dragging');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', section.getAttribute('data-section-id') || '');
            root.classList.add('itinerary-root--section-dragging');
        });

        sectionsWrap.addEventListener('dragover', (e) => {
            if (!draggedSection) {
                return;
            }
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            const after = getSectionAfterElement(e.clientY);
            if (after === null) {
                sectionsWrap.appendChild(draggedSection);
            } else if (after !== draggedSection) {
                sectionsWrap.insertBefore(draggedSection, after);
            }
        });

        sectionsWrap.addEventListener('drop', (e) => {
            if (draggedSection) {
                e.preventDefault();
            }
        });

        sectionsWrap.addEventListener('dragend', () => {
            dragSectionFromHandle = false;
            if (!draggedSection) {
                return;
            }
            draggedSection.classList.remove('is-section-dragging');
            draggedSection.draggable = false;
            draggedSection = null;
            root.classList.remove('itinerary-root--section-dragging');
            queueSectionSave();
        });
    }

    root.querySelectorAll('.itinerary-item-row').forEach((row) => {
        setupLongPressEdit(row);
    });
    }

    root.querySelectorAll('.itinerary-item--no-expand').forEach((details) => {
        const summary = details.querySelector('.itinerary-item-summary');
        if (!summary) {
            return;
        }
        summary.addEventListener('click', (e) => {
            if (e.target.closest('.itinerary-item-edit, .itinerary-drag-handle, a')) {
                return;
            }
            e.preventDefault();
            details.classList.toggle('is-selected');
        });
    });

    function loadCollapsedSections() {
        try {
            const raw = window.localStorage.getItem(sectionCollapseStorageKey);
            const parsed = raw ? JSON.parse(raw) : [];
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) {
            return [];
        }
    }

    function saveCollapsedSections(ids) {
        try {
            window.localStorage.setItem(sectionCollapseStorageKey, JSON.stringify(ids));
        } catch (e) {
            // ignore quota / private mode
        }
    }

    const collapsedSections = loadCollapsedSections();

    function setNamedSectionCollapsed(section, isCollapsed, persist) {
        const sectionId = section.getAttribute('data-section-id');
        const toggle = section.querySelector('.itinerary-section-toggle');
        section.classList.toggle('is-collapsed', isCollapsed);
        if (toggle) {
            toggle.setAttribute('aria-expanded', isCollapsed ? 'false' : 'true');
            toggle.setAttribute('aria-label', isCollapsed ? labelExpandSection : labelCollapseSection);
            toggle.setAttribute('title', isCollapsed ? labelExpandSection : labelCollapseSection);
        }
        if (!persist) {
            return;
        }
        const index = collapsedSections.indexOf(sectionId);
        if (isCollapsed && index === -1) {
            collapsedSections.push(sectionId);
        } else if (!isCollapsed && index !== -1) {
            collapsedSections.splice(index, 1);
        }
        saveCollapsedSections(collapsedSections);
    }

    root.querySelectorAll('.itinerary-section[data-section-id]').forEach((section) => {
        const sectionId = section.getAttribute('data-section-id');
        if (collapsedSections.indexOf(sectionId) !== -1) {
            setNamedSectionCollapsed(section, true, false);
        }
        const head = section.querySelector('.itinerary-section-head');
        if (!head) {
            return;
        }
        head.addEventListener('click', (e) => {
            if (e.target.closest('.itinerary-section-edit, .itinerary-section-add-btn, .itinerary-section-drag-handle')) {
                return;
            }
            setNamedSectionCollapsed(section, !section.classList.contains('is-collapsed'), true);
        });
    });

    if (typeof window.womgoRestoreTripScroll === 'function' && !focusDate) {
        requestAnimationFrame(function () {
            requestAnimationFrame(window.womgoRestoreTripScroll);
        });
    }
})();
