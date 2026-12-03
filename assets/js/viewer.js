/**
 * PDF Viewer — viewer.js
 * PDF Viewer Platform — github.com/senthilnasa/pdf-viewer
 * Powered by PDF.js
 */

'use strict';

// Set PDF.js worker
pdfjsLib.GlobalWorkerOptions.workerSrc =
    'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

const cfg = VIEWER_CONFIG;

// Small API for the flipbook: re-use the loaded document, keep the reading
// position in sync both ways and share page-view analytics.
window.getViewerPdfDoc = () => pdfDoc;
window.pdfViewer = {
    getDoc:    () => pdfDoc,
    getPage:   () => currentPage,
    goToPage:  (n, instant = true) => { if (pdfDoc) goToPage(n, instant); },
    trackPage: (n) => trackPageView(n),
};

// ====================================================================
// STATE
// ====================================================================

let pdfDoc          = null;
let currentPage     = 1;
let totalPages      = 0;
let currentScale    = 'auto';         // fit width, capped at 125% on wide screens
let currentRotation = 0;
let renderTasks     = {};
let pageCache       = {};     // pageNum -> true while rendering / rendered
let pageViewports   = {};     // pageNum -> viewport the canvas was drawn with
let renderGen       = 0;      // bumped on zoom/rotate so stale renders bail out
let thumbsRendered  = {};
let thumbsVisible   = false;
let thumbObserver   = null;
let pageViewLog     = new Set();
let pageObserver    = null;   // lazy page rendering
let releaseObserver = null;   // frees canvases far outside the viewport
let firstPageSize   = null;   // unscaled size of page 1 (placeholder sizing)
let placeholderScale = 0;     // scale page 1 was laid out at
let textCache       = {};     // pageNum -> { text, lower, map, items }
const search = { query: '', matches: [], byPage: new Map(), index: -1, seq: 0, running: false };
const ZOOM_STEPS = [0.5, 0.75, 1, 1.25, 1.5, 2, 3, 4];
const DPR = () => Math.min(window.devicePixelRatio || 1, 3);
const $ = (id) => document.getElementById(id);

// DOM references
const container     = $('pdfContainer');
const scrollEl      = $('canvasScroll');
const pageNumInput  = $('pageNum');
const pageCountEl   = $('pageCount');
const footerPage    = $('footerPage');
const thumbList     = $('thumbnailList');
const thumbSidebar  = $('thumbnailSidebar');
const loadingEl     = $('toolbarLoading');
const loadingText   = $('loadingText');
const loadBar       = $('loadBar');
const loadBarFill   = $('loadBarFill');
const readProgress  = $('readProgress');
const pageBadge     = $('pageBadge');
const searchBar     = $('searchBar');
const searchInput   = $('searchInput');
const searchMatches = $('searchMatches');
const zoomSelect    = $('zoomSelect');

function isMobile() { return window.matchMedia('(max-width: 640px)').matches; }

// ====================================================================
// LOADING
// ====================================================================

async function loadPDF() {
    showSkeleton();
    setLoading(true, 'Loading document…');
    try {
        const loadingTask = pdfjsLib.getDocument({
            url:  cfg.pdfUrl,
            withCredentials: true,
        });

        // PDF.js keeps streaming the rest of the file (range requests) after
        // the document opens; late progress events must not re-show the loader.
        let opened = false;
        loadingTask.onProgress = (data) => {
            if (!opened && data.total) {
                const pct = Math.min(99, Math.round((data.loaded / data.total) * 100));
                setLoading(true, `Loading document… ${pct}%`, pct);
            }
        };

        pdfDoc = await loadingTask.promise;
        opened = true;
        totalPages = pdfDoc.numPages;
        try {
            const p1 = await pdfDoc.getPage(1);
            const v = p1.getViewport({ scale: 1 });
            firstPageSize = { w: v.width, h: v.height };
        } catch (_) {}

        setPageCountUI();
        setLoading(true, 'Preparing pages…', 100);

        // Build placeholders then render first page before hiding the loader
        buildPlaceholders();
        try { await renderPage(1); } catch (_) {}
        setLoading(false);
        updatePageUI(1);
        updateZoomUI();

        // Render next pages in background
        renderPage(2);
        renderPage(3);
        renderThumbnails();

        // Auto-open flipbook if configured as default
        if (cfg.defaultView === 'flipbook' && typeof openFlipbook === 'function') {
            openFlipbook();
        }
    } catch (err) {
        setLoading(false);
        console.error('PDF load error:', err);
        showLoadError(err);
    }
}

function setLoading(show, text = '', pct) {
    if (loadingEl) {
        loadingEl.classList.toggle('hidden', !show);
        if (loadingText && text) loadingText.textContent = text;
    }
    if (loadBar) {
        const determinate = typeof pct === 'number';
        loadBar.classList.toggle('is-active', show);
        loadBar.classList.toggle('is-indeterminate', show && !determinate);
        if (loadBarFill) loadBarFill.style.width = !show ? '100%' : (determinate ? pct + '%' : '');
    }
}

