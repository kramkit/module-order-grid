<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Plugin;

use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\Team\LabelAccess;
use KramKit\OrderGrid\Model\WorkViews;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Ui\Config\Data;

class ColumnAccess
{
    /**
     * @param Access $access
     * @param ScopeConfigInterface $config
     * @param WorkViews $views
     * @param LabelAccess $labels
     * @param UrlInterface $url
     */
    public function __construct(
        private readonly Access $access,
        private readonly ScopeConfigInterface $config,
        private readonly WorkViews $views,
        private readonly LabelAccess $labels,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * Add user-specific URLs and work views only after reading the shared component cache.
     *
     * @param Data $subject
     * @param mixed $result
     * @param string|null $path
     * @return mixed
     */
    public function afterGet(Data $subject, mixed $result, $path = null): mixed
    {
        if ($path !== 'sales_order_grid' || !isset($result['children']['sales_order_columns']['children'])) {
            return $result;
        }

        $fields = $this->access->fields();
        $columns = &$result['children']['sales_order_columns']['children'];
        foreach (array_diff(Access::FIELDS, $fields) as $field) {
            unset($columns[$field]);
        }
        foreach (array_keys(array_diff(Access::REFERENCE_FILTERS, $fields)) as $filter) {
            unset($result['children']['listing_top']['children']['listing_filters']['children'][$filter]);
        }

        if (!$fields) {
            unset($result['children']['listing_top']['children']['kk_workviews']);
            return $result;
        }

        if (isset($result['children']['sales_order_grid_data_source'])) {
            // Refresh enhanced rows from the server when filters change or a label has been saved.
            $provider = &$result['children']['sales_order_grid_data_source']['arguments']['data']['config'];
            $provider['storageConfig']['cacheRequests'] = false;
        }
        if (isset($result['children']['listing_top']['children']['kk_workviews'])) {
            $toolbar = &$result['children']['listing_top']['children']['kk_workviews']['arguments']['data']['config'];
            $json = (string) $this->config->getValue('kramkit_ordergrid/general/shared_views');
            $toolbar['sharedPresets'] = $this->views->visible($json, $fields);
        }
        if (isset($columns['kk_queue'], $columns['kk_labels']) && $this->labels->canView()) {
            $queue = &$columns['kk_queue']['arguments']['data']['config'];
            $queue['labelViewUrl'] = $this->url->getUrl('kramkit_ordergrid/label/view');
            if ($this->labels->canManage()) {
                $queue['labelSaveUrl'] = $this->url->getUrl('kramkit_ordergrid/label/save');
            }
        }
        return $result;
    }
}
