/*
 * Publications (11/12/2026): show a report in the right column without leaving the page.
 * Every report link is a normal address (publications.php?id=N), so the page also works
 * without JavaScript. With JavaScript the page loads that address in the background, swaps
 * in the report, and updates the address bar, so links can be shared and Back works.
 * If anything goes wrong it simply opens the address the normal way.
 */
(function () {
    'use strict';

    var layout = document.getElementById('pubLayout');
    if (!layout || !window.fetch || !window.DOMParser || !window.history || !history.pushState) {
        return;
    }

    var narrow = window.matchMedia('(max-width: 900px)');
    var busy = null;

    history.replaceState({ pub: true }, '', location.href);

    function listIds(root) {
        return Array.prototype.map.call(root.querySelectorAll('.pub-item'), function (li) {
            return li.getAttribute('data-id');
        }).join(',');
    }

    function markSelected(id) {
        Array.prototype.forEach.call(layout.querySelectorAll('.pub-item'), function (li) {
            var on = li.getAttribute('data-id') === id;
            var link = li.querySelector('.pub-item__link');
            li.classList.toggle('is-selected', on);
            if (link) {
                if (on) {
                    link.setAttribute('aria-current', 'true');
                } else {
                    link.removeAttribute('aria-current');
                }
            }
        });
    }

    function focusReport(fromList) {
        var title = document.getElementById('readerTitle');
        var reader = document.getElementById('pubReader');
        if (title) {
            title.focus({ preventScroll: true });
        }
        if (narrow.matches) {
            // Phones and tablets: the report replaces the list, start at its top.
            layout.scrollIntoView({ block: 'start' });
        } else if (reader && fromList && reader.getBoundingClientRect().top < 0) {
            // Desktop: only scroll when the start of the report is above the screen.
            reader.scrollIntoView({ block: 'start' });
        }
    }

    function focusList() {
        var current = layout.querySelector('.pub-item.is-selected .pub-item__link') || layout.querySelector('.pub-item__link');
        if (current) {
            current.focus({ preventScroll: true });
            current.scrollIntoView({ block: 'center' });
        } else {
            layout.scrollIntoView({ block: 'start' });
        }
    }

    function show(url, push, fromList) {
        if (busy) {
            busy.abort();
        }
        busy = window.AbortController ? new AbortController() : null;
        layout.setAttribute('aria-busy', 'true');

        fetch(url, { credentials: 'same-origin', signal: busy ? busy.signal : undefined, headers: { Accept: 'text/html' } })
            .then(function (response) {
                return response.text();
            })
            .then(function (html) {
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var newLayout = doc.getElementById('pubLayout');
                var newReader = doc.getElementById('pubReader');
                var newList = doc.querySelector('.pub-list-col');
                if (!newLayout || !newReader || !newList) {
                    throw new Error('not a publications page');
                }
                var oldList = layout.querySelector('.pub-list-col');
                if (oldList && listIds(oldList) !== listIds(newList)) {
                    oldList.innerHTML = newList.innerHTML;   // another page of the list
                }
                document.getElementById('pubReader').innerHTML = newReader.innerHTML;
                layout.className = newLayout.className;
                layout.setAttribute('data-selected', newLayout.getAttribute('data-selected') || '0');
                markSelected(newLayout.getAttribute('data-selected'));
                document.title = doc.title;
                if (push) {
                    history.pushState({ pub: true }, '', url);
                }
                layout.removeAttribute('aria-busy');
                busy = null;
                if (layout.classList.contains('is-reading') || !narrow.matches) {
                    focusReport(fromList);
                } else {
                    focusList();
                }
            })
            .catch(function (error) {
                if (error && error.name === 'AbortError') {
                    return;
                }
                location.href = url;
            });
    }

    // "Read the PDF": open or close the viewer under the box (the PDF loads only when opened).
    function togglePdf(button) {
        var viewer = document.getElementById(button.getAttribute('aria-controls'));
        if (!viewer) {
            return false;
        }
        var open = viewer.hidden;
        if (open && !viewer.querySelector('iframe')) {
            var frame = document.createElement('iframe');
            frame.className = 'publication-pdf__frame';
            frame.src = viewer.getAttribute('data-src');
            frame.title = viewer.getAttribute('data-title') || 'Supporting document';
            viewer.insertBefore(frame, viewer.firstChild);
        }
        viewer.hidden = !open;
        button.setAttribute('aria-expanded', open ? 'true' : 'false');
        button.textContent = open ? 'Hide the PDF' : 'Read the PDF';
        if (open) {
            viewer.scrollIntoView({ block: 'nearest' });
        }
        return true;
    }

    layout.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;   // new tab or window: let the browser do it
        }
        var pdfButton = event.target.closest('.publication-pdf__read');
        if (pdfButton && togglePdf(pdfButton)) {
            event.preventDefault();
            return;
        }
        var link = event.target.closest('.pub-item__link, .pub-back a');
        if (!link || !layout.contains(link)) {
            return;
        }
        event.preventDefault();
        if (link.closest('.pub-back')) {
            // Back to the list (phones and tablets): no need to load anything.
            layout.classList.remove('is-reading');
            history.pushState({ pub: true }, '', link.href);
            focusList();
            return;
        }
        if (link.href === location.href && layout.classList.contains('is-reading')) {
            focusReport(true);
            return;
        }
        show(link.href, true, true);
    });

    window.addEventListener('popstate', function () {
        show(location.href, false, false);
    });
}());
