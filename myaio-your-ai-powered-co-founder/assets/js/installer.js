(function () {
    'use strict';

    // Only initialize the six-stage wizard on the installer page. The API-key
    // page shares the visual wrapper but does not contain wizard controls.
    var root = document.querySelector('.myaio-installer-wrap[data-current-step]');

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function request(action, values) {
        var body = new URLSearchParams();
        body.append('action', 'myaio_run_setup_step');
        body.append('_wpnonce', MYAIO_INSTALLER.nonce);
        body.append('step', action);
        Object.keys(values || {}).forEach(function (key) {
            body.append(key, values[key]);
        });

        return fetch(MYAIO_INSTALLER.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: body.toString()
        }).then(function (response) {
            return response.json().catch(function () {
                throw new Error('The server returned an invalid response.');
            });
        }).then(function (response) {
            if (!response || !response.success) {
                var message = response && response.data && response.data.message ? response.data.message : 'Setup could not continue.';
                throw new Error(message);
            }
            return response.data || {};
        });
    }

    function updateStepper(stage) {
        if (!root) {
            return;
        }
        root.dataset.currentStep = String(stage);
        document.querySelectorAll('[data-step-indicator]').forEach(function (item) {
            var number = Number(item.dataset.stepIndicator);
            item.classList.toggle('is-complete', number < stage);
            item.classList.toggle('is-current', number === stage);
        });
        var progress = document.querySelector('.myaio-progress-track span');
        if (progress) {
            progress.style.width = (((stage - 1) / 6) * 100) + '%';
        }
    }

    function showStage(stage) {
        if (!root) {
            return;
        }
        document.querySelectorAll('[data-stage]').forEach(function (panel) {
            panel.hidden = Number(panel.dataset.stage) !== stage;
        });
        updateStepper(stage);
    }

    function showProcessingError(stage, error, retry) {
        var card = document.querySelector('[data-stage="' + stage + '"]');
        if (!card) {
            return;
        }
        var spinner = card.querySelector('.spinner');
        if (spinner) {
            spinner.classList.remove('is-active');
        }
        var oldError = card.querySelector('.myaio-inline-error');
        if (oldError) {
            oldError.remove();
        }
        var errorBox = document.createElement('div');
        errorBox.className = 'myaio-inline-error';
        errorBox.innerHTML = '<p>' + escapeHtml(error.message) + '</p><button type="button" class="button button-primary">Retry</button>';
        card.appendChild(errorBox);
        errorBox.querySelector('button').addEventListener('click', function () {
            errorBox.remove();
            if (spinner) {
                spinner.classList.add('is-active');
            }
            retry();
        });
    }

    function renderRequirements(requirements) {
        var list = document.getElementById('myaio-requirements');
        var next = document.getElementById('myaio-requirements-next');
        var allPassed = requirements.length > 0 && requirements.every(function (item) { return item.passed; });
        list.innerHTML = requirements.map(function (item) {
            return '<div class="myaio-requirement ' + (item.passed ? 'is-passed' : '') + '">' +
                '<span class="myaio-check-icon" aria-hidden="true">' + (item.passed ? '&#10003;' : '&#10005;') + '</span>' +
                '<span class="myaio-requirement-name"><strong>' + escapeHtml(item.label) + '</strong><small>Required: ' + escapeHtml(item.required) + '</small></span>' +
                '<span class="myaio-requirement-value"><strong>' + escapeHtml(item.current) + '</strong></span>' +
                (item.help ? '<span class="myaio-requirement-help">' + escapeHtml(item.help) + '</span>' : '') +
                '</div>';
        }).join('');
        next.disabled = !allPassed;
    }

    function checkRequirements() {
        var button = document.getElementById('myaio-check-requirements');
        var list = document.getElementById('myaio-requirements');
        button.disabled = true;
        list.setAttribute('aria-busy', 'true');
        list.innerHTML = '<div class="myaio-requirement"><span class="spinner is-active"></span><span>Checking your server and REST API…</span></div>';
        request('requirements').then(function (data) {
            renderRequirements(data.requirements || []);
        }).catch(function (error) {
            list.innerHTML = '<p class="myaio-inline-error">' + escapeHtml(error.message) + '</p>';
        }).finally(function () {
            list.removeAttribute('aria-busy');
            button.disabled = false;
        });
    }

    function saveImportChoice() {
        var selected = document.getElementById('myaio-import-seo').checked;
        var button = document.getElementById('myaio-import-next');
        button.disabled = true;
        request('import_choice', {import_seo: selected ? '1' : '0'}).then(function (data) {
            var nextStage = Number(data.next_stage || (selected ? 3 : 5));
            showStage(nextStage);
            if (nextStage === 3) {
                runSeoBackup();
            } else {
                loadConflicts();
            }
        }).catch(function (error) {
            if (error.message === 'Complete all site requirements before continuing.') {
                showStage(1);
                checkRequirements();
            } else {
                window.alert(error.message);
            }
        }).finally(function () {
            button.disabled = false;
        });
    }

    function runSeoBackup() {
        showStage(3);
        request('seo_backup').then(function () {
            showStage(4);
            runMigration();
        }).catch(function (error) {
            showProcessingError(3, error, runSeoBackup);
        });
    }

    function runMigration() {
        showStage(4);
        request('migrate').then(function () {
            showStage(5);
            loadConflicts();
        }).catch(function (error) {
            showProcessingError(4, error, runMigration);
        });
    }

    var deactivatedPlugins = [];

    function rememberDeactivated(plugin) {
        var exists = deactivatedPlugins.some(function (item) { return item.file === plugin.file; });
        if (!exists) {
            deactivatedPlugins.push({file: plugin.file, name: plugin.name});
        }
    }

    function syncDeactivated(previous, remaining) {
        var remainingFiles = remaining.map(function (item) { return item.file; });
        previous.forEach(function (plugin) {
            if (remainingFiles.indexOf(plugin.file) === -1) {
                rememberDeactivated(plugin);
            }
        });
    }

    function setConflictBusy(busy) {
        document.querySelectorAll('#myaio-conflict-content button').forEach(function (button) {
            button.disabled = busy;
        });
    }

    function conflictButtons(activePlugins) {
        var removeAll = activePlugins.length > 1
            ? '<button type="button" class="button button-primary" id="myaio-remove-conflicts">Deactivate all (' + activePlugins.length + ')</button>'
            : '';
        return '<div class="myaio-stage-actions">' +
            '<button type="button" class="button" id="myaio-skip-conflicts">Skip and connect account</button>' +
            removeAll +
            '</div>';
    }

    function conflictRow(plugin, isActive) {
        if (!isActive) {
            return '<li class="myaio-conflict-item is-deactivated">' +
                '<span class="myaio-conflict-icon" aria-hidden="true">&#10003;</span>' +
                '<span class="myaio-conflict-name"><strong>' + escapeHtml(plugin.name) + '</strong><small>Deactivated</small></span>' +
                '<span class="myaio-status-pill is-done">Deactivated</span>' +
                '</li>';
        }
        return '<li class="myaio-conflict-item">' +
            '<span class="myaio-conflict-icon" aria-hidden="true">!</span>' +
            '<span class="myaio-conflict-name"><strong>' + escapeHtml(plugin.name) + '</strong><small>Currently active</small></span>' +
            '<button type="button" class="button myaio-deactivate-btn" data-deactivate-plugin="' + escapeHtml(plugin.file) + '">' +
            '<span class="myaio-btn-spinner" aria-hidden="true"></span><span class="myaio-btn-label">Deactivate</span></button>' +
            '<span class="myaio-row-error" role="alert"></span>' +
            '</li>';
    }

    function bindConflictActions(activePlugins) {
        var skip = document.getElementById('myaio-skip-conflicts');
        var remove = document.getElementById('myaio-remove-conflicts');
        if (skip) {
            skip.addEventListener('click', function () { completeSetup(true); });
        }
        if (remove) {
            remove.addEventListener('click', function () {
                setConflictBusy(true);
                remove.textContent = 'Deactivating…';
                document.querySelectorAll('.myaio-deactivate-btn').forEach(function (button) {
                    button.classList.add('is-busy');
                });
                request('deactivate_plugins').then(function (data) {
                    var remaining = data.active_plugins || [];
                    syncDeactivated(activePlugins, remaining);
                    renderConflicts(remaining);
                }).catch(function (error) {
                    renderConflicts(activePlugins);
                    var content = document.getElementById('myaio-conflict-content');
                    content.insertAdjacentHTML('beforeend', '<p class="myaio-inline-error">' + escapeHtml(error.message) + '</p>');
                });
            });
        }
        document.querySelectorAll('[data-deactivate-plugin]').forEach(function (button) {
            button.addEventListener('click', function () {
                var row = button.closest('.myaio-conflict-item');
                var errorBox = row ? row.querySelector('.myaio-row-error') : null;
                if (errorBox) {
                    errorBox.textContent = '';
                }
                setConflictBusy(true);
                button.classList.add('is-busy');
                button.querySelector('.myaio-btn-label').textContent = 'Deactivating…';
                request('deactivate_plugin', {plugin: button.dataset.deactivatePlugin}).then(function (data) {
                    var remaining = data.active_plugins || [];
                    syncDeactivated(activePlugins, remaining);
                    renderConflicts(remaining);
                }).catch(function (error) {
                    setConflictBusy(false);
                    button.classList.remove('is-busy');
                    button.querySelector('.myaio-btn-label').textContent = 'Try again';
                    if (errorBox) {
                        errorBox.textContent = error.message;
                    }
                });
            });
        });
    }

    function renderConflicts(activePlugins) {
        var content = document.getElementById('myaio-conflict-content');
        var activeFiles = activePlugins.map(function (item) { return item.file; });
        var doneRows = deactivatedPlugins.filter(function (plugin) {
            return activeFiles.indexOf(plugin.file) === -1;
        }).map(function (plugin) { return conflictRow(plugin, false); }).join('');

        if (!activePlugins.length) {
            content.innerHTML = '<div class="myaio-conflict-success"><strong>No conflicting SEO plugins are active.</strong><p>You can continue and connect your MYAIO account.</p></div>' +
                (doneRows ? '<ul class="myaio-conflict-list">' + doneRows + '</ul>' : '') +
                '<div class="myaio-stage-actions"><button type="button" class="button button-primary" id="myaio-complete-setup">Connect account</button></div>';
            document.getElementById('myaio-complete-setup').addEventListener('click', function () { completeSetup(false); });
            return;
        }
        var rows = activePlugins.map(function (plugin) { return conflictRow(plugin, true); }).join('') + doneRows;
        content.innerHTML = '<div class="myaio-conflict-warning"><strong>Use only one SEO plugin.</strong><p>Running multiple SEO plugins can create duplicate metadata, conflicting sitemaps, and ranking problems. Deactivate the plugins below after confirming their data was imported. You may skip this recommendation, but it can affect your website rankings.</p></div>' +
            '<ul class="myaio-conflict-list">' + rows + '</ul>' + conflictButtons(activePlugins);
        bindConflictActions(activePlugins);
    }

    function loadConflicts() {
        var content = document.getElementById('myaio-conflict-content');
        content.innerHTML = '<p><span class="spinner is-active"></span> Checking active SEO plugins…</p>';
        request('conflicts').then(function (data) {
            renderConflicts(data.active_plugins || []);
        }).catch(function (error) {
            content.innerHTML = '<p class="myaio-inline-error">' + escapeHtml(error.message) + '</p>';
        });
    }

    function completeSetup(skipped) {
        var content = document.getElementById('myaio-conflict-content');
        content.innerHTML = '<p><span class="spinner is-active"></span> Finishing setup…</p>';
        request('complete', {skipped_conflicts: skipped ? '1' : '0'}).then(function (data) {
            window.location.href = data.redirect || MYAIO_INSTALLER.apiPage;
        }).catch(function (error) {
            content.innerHTML = '<p class="myaio-inline-error">' + escapeHtml(error.message) + '</p>';
        });
    }

    function setupApiKeyUi() {
        var input = document.getElementById('myaio_sac_api_key');
        var submit = document.getElementById('myaio-api-submit');
        var toggle = document.getElementById('myaio-key-toggle');
        if (!input || !submit) {
            return;
        }
        function refreshButton() {
            submit.disabled = input.value.trim() === '';
        }
        input.addEventListener('input', refreshButton);
        refreshButton();
        if (toggle) {
            toggle.addEventListener('click', function () {
                var showing = input.type === 'text';
                input.type = showing ? 'password' : 'text';
                toggle.setAttribute('aria-label', showing ? 'Show API key' : 'Hide API key');
                toggle.querySelector('.dashicons').className = 'dashicons ' + (showing ? 'dashicons-visibility' : 'dashicons-hidden');
            });
        }
    }

    if (root && typeof MYAIO_INSTALLER !== 'undefined') {
        var current = Number(root.dataset.currentStep || 1);
        showStage(current);
        if (current === 1) {
            checkRequirements();
            document.getElementById('myaio-check-requirements').addEventListener('click', checkRequirements);
            document.getElementById('myaio-requirements-next').addEventListener('click', function () { showStage(2); });
        }
        if (current === 2) {
            document.getElementById('myaio-import-next').addEventListener('click', saveImportChoice);
        } else {
            var importNext = document.getElementById('myaio-import-next');
            if (importNext) {
                importNext.addEventListener('click', saveImportChoice);
            }
        }
        if (current === 3) {
            runSeoBackup();
        } else if (current === 4) {
            runMigration();
        } else if (current === 5) {
            loadConflicts();
        }
    }

    setupApiKeyUi();
})();
