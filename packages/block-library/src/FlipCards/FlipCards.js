/* preflow/block-library: the flip cards block's script, added to a page that shows flip cards (not in
   an editor's preview, where every face stays in view). It marks each block data-pf-flip-cards-ready,
   which turns its cards on in FlipCards.css, gives each card button aria-expanded and aria-controls
   (its details panel; the markup has neither, as without this script the card opens nothing), and
   hides the details. A click on a card (Enter on the
   focused card is a click) opens its details over the grid and moves focus to them; the close button,
   Escape or a second click on the card closes them, and focus goes back to the card. One card of a
   block is open at a time. Without this script every card shows its front, intro and details, one
   below the other. The motion is FlipCards.css's, which drops it under prefers-reduced-motion: reduce.

   initFlipCards(root) starts the blocks in root (the document, or an element a swap put in: htmx:load
   runs it again for the live preview and a site's own swaps). Each block is started once
   (data-pf-flip-cards-ready) with one click and one keydown listener of its own, so a block swapped
   out takes its listeners with it. */
function initFlipCards(root) {
    var found = Array.prototype.slice.call(root.querySelectorAll ? root.querySelectorAll('.pf-flip-cards') : []);
    if (root.matches && root.matches('.pf-flip-cards')) {
        found.unshift(root);
    }
    found.forEach(function (block) {
        if (block.hasAttribute('data-pf-flip-cards-ready') || block.classList.contains('pf-flip-cards--editing')) {
            return;
        }
        block.setAttribute('data-pf-flip-cards-ready', '');
        Array.prototype.forEach.call(block.querySelectorAll('button.pf-flip-cards__card'), function (card) {
            var item = card.closest('.pf-flip-cards__item');
            var panel = item ? item.querySelector('.pf-flip-cards__details') : null;
            if (panel) {
                card.setAttribute('aria-expanded', 'false');
                card.setAttribute('aria-controls', panel.getAttribute('id') || '');
            }
        });
        Array.prototype.forEach.call(block.querySelectorAll('.pf-flip-cards__details'), function (panel) {
            panel.hidden = true;
        });
        block.addEventListener('click', function (event) {
            var target = event.target;
            var close = target.closest ? target.closest('.pf-flip-cards__close') : null;
            if (close && block.contains(close)) {
                flipCardsClose(block, true);
                return;
            }
            var card = target.closest ? target.closest('button.pf-flip-cards__card') : null;
            if (!card || !block.contains(card)) {
                return;
            }
            if (card.getAttribute('aria-expanded') === 'true') {
                flipCardsClose(block, true);
            } else {
                flipCardsOpen(block, card);
            }
        });
        block.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && flipCardsClose(block, true)) {
                event.preventDefault();
            }
        });
    });
}
/* Opens card's details (closing another open one) and moves focus to them. */
function flipCardsOpen(block, card) {
    flipCardsClose(block, false);
    var item = card.closest('.pf-flip-cards__item');
    var panel = item ? item.querySelector('.pf-flip-cards__details') : null;
    if (!panel) {
        return;
    }
    card.setAttribute('aria-expanded', 'true');
    panel.hidden = false;
    item.classList.add('pf-flip-cards__item--open');
    block.classList.add('pf-flip-cards--open');
    if (typeof panel.focus === 'function') {
        panel.focus();
    }
}
/* Closes the block's open card, if any (focus back to it with refocus); true when one was open. */
function flipCardsClose(block, refocus) {
    var card = block.querySelector('button.pf-flip-cards__card[aria-expanded="true"]');
    if (!card) {
        return false;
    }
    var item = card.closest('.pf-flip-cards__item');
    var panel = item ? item.querySelector('.pf-flip-cards__details') : null;
    card.setAttribute('aria-expanded', 'false');
    if (panel) {
        panel.hidden = true;
    }
    if (item) {
        item.classList.remove('pf-flip-cards__item--open');
    }
    block.classList.remove('pf-flip-cards--open');
    if (refocus && typeof card.focus === 'function') {
        card.focus();
    }
    return true;
}
function initFlipCardsOnSwaps(doc) {
    if (doc.preflowFlipCardsSwaps) {
        return;
    }
    doc.preflowFlipCardsSwaps = true;
    doc.addEventListener('htmx:load', function (event) {
        initFlipCards((event.detail && event.detail.elt) || doc);
    });
}
initFlipCards(document);
initFlipCardsOnSwaps(document);
