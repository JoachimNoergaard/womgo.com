(function () {
    const root = document.getElementById('itinerary-root');
    if (!root) {
        return;
    }

    const tripId = root.dataset.tripId || '';
    const reorderUrl = root.dataset.reorderUrl || 'trip-items-reorder.php';
    const canEdit = root.dataset.canEdit === '1';
    const filterStorageKey = 'womgo-itinerary-type-filter-' + tripId;
    const pastStorageKey = 'womgo-itinerary-show-past-' + tripId;
    const collapsePast = root.dataset.collapsePast === '1';
    const pastDayCount = parseInt(root.dataset.pastDayCount || '0', 10) || 0;
    const allTypes = ['transport', 'accommodation', 'restaurant', 'activity', 'other'];
    let activeTypes = new Set(allTypes);
    let showPastDays = false;
    let draggedRow = null;
    let dragFromHandle = false;
    let saveTimer = null;
    let saving = false;
    let pendingSave = false;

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
            ? (n === 1 ? 'Hide past day' : 'Hide past days')
            : (n === 1 ? 'Show 1 past day' : 'Show ' + n + ' past days');
        btn.textContent = label;
        btn.setAttribute('aria-expanded', showPastDays ? 'true' : 'false');
    }

    function isPastDayCollapsed(day) {
        return collapsePast && day.classList.contains('itinerary-day--past') && !showPastDays;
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
            day.hidden = isPastDayCollapsed(day) || visible === 0;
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

    function collectOrder() {
        const sections = [];
        root.querySelectorAll('.itinerary-day').forEach((day) => {
            const rawDate = day.getAttribute('data-date');
            const date = rawDate === '' || rawDate === null ? null : rawDate;
            const items = Array.from(day.querySelectorAll('.itinerary-list > li.itinerary-item-row'))
                .map((li) => li.getAttribute('data-item-id'))
                .filter(Boolean);
            sections.push({ date, items });
        });
        return sections;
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
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
        if (!draggedRow) {
            return;
        }
        const list = e.currentTarget;
        const after = getDragAfterElement(list, e.clientY);
        if (after === null) {
            list.appendChild(draggedRow);
        } else {
            list.insertBefore(draggedRow, after);
        }
    }

    function onDrop(e) {
        e.preventDefault();
        e.currentTarget.classList.remove('itinerary-list--drop-hint');
    }

    function onDragEnter(e) {
        e.preventDefault();
        e.currentTarget.classList.add('itinerary-list--drop-hint');
    }

    function onDragLeave(e) {
        const list = e.currentTarget;
        if (!list.contains(e.relatedTarget)) {
            list.classList.remove('itinerary-list--drop-hint');
        }
    }

    function clearDragFromHandle() {
        dragFromHandle = false;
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

    // Press-and-hold an item to jump straight into edit mode (touch + mouse).
    // Covers both the collapsed summary and the expanded body.
    function setupLongPressEdit(row) {
        const surface = row.querySelector('details.itinerary-item');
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
    loadPastDaysPreference();
    syncFilterButtons();
    syncPastToggleButton();
    applyTypeFilters();
    cleanAddedTypeFromUrl();

    const pastToggle = document.getElementById('itineraryPastToggle');
    if (pastToggle) {
        pastToggle.addEventListener('click', () => {
            showPastDays = !showPastDays;
            savePastDaysPreference();
            syncPastToggleButton();
            applyTypeFilters();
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
        });
    });

    if (canEdit) {
    getLists().forEach((list) => {
        list.addEventListener('dragover', onDragOver);
        list.addEventListener('dragenter', onDragEnter);
        list.addEventListener('dragleave', onDragLeave);
        list.addEventListener('drop', onDrop);
    });

    window.addEventListener('mouseup', clearDragFromHandle);
    window.addEventListener('touchend', clearDragFromHandle);

    root.querySelectorAll('.itinerary-item-row').forEach((row) => {
        const handle = row.querySelector('.itinerary-drag-handle');
        if (!handle) {
            return;
        }

        handle.addEventListener('mousedown', (e) => {
            e.stopPropagation();
            dragFromHandle = true;
        });
        handle.addEventListener('touchstart', (e) => {
            e.stopPropagation();
            dragFromHandle = true;
        }, { passive: true });
        handle.addEventListener('click', (e) => {
            e.preventDefault();
            e.stopPropagation();
        });

        row.addEventListener('dragstart', (e) => {
            if (!dragFromHandle) {
                e.preventDefault();
                return;
            }
            draggedRow = row;
            row.classList.add('is-dragging');
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', row.getAttribute('data-item-id') || '');
            root.classList.add('itinerary-root--dragging');
        });

        row.addEventListener('dragend', () => {
            dragFromHandle = false;
            row.classList.remove('is-dragging');
            draggedRow = null;
            root.classList.remove('itinerary-root--dragging');
            getLists().forEach((list) => list.classList.remove('itinerary-list--drop-hint'));
            queueSave();
        });
    });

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

    if (typeof window.womgoRestoreTripScroll === 'function') {
        requestAnimationFrame(function () {
            requestAnimationFrame(window.womgoRestoreTripScroll);
        });
    }
})();
