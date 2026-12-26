# KramKit Admin Order Grid Enhancements

**1.1.0-rc.1 · Release candidate · Magento Open Source · MIT**

Find a late first shipment, identify which of several parcels lacks tracking, or look up a historical SKU from **Sales → Orders**. The native grid gains a queue badge, 33 optional columns, a preview and nine work views. Authorized staff can assign internal labels with audit history. The module leaves Magento orders, payments and shipment records unchanged. It requires no external service. Large stores can opt into a local MySQL index for partial shipments.

## Start with an order

1. Choose **Dispatch overdue** under **Work views**. This includes held orders that have also missed their first-shipment deadline. Modify the regular store or date filters to narrow the result.
2. Click a queue badge or focus it and press Enter. The preview groups the available workflow, shipment, item and payment details. Use the copy controls for a reference, then Escape to return to the grid. If an old bookmark hides the badges, enable **Order queue** in **Columns**.
3. Choose **Split shipments**. For a multi-parcel order, compare **Tracking by shipment** with **Shipments without tracking**. For example, a row can show `S001 → T123` and identify `S002` as the shipment needing follow-up. A number in Magento alone cannot establish carrier acceptance, delivery or remaining quantities.
4. Use **Partial shipments** to see the physical SKUs and quantities still open. With **Order list**, paste comma-separated order numbers from a warehouse report to check them together.
5. Add **Warehouse follow-up** in the preview if you have permission. Save the labels and check history. A conflicting edit requires reloading the latest labels.
6. Use **Reset work filters** to remove criteria added by the preset. Use native bookmarks for personal views. For product inquiries, choose **Product lookup** and enter a historical SKU, including a child SKU when needed.

See [work views and shared examples](docs/WorkViews.md), [store dispatch calendars](docs/Dispatch.md) and [team labels and history](docs/Team.md).

## Installation and upgrades

Install the exact prerelease from the Magento project root on staging. Configure Adobe Commerce Marketplace repository access if the project still needs to resolve Magento dependencies.

```sh
composer require kramkit/module-order-grid:1.1.0-rc.1
```

Then follow the setup and validation steps below. Keep one module installation per store.

This archive targets the native Magento Open Source Orders grid. The [local verification record](docs/Verification.md) covers 2.4.8-p5 with PHP 8.4 and 2.4.9 with PHP 8.5, both on MySQL 8.4. PHP needs JSON, mbstring and XMLWriter. Composer constraints describe dependencies. Check any other combination, alternative sales database, replacement grid or Adobe Commerce installation separately. Merchant acceptance remains pending.

Use a staging installation. Review pending database changes across the installation and back up the database. Extract the archive contents under `app/code/KramKit/OrderGrid` so `registration.php` is directly inside that directory. When upgrading the alpha, replace the old module files, including its obsolete `web/templates` directory. Keep only one installed copy. Run the normal deployment workflow from the Magento root.

```sh
bin/magento module:enable KramKit_OrderGrid
bin/magento setup:upgrade
bin/magento cache:clean config layout block_html compiled_config
```

First installation or upgrade from the alpha creates three sales-resource tables for labels, versions and history. Without them, label controls and the label column are unavailable. The beta and 1.0.0 already have these tables. Version 1.1.0 adds two sales tables for the optional partial shipment index. Setup does not install triggers or start a backfill. For production mode, include DI compilation and a clean static asset deployment for the installed locales, for example `bin/magento setup:static-content:deploy -f --area adminhtml --theme Magento/backend en_US`. Refresh stale static assets through the deployment process when upgrading. Verify that the Orders screen has the new filters and that a numeric SKU stays a text cell in Excel XML. If old plugins remain active, clear the application-specific DI and plugin caches under your deployment policy. Reopen the Admin after changing roles.

### Large order grids

To accelerate **Partial shipments**, review the [database prerequisites and rollback steps](docs/PartialIndex.md) first. The following optional commands install six MySQL triggers, build the index and report progress. Magento cron then reconciles changed orders every minute.

```sh
bin/magento kramkit:order-grid:partial-index build
bin/magento kramkit:order-grid:partial-index status
```

