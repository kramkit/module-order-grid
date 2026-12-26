<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Controller\Adminhtml\Label;

use KramKit\OrderGrid\Model\Team\LabelAccess;
use KramKit\OrderGrid\Model\Team\LabelCatalog;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;

class View extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = LabelAccess::VIEW;

    /**
     * Return the order's labels and any requested history allowed by the current role.
     *
     * @return Json
     */
    public function execute(): Json
    {
        return $this->run($this->getRequest()->getParam('order_id'), function (int $orderId): array {
            $data = $this->storage->read($orderId);
            $data['options'] = array_map(static fn (array $option): array => [
                'code' => $option['code'],
                'label' => (string) $option['label'],
            ], LabelCatalog::options());
            $data['can_manage'] = $this->labelAccess->canManage();
            $data['can_view_history'] = $this->labelAccess->canViewHistory();

            $includeHistory = $this->getRequest()->getParam('include_history');
            if ($data['can_view_history'] && in_array($includeHistory, [1, '1'], true)) {
                $data['history'] = $this->storage->history($orderId, $data['version']);
            }

            return $data;
        });
    }
}
