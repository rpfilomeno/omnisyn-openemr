/**
 * Fills the stock login form from the OmniSyn demo account dropdown. Never submits and stores nothing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    function init() {
        var box = document.getElementById('omnisyn-demo-login');
        var select = document.getElementById('omnisyn-demo-login-select');
        var user = document.getElementById('authUser');
        var pass = document.getElementById('clearPass');
        var form = document.getElementById('login_form');
        if (!box || !select || !user || !pass) {
            return;
        }
        if (form) {
            // Above the row that holds the username field, whatever the layout wraps it in.
            var row = user;
            while (row.parentElement && row.parentElement !== form) {
                row = row.parentElement;
            }
            if (row.parentElement === form) {
                form.insertBefore(box, row);
            }
        }
        select.addEventListener('change', function () {
            user.value = select.value;
            if (select.value === '') {
                pass.value = '';
                return;
            }
            if (box.hasAttribute('data-password')) {
                pass.value = box.getAttribute('data-password');
            } else {
                pass.value = '';
            }
            pass.focus();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
