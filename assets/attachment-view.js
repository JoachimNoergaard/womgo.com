(function () {
    'use strict';

    var overlay = null;
    var overlayImg = null;
    var closeBtn = null;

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
            + '<img class="attachment-lightbox-img" alt="">';

        document.body.appendChild(overlay);
        overlayImg = overlay.querySelector('.attachment-lightbox-img');
        closeBtn = overlay.querySelector('.attachment-lightbox-close');

        closeBtn.addEventListener('click', closeLightbox);
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) {
                closeLightbox();
            }
        });

        return overlay;
    }

    function closeLightbox() {
        if (!overlay) {
            return;
        }
        overlay.hidden = true;
        overlay.classList.remove('is-open');
        document.body.classList.remove('attachment-lightbox-open');
        if (overlayImg) {
            overlayImg.removeAttribute('src');
            overlayImg.alt = '';
        }
    }

    function openLightbox(link) {
        var view = ensureOverlay();
        if (!overlayImg) {
            return;
        }

        overlayImg.src = link.href;
        overlayImg.alt = link.getAttribute('aria-label') || link.textContent.trim() || 'Attachment';
        view.hidden = false;
        view.classList.add('is-open');
        document.body.classList.add('attachment-lightbox-open');
        closeBtn.focus();
    }

    document.addEventListener('click', function (e) {
        var link = e.target.closest('[data-attachment-view="image"]');
        if (!link || !link.href) {
            return;
        }
        e.preventDefault();
        openLightbox(link);
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && overlay && overlay.classList.contains('is-open')) {
            e.preventDefault();
            closeLightbox();
        }
    });
})();
