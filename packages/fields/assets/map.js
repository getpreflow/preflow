/* preflow/fields: loads a location map on a click (PrivacyMap's markup, or a site's own with the same
   hooks). Until then the page holds no iframe: the map's address waits in the box's data-map-src.
   One listener on the document serves every map, also those a later swap (live preview, htmx) adds.
   The script marks the page (data-preflow-maps on the html element): map.css shows the load button
   and its note only then, so without the script the box holds the address and the open link,
   nothing dead. The map loads with no referrer: the provider is not told which page shows it. */
function preflowMaps(doc) {
    if (doc.preflowMaps) {
        return;
    }
    doc.preflowMaps = true;
    doc.documentElement.setAttribute('data-preflow-maps', '');
    doc.addEventListener('click', function (event) {
        var button = event.target instanceof Element ? event.target.closest('[data-preflow-map-load]') : null;
        var box = button ? button.closest('[data-preflow-map]') : null;
        var src = box ? box.getAttribute('data-map-src') : null;
        if (!box || !src || box.querySelector('iframe')) {
            return;
        }
        event.preventDefault();
        var iframe = doc.createElement('iframe');
        iframe.className = 'preflow-map-frame';
        iframe.setAttribute('src', src);
        iframe.setAttribute('title', box.getAttribute('data-map-title') || '');
        iframe.setAttribute('loading', 'lazy');
        iframe.setAttribute('referrerpolicy', 'no-referrer');
        iframe.setAttribute('allowfullscreen', '');
        var note = box.querySelector('[data-preflow-map-note]');
        if (note) {
            note.remove();
        }
        button.remove();
        box.append(iframe);
        box.classList.add('is-loaded');
        iframe.focus();
    });
}
preflowMaps(document);
