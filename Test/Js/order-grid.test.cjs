const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const moduleRoot = path.resolve(__dirname, '../..');
const magentoRoot = process.env.MAGENTO_ROOT || [
    path.resolve(moduleRoot, '../../..'),
    path.resolve(moduleRoot, '../../../..')
].find(candidate => fs.existsSync(path.join(candidate, 'lib/web/underscore.js')));

assert.ok(magentoRoot, 'Set MAGENTO_ROOT to a Magento installation to run these tests.');
const assets = path.join(moduleRoot, 'view/adminhtml/web');
const magentoUi = path.join(magentoRoot, 'vendor/magento/module-ui/view/base/web');
const underscore = require(path.join(magentoRoot, 'lib/web/underscore.js'));
const translate = value => value;

function amd(filename, dependencies, globals = {}) {
    let result;
    const define = (names, factory) => {
        assert.ok(names.every(name => Object.hasOwn(dependencies, name)), filename);
        result = factory(...names.map(name => dependencies[name]));
    };

    vm.runInNewContext(fs.readFileSync(filename, 'utf8'), {...globals, define}, {filename});
    return result;
}

function component(superMethods = {}) {
    return {
        extend(definition) {
            return function create(config = {}) {
                return Object.assign({_super() {}}, definition, structuredClone(definition.defaults), superMethods, config);
            };
        }
    };
}

function merge(target, ...sources) {
    for (const source of sources) {
        for (const [key, value] of Object.entries(source)) {
            target[key] = value && Object.prototype.toString.call(value) === '[object Object]' ?
                merge(target[key] || {}, value) : value;
        }
    }

    return target;
}

const nativeStrings = amd(path.join(magentoRoot, 'lib/web/mage/utils/strings.js'), {underscore});
const jquery = Object.assign(() => ({}), {
    extend(deep, target, ...sources) {
        assert.equal(deep, true);
        return merge(target, ...sources);
    }
});
const nativeObjects = amd(path.join(magentoRoot, 'lib/web/mage/utils/objects.js'), {
    ko: {},
    jquery,
    underscore,
    'mage/utils/strings': nativeStrings
});
const utils = {...nativeStrings, ...nativeObjects};
const filtersFactory = amd(path.join(magentoUi, 'js/grid/filters/filters.js'), {
    underscore,
    mageUtils: utils,
    uiLayout: {},
    uiCollection: component(),
    'mage/translate': translate,
    jquery
});
const workViewsFactory = amd(path.join(assets, 'js/workviews.js'), {
    underscore,
    mageUtils: utils,
    'mage/translate': translate,
    uiElement: component(),
    uiRegistry: {get: key => components.get(key)}
}, {
    document: {getElementById: () => null}
});
const components = new Map();
const plain = value => JSON.parse(JSON.stringify(value));

function initializeViews(initial = {}, omitted = [], sharedPresets = []) {
    const names = [
        'kk_queue', 'kk_dispatch', 'kk_deadline', 'kk_age_hours',
        'kk_tracking_status', 'kk_tracking', 'kk_shipments', 'kk_shipment_pattern', 'kk_tracking_gaps', 'status',
        'kk_paid', 'kk_balance', 'kk_currency', 'kk_products', 'kk_skus',
        'kk_fulfillment', 'kk_remaining_qty', 'kk_remaining_skus'
    ].filter(name => !omitted.includes(name));
    const columns = names.map(index => ({
        index,
        visible: index === 'status',
        set(key, value) {
            this[key] = value;
        }
    }));
    const filters = filtersFactory({
        applied: utils.extend({placeholder: true}, initial),
        filters: utils.extend({placeholder: true}, initial),
        trigger(name) {
            this.lastEvent = name;
        },
        set(key, value) {
            this[key] = value;
            if (key === 'applied') {
                this.cancel();
                views.retainOwnership(value);
            }
        }
    });
    const views = workViewsFactory({
        filtersProvider: 'filters',
        columnsProvider: 'columns',
        filters: names.concat(['kk_exact_orders', 'kk_exact_skus', 'kk_exact_tracking']).map(index => ({index, label: index})),
        columns,
        sharedPresets
    });

    views.initialize();
    components.set('filters', filters);
    return {filters, columns, views};
}

