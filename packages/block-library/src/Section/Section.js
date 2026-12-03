/* preflow/block-library: the section block's parallax, added to a page only when one of its sections
   has an image background with parallax on (pf-section--parallax). While the page scrolls, each such
   section's image (.pf-section__bg) moves by 0.3 × the section's offset from the viewport's centre,
   at most once per animation frame, so it seems to scroll slower than the content. It moves at most
   0.3 × the section's height either way: that is the room Section.css gives the image, so a short
   section never shows a gap at its edge. Without this
   script the image simply stands still behind the content. Under prefers-reduced-motion: reduce
   nothing moves (and Section.css lays the image flat).

   initSectionParallax(root) starts the sections in root (the document, or an element a swap put in:
   htmx:load runs it again for the live preview and a site's own swaps). Each section is started once
   (data-pf-section-ready); one scroll and one resize listener per window serve them all, and a
   section swapped out of the page is dropped. */
function initSectionParallax(root) {
    var doc = root.ownerDocument || root;
    var win = doc.defaultView;
    if (!win || (typeof win.matchMedia === 'function' && win.matchMedia('(prefers-reduced-motion: reduce)').matches)) {
        return;
    }
    var found = Array.prototype.slice.call(root.querySelectorAll ? root.querySelectorAll('.pf-section--parallax') : []);
    if (root.matches && root.matches('.pf-section--parallax')) {
        found.unshift(root);
    }
    var fresh = found.filter(function (section) {
        return !section.hasAttribute('data-pf-section-ready');
    });
    if (fresh.length === 0) {
        return;
    }
    var state = win.preflowSectionParallax;
    if (!state) {
        state = win.preflowSectionParallax = { sections: [], frame: 0 };
        var update = function () {
            state.frame = 0;
            var middle = (win.innerHeight || 0) / 2;
            state.sections = state.sections.filter(function (section) {
                return section.isConnected;
            });
            state.sections.forEach(function (section) {
                var bg = section.querySelector('.pf-section__bg');
                if (!bg) {
                    return;
                }
                var box = section.getBoundingClientRect();
                // The image reaches 0.3 × the height past each edge (Section.css), so it moves no further.
                var room = 0.3 * box.height;
                var shift = Math.max(-room, Math.min(room, -0.3 * (box.top + box.height / 2 - middle)));
                shift = Math.round(shift * 10) / 10;
                bg.style.transform = 'translate3d(0, ' + (shift === 0 ? 0 : shift) + 'px, 0)';
            });
        };
        state.schedule = function () {
            if (!state.frame) {
                state.frame = win.requestAnimationFrame(update);
            }
        };
        win.addEventListener('scroll', state.schedule, { passive: true });
        win.addEventListener('resize', state.schedule);
    }
    fresh.forEach(function (section) {
        section.setAttribute('data-pf-section-ready', '');
        state.sections.push(section);
    });
    state.schedule();
}
function initSectionParallaxOnSwaps(doc) {
    if (doc.preflowSectionParallaxSwaps) {
        return;
    }
    doc.preflowSectionParallaxSwaps = true;
    doc.addEventListener('htmx:load', function (event) {
        initSectionParallax((event.detail && event.detail.elt) || doc);
    });
}
initSectionParallax(document);
initSectionParallaxOnSwaps(document);
