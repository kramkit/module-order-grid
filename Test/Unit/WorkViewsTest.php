<?php

declare(strict_types=1);

namespace KramKit\OrderGrid\Test\Unit;

use KramKit\OrderGrid\Model\Access;
use KramKit\OrderGrid\Model\WorkViews;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WorkViewsTest extends TestCase
{
    public function testParsesPresetsWithCanonicalColumnsAndStableIds(): void
    {
        $views = new WorkViews();
        $configuration = <<<'JSON'
            [
                {"label": "  Équipe 2  ", "columns": ["kk_queue", "kk_destination_city", "kk_queue"],
                    "filters": {"kk_dispatch": "soon", "kk_queue": "awaiting"}},
                {"label": "Guest tracking", "columns": ["kk_shipments"],
                    "filters": {"kk_tracking_status": "missing", "kk_order_type": "guest"}},
                {"label": "Priority review", "columns": ["kk_queue"],
                    "filters": {"kk_labels": "priority"}}
            ]
            JSON;

        self::assertSame([], $views->parse('  '));
        self::assertSame([], $views->parse('[]'));
        self::assertSame([
            [
                'id' => 'shared-0',
                'label' => 'Équipe 2',
                'filters' => ['kk_dispatch' => 'soon', 'kk_queue' => 'awaiting'],
                'columns' => ['kk_dispatch', 'kk_queue', 'kk_destination_city'],
            ],
            [
                'id' => 'shared-1',
                'label' => 'Guest tracking',
                'filters' => ['kk_tracking_status' => 'missing', 'kk_order_type' => 'guest'],
                'columns' => ['kk_tracking_status', 'kk_order_type', 'kk_shipments'],
            ],
            [
                'id' => 'shared-2',
                'label' => 'Priority review',
                'filters' => ['kk_labels' => 'priority'],
                'columns' => ['kk_labels', 'kk_queue'],
            ],
        ], $views->parse($configuration));
        self::assertSame($views->parse($configuration), $views->visible($configuration, Access::FIELDS));
    }

    #[DataProvider('invalidConfigurations')]
    public function testRejectsInvalidConfiguration(string $configuration): void
    {
        $views = new WorkViews();

        self::assertSame([], $views->visible($configuration, Access::FIELDS));
        $this->expectException(LocalizedException::class);
        $views->parse($configuration);
    }

    public static function invalidConfigurations(): iterable
    {
        yield 'invalid JSON' => ['['];
        yield 'not an array' => ['{}'];
        yield 'oversize configuration' => [str_repeat(' ', 16385) . '[]'];
        yield 'too many presets' => ['[' . implode(',', array_fill(0, 13, '{}')) . ']'];
        yield 'empty filters' => ['[{"label":"Dispatch","columns":["kk_dispatch"],"filters":{}}]'];
        yield 'empty columns' => ['[{"label":"Dispatch","columns":[],"filters":{"kk_dispatch":"overdue"}}]'];
        yield 'unapproved filter' => ['[{"label":"Dispatch","columns":["kk_dispatch"],"filters":{"kk_skus":"KIT"}}]'];
        yield 'unapproved value' =>
            ['[{"label":"Dispatch","columns":["kk_dispatch"],"filters":{"kk_dispatch":"late"}}]'];
        yield 'unsafe value shape' =>
            ['[{"label":"Dispatch","columns":["kk_dispatch"],"filters":{"kk_dispatch":["soon"]}}]'];
        yield 'unapproved column' =>
            ['[{"label":"Dispatch","columns":["customer_email"],"filters":{"kk_dispatch":"soon"}}]'];
        yield 'markup label' => ['[{"label":"<Team>","columns":["kk_queue"],"filters":{"kk_queue":"hold"}}]'];
        yield 'unexpected key' =>
            ['[{"id":"custom","label":"Hold","columns":["kk_queue"],"filters":{"kk_queue":"hold"}}]'];
        yield 'case-insensitive duplicate' => [<<<'JSON'
            [
                {"label":"Équipe 2","columns":["kk_queue"],"filters":{"kk_queue":"hold"}},
                {"label":" équipe 2 ","columns":["kk_queue"],"filters":{"kk_queue":"awaiting"}}
            ]
            JSON];
    }

    public function testRoleFilteringOmitsEntirePresetsWithUnavailableColumnsOrFilters(): void
    {
        $views = new WorkViews();
        $configuration = <<<'JSON'
            [
                {"label":"Finance","columns":["kk_paid"],"filters":{"kk_queue":"review"}},
                {"label":"Priority","columns":["kk_queue"],"filters":{"kk_labels":"priority"}},
                {"label":"Dispatch","columns":["kk_queue"],"filters":{"kk_dispatch":"overdue"}}
            ]
            JSON;
        $visible = $views->visible($configuration, ['kk_queue', 'kk_dispatch']);

        self::assertSame([$views->parse($configuration)[2]], $visible);
        self::assertSame([], $views->visible($configuration, ['kk_queue']));
        self::assertSame([], $views->visible($configuration, []));
    }
}