test('native Knockout template paths and split-shipment filters are available', () => {
    for (const filename of ['grid/cells/queue', 'grid/workviews']) {
        assert.ok(fs.existsSync(path.join(assets, 'template', filename + '.html')));
    }
    const {filters, views} = initializeViews({store_id: '1'});
    views.applyPreset(views.presets.find(item => item.id === 'split-shipments'));
    assert.equal(filters.applied.kk_shipment_pattern, 'split');
    assert.equal(views.findColumn('kk_tracking_gaps').visible, true);
    views.resetWorkFilters();
    assert.deepEqual(plain(filters.applied), {placeholder: true, store_id: '1'});
});

test('work views preserve native filters and do not erase a manually changed work criterion', () => {
    const native = {store_id: '3', created_at: {from: '12/01/2026'}, status: 'processing'};
    const {filters, views} = initializeViews(native);
    views.applyPreset(views.presets.find(preset => preset.id === 'dispatch-overdue'));
    assert.deepEqual(plain(filters.applied), {placeholder: true, ...native, kk_dispatch: 'overdue'});
    assert.equal(views.findColumn('kk_deadline').visible, true);

    views.applyPreset(views.presets.find(preset => preset.id === 'due-soon'));
    assert.deepEqual(plain(filters.applied), {placeholder: true, ...native, kk_dispatch: 'soon'});

    filters.setData({...filters.applied, kk_dispatch: 'awaiting'}).apply();
    views.applyPreset(views.presets.find(preset => preset.id === 'dispatch-overdue'));
    assert.match(views.message, /Clear the active/);
    views.resetWorkFilters();
    assert.deepEqual(plain(filters.applied), {placeholder: true, ...native, kk_dispatch: 'awaiting'});
});

test('work view reset preserves an identical manual filter, and respects pending drafts', () => {
    const {filters, views} = initializeViews({kk_tracking_status: 'missing', store_id: '3'});
    const preset = views.presets.find(item => item.id === 'missing-tracking');

    views.applyPreset(preset);
    views.resetWorkFilters();
    assert.equal(filters.applied.kk_tracking_status, 'missing');

    filters.setData({store_id: '6'}, true);
    views.applyPreset(views.presets.find(item => item.id === 'due-soon'));
    assert.match(views.message, /Apply or cancel/);
    assert.equal(filters.filters.store_id, '6');
    assert.equal(filters.applied.store_id, '3');
});

test('basic role can use tracking and payment presets and denied product data stays out', () => {
    const {filters, views} = initializeViews({}, [
        'kk_tracking', 'kk_shipments', 'kk_paid', 'kk_balance', 'kk_skus', 'kk_products'
    ]);
    const tracking = views.presets.find(item => item.id === 'missing-tracking');
    const finance = views.presets.find(item => item.id === 'payment-review');
    const products = views.presets.find(item => item.id === 'product-lookup');

    assert.equal(views.isAvailable(products), false);
    assert.equal(views.isAvailable(tracking), true);
    assert.equal(views.isAvailable(finance), true);

    views.applyPreset(tracking);
    assert.equal(filters.applied.kk_tracking_status, 'missing');
    views.applyPreset(finance);
    assert.equal(filters.applied.kk_queue, 'review');
    views.resetWorkFilters();
    assert.deepEqual(plain(filters.applied), {placeholder: true});
});

test('product lookup opens the native SKU filter and leaves the current work view applied', () => {
    const {filters, views} = initializeViews({kk_queue: 'hold'});
    views.applyPreset(views.presets.find(item => item.id === 'product-lookup'));
    assert.equal(filters.lastEvent, 'open');
    assert.equal(views.findColumn('kk_skus').visible, true);
    assert.equal(views.findColumn('kk_products').visible, true);
    assert.equal(filters.applied.kk_queue, 'hold');
});