// Two shimmering page skeletons while the file downloads
function showSkeleton() {
    const area = availableArea();
    const w = Math.round(Math.min(area.w, 760));
    const h = Math.round(w * 1.294);
    container.innerHTML = '';
    for (let i = 0; i < 2; i++) {
        const s = document.createElement('div');
        s.className = 'pdf-page-wrapper is-skeleton';
        s.style.width = w + 'px';
        s.style.height = h + 'px';
        s.innerHTML = '<div class="vw-skel-lines"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>';
        container.appendChild(s);
    }
}

function showLoadError(err) {
    const msg = (err && err.name === 'PasswordException')
        ? 'This PDF is password-protected and cannot be displayed.'
        : (err && /Missing|Invalid PDF/i.test(err.message || ''))
            ? 'This file could not be read as a PDF.'
            : 'The document could not be loaded. Check your connection and try again.';
    container.innerHTML = '';
    const box = document.createElement('div');
    box.className = 'viewer-error';
    box.setAttribute('role', 'alert');
    box.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" width="40" height="40" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg><h3></h3><p></p><button type="button">Try again</button>';
    box.querySelector('h3').textContent = 'Unable to open document';
    box.querySelector('p').textContent = msg;
    box.querySelector('button').addEventListener('click', () => { container.innerHTML = ''; loadPDF(); });
    container.appendChild(box);
}

function setPageCountUI() {
    if (pageCountEl) pageCountEl.textContent = totalPages;
    const label = `${totalPages} page${totalPages === 1 ? '' : 's'}`;
    document.querySelectorAll('[data-page-count]').forEach((el) => { el.textContent = label; });
    const tc = $('thumbCount');
    if (tc) tc.textContent = totalPages;
    pageNumInput?.setAttribute('aria-label', `Page number (1 to ${totalPages})`);
}

// ====================================================================
// PLACEHOLDERS
// ====================================================================

function buildPlaceholders() {
    // Disconnect the previous observers — new ones are created on every
    // zoom/rotate/resize and the old ones kept firing on detached nodes.
    if (pageObserver) pageObserver.disconnect();
    if (releaseObserver) releaseObserver.disconnect();
    container.innerHTML = '';
    pageCache = {};

    // Size placeholders like page 1 at the current zoom/rotation (never a
    // fixed width: that pushed pages off-screen on phones).
    const area = availableArea();
    let phW = Math.round(Math.min(area.w, 800)), phH = Math.round(phW * 1.414);
    if (firstPageSize) {
        const scale = placeholderScale = scaleFor(firstPageSize.w, firstPageSize.h, currentScale);
        const rot = currentRotation % 180 !== 0;
        phW = Math.round((rot ? firstPageSize.h : firstPageSize.w) * scale);
        phH = Math.round((rot ? firstPageSize.w : firstPageSize.h) * scale);
    }

    // We render on demand — create wrapper divs as scroll targets
    const frag = document.createDocumentFragment();
    for (let i = 1; i <= totalPages; i++) {
        const wrapper = document.createElement('div');
        wrapper.className = 'pdf-page-wrapper page-loading-placeholder';
        wrapper.id = `page-wrapper-${i}`;
        wrapper.style.width  = phW + 'px';
        wrapper.style.height = phH + 'px';
        wrapper.dataset.page = i;
        wrapper.setAttribute('role', 'img');
        wrapper.setAttribute('aria-label', `Page ${i}`);
        wrapper.textContent  = i;
        frag.appendChild(wrapper);
    }
    container.appendChild(frag);

    // Lazy rendering. The scroll box is the root so the 600px look-ahead
    // margin really applies (with the viewport as root it was clipped away).
    pageObserver = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (entry.isIntersecting) {
                const page = parseInt(entry.target.dataset.page, 10);
                if (page) renderPage(page);
            }
        });
    }, { root: scrollEl, rootMargin: '600px 0px' });

    // Long documents: drop canvases that are far away to keep memory flat
    releaseObserver = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (!entry.isIntersecting) releasePage(parseInt(entry.target.dataset.page, 10));
        });
    }, { root: scrollEl, rootMargin: '3000px 0px' });

    container.querySelectorAll('.pdf-page-wrapper').forEach((el) => {
        pageObserver.observe(el);
        releaseObserver.observe(el);
    });
}

function releasePage(n) {
    if (!n || !pageCache[n] || n === currentPage) return;
    const wrapper = $(`page-wrapper-${n}`);
    if (!wrapper) return;
    if (renderTasks[n]) { try { renderTasks[n].cancel(); } catch (_) {} delete renderTasks[n]; }
    const c = wrapper.querySelector('canvas');
    if (c) { c.width = 0; c.height = 0; }
    wrapper.textContent = n;
    wrapper.classList.add('page-loading-placeholder');
    pageCache[n] = false;
}

// ====================================================================
// RENDERING
// ====================================================================

