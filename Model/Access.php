<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use KramKit\OrderGrid\Model\Team\LabelAccess;
use KramKit\OrderGrid\Model\Team\LabelStorage;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;

class Access
{
    public const FIELDS = [
        'kk_queue', 'kk_tracking_status', 'kk_age_hours', 'kk_qty', 'kk_paid', 'kk_currency',
        'kk_shipping_method', 'kk_coupon', 'kk_skus', 'kk_products', 'kk_tracking',
        'kk_dispatch', 'kk_deadline', 'kk_policy', 'kk_signals', 'kk_invoices', 'kk_shipments', 'kk_creditmemos',
        'kk_country', 'kk_destination_city', 'kk_postcode', 'kk_company', 'kk_balance', 'kk_tax', 'kk_discount',
        'kk_weight', 'kk_order_type', 'kk_labels', 'kk_shipment_pattern', 'kk_tracking_gaps', 'kk_shipment_tracking',
        'kk_fulfillment', 'kk_remaining_qty', 'kk_remaining_skus',
    ];

    public const REFERENCE_FILTERS = [
        'kk_exact_orders' => 'kk_queue',
        'kk_exact_skus' => 'kk_skus',
        'kk_exact_tracking' => 'kk_tracking',
    ];

    private const FULFILLMENT_FIELDS = ['kk_fulfillment', 'kk_remaining_qty', 'kk_remaining_skus'];

    private const RESTRICTED = [
        'KramKit_OrderGrid::finance' => ['kk_paid', 'kk_balance', 'kk_tax', 'kk_discount', 'kk_coupon'],
        'KramKit_OrderGrid::items' => ['kk_skus', 'kk_products', ...self::FULFILLMENT_FIELDS],
        'KramKit_OrderGrid::tracking' => ['kk_tracking', 'kk_shipment_tracking'],
        'KramKit_OrderGrid::destination' => ['kk_country', 'kk_destination_city', 'kk_postcode', 'kk_company'],
        'KramKit_OrderGrid::documents' => [
            'kk_invoices', 'kk_shipments', 'kk_creditmemos', 'kk_shipment_pattern',
            'kk_tracking_gaps', 'kk_shipment_tracking',
        ],
        'Magento_Sales::sales_invoice' => ['kk_invoices'],
        'Magento_Sales::sales_creditmemo' => ['kk_creditmemos'],
        'Magento_Sales::shipment' => [
            'kk_shipments', 'kk_tracking', 'kk_shipment_pattern', 'kk_tracking_gaps', 'kk_shipment_tracking',
            ...self::FULFILLMENT_FIELDS,
        ],
        LabelAccess::VIEW => ['kk_labels'],
    ];

    /**
     * @param ScopeConfigInterface $config
     * @param AuthorizationInterface $authorization
     * @param LabelStorage $labels
     */
    public function __construct(
        private readonly ScopeConfigInterface $config,
        private readonly AuthorizationInterface $authorization,
        private readonly LabelStorage $labels
    ) {
    }

    /**
     * Require order detail access before exposing order snapshots.
     *
     * @return bool
     */
    public function isAllowed(): bool
    {
        return $this->config->isSetFlag('kramkit_ordergrid/general/enabled')
            && $this->authorization->isAllowed('Magento_Sales::sales_order')
            && $this->authorization->isAllowed('Magento_Sales::actions_view')
            && $this->authorization->isAllowed('KramKit_OrderGrid::view');
    }

    /**
     * Keep UI metadata, lookups, selected data and export fields aligned.
     *
     * @return string[]
     */
    public function fields(): array
    {
        if (!$this->isAllowed()) {
            return [];
        }

        $fields = self::FIELDS;
        foreach (self::RESTRICTED as $permission => $protected) {
            if (!$this->authorization->isAllowed($permission)) {
                $fields = array_diff($fields, $protected);
            }
        }
        if (in_array('kk_labels', $fields, true) && !$this->labels->isAvailable()) {
            $fields = array_diff($fields, ['kk_labels']);
        }
        return array_values($fields);
    }
}