test('shared presets require available criteria and do not clear a saved bookmark filter', () => {
    const {filters, views} = initializeViews({}, [], [
        {id: 'intake', label: 'Intake', columns: ['kk_dispatch'], filters: {kk_dispatch: 'awaiting'}},
        {id: 'broken', label: 'Broken', columns: [], filters: {kk_dispatch: ' '}}
    ]);
    const shared = views.presets.find(item => item.id === 'intake');

    assert.equal(views.presets.some(item => item.id === 'broken'), false);
    views.applyPreset(shared);
    assert.equal(filters.applied.kk_dispatch, 'awaiting');
    views.forgetOwnership();
    views.resetWorkFilters();
    assert.equal(filters.applied.kk_dispatch, 'awaiting');
});

test('preview uses the native select labels and omits missing and restricted fields', () => {
    const createSelect = amd(path.join(magentoUi, 'js/grid/columns/select.js'), {
        underscore,
        './column': {
            extend(methods) {
                return {
                    extend: queue => config => ({...methods, ...queue, ...config}),
                    select(index, options) {
                        return {
                            ...methods,
                            options,
                            getLabel(row) {
                                return methods.getLabel.call({...this, _super: () => row[index]});
                            }
                        };
                    }
                };
            }
        }
    });
    const listing = {
        kk_labels: createSelect.select('kk_labels', [
            {value: 'damaged', label: 'Beschädigt'},
            {value: 'held', label: 'Angehalten'}
        ]),
        kk_order_type: createSelect.select('kk_order_type', [{value: 'guest', label: 'Gast'}]),
        kk_fulfillment: createSelect.select('kk_fulfillment', [{value: 'partial', label: 'Partial'}]),
        kk_remaining_qty: {},
        kk_remaining_skus: {},
        kk_age_hours: {},
        kk_deadline: {},
        kk_products: {},
        kk_skus: {}
    };
    const createQueue = amd(path.join(assets, 'js/queue.js'), {
        jquery,
        uiRegistry: {get: () => ({getChild: key => listing[key]})},
        'mage/translate': translate,
        'Magento_Ui/js/grid/columns/select': createSelect,
        'Magento_Ui/js/modal/modal': null,
        'KramKit_OrderGrid/js/team': null
    });
    const instance = createQueue({
        getLabel: row => row.kk_queue,
        previewColumnsProvider: 'listing'
    });
    const groups = instance.getPreviewGroups({
        kk_fulfillment: 'partial',
        kk_remaining_qty: 2,
        kk_remaining_skus: 'SKU-1',
        kk_labels: 'held,damaged',
        kk_order_type: 'guest',
        kk_age_hours: 0,
        kk_deadline: '2026-12-26 10:30:00',
        kk_tracking: 'restricted',
        kk_skus: '<img src=example onerror=alert(1)>'
    });
    const fields = plain(groups).flatMap(group => group.fields);

    assert.ok(fields.some(field => field.label === 'Team labels' && field.value === 'Beschädigt, Angehalten'));
    assert.ok(fields.some(field => field.label === 'Fulfillment progress' && field.value === 'Partial'));
    assert.ok(fields.some(field => field.label === 'Qty left to ship' && field.value === '2'));
    assert.ok(fields.some(field => field.label === 'SKUs left to ship' && field.value === 'SKU-1' && field.copy));
    assert.ok(fields.some(field => field.label === 'Checkout type' && field.value === 'Gast'));
    assert.ok(fields.some(field => field.label === 'Order age (h)' && field.value === '0'));
    assert.ok(fields.some(field => field.label.includes('(UTC)') && field.value === '2026-12-26 10:30:00'));
    assert.ok(fields.some(field => field.copy && field.value === '<img src=example onerror=alert(1)>'));
    assert.equal(fields.some(field => field.label === 'Products' || field.value === 'restricted'), false);
    assert.match(instance.getBadgeLabel({kk_queue: 'On hold', increment_id: '$&1001'}), /^On hold.*\$&1001$/);

    let stopped = false;
    assert.equal(instance.keepButtonKey({key: 'Enter', stopPropagation() { stopped = true; }}), true);
    assert.equal(stopped, true);
});

