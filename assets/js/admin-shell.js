/**
 * Admin shell: theme toggle, collapsible sidebar rail, command palette (Ctrl/⌘+K),
 * mobile tab bar, tables → stacked cards with "⋯" action sheets, bottom-sheet
 * modals and filter sheets. Progressive enhancement only — every page works
 * without it. Loaded by admin/partials/sidebar.php.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    var mqMobile = window.matchMedia('(max-width: 640px)');
    function store(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (_) { return null; } }
    function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    var SVG = function (d, size) {
        return '<svg class="icon" xmlns="http://www.w3.org/2000/svg" width="' + (size || 16) + '" height="' + (size || 16) + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="' + d + '"/></svg>';
    };
    var ICONS = {
        dots: 'M12 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM19 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2zM5 13a1 1 0 1 0 0-2 1 1 0 0 0 0 2z',
        search: 'M11 18a7 7 0 1 0 0-14 7 7 0 0 0 0 14zM21 21l-4.35-4.35',
        doc: 'M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5zM14 3v5h5',
        arrow: 'M5 12h14M13 5l7 7-7 7',
        upload: 'M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3M12 4v12M7 9l5-5 5 5',
        folder: 'M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z',
        users: 'M16 19v-1a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v1M9 10a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7z',
        palette: 'M12 3a9 9 0 1 0 0 18c1.1 0 1.5-.9 1.5-1.6 0-.9-1-1.4-1-2.4 0-.9.7-1.5 1.6-1.5H16a5 5 0 0 0 5-5c0-4.2-4-7.5-9-7.5z',
        user: 'M20 21v-1a5 5 0 0 0-5-5H9a5 5 0 0 0-5 5v1M12 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8z',
        external: 'M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5',
        logout: 'M15 17l5-5-5-5M20 12H9M12 20H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1h7',
    };

    // ── Theme ────────────────────────────────────────────────────────────────
    function isDark() { return root.getAttribute('data-theme') === 'dark'; }
    function chartColors() {
        return isDark()
            ? { text: '#8b93a3', grid: '#232730', border: '#2b303a' }
            : { text: '#64748b', grid: '#f1f5f9', border: '#e5e7eb' };
    }
    function applyChartTheme() {
        if (!window.Chart) return;
        var c = chartColors();
        try {
            Chart.defaults.color = c.text;
            Chart.defaults.borderColor = c.grid;
            Chart.defaults.font.family = getComputedStyle(document.body).fontFamily;
            Chart.defaults.plugins.tooltip.backgroundColor = isDark() ? '#2a2f3a' : '#0f172a';
            Chart.defaults.plugins.tooltip.padding = 10;
            Chart.defaults.animation.duration = 450;
            if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) Chart.defaults.animation = false;
            Chart.defaults.plugins.tooltip.cornerRadius = 8;
            var all = Chart.instances ? Object.values(Chart.instances) : [];
            all.forEach(function (ch) {
                Object.keys(ch.options.scales || {}).forEach(function (k) {
                    var sc = ch.options.scales[k];
                    if (sc.grid && sc.grid.display !== false) sc.grid.color = c.grid;
                    if (sc.ticks) sc.ticks.color = c.text;
                });
                if (ch.options.plugins && ch.options.plugins.legend && ch.options.plugins.legend.labels) ch.options.plugins.legend.labels.color = c.text;
                (ch.data.datasets || []).forEach(function (ds) {
                    if (ch.config.type === 'doughnut') ds.borderColor = isDark() ? '#15171c' : '#ffffff';
                });
                ch.update('none');
            });
        } catch (_) {}
    }
    function setTheme(t) {
        root.classList.add('theme-anim');
        root.setAttribute('data-theme', t);
        store('admin-theme', t);
        applyChartTheme();
        setTimeout(function () { root.classList.remove('theme-anim'); }, 260);
        var meta = document.querySelector('meta[name="theme-color"]');
        if (meta) { if (!meta.dataset.light) meta.dataset.light = meta.content; meta.content = t === 'dark' ? '#15171c' : meta.dataset.light; }
    }
    function toggleTheme() { setTheme(isDark() ? 'light' : 'dark'); }
    applyChartTheme(); // before pages create their charts (they do so on DOMContentLoaded)
    window.addEventListener('load', function () { applyChartTheme(); }); // pages' explicit colours → theme colours

    // ── Command palette ─────────────────────────────────────────────────────
    var cmdk = null, cmdkInput, cmdkList, cmdkItems = [], cmdkActive = 0, cmdkData = null;
    function loadCmdData() {
        if (cmdkData) return cmdkData;
        var pages = [], seen = {};
        document.querySelectorAll('.admin-sidebar a.nav-item, .admin-sidebar .sidebar-user').forEach(function (a) {
            var t = (a.querySelector('span') || a).textContent.trim();
            if (a.classList.contains('sidebar-user')) t = 'My profile';
            if (!t || seen[a.href]) return;
            seen[a.href] = 1;
            pages.push({ t: t, u: a.getAttribute('href'), svg: (a.querySelector('svg') || {}).outerHTML || SVG(ICONS.arrow) });
        });
        pages.push({ t: 'Notifications', u: '../admin/notifications.php', svg: SVG('M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0') });
        var extra = { docs: [], actions: [] };
        try { extra = JSON.parse(document.getElementById('cmdk-data').textContent) || extra; } catch (_) {}
        cmdkData = { pages: pages, docs: extra.docs || [], actions: extra.actions || [] };
        return cmdkData;
    }
    function buildCmdk() {
        if (cmdk) return;
        cmdk = document.createElement('div');
        cmdk.className = 'cmdk';
        cmdk.setAttribute('role', 'dialog');
        cmdk.setAttribute('aria-modal', 'true');
        cmdk.setAttribute('aria-label', 'Command palette');
        cmdk.innerHTML =
            '<div class="cmdk-dialog">' +
            '<div class="cmdk-input-row">' + SVG(ICONS.search, 18) +
            '<input class="cmdk-input" type="text" placeholder="Search pages, documents and actions…" autocomplete="off" spellcheck="false" role="combobox" aria-expanded="true" aria-controls="cmdkList" aria-autocomplete="list"></div>' +
            '<div class="cmdk-list" id="cmdkList" role="listbox"></div>' +
            '<div class="cmdk-foot"><span><kbd>↑</kbd><kbd>↓</kbd>navigate</span><span><kbd>↵</kbd>open</span><span><kbd>esc</kbd>close</span></div>' +
            '</div>';
        document.body.appendChild(cmdk);
        cmdkInput = cmdk.querySelector('.cmdk-input');
        cmdkList = cmdk.querySelector('.cmdk-list');
        cmdk.addEventListener('mousedown', function (e) { if (e.target === cmdk) closeCmdk(); });
        cmdkInput.addEventListener('input', renderCmdk);
        cmdkInput.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); moveCmdk(1); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); moveCmdk(-1); }
            else if (e.key === 'Enter') { e.preventDefault(); runCmdk(cmdkItems[cmdkActive]); }
            else if (e.key === 'Escape') { e.preventDefault(); closeCmdk(); }
        });
        cmdkList.addEventListener('mousemove', function (e) {
            var b = e.target.closest('.cmdk-item'); if (!b) return;
            var i = +b.getAttribute('data-i'); if (i !== cmdkActive) { cmdkActive = i; paintActive(); }
        });
        cmdkList.addEventListener('click', function (e) {
            var b = e.target.closest('.cmdk-item'); if (b) runCmdk(cmdkItems[+b.getAttribute('data-i')]);
        });
    }
    function score(text, q) {
        text = text.toLowerCase();
        if (!q) return 1;
        if (text.indexOf(q) === 0) return 3;
        if (text.indexOf(' ' + q) !== -1) return 2;
        if (text.indexOf(q) !== -1) return 1;
        // loose subsequence match
        var i = 0; for (var j = 0; j < text.length && i < q.length; j++) if (text[j] === q[i]) i++;
        return i === q.length ? .5 : 0;
    }
    function renderCmdk() {
        var d = loadCmdData();
        var q = cmdkInput.value.trim().toLowerCase();
        var groups = [];
        function add(label, list, mapFn, limit) {
            var r = list.map(function (x) { var m = mapFn(x); m.score = Math.max(score(m.title, q), score(m.sub || '', q) * .8); return m; })
                .filter(function (m) { return m.score > 0; })
                .sort(function (a, b) { return b.score - a.score; })
                .slice(0, limit);
            if (r.length) groups.push({ label: label, items: r });
        }
        add('Pages', d.pages, function (p) { return { title: p.t, url: p.u, svg: p.svg }; }, 12);
        add('Actions', d.actions, function (a) { return { title: a.t, url: a.u, svg: SVG(ICONS[a.i] || ICONS.arrow) }; }, 8);
        add('Documents', d.docs, function (x) { return { title: x.t, sub: x.s, url: x.u, svg: SVG(ICONS.doc) }; }, q ? 20 : 6);
        if (q && document.querySelector('.admin-sidebar a[href$="pdfs.php"]')) {
            groups.push({ label: 'Search', items: [{ title: 'Search documents for “' + cmdkInput.value.trim() + '”', url: '../admin/pdfs.php?search=' + encodeURIComponent(cmdkInput.value.trim()), svg: SVG(ICONS.search) }] });
        }
        cmdkItems = [];
        var html = '';
        groups.forEach(function (g) {
            html += '<div class="cmdk-group">' + esc(g.label) + '</div>';
            g.items.forEach(function (it) {
                var i = cmdkItems.push(it) - 1;
                html += '<button type="button" class="cmdk-item" role="option" data-i="' + i + '" id="cmdk-opt-' + i + '">' + it.svg +
                    '<span>' + esc(it.title) + '</span>' + (it.sub ? '<span class="cmdk-sub">' + esc(it.sub) + '</span>' : '') + '</button>';
            });
        });
        cmdkList.innerHTML = html || '<div class="cmdk-empty">No results for “' + esc(cmdkInput.value) + '”</div>';
        cmdkActive = 0;
        paintActive();
    }
    function paintActive() {
        cmdkList.querySelectorAll('.cmdk-item').forEach(function (b) {
            var on = +b.getAttribute('data-i') === cmdkActive;
            b.classList.toggle('active', on);
            b.setAttribute('aria-selected', on ? 'true' : 'false');
            if (on) { cmdkInput.setAttribute('aria-activedescendant', b.id); b.scrollIntoView({ block: 'nearest' }); }
        });
    }
    function moveCmdk(dir) {
        if (!cmdkItems.length) return;
        cmdkActive = (cmdkActive + dir + cmdkItems.length) % cmdkItems.length;
        paintActive();
    }
    function runCmdk(it) {
        if (!it) return;
        if (it.url === '#theme') { closeCmdk(); toggleTheme(); return; }
        closeCmdk();
        location.href = it.url;
    }
    var lastFocus = null;
    function openCmdk(prefill) {
        buildCmdk();
        lastFocus = document.activeElement;
        cmdk.classList.add('open');
        cmdkInput.value = prefill || '';
        renderCmdk();
        setTimeout(function () { cmdkInput.focus(); }, 10);
    }
    function closeCmdk() {
        if (!cmdk) return;
        cmdk.classList.remove('open');
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }
    document.addEventListener('keydown', function (e) {
        var t = e.target, tag = t && t.nodeName;
        var typing = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (t && t.isContentEditable);
        if ((e.key === 'k' || e.key === 'K') && (e.ctrlKey || e.metaKey)) { e.preventDefault(); cmdk && cmdk.classList.contains('open') ? closeCmdk() : openCmdk(); }
        else if (e.key === '/' && !typing && !e.ctrlKey && !e.metaKey && !e.altKey) { e.preventDefault(); openCmdk(); }
    });

    // ── Action sheet (mobile row actions) ───────────────────────────────────
    var sheet = null;
    function closeSheet() { if (sheet) { sheet.classList.remove('open'); document.body.style.overflow = ''; } }
    function openSheet(title, entries) {
        if (!sheet) {
            sheet = document.createElement('div');
            sheet.className = 'action-sheet';
            sheet.setAttribute('role', 'dialog');
            sheet.setAttribute('aria-modal', 'true');
            sheet.innerHTML = '<div class="action-sheet-backdrop"></div><div class="action-sheet-panel"><div class="sheet-grip"></div><div class="action-sheet-title"></div><div class="action-sheet-items"></div><button type="button" class="action-sheet-item action-sheet-cancel">Cancel</button></div>';
            document.body.appendChild(sheet);
            sheet.querySelector('.action-sheet-backdrop').addEventListener('click', closeSheet);
            sheet.querySelector('.action-sheet-cancel').addEventListener('click', closeSheet);
            document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeSheet(); });
        }
        sheet.querySelector('.action-sheet-title').textContent = title || 'Actions';
        var box = sheet.querySelector('.action-sheet-items');
        box.innerHTML = '';
        entries.forEach(function (en) {
            var el = document.createElement(en.href ? 'a' : 'button');
            el.className = 'action-sheet-item' + (en.danger ? ' danger' : '');
            if (en.href) { el.href = en.href; if (en.target) { el.target = en.target; el.rel = 'noopener'; } }
            else el.type = 'button';
            el.innerHTML = (en.svg || '') + '<span></span>';
            el.lastChild.textContent = en.label;
            el.addEventListener('click', function () { closeSheet(); if (en.run) setTimeout(en.run, 30); });
            box.appendChild(el);
        });
        sheet.classList.add('open');
        document.body.style.overflow = 'hidden';
        var panel = sheet.querySelector('.action-sheet-panel');
        panel.setAttribute('tabindex', '-1');
        panel.focus({ preventScroll: true });
    }
    function labelOf(el) {
        var l = el.getAttribute('aria-label') || el.getAttribute('title') || el.textContent;
        return (l || '').replace(/\s+/g, ' ').trim();
    }
    function enhanceRowActions(scope) {
        (scope || document).querySelectorAll('.col-actions, .cat-actions').forEach(function (cell) {
            var group = cell.querySelector(':scope > .btn-group');
            if (!group || cell._rowMore || !group.children.length) return;
            cell._rowMore = true;
            var more = document.createElement('button');
            more.type = 'button';
            more.className = 'btn btn-icon row-more';
            more.setAttribute('aria-label', 'More actions');
            more.setAttribute('aria-haspopup', 'dialog');
            more.innerHTML = SVG(ICONS.dots, 18);
            cell.appendChild(more);
            cell.classList.add('has-row-more');
            more.addEventListener('click', function () {
                var row = cell.closest('tr, .cat-row');
                var tEl = row && row.querySelector('.cell-doc-title, .cat-title, .cell-user strong, strong');
                var entries = [];
                Array.prototype.forEach.call(group.children, function (ch) {
                    if (ch.nodeName === 'A') {
                        entries.push({ label: labelOf(ch), href: ch.getAttribute('href'), target: ch.getAttribute('target'), svg: (ch.querySelector('svg') || {}).outerHTML });
                    } else if (ch.nodeName === 'FORM') {
                        var sb = ch.querySelector('[type=submit]');
                        if (sb) entries.push({ label: labelOf(sb), svg: (sb.querySelector('svg') || {}).outerHTML, danger: /danger/.test(sb.className), run: function () { sb.click(); } });
                    } else if (ch.nodeName === 'BUTTON') {
                        entries.push({ label: labelOf(ch), svg: (ch.querySelector('svg') || {}).outerHTML, danger: /danger/.test(ch.className), run: function () { ch.click(); } });
                    }
                });
                openSheet(tEl ? tEl.textContent.trim() : 'Actions', entries);
            });
        });
    }

    // ── Tables → stacked cards on phones ───────────────────────────────────
    function enhanceTables(scope) {
        (scope || document).querySelectorAll('table.table:not([data-no-cards])').forEach(function (tbl) {
            if (tbl._cards) return;
            tbl._cards = true;
            tbl.classList.add('table-cards');
            var wrap = tbl.closest('.table-responsive'); if (wrap) wrap.classList.add('table-cards-wrap');
            var heads = Array.prototype.map.call(tbl.querySelectorAll('thead th'), function (th) {
                return th.querySelector('.sr-only') ? '' : th.textContent.replace(/\s+/g, ' ').trim();
            });
            tbl.querySelectorAll('tbody tr').forEach(function (tr) {
                var cells = tr.children, primarySet = false;
                for (var i = 0; i < cells.length; i++) {
                    var td = cells[i];
                    if (td.hasAttribute('colspan') || td.classList.contains('check-cell')) continue;
                    if (!primarySet && !td.classList.contains('col-actions')) { td.classList.add('cell-primary'); primarySet = true; continue; }
                    if (heads[i] && !td.hasAttribute('data-label') && !td.classList.contains('col-actions')) td.setAttribute('data-label', heads[i]);
                }
            });
        });
    }

    // ── Bottom-sheet modals: drag handle to dismiss ─────────────────────────
    function enhanceModals() {
        document.querySelectorAll('.modal .modal-dialog').forEach(function (dlg) {
            if (dlg._sheet) return;
            dlg._sheet = true;
            var h = document.createElement('div');
            h.className = 'sheet-handle';
            h.innerHTML = '<div class="sheet-grip"></div>';
            dlg.insertBefore(h, dlg.firstChild);
            var startY = null, dy = 0;
            h.addEventListener('pointerdown', function (e) { startY = e.clientY; dy = 0; h.setPointerCapture(e.pointerId); dlg.style.transition = 'none'; });
            h.addEventListener('pointermove', function (e) {
                if (startY === null) return;
                dy = Math.max(0, e.clientY - startY);
                dlg.style.transform = 'translateY(' + dy + 'px)';
            });
            function end() {
                if (startY === null) return;
                startY = null;
                dlg.style.transition = '';
                dlg.style.transform = '';
                if (dy > 90) { var c = dlg.querySelector('.modal-close'); if (c) c.click(); }
            }
            h.addEventListener('pointerup', end);
            h.addEventListener('pointercancel', end);
        });
    }

    // ── Filter sheets ───────────────────────────────────────────────────────
    document.addEventListener('click', function (e) {
        var t = e.target.closest('.filter-toggle');
        if (t) {
            var s = document.getElementById(t.getAttribute('aria-controls'));
            if (s) { var open = !s.classList.contains('is-open'); s.classList.toggle('is-open', open); t.setAttribute('aria-expanded', open ? 'true' : 'false'); }
            return;
        }
        var closeBtn = e.target.closest('[data-filter-close]');
        var sheetEl = e.target.classList && e.target.classList.contains('filter-sheet') ? e.target : null;
        if (closeBtn || sheetEl) {
            var fs = closeBtn ? closeBtn.closest('.filter-sheet') : sheetEl;
            if (fs) fs.classList.remove('is-open');
        }
    });

    // ── Wire up ─────────────────────────────────────────────────────────────
    function init() {
        var tt = document.getElementById('themeToggle');
        if (tt) tt.addEventListener('click', toggleTheme);
        var col = document.getElementById('sidebarCollapse');
        if (col) col.addEventListener('click', function () {
            var c = root.classList.toggle('sb-collapsed');
            store('admin-sidebar', c ? 'collapsed' : 'expanded');
            col.setAttribute('aria-label', c ? 'Expand sidebar' : 'Collapse sidebar');
            col.title = c ? 'Expand sidebar' : 'Collapse sidebar';
        });
        var more = document.getElementById('tabbarMore');
        var tog = document.getElementById('sidebarToggle');
        if (more && tog) more.addEventListener('click', function (e) { e.stopPropagation(); tog.click(); });
        var open = document.getElementById('cmdkOpen');
        if (open) open.addEventListener('click', function () { openCmdk(); });

        enhanceTables();
        enhanceRowActions();
        enhanceModals();

        // Hide the tab bar while the on-screen keyboard is likely open
        document.addEventListener('focusin', function (e) {
            var t = e.target;
            if (!mqMobile.matches || !t) return;
            if ((t.nodeName === 'INPUT' && !/^(checkbox|radio|button|submit|file|color|range)$/.test(t.type)) || t.nodeName === 'TEXTAREA' || t.nodeName === 'SELECT') {
                document.body.classList.add('kb-open');
            }
        });
        document.addEventListener('focusout', function () {
            setTimeout(function () {
                var a = document.activeElement;
                if (!a || !/^(INPUT|TEXTAREA|SELECT)$/.test(a.nodeName)) document.body.classList.remove('kb-open');
            }, 80);
        });

        // Chart skeletons: drop the shimmer once charts exist (or after a timeout)
        setTimeout(function () { document.querySelectorAll('.chart-box.is-loading').forEach(function (b) { b.classList.remove('is-loading'); }); }, 1200);
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();

    window.AdminShell = { openPalette: openCmdk, toggleTheme: toggleTheme, openSheet: openSheet, enhance: function (scope) { enhanceTables(scope); enhanceRowActions(scope); } };
})();
