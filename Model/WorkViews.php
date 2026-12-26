<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Model;

use JsonException;
use KramKit\OrderGrid\Model\Source\CheckoutType;
use KramKit\OrderGrid\Model\Source\Dispatch;
use KramKit\OrderGrid\Model\Source\FulfillmentProgress;
use KramKit\OrderGrid\Model\Source\Labels;
use KramKit\OrderGrid\Model\Source\Queue;
use KramKit\OrderGrid\Model\Source\ShipmentPattern;
use KramKit\OrderGrid\Model\Source\TrackingStatus;
use Magento\Framework\Exception\LocalizedException;

class WorkViews
{
    /**
     * Validate named work views before they reach the UI. The supported fields are closed vocabularies.
     *
     * @param string $json
     * @return array[]
     * @throws LocalizedException
     */
    public function parse(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        if (strlen($json) > 16384) {
            throw new LocalizedException(__('Keep shared work views under 16 KiB.'));
        }
        try {
            $views = json_decode($json, true, 6, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new LocalizedException(__('Enter a valid JSON array of shared work views.'));
        }
        if (!is_array($views) || !array_is_list($views) || count($views) > 12 || !str_starts_with(ltrim($json), '[')) {
            throw new LocalizedException(__('Enter a list of up to 12 shared work views.'));
        }
        $options = [
            'kk_queue' => new Queue(),
            'kk_dispatch' => new Dispatch(),
            'kk_fulfillment' => new FulfillmentProgress(),
            'kk_shipment_pattern' => new ShipmentPattern(),
            'kk_tracking_status' => new TrackingStatus(),
            'kk_order_type' => new CheckoutType(),
            'kk_labels' => new Labels(),
        ];

        $result = [];
        foreach ($views as $i => $view) {
            if (!is_array($view) || array_diff(array_keys($view), ['label', 'columns', 'filters'])
                || !is_string($view['label'] ?? null)
                || !preg_match('/\A[\p{L}\p{N}][\p{L}\p{N}\p{M} .&,()\/-]{0,47}\z/u', trim($view['label']))
                || !is_array($view['columns'] ?? null) || !array_is_list($view['columns']) || !$view['columns']
                || count($view['columns']) > 12
                || !is_array($view['filters'] ?? null) || !$view['filters']
            ) {
                throw new LocalizedException(__('Check the name, filters and columns of work view %1.', $i + 1));
            }
            foreach ($view['filters'] as $key => $value) {
                if (!isset($options[$key])
                    || !in_array($value, array_column($options[$key]->toOptionArray(), 'value'), true)
                ) {
                    throw new LocalizedException(__('Check the filter in work view %1.', $i + 1));
                }
            }
            foreach ($view['columns'] as $column) {
                if (!in_array($column, Access::FIELDS, true)) {
                    throw new LocalizedException(__('Check the columns in work view %1.', $i + 1));
                }
            }
            $label = trim($view['label']);
            $key = mb_strtolower($label, 'UTF-8');
            if (isset($result[$key])) {
                throw new LocalizedException(__('Give each shared work view a unique name.'));
            }
            $result[$key] = [
                'id' => 'shared-' . $i,
                'label' => $label,
                'filters' => $view['filters'],
                'columns' => array_values(array_unique([...array_keys($view['filters']), ...$view['columns']])),
            ];
        }
        return array_values($result);
    }

    /**
     * Hide an unavailable view instead of dropping a criterion or exposing a restricted role's metadata.
     *
     * @param string $json
     * @param string[] $fields
     * @return array[]
     */
    public function visible(string $json, array $fields): array
    {
        try {
            return array_values(array_filter(
                $this->parse($json),
                static fn (array $view) => !array_diff($view['columns'], $fields)
            ));
        } catch (LocalizedException) {
            return [];
        }
    }
}
