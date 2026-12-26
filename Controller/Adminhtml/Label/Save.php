<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Controller\Adminhtml\Label;

use JsonException;
use KramKit\OrderGrid\Model\Team\LabelAccess;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\User\Model\User;

class Save extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = LabelAccess::MANAGE;

    /**
     * Save labels supplied in a form-key-protected POST request.
     *
     * @return Json
     */
    public function execute(): Json
    {
        $request = $this->getRequest();
        if (!$request instanceof Http || !$request->isPost()) {
            return $this->error(403, __('Invalid Form Key. Please refresh the page.'));
        }

        $formKey = $request->getPostValue('form_key');
        if (!is_string($formKey) || $formKey !== $request->getParam('form_key')
            || !$this->_formKeyValidator->validate($request)
        ) {
            return $this->error(403, __('Invalid Form Key. Please refresh the page.'));
        }

        return $this->run($request->getPostValue('order_id'), function (int $orderId) use ($request): array {
            $version = $this->unsignedInt($request->getPostValue('version'));
            if ($version === null) {
                throw new InputException(__('Enter a valid team label version.'));
            }

            $labels = $this->decodeLabels($request->getPostValue('labels'));
            $actor = $this->_auth->getUser();
            if (!$actor instanceof User || (int) $actor->getId() <= 0) {
                throw new AuthorizationException(__('Sign in to update team labels.'));
            }

            return $this->storage->save(
                $orderId,
                $version,
                $labels,
                (int) $actor->getId(),
                (string) $actor->getUserName()
            );
        });
    }

    /**
     * Decode the JSON list of stable codes supplied in the form body.
     *
     * @param mixed $input
     * @return array
     * @throws InputException
     */
    private function decodeLabels(mixed $input): array
    {
        if (!is_string($input) || strlen($input) > 512) {
            throw new InputException(__('Select labels from the approved list.'));
        }

        try {
            $decoded = json_decode($input, false, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InputException(__('Select labels from the approved list.'));
        }

        if (!is_array($decoded)) {
            throw new InputException(__('Select labels from the approved list.'));
        }

        return $decoded;
    }
}
