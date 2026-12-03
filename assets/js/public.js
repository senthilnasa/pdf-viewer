/**
 * PDF Viewer Platform — public catalog (home page)
 *
 *  - Client-side search (title / description / category) with a no-results state
 *  - Client-side sort (newest / title / most viewed)
 *  - Lazy cover thumbnails: page 1 of each visible PDF, rendered with PDF.js
 *    using range requests so only the bytes needed for page 1 are fetched.
 *    Rendered covers are cached in localStorage per document version.
 */
(function () {
    'use strict';

    var PDFJS_BASE   = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/';
    var CACHE_PREFIX = 'pdfv-cover:';
    var MAX_PARALLEL = 2;

    // ------------------------------------------------------------------
    // Header shadow on scroll
    // ------------------------------------------------------------------
    var header = document.getElementById('siteHeader');
    if (header) {
        var onScroll = function () { header.classList.toggle('is-scrolled', window.scrollY > 8); };
        window.addEventListener('scroll', onScroll, { passive: true });
        onScroll();
    }

    // Mobile: bring the active category pill into view in the scrolling bar
    var pillNav = document.querySelector('.category-nav');
    var activePill = pillNav && pillNav.querySelector('.category-pill.active');
    if (activePill && pillNav.scrollWidth > pillNav.clientWidth) {
        pillNav.scrollLeft = Math.max(0, activePill.offsetLeft - pillNav.offsetLeft - (pillNav.clientWidth - activePill.offsetWidth) / 2);
    }

    var grid = document.getElementById('docGrid');
    if (!grid) return;

    var cards = Array.prototype.slice.call(grid.querySelectorAll('.doc-card'));

    // ------------------------------------------------------------------
    // Search
    // ------------------------------------------------------------------
    var input      = document.getElementById('docSearch');
    var clearBtn   = document.getElementById('searchClear');
    var kbd        = document.getElementById('searchKbd');
    var countEl    = document.getElementById('resultCount');
    var noResults  = document.getElementById('noResults');
    var noResQuery = document.getElementById('noResultsQuery');
    var noResClear = document.getElementById('noResultsClear');
    var total      = cards.length;

    function normalize(s) {
        s = String(s || '').toLowerCase();
        // Strip diacritics so "resume" matches "résumé"
        return s.normalize ? s.normalize('NFD').replace(/[̀-ͯ]/g, '') : s;
    }

    cards.forEach(function (c) { c._haystack = normalize(c.getAttribute('data-search')); });

    function applySearch() {
        if (!input) return;
        var raw   = input.value.trim();
        var terms = normalize(raw).split(/\s+/).filter(Boolean);
        var shown = 0;

        cards.forEach(function (c) {
            var match = terms.every(function (t) { return c._haystack.indexOf(t) !== -1; });
            c.hidden = !match;
            if (match) shown++;
        });

        if (countEl) {
            countEl.textContent = terms.length ? shown + ' of ' + total : String(total);
        }
        if (noResults) {
            noResults.hidden = shown !== 0;
            if (noResQuery) noResQuery.textContent = raw;
        }
        grid.hidden = shown === 0;
        if (clearBtn) clearBtn.hidden = raw === '';
        if (kbd) kbd.hidden = raw !== '';

        // Keep ?q= in the URL so a filtered view can be shared / survives reload
        try {
            var url = new URL(window.location.href);
            if (raw) url.searchParams.set('q', raw); else url.searchParams.delete('q');
            window.history.replaceState(null, '', url.toString());
        } catch (e) { /* old browser — ignore */ }

        // Newly revealed cards may now need a cover
        if (observer) cards.forEach(function (c) { if (!c.hidden) observer.observe(c.querySelector('.doc-cover')); });
    }

    function clearSearch() {
        if (!input) return;
        input.value = '';
        applySearch();
        input.focus();
    }

    if (input) {
        var t;
        input.addEventListener('input', function () {
            clearTimeout(t);
            t = setTimeout(applySearch, 80);
        });
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && input.value) { e.preventDefault(); clearSearch(); }
        });
        try {
            var q = new URL(window.location.href).searchParams.get('q');
            if (q) input.value = q;
        } catch (e) { /* ignore */ }
    }
    if (clearBtn) clearBtn.addEventListener('click', clearSearch);
    if (noResClear) noResClear.addEventListener('click', clearSearch);

    // "/" focuses the search box (unless already typing somewhere)
    document.addEventListener('keydown', function (e) {
        if (e.key !== '/' || !input || e.ctrlKey || e.metaKey || e.altKey) return;
        var tag = (document.activeElement && document.activeElement.tagName) || '';
        if (/^(INPUT|TEXTAREA|SELECT)$/.test(tag) || document.activeElement.isContentEditable) return;
        e.preventDefault();
        input.focus();
        input.select();
    });

    // ------------------------------------------------------------------
    // Sort
    // ------------------------------------------------------------------
    var sortSel = document.getElementById('docSort');
    if (sortSel) {
        sortSel.addEventListener('change', function () {
            var mode = sortSel.value;
            var sorted = cards.slice().sort(function (a, b) {
                if (mode === 'title') {
                    return a.getAttribute('data-title').localeCompare(b.getAttribute('data-title'), undefined, { numeric: true });
                }
                if (mode === 'views') {
                    var d = (+b.getAttribute('data-views')) - (+a.getAttribute('data-views'));
                    if (d) return d;
                }
                return (+a.getAttribute('data-order')) - (+b.getAttribute('data-order'));
            });
            sorted.forEach(function (c) {
                c.style.animation = 'none'; // don't replay the entrance animation
                grid.appendChild(c);
            });
        });
    }

    // ------------------------------------------------------------------
    // Cover thumbnails
    // ------------------------------------------------------------------
    var storage = null;
    try {
        storage = window.localStorage;
        storage.setItem(CACHE_PREFIX + 't', '1');
        storage.removeItem(CACHE_PREFIX + 't');
    } catch (e) { storage = null; }

    function cacheGet(key) {
        if (!storage) return null;
        try {
            var v = JSON.parse(storage.getItem(CACHE_PREFIX + key) || 'null');
            return v && v.src ? v : null;
        } catch (e) { return null; }
    }

    function cachePut(key, src, width) {
        if (!storage) return;
        var id = key.split('-')[0];
        var payload = JSON.stringify({ src: src, w: width });
        try {
            // Drop stale versions of this document first
            for (var i = storage.length - 1; i >= 0; i--) {
                var k = storage.key(i);
                if (k && k.indexOf(CACHE_PREFIX + id + '-') === 0 && k !== CACHE_PREFIX + key) storage.removeItem(k);
            }
            storage.setItem(CACHE_PREFIX + key, payload);
        } catch (e) {
            // Quota exceeded — clear all cached covers and try once more
            try {
                for (var j = storage.length - 1; j >= 0; j--) {
                    var k2 = storage.key(j);
                    if (k2 && k2.indexOf(CACHE_PREFIX) === 0) storage.removeItem(k2);
                }
                storage.setItem(CACHE_PREFIX + key, payload);
            } catch (e2) { /* give up silently */ }
        }
    }

    function showImage(cover, src) {
        var img = new Image();
        img.className = 'doc-cover-img';
        img.alt = '';
        img.decoding = 'async';
        img.onload = function () {
            cover.classList.remove('is-loading');
            cover.classList.add('is-loaded');
        };
        img.onerror = function () { cover.classList.remove('is-loading'); img.remove(); };
        img.src = src;
        cover.insertBefore(img, cover.firstChild);
    }

    // Lazy-load PDF.js only once a cover actually needs rendering
    var pdfjsPromise = null;
    var sharedWorker = null;
    function loadPdfJs() {
        if (pdfjsPromise) return pdfjsPromise;
        pdfjsPromise = new Promise(function (resolve, reject) {
            if (window.pdfjsLib) return resolve(window.pdfjsLib);
            var s = document.createElement('script');
            s.src = PDFJS_BASE + 'pdf.min.js';
            s.async = true;
            s.crossOrigin = 'anonymous';
            s.onload = function () {
                if (!window.pdfjsLib) return reject(new Error('pdf.js missing'));
                window.pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS_BASE + 'pdf.worker.min.js';
                resolve(window.pdfjsLib);
            };
            s.onerror = function () { reject(new Error('pdf.js failed to load')); };
            document.head.appendChild(s);
        });
        return pdfjsPromise;
    }

    // Content box of the cover (the image is fitted inside it, see .doc-cover)
    function coverBox(cover) {
        var cs = window.getComputedStyle(cover);
        return {
            w: cover.clientWidth - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight),
            h: cover.clientHeight - parseFloat(cs.paddingTop) - parseFloat(cs.paddingBottom)
        };
    }

    function dpr() { return Math.min(window.devicePixelRatio || 1, 2); }

    function targetWidth(cover) {
        return Math.max(160, Math.round(coverBox(cover).w * dpr()));
    }

    function renderCover(cover) {
        var src = cover.getAttribute('data-thumb-src');
        var key = cover.getAttribute('data-thumb-key');
        var wantW = targetWidth(cover);
        var boxH  = Math.max(120, Math.round(coverBox(cover).h * dpr()));

        return loadPdfJs().then(function (pdfjsLib) {
            if (!sharedWorker) {
                try { sharedWorker = new pdfjsLib.PDFWorker(); } catch (e) { sharedWorker = null; }
            }
            var task = pdfjsLib.getDocument({
                url: src,
                worker: sharedWorker || undefined,
                disableAutoFetch: true,
                disableStream: true,
                rangeChunkSize: 65536,
                isEvalSupported: false,
                cMapUrl: PDFJS_BASE + 'cmaps/',
                cMapPacked: true,
                standardFontDataUrl: PDFJS_BASE + 'standard_fonts/'
            });
            return task.promise.then(function (pdf) {
                return pdf.getPage(1).then(function (page) {
                    var base  = page.getViewport({ scale: 1 });
                    // Fit inside the cover box (portrait pages are height-bound)
                    var scale = Math.min(wantW / base.width, boxH / base.height);
                    scale = Math.max(scale, 0.1);
                    var vp = page.getViewport({ scale: scale });
                    var canvas = document.createElement('canvas');
                    canvas.width  = Math.ceil(vp.width);
                    canvas.height = Math.ceil(vp.height);
                    var ctx = canvas.getContext('2d', { alpha: false });
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, canvas.width, canvas.height);
                    return page.render({ canvasContext: ctx, viewport: vp }).promise.then(function () {
                        var data = canvas.toDataURL('image/jpeg', 0.82);
                        page.cleanup();
                        return data;
                    });
                }).then(function (data) {
                    task.destroy();
                    return data;
                }, function (err) {
                    task.destroy();
                    throw err;
                });
            }, function (err) {
                try { task.destroy(); } catch (e) { /* ignore */ }
                throw err;
            });
        }).then(function (data) {
            cachePut(key, data, wantW);
            showImage(cover, data);
        });
    }

    // Small queue so a long catalog doesn't render dozens of PDFs at once
    var queue = [];
    var running = 0;
    function pump() {
        while (running < MAX_PARALLEL && queue.length) {
            var cover = queue.shift();
            running++;
            renderCover(cover).catch(function () {
                // Any failure (blocked, offline CDN, corrupt PDF): keep the icon fallback
            }).then((function (c) {
                return function () {
                    c.classList.remove('is-loading');
                    running--;
                    pump();
                };
            })(cover));
        }
    }

    function requestCover(cover) {
        if (!cover || cover._thumbRequested) return;
        cover._thumbRequested = true;
        var cached = cacheGet(cover.getAttribute('data-thumb-key'));
        if (cached && cached.w >= targetWidth(cover) * 0.75) {
            showImage(cover, cached.src);
            return;
        }
        cover.classList.add('is-loading');
        queue.push(cover);
        pump();
    }

    var covers = cards.map(function (c) { return c.querySelector('.doc-cover[data-thumb-src]'); }).filter(Boolean);
    var observer = null;

    if ('IntersectionObserver' in window) {
        observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (!entry.isIntersecting) return;
                observer.unobserve(entry.target);
                requestCover(entry.target);
            });
        }, { rootMargin: '300px 0px' });
        covers.forEach(function (c) { observer.observe(c); });
    } else {
        covers.forEach(requestCover);
    }

    // Apply ?q= from the URL (after the observer exists)
    if (input && input.value) applySearch();
})();
