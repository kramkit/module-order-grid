<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit\Export;

use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\Export\OrderWorkbook;
use KramKit\OrderGrid\Plugin\OrderXmlExport;
use Magento\Framework\Api\Search\SearchCriteria;
use Magento\Framework\Api\SortOrder;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProvider;
use Magento\Framework\View\Element\UiComponent\DataProvider\DataProviderInterface;
use Magento\Framework\View\Element\UiComponent\DataProvider\Document;
use Magento\Framework\View\Element\UiComponentInterface;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;
use Magento\Ui\Component\MassAction\Filter;
use Magento\Ui\Model\Export\ConvertToXml;
use Magento\Ui\Model\Export\MetadataProvider;
use PHPUnit\Framework\Attributes\DataProvider as Provider;
use PHPUnit\Framework\TestCase;

class OrderXmlExportTest extends TestCase
{
    private const RESULT = ['type' => 'filename', 'value' => 'export/orders.xml', 'rm' => true];

    #[Provider('fallbackConditions')]
    public function testUnrelatedDisabledAndReplacementGridsKeepMagentoExport(
        string $namespace,
        bool $allowed,
        bool $loadComponent
    ): void {
        $selection = $this->createMock(Filter::class);
        $selection->expects(self::never())->method('prepareComponent');
        $selection->expects(self::never())->method('applySelectionOnTargetProvider');
        $selection->expects($loadComponent ? self::once() : self::never())->method('getComponent')
            ->willReturn($this->component($this->createStub(DataProviderInterface::class)));
        $workbook = $this->createMock(OrderWorkbook::class);
        $workbook->expects(self::never())->method('write');
        $metadata = $this->createStub(MetadataProvider::class);
        $plugin = $this->plugin($namespace, $allowed, $selection, $metadata, $workbook);

        self::assertSame(
            self::RESULT,
            $plugin->aroundGetXmlFile($this->createStub(ConvertToXml::class), static fn (): array => self::RESULT)
        );
    }

    public static function fallbackConditions(): iterable
    {
        yield 'unrelated grid' => ['sales_invoice_grid', true, false];
        yield 'enhancements unavailable' => ['sales_order_grid', false, false];
        yield 'replacement provider' => ['sales_order_grid', true, true];
    }

