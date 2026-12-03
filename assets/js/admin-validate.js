/**
 * Admin form validation — small, dependency-free, attribute driven.
 *
 * Every POST form (and any form with [data-validate]) is managed unless it has
 * [data-novalidate]. Rules come from standard HTML attributes plus a few
 * data- attributes:
 *
 *   required                  value / checked / file / radio choice needed
 *   type=email | url | number email address, http(s) URL, numeric value
 *   minlength / maxlength     length in characters (code points)
 *   min / max / step          numeric bounds (type=number)
 *   pattern                   full-match regular expression
 *   accept                    file inputs: ".pdf,application/pdf", "image/*"
 *   data-max-size="bytes"     file inputs: maximum size (data-max-bytes also read)
 *   data-match="#password"    must equal another field (confirm fields)
 *   data-slug                 lowercase a-z, 0-9 and single dashes; normalised on blur
 *   data-hex-color            #rgb or #rrggbb
 *   data-required-if="#sel=1" required only while another field has that value
 *   data-msg-<rule>="…"       custom message (required, email, url, number, min,
 *                             max, step, minlength, maxlength, pattern, slug,
 *                             color, match, size, type)
 *   data-server-error="…"     error rendered by PHP; shown on load
 *
 * Extras:
 *   data-counter              live "n / maxlength" counter
 *   data-counter-soft="60"    counter shows a recommended limit (e.g. SEO title)
 *   data-strength             password strength meter
 *   data-slug-source="#title" fill this slug from the title until edited by hand
 *   data-slug-preview="#id"   element that shows the resulting URL (data-base = prefix)
 *   form[data-dirty-track]    toggles .is-dirty on the form + unsaved-changes guard
 *   button[formnovalidate]    skips validation for that submit button
 *
 * Behaviour: validate on blur, then live on input once a field was touched;
 * inline message + aria-invalid + aria-describedby; subtle valid state; on
 * submit block when invalid, focus + scroll to the first error and toast a
 * summary; disable the submit button while a normal (non-AJAX) form submits.
 * admin-ajax.js handles the button for AJAX forms and calls
 * AdminValidate.applyServerErrors() with field errors returned by the server.
 *
 * Server-side validation remains authoritative — this is only a convenience.
 */
