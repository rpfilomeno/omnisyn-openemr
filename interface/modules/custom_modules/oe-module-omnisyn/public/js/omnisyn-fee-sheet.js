/**
 * OmniSyn fee sheet hook. DOM work only: it posts the form's bill lines to the module
 * endpoint and shows the HTML fragment it gets back. It does no arithmetic and decides
 * nothing: it reads the two booleans `blocks` and `needs_confirm` produced by the server.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    var SAVE_BUTTONS = ['bn_save', 'bn_save_close', 'bn_save_stay'];
    var REQUEST_TIMEOUT_MS = 15000;
    var currentScript = document.currentScript;
    var base = currentScript ? currentScript.src.replace(/js\/omnisyn-fee-sheet\.js(\?.*)?$/, '') : '';
    var form = null;
    var statusEl = null;
    var toolbarEl = null;
    var pendingButton = null;
    var busy = false;
    var ready = false;
    var NOT_CHECKED_TEXT = 'OmniSyn: not checked';

    function csrfToken() {
        var field = form.querySelector('input[name="csrf_token_form"]');
        return field ? field.value : '';
    }

    function buildData(action) {
        var data = new FormData();
        data.append('csrf_token_form', csrfToken());
        data.append('action', action);
        data.append('source', 'post');
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || el.name.indexOf('bill[') !== 0 || el.disabled) {
                return;
            }
            if ((el.type === 'checkbox' || el.type === 'radio') && !el.checked) {
                return;
            }
            data.append(el.name, el.value);
        });
        if (toolbarEl) {
            data.append('omnisyn_claim_type', toolbarEl.querySelector('.omnisyn-claim-type').value);
            data.append('omnisyn_care_setting', toolbarEl.querySelector('.omnisyn-care-setting').value);
            data.append('omnisyn_gross_sgd', toolbarEl.querySelector('.omnisyn-gross').value);
        }
        return data;
    }

    function post(endpoint, data) {
        var controller = new AbortController();
        var timer = window.setTimeout(function () { controller.abort(); }, REQUEST_TIMEOUT_MS);
        return fetch(base + endpoint, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            signal: controller.signal
        }).then(function (response) {
            window.clearTimeout(timer);
            return response.json().then(function (body) {
                return { ok: response.ok, body: body };
            });
        });
    }

    function failOpen() {
        // The server could not be reached: billing continues and the badge says so.
        var badge = document.createElement('div');
        badge.className = 'omnisyn-panel omnisyn-badge';
        badge.textContent = toolbarEl ? toolbarEl.getAttribute('data-msg-not-checked') : '';
        statusEl.replaceChildren(badge);
        return { blocks: false, needs_confirm: false };
    }

    function runCheck() {
        return post('check.php', buildData('check')).then(function (result) {
            if (!result.ok || !result.body || typeof result.body.html !== 'string') {
                return failOpen();
            }
            statusEl.innerHTML = result.body.html;
            return {
                blocks: result.body.blocks === true,
                needs_confirm: result.body.needs_confirm === true
            };
        }).catch(failOpen);
    }

    function proceed(button) {
        pendingButton = null;
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit(button);
            return;
        }
        var mirror = document.createElement('input');
        mirror.type = 'hidden';
        mirror.name = button.name;
        mirror.value = button.value;
        form.appendChild(mirror);
        form.submit();
    }

    function showNotChecked() {
        // Save went ahead without a check because the toolbar never came up: say so visibly.
        var host = statusEl;
        if (!host) {
            host = document.createElement('div');
            host.id = 'omnisyn-status';
            var anchor = form.querySelector('button[name="bn_save"]');
            var container = anchor ? (anchor.closest('.form-group') || anchor.parentNode) : null;
            if (container && container.parentNode) {
                container.parentNode.insertBefore(host, container);
            } else {
                form.insertBefore(host, form.firstChild);
            }
            statusEl = host;
        }
        var badge = document.createElement('div');
        badge.className = 'omnisyn-panel omnisyn-badge';
        var label = document.createElement('span');
        label.className = 'badge badge-warning';
        label.textContent = toolbarEl && toolbarEl.getAttribute('data-msg-not-checked')
            ? toolbarEl.getAttribute('data-msg-not-checked')
            : NOT_CHECKED_TEXT;
        badge.appendChild(label);
        host.replaceChildren(badge);
    }

    function onSaveClick(event) {
        var target = event.target;
        var button = target && target.closest ? target.closest('button[name]') : null;
        var feeSheet = document.getElementById('fee_sheet_form');
        if (!button || !feeSheet || !feeSheet.contains(button) || SAVE_BUTTONS.indexOf(button.name) === -1) {
            return;
        }
        form = feeSheet;
        if (!ready) {
            // Fail open: init has not finished or failed. Save proceeds untouched, with a visible badge.
            showNotChecked();
            return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        if (busy) {
            return;
        }
        busy = true;
        runCheck().then(function (result) {
            busy = false;
            if (result.blocks) {
                return;
            }
            if (result.needs_confirm) {
                pendingButton = button;
                return;
            }
            proceed(button);
        }).catch(function () {
            busy = false;
        });
    }

    function onStatusClick(event) {
        var target = event.target;
        if (target.classList.contains('omnisyn-go-back')) {
            statusEl.replaceChildren();
            pendingButton = null;
        } else if (target.classList.contains('omnisyn-continue') && pendingButton) {
            proceed(pendingButton);
        } else if (target.classList.contains('omnisyn-refresh-claim')) {
            refresh('claim', target.getAttribute('data-claim-ref'), null);
        } else if (target.classList.contains('omnisyn-refresh-tasks')) {
            refresh('tasks', target.getAttribute('data-claim-ref'), target.parentNode.querySelector('.omnisyn-tasks'));
        }
    }

    function refresh(action, claimRef, into) {
        var data = new FormData();
        data.append('csrf_token_form', csrfToken());
        data.append('action', action);
        data.append('claim_ref', claimRef);
        post('tasks.php', data).then(function (result) {
            if (!result.ok || !result.body || typeof result.body.html !== 'string') {
                return;
            }
            if (into) {
                into.innerHTML = result.body.html;
            } else {
                statusEl.innerHTML = result.body.html;
            }
        }).catch(function () {});
    }

    function onStatusChange(event) {
        if (event.target.classList.contains('omnisyn-confirm')) {
            var button = statusEl.querySelector('.omnisyn-continue');
            if (button) {
                button.disabled = !event.target.checked;
            }
        }
    }

    function init() {
        form = document.getElementById('fee_sheet_form');
        var anchor = form ? form.querySelector('button[name="bn_save"]') : null;
        if (!anchor) {
            return;
        }
        var data = new FormData();
        data.append('csrf_token_form', csrfToken());
        data.append('action', 'init');
        post('check.php', data).then(function (result) {
            if (!result.ok || !result.body || result.body.state !== 'init' || typeof result.body.html !== 'string') {
                return;
            }
            var container = anchor.closest('.form-group') || anchor.parentNode;
            container.insertAdjacentHTML('beforebegin', result.body.html);
            toolbarEl = document.getElementById('omnisyn-toolbar');
            statusEl = document.getElementById('omnisyn-status');
            toolbarEl.querySelector('.omnisyn-check-button').addEventListener('click', function () {
                runCheck();
            });
            statusEl.addEventListener('click', onStatusClick);
            statusEl.addEventListener('change', onStatusChange);
            ready = true;
        }).catch(function () {});
    }

    // Registered synchronously so a Save pressed before init completes, or after it failed, is seen.
    document.addEventListener('click', onSaveClick, true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