async function renderPage(pageNum) {
    if (!pdfDoc || pageNum < 1 || pageNum > totalPages) return;
    if (pageCache[pageNum]) return; // already rendered / in progress

    pageCache[pageNum] = true; // mark as in-progress
    const gen = renderGen;

    try {
        const page = await pdfDoc.getPage(pageNum);
        if (gen !== renderGen) return;           // zoom/rotate happened meanwhile
        const wrapper = $(`page-wrapper-${pageNum}`);
        if (!wrapper) return;

        const scale = computeScale(page, currentScale);
        const vp    = page.getViewport({ scale, rotation: currentRotation });

        // Render at device resolution so text is crisp on HiDPI / phones
        const dpr     = DPR();
        const canvas  = document.createElement('canvas');
        canvas.width  = Math.floor(vp.width * dpr);
        canvas.height = Math.floor(vp.height * dpr);
        canvas.style.width  = vp.width + 'px';
        canvas.style.height = vp.height + 'px';

        if (renderTasks[pageNum]) {
            try { renderTasks[pageNum].cancel(); } catch (_) {}
        }
        const task = page.render({
            canvasContext: canvas.getContext('2d'), viewport: vp,
            transform: dpr !== 1 ? [dpr, 0, 0, dpr, 0, 0] : null,
        });
        renderTasks[pageNum] = task;
        await task.promise;
        if (gen !== renderGen || !wrapper.isConnected) return;

        // Swap the finished canvas in (no blank flash while drawing)
        pageViewports[pageNum] = vp;
        wrapper.classList.remove('page-loading-placeholder');
        wrapper.textContent = '';
        wrapper.style.width  = vp.width + 'px';
        wrapper.style.height = vp.height + 'px';
        wrapper.appendChild(canvas);
        drawHighlights(pageNum);

        trackPageView(pageNum);
    } catch (err) {
        if (err?.name !== 'RenderingCancelledException') {
            console.warn(`Page ${pageNum} render error:`, err);
            if (gen === renderGen) pageCache[pageNum] = false;
        }
    }
}

function computeScale(page, scaleValue) {
    const vp = page.getViewport({ scale: 1 });
    return scaleFor(vp.width, vp.height, scaleValue);
}

// Available drawing area = scroll box minus its padding.
function availableArea() {
    let w = 800, h = window.innerHeight - 200;
    if (scrollEl) {
        const cs = getComputedStyle(scrollEl);
        w = scrollEl.clientWidth  - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight) - 2;
        h = scrollEl.clientHeight - parseFloat(cs.paddingTop)  - parseFloat(cs.paddingBottom) - 2;
    }
    return { w: Math.max(120, w), h: Math.max(120, h) };
}

function scaleFor(pw, ph, scaleValue) {
    const rot = currentRotation % 180 !== 0;
    const w = rot ? ph : pw, h = rot ? pw : ph;
    const area = availableArea();

    if (scaleValue === 'page-width')  return Math.min(area.w / w, 4);
    if (scaleValue === 'page-fit')    return Math.min(area.w / w, area.h / h);
    // "Auto": fit width, but never blow small pages up past 125%
    if (scaleValue === 'auto')        return Math.min(area.w / w, 1.25);

    return parseFloat(scaleValue) || 1;
}

// Re-render all pages (after zoom/rotate/resize), keeping the reading position
function rerenderAll() {
    renderGen++;
    Object.values(renderTasks).forEach((t) => { try { t && t.cancel(); } catch (_) {} });
    renderTasks = {};
    pageViewports = {};
    const keepPage = currentPage;

    const old = $(`page-wrapper-${keepPage}`);
    let frac = 0;
    if (old && old.offsetHeight) {
        frac = Math.max(0, Math.min(1, (scrollEl.scrollTop - old.offsetTop) / old.offsetHeight));
    }
    const restore = () => {
        const w = $(`page-wrapper-${keepPage}`);
        if (!w) return;
        scrollEl.scrollTop = Math.max(0, w.offsetTop + frac * w.offsetHeight - (frac === 0 ? 16 : 0));
        if (scrollEl.scrollWidth > scrollEl.clientWidth) {
            scrollEl.scrollLeft = (scrollEl.scrollWidth - scrollEl.clientWidth) / 2;
        }
    };

    buildPlaceholders();
    restore();
    currentPage = keepPage;
    renderPage(keepPage).then(() => {
        restore();
        currentPage = keepPage;
        updatePageUI(keepPage);
    });
    updateZoomUI();
}

// ====================================================================
// THUMBNAILS
// ====================================================================

function renderThumbnails() {
    if (!thumbList) return;
    thumbList.innerHTML = '';
    thumbsRendered = {};
    const ratio = firstPageSize ? `${firstPageSize.w} / ${firstPageSize.h}` : '1 / 1.414';

    const frag = document.createDocumentFragment();
    for (let i = 1; i <= totalPages; i++) {
        const item = document.createElement('button');
        item.type = 'button';
        item.className = 'vw-thumb';
        item.id = `thumb-${i}`;
        item.dataset.page = i;
        item.setAttribute('aria-label', `Go to page ${i}`);

        const frame = document.createElement('span');
        frame.className = 'vw-thumb-frame';
        frame.style.aspectRatio = ratio;
        frame.appendChild(document.createElement('canvas'));

        const num = document.createElement('span');
        num.className = 'vw-thumb-num';
        num.textContent = i;

        item.append(frame, num);
        item.addEventListener('click', () => goToPage(i));
        frag.appendChild(item);
    }
    thumbList.appendChild(frag);

    // Lazy render thumbnails in view
    if (thumbObserver) thumbObserver.disconnect();
    thumbObserver = new IntersectionObserver((entries) => {
        for (const entry of entries) {
            if (!entry.isIntersecting) continue;
            const i = parseInt(entry.target.dataset.page, 10);
            thumbObserver.unobserve(entry.target);
            if (!thumbsRendered[i]) {
                thumbsRendered[i] = true;
                renderThumb(i, entry.target.querySelector('canvas'));
            }
        }
    }, { root: thumbList, rootMargin: '300px 0px' });

    thumbList.querySelectorAll('.vw-thumb').forEach((el) => thumbObserver.observe(el));
    updateActiveThumbnail(currentPage);
}