test('Team sends a versioned clear and requires a reload after a stale save', () => {
    let options;
    let onFailure;
    const Team = amd(path.join(assets, 'js/team.js'), {
        jquery: {
            ajax(config) {
                options = config;
                return {
                    done() {
                        return this;
                    },
                    fail(callback) {
                        onFailure = callback;
                        return this;
                    }
                };
            }
        },
        'mage/translate': translate
    }, {document: {}, window: {FORM_KEY: 'admin-form-key'}});
    const panel = Object.assign(Object.create(Team.prototype), {
        choices: {},
        data: {version: 7, labels: ['held']},
        orderId: 135,
        saveButton: {},
        reloadButton: {hidden: true},
        saveUrl: 'https://admin.example/save',
        selectedLabels: () => [],
        status: {}
    });

    panel.save();
    assert.equal(options.type, 'POST');
    assert.deepEqual(plain(options.data), {
        form_key: 'admin-form-key',
        labels: '[]',
        order_id: 135,
        version: 7
    });
    onFailure({status: 409});
    assert.equal(panel.stale, true);
    assert.equal(panel.saveButton.disabled, true);
    assert.equal(panel.reloadButton.hidden, false);
    assert.match(panel.status.textContent, /Reload labels/);
    options = null;
    panel.save();
    assert.equal(options, null);
});

test('refresh requests fresh orders without applying or discarding filter drafts', () => {
    const {filters, views} = initializeViews({store_id: '3'});
    const callbacks = {};
    let options;
    filters.provider = 'source';
    filters.setData({store_id: '6'}, true);
    components.set('source', {
        reload(value) {
            options = value;
            return {
                done(callback) { callbacks.done = callback; return this; },
                fail(callback) { callbacks.fail = callback; return this; },
                always(callback) { callbacks.always = callback; return this; }
            };
        }
    });

    views.refreshOrders();
    assert.equal(options.refresh, true);
    assert.equal(views.refreshing, true);
    assert.equal(filters.filters.store_id, '6');
    assert.equal(filters.applied.store_id, '3');
    callbacks.done();
    callbacks.always();
    assert.equal(views.refreshing, false);
    assert.equal(views.message, 'Orders refreshed.');
    views.refreshOrders();
    callbacks.fail();
    callbacks.always();
    assert.equal(views.message, 'Orders could not be refreshed.');
});

test('an ambiguous server failure requires label reload before retry', () => {
    let fail;
    const Team = amd(path.join(assets, 'js/team.js'), {
        jquery: {ajax: () => ({done() { return this; }, fail(callback) { fail = callback; return this; }})},
        'mage/translate': translate
    }, {document: {}, window: {FORM_KEY: 'key'}});
    const panel = Object.assign(Object.create(Team.prototype), {
        choices: {}, data: {version: 2, labels: []}, orderId: 1,
        saveButton: {}, reloadButton: {}, saveUrl: '/save',
        selectedLabels: () => ['held'], status: {}
    });
    panel.save();
    fail({status: 500});
    assert.equal(panel.stale, true);
    assert.equal(panel.saveButton.disabled, true);
    assert.equal(panel.reloadButton.hidden, false);
});


test('partial shipments and standalone order list preserve manual filters', () => {
    const {filters, views} = initializeViews({store_id: '3'});
    const partial = views.presets.find(item => item.id === 'partial-shipments');
    const orderList = views.presets.find(item => item.id === 'order-list');

    assert.equal(views.isAvailable(partial), true);
    views.applyPreset(partial);
    assert.equal(filters.applied.kk_fulfillment, 'partial');
    assert.equal(views.findColumn('kk_remaining_skus').visible, true);
    assert.equal(views.isAvailable(orderList), true);
    views.applyPreset(orderList);
    assert.equal(filters.lastEvent, 'open');
    assert.match(views.message, /50 exact order numbers/);
    assert.equal(filters.applied.kk_fulfillment, 'partial');
    assert.equal(filters.applied.store_id, '3');
});

test('shared work views are grouped separately from built-in views', () => {
    const {views} = initializeViews({}, [], [
        {id: 'team-view', label: 'Team view', columns: [], filters: {status: 'processing'}}
    ]);
    assert.equal(views.sharedCount, 1);
    assert.equal(views.presets.find(item => item.id === 'team-view').shared, true);
    assert.equal(Boolean(views.presets.find(item => item.id === 'partial-shipments').shared), false);
});
