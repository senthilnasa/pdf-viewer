/**
 * Admin PDF thumbnails (page 1 rendered client-side with PDF.js, lazily).
 *  - [data-thumb-src][data-thumb-key] boxes get an <img> of page 1 when scrolled into view
 *    (same technique as the public catalog in assets/js/public.js; cached in localStorage).
 *  - input[type=file][data-pdf-preview] inside a .file-drop shows name, size, page count
 *    and a cover of the chosen file before it is uploaded.
 */
(function () {
    'use strict';
    var PDFJS_BASE = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/';
    var MAX_PARALLEL = 2;
    var CACHE_PREFIX = 'adm-thumb:';

    var pdfjsPromise = null;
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

    function cacheGet(k) { try { return localStorage.getItem(CACHE_PREFIX + k); } catch (_) { return null; } }
    function cachePut(k, v) {
        try { localStorage.setItem(CACHE_PREFIX + k, v); } catch (_) {
            // Quota: drop old thumbnails and give up quietly
            try { Object.keys(localStorage).forEach(function (x) { if (x.indexOf(CACHE_PREFIX) === 0) localStorage.removeItem(x); }); } catch (__) {}
        }
    }

    /** Render page 1 of a PDF source ({url} or {data}) to a JPEG data URL of ~width px. */
    function renderFirstPage(src, width) {
        return loadPdfJs().then(function (pdfjsLib) {
            var opts = {
                disableAutoFetch: true, disableStream: true, rangeChunkSize: 65536, isEvalSupported: false,
                cMapUrl: PDFJS_BASE + 'cmaps/', cMapPacked: true, standardFontDataUrl: PDFJS_BASE + 'standard_fonts/'
            };
            if (src.url) opts.url = src.url; else opts.data = src.data;
            var task = pdfjsLib.getDocument(opts);
            return task.promise.then(function (pdf) {
                var pages = pdf.numPages;
                return pdf.getPage(1).then(function (page) {
                    var base = page.getViewport({ scale: 1 });
                    var vp = page.getViewport({ scale: Math.max(0.1, width / base.width) });
                    var canvas = document.createElement('canvas');
                    canvas.width = Math.ceil(vp.width);
                    canvas.height = Math.ceil(vp.height);
                    var ctx = canvas.getContext('2d', { alpha: false });
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, canvas.width, canvas.height);
                    return page.render({ canvasContext: ctx, viewport: vp }).promise.then(function () {
                        var data = canvas.toDataURL('image/jpeg', 0.8);
                        page.cleanup();
                        task.destroy();
                        return { dataUrl: data, pages: pages };
                    });
                });
            }, function (err) { try { task.destroy(); } catch (_) {} throw err; });
        });
    }

    function show(box, src) {
        var img = new Image();
        img.alt = '';
        img.decoding = 'async';
        img.onload = function () {
            box.classList.remove('is-loading');
            Array.prototype.forEach.call(box.querySelectorAll('svg'), function (s) { s.style.display = 'none'; });
        };
        img.src = src;
        box.appendChild(img);
    }

    var queue = [], running = 0;
    function pump() {
        while (running < MAX_PARALLEL && queue.length) {
            var box = queue.shift();
            running++;
            var w = Math.min(320, Math.max(120, Math.round(box.clientWidth * Math.min(window.devicePixelRatio || 1, 2))));
            renderFirstPage({ url: box.getAttribute('data-thumb-src') }, w)
                .then((function (b) { return function (r) { cachePut(b.getAttribute('data-thumb-key'), r.dataUrl); show(b, r.dataUrl); }; })(box))
                .catch(function () { /* keep the icon fallback */ })
                .then((function (b) { return function () { b.classList.remove('is-loading'); running--; pump(); }; })(box));
        }
    }
    function request(box) {
        if (box._thumb) return;
        box._thumb = true;
        var cached = cacheGet(box.getAttribute('data-thumb-key'));
        if (cached) { show(box, cached); return; }
        box.classList.add('is-loading');
        queue.push(box);
        pump();
    }
    function observe(scope) {
        var boxes = (scope || document).querySelectorAll('[data-thumb-src][data-thumb-key]');
        if (!boxes.length) return;
        if ('IntersectionObserver' in window) {
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (en) { if (en.isIntersecting) { io.unobserve(en.target); request(en.target); } });
            }, { rootMargin: '200px 0px' });
            Array.prototype.forEach.call(boxes, function (b) { io.observe(b); });
        } else {
            Array.prototype.forEach.call(boxes, request);
        }
    }

    // ── Upload preview ──────────────────────────────────────────────────────
    function humanBytes(b) {
        if (b >= 1048576) return (b / 1048576).toFixed(1) + ' MB';
        if (b >= 1024) return Math.round(b / 1024) + ' KB';
        return b + ' bytes';
    }
    function previewFile(input) {
        var zone = input.closest('.file-drop');
        if (!zone) return;
        var f = input.files && input.files[0];
        zone.classList.toggle('has-file', !!f);
        if (!f) return;
        var cover = zone.querySelector('.file-preview-cover');
        var name = zone.querySelector('.file-preview-name');
        var meta = zone.querySelector('.file-preview-meta');
        if (name) name.textContent = f.name;
        if (meta) meta.textContent = humanBytes(f.size) + ' · reading…';
        if (cover) {
            Array.prototype.forEach.call(cover.querySelectorAll('img'), function (i) { i.remove(); });
            Array.prototype.forEach.call(cover.querySelectorAll('svg'), function (s) { s.style.display = ''; });
        }
        var isPdf = /\.pdf$/i.test(f.name) || f.type === 'application/pdf';
        if (!isPdf) { if (meta) meta.textContent = humanBytes(f.size) + ' · not a PDF'; return; }
        if (cover) cover.classList.add('is-loading');
        var token = (input._previewToken = {});
        f.arrayBuffer().then(function (buf) {
            return renderFirstPage({ data: new Uint8Array(buf) }, 200);
        }).then(function (r) {
            if (input._previewToken !== token) return;
            if (meta) meta.textContent = humanBytes(f.size) + ' · ' + r.pages + ' page' + (r.pages === 1 ? '' : 's');
            if (cover) show(cover, r.dataUrl);
        }).catch(function () {
            if (input._previewToken !== token) return;
            if (meta) meta.textContent = humanBytes(f.size) + ' · preview unavailable';
        }).then(function () { if (cover) cover.classList.remove('is-loading'); });
    }
    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t && t.matches && t.matches('input[type=file][data-pdf-preview]')) previewFile(t);
    });

    function init() { observe(); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
    window.AdminThumbs = { observe: observe, renderFirstPage: renderFirstPage };
})();