async function renderThumb(pageNum, canvas) {
    if (!pdfDoc || !canvas) return;
    try {
        const page = await pdfDoc.getPage(pageNum);
        const base = page.getViewport({ scale: 1 });
        const vp   = page.getViewport({ scale: (128 * DPR()) / base.width });
        canvas.width  = Math.floor(vp.width);
        canvas.height = Math.floor(vp.height);
        canvas.parentElement.style.aspectRatio = `${base.width} / ${base.height}`;
        await page.render({ canvasContext: canvas.getContext('2d'), viewport: vp }).promise;
        canvas.classList.add('is-ready');
    } catch (e) { /* ignore */ }
}

function setThumbs(show) {
    thumbsVisible = show;
    if (thumbSidebar) {
        thumbSidebar.classList.toggle('is-hidden', !show);
        thumbSidebar.inert = !show;
    }
    $('thumbnailToggle')?.setAttribute('aria-pressed', String(show));
    const drawer = show && isMobile();
    $('thumbBackdrop')?.classList.toggle('open', drawer);
    document.body.classList.toggle('thumbs-open', drawer);
    if (show) updateActiveThumbnail(currentPage);
}

function updateActiveThumbnail(pageNum) {
    const prev = thumbList?.querySelector('.vw-thumb.is-active');
    if (prev) { prev.classList.remove('is-active'); prev.removeAttribute('aria-current'); }
    const el = $(`thumb-${pageNum}`);
    if (!el) return;
    el.classList.add('is-active');
    el.setAttribute('aria-current', 'page');
    // Scroll only the thumbnail list (scrollIntoView could move other boxes)
    if (thumbsVisible && thumbList) {
        const top = el.offsetTop, bottom = top + el.offsetHeight;
        if (top < thumbList.scrollTop || bottom > thumbList.scrollTop + thumbList.clientHeight) {
            thumbList.scrollTo({ top: top - (thumbList.clientHeight - el.offsetHeight) / 2, behavior: 'smooth' });
        }
    }
}

// ====================================================================
// NAVIGATION
// ====================================================================

function goToPage(pageNum, instant) {
    if (!totalPages) return;
    pageNum = Math.max(1, Math.min(totalPages, parseInt(pageNum, 10) || 1));
    const from = currentPage;
    currentPage = pageNum;

    const wrapper = $(`page-wrapper-${pageNum}`);
    if (wrapper) {
        renderPage(pageNum);
        // Long jumps are instant: smooth-scrolling past 200 pages renders them all
        const smooth = !instant && Math.abs(pageNum - from) <= 3;
        scrollEl.scrollTo({ top: Math.max(0, wrapper.offsetTop - 16), behavior: smooth ? 'smooth' : 'auto' });
    }
    // On phones the thumbnail drawer covers the page: close it after a pick
    if (isMobile() && thumbsVisible) setThumbs(false);

    updatePageUI(pageNum);
}

function updatePageUI(pageNum) {
    if (pageNumInput && document.activeElement !== pageNumInput) pageNumInput.value = pageNum;
    if (footerPage) footerPage.textContent = `Page ${pageNum} of ${totalPages || '—'}`;
    const prev = $('prevPage'), next = $('nextPage');
    if (prev) prev.disabled = pageNum <= 1;
    if (next) next.disabled = !totalPages || pageNum >= totalPages;
    updateActiveThumbnail(pageNum);
}

// Track which page is in view, the reading progress and the page badge
let scrollTicking = false;
let badgeTimer;
function onScroll() {
    if (scrollTicking) return;
    scrollTicking = true;
    requestAnimationFrame(syncScroll);
}

function syncScroll() {
    scrollTicking = false;
    const max = scrollEl.scrollHeight - scrollEl.clientHeight;
    const top = scrollEl.scrollTop;
    if (readProgress) readProgress.style.transform = `scaleX(${max > 0 ? Math.min(1, top / max) : 0})`;
    if (!pdfDoc || !totalPages) return;

    // Binary search the page whose top is above the probe line
    const probe = top + Math.min(scrollEl.clientHeight * 0.35, 240);
    let lo = 1, hi = totalPages, found = 1;
    while (lo <= hi) {
        const mid = (lo + hi) >> 1;
        const el = $(`page-wrapper-${mid}`);
        if (!el) break;
        if (el.offsetTop <= probe) { found = mid; lo = mid + 1; } else { hi = mid - 1; }
    }
    if (max > 0 && top >= max - 2) found = totalPages;

    if (found !== currentPage) {
        currentPage = found;
        updatePageUI(found);
    }
    if (pageBadge) {
        pageBadge.textContent = `Page ${found} of ${totalPages}`;
        pageBadge.classList.add('is-visible');
        clearTimeout(badgeTimer);
        badgeTimer = setTimeout(() => pageBadge.classList.remove('is-visible'), 1100);
    }
}

// ====================================================================
// ZOOM / ROTATE / FULLSCREEN
// ====================================================================

