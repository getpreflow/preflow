/* preflow/block-library: the gallery block's lightbox, added to a page only when one of its galleries
   has the lightbox on (data-pf-gallery). A click on a thumbnail opens its image (the large variant its
   link names in data-pf-gallery-large, else the link's file) in a <dialog> with
   close, previous and next buttons; the arrow keys move, Esc and the close button close it, and focus
   goes back to the thumbnail of the image shown last. Without this script (or in a browser without
   <dialog>) a thumbnail stays the link to its image's file. The buttons' words come from the
   gallery's data-pf-gallery-* attributes (the lang files), never from here. One listener on the
   document serves every gallery, also those a later swap adds. */
function preflowGallery(doc) {
    if (doc.preflowGallery) {
        return;
    }
    doc.preflowGallery = true;

    function links(root) {
        return root.querySelectorAll('a.pf-gallery__link');
    }

    function button(root, part, glyph) {
        var el = doc.createElement('button');
        el.setAttribute('type', 'button');
        el.className = 'pf-gallery__' + part;
        el.setAttribute('aria-label', root.getAttribute('data-pf-gallery-' + part) || '');
        el.textContent = glyph;
        return el;
    }

    /* The image at index (counted round: before the first is the last) with its thumbnail's alt text. */
    function show(root, dialog, index) {
        var all = links(root);
        var count = all.length;
        if (count === 0) {
            return;
        }
        index = ((index % count) + count) % count;
        var link = all[index];
        var thumb = link.querySelector('img');
        var full = dialog.querySelector('img.pf-gallery__full');
        /* The large variant the server named (the widest the media package makes), else the file. */
        full.setAttribute('src', link.getAttribute('data-pf-gallery-large') || link.getAttribute('href'));
        /* The thumbnail's alt text; without one, the link's name ("Image 2 of 5"). */
        full.setAttribute('alt', (thumb && thumb.getAttribute('alt')) || link.getAttribute('aria-label') || '');
        /* Announced on each move (aria-live): "Image 2 of 5", in the gallery's words. A screen reader
           announces a change of a live region it already knows, not a region that shows up with its
           text: a closed dialog's region is not in the accessibility tree, so on opening it is
           emptied here and filled once the dialog is open (announce()). */
        dialog.preflowStatus = (root.getAttribute('data-pf-gallery-position') || '')
            .replace(':count', String(count)).replace(':n', String(index + 1));
        dialog.querySelector('.pf-gallery__status').textContent = dialog.open ? dialog.preflowStatus : '';
        dialog.querySelector('button.pf-gallery__previous').hidden = count < 2;
        dialog.querySelector('button.pf-gallery__next').hidden = count < 2;
        dialog.preflowIndex = index;
    }

    /* The status of a dialog just opened, a moment after showModal(), once its live region is in the
       accessibility tree; the latest one, if the visitor moved meanwhile. */
    function announce(dialog) {
        clearTimeout(dialog.preflowAnnounce);
        dialog.preflowAnnounce = setTimeout(function () {
            if (dialog.open) {
                dialog.querySelector('.pf-gallery__status').textContent = dialog.preflowStatus;
            }
        }, 100);
    }

    /* The gallery's dialog, made on its first use; null in a browser without showModal(). */
    function dialogOf(root) {
        var dialog = root.querySelector('dialog.pf-gallery__dialog');
        if (dialog) {
            return dialog;
        }
        dialog = doc.createElement('dialog');
        if (typeof dialog.showModal !== 'function') {
            return null;
        }
        dialog.className = 'pf-gallery__dialog';
        dialog.setAttribute('aria-label', root.getAttribute('data-pf-gallery-label') || '');
        var close = button(root, 'close', '×');
        var previous = button(root, 'previous', '‹');
        var next = button(root, 'next', '›');
        var full = doc.createElement('img');
        full.className = 'pf-gallery__full';
        var status = doc.createElement('p');
        status.className = 'pf-gallery__status';
        status.setAttribute('aria-live', 'polite');
        dialog.appendChild(close);
        dialog.appendChild(previous);
        dialog.appendChild(full);
        dialog.appendChild(next);
        dialog.appendChild(status);
        close.addEventListener('click', function () {
            dialog.close();
        });
        previous.addEventListener('click', function () {
            show(root, dialog, dialog.preflowIndex - 1);
        });
        next.addEventListener('click', function () {
            show(root, dialog, dialog.preflowIndex + 1);
        });
        dialog.addEventListener('keydown', function (event) {
            var step = event.key === 'ArrowLeft' ? -1 : (event.key === 'ArrowRight' ? 1 : 0);
            if (step !== 0) {
                event.preventDefault();
                show(root, dialog, dialog.preflowIndex + step);
            }
        });
        /* A click on the backdrop (the dialog itself, around the image) closes it too. */
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) {
                dialog.close();
            }
        });
        /* However it closed (Esc, the button, the backdrop): back to the thumbnail of the image shown. */
        dialog.addEventListener('close', function () {
            var link = links(root)[dialog.preflowIndex];
            if (link) {
                link.focus();
            }
        });
        root.appendChild(dialog);
        return dialog;
    }

    doc.addEventListener('click', function (event) {
        /* A click meant for a new tab or window, or one a site's own script took, is left alone. */
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        var target = event.target;
        var link = target && typeof target.closest === 'function' ? target.closest('a.pf-gallery__link') : null;
        var root = link ? link.closest('[data-pf-gallery]') : null;
        var dialog = root ? dialogOf(root) : null;
        if (!dialog) {
            return;
        }
        event.preventDefault();
        var index = 0;
        links(root).forEach(function (each, i) {
            if (each === link) {
                index = i;
            }
        });
        show(root, dialog, index);
        if (!dialog.open) {
            dialog.showModal();
            announce(dialog);
        }
        dialog.querySelector('button.pf-gallery__close').focus();
    });
}
preflowGallery(document);
