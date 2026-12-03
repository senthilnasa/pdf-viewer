/**
 * PDF Viewer Platform — Flipbook
 * github.com/senthilnasa/pdf-viewer
 *
 * A responsive 3D flipbook on top of StPageFlip (MIT) and PDF.js.
 *
 *  - Pages are rendered lazily around the reader's position and cached, so a
 *    300-page document opens as fast as a 3-page one.
 *  - The book is sized to the stage and re-laid out on every resize / rotation
 *    (single page on phones and narrow windows, a two-page spread when there is
 *    room) while keeping the reader's place and the already-rendered pages.
 *  - Real page-curl in both layouts, swipe/drag on touch, pinch & double-tap
 *    zoom with panning, scrubber with live page preview, autoplay, ambient
 *    backdrop tinted by the current page, fullscreen with idle-hiding controls,
 *    keyboard shortcuts, resume-where-you-left-off and page-turn sounds.
 *
 * Public API (used by viewer.js and the toolbar button):
 *   window.openFlipbook(), window.closeFlipbook()
 */
(function () {
    'use strict';

    const CFG = window.FLIPBOOK_CONFIG || {};
    if (CFG.docKey === undefined && typeof VIEWER_CONFIG !== 'undefined') CFG.docKey = VIEWER_CONFIG.pdfId;
    if (!CFG.pdfUrl && typeof VIEWER_CONFIG !== 'undefined') CFG.pdfUrl = VIEWER_CONFIG.pdfUrl;
    const $   = (id) => document.getElementById(id);

    const overlay = $('fbOverlay');
    if (!overlay || typeof St === 'undefined' || typeof pdfjsLib === 'undefined') {
        // Library failed to load (offline CDN, blocker…): hide the entry point.
        document.querySelectorAll('#flipbookToggle, .fb-fab').forEach((b) => { b.style.display = 'none'; });
        window.openFlipbook = window.closeFlipbook = function () {};
        return;
    }

    const stage     = $('fbStage');
    const zoomLayer = $('fbZoomLayer');
    const frame     = $('fbFrame');
    const loading   = $('fbLoading');
    const thumbsEl  = $('fbThumbs');
    const scrub     = $('fbScrub');
    const preview   = $('fbScrubPreview');

    const store = {
        get(k, d) { try { const v = localStorage.getItem('fb:' + k); return v === null ? d : JSON.parse(v); } catch (_) { return d; } },
        set(k, v) { try { localStorage.setItem('fb:' + k, JSON.stringify(v)); } catch (_) {} },
    };

    const reduceMotion = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
    const coarse       = window.matchMedia && matchMedia('(hover: none) and (pointer: coarse)').matches;
    const THEMES       = ['ambient', 'midnight', 'studio', 'walnut'];
    const CACHE_LIMIT  = 36;   // rendered page canvases kept in memory

    const S = {
        open: false,
        doc: null,
        total: 0,
        ratio: 0.707,          // width / height of page 1
        pf: null,
        mode: 'double',        // effective layout
        layoutPref: 'auto',    // 'auto' | 'single' | 'double'
        dispW: 0, dispH: 0,
        cur: 0,                // index StPageFlip reports (left page of a spread)
        pageEls: [],
        cache: new Map(),      // idx -> canvas
        inflight: new Map(),   // idx -> Promise
        thumbs: new Map(),     // idx -> canvas (small)
        queueToken: 0,
        building: false,
        rebuildQueued: false,
        zoom: 1, panX: 0, panY: 0,
        sound: store.get('sound', true),
        theme: THEMES.includes(store.get('theme', 'ambient')) ? store.get('theme', 'ambient') : 'ambient',
        autoplay: null,
        thumbsOpen: store.get('thumbs', window.innerWidth > 700),
        lastW: 0, lastH: 0,
    };

    /* ================================================================
       Sound
    ================================================================ */
    const soundBase = CFG.soundBase || '../assets/sounds/';
    const audios = ['sound1.mp3', 'sound2.mp3', 'sound3.mp3'].map((f) => {
        const a = new Audio(soundBase + f); a.preload = 'none'; a.volume = .55; return a;
    });
    let audioCtx = null;
    function synthWhoosh() {
        try {
            audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
            const sr = audioCtx.sampleRate, dur = .22;
            const buf = audioCtx.createBuffer(1, Math.ceil(sr * dur), sr);
            const d = buf.getChannelData(0);
            for (let i = 0; i < d.length; i++) {
                const t = i / sr;
                d[i] = (Math.random() * 2 - 1) * Math.exp(-t * 18) * Math.sin(Math.PI * t / dur) * .3;
            }
            const f = audioCtx.createBiquadFilter(); f.type = 'bandpass'; f.frequency.value = 1300; f.Q.value = .7;
            const src = audioCtx.createBufferSource(); src.buffer = buf;
            src.connect(f); f.connect(audioCtx.destination); src.start();
        } catch (_) {}
    }
    function playFlip() {
        if (!S.sound) return;
        const a = audios[Math.floor(Math.random() * audios.length)];
        try {
            a.currentTime = 0;
            const p = a.play();
            if (p && p.catch) p.catch(synthWhoosh);
        } catch (_) { synthWhoosh(); }
    }

    /* ================================================================
       Open / close
    ================================================================ */
    window.openFlipbook = async function (startPage) {
        if (S.open) return;
        S.open = true;
        overlay.classList.remove('fb-hidden');
        document.body.style.overflow = 'hidden';
        applyTheme(S.theme);
        setThumbs(S.thumbsOpen, true);
        resetIdle();

        // Start where the reader is in the normal viewer (or where they left off).
        const viewerPage = window.pdfViewer && window.pdfViewer.getPage ? window.pdfViewer.getPage() : 1;
        let start = (typeof startPage === 'number' ? startPage : viewerPage) - 1;
        let resumed = false;
        if (start <= 0) {
            const saved = store.get('pos:' + CFG.docKey, 0);
            if (saved > 0) { start = saved; resumed = true; }
        }

        try {
            if (!S.doc) await loadDocument();
        } catch (err) {
            console.error('Flipbook load error', err);
            $('fbLoadingText').textContent = 'Could not load this document.';
            return;
        }
        start = Math.max(0, Math.min(S.total - 1, start || 0));
        await build(start);
        if (resumed && start > 0) {
            toast(`Resumed at page ${start + 1}`, 'Start over', () => goTo(0));
        }
        maybeShowHint();
    };

    window.closeFlipbook = function () {
        if (!S.open) return;
        S.open = false;
        stopAutoplay();
        closePops();
        exitFullscreen();
        overlay.classList.add('fb-hidden');
        overlay.classList.remove('is-idle');
        document.body.style.overflow = '';
        // Bring the normal viewer to the page the reader got to.
        if (window.pdfViewer && window.pdfViewer.goToPage && S.total) {
            window.pdfViewer.goToPage(visiblePages()[0] + 1);
        }
    };

    async function loadDocument() {
        const text = $('fbLoadingText'), bar = $('fbProgressBar');
        loading.classList.remove('is-done');
        text.textContent = 'Loading document…';

        const shared = window.pdfViewer && window.pdfViewer.getDoc && window.pdfViewer.getDoc();
        if (shared) {
            S.doc = shared;
        } else {
            const task = pdfjsLib.getDocument({ url: CFG.pdfUrl, withCredentials: true });
            let opened = false;   // ignore progress that streams in after open
            task.onProgress = (d) => {
                if (!opened && d.total) bar.style.width = Math.min(95, Math.round(d.loaded / d.total * 100)) + '%';
            };
            S.doc = await task.promise;
            opened = true;
        }
        S.total = S.doc.numPages;
        const p1 = await S.doc.getPage(1);
        const vp = p1.getViewport({ scale: 1 });
        S.ratio = vp.width / vp.height;
        bar.style.width = '100%';
        scrub.max = String(S.total);
        buildThumbStrip();
    }

    /* ================================================================
       Layout
    ================================================================ */
    function computeLayout() {
        const w = stage.clientWidth, h = stage.clientHeight;
        const narrow = window.innerWidth <= 700;
        const padX = narrow ? 10 : (window.innerWidth <= 1024 ? 64 : 96);   // room for the arrows
        // In fullscreen the bars float over the stage: keep the book clear of them
        const full = overlay.classList.contains('is-full');
        const padY = full ? (narrow ? 52 : 58) : (narrow ? 14 : 30);
        const availW = Math.max(120, w - padX * 2 - 20);   // 20: page-edge thickness
        const availH = Math.max(120, h - padY * 2);
        const r = S.ratio;

        // Single page that fits
        let sH = availH, sW = sH * r;
        if (sW > availW) { sW = availW; sH = sW / r; }
        // Two-page spread that fits
        let dH = availH, dW = dH * r;
        if (dW * 2 > availW) { dW = availW / 2; dH = dW / r; }

        let mode;
        if (S.total < 2 || S.layoutPref === 'single') mode = 'single';
        else if (S.layoutPref === 'double') mode = narrow ? 'single' : 'double';
        // Auto: use a spread unless it would make the pages much smaller
        else mode = (!narrow && dH >= sH * 0.72) ? 'double' : 'single';

        const pw = Math.floor(mode === 'double' ? dW : sW);
        const ph = Math.floor(pw / r);
        return { mode, w: Math.max(60, pw), h: Math.max(80, ph) };
    }

    /* ================================================================
       Build (and rebuild on resize / layout change)
    ================================================================ */
    async function build(startIdx) {
        if (S.building) { S.rebuildQueued = true; return; }
        S.building = true;
        try {
            const L = computeLayout();
            S.mode = L.mode; S.dispW = L.w; S.dispH = L.h;
            S.lastW = stage.clientWidth; S.lastH = stage.clientHeight;
            resetZoom(true);

            // Tear down the old book. StPageFlip.destroy() removes its host
            // element, so a fresh #fbBook is created every time.
            if (S.pf) { try { S.pf.destroy(); } catch (_) {} S.pf = null; }
            const old = $('fbBook');
            if (old) old.remove();
            const book = document.createElement('div');
            book.id = 'fbBook';
            const spread = S.mode === 'double' ? 2 : 1;
            book.style.width  = (S.dispW * spread) + 'px';
            book.style.height = S.dispH + 'px';
            frame.insertBefore(book, frame.querySelector('.fb-spine'));
            frame.style.width  = (S.dispW * spread) + 'px';
            frame.style.height = S.dispH + 'px';

            // Page elements — cached canvases are re-used (scaled by CSS until a
            // sharper render replaces them), everything else gets a skeleton.
            S.pageEls = [];
            for (let i = 0; i < S.total; i++) {
                const el = document.createElement('div');
                el.className = 'fb-page';
                if (i === 0 || i === S.total - 1) el.dataset.density = 'hard';
                el.dataset.idx = i;
                const cached = S.cache.get(i);
                if (cached) el.appendChild(cached);
                else el.innerHTML = `<div class="fb-page-ph"><b>${i + 1}</b>Loading…</div>`;
                book.appendChild(el);
                S.pageEls.push(el);
            }

            const pf = new St.PageFlip(book, {
                width: S.dispW, height: S.dispH,
                size: 'fixed',
                minWidth: S.dispW, maxWidth: S.dispW, minHeight: S.dispH, maxHeight: S.dispH,
                autoSize: false,
                usePortrait: S.mode === 'single',
                showCover: true,
                drawShadow: true,
                maxShadowOpacity: .55,
                flippingTime: reduceMotion ? 250 : (S.mode === 'single' ? 650 : 850),
                startPage: Math.max(0, Math.min(S.total - 1, startIdx || 0)),
                mobileScrollSupport: false,
                swipeDistance: 25,
                clickEventForward: true,
                useMouseEvents: true,
                showPageCorners: !coarse,
                // Must stay false: StPageFlip's flipPrev() is implemented as a
                // "click" at the left edge, so true silently broke going back
                // on touch devices. Touch taps never reach StPageFlip anyway
                // (handled in the capture-phase touch handlers below).
                disableFlipByClick: false,
                startZIndex: 0,
            });
            pf.loadFromHTML(S.pageEls);
            pf.on('flip', (e) => onPageChange(e.data));
            pf.on('changeState', (e) => {
                if (e.data === 'flipping') playFlip();
                if (e.data === 'user_fold' || e.data === 'flipping') prefetch(S.cur);
            });
            S.pf = pf;

            S.cur = safeIndex();
            await renderAround(S.cur, true);
            loading.classList.add('is-done');
            onPageChange(S.cur, true);
        } finally {
            S.building = false;
            if (S.rebuildQueued) {
                S.rebuildQueued = false;
                build(visiblePages()[0]);
            }
        }
    }

    function safeIndex() {
        try { return S.pf ? S.pf.getCurrentPageIndex() : 0; } catch (_) { return 0; }
    }

    // Re-layout when the stage size changes (window resize, rotation, fullscreen,
    // thumbnail strip toggle, mobile URL bar…). Ignores sub-3% jitter.
    let resizeTimer = null;
    const onStageResize = () => {
        if (!S.open || !S.doc) return;
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(() => {
            const L = computeLayout();
            const changed = L.mode !== S.mode || Math.abs(L.w - S.dispW) / S.dispW > 0.03;
            if (changed) build(visiblePages()[0]);
        }, 160);
    };
    if ('ResizeObserver' in window) new ResizeObserver(onStageResize).observe(stage);
    else window.addEventListener('resize', onStageResize);

    /* ================================================================
       Page rendering (lazy, cached, sharp on HiDPI & when zoomed)
    ================================================================ */
    function targetWidth() {
        const dpr = Math.min(window.devicePixelRatio || 1, 2.5);
        return Math.round(S.dispW * dpr * Math.min(Math.max(S.zoom, 1), 2.2));
    }

    function renderPage(idx) {
        if (idx < 0 || idx >= S.total) return Promise.resolve();
        const want = targetWidth();
        const have = S.cache.get(idx);
        if (have && have.width >= want * 0.92) { attach(idx, have); return Promise.resolve(); }
        if (S.inflight.has(idx)) return S.inflight.get(idx);

        const job = (async () => {
            const page = await S.doc.getPage(idx + 1);
            const base = page.getViewport({ scale: 1 });
            const W = want, H = Math.round(want / S.ratio);
            const scale = Math.min(W / base.width, H / base.height);
            const vp = page.getViewport({ scale });
            const cv = document.createElement('canvas');
            cv.width = W; cv.height = H;
            const ctx = cv.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, H);
            // Centre pages whose aspect ratio differs from page 1
            await page.render({
                canvasContext: ctx, viewport: vp,
                transform: [1, 0, 0, 1, Math.round((W - vp.width) / 2), Math.round((H - vp.height) / 2)],
            }).promise;
            const prev = S.cache.get(idx);
            S.cache.set(idx, cv);
            attach(idx, cv);
            if (prev && prev !== cv) { prev.width = prev.height = 0; }
            evict();
        })().catch((err) => {
            if (err && err.name !== 'RenderingCancelledException') console.warn('Flipbook render', idx + 1, err);
        }).finally(() => S.inflight.delete(idx));

        S.inflight.set(idx, job);
        return job;
    }

    function attach(idx, cv) {
        const el = S.pageEls[idx];
        if (!el || cv.parentNode === el) return;
        el.querySelectorAll('.fb-page-ph, canvas').forEach((n) => n.remove());
        el.appendChild(cv);
        if (visiblePages().includes(idx)) updateGlow();
    }

    function evict() {
        if (S.cache.size <= CACHE_LIMIT) return;
        const far = [...S.cache.keys()].sort((a, b) => Math.abs(b - S.cur) - Math.abs(a - S.cur));
        while (S.cache.size > CACHE_LIMIT && far.length) {
            const idx = far.shift();
            if (Math.abs(idx - S.cur) <= 6) break;
            const cv = S.cache.get(idx);
            S.cache.delete(idx);
            const el = S.pageEls[idx];
            if (el) {
                if (cv && cv.parentNode === el) cv.remove();
                el.insertAdjacentHTML('beforeend', `<div class="fb-page-ph"><b>${idx + 1}</b>Loading…</div>`);
            }
            if (cv) { cv.width = cv.height = 0; }
        }
    }

    // Render the visible pages first, then fan out in reading direction.
    async function renderAround(center, visibleOnly) {
        const token = ++S.queueToken;
        const vis = visiblePages(center);
        await Promise.all(vis.map(renderPage));
        if (visibleOnly === true) { renderAround(center); return; }
        const order = [];
        for (let d = 1; d <= 5; d++) {
            order.push(vis[vis.length - 1] + d);
            if (d <= 3) order.push(vis[0] - d);
        }
        for (const i of order) {
            if (token !== S.queueToken || !S.open) return;
            if (i >= 0 && i < S.total) await renderPage(i);
        }
    }
    function prefetch(center) {
        const v = visiblePages(center);
        [v[v.length - 1] + 1, v[v.length - 1] + 2, v[0] - 1, v[0] - 2].forEach((i) => renderPage(i));
    }

    /* ================================================================
       Page state / UI
    ================================================================ */
    // Pages shown for a given StPageFlip index (cover + back cover stand alone
    // in a spread).
    function visiblePages(idx) {
        const i = typeof idx === 'number' ? idx : S.cur;
        if (S.mode !== 'double' || i === 0) return [i];
        const left = i % 2 === 1 ? i : i - 1;
        return left + 1 < S.total ? [left, left + 1] : [left];
    }

    function onPageChange(idx, initial) {
        S.cur = idx;
        const vis = visiblePages();
        const first = vis[0] + 1, last = vis[vis.length - 1] + 1;

        $('fbPill').textContent = (first === last ? first : `${first}–${last}`) + ' / ' + S.total;
        $('fbSub').textContent  = `Page ${first}${first !== last ? '–' + last : ''} of ${S.total}`;
        scrub.value = String(first);
        const pct = S.total > 1 ? ((last - 1) / (S.total - 1)) * 100 : 100;
        scrub.style.setProperty('--fb-fill', pct + '%');
        $('fbReadBar').style.width = pct + '%';

        $('fbPrev').disabled = first <= 1;
        $('fbNext').disabled = last >= S.total;

        // Thumbnails
        thumbsEl.querySelectorAll('.fb-thumb.is-active').forEach((t) => t.classList.remove('is-active'));
        vis.forEach((v) => {
            const t = thumbsEl.children[v];
            if (t) t.classList.add('is-active');
        });
        const act = thumbsEl.children[vis[0]];
        if (act && S.thumbsOpen) {
            const left = act.offsetLeft - thumbsEl.clientWidth / 2 + act.offsetWidth / 2;
            thumbsEl.scrollTo({ left, behavior: initial ? 'auto' : 'smooth' });
        }

        decorate();
        updateGlow();
        renderAround(idx);
        store.set('pos:' + CFG.docKey, vis[0] >= S.total - 1 ? 0 : vis[0]);

        // Analytics: count the pages the reader actually saw
        if (window.pdfViewer && window.pdfViewer.trackPage) vis.forEach((v) => window.pdfViewer.trackPage(v + 1));

        if (S.autoplay && last >= S.total) stopAutoplay();
    }

    // Book-like decorations: centre the closed book, page-block thickness, spine.
    function decorate() {
        const vis = visiblePages();
        const dbl = S.mode === 'double';
        const coverAlone = dbl && vis.length === 1 && vis[0] === 0;
        const backAlone  = dbl && vis.length === 1 && vis[0] !== 0;

        // When only the front (or back) cover shows, slide the book so it sits in the middle
        let shift = 0;
        if (coverAlone) shift = -S.dispW / 2;
        if (backAlone)  shift =  S.dispW / 2;
        frame.style.transform = shift ? `translateX(${shift}px)` : '';
        frame.classList.toggle('has-spine', dbl && vis.length === 2);

        const shadow = frame.querySelector('.fb-book-shadow');
        shadow.style.left  = coverAlone ? '50%' : '0';
        shadow.style.right = backAlone ? '50%' : '0';

        // Paper-block thickness: pages already read on the left, the rest on
        // the right (at the covers one side is naturally 0 wide).
        const maxEdge = Math.max(6, Math.min(14, S.total / 3));
        const readFrac = S.total > 1 ? vis[vis.length - 1] / (S.total - 1) : 0;
        frame.querySelector('.fb-edge-l').style.width = Math.round(maxEdge * (S.mode === 'double' ? readFrac : 0)) + 'px';
        frame.querySelector('.fb-edge-r').style.width = Math.round(maxEdge * (1 - readFrac)) + 'px';

        syncLayoutBtn();
    }

    // Ambient backdrop: tint the glow with the average colour of the page.
    const glowCanvas = document.createElement('canvas');
    glowCanvas.width = glowCanvas.height = 6;
    function updateGlow() {
        if (S.theme !== 'ambient') return;
        const cv = S.cache.get(visiblePages()[0]);
        if (!cv || !cv.width) return;
        try {
            const g = glowCanvas.getContext('2d', { willReadFrequently: true });
            g.drawImage(cv, 0, 0, 6, 6);
            const d = g.getImageData(0, 0, 6, 6).data;
            let r = 0, gr = 0, b = 0, n = 0;
            for (let i = 0; i < d.length; i += 4) {
                // Weight saturated pixels more so white margins don't wash it out
                const max = Math.max(d[i], d[i + 1], d[i + 2]), min = Math.min(d[i], d[i + 1], d[i + 2]);
                const w = 0.15 + (max - min) / 255;
                r += d[i] * w; gr += d[i + 1] * w; b += d[i + 2] * w; n += w;
            }
            r /= n; gr /= n; b /= n;
            // Push towards a vivid tone; very pale pages fall back to indigo
            const sat = Math.max(r, gr, b) - Math.min(r, gr, b);
            if (sat < 18) { r = 99; gr = 102; b = 241; }
            overlay.style.setProperty('--fb-glow', `${Math.round(r)}, ${Math.round(gr)}, ${Math.round(b)}`);
        } catch (_) {}
    }

    /* ================================================================
       Navigation
    ================================================================ */
    function next() { if (S.pf && S.zoom === 1) S.pf.flipNext('bottom'); else if (S.pf) { resetZoom(); S.pf.flipNext('bottom'); } }
    function prev() { if (S.pf && S.zoom === 1) S.pf.flipPrev('bottom'); else if (S.pf) { resetZoom(); S.pf.flipPrev('bottom'); } }
    function goTo(idx) {
        if (!S.pf) return;
        idx = Math.max(0, Math.min(S.total - 1, idx));
        if (visiblePages().includes(idx)) return;
        resetZoom();
        renderPage(idx);
        const dist = Math.abs(idx - S.cur);
        // Animate short jumps; teleport long ones (a 200-page flip looks silly)
        if (dist <= 2 * (S.mode === 'double' ? 2 : 1) || reduceMotion) S.pf.flip(idx, 'top');
        else { S.pf.turnToPage(idx); playFlip(); }
    }
    window.fbFlipNext = next;
    window.fbFlipPrev = prev;

    $('fbPrev').addEventListener('click', prev);
    $('fbNext').addEventListener('click', next);
    $('fbDockPrev').addEventListener('click', prev);
    $('fbDockNext').addEventListener('click', next);
    $('fbClose').addEventListener('click', () => window.closeFlipbook());
    $('fbToPdf').addEventListener('click', () => window.closeFlipbook());

    /* Scrubber with page preview */
    function showPreview(page) {
        const fill = S.total > 1 ? (page - 1) / (S.total - 1) : 0;
        const x = 9 + fill * (scrub.clientWidth - 18);
        preview.style.left = x + 'px';
        preview.querySelector('span').textContent = 'Page ' + page;
        const c = preview.querySelector('canvas');
        const th = S.thumbs.get(page - 1);
        c.width = 84 * 2; c.height = Math.round(84 * 2 / S.ratio);
        const ctx = c.getContext('2d');
        ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height);
        if (th && th.width) ctx.drawImage(th, 0, 0, c.width, c.height);
        else renderThumb(page - 1).then(() => {
            const t = S.thumbs.get(page - 1);
            if (t && +scrub.value === page) ctx.drawImage(t, 0, 0, c.width, c.height);
        });
        preview.classList.add('is-on');
    }
    scrub.addEventListener('input', () => {
        const p = +scrub.value;
        scrub.style.setProperty('--fb-fill', (S.total > 1 ? (p - 1) / (S.total - 1) * 100 : 100) + '%');
        showPreview(p);
    });
    scrub.addEventListener('change', () => { preview.classList.remove('is-on'); goTo(+scrub.value - 1); });
    ['pointerup', 'blur', 'touchend'].forEach((ev) => scrub.addEventListener(ev, () => setTimeout(() => preview.classList.remove('is-on'), 250)));

    /* ================================================================
       Thumbnails
    ================================================================ */
    let thumbObserver = null;
    function buildThumbStrip() {
        thumbsEl.innerHTML = '';
        if (thumbObserver) thumbObserver.disconnect();
        const h = Math.round(58 / S.ratio);
        for (let i = 0; i < S.total; i++) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'fb-thumb';
            b.dataset.idx = i;
            b.title = 'Page ' + (i + 1);
            b.innerHTML = `<div class="fb-thumb-ph" style="height:${h}px"></div><span>${i + 1}</span>`;
            b.addEventListener('click', () => goTo(i));
            thumbsEl.appendChild(b);
        }
        thumbObserver = new IntersectionObserver((entries) => {
            entries.forEach((en) => {
                if (!en.isIntersecting) return;
                const i = +en.target.dataset.idx;
                thumbObserver.unobserve(en.target);
                renderThumb(i).then(() => {
                    const t = S.thumbs.get(i);
                    const ph = en.target.querySelector('.fb-thumb-ph');
                    if (t && ph) {
                        const c = document.createElement('canvas');
                        c.width = t.width; c.height = t.height;
                        c.getContext('2d').drawImage(t, 0, 0);
                        ph.replaceWith(c);
                    }
                });
            });
        }, { root: thumbsEl, rootMargin: '0px 300px' });
        thumbsEl.querySelectorAll('.fb-thumb').forEach((t) => thumbObserver.observe(t));
    }

    const thumbJobs = new Map();
    function renderThumb(idx) {
        if (S.thumbs.has(idx)) return Promise.resolve();
        if (thumbJobs.has(idx)) return thumbJobs.get(idx);
        const job = (async () => {
            const page = await S.doc.getPage(idx + 1);
            const base = page.getViewport({ scale: 1 });
            const W = 116, H = Math.round(W / S.ratio);
            const vp = page.getViewport({ scale: Math.min(W / base.width, H / base.height) });
            const c = document.createElement('canvas');
            c.width = W; c.height = H;
            const ctx = c.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, W, H);
            await page.render({ canvasContext: ctx, viewport: vp, transform: [1, 0, 0, 1, (W - vp.width) / 2, (H - vp.height) / 2] }).promise;
            S.thumbs.set(idx, c);
        })().catch(() => {}).finally(() => thumbJobs.delete(idx));
        thumbJobs.set(idx, job);
        return job;
    }

    function setThumbs(open, silent) {
        S.thumbsOpen = open;
        thumbsEl.classList.toggle('is-open', open);
        $('fbThumbsBtn').classList.toggle('is-on', open);
        $('fbThumbsBtn').setAttribute('aria-pressed', String(open));
        if (!silent) store.set('thumbs', open);
        if (open) setTimeout(() => onPageChangeScrollOnly(), 380);
    }
    function onPageChangeScrollOnly() {
        const act = thumbsEl.children[visiblePages()[0]];
        if (act) thumbsEl.scrollTo({ left: act.offsetLeft - thumbsEl.clientWidth / 2 + act.offsetWidth / 2 });
    }
    $('fbThumbsBtn').addEventListener('click', () => setThumbs(!S.thumbsOpen));

    /* ================================================================
       Zoom & pan (buttons, Ctrl+wheel, pinch, double-tap, drag to pan)
    ================================================================ */
    const ZMIN = 1, ZMAX = 3;
    let zoomRenderTimer = null;

    function applyZoom() {
        clampPan();
        zoomLayer.style.transform = S.zoom === 1 ? '' : `translate(${S.panX}px, ${S.panY}px) scale(${S.zoom})`;
        stage.classList.toggle('is-zoomed', S.zoom > 1);
        $('fbZoomLabel').textContent = Math.round(S.zoom * 100) + '%';
        $('fbZoomOut').disabled = S.zoom <= ZMIN;
        $('fbZoomIn').disabled  = S.zoom >= ZMAX;
        // Re-render visible pages sharper once zooming settles
        clearTimeout(zoomRenderTimer);
        if (S.zoom > 1) zoomRenderTimer = setTimeout(() => visiblePages().forEach(renderPage), 250);
    }
    function clampPan() {
        const fw = frame.offsetWidth * S.zoom, fh = frame.offsetHeight * S.zoom;
        const mx = Math.max(0, (fw - stage.clientWidth) / 2 + 40);
        const my = Math.max(0, (fh - stage.clientHeight) / 2 + 40);
        S.panX = Math.max(-mx, Math.min(mx, S.panX));
        S.panY = Math.max(-my, Math.min(my, S.panY));
    }
    function setZoom(z, cx, cy) {
        z = Math.max(ZMIN, Math.min(ZMAX, +z.toFixed(2)));
        if (z === S.zoom) return;
        // Keep the point under the cursor/fingers fixed
        if (typeof cx === 'number') {
            const r = stage.getBoundingClientRect();
            const ox = cx - (r.left + r.width / 2), oy = cy - (r.top + r.height / 2);
            const k = z / S.zoom;
            S.panX = ox - (ox - S.panX) * k;
            S.panY = oy - (oy - S.panY) * k;
        }
        if (z === 1) { S.panX = 0; S.panY = 0; }
        S.zoom = z;
        applyZoom();
    }
    function resetZoom(silent) {
        S.zoom = 1; S.panX = 0; S.panY = 0;
        if (!silent) applyZoom();
        else { zoomLayer.style.transform = ''; stage.classList.remove('is-zoomed'); $('fbZoomLabel').textContent = '100%'; }
    }
    $('fbZoomIn').addEventListener('click',  () => setZoom(S.zoom + .5));
    $('fbZoomOut').addEventListener('click', () => setZoom(S.zoom - .5));

    stage.addEventListener('wheel', (e) => {
        if (!S.open) return;
        if (e.ctrlKey || e.metaKey) {
            e.preventDefault();
            setZoom(S.zoom * (e.deltaY < 0 ? 1.12 : 1 / 1.12), e.clientX, e.clientY);
        } else if (S.zoom > 1) {
            e.preventDefault();
            S.panX -= e.deltaX; S.panY -= e.deltaY; applyZoom();
        } else if (Math.abs(e.deltaY) > 30 || Math.abs(e.deltaX) > 30) {
            // Wheel / trackpad swipe turns pages (throttled)
            e.preventDefault();
            wheelTurn(e.deltaY + e.deltaX > 0 ? 1 : -1);
        }
    }, { passive: false });
    let wheelLock = 0;
    function wheelTurn(dir) {
        const now = Date.now();
        if (now < wheelLock) return;
        wheelLock = now + 650;
        dir > 0 ? next() : prev();
    }

    // Pointer handling in the capture phase so StPageFlip never sees gestures
    // that belong to zoom / pan.
    let pan = null, pinch = null;
    const dist = (a, b) => Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY);

    stage.addEventListener('mousedown', (e) => {
        if (S.zoom > 1 && e.button === 0) {
            e.stopPropagation(); e.preventDefault();
            pan = { x: e.clientX, y: e.clientY, px: S.panX, py: S.panY };
            stage.classList.add('is-panning');
        }
    }, true);
    window.addEventListener('mousemove', (e) => {
        if (!pan) return;
        S.panX = pan.px + (e.clientX - pan.x); S.panY = pan.py + (e.clientY - pan.y);
        applyZoom();
    });
    window.addEventListener('mouseup', () => { if (pan) { pan = null; stage.classList.remove('is-panning'); } });

    /*
     * Touch. All touch gestures on the stage are handled here, in the capture
     * phase, and never reach StPageFlip: its own touch handling turned a
     * right-swipe into a drag from the wrong side in single-page (phone)
     * mode, so swiping back did nothing. Page turns still use StPageFlip's
     * animated flipNext/flipPrev, so the page curl is unchanged.
     *   swipe ← / →          next / previous page
     *   tap right / left ⅓   next / previous page
     *   double-tap           zoom in / out
     *   pinch                zoom;  one-finger drag while zoomed = pan
     */
    let touch = null, tapTimer = null;
    const ownsTarget = (e) => !e.target.closest('button, a, input, .fb-toast, .fb-pop');

    stage.addEventListener('touchstart', (e) => {
        if (!ownsTarget(e)) return;
        e.stopPropagation();
        if (e.touches.length === 2) {
            pinch = { d: dist(e.touches[0], e.touches[1]), z: S.zoom };
            stage.classList.add('is-pinching');
            pan = null; touch = null;
        } else if (e.touches.length === 1) {
            const t = e.touches[0];
            touch = { x: t.clientX, y: t.clientY, t: Date.now(), moved: false };
            if (S.zoom > 1) pan = { x: t.clientX, y: t.clientY, px: S.panX, py: S.panY };
        }
    }, { capture: true, passive: true });

    stage.addEventListener('touchmove', (e) => {
        if (!ownsTarget(e)) return;
        e.stopPropagation();
        if (e.cancelable) e.preventDefault();          // no page scroll / overscroll bounce
        if (pinch && e.touches.length === 2) {
            const a = e.touches[0], b = e.touches[1];
            setZoom(pinch.z * dist(a, b) / pinch.d, (a.clientX + b.clientX) / 2, (a.clientY + b.clientY) / 2);
        } else if (e.touches.length === 1 && touch) {
            const t = e.touches[0];
            if (Math.hypot(t.clientX - touch.x, t.clientY - touch.y) > 10) touch.moved = true;
            if (pan) {
                S.panX = pan.px + (t.clientX - pan.x); S.panY = pan.py + (t.clientY - pan.y);
                applyZoom();
            }
        }
    }, { capture: true, passive: false });

    stage.addEventListener('touchend', (e) => {
        if (!ownsTarget(e)) return;
        e.stopPropagation();
        // Stop the browser's emulated mouse events, which StPageFlip would
        // otherwise treat as a click on the page.
        if (e.cancelable) e.preventDefault();

        if (pinch) {
            if (e.touches.length < 2) {
                pinch = null; stage.classList.remove('is-pinching');
                if (S.zoom < 1.05) resetZoom();
            }
            touch = null;
            return;
        }
        const wasPanning = !!pan && S.zoom > 1;
        if (e.touches.length === 0) pan = null;
        if (!touch || e.changedTouches.length !== 1) return;

        const t = e.changedTouches[0];
        const dx = t.clientX - touch.x, dy = t.clientY - touch.y;
        const dt = Date.now() - touch.t;
        const start = touch;
        touch = null;

        // Swipe (only when not zoomed — then a drag pans)
        if (!wasPanning && Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy) * 1.3 && dt < 800) {
            clearTimeout(tapTimer); tapTimer = null;
            dx < 0 ? next() : prev();
            return;
        }
        if (start.moved) return;

        // Tap: wait briefly to see whether it becomes a double-tap
        if (tapTimer) {
            clearTimeout(tapTimer); tapTimer = null;
            S.zoom > 1 ? setZoom(1) : setZoom(2.2, t.clientX, t.clientY);
            return;
        }
        tapTimer = setTimeout(() => {
            tapTimer = null;
            if (S.zoom > 1) return;                 // taps don't turn pages while zoomed
            const r = stage.getBoundingClientRect();
            const rel = (t.clientX - r.left) / r.width;
            if (rel > 0.66) next();
            else if (rel < 0.34) prev();
        }, 260);
    }, { capture: true, passive: false });

    stage.addEventListener('touchcancel', () => { touch = null; pan = null; pinch = null; stage.classList.remove('is-pinching'); }, { capture: true, passive: true });
    stage.addEventListener('dblclick', (e) => {
        if (coarse) return;
        // Desktop double-click on the margin around the book toggles zoom
        if (e.target === stage || e.target === zoomLayer) {
            S.zoom > 1 ? setZoom(1) : setZoom(2, e.clientX, e.clientY);
        }
    });

    /* ================================================================
       Sound, layout, theme, autoplay, fullscreen, help
    ================================================================ */
    function syncSoundBtn() {
        const b = $('fbSoundBtn');
        b.classList.toggle('is-on', S.sound);
        b.setAttribute('aria-pressed', String(S.sound));
        b.querySelector('.fb-ico-on').style.display  = S.sound ? '' : 'none';
        b.querySelector('.fb-ico-off').style.display = S.sound ? 'none' : '';
    }
    $('fbSoundBtn').addEventListener('click', () => { S.sound = !S.sound; store.set('sound', S.sound); syncSoundBtn(); if (S.sound) playFlip(); });
    syncSoundBtn();

    $('fbLayoutBtn').addEventListener('click', () => {
        S.layoutPref = S.mode === 'double' ? 'single' : 'double';
        if (S.layoutPref === 'double' && window.innerWidth <= 700) {
            toast('Two-page view needs a wider screen');
            S.layoutPref = 'auto';
            return;
        }
        build(visiblePages()[0]);
    });
    function syncLayoutBtn() {
        const lbl = $('fbLayoutBtn').querySelector('.fb-lbl');
        if (lbl) lbl.textContent = S.mode === 'double' ? 'Two pages' : 'Single page';
        $('fbLayoutBtn').title = S.mode === 'double' ? 'Switch to single page' : 'Switch to two-page spread';
    }

    function applyTheme(t) {
        S.theme = t;
        THEMES.forEach((x) => overlay.classList.toggle('fb-theme-' + x, x === t));
        overlay.querySelectorAll('.fb-theme-opt').forEach((o) => o.classList.toggle('is-on', o.dataset.theme === t));
        store.set('theme', t);
        if (t === 'ambient') updateGlow();
        else overlay.style.setProperty('--fb-glow', t === 'walnut' ? '245, 158, 11' : '99, 102, 241');
    }
    overlay.querySelectorAll('.fb-theme-opt').forEach((o) => o.addEventListener('click', () => applyTheme(o.dataset.theme)));

    function togglePop(id) {
        const el = $(id), open = !el.classList.contains('is-open');
        closePops();
        el.classList.toggle('is-open', open);
    }
    function closePops() { overlay.querySelectorAll('.fb-pop.is-open').forEach((p) => p.classList.remove('is-open')); }
    $('fbThemeBtn').addEventListener('click', (e) => { e.stopPropagation(); togglePop('fbThemePop'); });
    $('fbHelpBtn').addEventListener('click', (e) => { e.stopPropagation(); togglePop('fbHelpPop'); });
    overlay.addEventListener('click', (e) => { if (!e.target.closest('.fb-pop')) closePops(); });

    function startAutoplay() {
        stopAutoplay();
        if (visiblePages().slice(-1)[0] >= S.total - 1) goTo(0);
        S.autoplay = setInterval(() => {
            if (visiblePages().slice(-1)[0] >= S.total - 1) { stopAutoplay(); return; }
            next();
        }, 3800);
        $('fbPlayBtn').classList.add('is-on');
        $('fbPlayBtn').setAttribute('aria-pressed', 'true');
        $('fbPlayBtn').querySelector('.fb-ico-play').style.display = 'none';
        $('fbPlayBtn').querySelector('.fb-ico-pause').style.display = '';
    }
    function stopAutoplay() {
        if (S.autoplay) clearInterval(S.autoplay);
        S.autoplay = null;
        const b = $('fbPlayBtn');
        b.classList.remove('is-on');
        b.setAttribute('aria-pressed', 'false');
        b.querySelector('.fb-ico-play').style.display = '';
        b.querySelector('.fb-ico-pause').style.display = 'none';
    }
    $('fbPlayBtn').addEventListener('click', () => (S.autoplay ? stopAutoplay() : startAutoplay()));

    /*
     * Fullscreen. Native element fullscreen is tried first (standard + WebKit
     * prefixed). Many places a shared link is opened refuse it silently —
     * iPhone Safari, in-app browsers (WhatsApp, Instagram, LinkedIn…), iframes
     * without allowfullscreen, embedded webviews — and the button used to do
     * nothing there. In that case we fall back to an "immersive" mode: the book
     * takes the whole window and the controls float over it and auto-hide.
     */
    const fsBtn = $('fbFullBtn');
    const nativeFsEl = () => document.fullscreenElement || document.webkitFullscreenElement || null;
    const isFull = () => nativeFsEl() === overlay || overlay.classList.contains('is-immersive');

    function syncFullUI() {
        const on = isFull();
        overlay.classList.toggle('is-full', on);
        fsBtn.classList.toggle('is-on', on);
        fsBtn.setAttribute('aria-pressed', String(on));
        fsBtn.title = on ? 'Exit fullscreen (F)' : 'Fullscreen (F)';
        fsBtn.querySelector('.fb-ico-enter').style.display = on ? 'none' : '';
        fsBtn.querySelector('.fb-ico-exit').style.display  = on ? '' : 'none';
        resetIdle();
    }
    function setImmersive(on) {
        overlay.classList.toggle('is-immersive', on);
        syncFullUI();
    }
    function enterFullscreen() {
        const req = overlay.requestFullscreen || overlay.webkitRequestFullscreen;
        const allowed = document.fullscreenEnabled !== false && document.webkitFullscreenEnabled !== false;
        if (!req || !allowed) { setImmersive(true); return; }
        let settled = false;
        const fallback = () => { if (!settled) { settled = true; if (nativeFsEl() !== overlay) setImmersive(true); } };
        try {
            const p = req.call(overlay, { navigationUI: 'hide' });
            if (p && typeof p.then === 'function') p.then(() => { settled = true; syncFullUI(); }, fallback);
        } catch (_) { fallback(); return; }
        // Some browsers neither resolve nor reject when they refuse
        setTimeout(fallback, 600);
    }
    function exitFullscreen() {
        overlay.classList.remove('is-immersive');
        if (nativeFsEl()) {
            const ex = document.exitFullscreen || document.webkitExitFullscreen;
            try { const p = ex && ex.call(document); if (p && p.catch) p.catch(() => {}); } catch (_) {}
        }
        syncFullUI();
    }
    function toggleFullscreen() { isFull() ? exitFullscreen() : enterFullscreen(); }

    fsBtn.addEventListener('click', toggleFullscreen);
    ['fullscreenchange', 'webkitfullscreenchange'].forEach((ev) => document.addEventListener(ev, () => {
        if (nativeFsEl() === overlay) overlay.classList.remove('is-immersive');
        syncFullUI();
    }));

    // Controls fade out after a few idle seconds in fullscreen / autoplay
    let idleTimer = null;
    function resetIdle() {
        overlay.classList.remove('is-idle');
        clearTimeout(idleTimer);
        if (!S.open) return;
        if (isFull() || S.autoplay) {
            idleTimer = setTimeout(() => {
                if (!overlay.querySelector('.fb-pop.is-open') && !overlay.querySelector('.fb-dock:hover, .fb-top:hover')) overlay.classList.add('is-idle');
            }, 2800);
        }
    }
    ['mousemove', 'touchstart', 'keydown'].forEach((ev) => overlay.addEventListener(ev, resetIdle, { passive: true }));

    /* Toast + swipe hint */
    let toastTimer = null;
    function toast(msg, actionLabel, action) {
        const t = $('fbToast');
        t.querySelector('span').textContent = msg;
        const b = t.querySelector('button');
        b.style.display = actionLabel ? '' : 'none';
        b.textContent = actionLabel || '';
        b.onclick = () => { t.classList.remove('is-on'); action && action(); };
        t.classList.add('is-on');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => t.classList.remove('is-on'), 4500);
    }
    function maybeShowHint() {
        if (!coarse || store.get('hinted', false)) return;
        store.set('hinted', true);
        const h = $('fbHint');
        h.classList.add('is-on');
        setTimeout(() => h.classList.remove('is-on'), 2600);
    }

    /* ================================================================
       Keyboard
    ================================================================ */
    document.addEventListener('keydown', (e) => {
        if (!S.open) return;
        const tag = (e.target.tagName || '').toUpperCase();
        if (tag === 'INPUT' && e.target !== scrub) return;
        if (tag === 'INPUT' && e.target === scrub && /Arrow|Home|End|Page/.test(e.key)) return;
        if (e.ctrlKey || e.metaKey || e.altKey) return;

        switch (e.key) {
            case 'ArrowRight': case 'ArrowDown': case 'PageDown': case ' ':
                e.preventDefault(); next(); break;
            case 'ArrowLeft': case 'ArrowUp': case 'PageUp':
                e.preventDefault(); prev(); break;
            case 'Home': e.preventDefault(); goTo(0); break;
            case 'End':  e.preventDefault(); goTo(S.total - 1); break;
            case '+': case '=': setZoom(S.zoom + .5); break;
            case '-': case '_': setZoom(S.zoom - .5); break;
            case '0': setZoom(1); break;
            case 'f': case 'F': toggleFullscreen(); break;
            case 't': case 'T': setThumbs(!S.thumbsOpen); break;
            case 'p': case 'P': S.autoplay ? stopAutoplay() : startAutoplay(); break;
            case 's': case 'S': $('fbSoundBtn').click(); break;
            case '?': togglePop('fbHelpPop'); break;
            case 'Escape':
                e.preventDefault();
                if (overlay.querySelector('.fb-pop.is-open')) closePops();
                else if (S.zoom > 1) setZoom(1);
                else if (isFull()) exitFullscreen();
                else window.closeFlipbook();
                break;
        }
    });
}());