// Numeric scale currently in effect (resolves "page-width" etc. so +/-
// step from what the user actually sees, not from a fixed 100%).
async function effectiveScale() {
    const n = parseFloat(currentScale);
    if (!isNaN(n)) return n;
    if (!pdfDoc) return 1;
    try { return computeScale(await pdfDoc.getPage(currentPage), currentScale); } catch (_) { return 1; }
}

async function zoomStep(dir) {
    if (!pdfDoc) return;
    const cur = await effectiveScale();
    const next = dir > 0
        ? (ZOOM_STEPS.find((s) => s > cur + 0.01) ?? ZOOM_STEPS[ZOOM_STEPS.length - 1])
        : ([...ZOOM_STEPS].reverse().find((s) => s < cur - 0.01) ?? ZOOM_STEPS[0]);
    setScale(String(next));
}

function setScale(value) {
    if (value === currentScale) return;
    currentScale = value;
    if (pdfDoc) rerenderAll(); else updateZoomUI();
}

const FIT_LABELS = { 'page-width': 'Fit width', 'page-fit': 'Fit page', auto: 'Automatic' };
async function updateZoomUI() {
    if (zoomSelect) zoomSelect.value = currentScale;
    document.querySelectorAll('[data-fit]').forEach((b) => {
        b.setAttribute('aria-pressed', String(b.dataset.fit === currentScale));
    });
    const label = $('zoomLabel');
    if (label) {
        const pct = Math.round((await effectiveScale()) * 100) + '%';
        label.textContent = FIT_LABELS[currentScale] ? `${FIT_LABELS[currentScale]} · ${pct}` : pct;
    }
}

function rotate() {
    currentRotation = (currentRotation + 90) % 360;
    if (pdfDoc) rerenderAll();
}

function toggleFullscreen() {
    if (!document.fullscreenElement) {
        const p = document.documentElement.requestFullscreen?.();
        if (p && p.catch) p.catch(() => {});
    } else {
        document.exitFullscreen?.();
    }
}

// ====================================================================
// SEARCH — finds every match, highlights it on the page, "n of m"
// ====================================================================

async function getPageText(n) {
    if (textCache[n]) return textCache[n];
    const page = await pdfDoc.getPage(n);
    const content = await page.getTextContent();
    // Items are fragments of lines (often split mid-word): join them
    // directly and only add a space at line ends.
    let text = '';
    const items = [];
    for (const it of content.items) {
        if (typeof it.str !== 'string') continue; // marked-content markers
        items.push({ start: text.length, len: it.str.length, transform: it.transform, width: it.width, height: it.height });
        text += it.str;
        if (it.hasEOL) text += ' ';
    }
    // Lower-case + collapse whitespace, keeping a map back into `text`
    let lower = '';
    const map = [];
    for (let i = 0; i < text.length; i++) {
        const ch = text[i];
        if (/\s/.test(ch)) {
            if (lower.length && lower[lower.length - 1] === ' ') continue;
            lower += ' ';
        } else {
            const l = ch.toLowerCase();
            lower += l.length === 1 ? l : ch;
        }
        map.push(i);
    }
    return (textCache[n] = { text, lower, map, items });
}

// Highlight rectangles (viewport px) for one match
function rectsFor(t, m, vp) {
    const out = [];
    for (const it of t.items) {
        if (it.start >= m.end) break;
        const itEnd = it.start + it.len;
        if (itEnd <= m.start || !it.len) continue;
        const s = Math.max(m.start, it.start) - it.start;
        const e = Math.min(m.end, itEnd) - it.start;
        const [a, b, c, d, x, y] = it.transform;
        const fh  = Math.hypot(c, d) || it.height || 10;
        const n   = Math.hypot(a, b) || 1;
        const ux = a / n, uy = b / n;      // baseline direction
        const vx = -uy, vy = ux;           // "up" direction
        const x0 = it.width * s / it.len, x1 = it.width * e / it.len;
        const pts = [[x0, -0.24 * fh], [x1, -0.24 * fh], [x0, 0.94 * fh], [x1, 0.94 * fh]]
            .map(([u, v]) => vp.convertToViewportPoint(x + ux * u + vx * v, y + uy * u + vy * v));
        const xs = pts.map((p) => p[0]), ys = pts.map((p) => p[1]);
        const left = Math.min(...xs), top = Math.min(...ys);
        out.push({ left: left - 1, top: top - 1, width: Math.max(...xs) - left + 2, height: Math.max(...ys) - top + 2 });
    }
    return out;
}

function drawHighlights(n) {
    const wrapper = $(`page-wrapper-${n}`);
    if (!wrapper) return;
    let layer = wrapper.querySelector('.vw-hl-layer');
    const ms = search.byPage.get(n);
    if (!ms || !ms.length) { if (layer) layer.remove(); return; }
    const vp = pageViewports[n], t = textCache[n];
    if (!vp || !t || wrapper.classList.contains('page-loading-placeholder')) return;
    if (!layer) {
        layer = document.createElement('div');
        layer.className = 'vw-hl-layer';
        wrapper.appendChild(layer);
    }
    layer.textContent = '';
    const cur = search.matches[search.index];
    for (const m of ms) {
        for (const r of rectsFor(t, m, vp)) {
            const d = document.createElement('div');
            d.className = 'vw-hl' + (m === cur ? ' is-current' : '');
            d.style.left = r.left + 'px';
            d.style.top = r.top + 'px';
            d.style.width = r.width + 'px';
            d.style.height = r.height + 'px';
            layer.appendChild(d);
        }
    }
}

