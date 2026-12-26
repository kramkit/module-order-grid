# Order work views

Open **Sales > Orders** and choose a preset under **Work views**. The grid applies the preset's filters and shows the relevant columns.

| Work view | What it shows |
| --- | --- |
| **Dispatch overdue** | Orders that have reached their first-shipment deadline. |
| **Due soon** | Orders whose first-shipment deadline is after the current time and within two hours. |
| **Missing tracking** | Orders with at least one recorded shipment that lacks a tracking number. |
| **Split shipments** | Orders with two or more recorded shipments. |
| **Payment review** | Orders in the Payment review queue. |
| **On hold** | Orders in the On hold queue. |
| **Partial shipments** | Open physical orders with items shipped and quantities still outstanding. Shows progress, remaining quantity and remaining SKUs. |
| **Order list** | Opens the Exact order numbers filter for a group of references. |
| **Product lookup** | Opens the native Product SKUs filter and shows the Products and Product SKUs columns. Enter a SKU and select **Apply Filters**. |

Work views require the usual Magento order view permissions and **View Order Queue and Dispatch Details**. **Partial shipments** requires ordered product and Magento shipment access. **Product lookup** requires **View and Export Ordered Products**. **Split shipments** requires **View and Export Sales Document References** and Magento shipment access. **Missing tracking** and **Payment review** are available with basic work view access. Their tracking or financial detail columns appear when permitted.

## Look up several references

In **Filters**, use **Exact order numbers**, **Exact product SKUs** or **Exact tracking numbers**. For example, enter `0000123, 0000456` in **Exact order numbers**. Use commas in these single-line fields. The server also accepts line breaks. Leading zeros and literal characters such as `%`, `_` and `?` are preserved. Surrounding whitespace is removed. Equality follows the database collation, which may ignore case or accents. Use the normal text search for references containing commas.

Each list accepts up to 50 entries, 255 characters per reference and 2,048 UTF-8 bytes in total. Empty entries or control characters invalidate the list. A match on any value in a list includes the order once. Different filters must all match the order, potentially on different lines or shipments. Exact SKU matching includes child items. The corresponding role permission is required for each filter.

## Filters and saved views

Presets combine with the active native filters and keyword search. Apply or cancel pending edits in **Filters** before switching presets. If a manual filter conflicts with a preset, clear that criterion in **Filters** and select the preset again. If the grid reaches its visible column limit, hide a column in **Columns** and retry.

Use **Refresh orders** to retrieve current rows while keeping the active criteria. Use **Reset work filters** to clear criteria added by a preset in the current page and bookmark. Manage manually applied or bookmarked criteria in **Filters**, and adjust the column layout in **Columns**. To reuse a combination of criteria and columns, open Magento's view menu and select **Save View As...**.

## Shared Work Views

In the default configuration scope, open **Stores > Configuration > Sales > Admin Order Grid Enhancements > Order Queue > Shared Work Views**. Paste a JSON array, save the configuration, and reopen **Sales > Orders**.

Each preset takes a unique `label` of up to 48 characters, a `filters` object, and one to twelve enhanced column IDs in `columns`. The grid automatically includes the filter columns. Add up to twelve presets in a 16 KiB configuration. Each preset appears only for roles with access to every column and filter it uses.

| Filter ID | Accepted values |
| --- | --- |
| `kk_queue` | `unknown`, `closed`, `hold`, `review`, `payment`, `missing_tracking`, `overdue`, `awaiting`, `other` |
| `kk_dispatch` | `overdue`, `soon`, `awaiting`, `sent`, `virtual`, `closed`, `unknown` |
| `kk_fulfillment` | `open`, `partial`, `cleared`, `virtual`, `closed`, `unknown` |
| `kk_shipment_pattern` | `none`, `single`, `split` |
| `kk_tracking_status` | `unknown`, `virtual`, `none`, `missing`, `tracked` |
| `kk_order_type` | `guest`, `account`, `unknown` |
| `kk_labels` | `priority`, `contact`, `address`, `fraud_review`, `warehouse`, `resolved` |

Paste this array to add three examples to **Shared work views**.

```json
[
  {
    "label": "Split shipments with missing tracking",
    "filters": {
      "kk_shipment_pattern": "split",
      "kk_tracking_status": "missing"
    },
    "columns": [
      "kk_shipments",
      "kk_tracking_gaps"
    ]
  },
  {
    "label": "Priority dispatch overdue",
    "filters": {
      "kk_labels": "priority",
      "kk_dispatch": "overdue"
    },
    "columns": [
      "kk_queue",
      "kk_deadline"
    ]
  },
  {
    "label": "Partial with tracking gaps",
    "filters": {
      "kk_fulfillment": "partial",
      "kk_tracking_status": "missing"
    },
    "columns": ["kk_remaining_qty", "kk_remaining_skus"]
  }
]
```

The first example requires the same shipment permissions as **Split shipments**. The second requires **View and Export Team Labels** and available label storage. It shows overdue orders carrying the Priority label. The third example requires the same permissions as **Partial shipments**. It combines a quantity still to ship with missing tracking for a recorded shipment.

For deadline settings and label permissions, see [Dispatch deadlines](Dispatch.md) and [Order team labels](Team.md).