The filter uses live data until the build completes. Pending orders are checked against current sales data while the index catches up. Run `bin/magento kramkit:order-grid:partial-index disable` before disabling, removing or downgrading the module.

## Configuration and permissions

**Stores → Configuration → Sales → Admin Order Grid Enhancements** controls the global switch, store-level deadlines and shared views. **Enable Enhanced Columns** defaults to Yes. The default deadline is 24 elapsed hours. The optional working calendar uses the store timezone, local cutoff, ship-by time, working weekdays and holidays.

Under **System → Permissions → User Roles**, readers need Sales → Operations → Orders, its Actions → View permission and **View Order Queue and Dispatch Details**. Review inherited Orders permissions. Additional grants control the module's own columns, filters, preview and native exports.

| Additional access | What it enables |
| --- | --- |
| Ordered products | Product names, quantities in summaries, SKUs and Product lookup. Fulfillment and Partial shipments also require Magento shipment access. |
| Tracking numbers | Tracking references, also requiring Magento shipment access |
| Shipping destinations | Shipping country, city, postcode and company |
| Payment and discount details | Paid value, balance, tax, discount and coupon code |
| Sales document references | Invoice, credit memo and shipment fields, each subject to the respective Magento permission. Tracking by shipment also needs tracking access. |
| Team labels | View and export. Separate grants cover changes and history. |

Native Magento fields remain subject to their existing access rules. Saved views can change which allowed columns Magento exports. Check the file header after switching views. Use role permissions to restrict access, since column visibility alone is insufficient. The general configuration permission is separate. Review retention and access for the label history, which contains administrator identifiers and usernames.

To suspend the enhancements, clear their saved filters and switch **Enable Enhanced Columns** to No. Clean the configuration cache. The label tables remain available for reactivation. A stale restricted filter stops the request to prevent a broader selection. Reset the filters before retrying. To roll back to 1.0.0 or the beta, disable the optional index and remove any shared presets or saved filters that use newer fields. Restore the previous module and rebuild DI, assets and caches. Back up the three label tables together with their parent orders before changing code. Avoid running schema cleanup with this module removed if you need to retain label history.

## How the queue works

Rules use the order's state, including when the merchant has a custom status. The first matching rule wins. **Tracking status** remains available independently.

| Priority | Order queue | Rule |
| --- | --- | --- |
| 1 | Order unavailable | The grid row has no matching order. |
| 2 | Finished | The state is closed or canceled. |
| 3 | On hold | The order is held. |
| 4 | Payment review | Magento marks the order for payment review. |
| 5 | Pending payment | The order is in the pending payment state. |
| 6 | Missing tracking | At least one shipment of a physical order has no nonblank tracking number, including completed orders. |
| 7 | Finished | The order is complete. |
| 8 | Dispatch overdue | A physical new or processing order has no shipment and has reached its first-shipment target. |
| 9 | Awaiting shipment | The same conditions apply, with time remaining before the target. |
| 10 | Other | Remaining cases, including active virtual orders and processing orders with tracked shipments. |

Age counts completed hours in UTC since order placement and never falls below zero. The age includes weekends, holidays and time on hold. The dispatch deadline uses the current store policy. The separate **First shipment** filter includes other open physical orders, including holds and payment reviews. **Order signals** lists simultaneous issues. An order without a purchase date cannot be classified as overdue. A first shipment ends the dispatch timer even when some lines remain open. In-store pickup and carriers that do not issue tracking numbers may require additional filters.

## What remains to ship

**Partial shipments** means that an open physical order has both a positive shipped quantity and a positive quantity left. Those quantities can belong to different lines. **Split shipments** counts shipment documents. An order can match either view or both. For broad searches on a large store, use the [optional index](docs/PartialIndex.md) or narrow the purchase date range. The [local benchmark](docs/Performance.md) covers one million active orders on each tested Magento version.

For each physical line the module deducts canceled quantities and accounts for shipments and refunds using the installed Magento sales rule. In the tested 2.4.8-p5 build the larger of shipped and refunded quantities counts. In the tested 2.4.9 build both count. For example, with three units ordered, two shipped and one refunded, these builds report one and zero left respectively. Negative results become zero. Verify custom shipping or refund logic separately.