function clearAllHighlights() {
    container.querySelectorAll('.vw-hl-layer').forEach((l) => l.remove());
}

function setSearchStatus(text, empty = false) {
    if (!searchMatches) return;
    searchMatches.textContent = text;
    searchMatches.classList.toggle('is-empty', empty);
}

function updateSearchStatus() {
    const total = search.matches.length;
    const has = total > 0;
    $('searchPrev') && ($('searchPrev').disabled = !has);
    $('searchNext') && ($('searchNext').disabled = !has);
    if (!search.query) { setSearchStatus(''); return; }
    if (!has) { setSearchStatus(search.running ? 'Searching…' : 'No results', !search.running); return; }
    const pos = search.index >= 0 ? `${search.index + 1} of ${total}` : `${total}`;
    setSearchStatus(search.running ? `${pos}…` : pos);
}

async function performSearch(raw) {
    const seq = ++search.seq;
    const query = (raw || '').replace(/\s+/g, ' ').trim();
    search.query = query;
    search.matches = [];
    search.byPage = new Map();
    search.index = -1;
    clearAllHighlights();
    if (!pdfDoc || !query) { search.running = false; updateSearchStatus(); return; }

    search.running = true;
    updateSearchStatus();
    const needle = query.toLowerCase();
    const startPage = currentPage;

    for (let i = 1; i <= totalPages; i++) {
        let t;
        try { t = await getPageText(i); } catch (_) { continue; }
        if (seq !== search.seq) return; // a newer search started — drop this one

        const found = [];
        let from = 0, idx;
        while ((idx = t.lower.indexOf(needle, from)) !== -1) {
            const end = idx + needle.length;
            found.push({ page: i, start: t.map[idx], end: t.map[end - 1] + 1 });
            from = end;
        }
        if (found.length) {
            search.matches.push(...found);
            search.byPage.set(i, found);
            // Jump to the first hit at or after the page the reader was on
            if (search.index === -1 && i >= startPage) {
                showMatch(search.matches.length - found.length);
            } else {
                drawHighlights(i);
            }
        }
        if (i % 8 === 0) updateSearchStatus();
    }
    search.running = false;
    if (search.index === -1 && search.matches.length) showMatch(0);
    updateSearchStatus();
}

async function showMatch(i) {
    const m = search.matches[i];
    if (!m) return;
    const prev = search.matches[search.index];
    search.index = i;
    updateSearchStatus();
    if (prev && prev.page !== m.page) drawHighlights(prev.page);

    const wrapper = $(`page-wrapper-${m.page}`);
    if (!wrapper) return;
    currentPage = m.page;
    updatePageUI(m.page);
    renderPage(m.page);
    drawHighlights(m.page);
    try {
        const page = await pdfDoc.getPage(m.page);
        const vp = pageViewports[m.page]
            || page.getViewport({ scale: computeScale(page, currentScale), rotation: currentRotation });
        const r = rectsFor(await getPageText(m.page), m, vp)[0];
        if (search.matches[search.index] !== m) return;
        const opts = { top: Math.max(0, wrapper.offsetTop + (r ? r.top : 0) - scrollEl.clientHeight * 0.3) };
        if (r && scrollEl.scrollWidth > scrollEl.clientWidth) {
            opts.left = Math.max(0, wrapper.offsetLeft + r.left - scrollEl.clientWidth / 2);
        }
        scrollEl.scrollTo(opts);
    } catch (_) {}
}

function searchStep(dir) {
    const total = search.matches.length;
    if (!total) return;
    showMatch(((search.index < 0 ? 0 : search.index + dir) + total) % total);
}

function openSearch() {
    if (!searchBar) return;
    const wasHidden = searchBar.hidden;
    searchBar.hidden = false;
    document.body.classList.add('search-open');
    $('searchToggle')?.setAttribute('aria-expanded', 'true');
    closePops();
    searchInput?.focus();
    searchInput?.select();
    if (wasHidden && searchInput?.value.trim()) performSearch(searchInput.value);
}

function closeSearch() {
    if (!searchBar || searchBar.hidden) return;
    searchBar.hidden = true;
    document.body.classList.remove('search-open');
    $('searchToggle')?.setAttribute('aria-expanded', 'false');
    search.seq++;
    search.query = '';
    search.matches = [];
    search.byPage = new Map();
    search.index = -1;
    search.running = false;
    clearAllHighlights();
    setSearchStatus('');
    if (searchInput) searchInput.value = '';
    $('searchToggle')?.focus({ preventScroll: true });
}

function toggleSearch() {
    if (searchBar?.hidden) openSearch(); else closeSearch();
}

// ====================================================================
// POPOVERS: SHARE PANEL / MENUS
// ====================================================================

const POPS = [['sharePanel', 'shareBtn'], ['headerMenu', 'headerMoreBtn'], ['toolsMenu', 'toolsMoreBtn']];

