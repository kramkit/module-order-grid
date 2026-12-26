define([
    'jquery',
    'uiRegistry',
    'mage/translate',
    'Magento_Ui/js/grid/columns/select',
    'Magento_Ui/js/modal/modal',
    'KramKit_OrderGrid/js/team'
], function ($, registry, $t, Select, modal, Team) {
    'use strict';

    var groups = [
        {
            title: $t('Workflow'),
            fields: [
                ['kk_queue', $t('Order queue'), 'select'],
                ['status', $t('Order status'), 'select'],
                ['kk_signals', $t('Order signals')],
                ['kk_labels', $t('Team labels'), 'select'],
                ['kk_order_type', $t('Checkout type'), 'select']
            ]
        }, {
            title: $t('Dispatch and tracking'),
            fields: [
                ['kk_dispatch', $t('First shipment'), 'select'],
                ['kk_fulfillment', $t('Fulfillment progress'), 'select'],
                ['kk_remaining_qty', $t('Qty left to ship')],
                ['kk_remaining_skus', $t('SKUs left to ship'), 'copy'],
                ['kk_policy', $t('Dispatch policy')],
                ['kk_age_hours', $t('Order age (h)')],
                ['kk_deadline', $t('First shipment due (UTC)')],
                ['kk_tracking_status', $t('Tracking status'), 'select'],
                ['kk_shipment_pattern', $t('Shipment count'), 'select'],
                ['kk_tracking_gaps', $t('Shipments without tracking'), 'copy'],
                ['kk_shipment_tracking', $t('Tracking by shipment'), 'copy'],
                ['kk_tracking', $t('Tracking numbers'), 'copy'],
                ['kk_shipping_method', $t('Shipping method code')],
                ['kk_country', $t('Shipping country (ISO)')],
                ['kk_destination_city', $t('Shipping city')],
                ['kk_postcode', $t('Shipping postcode')],
                ['kk_company', $t('Shipping company')]
            ]
        }, {
            title: $t('Products'),
            fields: [
                ['kk_products', $t('Products')],
                ['kk_skus', $t('Product SKUs'), 'copy'],
                ['kk_qty', $t('Qty ordered')],
                ['kk_weight', $t('Order weight')],
                ['kk_coupon', $t('Coupon code')]
            ]
        }, {
            title: $t('Payments and documents'),
            fields: [
                ['kk_paid', $t('Paid (purchased)')],
                ['kk_balance', $t('Balance (purchased)')],
                ['kk_tax', $t('Tax (purchased)')],
                ['kk_discount', $t('Discount (purchased)')],
                ['kk_currency', $t('Order currency')],
                ['kk_invoices', $t('Invoice numbers'), 'copy'],
                ['kk_shipments', $t('Shipment numbers'), 'copy'],
                ['kk_creditmemos', $t('Credit memo numbers'), 'copy']
            ]
        }
    ];

    function text(value) {
        return typeof value === 'string' || typeof value === 'number' ? String(value).trim() : '';
    }

    function add(parent, tag, className, value) {
        var element = document.createElement(tag);

        element.className = className;
        element.textContent = value || '';
        parent.appendChild(element);

        return element;
    }

    function copy(valueNode, field, status) {
        function selectValue() {
            var selection = window.getSelection(),
                range;

            if (!valueNode.isConnected) {
                return;
            }

            if (selection && document.createRange) {
                range = document.createRange();
                range.selectNodeContents(valueNode);
                selection.removeAllRanges();
                selection.addRange(range);
                status.textContent = $t('Text selected. Use your keyboard to copy it.');
            } else {
                status.textContent = $t('Select the text and copy it manually.');
            }
        }

        if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
            selectValue();

            return;
        }

        navigator.clipboard.writeText(field.value).then(function () {
            if (valueNode.isConnected) {
                status.textContent = $t('Copied %1.').replace('%1', function () {
                    return field.label;
                });
            }
        }, selectValue);
    }

    return Select.extend({
        defaults: {
            previewColumnsProvider: 'ns = ${ $.ns }, componentType = columns',
            labelViewUrl: '',
            labelSaveUrl: ''
        },

        getBadgeClass: function (row) {
            switch (row.kk_queue) {
                case 'closed':
                    return 'kk-order-queue--complete';
                case 'hold':
                case 'review':
                case 'payment':
                    return 'kk-order-queue--attention';
                case 'missing_tracking':
                case 'overdue':
                    return 'kk-order-queue--urgent';
                case 'awaiting':
                    return 'kk-order-queue--active';
                default:
                    return 'kk-order-queue--neutral';
            }
        },

        getBadgeLabel: function (row) {
            var label = this.getLabel(row),
                order = text(row.increment_id);

            return order ? $t('%1. Preview order %2').replace(/%[12]/g, function (token) {
                return token === '%1' ? label : order;
            }) : $t('%1. Preview order').replace('%1', function () {
                return label;
            });
        },

        keepButtonKey: function (event) {
            if (event.key === 'Enter' || event.key === ' ' || event.key === 'Spacebar') {
                event.stopPropagation();
            }

            return true;
        },

        getPreviewGroups: function (row) {
            var listing = registry.get(this.previewColumnsProvider);

            if (!listing) {
                return [];
            }

            return groups.map(function (group) {
                var fields = group.fields.map(function (definition) {
                    var key = definition[0],
                        column = listing.getChild(key),
                        value;

                    if (!column || !Object.prototype.hasOwnProperty.call(row, key) || !text(row[key])) {
                        return null;
                    }

                    value = definition[2] === 'select' ? text(column.getLabel(row)) : text(row[key]);

                    return value && {
                        label: definition[1],
                        value: value,
                        copy: definition[2] === 'copy'
                    };
                }).filter(Boolean);

                return {title: group.title, fields: fields};
            }).filter(function (group) {
                return group.fields.length > 0;
            });
        },

        initPreview: function () {
            var self = this;

            this.previewContent = document.createElement('div');
            this.previewContent.className = 'kk-order-preview';
            this.previewModal = modal({
                title: ' ',
                modalClass: 'kk-order-preview-modal',
                responsive: true,
                innerScroll: true,
                focus: '[data-role="closeBtn"]',
                buttons: [],
                closed: function () {
                    self.closePreview();
                }
            }, $(this.previewContent));

            this.previewModal.modal.attr('aria-modal', 'true').removeAttr('aria-describedby');
        },

        renderPreview: function (row) {
            var content = this.previewContent,
                groupsNode = add(content, 'div', 'kk-order-preview__groups'),
                status = add(content, 'p', 'kk-order-preview__copy-status');

            status.setAttribute('role', 'status');

            this.getPreviewGroups(row).forEach(function (group) {
                var section = add(groupsNode, 'div', 'kk-order-preview__section'),
                    list;

                add(section, 'h2', 'kk-order-preview__heading', group.title);
                list = add(section, 'dl', 'kk-order-preview__details');

                group.fields.forEach(function (field) {
                    var term = add(list, 'div', 'kk-order-preview__field'),
                        description,
                        value,
                        button;

                    add(term, 'dt', 'kk-order-preview__label', field.label);
                    description = add(term, 'dd', 'kk-order-preview__description');
                    value = add(description, 'span', 'kk-order-preview__value', field.value);

                    if (field.copy) {
                        button = add(description, 'button', 'action-tertiary kk-order-preview__copy', $t('Copy'));
                        button.type = 'button';
                        button.setAttribute('aria-label', $t('Copy %1').replace('%1', function () {
                            return field.label;
                        }));
                        button.addEventListener('click', function () {
                            copy(value, field, status);
                        });
                    }
                });
            });
        },

        openPreview: function (row, event) {
            var self = this,
                order = text(row.increment_id);

            event.stopPropagation();

            if (this.previewTrigger) {
                return;
            }

            if (!this.previewModal) {
                this.initPreview();
            }

            this.previewTrigger = event.currentTarget;
            this.previewGrid = this.previewTrigger.closest('[data-role="grid-wrapper"]');
            this.previewContent.textContent = '';
            this.previewModal.setTitle(order ? $t('Order %1 preview').replace('%1', function () {
                return order;
            }) : $t('Order preview'));
            this.renderPreview(row);

            if (this.labelViewUrl && /^[1-9][0-9]*$/.test(text(row.entity_id))) {
                this.team = new Team({
                    container: this.previewContent,
                    orderId: row.entity_id,
                    viewUrl: this.labelViewUrl,
                    saveUrl: this.labelSaveUrl,
                    onSaved: function () {
                        var provider = self.source();

                        provider.storage().clearRequests();
                        provider.reload({refresh: true});
                    }
                });
            }

            this.previewTrigger.focus();
            this.previewModal.openModal();
            this.previewModal.modal.find('[data-role="closeBtn"]').trigger('focus');
        },

        closePreview: function () {
            var target = this.previewTrigger,
                grid = this.previewGrid;

            if (this.team) {
                this.team.dispose();
                this.team = null;
            }

            this.previewContent.textContent = '';
            this.previewTrigger = null;
            this.previewGrid = null;

            if (target && target.isConnected) {
                target.focus();

                return;
            }

            if (grid && grid.isConnected) {
                target = grid.querySelector('.kk-order-queue');

                if (!target) {
                    grid.setAttribute('tabindex', '-1');
                    target = grid;
                }

                target.focus();
            }
        }
    });
});
