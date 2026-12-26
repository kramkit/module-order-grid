<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit;

use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\DispatchTargets;
use KramKit\OrderGrid\Model\Fulfillment;
use KramKit\OrderGrid\Model\GridQuery;
use KramKit\OrderGrid\Model\ReferenceList;
use KramKit\OrderGrid\Model\Team\LabelAccess;
use KramKit\OrderGrid\Model\Team\LabelStorage;
use KramKit\OrderGrid\Model\WorkViews;
use KramKit\OrderGrid\Plugin\ColumnAccess;
use KramKit\OrderGrid\Plugin\OrderReport;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Ui\Config\Data;
use Magento\Ui\Model\Export\ConvertToCsv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AccessTest extends TestCase
{
    public function testAllRequiredPermissionsAndGlobalSwitchAreEnforced(): void
    {
        foreach (['Magento_Sales::sales_order', 'Magento_Sales::actions_view',
            'KramKit_OrderGrid::view'] as $resource) {
            $access = $this->access(true, [$resource]);
            self::assertFalse($access->isAllowed());
            self::assertSame([], $access->fields());
        }

        self::assertFalse($this->access(false)->isAllowed());
        self::assertSame([], $this->access(false)->fields());
        self::assertTrue($this->access(true)->isAllowed());
        self::assertSame(Access::FIELDS, $this->access(true)->fields());
    }

    public function testDeniedColumnsAndWorkViewsAreRemovedBeforePreparingTheGrid(): void
    {
        $xml = simplexml_load_file(dirname(__DIR__, 2) . '/view/adminhtml/ui_component/sales_order_grid.xml');
        $fields = [];
        foreach ($xml->columns->column as $column) {
            $fields[] = (string) $column['name'];
        }

        self::assertSame(Access::FIELDS, $fields);

        $config = $this->gridConfig();
        $data = $this->createStub(Data::class);
        $plugin = $this->columnPlugin(false);
        $filtered = $plugin->afterGet($data, $config, 'sales_order_grid');

        self::assertSame(
            ['status', 'third_party'],
            array_keys($filtered['children']['sales_order_columns']['children'])
        );
        $toolbar = $filtered['children']['listing_top']['children'];
        self::assertSame(['bookmarks', 'listing_filters'], array_keys($toolbar));
        self::assertSame(['status'], array_keys($toolbar['listing_filters']['children']));
        self::assertSame(
            $config['children']['sales_order_grid_data_source'],
            $filtered['children']['sales_order_grid_data_source']
        );
        self::assertSame($config, $plugin->afterGet($data, $config, 'sales_invoice_grid'));
    }

    public function testEnhancedGridRefreshesRowsWithoutDroppingNativeStorageConfiguration(): void
    {
        $config = $this->columnPlugin(true)->afterGet(
            $this->createStub(Data::class),
            $this->gridConfig(),
            'sales_order_grid'
        );
        $provider = $config['children']['sales_order_grid_data_source']['arguments']['data']['config'];

        self::assertSame(['indexField' => 'entity_id', 'cacheRequests' => false], $provider['storageConfig']);
    }

    #[DataProvider('granularPermissions')]
    public function testGranularPermissionRemovesOnlyProtectedFields(string $resource, array $unavailable): void
    {
        $access = $this->access(true, [$resource]);
        $expected = array_values(array_diff(Access::FIELDS, $unavailable));

        self::assertTrue($access->isAllowed());
        self::assertSame($expected, $access->fields());

        $configured = $this->columnPlugin(true, [$resource])->afterGet(
            $this->createStub(Data::class),
            $this->gridConfig(),
            'sales_order_grid'
        );

        self::assertSame(
            ['status', 'third_party', ...$expected],
            array_keys($configured['children']['sales_order_columns']['children'])
        );
        self::assertSame(
            ['status', ...array_keys(array_intersect(Access::REFERENCE_FILTERS, $expected))],
            array_keys($configured['children']['listing_top']['children']['listing_filters']['children'])
        );
    }

    public static function granularPermissions(): iterable
    {
        yield 'finance' => ['KramKit_OrderGrid::finance', ['kk_paid', 'kk_balance', 'kk_tax', 'kk_discount',
            'kk_coupon']];
        yield 'items' => ['KramKit_OrderGrid::items', [
            'kk_skus', 'kk_products', 'kk_fulfillment', 'kk_remaining_qty', 'kk_remaining_skus',
        ]];
        yield 'tracking' => ['KramKit_OrderGrid::tracking', ['kk_tracking', 'kk_shipment_tracking']];
        yield 'destination' => ['KramKit_OrderGrid::destination', ['kk_country', 'kk_destination_city',
            'kk_postcode', 'kk_company']];
        yield 'enhanced documents' => ['KramKit_OrderGrid::documents', ['kk_invoices', 'kk_shipments',
            'kk_creditmemos', 'kk_shipment_pattern', 'kk_tracking_gaps', 'kk_shipment_tracking']];
        yield 'native invoices' => ['Magento_Sales::sales_invoice', ['kk_invoices']];
        yield 'native credit memos' => ['Magento_Sales::sales_creditmemo', ['kk_creditmemos']];
        yield 'native shipments' => ['Magento_Sales::shipment', [
            'kk_shipments', 'kk_tracking', 'kk_shipment_pattern', 'kk_tracking_gaps', 'kk_shipment_tracking',
            'kk_fulfillment', 'kk_remaining_qty', 'kk_remaining_skus',
        ]];
        yield 'team labels' => [LabelAccess::VIEW, ['kk_labels']];
    }

    public function testTeamMetadataRequiresAvailableStorageAndWriteAccess(): void
    {
        $config = $this->gridConfig();
        $data = $this->createStub(Data::class);
        $shared = '[{"label":"Priority dispatch","columns":["kk_queue"],"filters":{"kk_labels":"priority"}}]';
        $missingSchema = $this->columnPlugin(true, [], false, $shared)->afterGet($data, $config, 'sales_order_grid');
        $deniedLabels = $this->columnPlugin(true, [LabelAccess::VIEW], true, $shared)
            ->afterGet($data, $config, 'sales_order_grid');

        self::assertSame($missingSchema, $deniedLabels);
        self::assertSame(
            array_values(array_diff(Access::FIELDS, ['kk_labels'])),
            $this->access(true, [], false)->fields()
        );
        $columns = $missingSchema['children']['sales_order_columns']['children'];
        self::assertArrayNotHasKey('kk_labels', $columns);
        self::assertArrayNotHasKey('labelViewUrl', $columns['kk_queue']['arguments']['data']['config']);
        self::assertArrayNotHasKey('labelSaveUrl', $columns['kk_queue']['arguments']['data']['config']);
        self::assertSame(
            [],
            $missingSchema['children']['listing_top']['children']['kk_workviews']['arguments']['data']
                ['config']['sharedPresets']
        );

        $viewer = $this->columnPlugin(true, [LabelAccess::MANAGE], true, $shared)
            ->afterGet($data, $config, 'sales_order_grid');
        $editor = $this->columnPlugin(true, [], true, $shared)->afterGet($data, $config, 'sales_order_grid');
        $viewerQueue = $viewer['children']['sales_order_columns']['children']['kk_queue']['arguments']
            ['data']['config'];
        $editorQueue = $editor['children']['sales_order_columns']['children']['kk_queue']['arguments']
            ['data']['config'];

        self::assertArrayHasKey('kk_labels', $viewer['children']['sales_order_columns']['children']);
        self::assertSame('https://admin.example/kramkit_ordergrid/label/view', $viewerQueue['labelViewUrl']);
        self::assertArrayNotHasKey('labelSaveUrl', $viewerQueue);
        self::assertSame($viewerQueue['labelViewUrl'], $editorQueue['labelViewUrl']);
        self::assertSame('https://admin.example/kramkit_ordergrid/label/save', $editorQueue['labelSaveUrl']);
        $views = $viewer['children']['listing_top']['children']['kk_workviews']['arguments']['data']
            ['config']['sharedPresets'];
        self::assertSame(['kk_labels' => 'priority'], $views[0]['filters']);
        self::assertSame([], $config['children']['sales_order_columns']['children']['kk_queue']['arguments']
            ['data']['config']);
    }

    #[DataProvider('unavailableFilters')]
    public function testStaleFiltersCannotExpandSelectionAfterAccessLoss(
        bool $enabled,
        array $denied,
        bool $labelsAvailable,
        string $field,
        string $value
    ): void {
        $plugin = $this->reportPlugin(
            $this->access($enabled, $denied, $labelsAvailable),
            ['status' => 'processing', $field => $value]
        );
        $factory = $this->createStub(CollectionFactory::class);
        $grid = $this->createMock(Collection::class);
        $grid->expects(self::never())->method('getFlag');
        $grid->expects(self::never())->method('getSelect');

        self::assertSame($grid, $plugin->afterGetReport($factory, $grid, 'sales_invoice_grid_data_source'));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Enhanced order filters are unavailable.');
        $plugin->afterGetReport($factory, $grid, 'sales_order_grid_data_source');
    }

    public static function unavailableFilters(): iterable
    {
        yield 'module disabled' => [false, [], true, 'kk_dispatch', 'overdue'];
        yield 'order access removed' => [true, ['Magento_Sales::actions_view'], true, 'kk_queue', 'hold'];
        yield 'item permission removed' => [true, ['KramKit_OrderGrid::items'], true, 'kk_skus', 'KIT'];
        yield 'native shipping permission removed' => [true, ['Magento_Sales::shipment'], true, 'kk_tracking', 'ABC'];
        yield 'label permission removed' => [true, [LabelAccess::VIEW], true, 'kk_labels', 'priority'];
        yield 'label schema unavailable' => [true, [], false, 'kk_labels', 'priority'];
        yield 'order references disabled' => [false, [], true, 'kk_exact_orders', '000000013'];
        yield 'SKU references denied' => [true, ['KramKit_OrderGrid::items'], true, 'kk_exact_skus', 'KIT'];
        yield 'tracking references denied' => [true, ['Magento_Sales::shipment'], true, 'kk_exact_tracking', 'ABC'];
    }

    public function testAvailableCriteriaAndNativeFiltersStillPassThrough(): void
    {
        $grid = $this->createMock(Collection::class);
        $grid->expects(self::once())->method('getFlag')->with(GridQuery::ACTIVE)->willReturn(true);
        $grid->expects(self::never())->method('getSelect');
        $filters = ['status' => 'processing', 'kk_tracking_status' => 'missing'];
        $plugin = $this->reportPlugin($this->access(true, ['KramKit_OrderGrid::tracking']), $filters);

        self::assertSame(
            $grid,
            $plugin->afterGetReport($this->createStub(CollectionFactory::class), $grid, 'sales_order_grid_data_source')
        );
    }

    public function testRestrictedFilterModifiersCannotBeSilentlyDropped(): void
    {
        $plugin = $this->reportPlugin($this->access(true, [LabelAccess::VIEW]), [], [
            'status' => ['condition_type' => 'eq', 'value' => 'processing'],
            'kk_labels' => ['condition_type' => 'eq', 'value' => 'priority'],
        ]);
        $grid = $this->createMock(Collection::class);
        $grid->expects(self::never())->method('getFlag');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Enhanced order filters are unavailable.');
        $plugin->afterGetReport($this->createStub(CollectionFactory::class), $grid, 'sales_order_grid_data_source');
    }

    public function testCsvChecksRoleBeforeOpeningTheNativeFile(): void
    {
        $access = $this->access(true, ['KramKit_OrderGrid::items']);
        $filters = ['kk_exact_skus' => 'KIT'];
        $csv = $this->createStub(ConvertToCsv::class);
        $this->reportPlugin($access, $filters, [], 'sales_invoice_grid')->beforeGetCsvFile($csv);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Enhanced order filters are unavailable.');
        $this->reportPlugin($access, $filters)->beforeGetCsvFile($csv);
    }

    public function testCsvRejectsMalformedListsBeforeOpeningTheNativeFile(): void
    {
        $csv = $this->createStub(ConvertToCsv::class);
        $this->reportPlugin($this->access(true), ['kk_exact_orders' => '0001,0002'])->beforeGetCsvFile($csv);
        $this->expectException(LocalizedException::class);
        $this->reportPlugin($this->access(true), ['kk_exact_orders' => '0001,,0002'])->beforeGetCsvFile($csv);
    }

    private function gridConfig(): array
    {
        return ['children' => [
            'sales_order_grid_data_source' => ['arguments' => ['data' => ['config' => [
                'storageConfig' => ['indexField' => 'entity_id'],
            ]]]],
            'sales_order_columns' => ['children' => [
                'status' => [],
                'third_party' => [],
                'kk_queue' => ['arguments' => ['data' => ['config' => []]]],
            ] + array_fill_keys(Access::FIELDS, [])],
            'listing_top' => ['children' => [
                'bookmarks' => [],
                'listing_filters' => ['children' => ['status' => []]
                    + array_fill_keys(array_keys(Access::REFERENCE_FILTERS), [])],
                'kk_workviews' => ['arguments' => ['data' => ['config' => []]]],
            ]],
        ]];
    }

    private function access(bool $enabled, array $denied = [], bool $labelsAvailable = true): Access
    {
        return new Access($this->config($enabled), $this->authorization($denied), $this
            ->labelStorage($labelsAvailable));
    }

    private function columnPlugin(
        bool $enabled,
        array $denied = [],
        bool $labelsAvailable = true,
        string $sharedViews = ''
    ): ColumnAccess {
        $config = $this->config($enabled, $sharedViews);
        $authorization = $this->authorization($denied);
        $access = new Access($config, $authorization, $this->labelStorage($labelsAvailable));
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(
            static fn (string $route): string => 'https://admin.example/' . $route
        );

        return new ColumnAccess($access, $config, new WorkViews(), new LabelAccess($access, $authorization), $url);
    }

    private function config(bool $enabled, string $sharedViews = ''): ScopeConfigInterface
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn($enabled);
        $config->method('getValue')->willReturn($sharedViews);
        return $config;
    }

    private function authorization(array $denied): AuthorizationInterface
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => !in_array($resource, $denied, true)
        );
        return $authorization;
    }

    private function labelStorage(bool $available): LabelStorage
    {
        $storage = $this->createStub(LabelStorage::class);
        $storage->method('isAvailable')->willReturn($available);
        return $storage;
    }

    private function reportPlugin(
        Access $access,
        array $filters,
        array $filterModifiers = [],
        string $namespace = 'sales_order_grid'
    ): OrderReport {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturnCallback(
            static fn (string $parameter): mixed => match ($parameter) {
                'namespace' => $namespace,
                'filters' => $filters,
                'filters_modifier' => $filterModifiers,
                default => null,
            }
        );
        $query = new GridQuery(
            new DispatchTargets($this->config(true), $this->createStub(StoreManagerInterface::class)),
            $this->createStub(Fulfillment::class)
        );
        return new OrderReport($access, $query, $request, new ReferenceList());
    }
}