function togglePop(popId, force) {
    const entry = POPS.find(([p]) => p === popId);
    const pop = $(popId);
    if (!entry || !pop) return;
    const open = typeof force === 'boolean' ? force : pop.hidden;
    closePops(popId);
    pop.hidden = !open;
    $(entry[1])?.setAttribute('aria-expanded', String(open));
    document.body.classList.toggle('pop-open', open);
    if (open && popId === 'toolsMenu') updateZoomUI();
}

function closePops(except) {
    let closed = false;
    POPS.forEach(([p, b]) => {
        if (p === except) return;
        const pop = $(p);
        if (pop && !pop.hidden) {
            pop.hidden = true;
            $(b)?.setAttribute('aria-expanded', 'false');
            closed = true;
        }
    });
    if (closed && !except) document.body.classList.remove('pop-open');
    return closed;
}

function toggleSharePanel(force) { togglePop('sharePanel', force); }

function copyShareUrl() {
    const input = $('shareUrl');
    if (!input) return;
    const btn = $('copyShareBtn');
    const label = btn?.querySelector('.vw-copy-label');
    const done = () => {
        if (!btn) return;
        btn.classList.add('is-done');
        if (label) label.textContent = 'Copied';
        clearTimeout(copyShareUrl.t);
        copyShareUrl.t = setTimeout(() => { btn.classList.remove('is-done'); if (label) label.textContent = 'Copy'; }, 2000);
    };
    const fallback = () => { input.select(); try { document.execCommand('copy'); } catch (_) {} done(); };
    // execCommand('copy') is deprecated; use the Clipboard API when available
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(input.value).then(done).catch(fallback);
    } else {
        fallback();
    }
}

// ====================================================================
// ANALYTICS
// ====================================================================

function trackPageView(pageNum) {
    if (!cfg.enableAnalytics || !pageNum || pageViewLog.has(pageNum)) return;
    pageViewLog.add(pageNum);
    recordPageView(pageNum);
}

function recordPageView(pageNum) {
    if (!cfg.enableAnalytics) return;
    fetch(cfg.analyticsUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'page_view', pdf_id: cfg.pdfId, page: pageNum }),
    }).catch(() => {});
}

// ====================================================================
// EVENT LISTENERS
// ====================================================================

const ACTIONS = {
    'zoom-in':    () => zoomStep(1),
    'zoom-out':   () => zoomStep(-1),
    'fit-width':  () => setScale('page-width'),
    'fit-page':   () => setScale('page-fit'),
    'rotate':     rotate,
    'fullscreen': toggleFullscreen,
    'search':     toggleSearch,
    'thumbs':     () => setThumbs(!thumbsVisible),
};

