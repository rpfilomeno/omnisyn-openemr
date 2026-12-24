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
    // Plain requests (init, refresh) make at most one outgoing call on the server.
    var REQUEST_TIMEOUT_MS = 15000;
    // The hidden printout frame is removed after printing; this timer removes it if no afterprint event comes.
    var PRINT_FRAME_TIMEOUT_MS = 120000;
    // Used only until init tells the real value, which the server derives from its own check budget.
    var DEFAULT_CHECK_TIMEOUT_MS = 30000;
    var MARKER_PREFIX = 'omnisyn.notchecked.';
    var DEMO_PREFIX = 'omnisyn.demoscenario.';
    // Fallback carrier across the reload when sessionStorage is blocked: window.name survives a same-tab reload.
    var DEMO_NAME_PREFIX = 'omnisyn.demoscenario:';
    // A pending scenario older than this is a leftover of a submit that never reloaded the page: ignore it.
    var DEMO_FLAG_TTL_MS = 30000;
    // Safety net for a submit that never navigates (blocked, aborted). It is long on purpose: a slow server
    // response must not lose the fill. A navigation that does commit refreshes the flag on pagehide instead.
    var DEMO_CLEANUP_MS = 120000;
    // The toolbar lock (and the busy text) is released much sooner than the flag is dropped. Trade-off: a failed
    // navigation (network error) must not leave Check and the dropdown dead for two minutes, while a very slow
    // submit may still commit after the lock is gone; its pending flag lives until DEMO_CLEANUP_MS, so the
    // reloaded page still fills. The cost is a short window where the clerk could act on the old page.
    var LOCK_RELEASE_MS = 30000;
    var REASON_PATTERN = /^[A-Z0-9_]{1,32}$/;
    var currentScript = document.currentScript;
    var base = currentScript ? currentScript.src.replace(/js\/omnisyn-fee-sheet\.js(\?.*)?$/, '') : '';
    var form = null;
    var statusEl = null;
    var toolbarEl = null;
    var pendingButton = null;
    var busy = false;
    var ready = false;
    // True when the server said the module is not active for this user or page: stay silent.
    var inactive = false;
    var INACTIVE_STATES = ['setup', 'forbidden', 'disabled', 'unavailable'];
    var checkTimeoutMs = DEFAULT_CHECK_TIMEOUT_MS;
    var encounterKey = '';
    var NOT_CHECKED_TEXT = 'OmniSyn: not checked';
    var NEED_GROSS_TEXT = 'Enter the gross amount';
    var SCENARIO_BUSY_TEXT = 'Adding scenario lines...';
    // True from a confirmed scenario change until the page is ready again (after the reload, or at once when no
    // reload is needed). Check, Save and the dropdown are locked meanwhile: an action on the old page would be
    // lost to the reload or would race the scenario submit.
    var scenarioBusy = false;
    var busyEl = null;
    // Bumped by every confirmed scenario change and by Go back: a check that started under an older value is stale.
    var checkGeneration = 0;
    var checkController = null;

    function csrfToken() {
        var field = form.querySelector('input[name="csrf_token_form"]');
        return field ? field.value : '';
    }

    // Pass-through inputs: a hidden group is disabled, so it is skipped here and nothing stale is posted.
    function appendClerkFields(data) {
        Array.prototype.forEach.call(toolbarEl.querySelectorAll('[data-omnisyn-key]'), function (el) {
            if (el.disabled) {
                return;
            }
            data.append('omnisyn_extra[' + el.getAttribute('data-omnisyn-key') + ']', el.value);
        });
        var rows = toolbarEl.querySelectorAll('.omnisyn-line-rows .omnisyn-line-row');
        Array.prototype.forEach.call(rows, function (row, index) {
            Array.prototype.forEach.call(row.querySelectorAll('[data-omnisyn-line]'), function (el) {
                if (el.disabled) {
                    return;
                }
                data.append('omnisyn_lines[' + index + '][' + el.getAttribute('data-omnisyn-line') + ']', el.value);
            });
        });
    }

    // Shows the groups for the selected claim type. DOM only: the server decides what is valid.
    function syncGroups() {
        var selected = toolbarEl.querySelector('.omnisyn-claim-type').value;
        Array.prototype.forEach.call(toolbarEl.querySelectorAll('.omnisyn-group'), function (group) {
            var types = (group.getAttribute('data-claim-types') || '').split(' ').filter(Boolean);
            var show = types.length === 0 || (selected !== '' && types.indexOf(selected) !== -1);
            group.hidden = !show;
            Array.prototype.forEach.call(group.querySelectorAll('input, select, button'), function (el) {
                el.disabled = !show;
            });
        });
    }

    function renumberLines() {
        var rows = toolbarEl.querySelectorAll('.omnisyn-line-rows .omnisyn-line-row');
        Array.prototype.forEach.call(rows, function (row, index) {
            Array.prototype.forEach.call(row.querySelectorAll('[id^="omnisyn-line-"]'), function (el) {
                el.id = el.id.replace(/^omnisyn-line-[0-9N]+-/, 'omnisyn-line-' + index + '-');
            });
            Array.prototype.forEach.call(row.querySelectorAll('label[for^="omnisyn-line-"]'), function (label) {
                label.htmlFor = label.htmlFor.replace(/^omnisyn-line-[0-9N]+-/, 'omnisyn-line-' + index + '-');
            });
        });
    }

    function addLine() {
        var template = toolbarEl.querySelector('.omnisyn-line-template');
        var host = toolbarEl.querySelector('.omnisyn-line-rows');
        if (!template || !host) {
            return;
        }
        host.appendChild(template.content.cloneNode(true));
        renumberLines();
    }

    function wireClerkFields() {
        var claimType = toolbarEl.querySelector('.omnisyn-claim-type');
        claimType.addEventListener('change', syncGroups);
        var add = toolbarEl.querySelector('.omnisyn-add-line');
        if (add) {
            add.addEventListener('click', addLine);
        }
        var rows = toolbarEl.querySelector('.omnisyn-line-rows');
        if (rows) {
            rows.addEventListener('click', function (event) {
                var button = event.target.closest ? event.target.closest('.omnisyn-remove-line') : null;
                if (button) {
                    button.closest('.omnisyn-line-row').remove();
                    renumberLines();
                }
            });
        }
        syncGroups();
    }

    // Demo scenario dropdown. The browser only fills fields and asks the core fee sheet to add code lines: the
    // lines, descriptions and fees come from the core code lists, and the server decides what is valid.
    function demoSelect() {
        return toolbarEl ? toolbarEl.querySelector('.omnisyn-demo-scenario') : null;
    }

    function parseFill(option) {
        try {
            var fill = JSON.parse(option.getAttribute('data-fill') || '');
            return fill && typeof fill === 'object' && Array.isArray(fill.codes) ? fill : null;
        } catch {
            return null;
        }
    }

    // Identifies the frame that wrote a flag. The encounter key is an opaque server reference that only the init
    // response reveals, so a frame whose init fails cannot derive it; its own URL is known from the start.
    // Trade-off: two frames on the identical URL both drop the flag, which fails safe (no fill, never a wrong one).
    function frameScope() {
        try {
            return window.location.href.split('#')[0];
        } catch {
            return '';
        }
    }

    // Returns true when the flag was stored. Pure with respect to the module state: key and clock come in.
    function writeDemoFlag(key, id, now, scope) {
        if (!key) {
            return false;
        }
        try {
            var payload = { id: id, ts: now };
            if (typeof scope === 'string' && scope !== '') {
                payload.u = scope;
            }
            window.sessionStorage.setItem(DEMO_PREFIX + key, JSON.stringify(payload));
            return true;
        } catch {
            return false;
        }
    }

    function nameTag(key) {
        return DEMO_NAME_PREFIX + key + '|';
    }

    // Splits a window.name carrying our payload into {payload, prev}; null when the name is not ours for this key.
    function parseNameFlag(key, name) {
        if (!key || typeof name !== 'string' || name.indexOf(nameTag(key)) !== 0) {
            return null;
        }
        try {
            var carrier = JSON.parse(name.slice(nameTag(key).length));
            if (!carrier || typeof carrier !== 'object') {
                return { payload: null, prev: '' };
            }
            return { payload: carrier.p, prev: typeof carrier.prev === 'string' ? carrier.prev : '' };
        } catch {
            return { payload: null, prev: '' };
        }
    }

    // Same {id, ts} payload as the sessionStorage flag, kept in window.name. The window's previous name is
    // carried along and restored when the flag is read, so an unrelated window.name is never lost.
    function writeDemoFlagFallback(key, id, now) {
        if (!key) {
            return false;
        }
        try {
            var current = window.name;
            var own = parseNameFlag(key, current);
            var prev = own ? own.prev : (typeof current === 'string' ? current : '');
            if (typeof current === 'string' && current.indexOf(DEMO_NAME_PREFIX) === 0 && !own) {
                // A leftover of another encounter's flag: it is ours to drop, it is not an unrelated name.
                prev = '';
            }
            window.name = nameTag(key) + JSON.stringify({ p: { id: id, ts: now }, prev: prev });
            return window.name.indexOf(nameTag(key)) === 0;
        } catch {
            return false;
        }
    }

    // Drops the pending entries written by this frame (same scope), leaving every other frame's entry alone.
    // Called when init fails or the module is inactive: nothing will consume them, and a reload within the TTL
    // that then succeeds must not fill without a dropdown change.
    function dropFrameDemoFlags(scope) {
        if (typeof scope !== 'string' || scope === '') {
            return;
        }
        try {
            var names = [];
            for (var i = 0; i < window.sessionStorage.length; i++) {
                var name = window.sessionStorage.key(i);
                if (name && name.indexOf(DEMO_PREFIX) === 0) {
                    names.push(name);
                }
            }
            names.forEach(function (name) {
                try {
                    var flag = JSON.parse(window.sessionStorage.getItem(name) || 'null');
                    if (flag && typeof flag === 'object' && flag.u === scope) {
                        window.sessionStorage.removeItem(name);
                    }
                } catch {
                    // Unparseable entries are pruned by the peek at load.
                }
            });
        } catch {
            // Storage unavailable: nothing to drop.
        }
    }

    // Read once: the previous window.name is put back whether or not the payload is usable.
    function readDemoFlagFallback(key, now) {
        var own = key ? parseNameFlag(key, window.name) : null;
        if (!own) {
            return '';
        }
        try {
            window.name = own.prev;
        } catch {
            return '';
        }
        var flag = own.payload;
        if (!flag || typeof flag.id !== 'string' || typeof flag.ts !== 'number') {
            return '';
        }
        var age = now - flag.ts;
        return age >= 0 && age <= DEMO_FLAG_TTL_MS ? flag.id : '';
    }

    // True when a choice can be carried across a reload by either mechanism (probed without leaving traces).
    function canStoreDemoFlag(key) {
        if (!key) {
            return false;
        }
        try {
            var probe = DEMO_PREFIX + 'probe';
            window.sessionStorage.setItem(probe, '1');
            window.sessionStorage.removeItem(probe);
            return true;
        } catch {
            // Fall through to window.name.
        }
        try {
            var name = window.name;
            window.name = name;
            return window.name === name;
        } catch {
            return false;
        }
    }

    function removeDemoFlag(key) {
        if (!key) {
            return;
        }
        try {
            window.sessionStorage.removeItem(DEMO_PREFIX + key);
        } catch {
            // Nothing to remove when storage is unavailable.
        }
        var own = parseNameFlag(key, window.name);
        if (own) {
            try {
                window.name = own.prev;
            } catch {
                // window.name cannot be written: nothing more to clean.
            }
        }
    }

    // Read once and removed, so a later reload never fills the toolbar again. A flag without a
    // timestamp, from the future or older than the TTL is discarded.
    function readDemoFlag(key, now) {
        if (!key) {
            return '';
        }
        try {
            var raw = window.sessionStorage.getItem(DEMO_PREFIX + key);
            window.sessionStorage.removeItem(DEMO_PREFIX + key);
            var flag = raw ? JSON.parse(raw) : null;
            if (!flag || typeof flag.id !== 'string' || typeof flag.ts !== 'number') {
                return '';
            }
            var age = now - flag.ts;
            return age >= 0 && age <= DEMO_FLAG_TTL_MS ? flag.id : '';
        } catch {
            return '';
        }
    }

    // Reads a flag without consuming it. sessionStorage is shared by every same-origin frame of the tab, so
    // another encounter's flag must survive this frame's load; it is removed only by its own encounter's
    // readDemoFlag. Only entries already past the TTL, or unparseable, are pruned here.
    function peekDemoFlag(key, now) {
        var storageKey = DEMO_PREFIX + key;
        var prune = function () {
            try {
                window.sessionStorage.removeItem(storageKey);
            } catch {
                // Storage unavailable: nothing to prune.
            }
        };
        try {
            var raw = window.sessionStorage.getItem(storageKey);
            var flag = null;
            if (raw) {
                try {
                    flag = JSON.parse(raw);
                } catch {
                    prune();
                    return '';
                }
            }
            if (!flag || typeof flag.id !== 'string' || typeof flag.ts !== 'number') {
                prune();
                return '';
            }
            var age = now - flag.ts;
            if (age > DEMO_FLAG_TTL_MS) {
                prune();
                return '';
            }
            return age >= 0 ? flag.id : '';
        } catch {
            return '';
        }
    }

    function clearLineRows() {
        var host = toolbarEl.querySelector('.omnisyn-line-rows');
        if (host) {
            host.replaceChildren();
        }
    }

    function clearToolbarInputs() {
        toolbarEl.querySelector('.omnisyn-claim-type').value = '';
        toolbarEl.querySelector('.omnisyn-care-setting').value = '';
        toolbarEl.querySelector('.omnisyn-gross').value = '';
        Array.prototype.forEach.call(toolbarEl.querySelectorAll('[data-omnisyn-key]'), function (el) {
            el.value = '';
        });
        clearLineRows();
        syncGroups();
    }

    function applyFill(fill) {
        clearToolbarInputs();
        var claimType = toolbarEl.querySelector('.omnisyn-claim-type');
        claimType.value = typeof fill.claimType === 'string' ? fill.claimType : '';
        // The same handler a clerk's change runs, so the right groups are enabled before the values go in.
        syncGroups();
        toolbarEl.querySelector('.omnisyn-care-setting').value = typeof fill.careSetting === 'string' ? fill.careSetting : '';
        toolbarEl.querySelector('.omnisyn-gross').value = typeof fill.gross === 'string' ? fill.gross : '';
        var extra = fill.extra && typeof fill.extra === 'object' ? fill.extra : {};
        Array.prototype.forEach.call(toolbarEl.querySelectorAll('[data-omnisyn-key]'), function (el) {
            var value = extra[el.getAttribute('data-omnisyn-key')];
            el.value = typeof value === 'string' ? value : '';
        });
        var lines = Array.isArray(fill.lines) ? fill.lines : [];
        lines.forEach(function (line, index) {
            addLine();
            var row = toolbarEl.querySelectorAll('.omnisyn-line-rows .omnisyn-line-row')[index];
            Array.prototype.forEach.call(row.querySelectorAll('[data-omnisyn-line]'), function (el) {
                var value = line[el.getAttribute('data-omnisyn-line')];
                el.value = typeof value === 'string' ? value : '';
            });
        });
        syncGroups();
        selectDemoProvider(fill.provider);
    }

    // Best effort: only when no rendering provider is chosen and one option has exactly the demo provider's name.
    function selectDemoProvider(name) {
        var select = form ? form.elements.ProviderID : null;
        if (!select || select.value || typeof name !== 'string' || name === '' || !select.options) {
            return;
        }
        for (var i = 0; i < select.options.length; i++) {
            if (select.options[i].text.trim() === name) {
                select.value = select.options[i].value;
                return;
            }
        }
    }

    // The core fee sheet reads the lines to add from a hidden field, as "TYPE|code|" items joined by "~".
    function missingCodes(fill, feeForm) {
        var present = {};
        Array.prototype.forEach.call(feeForm.elements, function (el) {
            var match = el.name ? /^bill\[(\d+)\]\[code\]$/.exec(el.name) : null;
            var type = match ? feeForm.elements['bill[' + match[1] + '][code_type]'] : null;
            if (match && type) {
                present[type.value + '|' + el.value] = true;
            }
        });
        return fill.codes.filter(function (item) {
            return typeof item.type === 'string' && typeof item.code === 'string'
                && !present[item.type + '|' + item.code];
        });
    }

    // The core form adds a diagnosis line from "TYPE|code|" without a description (it looks one up only in the
    // codes table). The fill carries the stored description; it is written as text into an empty description cell
    // (the third cell of the line's first table row) of the row with the same type and code. A cell that already
    // has text, rows of other codes and a row or cell that is missing are left alone. Display only: no input is
    // created, so nothing is posted and Save is unchanged.
    function fillDescriptions(fill, feeForm) {
        if (!feeForm || !Array.isArray(fill.codes)) {
            return;
        }
        var wanted = {};
        fill.codes.forEach(function (item) {
            if (item && typeof item.type === 'string' && typeof item.code === 'string'
                && typeof item.description === 'string' && item.description !== '') {
                wanted[item.type + '|' + item.code] = item.description;
            }
        });
        Array.prototype.forEach.call(feeForm.elements, function (el) {
            var match = el.name ? /^bill\[(\d+)\]\[code\]$/.exec(el.name) : null;
            var type = match ? feeForm.elements['bill[' + match[1] + '][code_type]'] : null;
            if (!match || !type || !el.closest) {
                return;
            }
            var text = wanted[type.value + '|' + el.value];
            var row = text ? el.closest('tr') : null;
            var cell = row && row.cells ? row.cells[2] : null;
            if (cell && cell.textContent.trim() === '') {
                cell.textContent = text;
            }
        });
    }

    function currentStatusEl() {
        return statusEl || document.getElementById('omnisyn-status');
    }

    // Marks every billing row that is not one of the scenario's codes for deletion and unticks the ones that are.
    // ICD rows and manually added lines are ticked too on purpose: the scenario is meant to reproduce one exact
    // claim, and a leftover row of any type would change what the check sees. The confirm text tells the clerk
    // that saved lines are removed on Save. This is only offered for seeded synthetic demo patients.
    // Saved rows are only ticked: they are deleted when the clerk presses Save. An unsaved row (the core fee sheet
    // writes no bill[n][id] field for it) is not in the database, so it is removed from the page at once, with its
    // inputs, and nothing of it is posted. Rows without a Delete box (billed) are left alone.
    function markOtherLines(fill, feeForm) {
        var wanted = {};
        fill.codes.forEach(function (item) {
            if (typeof item.type === 'string' && typeof item.code === 'string') {
                wanted[item.type + '|' + item.code] = true;
            }
        });
        var unsaved = [];
        Array.prototype.forEach.call(feeForm.elements, function (el) {
            var match = el.name ? /^bill\[(\d+)\]\[code\]$/.exec(el.name) : null;
            var type = match ? feeForm.elements['bill[' + match[1] + '][code_type]'] : null;
            var del = match ? feeForm.elements['bill[' + match[1] + '][del]'] : null;
            if (!match || !type || !del || del.type !== 'checkbox' || del.disabled) {
                return;
            }
            var shouldDelete = !wanted[type.value + '|' + el.value];
            var id = feeForm.elements['bill[' + match[1] + '][id]'];
            if (shouldDelete && (!id || id.value === '')) {
                unsaved.push(match[1]);
                return;
            }
            if (del.checked === shouldDelete) {
                return;
            }
            del.checked = shouldDelete;
            // The page's own handler draws the strike-through; ticking alone is enough when it is missing.
            if (typeof window.toggleDeleteStrike === 'function') {
                window.toggleDeleteStrike(del);
            }
        });
        // After the pass: feeForm.elements is live. A line can span several table rows (the NDC row).
        unsaved.forEach(function (lino) {
            var prefix = 'bill[' + lino + '][';
            var rows = [];
            Array.prototype.forEach.call(feeForm.elements, function (el) {
                var row = el.name && el.name.indexOf(prefix) === 0 && el.closest ? el.closest('tr') : null;
                if (row && rows.indexOf(row) === -1) {
                    rows.push(row);
                }
            });
            rows.forEach(function (row) {
                row.remove();
            });
        });
    }

    function acquireScenarioLock() {
        scenarioBusy = true;
        checkGeneration++;
        if (checkController) {
            checkController.abort();
            checkController = null;
        }
        pendingButton = null;
        clearMarker();
        var select = demoSelect();
        if (select) {
            select.disabled = true;
        }
        var button = toolbarEl ? toolbarEl.querySelector('.omnisyn-check-button') : null;
        if (button) {
            button.disabled = true;
        }
        if (toolbarEl) {
            toolbarEl.setAttribute('aria-busy', 'true');
        }
        var host = currentStatusEl();
        if (host) {
            busyEl = document.createElement('span');
            busyEl.className = 'omnisyn-scenario-busy';
            busyEl.textContent = toolbarEl && toolbarEl.getAttribute('data-msg-scenario-busy')
                ? toolbarEl.getAttribute('data-msg-scenario-busy')
                : SCENARIO_BUSY_TEXT;
            host.replaceChildren(busyEl);
        }
    }

    function releaseScenarioLock() {
        scenarioBusy = false;
        var select = demoSelect();
        if (select) {
            select.disabled = false;
            // The attempt ended without a navigation: back to the placeholder so the same scenario can be chosen again.
            select.value = '';
        }
        var button = toolbarEl ? toolbarEl.querySelector('.omnisyn-check-button') : null;
        if (button) {
            button.disabled = false;
        }
        if (toolbarEl) {
            toolbarEl.removeAttribute('aria-busy');
        }
        if (busyEl) {
            if (busyEl.parentNode) {
                busyEl.parentNode.removeChild(busyEl);
            }
            busyEl = null;
        }
    }

    function onDemoChange() {
        var select = demoSelect();
        var option = select.options[select.selectedIndex];
        if (!option || !option.value) {
            // The placeholder clears the toolbar only: billing lines are never removed.
            clearToolbarInputs();
            return;
        }
        var fill = parseFill(option);
        var newcodes = form ? form.elements.newcodes : null;
        if (!fill || !newcodes) {
            select.value = '';
            return;
        }
        var missing = missingCodes(fill, form);
        var persistable = missing.length === 0 || canStoreDemoFlag(encounterKey);
        var message = select.getAttribute('data-msg-confirm') || '';
        if (missing.length === 0) {
            message = select.getAttribute('data-msg-confirm-fill') || '';
        } else if (!persistable) {
            // The fill cannot survive the reload that adds the lines: say so before the clerk confirms.
            message = select.getAttribute('data-msg-confirm-nostore') || message;
        }
        if (!window.confirm(message)) {
            select.value = '';
            return;
        }
        acquireScenarioLock();
        try {
            startScenario(fill, missing, select, newcodes);
        } catch (error) {
            cancelDemoCleanup();
            releaseScenarioLock();
            throw error;
        }
    }

    // Sets the price input of the line with the same type and code to the fee the scenario carries, so the saved
    // line fee (core stores price x units, units 1) is the amount the scenario claims. An earlier price of the same
    // code is overwritten. Left alone: a code whose fee is empty, a code with no line, a missing price input and
    // the hidden placeholder core posts for a user without price rights. Nothing here is sent to OmniSyn.
    function fillFees(fill, feeForm) {
        if (!feeForm || !Array.isArray(fill.codes)) {
            return;
        }
        var wanted = {};
        fill.codes.forEach(function (item) {
            if (item && typeof item.type === 'string' && typeof item.code === 'string'
                && typeof item.fee === 'string' && item.fee !== '') {
                wanted[item.type + '|' + item.code] = item.fee;
            }
        });
        Array.prototype.forEach.call(feeForm.elements, function (el) {
            var match = el.name ? /^bill\[(\d+)\]\[code\]$/.exec(el.name) : null;
            var type = match ? feeForm.elements['bill[' + match[1] + '][code_type]'] : null;
            if (!match || !type) {
                return;
            }
            var fee = wanted[type.value + '|' + el.value];
            var price = fee ? feeForm.elements['bill[' + match[1] + '][price]'] : null;
            if (!price || price.type === 'hidden') {
                return;
            }
            var cell = price.closest ? price.closest('td') : null;
            if (cell && cell.style && cell.style.display === 'none') {
                return;
            }
            price.value = fee;
        });
    }

    function startScenario(fill, missing, select, newcodes) {
        // The ticks go in before any submit so the core re-render keeps them.
        markOtherLines(fill, form);
        if (missing.length === 0) {
            applyFill(fill);
            fillDescriptions(fill, form);
            fillFees(fill, form);
            select.value = '';
            releaseScenarioLock();
            return;
        }
        // Nothing is filled before the reload: a fill made now would be discarded by it. When no carrier works
        // the clerk was warned in the confirm text and selects the scenario again afterwards.
        var scope = frameScope();
        function storeFlag(at) {
            if (!writeDemoFlag(encounterKey, fill.id, at, scope)) {
                writeDemoFlagFallback(encounterKey, fill.id, at);
            }
        }
        storeFlag(Date.now());
        if (window.top && typeof window.top.restoreSession === 'function') {
            window.top.restoreSession();
        }
        newcodes.value = missing.map(function (item) {
            return item.type + '|' + item.code + '|';
        }).join('~');
        // One cleanup handle for the whole page: arming a new one cancels the previous timer and listeners, so a
        // stale attempt can never delete a later attempt's flag. The timer only cleans up a submit that never
        // navigates, so a later load does not fill the toolbar without a dropdown change. It is long so a slow
        // response does not lose the fill. pagehide of the submit's own navigation (the handle is marked
        // `submitted` just before form.submit(), and the page is not entering the bfcache) refreshes the flag's
        // timestamp: the 30 s TTL then only has to cover the page load. A page restored from the bfcache will
        // not reload, so pageshow(persisted) removes the pending flag. beforeunload is deliberately not used:
        // it also fires when the clerk declines a "leave page?" prompt.
        var key = encounterKey;
        cancelDemoCleanup();
        var handle = {
            timer: 0,
            lockTimer: 0,
            submitted: false,
            onPageHide: function (event) {
                if (!handle.submitted || (event && event.persisted)) {
                    return;
                }
                cancelDemoCleanup();
                storeFlag(Date.now());
            },
            onPageShow: function (event) {
                if (!event || !event.persisted) {
                    return;
                }
                cancelDemoCleanup();
                dropFrameDemoFlags(scope);
                removeDemoFlag(key);
                releaseScenarioLock();
            }
        };
        handle.lockTimer = window.setTimeout(function () {
            releaseScenarioLock();
        }, LOCK_RELEASE_MS);
        handle.timer = window.setTimeout(function () {
            cancelDemoCleanup();
            removeDemoFlag(key);
            releaseScenarioLock();
        }, DEMO_CLEANUP_MS);
        demoCleanup = handle;
        window.addEventListener('pagehide', handle.onPageHide);
        window.addEventListener('pageshow', handle.onPageShow);
        try {
            handle.submitted = true;
            form.submit();
        } catch (error) {
            cancelDemoCleanup();
            removeDemoFlag(key);
            throw error;
        }
    }

    // The single pending-cleanup handle of this page (null when none is armed).
    var demoCleanup = null;

    function cancelDemoCleanup() {
        var handle = demoCleanup;
        if (!handle) {
            return;
        }
        demoCleanup = null;
        handle.submitted = false;
        window.clearTimeout(handle.timer);
        window.clearTimeout(handle.lockTimer);
        window.removeEventListener('pagehide', handle.onPageHide);
        window.removeEventListener('pageshow', handle.onPageShow);
    }

    // Scenario ids read at script load, by encounter key (sessionStorage entries are only peeked, window.name
    // is consumed). window.name is readable across origins, so
    // the carrier holds only a scenario id plus the previous tab name, and the id is validated against the
    // rendered options before it is used. Consuming it here restores window.name before init runs, and a
    // pending id is simply dropped when init fails or the module is inactive.
    var pendingDemo = {};

    function consumePendingDemo(now) {
        var found = {};
        try {
            var keys = [];
            for (var i = 0; i < window.sessionStorage.length; i++) {
                var name = window.sessionStorage.key(i);
                if (name && name.indexOf(DEMO_PREFIX) === 0) {
                    keys.push(name.slice(DEMO_PREFIX.length));
                }
            }
            keys.forEach(function (key) {
                var stored = peekDemoFlag(key, now);
                if (stored) {
                    found[key] = stored;
                }
            });
        } catch {
            // sessionStorage is unavailable: only window.name can carry the choice.
        }
        var current = window.name;
        if (typeof current === 'string' && current.indexOf(DEMO_NAME_PREFIX) === 0) {
            var end = current.indexOf('|');
            var nameKey = end === -1 ? '' : current.slice(DEMO_NAME_PREFIX.length, end);
            if (/^[A-Za-z0-9_-]{1,64}$/.test(nameKey)) {
                var carried = readDemoFlagFallback(nameKey, now);
                if (carried && !found[nameKey]) {
                    found[nameKey] = carried;
                }
            }
        }
        pendingDemo = found;
        return found;
    }

    function applyPendingDemo() {
        var now = Date.now();
        var early = encounterKey && Object.prototype.hasOwnProperty.call(pendingDemo, encounterKey)
            ? pendingDemo[encounterKey]
            : '';
        pendingDemo = {};
        // Always read (and so remove) this encounter's entry: the load-time pass only peeked at it.
        var stored = readDemoFlag(encounterKey, now);
        var id = early || stored;
        var nameId = readDemoFlagFallback(encounterKey, now);
        id = id || nameId;
        var select = demoSelect();
        if (!id || !select) {
            return;
        }
        Array.prototype.forEach.call(select.options, function (option) {
            var fill = option.value === id ? parseFill(option) : null;
            if (fill) {
                applyFill(fill);
                fillDescriptions(fill, form);
                fillFees(fill, form);
            }
        });
    }

    function wireDemoScenario() {
        var select = demoSelect();
        if (select) {
            select.addEventListener('change', onDemoChange);
        }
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
            appendClerkFields(data);
        }
        return data;
    }

    function post(endpoint, data, timeoutMs, controller) {
        controller = controller || new AbortController();
        var timer = window.setTimeout(function () { controller.abort(); }, timeoutMs || REQUEST_TIMEOUT_MS);
        return fetch(base + endpoint, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            signal: controller.signal
        }).then(function (response) {
            window.clearTimeout(timer);
            return response.json().catch(function () {
                return null;
            }).then(function (body) {
                return { ok: response.ok, status: response.status, body: body };
            });
        });
    }

    // The page may reload right after a skipped check, so the "not checked" state is kept for the
    // next load. It holds a status word and a reason code only: no patient data, no tokens.
    function storeMarker(reason) {
        if (!encounterKey) {
            return;
        }
        try {
            window.sessionStorage.setItem(MARKER_PREFIX + encounterKey, JSON.stringify({
                state: 'skipped',
                reason: REASON_PATTERN.test(reason || '') ? reason : ''
            }));
        } catch {
            // Storage may be blocked or full: the badge then simply does not survive a reload.
        }
    }

    function clearMarker() {
        if (!encounterKey) {
            return;
        }
        try {
            window.sessionStorage.removeItem(MARKER_PREFIX + encounterKey);
        } catch {
            // Nothing to clear when storage is unavailable.
        }
    }

    function readMarker() {
        if (!encounterKey) {
            return null;
        }
        try {
            var raw = window.sessionStorage.getItem(MARKER_PREFIX + encounterKey);
            var marker = raw ? JSON.parse(raw) : null;
            if (!marker || marker.state !== 'skipped') {
                return null;
            }
            return { reason: REASON_PATTERN.test(marker.reason || '') ? marker.reason : '' };
        } catch {
            return null;
        }
    }

    function notCheckedText() {
        return toolbarEl && toolbarEl.getAttribute('data-msg-not-checked')
            ? toolbarEl.getAttribute('data-msg-not-checked')
            : NOT_CHECKED_TEXT;
    }

    function renderNotChecked(host, reason) {
        var badge = document.createElement('div');
        badge.className = 'omnisyn-panel border rounded p-2 omnisyn-badge';
        var label = document.createElement('span');
        label.className = 'badge badge-warning';
        label.textContent = notCheckedText();
        badge.appendChild(label);
        if (reason) {
            var code = document.createElement('span');
            code.className = 'omnisyn-skip-reason';
            code.textContent = ' ' + reason;
            badge.appendChild(code);
        }
        host.replaceChildren(badge);
    }

    function needGrossText() {
        return toolbarEl && toolbarEl.getAttribute('data-msg-need-gross')
            ? toolbarEl.getAttribute('data-msg-need-gross')
            : NEED_GROSS_TEXT;
    }

    function grossInput() {
        return toolbarEl ? toolbarEl.querySelector('.omnisyn-gross') : null;
    }

    // The value the next check would post for a pass-through key: a disabled (hidden) field is not posted.
    function postedExtra(key) {
        var el = toolbarEl.querySelector('[data-omnisyn-key="' + key + '"]');
        return el && !el.disabled ? el.value : '';
    }

    // True when the clerk left the gross blank where the engine prices from one. Only blank counts: 0 is an amount.
    // Same order as the server rule (GrossRequirement), which stays the authority: a workplace accident (unless the
    // claim type is WORK_INJURY) and CDMP with a chronicity are routed before oncology and the CDL scheme.
    function grossMissing() {
        var gross = grossInput();
        if (!toolbarEl || !gross || gross.value.trim() !== '') {
            return false;
        }
        var exemptTypes = (toolbarEl.getAttribute('data-gross-exempt-claim-types') || '').split(' ').filter(Boolean);
        var exemptScheme = toolbarEl.getAttribute('data-gross-exempt-scheme') || '';
        var claimType = toolbarEl.querySelector('.omnisyn-claim-type').value;
        var scheme = postedExtra('scheme');
        var exempt = (claimType !== '' && exemptTypes.indexOf(claimType) !== -1) || (exemptScheme !== '' && scheme === exemptScheme);
        if (!exempt) {
            return true;
        }
        if (postedExtra('accident_flag') === 'WORKPLACE' && claimType !== 'WORK_INJURY') {
            return true;
        }
        return scheme === 'CDMP' && postedExtra('cdmp_chronicity') !== '';
    }

    // A local hold ends any check still in flight, like Go back: its late answer must not replace the message.
    function invalidateCheck() {
        checkGeneration++;
        if (checkController) {
            checkController.abort();
            checkController = null;
        }
    }

    function markGrossInvalid() {
        var gross = grossInput();
        if (gross) {
            gross.setAttribute('aria-invalid', 'true');
            gross.focus();
        }
    }

    function renderNeedsGross() {
        var badge = document.createElement('div');
        badge.className = 'omnisyn-panel border rounded p-2 omnisyn-badge omnisyn-state-needs_gross';
        badge.setAttribute('data-omnisyn-state', 'needs_gross');
        var label = document.createElement('span');
        label.className = 'badge badge-warning omnisyn-needs-gross';
        label.setAttribute('role', 'alert');
        label.textContent = needGrossText();
        badge.appendChild(label);
        currentStatusEl().replaceChildren(badge);
        markGrossInvalid();
    }

    function failOpen() {
        // The server could not be reached: billing continues and the badge says so.
        renderNotChecked(statusEl, '');
        storeMarker('');
        return { blocks: false, needs_confirm: false };
    }

    function syncContinue() {
        // Continue only has a meaning while a Save is waiting for the clerk's confirmation.
        var button = statusEl ? statusEl.querySelector('.omnisyn-continue') : null;
        if (button) {
            button.hidden = pendingButton === null;
        }
    }

    // A result that belongs to a scenario change or Go back made after the check started is dropped: nothing is
    // painted or stored, and `stale` tells the caller not to let a waiting Save go on.
    var STALE_RESULT = { blocks: false, needs_confirm: false, stale: true };
    // The clerk has to enter a value first: nothing was checked, nothing failed, so no "not checked" marker either.
    var NEEDS_INPUT_RESULT = { blocks: false, needs_confirm: false, needs_input: true };

    function runCheck() {
        var generation = checkGeneration;
        var controller = new AbortController();
        checkController = controller;
        return post('check.php', buildData('check'), checkTimeoutMs, controller).then(function (result) {
            if (generation !== checkGeneration) {
                return STALE_RESULT;
            }
            if (checkController === controller) {
                checkController = null;
            }
            if (!result.ok || !result.body || typeof result.body.html !== 'string') {
                return failOpen();
            }
            statusEl.innerHTML = result.body.html;
            if (result.body.state === 'needs_gross' || result.body.needs_input === true) {
                markGrossInvalid();
                return NEEDS_INPUT_RESULT;
            }
            if (result.body.state === 'skipped') {
                var reasonEl = statusEl.querySelector('.omnisyn-skip-reason');
                storeMarker(reasonEl ? reasonEl.textContent.trim() : '');
            } else if (result.body.state === 'checked') {
                clearMarker();
            }
            return {
                blocks: result.body.blocks === true,
                needs_confirm: result.body.needs_confirm === true
            };
        }).catch(function () {
            if (generation !== checkGeneration) {
                return STALE_RESULT;
            }
            if (checkController === controller) {
                checkController = null;
            }
            return failOpen();
        });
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
        renderNotChecked(host, '');
        storeMarker('');
    }

    function onSaveClick(event) {
        var target = event.target;
        var button = target && target.closest ? target.closest('button[name]') : null;
        var feeSheet = document.getElementById('fee_sheet_form');
        if (!button || !feeSheet || !feeSheet.contains(button) || SAVE_BUTTONS.indexOf(button.name) === -1) {
            return;
        }
        form = feeSheet;
        if (scenarioBusy) {
            // A Save now would race the scenario's own submit.
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        if (inactive) {
            return;
        }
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
        if (grossMissing()) {
            // Hold the Save like a block, but inline and without a request: the clerk enters the amount and saves again.
            pendingButton = null;
            invalidateCheck();
            renderNeedsGross();
            syncContinue();
            return;
        }
        busy = true;
        runCheck().then(function (result) {
            busy = false;
            if (result.stale || result.blocks || result.needs_input) {
                return;
            }
            if (result.needs_confirm) {
                pendingButton = button;
                syncContinue();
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
            invalidateCheck();
            statusEl.replaceChildren();
            pendingButton = null;
        } else if (target.classList.contains('omnisyn-continue') && pendingButton) {
            if (grossMissing()) {
                // The gross was blanked after the check: it no longer covers what would be saved.
                pendingButton = null;
                invalidateCheck();
                renderNeedsGross();
                return;
            }
            proceed(pendingButton);
        } else if (target.classList.contains('omnisyn-refresh-claim')) {
            refresh('claim', target.getAttribute('data-claim-ref'), null);
        } else if (target.classList.contains('omnisyn-refresh-tasks')) {
            refresh('tasks', target.getAttribute('data-claim-ref'), target.parentNode.querySelector('.omnisyn-tasks'));
        } else if (target.classList.contains('omnisyn-checklist-complete')) {
            markChecklistComplete(target);
        } else if (target.classList.contains('omnisyn-print-estimate')) {
            printEstimate(target);
        }
    }

    // The checklist is a counter aid only. Ticking it changes nothing about Save or the confirm box.
    function syncChecklist(card) {
        var boxes = card.querySelectorAll('.omnisyn-checklist-box');
        var button = card.querySelector('.omnisyn-checklist-complete');
        var allTicked = boxes.length > 0;
        Array.prototype.forEach.call(boxes, function (box) {
            if (!box.checked) {
                allTicked = false;
            }
        });
        if (button) {
            button.disabled = !allTicked;
        }
        if (!allTicked) {
            card.removeAttribute('data-omnisyn-checklist-complete');
            var panel = card.closest('.omnisyn-panel');
            if (panel) {
                panel.removeAttribute('data-omnisyn-checklist-complete');
            }
        }
    }

    function markChecklistComplete(button) {
        if (button.disabled) {
            return;
        }
        var card = button.closest('.omnisyn-checklist-card');
        var panel = button.closest('.omnisyn-panel');
        if (card) {
            card.setAttribute('data-omnisyn-checklist-complete', '1');
        }
        if (panel) {
            panel.setAttribute('data-omnisyn-checklist-complete', '1');
        }
    }

    function showPrintNote(button, text) {
        var area = button.closest('.omnisyn-print-actions, .omnisyn-checklist-card, .omnisyn-panel');
        var note = area ? area.querySelector('.omnisyn-print-status') : null;
        if (note) {
            note.textContent = text;
        }
    }

    // The printout is a standalone document loaded into a hidden same-origin frame, so the patient name is
    // never part of this page. The frame is removed after printing, with a timer as a fallback.
    function printDocument(html) {
        var frame = document.createElement('iframe');
        frame.setAttribute('aria-hidden', 'true');
        frame.style.position = 'fixed';
        frame.style.width = '0';
        frame.style.height = '0';
        frame.style.border = '0';
        var printed = false;
        var timer = null;
        function remove() {
            if (timer !== null) {
                window.clearTimeout(timer);
                timer = null;
            }
            if (frame.parentNode) {
                frame.parentNode.removeChild(frame);
            }
        }
        frame.addEventListener('load', function () {
            if (printed) {
                return;
            }
            printed = true;
            var win = frame.contentWindow;
            if (!win) {
                remove();
                return;
            }
            win.addEventListener('afterprint', remove);
            timer = window.setTimeout(remove, PRINT_FRAME_TIMEOUT_MS);
            win.focus();
            win.print();
        });
        frame.srcdoc = html;
        document.body.appendChild(frame);
    }

    function printEstimate(button) {
        var failed = button.getAttribute('data-omnisyn-print-error') || '';
        var confirmText = button.getAttribute('data-omnisyn-print-confirm') || '';
        function request(requireItems) {
            var data = new FormData();
            data.append('csrf_token_form', csrfToken());
            data.append('action', 'print');
            data.append('claim_ref', button.getAttribute('data-claim-ref') || '');
            var claimType = toolbarEl ? toolbarEl.querySelector('.omnisyn-claim-type') : null;
            if (claimType) {
                data.append('claim_type', claimType.value);
            }
            if (requireItems) {
                data.append('require_items', '1');
            }
            button.disabled = true;
            return post('print.php', data).then(function (result) {
                button.disabled = false;
                return result;
            }, function (error) {
                button.disabled = false;
                throw error;
            });
        }
        function printResult(result) {
            showPrintNote(button, '');
            if (typeof result.body.note === 'string' && result.body.note !== '') {
                showPrintNote(button, result.body.note);
            }
            printDocument(result.body.html);
        }
        showPrintNote(button, '');
        request(confirmText !== '').then(function (result) {
            if (result.ok && result.body && result.body.withheld === true) {
                showPrintNote(button, typeof result.body.note === 'string' ? result.body.note : '');
                if (!window.confirm(confirmText)) {
                    return null;
                }
                return request(false).then(function (second) {
                    if (!second.ok || !second.body || typeof second.body.html !== 'string') {
                        showPrintNote(button, failed);
                        return null;
                    }
                    printResult(second);
                    return null;
                });
            }
            if (!result.ok || !result.body || typeof result.body.html !== 'string') {
                showPrintNote(button, failed);
                return null;
            }
            printResult(result);
            return null;
        }).catch(function () {
            button.disabled = false;
            showPrintNote(button, failed);
        });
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
        if (event.target.classList.contains('omnisyn-checklist-box')) {
            var card = event.target.closest('.omnisyn-checklist-card');
            if (card) {
                syncChecklist(card);
            }
            return;
        }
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
            dropFrameDemoFlags(frameScope());
            return;
        }
        var data = new FormData();
        data.append('csrf_token_form', csrfToken());
        data.append('action', 'init');
        post('check.php', data).then(function (result) {
            var state = result.body && typeof result.body.state === 'string' ? result.body.state : '';
            if (INACTIVE_STATES.indexOf(state) !== -1 && (result.ok || result.status === 403 || result.status === 404)) {
                // Not configured, disabled, refused or no role: no badge and no interception.
                inactive = true;
                dropFrameDemoFlags(frameScope());
                return;
            }
            if (!result.ok || state !== 'init' || typeof result.body.html !== 'string') {
                // 5xx or a malformed answer is a real failure: a Save then shows the "not checked" badge.
                dropFrameDemoFlags(frameScope());
                return;
            }
            var container = anchor.closest('.form-group') || anchor.parentNode;
            container.insertAdjacentHTML('beforebegin', result.body.html);
            if (typeof result.body.check_timeout_ms === 'number' && result.body.check_timeout_ms > 0) {
                checkTimeoutMs = result.body.check_timeout_ms;
            }
            encounterKey = typeof result.body.encounter_key === 'string' && /^[A-Za-z0-9_-]{1,64}$/.test(result.body.encounter_key)
                ? result.body.encounter_key
                : '';
            toolbarEl = document.getElementById('omnisyn-toolbar');
            statusEl = document.getElementById('omnisyn-status');
            toolbarEl.querySelector('.omnisyn-check-button').addEventListener('click', function () {
                if (scenarioBusy) {
                    return;
                }
                // A check from the toolbar has no Save waiting on it.
                pendingButton = null;
                if (grossMissing()) {
                    invalidateCheck();
                    renderNeedsGross();
                    return;
                }
                runCheck().then(syncContinue);
            });
            wireClerkFields();
            toolbarEl.querySelector('.omnisyn-gross').addEventListener('input', function (event) {
                event.target.removeAttribute('aria-invalid');
            });
            wireDemoScenario();
            statusEl.addEventListener('click', onStatusClick);
            statusEl.addEventListener('change', onStatusChange);
            var marker = readMarker();
            if (marker) {
                // A check was skipped just before this page loaded: keep saying so.
                renderNotChecked(statusEl, marker.reason);
            }
            applyPendingDemo();
            ready = true;
        }).catch(function () {
            dropFrameDemoFlags(frameScope());
        });
    }

    // Registered synchronously so a Save pressed before init completes, or after it failed, is seen.
    document.addEventListener('click', onSaveClick, true);

    // Synchronous and before init: the tagged window.name must not outlive the load.
    consumePendingDemo(Date.now());

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    // Test seam for a Node/jsdom harness; `module` does not exist in a browser, so nothing changes there.
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = {
            missingCodes: missingCodes,
            applyFill: applyFill,
            fillDescriptions: fillDescriptions,
            fillFees: fillFees,
            parseFill: parseFill,
            writeDemoFlag: writeDemoFlag,
            readDemoFlag: readDemoFlag,
            peekDemoFlag: peekDemoFlag,
            writeDemoFlagFallback: writeDemoFlagFallback,
            readDemoFlagFallback: readDemoFlagFallback,
            canStoreDemoFlag: canStoreDemoFlag,
            removeDemoFlag: removeDemoFlag,
            dropFrameDemoFlags: dropFrameDemoFlags,
            frameScope: frameScope,
            getDemoCleanup: function () { return demoCleanup; },
            cancelDemoCleanup: cancelDemoCleanup,
            DEMO_CLEANUP_MS: DEMO_CLEANUP_MS,
            LOCK_RELEASE_MS: LOCK_RELEASE_MS,
            selectDemoProvider: selectDemoProvider,
            onDemoChange: onDemoChange,
            applyPendingDemo: applyPendingDemo,
            consumePendingDemo: consumePendingDemo,
            DEMO_FLAG_TTL_MS: DEMO_FLAG_TTL_MS,
            markOtherLines: markOtherLines,
            isScenarioBusy: function () { return scenarioBusy; },
            setState: function (state) {
                form = state.form || null;
                toolbarEl = state.toolbarEl || null;
                encounterKey = state.encounterKey || '';
                statusEl = state.statusEl || null;
            }
        };
    }
}());
