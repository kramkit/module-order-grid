define([
    'underscore',
    'mageUtils',
    'mage/translate',
    'uiElement',
    'uiRegistry'
], function (_, utils, $t, Element, registry) {
    'use strict';

    var presets = [
        {
            id: 'dispatch-overdue',
            label: $t('Dispatch overdue'),
            filters: {kk_dispatch: 'overdue'},
            columns: ['kk_queue', 'kk_dispatch', 'kk_deadline', 'kk_age_hours']
        }, {
            id: 'due-soon',
            label: $t('Due soon'),
            filters: {kk_dispatch: 'soon'},
            columns: ['kk_queue', 'kk_dispatch', 'kk_deadline', 'kk_age_hours']
        }, {
            id: 'missing-tracking',
            label: $t('Missing tracking'),
            filters: {kk_tracking_status: 'missing'},
            columns: ['kk_queue', 'kk_tracking_status'],
            optionalColumns: ['kk_tracking_gaps', 'kk_tracking', 'kk_shipments']
        }, {
            id: 'split-shipments',
            label: $t('Split shipments'),
            filters: {kk_shipment_pattern: 'split'},
            columns: ['kk_shipment_pattern', 'kk_shipments', 'kk_tracking_status', 'kk_tracking_gaps'],
            optionalColumns: ['kk_shipment_tracking', 'kk_tracking']
        }, {
            id: 'payment-review',
            label: $t('Payment review'),
            filters: {kk_queue: 'review'},
            columns: ['kk_queue', 'status'],
            optionalColumns: ['kk_paid', 'kk_balance', 'kk_currency']
        }, {
            id: 'on-hold',
            label: $t('On hold'),
            filters: {kk_queue: 'hold'},
            columns: ['kk_queue', 'status', 'kk_age_hours']
        }, {
            id: 'partial-shipments',
            label: $t('Partial shipments'),
            filters: {kk_fulfillment: 'partial'},
            columns: ['kk_queue', 'kk_fulfillment', 'kk_remaining_qty', 'kk_remaining_skus'],
            optionalColumns: ['kk_shipments']
        }, {
            id: 'order-list',
            label: $t('Order list'),
            filters: {},
            columns: [],
            focus: 'kk_exact_orders',
            focusMessage: $t('Enter up to 50 exact order numbers separated by commas in Filters and apply them.')
        }, {
            id: 'product-lookup',
            label: $t('Product lookup'),
            filters: {},
            columns: ['kk_products', 'kk_skus'],
            focus: 'kk_skus',
            focusMessage: $t('Enter a product SKU in Filters and apply it.')
        }
    ];

    function normalize(filters) {
        var values = _.omit(filters || {}, 'placeholder');

        values = utils.mapRecursive(values, utils.removeEmptyValues.bind(utils));

        return utils.mapRecursive(values, function (value) {
            return typeof value === 'string' ? value.trim() : value;
        });
    }

    function fieldName(key) {
        return /^[a-zA-Z][a-zA-Z0-9_]*$/.test(key) && !(key in Object.prototype) && key !== 'placeholder';
    }

    function publicPreset(preset) {
        var filters;

        if (!preset || typeof preset.id !== 'string' || !/^[a-z0-9][a-z0-9_-]*$/.test(preset.id) ||
            typeof preset.label !== 'string' || !preset.label.trim() ||
            !preset.filters || !utils.isObject(preset.filters) || !Array.isArray(preset.columns) ||
            !preset.columns.every(function (column) {
                return typeof column === 'string' && fieldName(column);
            })) {
            return null;
        }

        filters = Object.keys(preset.filters);

        if (!filters.length || !filters.every(function (key) {
            var value = preset.filters[key];

            return fieldName(key) &&
                (typeof value === 'string' && value.trim() || typeof value === 'number' && Number.isFinite(value));
        })) {
            return null;
        }

        return {
            id: preset.id,
            shared: true,
            label: preset.label.trim(),
            columns: _.uniq(preset.columns),
            filters: normalize(preset.filters)
        };
    }

    function acceptsValue(filter, value) {
        var option;

        if (filter.isRange) {
            return false;
        }

        if (typeof filter.options === 'function') {
            option = typeof filter.getOption === 'function' && filter.getOption(value);

            return Boolean(option && String(option.value) === String(value));
        }

        return true;
    }

    return Element.extend({
        defaults: {
            template: 'KramKit_OrderGrid/grid/workviews',
            displayArea: 'dataGridActions',
            groupLabel: $t('Work views'),
            filtersProvider: '${ $.parentName }.listing_filters',
            columnsProvider: '${ $.ns }.${ $.ns }.sales_order_columns',
            columnsControlsProvider: '${ $.parentName }.columns_controls',
            bookmarksProvider: '${ $.parentName }.bookmarks',
            sharedPresets: [],
            ownedFilters: {},
            tracks: {
                activePreset: true,
                columns: true,
                filters: true,
                message: true,
                refreshing: true
            },
            activePreset: '',
            columns: [],
            filters: [],
            message: '',
            refreshing: false,
            imports: {
                columns: '${ $.columnsProvider }:elems',
                filters: '${ $.filtersProvider }:elems',
                retainOwnership: '${ $.filtersProvider }:applied',
                forgetOwnership: '${ $.bookmarksProvider }:activeIndex'
            },
            ignoreTmpls: {
                sharedPresets: true
            }
        },

        initialize: function () {
            var ids = new Set(presets.map(function (preset) {
                return preset.id;
            }));

            this._super();
            this.presets = presets.concat((Array.isArray(this.sharedPresets) ? this.sharedPresets : [])
                .map(publicPreset).filter(function (preset) {
                    if (!preset || ids.has(preset.id)) {
                        return false;
                    }

                    ids.add(preset.id);

                    return true;
                }));

            this.sharedCount = this.presets.filter(function (preset) {
                return preset.shared;
            }).length;

            return this;
        },

        findColumn: function (key) {
            return _.findWhere(this.columns, {index: key});
        },

        findFilter: function (key) {
            return _.findWhere(this.filters, {index: key});
        },

        isAvailable: function (preset) {
            var self = this;

            return preset.columns.every(function (key) {
                return Boolean(self.findColumn(key));
            }) && Object.keys(preset.filters).every(function (key) {
                var filter = self.findFilter(key);

                return filter && acceptsValue(filter, preset.filters[key]);
            }) && (!preset.focus || Boolean(this.findFilter(preset.focus)));
        },

        forgetOwnership: function () {
            this.ownedFilters = {};
            this.activePreset = '';
            this.message = '';
        },

        retainOwnership: function (applied) {
            var owned = this.ownedFilters,
                active = _.findWhere(this.presets || [], {id: this.activePreset}),
                filters = normalize(applied);

            Object.keys(owned).forEach(function (key) {
                if (!_.isEqual(owned[key], filters[key])) {
                    delete owned[key];
                }
            });

            if (active && !Object.keys(active.filters).every(function (key) {
                return _.isEqual(active.filters[key], filters[key]);
            })) {
                this.activePreset = '';
            }
        },

        revealColumns: function (preset) {
            var controls = registry.get(this.columnsControlsProvider),
                columns = _.uniq(preset.columns.concat(Object.keys(preset.filters))),
                available = controls ? controls.maxVisible - controls.countVisible() : Infinity,
                optional = (preset.optionalColumns || []).map(this.findColumn, this),
                hidden = columns.map(this.findColumn, this).filter(function (column) {
                    return column && !column.visible;
                });

            if (hidden.length && hidden.length > available) {
                this.message = $t('Hide a few columns in Columns to make room for this work view.');

                return false;
            }

            optional = optional.filter(function (column) {
                return column && !column.visible;
            });
            hidden.concat(optional.slice(0, Math.max(0, available - hidden.length))).forEach(function (column) {
                column.set('visible', true);
            });

            return true;
        },

        applyPreset: function (preset) {
            var filters = registry.get(this.filtersProvider),
                applied,
                desired,
                next,
                ownership = {},
                conflict;

            if (!filters || !this.isAvailable(preset)) {
                this.message = $t('This work view is unavailable.');

                return;
            }

            if (preset.focus) {
                if (this.revealColumns(preset)) {
                    this.openFilter(filters, this.findFilter(preset.focus), preset.focusMessage);
                }

                return;
            }

            applied = normalize(filters.applied);

            if (!_.isEqual(applied, normalize(filters.filters))) {
                this.message = $t('Apply or cancel your changes in Filters before choosing a work view.');

                return;
            }

            this.retainOwnership(applied);
            next = _.omit(applied, Object.keys(this.ownedFilters));
            desired = Object.keys(preset.filters);
            conflict = desired.find(function (key) {
                return Object.prototype.hasOwnProperty.call(next, key) && !_.isEqual(next[key], preset.filters[key]);
            });

            if (conflict) {
                this.message = $t('Clear the active %1 filter before applying this work view.')
                    .replace('%1', function () {
                        return this.findFilter(conflict).label;
                    }.bind(this));

                return;
            }

            if (!this.revealColumns(preset)) {
                return;
            }

            desired.forEach(function (key) {
                if (!Object.prototype.hasOwnProperty.call(next, key)) {
                    ownership[key] = preset.filters[key];
                }
                next[key] = preset.filters[key];
            });

            this.commitFilters(filters, next);
            this.ownedFilters = ownership;
            this.activePreset = preset.id;
            this.message = $t('%1 work view applied.').replace('%1', function () {
                return preset.label;
            });
        },

        openFilter: function (filters, filter, message) {
            var input;

            filters.trigger('open');
            input = document.getElementById(filter.uid);

            if (input) {
                if (window.getComputedStyle(input).visibility === 'hidden') {
                    // The sticky Filters button also returns to the original toolbar.
                    window.scrollTo(0, 0);
                    window.setTimeout(function () {
                        if (input.isConnected) {
                            input.focus();
                        }
                    }, 100);
                } else {
                    input.focus();
                }
            }

            this.message = message;
        },

        refreshOrders: function () {
            var self = this,
                filters = registry.get(this.filtersProvider),
                provider = filters && registry.get(filters.provider),
                request;

            if (this.refreshing) {
                return;
            }

            if (!provider || typeof provider.reload !== 'function') {
                this.message = $t('Orders could not be refreshed.');

                return;
            }

            this.refreshing = true;
            this.message = $t('Refreshing orders…');
            request = provider.reload({refresh: true});
            request.done(function () {
                self.message = $t('Orders refreshed.');
            }).fail(function () {
                self.message = $t('Orders could not be refreshed.');
            }).always(function () {
                self.refreshing = false;
            });
        },

        resetWorkFilters: function () {
            var filters = registry.get(this.filtersProvider),
                applied,
                keys;

            if (!filters) {
                return;
            }

            applied = normalize(filters.applied);
            this.retainOwnership(applied);
            keys = Object.keys(this.ownedFilters);

            if (!keys.length) {
                this.activePreset = '';
                this.message = $t('There are no work filters to reset.');

                return;
            }

            if (!_.isEqual(applied, normalize(filters.filters))) {
                this.message = $t('Apply or cancel your changes in Filters before resetting work filters.');

                return;
            }

            this.commitFilters(filters, _.omit(applied, keys));
            this.forgetOwnership();
            this.message = $t('Work filters reset.');
        },

        commitFilters: function (filters, next) {
            if (!_.isEqual(normalize(filters.applied), next)) {
                // Magento uses this marker to keep the filter payload present after clearing the last filter.
                filters.setData(_.extend({placeholder: true}, next));
                filters.apply();
            }
        }
    });
});