document.addEventListener('DOMContentLoaded', () => {
    loadPDF();

    // Scroll tracking
    scrollEl?.addEventListener('scroll', onScroll, { passive: true });

    // Toolbar / menu commands
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-action]');
        if (btn && ACTIONS[btn.dataset.action]) {
            ACTIONS[btn.dataset.action]();
            if (btn.closest('.vw-pop') && !btn.hasAttribute('data-keep')) closePops();
            else if (btn.closest('#toolsMenu')) setTimeout(updateZoomUI, 50);
        }
        if (e.target.closest('[data-close-pop]')) closePops();
    });

    // Close popovers on outside press
    document.addEventListener('pointerdown', (e) => {
        if (!e.target.closest('.vw-pop, #shareBtn, #headerMoreBtn, #toolsMoreBtn')) closePops();
    });

    $('shareBtn')?.addEventListener('click', () => toggleSharePanel());
    $('headerMoreBtn')?.addEventListener('click', () => togglePop('headerMenu'));
    $('toolsMoreBtn')?.addEventListener('click', () => togglePop('toolsMenu'));
    $('copyShareBtn')?.addEventListener('click', copyShareUrl);
    $('shareUrl')?.addEventListener('focus', (e) => e.target.select());
    const nativeShare = $('nativeShareBtn');
    if (nativeShare && navigator.share) {
        nativeShare.hidden = false;
        nativeShare.addEventListener('click', () => {
            navigator.share({ title: cfg.title || document.title, url: cfg.shareUrl || location.href }).catch(() => {});
        });
    }

    // Navigation buttons
    $('prevPage')?.addEventListener('click', () => goToPage(currentPage - 1));
    $('nextPage')?.addEventListener('click', () => goToPage(currentPage + 1));

    // Page number input
    const commitPage = () => {
        const n = parseInt(pageNumInput.value, 10);
        if (n >= 1 && totalPages) goToPage(Math.min(n, totalPages));
        else pageNumInput.value = currentPage;
    };
    pageNumInput?.addEventListener('focus', () => pageNumInput.select());
    pageNumInput?.addEventListener('change', commitPage);
    pageNumInput?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') { e.preventDefault(); commitPage(); pageNumInput.blur(); }
        if (e.key === 'Escape') { pageNumInput.value = currentPage; pageNumInput.blur(); }
    });
    pageNumInput?.addEventListener('blur', () => { pageNumInput.value = currentPage; });

    // Zoom select
    zoomSelect?.addEventListener('change', (e) => setScale(e.target.value));

    // Ctrl/Cmd + wheel (and trackpad pinch) zooms the document, not the page
    let wheelAt = 0;
    scrollEl?.addEventListener('wheel', (e) => {
        if (!e.ctrlKey && !e.metaKey) return;
        e.preventDefault();
        const now = Date.now();
        if (now - wheelAt < 200) return;
        wheelAt = now;
        zoomStep(e.deltaY < 0 ? 1 : -1);
    }, { passive: false });

    // Fullscreen state
    if (!document.fullscreenEnabled) {
        document.querySelectorAll('[data-action="fullscreen"]').forEach((b) => { b.hidden = true; });
    }
    document.addEventListener('fullscreenchange', () => {
        const on = !!document.fullscreenElement;
        document.body.classList.toggle('is-fullscreen', on);
        $('fullscreenBtn')?.setAttribute('aria-pressed', String(on));
    });

    // Thumbnails (sidebar on desktop, slide-in drawer on phones)
    $('thumbBackdrop')?.addEventListener('click', () => setThumbs(false));
    setThumbs(!isMobile() && window.innerWidth > 900);
    window.matchMedia('(max-width: 640px)').addEventListener?.('change', (mq) => {
        if (mq.matches && thumbsVisible) setThumbs(false);
        else setThumbs(thumbsVisible);
    });

    // Search
    let searchTimer;
    searchInput?.addEventListener('input', (e) => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => performSearch(e.target.value), 280);
    });
    searchInput?.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            const q = searchInput.value.replace(/\s+/g, ' ').trim();
            if (q !== search.query) { clearTimeout(searchTimer); performSearch(q); }
            else searchStep(e.shiftKey ? -1 : 1);
        } else if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            closeSearch();
        }
    });
    $('searchPrev')?.addEventListener('click', () => searchStep(-1));
    $('searchNext')?.addEventListener('click', () => searchStep(1));
    $('searchClose')?.addEventListener('click', closeSearch);

    // Keyboard shortcuts
    document.addEventListener('keydown', (e) => {
        // The flipbook overlay has its own key handling; don't also scroll /
        // zoom the hidden viewer underneath it.
        const fbOverlay = $('fbOverlay');
        if (fbOverlay && !fbOverlay.classList.contains('fb-hidden')) return;

        // Ctrl/Cmd+F must be checked first: it used to ALSO match the plain
        // "f" shortcut and toggle fullscreen at the same time.
        if ((e.ctrlKey || e.metaKey) && !e.altKey && (e.key === 'f' || e.key === 'F')) {
            e.preventDefault();
            openSearch();
            return;
        }
        if (e.key === 'Escape') {
            if (closePops()) return;
            if (searchBar && !searchBar.hidden) { closeSearch(); return; }
            if (isMobile() && thumbsVisible) setThumbs(false);
            return;
        }

        const t = e.target;
        const tag = t.tagName;
        if (tag === 'INPUT' || tag === 'SELECT' || tag === 'TEXTAREA' || t.isContentEditable) return;
        if (t.closest && t.closest('.vw-pop')) return;
        if (e.ctrlKey || e.metaKey || e.altKey) return; // leave browser shortcuts alone

        switch (e.key) {
            case 'ArrowRight': case 'ArrowDown': e.preventDefault(); goToPage(currentPage + 1); break;
            case 'ArrowLeft':  case 'ArrowUp':   e.preventDefault(); goToPage(currentPage - 1); break;
            case 'Home': e.preventDefault(); goToPage(1); break;
            case 'End':  e.preventDefault(); goToPage(totalPages); break;
            case 'f': case 'F': toggleFullscreen(); break;
            case '+': case '=': zoomStep(1); break;
            case '-': case '_': zoomStep(-1); break;
            case '0': setScale('auto'); break;
            case 'r': case 'R': rotate(); break;
            case 't': case 'T': setThumbs(!thumbsVisible); break;
            case ' ':
                if (tag !== 'BUTTON' && tag !== 'A') {
                    e.preventDefault();
                    scrollEl.scrollBy({ top: (e.shiftKey ? -1 : 1) * scrollEl.clientHeight * 0.85, behavior: 'smooth' });
                }
                break;
        }
    });

    // Re-render when the page area's width really changes (window resize,
    // thumbnails toggled), or its height for "Fit page". Mobile browsers
    // resize the viewport whenever the URL bar shows/hides: height-only
    // changes are ignored so the scroll position doesn't jump.
    if (scrollEl && 'ResizeObserver' in window) {
        let lastW = scrollEl.clientWidth, lastH = scrollEl.clientHeight, rzTimer;
        new ResizeObserver(() => {
            clearTimeout(rzTimer);
            rzTimer = setTimeout(() => {
                const w = scrollEl.clientWidth, h = scrollEl.clientHeight;
                const fitMode = currentScale === 'page-width' || currentScale === 'auto' || currentScale === 'page-fit';
                const relevant = Math.abs(w - lastW) > 2 || (currentScale === 'page-fit' && Math.abs(h - lastH) > 60);
                lastW = w; lastH = h;
                if (!fitMode || !relevant || !pdfDoc) return;
                // e.g. "Automatic" is capped at 125%: a wider area may not change anything
                const unchanged = firstPageSize && placeholderScale
                    && Math.abs(scaleFor(firstPageSize.w, firstPageSize.h, currentScale) - placeholderScale) < 0.002;
                if (!unchanged) rerenderAll();
            }, 200);
        }).observe(scrollEl);
    }
});
