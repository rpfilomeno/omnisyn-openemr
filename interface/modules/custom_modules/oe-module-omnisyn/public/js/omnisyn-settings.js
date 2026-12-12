/**
 * Test connection button of the OmniSyn settings page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OmniSyn module contributors
 * @copyright Copyright (c) 2026 OmniSyn module contributors
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    var button = document.getElementById('omnisyn-test-connection');
    var output = document.getElementById('omnisyn-test-result');
    var form = document.getElementById('omnisyn-settings-form');
    if (!button || !output || !form) {
        return;
    }
    button.addEventListener('click', function () {
        var data = new FormData();
        data.append('csrf_token_form', form.querySelector('input[name="csrf_token_form"]').value);
        fetch('test_connection.php', { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (body) {
                if (typeof body.html === 'string') {
                    output.innerHTML = body.html;
                }
            })
            .catch(function () { output.textContent = ''; });
    });
}());