(function () {
    'use strict';

    var SKIP_TYPES = { hidden: 1, submit: 1, button: 1, reset: 1, image: 1 };
    var RULE_ATTRS = ['required', 'minlength', 'maxlength', 'min', 'max', 'pattern', 'accept',
        'data-max-size', 'data-max-bytes', 'data-match', 'data-slug', 'data-hex-color', 'data-required-if'];
    var uid = 0;

    var ICON_ERR = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v4M12 16h.01"/></svg>';

    // ── Helpers ──────────────────────────────────────────────────────────────
    function $(sel, root) { try { return (root || document).querySelector(sel); } catch (_) { return null; } }
    function len(s) { return Array.from(String(s)).length; }
    function isManagedForm(form) {
        if (!form || form.nodeName !== 'FORM' || form.hasAttribute('data-novalidate')) return false;
        return form.hasAttribute('data-validate') || String(form.getAttribute('method') || '').toLowerCase() === 'post';
    }
    function isField(el) {
        if (!el || !el.form && !el.closest) return false;
        var tag = el.nodeName;
        if (tag !== 'INPUT' && tag !== 'SELECT' && tag !== 'TEXTAREA') return false;
        if (SKIP_TYPES[(el.type || '').toLowerCase()]) return false;
        if (el.hasAttribute('data-novalidate')) return false;
        return true;
    }
    function hasRules(el) {
        if (el.type === 'email' || el.type === 'url' || el.type === 'number') return true;
        for (var i = 0; i < RULE_ATTRS.length; i++) if (el.hasAttribute(RULE_ATTRS[i])) return true;
        return false;
    }
    function isVisible(el) {
        if (el.type === 'radio' || el.type === 'checkbox') el = el.closest('label') || el;
        return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
    }
    function fieldsOf(form) {
        return Array.prototype.filter.call(form.elements, function (el) {
            return isField(el) && !el.disabled && hasRules(el);
        });
    }
    function slugify(s) {
        s = String(s || '');
        if (s.normalize) s = s.normalize('NFKD').replace(/[̀-ͯ]/g, '');
        return s.toLowerCase()
            .replace(/[^a-z0-9\s_-]/g, '')
            .replace(/[\s_-]+/g, '-')
            .replace(/^-+|-+$/g, '')
            .substring(0, 100)
            .replace(/-+$/g, '');
    }
    function humanBytes(b) {
        if (b >= 1073741824) return (b / 1073741824).toFixed(1).replace(/\.0$/, '') + ' GB';
        if (b >= 1048576) return (b / 1048576).toFixed(1).replace(/\.0$/, '') + ' MB';
        if (b >= 1024) return Math.round(b / 1024) + ' KB';
        return b + ' bytes';
    }
    function labelText(el) {
        if (el.dataset.label) return el.dataset.label;
        var lab = null;
        if (el.id) lab = $('label[for="' + (window.CSS && CSS.escape ? CSS.escape(el.id) : el.id) + '"]');
        if (!lab) {
            var group = el.closest('.form-group');
            if (group) lab = group.querySelector('.form-label');
        }
        var t = lab ? lab.textContent : (el.getAttribute('aria-label') || el.name || 'This field');
        t = t.replace(/\*/g, '').replace(/\((optional|required)[^)]*\)/ig, '').replace(/\s+/g, ' ').trim();
        return t || 'This field';
    }
    function radiosOf(el) {
        if (el.type !== 'radio' || !el.name || !el.form) return [el];
        return Array.prototype.filter.call(el.form.elements, function (r) { return r.type === 'radio' && r.name === el.name; });
    }
    function msg(el, rule, fallback) {
        var custom = el.getAttribute('data-msg-' + rule);
        return custom || fallback;
    }

    // ── Rules ────────────────────────────────────────────────────────────────
    function isRequired(el) {
        if (el.required) return true;
        var cond = el.getAttribute('data-required-if');
        if (!cond) return false;
        var i = cond.lastIndexOf('=');
        var other = $(i > 0 ? cond.slice(0, i) : cond);
        if (!other) return false;
        var want = i > 0 ? cond.slice(i + 1) : null;
        var val = other.type === 'checkbox' ? (other.checked ? (other.value || '1') : '') : other.value;
        return want === null ? !!val : val === want;
    }
    function isEmpty(el) {
        if (el.type === 'checkbox') return !el.checked;
        if (el.type === 'radio') return !radiosOf(el).some(function (r) { return r.checked; });
        if (el.type === 'file') return !(el.files && el.files.length);
        return String(el.value).trim() === '';
    }
    function acceptOk(file, accept) {
        var tokens = accept.split(',').map(function (t) { return t.trim().toLowerCase(); }).filter(Boolean);
        if (!tokens.length) return true;
        var name = (file.name || '').toLowerCase(), type = (file.type || '').toLowerCase();
        return tokens.some(function (t) {
            if (t.charAt(0) === '.') return name.slice(-t.length) === t;
            if (t.slice(-2) === '/*') return type.indexOf(t.slice(0, -1)) === 0;
            return type === t;
        });
    }
    function acceptLabel(accept) {
        var a = accept.toLowerCase();
        if (/\.pdf|application\/pdf/.test(a) && a.split(',').every(function (t) { return /pdf/.test(t); })) return 'Please choose a PDF file.';
        if (/^image\/\*/.test(a.trim()) || /image\/\*/.test(a)) return 'Please choose an image file.';
        return 'This file type is not allowed.';
    }

    /** Returns '' when valid, otherwise the error message. */
    function check(el) {
        var label = labelText(el);
        var required = isRequired(el);
        if (isEmpty(el)) {
            if (!required) return '';
            if (el.type === 'checkbox') return msg(el, 'required', 'Please tick this box to continue.');
            if (el.type === 'radio') return msg(el, 'required', 'Please choose an option.');
            if (el.type === 'file') return msg(el, 'required', 'Please choose a file to upload.');
            if (el.nodeName === 'SELECT') return msg(el, 'required', 'Please select ' + label.toLowerCase().replace(/^select\s+/, '') + '.');
            return msg(el, 'required', label + ' is required.');
        }

        if (el.type === 'file') {
            var max = parseInt(el.getAttribute('data-max-size') || el.getAttribute('data-max-bytes'), 10);
            var accept = el.getAttribute('accept') || '';
            for (var i = 0; i < el.files.length; i++) {
                var f = el.files[i];
                if (accept && !acceptOk(f, accept)) return msg(el, 'type', acceptLabel(accept));
                if (max && f.size > max) return msg(el, 'size', 'This file is ' + humanBytes(f.size) + ' — the maximum is ' + humanBytes(max) + '.');
            }
            return '';
        }
        if (el.type === 'checkbox' || el.type === 'radio') return '';

        var v = String(el.value);
        var tv = v.trim();

        if (el.type === 'email' && !/^[^\s@<>()[\],;:"]+@[^\s@<>()[\],;:"]+\.[a-z0-9-]{2,}$/i.test(tv)) {
            return msg(el, 'email', 'Enter a valid email address, e.g. name@example.com.');
        }
        if (el.type === 'url') {
            var okUrl = false;
            try { var u = new URL(tv); okUrl = /^https?:$/.test(u.protocol) && !!u.hostname; } catch (_) {}
            if (!okUrl) return msg(el, 'url', 'Enter a full URL starting with http:// or https://.');
        }
        if (el.type === 'number') {
            var n = Number(tv);
            if (tv === '' || !isFinite(n)) return msg(el, 'number', label + ' must be a number.');
            if (el.min !== '' && n < Number(el.min)) return msg(el, 'min', label + ' must be ' + el.min + ' or more.');
            if (el.max !== '' && n > Number(el.max)) return msg(el, 'max', label + ' must be ' + el.max + ' or less.');
            var step = el.getAttribute('step');
            if (step !== 'any') {
                var s = parseFloat(step) || 1, base = el.min !== '' ? Number(el.min) : 0;
                var q = (n - base) / s;
                if (Math.abs(q - Math.round(q)) > 1e-9) return msg(el, 'step', s === 1 ? label + ' must be a whole number.' : label + ' must be in steps of ' + s + '.');
            }
        }
        var minL = parseInt(el.getAttribute('minlength'), 10);
        var maxL = parseInt(el.getAttribute('maxlength'), 10);
        if (minL && len(v) < minL) return msg(el, 'minlength', label + ' must be at least ' + minL + ' characters (' + len(v) + ' now).');
        if (maxL && len(v) > maxL) return msg(el, 'maxlength', label + ' must be ' + maxL + ' characters or fewer (' + len(v) + ' now).');

        if (el.hasAttribute('data-slug') && !/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(tv)) {
            return msg(el, 'slug', 'Use only lowercase letters, numbers and single dashes (e.g. annual-report-2025).');
        }
        if (el.hasAttribute('data-hex-color') && !/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(tv)) {
            return msg(el, 'color', 'Enter a hex colour such as #1e293b.');
        }
        var pattern = el.getAttribute('pattern');
        if (pattern) {
            var re;
            try { re = new RegExp('^(?:' + pattern + ')$', 'u'); } catch (_) { try { re = new RegExp('^(?:' + pattern + ')$'); } catch (__) { re = null; } }
            if (re && !re.test(v)) return msg(el, 'pattern', el.title || (label + ' is not in the expected format.'));
        }
        var matchSel = el.getAttribute('data-match');
        if (matchSel) {
            var other = $(matchSel, el.form || document) || $(matchSel);
            if (other && other.value !== v) return msg(el, 'match', 'Passwords do not match.');
        }
        return '';
    }

    // ── DOM for messages / states ───────────────────────────────────────────
    function ensureId(el) {
        if (!el.id) el.id = 'av-' + (el.name || 'field').replace(/[^\w-]/g, '') + '-' + (++uid);
        return el.id;
    }
    function anchorOf(el) {
        return el.closest('.input-group, .color-row, .input-reveal, .toggle-label, .choice-group, .theme-cards, .file-drop') || el;
    }
    function groupOf(el) {
        return el.closest('.form-group') || anchorOf(el).parentNode;
    }
    function errorEl(el, create) {
        var key = el.type === 'radio' ? radiosOf(el)[0] : el;
        if (key._avError && key._avError.isConnected) return key._avError;
        if (!create) return null;
        var id = ensureId(key) + '-error';
        var box = document.createElement('div');
        box.className = 'field-error';
        box.id = id;
        box.hidden = true;
        box.setAttribute('aria-live', 'polite');
        var anchor = anchorOf(key);
        anchor.parentNode.insertBefore(box, anchor.nextSibling);
        key._avError = box;
        radiosOf(key).forEach(function (r) { addDescribedBy(r, id); });
        return box;
    }
    function addDescribedBy(el, id) {
        var cur = (el.getAttribute('aria-describedby') || '').split(/\s+/).filter(Boolean);
        if (cur.indexOf(id) === -1) { cur.push(id); el.setAttribute('aria-describedby', cur.join(' ')); }
    }
    function showsValidState(el) {
        return el.type !== 'checkbox' && el.type !== 'radio' && el.type !== 'file' && el.type !== 'color'
            && !el.hasAttribute('data-no-valid-state');
    }
    function render(el, message) {
        var targets = radiosOf(el);
        var box = errorEl(el, !!message);
        var wrap = el.closest('.input-group, .toggle-label, .choice-group, .file-drop');
        targets.forEach(function (t) {
            t.classList.toggle('is-invalid', !!message);
            if (message) t.setAttribute('aria-invalid', 'true'); else t.removeAttribute('aria-invalid');
        });
        if (wrap) wrap.classList.toggle('is-invalid', !!message);
        if (message) {
            el.classList.remove('is-valid');
            box.innerHTML = ICON_ERR + '<span></span>';
            box.lastChild.textContent = message;
            box.hidden = false;
        } else {
            if (box) { box.hidden = true; box.textContent = ''; }
            var valid = el._avTouched && !isEmpty(el) && showsValidState(el);
            el.classList.toggle('is-valid', !!valid);
        }
    }

    function validateField(el, opts) {
        opts = opts || {};
        if (!isField(el) || el.disabled) return true;
        if (!isVisible(el) && !opts.force) { render(el, ''); el.classList.remove('is-valid'); return true; }
        var m = el._avServerError && el.value === el._avServerValue ? el._avServerError : check(el);
        if (el._avServerError && el.value !== el._avServerValue) el._avServerError = null;
        render(el, m);
        return !m;
    }

    function validateForm(form, opts) {
        opts = opts || {};
        var invalid = [];
        var seenRadio = {};
        fieldsOf(form).forEach(function (el) {
            if (el.type === 'radio') { if (seenRadio[el.name]) return; seenRadio[el.name] = 1; }
            el._avTouched = true;
            if (!validateField(el)) invalid.push(el);
        });
        if (invalid.length && opts.focus !== false) {
            var first = invalid[0];
            var target = anchorOf(first);
            try { target.scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (_) { target.scrollIntoView(); }
            setTimeout(function () { try { first.focus({ preventScroll: true }); } catch (_) { first.focus(); } }, 250);
        }
        return invalid;
    }

    // ── Toast (admin-ajax.js provides showToast; fall back to a minimal one) ─
    function toast(message, type) {
        if (typeof window.showToast === 'function') return window.showToast(message, type || 'error');
        var c = document.getElementById('toast-container');
        if (!c) { c = document.createElement('div'); c.id = 'toast-container'; document.body.appendChild(c); }
        var t = document.createElement('div');
        t.className = 'toast toast-' + (type || 'error');
        t.setAttribute('role', 'alert');
        t.innerHTML = '<span class="toast-icon">!</span><span class="toast-msg"></span>';
        t.querySelector('.toast-msg').textContent = message;
        c.appendChild(t);
        requestAnimationFrame(function () { t.classList.add('show'); });
        setTimeout(function () { t.classList.add('hide'); setTimeout(function () { t.remove(); }, 320); }, 4500);
    }

    // ── Counters / strength / slug preview ─────────────────────────────────
    function metaRow(el) {
        var anchor = anchorOf(el);
        var next = anchor.nextElementSibling;
        while (next && next.classList.contains('field-error')) next = next.nextElementSibling;
        if (next && next.classList.contains('field-meta')) return next;
        var row = document.createElement('div');
        row.className = 'field-meta';
        // Pull an existing hint (<small>/.form-hint) right after the field into the row
        if (next && (next.matches('small, .form-hint'))) {
            anchor.parentNode.insertBefore(row, next);
            row.appendChild(next);
        } else {
            var after = anchor.nextSibling;
            while (after && after.nodeType === 1 && after.classList.contains('field-error')) after = after.nextSibling;
            anchor.parentNode.insertBefore(row, after);
        }
        return row;
    }
    function setupCounter(el) {
        if (el._avCounter) return;
        var c = document.createElement('span');
        c.className = 'char-counter';
        c.setAttribute('aria-live', 'off');
        metaRow(el).appendChild(c);
        el._avCounter = c;
        updateCounter(el);
    }
    function updateCounter(el) {
        var c = el._avCounter; if (!c) return;
        var hard = parseInt(el.getAttribute('maxlength'), 10) || 0;
        var soft = parseInt(el.getAttribute('data-counter-soft'), 10) || 0;
        var limit = soft || hard;
        var n = len(el.value);
        c.textContent = limit ? n + ' / ' + limit : String(n);
        c.classList.toggle('is-over', !!hard && n > hard);
        c.classList.toggle('is-near', !!limit && !(hard && n > hard) && (soft ? n > soft : n >= Math.floor(limit * 0.9)));
        c.title = soft ? 'Recommended: up to ' + soft + ' characters' + (hard ? ' (max ' + hard + ')' : '') : '';
    }

    function scorePassword(p) {
        if (!p) return { score: 0, label: '' };
        var s = 0;
        if (p.length >= 8) s++;
        if (p.length >= 12) s++;
        if (/[a-z]/.test(p) && /[A-Z]/.test(p)) s++;
        if (/\d/.test(p)) s++;
        if (/[^A-Za-z0-9]/.test(p)) s++;
        if (/^(.)\1+$/.test(p) || /^(password|12345678|qwerty|letmein|admin)/i.test(p)) s = 1;
        if (p.length < 8) s = Math.min(s, 1);
        var score = Math.max(1, Math.min(4, s === 5 ? 4 : s));
        var labels = ['', p.length < 8 ? 'Too short' : 'Weak', 'Fair', 'Good', 'Strong'];
        return { score: score, label: labels[score] };
    }
    function setupStrength(el) {
        if (el._avMeter) return;
        var m = document.createElement('div');
        m.className = 'pw-meter';
        m.setAttribute('data-score', '0');
        m.innerHTML = '<div class="pw-meter-bar" aria-hidden="true"><span></span><span></span><span></span><span></span></div>' +
            '<div class="pw-meter-label"><span class="pw-meter-text" aria-live="polite"></span><span class="pw-meter-tip">Use 12+ characters with a mix of letters, numbers &amp; symbols.</span></div>';
        var row = metaRow(el);
        row.parentNode.insertBefore(m, row);
        if (!row.childNodes.length) row.remove();
        el._avMeter = m;
        updateStrength(el);
    }
    function updateStrength(el) {
        var m = el._avMeter; if (!m) return;
        var r = scorePassword(el.value);
        m.setAttribute('data-score', String(el.value ? r.score : 0));
        m.querySelector('.pw-meter-text').textContent = el.value ? 'Strength: ' + r.label : '';
        m.querySelector('.pw-meter-tip').style.display = el.value && r.score >= 3 ? 'none' : '';
    }

    function setupSlugSource(slugEl) {
        var src = $(slugEl.getAttribute('data-slug-source'));
        if (!src || slugEl._avSlugBound) return;
        slugEl._avSlugBound = true;
        // Pre-filled (kept after a server error) slugs that differ from the title count as manual
        slugEl._avManual = slugEl.value !== '' && slugEl.value !== slugify(src.value);
        src.addEventListener('input', function () {
            if (!slugEl._avManual) {
                slugEl.value = slugify(src.value);
                if (slugEl._avTouched) validateField(slugEl);
                updatePreview(slugEl);
            }
        });
        slugEl.addEventListener('input', function (e) {
            if (e.isTrusted) slugEl._avManual = slugEl.value.trim() !== '';
            updatePreview(slugEl);
        });
    }
    function updatePreview(slugEl) {
        var target = $(slugEl.getAttribute('data-slug-preview'));
        if (!target) return;
        var src = $(slugEl.getAttribute('data-slug-source') || '');
        var s = slugEl.value.trim() ? slugify(slugEl.value) : (src ? slugify(src.value) : '');
        var base = target.getAttribute('data-base') || '';
        target.innerHTML = '';
        target.appendChild(document.createTextNode(base));
        var strong = document.createElement('strong');
        strong.textContent = s || (src ? 'auto-generated-from-title' : '…');
        target.appendChild(strong);
    }

    // ── Drop-zone file fields: show the chosen file name ───────────────────
    function updateDrop(el) {
        var zone = el.closest('.file-drop');
        if (!zone) return;
        var nameEl = zone.querySelector('.file-drop-name');
        if (!nameEl) { nameEl = document.createElement('div'); nameEl.className = 'file-drop-name'; zone.appendChild(nameEl); }
        var f = el.files && el.files[0];
        nameEl.textContent = f ? f.name + ' · ' + humanBytes(f.size) : '';
        nameEl.hidden = !f;
    }
    ['dragenter', 'dragover'].forEach(function (t) {
        document.addEventListener(t, function (e) { var z = e.target.closest && e.target.closest('.file-drop'); if (z) z.classList.add('is-over'); });
    });
    ['dragleave', 'drop'].forEach(function (t) {
        document.addEventListener(t, function (e) { var z = e.target.closest && e.target.closest('.file-drop'); if (z) z.classList.remove('is-over'); });
    });

    // ── Server-provided errors ─────────────────────────────────────────────
    function fieldByName(form, name) {
        var el = form.elements[name];
        if (el && el.length && !el.nodeName) el = el[0]; // RadioNodeList
        return el && isField(el) ? el : null;
    }
    function applyServerErrors(form, errors) {
        if (!form || !errors) return 0;
        var first = null, count = 0;
        Object.keys(errors).forEach(function (name) {
            var el = fieldByName(form, name);
            if (!el) return;
            el._avTouched = true;
            el._avServerError = String(errors[name]);
            el._avServerValue = el.value;
            render(el, el._avServerError);
            if (!first) first = el;
            count++;
        });
        if (first) {
            try { anchorOf(first).scrollIntoView({ behavior: 'smooth', block: 'center' }); } catch (_) {}
            setTimeout(function () { try { first.focus({ preventScroll: true }); } catch (_) {} }, 250);
        }
        return count;
    }

    // ── Wiring ──────────────────────────────────────────────────────────────
    function managedField(el) {
        return isField(el) && el.form && isManagedForm(el.form);
    }
    function dependentsOf(el) {
        if (!el.form) return [];
        return Array.prototype.filter.call(el.form.elements, function (o) {
            if (o === el || !o._avTouched) return false;
            var m = o.getAttribute('data-match'), r = o.getAttribute('data-required-if');
            return (m && $(m, el.form) === el) || (r && $(r.slice(0, r.lastIndexOf('=') > 0 ? r.lastIndexOf('=') : undefined)) === el);
        });
    }

    function onInput(e) {
        var el = e.target;
        if (!isField(el)) return;
        if (el._avCounter) updateCounter(el);
        if (el._avMeter) updateStrength(el);
        if (el.form && el.form.hasAttribute('data-dirty-track')) el.form.classList.add('is-dirty');
        if (!managedField(el)) return;
        if (el._avTouched) validateField(el);
        dependentsOf(el).forEach(function (d) { validateField(d); });
    }
    function onChange(e) {
        var el = e.target;
        if (!isField(el)) return;
        if (el.type === 'file') updateDrop(el);
        if (el.form && el.form.hasAttribute('data-dirty-track')) el.form.classList.add('is-dirty');
        if (!managedField(el)) return;
        if (el.type === 'checkbox' || el.type === 'radio' || el.type === 'file' || el.nodeName === 'SELECT') el._avTouched = true;
        if (el._avTouched && hasRules(el)) validateField(el);
        dependentsOf(el).forEach(function (d) { validateField(d); });
        // A toggled section may have revealed / hidden required fields
        if (el.form) fieldsOf(el.form).forEach(function (o) {
            if (o !== el && o.hasAttribute('data-required-if') && o._avTouched) validateField(o);
        });
    }
    function onBlur(e) {
        var el = e.target;
        if (!managedField(el) || !hasRules(el)) return;
        if (el.type === 'radio' || el.type === 'checkbox') return; // validated on change
        if (el.hasAttribute('data-slug') && el.value.trim() !== '') {
            var norm = slugify(el.value);
            if (norm !== el.value) { el.value = norm; if (el._avCounter) updateCounter(el); updatePreview(el); }
        }
        // Don't flag an untouched, empty field just because focus passed through it
        if (!el._avTouched && isEmpty(el) && !el._avDirty) return;
        el._avTouched = true;
        validateField(el);
    }
    function onKeyInput(e) { if (isField(e.target)) e.target._avDirty = true; }

    function setBusy(btn, busy) {
        if (!btn) return;
        if (busy) {
            if (btn._avOrig === undefined) btn._avOrig = btn.innerHTML;
            btn.disabled = true;
            btn.setAttribute('aria-busy', 'true');
            btn.innerHTML = '<span class="btn-spinner" aria-hidden="true"></span>' + (btn.getAttribute('data-busy-text') || btn.textContent.trim() || 'Saving');
        } else {
            btn.disabled = false;
            btn.removeAttribute('aria-busy');
            if (btn._avOrig !== undefined) { btn.innerHTML = btn._avOrig; btn._avOrig = undefined; }
        }
    }

    function onSubmitCapture(e) {
        var form = e.target;
        if (!isManagedForm(form)) return;
        var sub = e.submitter;
        if (form.noValidate !== true) form.noValidate = true;
        if (sub && (sub.formNoValidate || sub.hasAttribute('formnovalidate'))) return;
        var invalid = validateForm(form);
        if (invalid.length) {
            e.preventDefault();
            e.stopPropagation();
            if (e.stopImmediatePropagation) e.stopImmediatePropagation();
            toast(invalid.length === 1
                ? 'Please fix the highlighted field: ' + (invalid[0]._avError && invalid[0]._avError.textContent || labelText(invalid[0]))
                : 'Please fix the ' + invalid.length + ' highlighted fields before saving.', 'error');
        }
    }
    function onSubmitBubble(e) {
        var form = e.target;
        if (!isManagedForm(form) || e.defaultPrevented) return;
        form._avSubmitting = true;
        form.classList.remove('is-dirty');
        if (form.hasAttribute('data-ajax')) return; // admin-ajax.js owns the button
        var btn = e.submitter || form.querySelector('[type=submit]:not([hidden])');
        // Defer: disabling synchronously would drop the button's name/value from the submission
        setTimeout(function () { setBusy(btn, true); }, 0);
    }

    function init(root) {
        root = root || document;
        Array.prototype.forEach.call(root.querySelectorAll('form'), function (form) {
            if (isManagedForm(form)) form.noValidate = true;
        });
        Array.prototype.forEach.call(root.querySelectorAll('[data-counter]'), setupCounter);
        Array.prototype.forEach.call(root.querySelectorAll('[data-strength]'), setupStrength);
        Array.prototype.forEach.call(root.querySelectorAll('[data-slug-source]'), function (el) { setupSlugSource(el); updatePreview(el); });
        Array.prototype.forEach.call(root.querySelectorAll('[data-server-error]'), function (el) {
            var m = el.getAttribute('data-server-error');
            if (!m || !isField(el)) return;
            el._avTouched = true;
            el._avServerError = m;
            el._avServerValue = el.value;
            render(el, m);
        });
        // Reveal buttons for password fields
        Array.prototype.forEach.call(root.querySelectorAll('.input-reveal .reveal-btn'), function (b) {
            if (b._avBound) return; b._avBound = true;
            b.addEventListener('click', function () {
                var input = b.parentNode.querySelector('input');
                if (!input) return;
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                b.setAttribute('aria-pressed', show ? 'true' : 'false');
                b.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            });
        });
    }

    document.addEventListener('submit', onSubmitCapture, true);
    document.addEventListener('submit', onSubmitBubble, false);
    document.addEventListener('input', onInput, false);
    document.addEventListener('keydown', onKeyInput, true);
    document.addEventListener('change', onChange, false);
    document.addEventListener('focusout', onBlur, false);

    // Unsaved-changes guard for long forms
    window.addEventListener('beforeunload', function (e) {
        var dirty = document.querySelector('form[data-dirty-track].is-dirty');
        if (dirty && !dirty._avSubmitting) { e.preventDefault(); e.returnValue = ''; }
    });
    // Back/forward cache: never come back with a stuck "Saving…" button
    window.addEventListener('pageshow', function (e) {
        if (!e.persisted) return;
        Array.prototype.forEach.call(document.querySelectorAll('button[aria-busy="true"]'), function (b) { setBusy(b, false); });
        Array.prototype.forEach.call(document.querySelectorAll('form'), function (f) { f._avSubmitting = false; });
    });

    // Hooks for admin-ajax.js
    document.addEventListener('ajax:complete', function (e) {
        var form = e.target, d = e.detail || {};
        if (!form || form.nodeName !== 'FORM') return;
        if (!d.success) {
            form._avSubmitting = false;
            if (d.wasDirty) form.classList.add('is-dirty');
            if (d.errors) applyServerErrors(form, d.errors);
        }
    });

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { init(); });
    else init();

    window.AdminValidate = {
        init: init,
        validateForm: function (form) { return validateForm(form).length === 0; },
        validateField: function (el) { el._avTouched = true; return validateField(el); },
        applyServerErrors: applyServerErrors,
        clear: function (form) {
            fieldsOf(form).forEach(function (el) { el._avTouched = false; el._avServerError = null; render(el, ''); el.classList.remove('is-valid'); });
            form.classList.remove('is-dirty');
        },
        slugify: slugify,
        setBusy: setBusy,
    };
})();
