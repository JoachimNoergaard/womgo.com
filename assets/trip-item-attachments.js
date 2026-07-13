(function () {
    'use strict';

    var root = document.getElementById('itinerary-root');
    var dialog = document.getElementById('itemAttachmentsDialog');
    var list = document.getElementById('itemAttachmentsList');
    var closeBtn = document.getElementById('itemAttachmentsClose');
    var currentSourceId = null;

    function clearList() {
        if (list) {
            list.innerHTML = '';
        }
    }

    if (dialog && list) {
        function openDialog(sourceId, repopulate) {
            if (repopulate !== false) {
                var source = document.getElementById(sourceId);
                if (!source) {
                    return;
                }

                var sourceList = source.querySelector('ul');
                if (!sourceList || !sourceList.children.length) {
                    return;
                }

                clearList();
                Array.prototype.forEach.call(sourceList.children, function (item) {
                    list.appendChild(item.cloneNode(true));
                });
            }

            currentSourceId = sourceId;
            dialog.dataset.attachmentsSource = sourceId;

            if (typeof dialog.showModal === 'function') {
                dialog.showModal();
            } else {
                dialog.setAttribute('open', '');
            }
        }

        function closeDialog(clear) {
            if (typeof dialog.close === 'function') {
                dialog.close();
            } else {
                dialog.removeAttribute('open');
            }
            if (clear !== false) {
                clearList();
                currentSourceId = null;
                delete dialog.dataset.attachmentsSource;
            }
        }

        function markViewed(link) {
            var item = link.closest('li');
            if (item) {
                item.classList.add('is-viewed');
            }
        }

        function handleOpenClick(e) {
            var btn = e.target.closest('.itinerary-see-attachments-btn');
            if (!btn) {
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            var sourceId = btn.getAttribute('data-attachments-source');
            if (sourceId) {
                openDialog(sourceId);
            }
        }

        var openTarget = root || document;
        openTarget.addEventListener('click', handleOpenClick, true);

        list.addEventListener('click', function (e) {
            var link = e.target.closest('a.itinerary-attachment-link');
            if (link) {
                markViewed(link);
            }
        });

        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                closeDialog();
            });
        }

        dialog.addEventListener('cancel', function (e) {
            e.preventDefault();
            closeDialog();
        });

        window.womgoItemAttachments = {
            isOpen: function () {
                return dialog.open === true;
            },
            getSourceId: function () {
                return currentSourceId;
            },
            suspend: function () {
                closeDialog(false);
            },
            resume: function (sourceId) {
                if (!sourceId) {
                    sourceId = currentSourceId;
                }
                if (!sourceId) {
                    return;
                }
                openDialog(sourceId, false);
            },
        };
    }

    if (!root || root.dataset.canEdit !== '1') {
        return;
    }

    var uploadUrl = root.dataset.attachmentUploadUrl || 'trip-item-attachment-upload.php';
    var labelDrop = root.dataset.labelDropAttachments || 'Drop files to attach';
    var labelUploading = root.dataset.labelUploadingAttachments || 'Uploading…';
    var labelUploadFailed = root.dataset.labelUploadAttachmentsFailed || 'Could not upload files';
    var desktopMq = window.matchMedia('(min-width: 768px)');
    var activeDropRow = null;
    var uploadingRow = null;

    function isDesktop() {
        return desktopMq.matches;
    }

    function hasFiles(dataTransfer) {
        if (!dataTransfer || !dataTransfer.types) {
            return false;
        }
        return Array.prototype.indexOf.call(dataTransfer.types, 'Files') !== -1;
    }

    function clearDropTarget(row) {
        if (!row) {
            return;
        }
        row.classList.remove('is-attachment-drop-target');
        var hint = row.querySelector('.itinerary-attachment-drop-hint');
        if (hint) {
            hint.remove();
        }
        if (activeDropRow === row) {
            activeDropRow = null;
        }
    }

    function setDropTarget(row) {
        if (activeDropRow && activeDropRow !== row) {
            clearDropTarget(activeDropRow);
        }
        activeDropRow = row;
        row.classList.add('is-attachment-drop-target');
        if (!row.querySelector('.itinerary-attachment-drop-hint')) {
            var hint = document.createElement('div');
            hint.className = 'itinerary-attachment-drop-hint';
            hint.setAttribute('aria-hidden', 'true');
            hint.textContent = labelDrop;
            row.appendChild(hint);
        }
    }

    function clearUploadState(row) {
        if (!row) {
            return;
        }
        row.classList.remove('is-attachment-uploading');
        row.removeAttribute('aria-busy');
        var status = row.querySelector('.itinerary-attachment-upload-status');
        if (status) {
            status.remove();
        }
        if (uploadingRow === row) {
            uploadingRow = null;
        }
    }

    function setUploadState(row, message, isError) {
        uploadingRow = row;
        row.classList.add('is-attachment-uploading');
        row.setAttribute('aria-busy', 'true');
        var status = row.querySelector('.itinerary-attachment-upload-status');
        if (!status) {
            status = document.createElement('div');
            status.className = 'itinerary-attachment-upload-status';
            status.setAttribute('role', 'status');
            row.appendChild(status);
        }
        status.textContent = message;
        status.classList.toggle('itinerary-attachment-upload-status--err', Boolean(isError));
    }

    function saveTripScroll() {
        var tripId = root.dataset.tripId || '';
        if (tripId === '') {
            return;
        }
        try {
            sessionStorage.setItem(
                'womgo-trip-scroll-' + tripId,
                JSON.stringify({ y: window.scrollY, at: Date.now() }),
            );
        } catch (e) {
            // ignore quota / private mode
        }
    }

    function uploadFiles(row, files) {
        if (!files || files.length === 0 || uploadingRow) {
            return;
        }

        var itemId = row.getAttribute('data-item-id') || '';
        if (itemId === '') {
            return;
        }

        clearDropTarget(row);
        setUploadState(row, labelUploading, false);

        var formData = new FormData();
        formData.append('item_id', itemId);
        Array.prototype.forEach.call(files, function (file) {
            formData.append('attachments[]', file);
        });

        fetch(uploadUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: formData,
        })
            .then(function (res) {
                return res.json().catch(function () {
                    return {};
                }).then(function (data) {
                    if (!res.ok || !data.ok) {
                        throw new Error((data && data.error) || labelUploadFailed);
                    }
                    return data;
                });
            })
            .then(function () {
                var tripId = root.dataset.tripId || '';
                if (tripId !== '' && window.womgoOffline && typeof window.womgoOffline.markRefreshNeeded === 'function') {
                    window.womgoOffline.markRefreshNeeded(tripId);
                }
                saveTripScroll();
                window.location.reload();
            })
            .catch(function (err) {
                var message = err instanceof Error ? err.message : labelUploadFailed;
                clearUploadState(row);
                setUploadState(row, message, true);
                window.setTimeout(function () {
                    clearUploadState(row);
                }, 4000);
            });
    }

    function onRowDragEnter(e) {
        if (!isDesktop() || uploadingRow || !hasFiles(e.dataTransfer)) {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        setDropTarget(e.currentTarget);
    }

    function onRowDragOver(e) {
        if (!isDesktop() || uploadingRow || !hasFiles(e.dataTransfer)) {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        e.dataTransfer.dropEffect = 'copy';
        setDropTarget(e.currentTarget);
    }

    function onRowDragLeave(e) {
        var row = e.currentTarget;
        if (!hasFiles(e.dataTransfer) && activeDropRow !== row) {
            return;
        }
        if (row.contains(e.relatedTarget)) {
            return;
        }
        e.stopPropagation();
        clearDropTarget(row);
    }

    function onRowDrop(e) {
        if (!isDesktop() || uploadingRow || !hasFiles(e.dataTransfer)) {
            return;
        }
        e.preventDefault();
        e.stopPropagation();
        var row = e.currentTarget;
        clearDropTarget(row);
        uploadFiles(row, e.dataTransfer.files);
    }

    root.querySelectorAll('.itinerary-item-row').forEach(function (row) {
        row.addEventListener('dragenter', onRowDragEnter);
        row.addEventListener('dragover', onRowDragOver);
        row.addEventListener('dragleave', onRowDragLeave);
        row.addEventListener('drop', onRowDrop);
    });

    document.addEventListener('dragend', function () {
        if (activeDropRow) {
            clearDropTarget(activeDropRow);
        }
    });
})();
