/**
 * Admin AJAX Form Handler + Toast Notification System
 * All admin forms with the [data-ajax] attribute are submitted via fetch.
 * PHP pages return JSON: { success, message, reload?, redirect?, shareToken?, shareUrl?, inviteUrl?,
 *                          errors?: {fieldName: message}, field? }
 *
 * Fires `ajax:complete` (bubbling CustomEvent, detail {success, data, errors, wasDirty})
 * on the form after every request; admin-validate.js uses it to show field errors.
 */
(function () {
    'use strict';

    // ── Toasts ────────────────────────────────────────────────────────────────
    var _container = null;
    function getContainer() {
        if (!_container || !_container.isConnected) {
            _container = document.getElementById('toast-container');
            if (!_container) {
                _container = document.createElement('div');
                _container.id = 'toast-container';
                _container.setAttribute('aria-live', 'polite');
                document.body.appendChild(_container);
            }
        }
        return _container;
    }

    var TOAST_ICONS = {
        success: '<path d="M5 13l4 4L19 7"/>',
        error:   '<path d="M6 18L18 6M6 6l12 12"/>',
        warning: '<path d="M12 8v5m0 4h.01"/>',
        info:    '<path d="M12 11v5m0-9h.01"/>',
    };

    window.showToast = function showToast(message, type, duration) {
        type     = TOAST_ICONS[type] ? type : (type ? 'info' : 'success');
        duration = duration !== undefined ? duration : (type === 'error' ? 7000 : 4500);

        var t = document.createElement('div');
        t.className = 'toast toast-' + type;
        t.setAttribute('role', type === 'error' ? 'alert' : 'status');
        t.innerHTML =
            '<span class="toast-icon"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" ' +
            'stroke-width="3" stroke-linecap="round" stroke-linejoin="round" width="12" height="12" aria-hidden="true">' +
            TOAST_ICONS[type] + '</svg></span>' +
            '<span class="toast-msg"></span>' +
            '<button type="button" class="toast-close" aria-label="Dismiss">&times;</button>';

        // textContent, not innerHTML: messages can echo user input (titles,
        // email addresses, SMTP errors) and must not be interpreted as HTML.
        t.querySelector('.toast-msg').textContent = String(message);
        t.querySelector('.toast-close').onclick = function () { dismiss(t); };
        getContainer().appendChild(t);

        requestAnimationFrame(function () { requestAnimationFrame(function () { t.classList.add('show'); }); });
        if (duration > 0) setTimeout(function () { dismiss(t); }, duration);
        return t;
    };

    function dismiss(t) {
        t.classList.add('hide');
        setTimeout(function () { t.remove(); }, 320);
    }

    // ── Form Interceptor ──────────────────────────────────────────────────────
    function boot() {
        document.querySelectorAll('form[data-ajax]').forEach(initForm);

        // Watch for dynamically injected forms (e.g. modals)
        new MutationObserver(function (mutations) {
            mutations.forEach(function (m) {
                m.addedNodes.forEach(function (n) {
                    if (n.nodeType !== 1) return;
                    if (n.matches('form[data-ajax]')) initForm(n);
                    n.querySelectorAll && n.querySelectorAll('form[data-ajax]').forEach(initForm);
                });
            });
        }).observe(document.body, { childList: true, subtree: true });

        // Escape closes the page's own .modal dialogs (team invite, categories…)
        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            document.querySelectorAll('.modal.open').forEach(function (m) {
                var closeBtn = m.querySelector('.modal-close');
                if (closeBtn) closeBtn.click(); else m.classList.remove('open');
            });
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();

    function busyHtml(text) {
        return '<span class="btn-spinner" aria-hidden="true"></span><span>' + text + '</span>';
    }

    function initForm(form) {
        if (form._ajaxBound) return;
        form._ajaxBound = true;

        // Fallback submitter tracking for browsers without SubmitEvent.submitter
        var submitter = null;
        form.querySelectorAll('[type=submit]').forEach(function (btn) {
            btn.addEventListener('click', function (ev) {
                // A cancelled inline onclick="return confirm(...)" must not leave
                // a stale submitter behind for the next submission.
                submitter = ev.defaultPrevented ? null : btn;
            });
        });

        form.addEventListener('submit', function (e) {
            // Respect inline onsubmit="return confirm(...)" handlers and
            // admin-validate.js: both call preventDefault() to stop submission.
            if (e.defaultPrevented) { submitter = null; return; }
            e.preventDefault();

            var fd  = new FormData(form);
            var btn = e.submitter || submitter || form.querySelector('[type=submit]:not([hidden])') || form.querySelector('[type=submit]');
            submitter = null;
            if (btn && btn.disabled) return; // already in flight
            if (form._ajaxBusy) return;
            form._ajaxBusy = true;
            var wasDirty = form.classList.contains('is-dirty');

            // Append clicked button's value (FormData skips submit buttons)
            if (btn && btn.name) fd.set(btn.name, btn.value);

            // Loading state
            var origHtml = btn ? btn.innerHTML : null;
            if (btn) {
                btn.disabled = true;
                btn.setAttribute('aria-busy', 'true');
                btn.innerHTML = busyHtml('Saving…');
            }

            var stage = 'save';
            var keepDisabled = false;

            // Large files are sent in small chunks first (see uploadInChunks);
            // the form itself then only carries the resulting upload id.
            uploadChunkedFiles(form, fd, btn)
            .then(function (usedChunks) {
                stage = usedChunks ? 'final' : 'save';
                if (btn) btn.innerHTML = busyHtml('Saving…');
                return fetchWithTimeout(form.action || location.href, {
                    method:  'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body:    fd,
                }, TIMEOUT_FINAL).catch(function (err) {
                    if (err && err.timedOut) {
                        err.userMessage = stage === 'final'
                            ? 'The file was uploaded, but the server did not answer the final save within ' + (TIMEOUT_FINAL / 1000) + ' seconds. Reload the Documents list to check whether it was saved before trying again.'
                            : 'The server did not respond within ' + (TIMEOUT_FINAL / 1000) + ' seconds. Please reload the page and try again.';
                    }
                    throw err;
                });
            })
            .then(function (r) {
                // Error responses (403 expired session, 413 upload too large…)
                // carry a JSON {message}; surface it instead of a generic error.
                return r.text().then(function (body) {
                    var data = null;
                    try { data = JSON.parse(body); } catch (_) {}
                    if (data && typeof data === 'object') return data;
                    var err = new Error('HTTP ' + r.status);
                    err.userMessage = stage === 'final'
                        ? 'The file was uploaded, but the final save failed (HTTP ' + r.status + (r.status === 413 ? ' — request too large for the server or proxy' : '') + '). Please try again.'
                        : (r.status === 413
                            ? 'The request is too large for this server (HTTP 413).'
                            : 'Request failed (HTTP ' + r.status + '). Please reload the page and try again.');
                    throw err;
                });
            })
            .then(function (data) {
                // The server consumed (or lost) the chunked upload — next
                // submit must send the file again.
                if (data.success || /upload (session|is incomplete)|upload it again/i.test(data.message || '')) {
                    form.querySelectorAll('input[type=file][data-chunk-url]').forEach(function (i) { i._chunked = null; });
                }
                // The server may downgrade a success to a warning (e.g. user
                // invited but the email could not be sent).
                var type = data.toastType || (data.success ? 'success' : 'error');
                var message = data.message || (data.success ? 'Saved.' : 'Something went wrong. Please try again.');
                showToast(message, type);

                var errors = data.errors || null;
                if (!errors && data.field) { errors = {}; errors[data.field] = message; }
                fire(form, { success: !!data.success, data: data, errors: errors, wasDirty: wasDirty });
                finishProgress(form, !!data.success, data.success ? 'Uploaded and saved.' : message);

                if (data.success) {
                    // Share link result → modal
                    var onClose = data.reloadOnClose ? function () { location.reload(); } : null;
                    if (data.shareToken && data.shareUrl) showShareModal(data.shareToken, data.shareUrl, onClose);
                    // Invite URL result → modal
                    if (data.inviteUrl) {
                        // Close the form's own dialog first — the link box used to
                        // open *behind* the still-open "Add member" dialog.
                        var hostModal = form.closest('.modal');
                        if (hostModal) { hostModal.classList.remove('open'); form.reset(); }
                        showInviteModal(data.inviteUrl, onClose, data.inviteNote);
                    }
                    // Reload or redirect — keep the button disabled until the page goes away
                    if (data.redirect) {
                        keepDisabled = true;
                        setTimeout(function () { location.href = data.redirect; }, 900);
                    } else if (data.reload !== false) {
                        keepDisabled = true;
                        setTimeout(function () { location.reload(); }, 900);
                    }
                    if (keepDisabled && btn) btn.innerHTML = busyHtml('Saved');
                }
            })
            .catch(function (err) {
                var m = err && err.userMessage
                    ? err.userMessage
                    : 'Request failed. Please check your connection and try again.';
                showToast(m, 'error', 12000);
                finishProgress(form, false, m);
                fire(form, { success: false, data: null, errors: null, wasDirty: wasDirty });
                console.error('[admin-ajax]', err);
            })
            .finally(function () {
                form._ajaxBusy = false;
                if (btn && !keepDisabled) {
                    btn.disabled = false;
                    btn.removeAttribute('aria-busy');
                    if (origHtml !== null) btn.innerHTML = origHtml;
                }
            });
        });
    }

    function fire(form, detail) {
        try { form.dispatchEvent(new CustomEvent('ajax:complete', { bubbles: true, detail: detail })); } catch (_) {}
    }

    // ── fetch() with a timeout ────────────────────────────────────────────────
    // A server/proxy body limit (e.g. Apache LimitRequestBody) can leave the
    // request hanging with no response at all; never wait forever.
    function fetchWithTimeout(url, opts, ms) {
        var ctrl = typeof AbortController === 'function' ? new AbortController() : null;
        var timer = null;
        if (ctrl) { opts = Object.assign({}, opts, { signal: ctrl.signal }); timer = setTimeout(function () { ctrl.abort(); }, ms); }
        return fetch(url, opts).then(function (r) {
            // Keep the timer running until the body has been read too
            var text = r.text;
            r.text = function () {
                return text.call(r).then(function (t) { clearTimeout(timer); return t; }, function (e) {
                    clearTimeout(timer);
                    if (e && e.name === 'AbortError') { var t2 = new Error('timed out after ' + Math.round(ms / 1000) + ' s'); t2.timedOut = true; t2.status = 0; throw t2; }
                    throw e;
                });
            };
            return r;
        }, function (err) {
            clearTimeout(timer);
            if (err && err.name === 'AbortError') {
                var t = new Error('timed out after ' + Math.round(ms / 1000) + ' s');
                t.timedOut = true; t.status = 0;
                throw t;
            }
            throw err;
        });
    }
    var TIMEOUT_INIT  = 20000;
    var TIMEOUT_PART  = 45000;
    var TIMEOUT_FINAL = 120000;

    // ── Upload progress bar ───────────────────────────────────────────────────
    function mb(bytes) { return (bytes / 1048576).toFixed(1) + ' MB'; }

    function progressEl(input) {
        if (input._progress && input._progress.isConnected) return input._progress;
        var box = document.createElement('div');
        box.className = 'upload-progress';
        box.setAttribute('role', 'progressbar');
        box.setAttribute('aria-valuemin', '0');
        box.setAttribute('aria-valuemax', '100');
        box.innerHTML = '<div class="upload-progress-track"><span class="upload-progress-fill"></span></div>' +
            '<div class="upload-progress-text"><span class="upload-progress-label"></span><span class="upload-progress-pct"></span></div>';
        var group = input.closest('.form-group') || input.parentNode;
        group.appendChild(box);
        input._progress = box;
        return box;
    }
    function setProgress(input, sent, total, note) {
        var box = progressEl(input);
        var pct = total ? Math.min(100, Math.floor(sent / total * 100)) : 0;
        box.classList.remove('is-error', 'is-done');
        box.setAttribute('aria-valuenow', String(pct));
        box.querySelector('.upload-progress-fill').style.width = pct + '%';
        box.querySelector('.upload-progress-label').textContent = note || ('Uploading ' + mb(sent) + ' of ' + mb(total));
        box.querySelector('.upload-progress-pct').textContent = pct + '%';
    }
    function finishProgress(form, ok, message) {
        form.querySelectorAll('input[type=file][data-chunk-url]').forEach(function (input) {
            var box = input._progress;
            if (!box || !box.isConnected) return;
            box.classList.toggle('is-done', ok);
            box.classList.toggle('is-error', !ok);
            box.querySelector('.upload-progress-label').textContent = message;
            if (ok) box.querySelector('.upload-progress-fill').style.width = '100%';
        });
    }

    // ── Chunked uploads ───────────────────────────────────────────────────────
    // A 40 MB PDF in a single request can exceed web-server / proxy request
    // timeouts (408) or body limits (413) long before PHP sees it. Files in
    // <input type=file data-chunk-url> are therefore sent as ≤1 MB pieces, each
    // retried on failure; a proxy that rejects even those (413 / non-JSON 4xx
    // page) makes the chunk size halve down to 256 KB. The form then submits
    // only `chunk_upload_id`. Resolves true when any file was chunk-uploaded.
    var CHUNK_START = 1024 * 1024;
    var CHUNK_MIN   = 256 * 1024;

    function uploadChunkedFiles(form, fd, btn) {
        var used = false;
        var inputs = Array.prototype.slice.call(form.querySelectorAll('input[type=file][data-chunk-url]'));
        return inputs.reduce(function (p, input) {
            return p.then(function () {
                var file = input.files && input.files[0];
                if (!file) return;
                used = true;
                // Re-use a completed upload if the form is re-submitted after a
                // validation error (e.g. slug taken) — no need to resend 40 MB.
                var done = input._chunked;
                var reuse = done && done.file === file
                    ? Promise.resolve(done.id)
                    : uploadInChunks(input, file, fd.get('csrf_token'), btn);
                return reuse.then(function (id) {
                    input._chunked = { file: file, id: id };
                    fd.delete(input.name);
                    fd.set('chunk_upload_id', id);
                    setProgress(input, file.size, file.size, 'Upload complete — saving…');
                });
            });
        }, Promise.resolve()).then(function () { return used; });
    }

    function uploadInChunks(input, file, csrf, btn) {
        var url  = input.dataset.chunkUrl;
        var want = parseInt(input.dataset.chunkBytes, 10) || CHUNK_START;
        var size = Math.max(CHUNK_MIN, Math.min(want, CHUNK_START));
        var partsSent = 0;

        function post(fields, blob, timeoutMs) {
            var body = new FormData();
            body.set('csrf_token', csrf);
            Object.keys(fields).forEach(function (k) { body.set(k, fields[k]); });
            if (blob) body.set('chunk', blob, 'chunk.bin');
            return fetchWithTimeout(url, { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: body }, timeoutMs || TIMEOUT_PART)
                .then(function (r) {
                    return r.text().then(function (t) {
                        var data = null;
                        try { data = JSON.parse(t); } catch (_) {}
                        if (!data) {
                            var e = new Error('HTTP ' + r.status);
                            e.status = r.status;
                            e.retryable = r.status === 408 || r.status === 429 || r.status >= 500 || r.status === 0;
                            // 413, or a proxy/WAF error page (non-JSON 4xx): the body was too big for something in between
                            e.shrinkable = r.status === 413 || (r.status >= 400 && r.status < 500 && !e.retryable);
                            throw e;
                        }
                        if (!r.ok && r.status === 413) {
                            var e2 = new Error(data.message || 'HTTP 413');
                            e2.status = 413; e2.shrinkable = true; e2.serverMessage = data.message;
                            throw e2;
                        }
                        return data;
                    });
                }).catch(function (netErr) {
                    if (netErr.status !== undefined && !netErr.timedOut) throw netErr; // our own HTTP errors
                    netErr.status = 0;
                    // A hang is how some hosts react to an over-limit body: shrink, don't just wait again
                    if (netErr.timedOut) { netErr.shrinkable = !!blob; netErr.retryable = !blob; }
                    else netErr.retryable = true;
                    throw netErr;
                });
        }

        function withRetry(fn, attempts) {
            return fn().catch(function (err) {
                if (!err.retryable || attempts <= 1) throw err;
                var wait = (5 - attempts) * 1500;   // 1.5s, 3s, 4.5s
                return new Promise(function (res) { setTimeout(res, wait); })
                    .then(function () { return withRetry(fn, attempts - 1); });
            });
        }

        function statusText(err) {
            if (!err || err.status === undefined) return '';
            if (err.timedOut) return 'no response from the server — ' + err.message;
            if (err.status === 0) return 'network error — the connection dropped';
            if (err.status === 413) return 'HTTP 413 from the server or proxy';
            return 'HTTP ' + err.status;
        }
        function hint(err) {
            if (err && (err.status === 413 || err.shrinkable)) return ' Ask your host to raise the request size limit (e.g. nginx client_max_body_size, Apache LimitRequestBody or the WAF body limit).';
            if (err && err.status === 0) return ' Please check your connection and try again.';
            return ' Please try again; if it keeps failing, send this message to your administrator.';
        }
        function fail(msg) { var e = new Error(msg); e.userMessage = msg; throw e; }

        function progress(sent) {
            var pct = Math.min(100, Math.floor(sent / file.size * 100));
            if (btn) btn.innerHTML = busyHtml('Uploading ' + pct + '%…');
            setProgress(input, sent, file.size);
        }

        progress(0);
        return withRetry(function () {
            return post({ _action: 'chunk_init', size: file.size, name: file.name }, null, TIMEOUT_INIT);
        }, 4).catch(function (err) {
            fail('The upload could not be started (' + (statusText(err) || err.message) + ').' + hint(err));
        }).then(function (init) {
            if (!init.success) fail(init.message || 'The upload could not be started.');
            var id = init.upload_id;
            if (init.chunk_size) size = Math.max(CHUNK_MIN, Math.min(size, init.chunk_size));

            function sendFrom(offset) {
                progress(offset);
                if (offset >= file.size) return id;
                var blob = file.slice(offset, Math.min(offset + size, file.size));
                return withRetry(function () {
                    return post({ _action: 'chunk_append', upload_id: id, offset: offset }, blob, TIMEOUT_PART).then(function (d) {
                        if (!d.success && d.retry) { var e = new Error(d.message); e.retryable = true; throw e; }
                        return d;
                    });
                }, 4).then(function (d) {
                    if (d.success) { partsSent++; return sendFrom(d.received); }
                    if (typeof d.resume_from === 'number') return sendFrom(d.resume_from);
                    fail(d.message || 'Upload failed.');
                }, function (err) {
                    if (err.userMessage) throw err;
                    // Too big for a proxy/WAF (or still failing after retries):
                    // halve the piece and resend the SAME offset.
                    if ((err.shrinkable || err.retryable) && size > CHUNK_MIN) {
                        size = Math.max(CHUNK_MIN, Math.floor(size / 2));
                        console.warn('[admin-ajax] chunk rejected (' + statusText(err) + '); retrying at ' + Math.round(size / 1024) + ' KB');
                        return sendFrom(offset);
                    }
                    var totalParts = partsSent + Math.ceil((file.size - offset) / size);
                    if (err.timedOut) {
                        fail('The server stopped responding while receiving part ' + (partsSent + 1) + ' of ' + totalParts +
                            ' (' + mb(blob.size) + ', at ' + mb(offset) + ' of ' + mb(file.size) + '). A request-size or timeout limit on your host is ' +
                            'blocking uploads — run health-check.php → “Test upload sizes” to see which, and send the result to your host.');
                    }
                    var m = 'Upload failed at ' + mb(offset) + ' of ' + mb(file.size) +
                        ' (part ' + (partsSent + 1) + ' of ' + totalParts + ', ' + (statusText(err) || err.message) + ').' + hint(err);
                    fail(m);
                });
            }
            return sendFrom(0);
        });
    }

    // ── Clipboard ─────────────────────────────────────────────────────────────
    // navigator.clipboard only exists in secure contexts (HTTPS / localhost),
    // so on plain-HTTP installs it is undefined and the old Copy buttons threw.
    // Fall back to a hidden <textarea> + execCommand('copy').
    function copyText(text) {
        text = String(text);
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).catch(function () { return legacyCopy(text); });
        }
        return legacyCopy(text);
    }
    function legacyCopy(text) {
        return new Promise(function (resolve, reject) {
            var ta = document.createElement('textarea');
            ta.value = text;
            ta.setAttribute('readonly', '');
            ta.style.cssText = 'position:fixed;top:0;left:0;width:1px;height:1px;opacity:0;pointer-events:none';
            document.body.appendChild(ta);
            var active = document.activeElement;
            ta.select();
            ta.setSelectionRange(0, text.length);
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (_) { ok = false; }
            ta.remove();
            if (active && active.focus) active.focus();
            ok ? resolve() : reject(new Error('copy failed'));
        });
    }
    /** Copy `text`, flashing "Copied!" on `btn`; selects `selectEl` if copying is impossible. */
    window.copyText = function (text, btn, selectEl) {
        return copyText(text).then(function () {
            if (!btn) return;
            var o = btn.innerHTML;
            btn.textContent = 'Copied!';
            btn.classList.add('is-copied');
            setTimeout(function () { btn.innerHTML = o; btn.classList.remove('is-copied'); }, 2000);
        }, function () {
            if (selectEl && selectEl.select) { selectEl.focus(); selectEl.select(); }
            showToast('Copy is not available here — press Ctrl+C (⌘C) to copy the selected text.', 'info');
        });
    };

    // ── Share Link Result Modal ───────────────────────────────────────────────
    function showShareModal(token, url, onClose) {
        _modal(
            'Share link created',
            '<p class="ajax-modal-text">Copy this URL and send it to your recipients:</p>' +
            _copyRow('share-link-url', url) +
            '<p class="ajax-modal-meta">Token: <code>' + _esc(token) + '</code></p>',
            onClose
        );
    }

    // ── Invite URL Modal ──────────────────────────────────────────────────────
    function showInviteModal(url, onClose, note) {
        _modal(
            'Invite link',
            '<p class="ajax-modal-text">Send this link to the new team member so they can set their password:</p>' +
            _copyRow('invite-url', url) +
            (note ? '<p class="ajax-modal-meta">' + _esc(note) + '</p>' : ''),
            onClose
        );
    }

    // ── Modal helper ──────────────────────────────────────────────────────────
    var _modalId = 0;
    function _modal(title, body, onClose) {
        var id = 'ajax-modal-' + (++_modalId);
        var wrap = document.createElement('div');
        wrap.className = 'ajax-modal';
        wrap.setAttribute('role', 'dialog');
        wrap.setAttribute('aria-modal', 'true');
        wrap.setAttribute('aria-labelledby', id + '-title');
        wrap.innerHTML =
            '<div class="ajax-modal-dialog">' +
            '<div class="ajax-modal-head">' +
            '<h3 id="' + id + '-title">' + _esc(title) + '</h3>' +
            '<button type="button" class="modal-close" data-modal-close aria-label="Close">&times;</button></div>' +
            body + '</div>';
        wrap.id = id;
        function close() {
            document.removeEventListener('keydown', onKey);
            wrap.remove();
            if (typeof onClose === 'function') onClose();
        }
        function onKey(e) { if (e.key === 'Escape') close(); }
        wrap.querySelector('[data-modal-close]').addEventListener('click', close);
        wrap.addEventListener('click', function (e) { if (e.target === wrap) close(); });
        document.addEventListener('keydown', onKey);
        wrap.querySelectorAll('[data-copy-target]').forEach(function (b) {
            b.addEventListener('click', function () {
                var input = document.getElementById(b.getAttribute('data-copy-target'));
                if (input) window.copyText(input.value, b, input);
            });
        });
        document.body.appendChild(wrap);
        var first = wrap.querySelector('input[readonly]');
        if (first) { first.focus(); first.select(); }
    }

    function _copyRow(inputId, value) {
        return '<div class="ajax-copy-row">' +
            '<input id="' + inputId + '" class="form-control" type="text" value="' + _esc(value) + '" readonly onclick="this.select()">' +
            '<button type="button" class="btn btn-primary" data-copy-target="' + inputId + '">Copy</button></div>';
    }

    function _esc(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

})();
