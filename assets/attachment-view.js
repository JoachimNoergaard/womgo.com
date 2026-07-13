(function () {
    'use strict';

    var OFFLINE_CACHE_NAME = 'womgo-offline-v7';
    var HISTORY_STATE_KEY = 'womgoAttachment';

    var overlay = null;
    var overlayImg = null;
    var overlayFrame = null;
    var overlayPdf = null;
    var overlayPdfPages = null;
    var overlayStatus = null;
    var closeBtn = null;
    var browserViewerOpen = false;
    var browserHistoryPushed = false;
    var suspendedAttachmentsSourceId = null;
    var pdfJsPromise = null;
    var pdfRenderToken = 0;
    var imageViewport = null;
    var imageScaler = null;
    var imageContent = null;
    var pdfViewport = null;
    var pdfScaler = null;
    var zoomState = {
        scale: 1,
        min: 1,
        max: 4,
        step: 0.25,
        viewport: null,
        scaler: null,
        content: null,
        baseW: 0,
        baseH: 0,
        vpW: 0,
        vpH: 0,
        tx: 0,
        ty: 0,
        mode: null,
        startDist: 0,
        startScale: 1,
        lastX: 0,
        lastY: 0,
        tapX: 0,
        tapY: 0,
        tapAt: 0,
        moved: false,
        lastTapAt: 0,
        bound: false,
    };

    function pdfJsUrl(file) {
        var scripts = document.getElementsByTagName('script');
        var i;
        for (i = 0; i < scripts.length; i += 1) {
            var src = scripts[i].src || '';
            if (src.indexOf('attachment-view.js') !== -1) {
                return new URL('vendor/pdfjs/' + file, src).href;
            }
        }
        return new URL('assets/vendor/pdfjs/' + file, window.location.href).href;
    }

    function ensureOverlay() {
        if (overlay) {
            return overlay;
        }

        overlay = document.createElement('div');
        overlay.className = 'attachment-lightbox';
        overlay.hidden = true;
        overlay.innerHTML =
            '<button type="button" class="attachment-lightbox-close" aria-label="Close">'
            + '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none"'
            + ' stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true">'
            + '<path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>'
            + '</button>'
            + '<div class="attachment-lightbox-status" hidden aria-live="polite"></div>'
            + '<div class="attachment-lightbox-image-viewport attachment-lightbox-zoom-viewport" hidden>'
            + '<div class="attachment-lightbox-zoom-scaler">'
            + '<div class="attachment-lightbox-zoom-content">'
            + '<img class="attachment-lightbox-img" alt="">'
            + '</div></div></div>'
            + '<div class="attachment-lightbox-pdf" hidden>'
            + '<div class="attachment-lightbox-pdf-viewport attachment-lightbox-zoom-viewport">'
            + '<div class="attachment-lightbox-zoom-scaler">'
            + '<div class="attachment-lightbox-zoom-content attachment-lightbox-pdf-pages"></div>'
            + '</div></div></div>'
            + '<iframe class="attachment-lightbox-frame" title="" hidden></iframe>';

        document.body.appendChild(overlay);
        overlayImg = overlay.querySelector('.attachment-lightbox-img');
        overlayFrame = overlay.querySelector('.attachment-lightbox-frame');
        overlayPdf = overlay.querySelector('.attachment-lightbox-pdf');
        overlayPdfPages = overlay.querySelector('.attachment-lightbox-pdf-pages');
        overlayStatus = overlay.querySelector('.attachment-lightbox-status');
        closeBtn = overlay.querySelector('.attachment-lightbox-close');
        imageViewport = overlay.querySelector('.attachment-lightbox-image-viewport');
        imageScaler = imageViewport ? imageViewport.querySelector('.attachment-lightbox-zoom-scaler') : null;
        imageContent = imageViewport ? imageViewport.querySelector('.attachment-lightbox-zoom-content') : null;
        pdfViewport = overlay.querySelector('.attachment-lightbox-pdf-viewport');
        pdfScaler = pdfViewport ? pdfViewport.querySelector('.attachment-lightbox-zoom-scaler') : null;

        bindZoomControls();

        closeBtn.addEventListener('click', function () {
            if (browserViewerOpen) {
                closeBrowserViewer(false);
            } else {
                closeLightbox();
            }
        });
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) {
                if (browserViewerOpen) {
                    closeBrowserViewer(false);
                } else {
                    closeLightbox();
                }
            }
        });

        return overlay;
    }

    function touchDistance(touches) {
        var dx = touches[0].clientX - touches[1].clientX;
        var dy = touches[0].clientY - touches[1].clientY;
        return Math.sqrt(dx * dx + dy * dy);
    }

    function clampZoom(scale) {
        return Math.min(zoomState.max, Math.max(zoomState.min, scale));
    }

    function measureZoomBase() {
        if (!zoomState.content || !zoomState.scaler || !zoomState.viewport) {
            return;
        }
        zoomState.scaler.style.transform = 'none';
        zoomState.baseW = zoomState.scaler.offsetWidth;
        zoomState.baseH = zoomState.scaler.offsetHeight;
        zoomState.vpW = zoomState.viewport.clientWidth;
        zoomState.vpH = zoomState.viewport.clientHeight;
    }

    // Keep the content centred when it is smaller than the viewport, and
    // clamp panning so it can't be dragged completely off-screen.
    function clampPan() {
        var sw = zoomState.baseW * zoomState.scale;
        var sh = zoomState.baseH * zoomState.scale;
        if (sw <= zoomState.vpW) {
            zoomState.tx = (zoomState.vpW - sw) / 2;
        } else {
            zoomState.tx = Math.min(0, Math.max(zoomState.vpW - sw, zoomState.tx));
        }
        if (sh <= zoomState.vpH) {
            zoomState.ty = (zoomState.vpH - sh) / 2;
        } else {
            zoomState.ty = Math.min(0, Math.max(zoomState.vpH - sh, zoomState.ty));
        }
    }

    function applyZoom() {
        if (!zoomState.scaler || zoomState.baseW <= 0 || zoomState.baseH <= 0) {
            return;
        }
        zoomState.scaler.style.transformOrigin = '0 0';
        zoomState.scaler.style.transform =
            'translate(' + zoomState.tx + 'px,' + zoomState.ty + 'px) scale(' + zoomState.scale + ')';
    }

    function centerContent() {
        clampPan();
        applyZoom();
    }

    // Zoom while keeping the given viewport point (clientX/clientY) anchored
    // under the same spot in the content.
    function setZoomAround(scale, clientX, clientY) {
        if (!zoomState.viewport || zoomState.baseW <= 0) {
            return;
        }
        var newScale = clampZoom(scale);
        var oldScale = zoomState.scale;
        var rect = zoomState.viewport.getBoundingClientRect();
        var fx = clientX - rect.left;
        var fy = clientY - rect.top;
        var cx = (fx - zoomState.tx) / oldScale;
        var cy = (fy - zoomState.ty) / oldScale;
        zoomState.scale = newScale;
        zoomState.tx = fx - cx * newScale;
        zoomState.ty = fy - cy * newScale;
        clampPan();
        applyZoom();
    }

    function panBy(dx, dy) {
        zoomState.tx += dx;
        zoomState.ty += dy;
        clampPan();
        applyZoom();
    }

    function viewportCenter() {
        var rect = zoomState.viewport
            ? zoomState.viewport.getBoundingClientRect()
            : { left: 0, top: 0, width: 0, height: 0 };
        return { x: rect.left + rect.width / 2, y: rect.top + rect.height / 2 };
    }

    function setZoom(scale) {
        var c = viewportCenter();
        setZoomAround(scale, c.x, c.y);
    }

    function adjustZoom(delta) {
        var c = viewportCenter();
        setZoomAround(zoomState.scale + delta, c.x, c.y);
    }

    function resetZoom() {
        zoomState.scale = 1;
        centerContent();
    }

    function contentCanPan() {
        return zoomState.baseW * zoomState.scale > zoomState.vpW + 0.5
            || zoomState.baseH * zoomState.scale > zoomState.vpH + 0.5;
    }

    function activateZoom(viewport, scaler, content) {
        zoomState.viewport = viewport;
        zoomState.scaler = scaler;
        zoomState.content = content;
        zoomState.scale = 1;
        zoomState.tx = 0;
        zoomState.ty = 0;
        zoomState.mode = null;
        measureZoomBase();
        centerContent();
    }

    function deactivateZoom() {
        if (zoomState.scaler) {
            zoomState.scaler.style.transform = '';
        }
        zoomState.viewport = null;
        zoomState.scaler = null;
        zoomState.content = null;
        zoomState.scale = 1;
        zoomState.baseW = 0;
        zoomState.baseH = 0;
        zoomState.tx = 0;
        zoomState.ty = 0;
        zoomState.mode = null;
        zoomState.startDist = 0;
    }

    function touchMidpoint(touches) {
        return {
            x: (touches[0].clientX + touches[1].clientX) / 2,
            y: (touches[0].clientY + touches[1].clientY) / 2,
        };
    }

    function onZoomTouchStart(e) {
        if (!zoomState.viewport) {
            return;
        }
        if (e.touches.length === 2) {
            zoomState.mode = 'pinch';
            zoomState.startDist = touchDistance(e.touches);
            zoomState.startScale = zoomState.scale;
            var mid = touchMidpoint(e.touches);
            zoomState.lastX = mid.x;
            zoomState.lastY = mid.y;
            zoomState.moved = true;
        } else if (e.touches.length === 1) {
            zoomState.mode = 'pan';
            zoomState.lastX = e.touches[0].clientX;
            zoomState.lastY = e.touches[0].clientY;
            zoomState.tapX = e.touches[0].clientX;
            zoomState.tapY = e.touches[0].clientY;
            zoomState.tapAt = Date.now();
            zoomState.moved = false;
        }
    }

    function onZoomTouchMove(e) {
        if (!zoomState.viewport) {
            return;
        }
        if (e.touches.length === 2) {
            e.preventDefault();
            zoomState.mode = 'pinch';
            var dist = touchDistance(e.touches);
            var mid = touchMidpoint(e.touches);
            if (zoomState.startDist > 0) {
                setZoomAround(zoomState.startScale * (dist / zoomState.startDist), mid.x, mid.y);
            }
            panBy(mid.x - zoomState.lastX, mid.y - zoomState.lastY);
            zoomState.lastX = mid.x;
            zoomState.lastY = mid.y;
            zoomState.moved = true;
        } else if (e.touches.length === 1 && zoomState.mode === 'pan') {
            var t = e.touches[0];
            var dx = t.clientX - zoomState.lastX;
            var dy = t.clientY - zoomState.lastY;
            if (Math.abs(t.clientX - zoomState.tapX) > 8 || Math.abs(t.clientY - zoomState.tapY) > 8) {
                zoomState.moved = true;
            }
            if (!contentCanPan()) {
                return;
            }
            e.preventDefault();
            panBy(dx, dy);
            zoomState.lastX = t.clientX;
            zoomState.lastY = t.clientY;
        }
    }

    function onZoomTouchEnd(e) {
        if (e.touches.length < 2) {
            zoomState.startDist = 0;
        }
        if (e.touches.length === 1) {
            zoomState.mode = 'pan';
            zoomState.lastX = e.touches[0].clientX;
            zoomState.lastY = e.touches[0].clientY;
            return;
        }
        if (e.touches.length > 0) {
            return;
        }

        zoomState.mode = null;
        var touch = e.changedTouches && e.changedTouches[0];
        var now = Date.now();
        var wasTap = !zoomState.moved && (now - zoomState.tapAt) < 300;
        if (wasTap && now - zoomState.lastTapAt < 320) {
            if (zoomState.scale > 1.05) {
                resetZoom();
            } else if (touch) {
                setZoomAround(2, touch.clientX, touch.clientY);
            }
            zoomState.lastTapAt = 0;
            return;
        }
        zoomState.lastTapAt = wasTap ? now : 0;
    }

    function onZoomWheel(e) {
        if (!zoomState.viewport) {
            return;
        }
        if (e.ctrlKey || e.metaKey) {
            e.preventDefault();
            var delta = e.deltaY > 0 ? -zoomState.step : zoomState.step;
            setZoomAround(zoomState.scale + delta, e.clientX, e.clientY);
            return;
        }
        if (!contentCanPan()) {
            return;
        }
        e.preventDefault();
        var factor = e.deltaMode === 1 ? 16 : (e.deltaMode === 2 ? zoomState.vpH : 1);
        panBy(-e.deltaX * factor, -e.deltaY * factor);
    }

    function bindZoomControls() {
        if (zoomState.bound) {
            return;
        }
        zoomState.bound = true;

        overlay.addEventListener('touchstart', onZoomTouchStart, { passive: true });
        overlay.addEventListener('touchmove', onZoomTouchMove, { passive: false });
        overlay.addEventListener('touchend', onZoomTouchEnd, { passive: true });
        overlay.addEventListener('wheel', onZoomWheel, { passive: false });
    }

    function refreshImageZoomBase() {
        if (!imageViewport || !imageScaler || !imageContent || !overlayImg) {
            return;
        }
        imageScaler.style.width = 'auto';
        activateZoom(imageViewport, imageScaler, imageContent);
    }

    function refreshPdfZoomBase() {
        if (!pdfViewport || !pdfScaler || !overlayPdfPages) {
            return;
        }
        // Fix the scaler to the viewport width so the pages (width: 100%)
        // resolve against a stable width instead of shrink-to-fit.
        pdfScaler.style.width = pdfViewport.clientWidth + 'px';
        activateZoom(pdfViewport, pdfScaler, overlayPdfPages);
    }

    function revokeLightboxObjectUrl() {
        if (overlayImg && overlayImg._objectUrl) {
            URL.revokeObjectURL(overlayImg._objectUrl);
            overlayImg._objectUrl = null;
        }
        if (overlayFrame && overlayFrame._objectUrl) {
            URL.revokeObjectURL(overlayFrame._objectUrl);
            overlayFrame._objectUrl = null;
        }
    }

    function setBodyOverlayOpen(isOpen) {
        document.body.classList.toggle('attachment-lightbox-open', isOpen);
    }

    function setOverlayStatus(message, isError) {
        if (!overlayStatus) {
            return;
        }
        if (!message) {
            overlayStatus.hidden = true;
            overlayStatus.textContent = '';
            overlayStatus.classList.remove('attachment-lightbox-status--err');
            return;
        }
        overlayStatus.hidden = false;
        overlayStatus.textContent = message;
        overlayStatus.classList.toggle('attachment-lightbox-status--err', Boolean(isError));
    }

    function cancelPdfRender() {
        pdfRenderToken += 1;
    }

    function hidePdfView() {
        if (overlayPdfPages) {
            overlayPdfPages.innerHTML = '';
        }
        if (overlayPdf) {
            overlayPdf.setAttribute('hidden', '');
        }
    }

    function hideFrameView() {
        if (overlayFrame) {
            overlayFrame.setAttribute('hidden', '');
            overlayFrame.removeAttribute('src');
        }
    }

    function clearPdfPages() {
        cancelPdfRender();
        hidePdfView();
    }

    function closeLightbox() {
        if (!overlay) {
            return;
        }
        overlay.hidden = true;
        overlay.classList.remove('is-open', 'is-browser', 'is-loading', 'is-image');
        setBodyOverlayOpen(false);
        setOverlayStatus('');
        deactivateZoom();
        clearPdfPages();
        hideFrameView();
        if (overlayImg) {
            revokeLightboxObjectUrl();
            overlayImg.removeAttribute('src');
            overlayImg.alt = '';
        }
        if (imageViewport) {
            imageViewport.setAttribute('hidden', '');
        }
    }

    function suspendAttachmentsDialog() {
        suspendedAttachmentsSourceId = null;
        if (!window.womgoItemAttachments) {
            return;
        }
        if (typeof window.womgoItemAttachments.isOpen === 'function' && window.womgoItemAttachments.isOpen()) {
            suspendedAttachmentsSourceId = window.womgoItemAttachments.getSourceId
                ? window.womgoItemAttachments.getSourceId()
                : null;
            if (typeof window.womgoItemAttachments.suspend === 'function') {
                window.womgoItemAttachments.suspend();
            }
        }
    }

    function resumeAttachmentsDialog() {
        if (!suspendedAttachmentsSourceId || !window.womgoItemAttachments) {
            suspendedAttachmentsSourceId = null;
            return;
        }
        if (typeof window.womgoItemAttachments.resume === 'function') {
            window.womgoItemAttachments.resume(suspendedAttachmentsSourceId);
        }
        suspendedAttachmentsSourceId = null;
    }

    function markDialogAttachmentViewed(link) {
        var item = link.closest('li');
        if (item) {
            item.classList.add('is-viewed');
        }
    }

    function cachedAttachmentResponse(url) {
        if (!('caches' in window)) {
            return Promise.resolve(null);
        }
        return caches.open(OFFLINE_CACHE_NAME).then(function (cache) {
            return cache.match(url).then(function (response) {
                if (response) {
                    return response;
                }
                return cache.match(new Request(url, { credentials: 'same-origin' }));
            }).then(function (response) {
                if (response) {
                    return response;
                }
                return cache.keys().then(function (keys) {
                    var targetKey = fileCacheKey(url);
                    if (!targetKey) {
                        return null;
                    }
                    var i;
                    for (i = 0; i < keys.length; i += 1) {
                        if (fileCacheKey(keys[i].url) === targetKey) {
                            return cache.match(keys[i]);
                        }
                    }
                    return null;
                });
            });
        }).catch(function () {
            return null;
        });
    }

    function fileCacheKey(url) {
        try {
            var parsed = new URL(url, window.location.href);
            var pathname = parsed.pathname;
            if (!pathname.endsWith('/file.php') && !pathname.endsWith('file.php')) {
                return null;
            }
            var kind = parsed.searchParams.get('kind');
            if (!kind) {
                return null;
            }
            var id = parsed.searchParams.get('id') || parsed.searchParams.get('trip') || '';
            return kind + '|' + id;
        } catch (e) {
            return null;
        }
    }

    function attachmentBlob(link) {
        if (navigator.onLine) {
            return fetch(link.href, { credentials: 'same-origin' }).then(function (response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.blob();
            });
        }

        return cachedAttachmentResponse(link.href).then(function (response) {
            if (response) {
                return response.blob();
            }
            return fetch(link.href, { credentials: 'same-origin' }).then(function (fallback) {
                if (!fallback.ok) {
                    throw new Error('HTTP ' + fallback.status);
                }
                return fallback.blob();
            });
        });
    }

    function openCachedAttachment(link) {
        return cachedAttachmentResponse(link.href).then(function (response) {
            if (!response) {
                return false;
            }
            return response.blob().then(function (blob) {
                var objectUrl = URL.createObjectURL(blob);
                var popup = window.open(objectUrl, '_blank', 'noopener,noreferrer');
                if (!popup) {
                    URL.revokeObjectURL(objectUrl);
                    return false;
                }
                setTimeout(function () {
                    URL.revokeObjectURL(objectUrl);
                }, 60000);
                return true;
            });
        });
    }

    function setLightboxImage(link) {
        if (!overlayImg) {
            return;
        }

        var useDirectSrc = function () {
            revokeLightboxObjectUrl();
            overlayImg.src = link.href;
        };

        if (navigator.onLine) {
            useDirectSrc();
            return;
        }

        cachedAttachmentResponse(link.href).then(function (response) {
            if (!response) {
                useDirectSrc();
                return;
            }
            response.blob().then(function (blob) {
                revokeLightboxObjectUrl();
                overlayImg._objectUrl = URL.createObjectURL(blob);
                overlayImg.src = overlayImg._objectUrl;
                overlayImg.onload = function () {
                    overlayImg.onload = null;
                    refreshImageZoomBase();
                };
            }).catch(useDirectSrc);
        }).catch(useDirectSrc);
    }

    function linkLooksLikePdf(link) {
        var label = link.getAttribute('aria-label') || link.getAttribute('data-tooltip') || link.textContent || '';
        if (/\.pdf\b/i.test(label)) {
            return true;
        }
        try {
            return /\.pdf(?:$|[?#])/i.test(new URL(link.href, window.location.href).pathname);
        } catch (e) {
            return /\.pdf$/i.test(link.href);
        }
    }

    function blobLooksLikePdf(blob, link) {
        if (blob && blob.type === 'application/pdf') {
            return Promise.resolve(true);
        }
        if (linkLooksLikePdf(link)) {
            return Promise.resolve(true);
        }
        if (!blob || typeof blob.slice !== 'function') {
            return Promise.resolve(false);
        }
        return blob.slice(0, 5).arrayBuffer().then(function (buf) {
            var bytes = new Uint8Array(buf);
            return bytes.length >= 4
                && bytes[0] === 0x25
                && bytes[1] === 0x50
                && bytes[2] === 0x44
                && bytes[3] === 0x46;
        }).catch(function () {
            return false;
        });
    }

    function loadPdfJs() {
        if (window.pdfjsLib) {
            window.pdfjsLib.GlobalWorkerOptions.workerSrc = pdfJsUrl('pdf.worker.min.js');
            return Promise.resolve(window.pdfjsLib);
        }
        if (pdfJsPromise) {
            return pdfJsPromise;
        }

        pdfJsPromise = new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            script.src = pdfJsUrl('pdf.min.js');
            script.onload = function () {
                if (!window.pdfjsLib) {
                    reject(new Error('PDF viewer unavailable'));
                    return;
                }
                window.pdfjsLib.GlobalWorkerOptions.workerSrc = pdfJsUrl('pdf.worker.min.js');
                resolve(window.pdfjsLib);
            };
            script.onerror = function () {
                reject(new Error('PDF viewer unavailable'));
            };
            document.head.appendChild(script);
        });

        return pdfJsPromise;
    }

    function prepareBrowserView() {
        hidePdfView();
        hideFrameView();
        deactivateZoom();
        if (imageViewport) {
            imageViewport.setAttribute('hidden', '');
        }
        if (overlayImg) {
            overlayImg.removeAttribute('src');
        }
    }

    function showPdfView() {
        hideFrameView();
        if (overlayPdf) {
            overlayPdf.removeAttribute('hidden');
        }
    }

    function showFrameView(src) {
        hidePdfView();
        revokeLightboxObjectUrl();
        if (!overlayFrame) {
            return;
        }
        overlayFrame.removeAttribute('hidden');
        overlayFrame.src = src;
        if (src.indexOf('blob:') === 0) {
            overlayFrame._objectUrl = src;
        }
    }

    function pageRenderScale(page, maxWidth) {
        var base = page.getViewport({ scale: 1 });
        var width = maxWidth > 0 ? maxWidth : window.innerWidth;
        return Math.min(Math.max(width / base.width, 0.5), 2.5);
    }

    function pdfRenderMaxWidth() {
        if (overlayPdf && overlayPdf.clientWidth > 0) {
            return overlayPdf.clientWidth;
        }
        if (window.visualViewport && window.visualViewport.width > 0) {
            return window.visualViewport.width;
        }
        return window.innerWidth;
    }

    function renderPdfBlob(blob) {
        var token = pdfRenderToken + 1;
        pdfRenderToken = token;

        return loadPdfJs().then(function (pdfjsLib) {
            return blob.arrayBuffer().then(function (data) {
                return pdfjsLib.getDocument({
                    data: data,
                    isEvalSupported: false,
                }).promise;
            });
        }).then(function (pdf) {
            if (!browserViewerOpen || token !== pdfRenderToken || !overlayPdf || !overlayPdfPages) {
                throw new Error('PDF render cancelled');
            }

            showPdfView();
            overlayPdfPages.innerHTML = '';

            var maxWidth = pdfRenderMaxWidth();
            var chain = Promise.resolve();
            var pageNum;

            for (pageNum = 1; pageNum <= pdf.numPages; pageNum += 1) {
                chain = chain.then((function (num) {
                    return function () {
                        if (!browserViewerOpen || token !== pdfRenderToken) {
                            return;
                        }
                        return pdf.getPage(num).then(function (page) {
                            if (!browserViewerOpen || token !== pdfRenderToken) {
                                return;
                            }
                            var viewport = page.getViewport({ scale: pageRenderScale(page, maxWidth) });
                            var canvas = document.createElement('canvas');
                            canvas.className = 'attachment-lightbox-pdf-page';
                            canvas.width = viewport.width;
                            canvas.height = viewport.height;
                            canvas.style.width = '100%';
                            canvas.style.maxWidth = maxWidth + 'px';
                            canvas.style.height = 'auto';
                            canvas.setAttribute('role', 'img');
                            canvas.setAttribute('aria-label', 'Page ' + num);
                            overlayPdfPages.appendChild(canvas);
                            return page.render({
                                canvasContext: canvas.getContext('2d'),
                                viewport: viewport,
                            }).promise;
                        });
                    };
                })(pageNum));
            }

            return chain.then(function () {
                refreshPdfZoomBase();
            });
        });
    }

    function showBrowserBlob(blob, link) {
        return blobLooksLikePdf(blob, link).then(function (isPdf) {
            if (isPdf) {
                return renderPdfBlob(blob).catch(function () {
                    showFrameView(URL.createObjectURL(blob));
                });
            }
            showFrameView(URL.createObjectURL(blob));
        });
    }

    function pushBrowserHistory() {
        if (browserHistoryPushed) {
            return;
        }
        history.pushState({ [HISTORY_STATE_KEY]: true }, '', window.location.href);
        browserHistoryPushed = true;
    }

    function openLightbox(link) {
        var view = ensureOverlay();
        if (!overlayImg) {
            return;
        }

        overlayImg.alt = link.getAttribute('aria-label') || link.textContent.trim() || 'Attachment';
        prepareBrowserView();
        if (imageViewport) {
            imageViewport.removeAttribute('hidden');
        }
        view.hidden = false;
        view.classList.remove('is-browser', 'is-loading');
        view.classList.add('is-open', 'is-image');
        setBodyOverlayOpen(true);
        setLightboxImage(link);
        if (overlayImg.complete && overlayImg.naturalWidth > 0) {
            refreshImageZoomBase();
        } else {
            overlayImg.onload = function () {
                overlayImg.onload = null;
                refreshImageZoomBase();
            };
        }
        closeBtn.focus();
    }

    function openBrowserViewer(link) {
        var fromDialog = Boolean(link.closest('#itemAttachmentsList'));
        var view = ensureOverlay();

        if (fromDialog) {
            markDialogAttachmentViewed(link);
            suspendAttachmentsDialog();
        }

        prepareBrowserView();

        view.hidden = false;
        view.classList.remove('is-open');
        view.classList.add('is-open', 'is-browser', 'is-loading');
        setBodyOverlayOpen(true);
        setOverlayStatus('Loading…');
        browserViewerOpen = true;
        pushBrowserHistory();
        closeBtn.focus();

        attachmentBlob(link).then(function (blob) {
            if (!browserViewerOpen) {
                return;
            }
            return showBrowserBlob(blob, link).then(function () {
                if (!browserViewerOpen) {
                    return;
                }
                view.classList.remove('is-loading');
                setOverlayStatus('');
            });
        }).catch(function () {
            if (!browserViewerOpen) {
                return;
            }
            view.classList.remove('is-loading');
            setOverlayStatus('Could not open this file.', true);
        });
    }

    function closeBrowserViewer(fromPopstate) {
        if (!browserViewerOpen) {
            return;
        }

        browserViewerOpen = false;
        closeLightbox();
        resumeAttachmentsDialog();

        if (!fromPopstate && browserHistoryPushed) {
            browserHistoryPushed = false;
            history.back();
            return;
        }
        browserHistoryPushed = false;
    }

    document.addEventListener('click', function (e) {
        var link = e.target.closest('[data-attachment-view]');
        if (!link || !link.href) {
            return;
        }

        var viewKind = link.getAttribute('data-attachment-view') || '';

        if (viewKind === 'image') {
            e.preventDefault();
            openLightbox(link);
            return;
        }

        if (viewKind === 'browser') {
            e.preventDefault();
            openBrowserViewer(link);
            return;
        }

        if (!navigator.onLine) {
            e.preventDefault();
            openCachedAttachment(link);
        }
    }, true);

    document.addEventListener('keydown', function (e) {
        if (!overlay || !overlay.classList.contains('is-open')) {
            return;
        }
        if (e.key === 'Escape') {
            e.preventDefault();
            if (browserViewerOpen) {
                closeBrowserViewer(false);
            } else {
                closeLightbox();
            }
            return;
        }
        if (!zoomState.viewport) {
            return;
        }
        if (e.key === '+' || e.key === '=') {
            e.preventDefault();
            adjustZoom(zoomState.step);
        } else if (e.key === '-') {
            e.preventDefault();
            adjustZoom(-zoomState.step);
        } else if (e.key === '0') {
            e.preventDefault();
            resetZoom();
        }
    });

    window.addEventListener('popstate', function () {
        if (browserViewerOpen) {
            closeBrowserViewer(true);
        }
    });
})();