    public function testNativeRowsAreReadPageByPageWithSelectionDatesAndExistingSort(): void
    {
        $sort = new SortOrder([SortOrder::FIELD => 'created_at', SortOrder::DIRECTION => 'DESC']);
        $criteria = (new SearchCriteria())->setCurrentPage(4)->setPageSize(30)->setSortOrders([$sort]);
        $first = $this->createStub(Document::class);
        $second = $this->createStub(Document::class);
        $last = $this->createStub(Document::class);
        $pageOne = $this->createMock(Collection::class);
        $pageOne->expects(self::once())->method('getTotalCount')->willReturn(201);
        $pageOne->method('getItems')->willReturn([$first, ...array_fill(0, 199, $second)]);
        $pageTwo = $this->createMock(Collection::class);
        $pageTwo->expects(self::never())->method('getTotalCount');
        $pageTwo->method('getItems')->willReturn([$last]);
        $provider = $this->createMock(DataProvider::class);
        $provider->method('getName')->willReturn('sales_order_grid_data_source');
        $provider->method('getSearchCriteria')->willReturn($criteria);
        $selectionApplied = false;
        $pages = [];
        $provider->expects(self::exactly(2))->method('getSearchResult')->willReturnCallback(
            static function () use ($criteria, $sort, $pageOne, $pageTwo, &$pages, &$selectionApplied): Collection {
                self::assertTrue($selectionApplied);
                self::assertSame(200, $criteria->getPageSize());
                self::assertSame([$sort], $criteria->getSortOrders());
                $pages[] = $criteria->getCurrentPage();
                return count($pages) === 1 ? $pageOne : $pageTwo;
            }
        );
        $component = $this->component($provider);
        $selection = $this->createMock(Filter::class);
        $selection->method('getComponent')->willReturn($component);
        $selection->expects(self::once())->method('prepareComponent')->with($component);
        $selection->expects(self::once())->method('applySelectionOnTargetProvider')->willReturnCallback(
            static function () use (&$selectionApplied): void {
                $selectionApplied = true;
            }
        );
        $metadata = $this->createMock(MetadataProvider::class);
        $metadata->method('getHeaders')->willReturn(['ID']);
        $metadata->method('getFields')->willReturn(['increment_id']);
        $metadata->expects(self::exactly(201))->method('convertDate')->with(self::anything(), 'sales_order_grid');
        $converter = $this->createMock(ConvertToXml::class);
        $converter->expects(self::exactly(201))->method('getRowData')->willReturnCallback(
            static fn (Document $document): array => match ($document) {
                $first => ['001'],
                $second => ['002'],
                $last => ['201'],
            }
        );
        $workbook = $this->createMock(OrderWorkbook::class);
        $workbook->expects(self::once())->method('write')->willReturnCallback(
            static function (array $headers, array $fields, iterable $rows): array {
                self::assertSame(['ID'], $headers);
                self::assertSame(['increment_id'], $fields);
                self::assertSame([['001'], ...array_fill(0, 199, ['002']), ['201']], iterator_to_array($rows));
                return self::RESULT;
            }
        );
        $result = $this->plugin('sales_order_grid', true, $selection, $metadata, $workbook)
            ->aroundGetXmlFile($converter, static fn (): array => self::fail('Magento fallback was called.'));

        self::assertSame(self::RESULT, $result);
        self::assertSame([1, 2], $pages);
        self::assertSame(4, $criteria->getCurrentPage());
        self::assertSame(30, $criteria->getPageSize());
        self::assertSame([$sort], $criteria->getSortOrders());
    }

    public function testUnexpectedlyShortPageFailsTheExport(): void
    {
        $criteria = new SearchCriteria();
        $result = $this->createStub(Collection::class);
        $result->method('getTotalCount')->willReturn(3);
        $result->method('getItems')->willReturn([]);
        $provider = $this->createStub(DataProvider::class);
        $provider->method('getName')->willReturn('sales_order_grid_data_source');
        $provider->method('getSearchCriteria')->willReturn($criteria);
        $provider->method('getSearchResult')->willReturn($result);
        $selection = $this->createStub(Filter::class);
        $selection->method('getComponent')->willReturn($this->component($provider));
        $metadata = $this->createStub(MetadataProvider::class);
        $workbook = $this->createStub(OrderWorkbook::class);
        $workbook->method('write')->willReturnCallback(
            static fn (array $headers, array $fields, iterable $rows): array => iterator_to_array($rows)
        );
        $plugin = $this->plugin('sales_order_grid', true, $selection, $metadata, $workbook);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('The order selection changed during export.');
        $plugin->aroundGetXmlFile(
            $this->createStub(ConvertToXml::class),
            static fn (): array => self::fail('Magento fallback was called.')
        );
    }

    private function plugin(
        string $namespace,
        bool $allowed,
        Filter $selection,
        MetadataProvider $metadata,
        OrderWorkbook $workbook
    ): OrderXmlExport {
        $request = $this->createStub(RequestInterface::class);
        $request->method('getParam')->willReturn($namespace);
        $access = $this->createStub(Access::class);
        $access->method('isAllowed')->willReturn($allowed);
        return new OrderXmlExport($request, $access, $selection, $metadata, $workbook);
    }

    private function component(DataProviderInterface $provider): UiComponentInterface
    {
        $context = $this->createStub(ContextInterface::class);
        $context->method('getDataProvider')->willReturn($provider);
        $component = $this->createStub(UiComponentInterface::class);
        $component->method('getName')->willReturn('sales_order_grid');
        $component->method('getContext')->willReturn($context);
        return $component;
    }
}
