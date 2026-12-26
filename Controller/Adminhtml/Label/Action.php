<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Controller\Adminhtml\Label;

use KramKit\OrderGrid\Model\Team\LabelAccess;
use KramKit\OrderGrid\Model\Team\LabelStorage;
use KramKit\OrderGrid\Model\Team\OrderScope;
use KramKit\OrderGrid\Model\Team\VersionConflictException;
use Magento\Backend\App\Action as BackendAction;
use Magento\Backend\App\Action\Context;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Phrase;
use Psr\Log\LoggerInterface;
use Throwable;

abstract class Action extends BackendAction
{
    /**
     * @param Context $context
     * @param LabelAccess $labelAccess
     * @param LabelStorage $storage
     * @param OrderScope $scope
     * @param LoggerInterface $logger
     */
    public function __construct(
        Context $context,
        protected readonly LabelAccess $labelAccess,
        protected readonly LabelStorage $storage,
        private readonly OrderScope $scope,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * Require label view access together with the action's own permission.
     *
     * @return bool
     */
    protected function _isAllowed(): bool
    {
        return $this->labelAccess->canView() && parent::_isAllowed();
    }

    /**
     * Run an operation for an order in scope and return the JSON result.
     *
     * @param mixed $orderId
     * @param callable $operation
     * @return Json
     */
    protected function run(mixed $orderId, callable $operation): Json
    {
        if (!$this->_isAllowed()) {
            return $this->error(403, __('You do not have access to these team labels.'));
        }

        $id = $this->unsignedInt($orderId);
        if (!$id) {
            return $this->error(400, __('Enter a valid order ID.'));
        }

        try {
            if (!$this->scope->contains($id)) {
                return $this->error(404, __('The order is unavailable.'));
            }
            if (!$this->storage->isAvailable()) {
                return $this->error(503, __('Team labels are currently unavailable.'));
            }

            return $this->json($operation($id));
        } catch (InputException $exception) {
            return $this->error(400, $exception->getMessage());
        } catch (AuthorizationException $exception) {
            return $this->error(403, $exception->getMessage());
        } catch (VersionConflictException $exception) {
            return $this->error(409, $exception->getMessage());
        } catch (DeadlockException | LockWaitException) {
            return $this->error(409, __('The label update could not finish. Reload the labels and try again.'));
        } catch (Throwable $exception) {
            $this->logger->error('Order team label request failed.', ['exception' => $exception]);
            return $this->error(503, __('Team labels are currently unavailable.'));
        }
    }

    /**
     * Parse a request value in the range of an unsigned database integer.
     *
     * @param mixed $value
     * @return int|null
     */
    protected function unsignedInt(mixed $value): ?int
    {
        if (!is_int($value) && (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $value))) {
            return null;
        }

        $number = (int) $value;
        return $number >= 0 && $number <= 4294967295 ? $number : null;
    }

    /**
     * Return an application error as JSON.
     *
     * @param int $status
     * @param Phrase|string $message
     * @return Json
     */
    protected function error(int $status, Phrase|string $message): Json
    {
        return $this->json(['message' => (string) $message], $status);
    }

    /**
     * Build a private JSON response for the current administrator.
     *
     * @param array $body
     * @param int $status
     * @return Json
     */
    private function json(array $body, int $status = 200): Json
    {
        /** @var Json $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        return $result
            ->setHttpResponseCode($status)
            ->setHeader('Cache-Control', 'private, no-store', true)
            ->setData($body);
    }
}
