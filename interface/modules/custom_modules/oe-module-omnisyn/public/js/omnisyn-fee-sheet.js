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
            if (!result.ok || typeof result.body.html !== 'string') {
                return failOpen();
            }
            statusEl.innerHTML = result.body.html;
            return result.body;
        }, failOpen);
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

    function onSaveClick(event) {
        var button = event.target.closest ? event.target.closest('button[name]') : null;
        if (!button || !form.contains(button) || SAVE_BUTTONS.indexOf(button.name) === -1) {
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
            if (!result.ok || typeof result.body.html !== 'string') {
                return;
            }
            if (into) {
                into.innerHTML = result.body.html;
            } else {
                statusEl.innerHTML = result.body.html;
            }
        }, function () {});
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
            if (!result.ok || result.body.state !== 'init' || typeof result.body.html !== 'string') {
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
            document.addEventListener('click', onSaveClick, true);
        }, function () {});
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