The parent represents a configurable or ship-together bundle. Separately shipped bundles count their physical children. The stored JSON shipment mode determines the choice. Missing or unreadable mode data falls back to shipping together. Virtual orders and finished physical orders show zero left. An orphan grid row or a physical order without usable lines can have an unavailable quantity. These indicators do not check stock, payment readiness, holds, carrier delivery or whether Magento currently permits creating a shipment.

## Columns and exports

| Column | Filter and sorting | Source |
| --- | --- | --- |
| Order queue | Select | Prioritized rule above |
| Tracking status | Select | Order unavailable, No shipping required, No shipments, Missing tracking or All shipments tracked |
| Order age (h) | Numeric range, sortable | Grid purchase timestamp |
| Qty ordered | Numeric range, sortable | Order quantity including decimal quantities |
| Paid (purchased) | Numeric range, sortable | Grid total paid in order currency, zero when unset |
| Order currency | Text, sortable | Purchased currency code |
| Shipping method code | Text, sortable | Stored carrier and method code |
| Coupon code | Text, sortable | Stored order coupon code |
| Product SKUs | Text | Distinct item SKUs, including children |
| Products | Text | Top-level names and quantities in item order. Search matches names. |
| Tracking numbers | Text | Distinct nonblank shipment tracking numbers in record order |
| First shipment | Select | Time remaining, overdue, recorded, finished, virtual or unavailable |
| First shipment due (UTC), Dispatch policy, Order signals | Display | Effective deadline, target and independent issues |
| Invoice numbers, Shipment numbers, Credit memo numbers | Text | Historical document references |
| Fulfillment progress | Select | Awaiting fulfillment, Partially shipped, No quantity left, No shipping required, Finished or Unavailable |
| Qty left to ship | Numeric range | Sum of pending quantities on physical lines |
| SKUs left to ship | Text | Distinct SKUs of contributing lines with a positive quantity left |
| Shipment count | Select | None, one or multiple shipment records |
| Shipments without tracking | Text | Shipment references with no nonblank matching number |
| Tracking by shipment | Display | Distinct pairs matched by order ID and parent shipment ID |
| Shipping country (ISO), Shipping city, Shipping postcode, Shipping company | Text, sortable | Shipping address belonging to the order |
| Balance (purchased) | Numeric range, sortable | Grid grand total less paid, rounded to two decimals and floored at zero. An operational estimate, independent of refunds and credit memos. |
| Tax (purchased), Discount (purchased), Order weight | Numeric range, sortable | Stored tax, absolute discount and order weight |
| Checkout type | Select | Guest, registered customer or unavailable |
| Team labels | Select | All assigned labels with filtering by a single label |

Use a currency filter when comparing amounts. Text matching follows Magento's text filters and database collation. Each search checks the underlying records, including entries omitted from a long cell. Product and SKU filters can match different lines on the same order. The regular keyword search remains unchanged.

Grid and export summaries are bounded to 1,024 Unicode characters per field and 320 per entry. An ellipsis marks a shortened entry. A suffix such as `… (+3)` counts omitted entries. CSV and Excel XML use the same summaries. Formula-like prefixes in added text fields receive a leading apostrophe in exports. For spreadsheet use, prefer Excel XML to preserve leading zeros and long numeric references. Import the corresponding CSV columns as text.

On the authorized native grid, Excel XML reads 200 orders per page. The writer starts a new worksheet after 65,535 data rows, repeating the header. A workbook supports up to 256 columns and cells of up to 32,767 characters. XML export stops on an invalid row or unexpected page length. Both formats read live pages. A concurrent import or order change can move records between pages. Use a quiet window and reconcile the exported IDs before operational use.

The grid reads current order, item and shipment data for the selected IDs. A native asynchronous grid refresh can delay new rows, payment totals or status updates. Concurrent changes between reads can affect the result. Refresh the grid to reconcile an in-progress update. After imports that bypass row triggers, follow the [index recovery steps](docs/PartialIndex.md#operation-and-recovery).

See [verification and known limits](docs/Verification.md) and the [changelog](CHANGELOG.md).
