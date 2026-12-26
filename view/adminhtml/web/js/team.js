define([
    'jquery',
    'mage/translate'
], function ($, $t) {
    'use strict';

    function add(parent, tag, className, text) {
        var node = document.createElement(tag);

        node.className = className;
        node.textContent = text || '';
        parent.appendChild(node);

        return node;
    }

    function sameOrigin(url) {
        if (typeof url !== 'string' || !url) {
            return '';
        }

        try {
            url = new URL(url, window.location.href);

            return url.origin === window.location.origin ? url.href : '';
        } catch (error) {
            return '';
        }
    }

    function validRevision(data) {
        return data && Number.isSafeInteger(data.version) && data.version >= 0 &&
            Array.isArray(data.labels) && data.labels.every(function (code) {
                return typeof code === 'string';
            });
    }

    function requestMessage(xhr, fallback) {
        var response = xhr.responseJSON;

        return response && typeof response.message === 'string' && response.message ?
            response.message : fallback;
    }

    function Team(config) {
        var section = add(config.container, 'section', 'kk-order-preview__section kk-order-team'),
            actions;

        this.orderId = config.orderId;
        this.viewUrl = sameOrigin(config.viewUrl);
        this.saveUrl = sameOrigin(config.saveUrl);
        this.onSaved = config.onSaved;
        add(section, 'h2', 'kk-order-preview__heading', $t('Team'));
        this.content = add(section, 'div', 'kk-order-team__content');
        this.status = add(section, 'p', 'kk-order-team__status');
        this.status.setAttribute('role', 'status');
        this.status.tabIndex = -1;
        actions = add(section, 'div', 'kk-order-team__actions');
        this.saveButton = add(actions, 'button', 'action-secondary', $t('Save labels'));
        this.saveButton.type = 'button';
        this.saveButton.hidden = true;
        this.saveButton.addEventListener('click', this.save.bind(this));
        this.reloadButton = add(actions, 'button', 'action-tertiary', $t('Reload labels'));
        this.reloadButton.type = 'button';
        this.reloadButton.hidden = true;
        this.reloadButton.addEventListener('click', this.load.bind(this, ''));
        this.load('');
    }

    Team.prototype = {
        load: function (notice) {
            var self = this;

            if (!this.viewUrl || this.readRequest || this.writing) {
                this.status.textContent = $t('Team labels are unavailable.');

                return;
            }

            this.status.textContent = notice || $t('Loading team labels…');
            if (document.activeElement === this.reloadButton) {
                this.status.focus();
            }
            this.saveButton.disabled = true;
            this.reloadButton.disabled = true;

            this.readRequest = $.ajax({
                url: this.viewUrl,
                type: 'GET',
                dataType: 'json',
                global: false,
                cache: false,
                timeout: 15000,
                data: {
                    order_id: this.orderId,
                    include_history: 1
                }
            }).done(function (data) {
                if (self.disposed) {
                    return;
                }

                if (!validRevision(data) || !Array.isArray(data.options)) {
                    self.showLoadFailure($t('Team labels are unavailable.'));

                    return;
                }

                self.data = data;
                self.stale = false;
                self.status.textContent = notice || '';
                self.reloadButton.hidden = true;
                self.render();
            }).fail(function (xhr) {
                if (!self.disposed) {
                    self.showLoadFailure(requestMessage(xhr, $t('Team labels could not be loaded.')));
                }
            }).always(function () {
                self.readRequest = null;
                self.reloadButton.disabled = false;
            });
        },

        showLoadFailure: function (message) {
            this.status.textContent = message;
            this.reloadButton.hidden = false;
        },

        render: function () {
            var self = this,
                options = new Map(),
                selected = new Set(this.data.labels),
                canManage = this.data.can_manage === true && Boolean(this.saveUrl && window.FORM_KEY),
                labels,
                history;

            this.content.textContent = '';
            this.data.options.forEach(function (option) {
                if (option && typeof option.code === 'string' && typeof option.label === 'string') {
                    options.set(option.code, option.label);
                }
            });

            selected.forEach(function (code) {
                if (!options.has(code)) {
                    options.set(code, code);
                }
            });

            if (canManage && options.size) {
                this.choices = add(this.content, 'fieldset', 'kk-order-team__choices');
                add(this.choices, 'legend', 'kk-order-preview__label', $t('Team labels'));
                options.forEach(function (name, code) {
                    var label = add(self.choices, 'label', 'kk-order-team__choice'),
                        input = add(label, 'input', '');

                    input.type = 'checkbox';
                    input.value = code;
                    input.checked = selected.has(code);
                    add(label, 'span', '', name);
                });
                this.choices.addEventListener('change', function () {
                    self.updateSaveButton();
                });
            } else {
                this.choices = null;
                labels = Array.from(selected, function (code) {
                    return options.get(code);
                });
                add(this.content, 'p', 'kk-order-team__current', labels.join(', ') || $t('No team labels'));
            }

            if (this.data.can_view_history === true && Array.isArray(this.data.history)) {
                history = add(this.content, 'div', 'kk-order-team__history');
                add(history, 'h3', 'kk-order-preview__label', $t('Label history'));
                this.renderHistory(history, options);
            }

            this.saveButton.hidden = !this.choices;
            this.updateSaveButton();
        },

        renderHistory: function (container, options) {
            function format(codes) {
                return Array.isArray(codes) && codes.length ? codes.map(function (code) {
                    return options.get(code) || String(code);
                }).join(', ') : $t('None');
            }

            var list;

            if (!this.data.history.length) {
                add(container, 'p', '', $t('No label changes yet.'));

                return;
            }

            list = add(container, 'ol', 'kk-order-team__events');
            this.data.history.forEach(function (event) {
                var entry = add(list, 'li', 'kk-order-team__event'),
                    actor = event.actor_username || $t('Admin user %1').replace('%1', event.actor_id),
                    time = add(entry, 'time', '', event.created_at + ' ' + $t('(UTC)'));

                time.dateTime = String(event.created_at).replace(' ', 'T') + 'Z';
                add(entry, 'strong', '', actor);
                add(entry, 'p', '', $t('From %1 to %2').replace(/%[12]/g, function (token) {
                    return format(token === '%1' ? event.old_labels : event.new_labels);
                }));
            });
        },

        selectedLabels: function () {
            return Array.prototype.map.call(this.choices.querySelectorAll('input:checked'), function (input) {
                return input.value;
            });
        },

        updateSaveButton: function () {
            var saved = new Set(this.data.labels),
                chosen = this.choices ? this.selectedLabels() : [];

            this.saveButton.disabled = !this.choices || Boolean(this.writing || this.stale) ||
                chosen.length === saved.size && chosen.every(function (code) {
                    return saved.has(code);
                });
        },

        save: function () {
            var self = this,
                labels;

            if (!this.choices || this.saveButton.disabled || this.stale || this.writing || !window.FORM_KEY) {
                return;
            }

            labels = this.selectedLabels();
            this.writing = true;
            this.status.textContent = $t('Saving team labels…');
            if (document.activeElement === this.saveButton) {
                this.status.focus();
            }
            this.choices.disabled = true;
            this.updateSaveButton();

            $.ajax({
                url: this.saveUrl,
                type: 'POST',
                dataType: 'json',
                global: false,
                timeout: 15000,
                data: {
                    order_id: this.orderId,
                    version: this.data.version,
                    form_key: window.FORM_KEY,
                    labels: JSON.stringify(labels)
                }
            }).done(function (data) {
                self.writing = false;

                if (validRevision(data)) {
                    self.onSaved();

                    if (!self.disposed) {
                        self.data.labels = data.labels;
                        self.data.version = data.version;
                        self.load($t('Team labels saved.'));
                    }

                    return;
                }

                if (!self.disposed) {
                    self.requireReload($t('Reload the team labels to verify whether the change was saved.'));
                }
            }).fail(function (xhr) {
                self.writing = false;

                if (self.disposed) {
                    return;
                }

                if (xhr.status === 409) {
                    self.requireReload($t('Team labels changed while you were editing. Reload labels before trying again.'));
                } else if (xhr.status === 403 || xhr.status === 404) {
                    self.requireReload(requestMessage(xhr, $t('You can no longer update these team labels.')));
                } else if (!xhr.status || xhr.status === 408 || xhr.status >= 500) {
                    self.requireReload($t('Reload the team labels to verify whether the change was saved.'));
                } else {
                    self.status.textContent = requestMessage(xhr, $t('Team labels could not be saved.'));
                    self.choices.disabled = false;
                    self.updateSaveButton();
                }
            });
        },

        requireReload: function (message) {
            this.stale = true;
            this.status.textContent = message;
            this.reloadButton.hidden = false;
            this.updateSaveButton();
        },

        dispose: function () {
            this.disposed = true;

            if (this.readRequest) {
                this.readRequest.abort();
            }
        }
    };

    return Team;
});
