<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit\Team;

use KramKit\OrderGrid\Controller\Adminhtml\Label\Save;
use KramKit\OrderGrid\Controller\Adminhtml\Label\View;
use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\Team\LabelAccess;
use KramKit\OrderGrid\Model\Team\LabelCatalog;
use KramKit\OrderGrid\Model\Team\LabelStorage;
use KramKit\OrderGrid\Model\Team\OrderScope;
use Magento\Backend\App\Action\Context;
use Magento\Backend\Model\Auth;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\DataObject;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\View\Element\UiComponent\DataProvider\CollectionFactory;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection;
use Magento\User\Model\User;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class LabelEndpointTest extends TestCase
{
    public function testCoreAndModulePermissionsGateLabelsAndTheAdditionalOperations(): void
    {
        foreach (['Magento_Sales::sales_order', 'Magento_Sales::actions_view', 'KramKit_OrderGrid::view',
            LabelAccess::VIEW] as $denied) {
            $access = $this->labelAccess($this->authorization($denied));
            self::assertFalse($access->canView());
            self::assertFalse($access->canManage());
            self::assertFalse($access->canViewHistory());
        }

        $access = $this->labelAccess($this->authorization(LabelAccess::MANAGE));
        self::assertTrue($access->canView());
        self::assertFalse($access->canManage());
        self::assertTrue($access->canViewHistory());
        self::assertFalse($this->labelAccess($this->authorization(LabelAccess::HISTORY))->canViewHistory());
    }

    public function testNativeOrdersReportMustContainTheRequestedOrder(): void
    {
        $liveOrder = $this->createMock(Select::class);
        $liveOrder->expects(self::exactly(2))->method('from')
            ->with(['kk_label_order' => 'prefixed_sales_order'], [new Expression('1')])
            ->willReturnSelf();
        $liveOrder->expects(self::exactly(2))->method('where')
            ->with('kk_label_order.entity_id = main_table.entity_id')->willReturnSelf();
        $liveOrder->method('__toString')->willReturn('SELECT 1 FROM prefixed_sales_order AS kk_label_order');
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($liveOrder);
        $gridSelect = $this->createMock(Select::class);
        $gridSelect->expects(self::exactly(2))->method('where')
            ->with('EXISTS (SELECT 1 FROM prefixed_sales_order AS kk_label_order)')->willReturnSelf();
        $grid = $this->createMock(Collection::class);
        $grid->method('getConnection')->willReturn($connection);
        $grid->method('getTable')->with('sales_order')->willReturn('prefixed_sales_order');
        $grid->method('getSelect')->willReturn($gridSelect);
        $grid->expects(self::exactly(2))->method('addFieldToFilter')->with('entity_id', ['eq' => 42]);
        $grid->expects(self::exactly(2))->method('setPageSize')->with(1);
        $grid->expects(self::exactly(2))->method('getFirstItem')->willReturnOnConsecutiveCalls(
            new DataObject(['entity_id' => '42']),
            new DataObject()
        );
        $factory = $this->createMock(CollectionFactory::class);
        $factory->expects(self::exactly(2))->method('getReport')
            ->with('sales_order_grid_data_source')->willReturn($grid);

        $scope = new OrderScope($factory);
        self::assertTrue($scope->contains(42));
        self::assertFalse($scope->contains(42));
    }

    public function testViewDoesNotReadLabelsForAnOrderOutsideTheNativeGridScope(): void
    {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturn('42');
        $authorization = $this->authorization();
        $json = $this->json(404, static fn (array $body): bool => array_keys($body) === ['message']);
        $storage = $this->createMock(LabelStorage::class);
        $storage->expects(self::never())->method('read');
        $storage->expects(self::never())->method('history');
        $scope = $this->createMock(OrderScope::class);
        $scope->expects(self::once())->method('contains')->with(42)->willReturn(false);

        $controller = new View($this->context($request, $authorization, $json), $this
            ->labelAccess($authorization), $storage, $scope, new NullLogger());
        self::assertSame($json, $controller->execute());
    }

    public function testViewOnlyReturnsLabelDataWithoutHistoryPermission(): void
    {
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturnMap([['order_id', null, '42'], ['include_history', null, '1']]);
        $authorization = $this->authorization(LabelAccess::HISTORY);
        $json = $this->json(200, static function (array $body): bool {
            self::assertSame(['labels', 'version', 'options', 'can_manage', 'can_view_history'], array_keys($body));
            self::assertSame(LabelCatalog::CODES, array_column($body['options'], 'code'));
            self::assertSame(['address'], $body['labels']);
            self::assertFalse($body['can_view_history']);
            return true;
        });
        $storage = $this->createMock(LabelStorage::class);
        $storage->method('isAvailable')->willReturn(true);
        $storage->expects(self::once())->method('read')->with(42)->willReturn(['labels' => ['address'],
            'version' => 3]);
        $storage->expects(self::never())->method('history');
        $scope = $this->createStub(OrderScope::class);
        $scope->method('contains')->willReturn(true);

        $controller = new View($this->context($request, $authorization, $json), $this
            ->labelAccess($authorization), $storage, $scope, new NullLogger());
        self::assertSame($json, $controller->execute());
    }

    public function testSaveRequiresAValidFormKeyInThePostBody(): void
    {
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn(true);
        $request->method('getParam')->willReturn('query-key');
        $request->method('getPostValue')->willReturn(null);
        $authorization = $this->authorization();
        $json = $this->json(403, static fn (array $body): bool => isset($body['message']));
        $storage = $this->createMock(LabelStorage::class);
        $storage->expects(self::never())->method('save');
        $scope = $this->createMock(OrderScope::class);
        $scope->expects(self::never())->method('contains');

        $controller = new Save($this->context($request, $authorization, $json), $this
            ->labelAccess($authorization), $storage, $scope, new NullLogger());
        self::assertSame($json, $controller->execute());
    }

    public function testSaveUsesTheSessionActorAndOnlyTheOrderAndLabelsFromThePostBody(): void
    {
        $request = $this->createStub(Http::class);
        $request->method('isPost')->willReturn(true);
        $request->method('getParam')->willReturn('valid-key');
        $request->method('getPostValue')->willReturnMap([
            ['form_key', null, 'valid-key'], ['order_id', null, '42'], ['version', null, '3'], ['labels', null, '[]'],
        ]);
        $authorization = $this->authorization();
        $json = $this->json(200, static fn (array $body): bool => $body === ['labels' => [], 'version' => 4]);
        $storage = $this->createMock(LabelStorage::class);
        $storage->method('isAvailable')->willReturn(true);
        $storage->expects(self::once())->method('save')->with(42, 3, [], 7, 'team-admin')
            ->willReturn(['labels' => [], 'version' => 4]);
        $scope = $this->createMock(OrderScope::class);
        $scope->expects(self::once())->method('contains')->with(42)->willReturn(true);
        $actor = $this->createStub(User::class);
        $actor->method('getId')->willReturn('7');
        $actor->method('getUserName')->willReturn('team-admin');

        $controller = new Save($this->context($request, $authorization, $json, $actor), $this
            ->labelAccess($authorization), $storage, $scope, new NullLogger());
        self::assertSame($json, $controller->execute());
    }

    private function json(int $status, callable $body): Json
    {
        $json = $this->createMock(Json::class);
        $json->expects(self::once())->method('setHttpResponseCode')->with($status)->willReturnSelf();
        $json->expects(self::once())->method('setHeader')->with('Cache-Control', 'private, no-store', true)
            ->willReturnSelf();
        $json->expects(self::once())->method('setData')->with(self::callback($body))->willReturnSelf();
        return $json;
    }

    private function authorization(?string $denied = null): AuthorizationInterface
    {
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')
            ->willReturnCallback(static fn (string $resource): bool => $resource !== $denied);
        return $authorization;
    }

    private function labelAccess(AuthorizationInterface $authorization): LabelAccess
    {
        $config = $this->createStub(ScopeConfigInterface::class);
        $config->method('isSetFlag')->willReturn(true);
        return new LabelAccess(
            new Access($config, $authorization, $this->createStub(LabelStorage::class)),
            $authorization
        );
    }

    private function context(
        Http $request,
        AuthorizationInterface $authorization,
        Json $json,
        ?User $actor = null
    ): Context {
        $auth = $this->createStub(Auth::class);
        $auth->method('getUser')->willReturn($actor);
        $formKey = $this->createStub(Validator::class);
        $formKey->method('validate')->willReturn(true);
        $factory = $this->createStub(ResultFactory::class);
        $factory->method('create')->willReturn($json);
        $context = $this->createStub(Context::class);
        $context->method('getRequest')->willReturn($request);
        $context->method('getResultFactory')->willReturn($factory);
        $context->method('getAuthorization')->willReturn($authorization);
        $context->method('getAuth')->willReturn($auth);
        $context->method('getFormKeyValidator')->willReturn($formKey);
        return $context;
    }
}
