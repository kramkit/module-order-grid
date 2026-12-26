# Verification for 1.1.0

Local checks on 26 December 2026 used synthetic records on two disposable Magento Open Source installations. Both were upgraded from the 1.0.0 module to 1.1.0. The database was MySQL 8.4.8. OpenSearch 2.12 supported installation only. The Orders grid uses SQL.

| Check | 2.4.8-p5 and PHP 8.4.18 | 2.4.9 and PHP 8.5.3 |
| --- | --- | --- |
| Schema status and DI compilation | Passed | Passed |
| Magento XML validation | 11 files | 11 files |
| Unit tests | 141 tests, 1,378 assertions | 141 tests, 1,378 assertions |
| Database tests per mode, indexed and live | 13 tests, 110 assertions | 13 tests, 106 assertions |
| JavaScript tests | 12 passed | 12 passed |
| Complete ID comparison against 1.0.0 | 250,000 of 250,000 matched | 250,000 of 250,000 matched |

The database harness bootstrapped the installed Admin area and used Magento's test object manager helper with transaction rollback. The installed refund calculation differs between these versions. The test compares the build query, filtered totals, paged IDs and displayed fulfillment values before and after item changes. The JavaScript suite ran against the installed assets. PHP syntax, strict Composer validation, the Magento2 coding standard and PHPStan level 5 passed.

### Operational checks on both versions

* Resumed a bounded build on one million orders. A late order outside the completed range was visible during the scan. Compared the [Admin provider and collection timings](Performance.md) with live filtering.
* Changed item quantities, refunded units, order state and virtual flags. Moved an item between orders, inserted and deleted a line, rolled back a transaction and ran cron catch-up. Checked pending orders before refresh and the reconciled result afterward. Verified that permission denial still rejects the filter.
* Invalidated the saved signature in a transaction and verified live filtering. Disabled the index and checked that all six original sales triggers remained. Changed orders during downtime and during a resumed build. Overlapped a committed item update with a refresh, reconciled the queue, restored the fixture and compared every ID again.
* Combined six exact order references with the partial filter. Native select-all, paged CSV and Excel XML identified the same three matches. Both exports included the partial state and the correct remaining quantity. No business mass action ran.

The 1.1.0 checks exercised the Magento data provider directly. Browser coverage below belongs to the earlier release. Merchant acceptance, production traffic and public distribution remain outside this local check. See [operation and rollback](PartialIndex.md) before upgrading.

## Historical verification for 1.0.0

This local release was checked on 26 December 2026. The fixtures used disposable Magento Open Source installations, synthetic records, isolated databases, a socket-only MySQL 8.4.8 instance and the en_US Admin. No live merchant store participated.

| Local environment | PHP | Coverage |
| --- | --- | --- |
| Magento Open Source 2.4.8-p5 | 8.4.18 | Upgraded the beta, compiled DI, deployed Admin assets, exercised configured roles, exports, label recovery and collection benchmarks |
| Magento Open Source 2.4.9 | 8.5.3 | Upgraded the beta, compiled DI, deployed Admin assets, exercised configured roles, exports and signed-in browser workflows |

The local search service used OpenSearch 2.12 for installation. Orders use the SQL grid. These checks do not certify a full production infrastructure combination. Follow the platform requirements for the target installation.

## Local acceptance record

* Installed the archived module in a fresh 2.4.8-p5 installation. All three label tables were present. Verified the disabled and re-enabled module states and checked schema status again.
* Started from 0.4.0-beta.1 with existing assignments and history. After upgrading, Magento reported current schemas on both installations. Priority and Warehouse follow-up, version 1 and the original audit entry survived. With the feature switch off on 2.4.8-p5, both export formats contained native order data without module fields. Re-enabling the switch preserved labels.
* Used 18 orders across two stores. Exact order, SKU and tracking lists matched whole references, including a child SKU with literal wildcard characters. Checked missing tracking across multiple shipments, combined invoice and shipping city, purchase date range with partial fulfillment, label and dispatch searches, unfulfilled SKUs, partial shipments and no matches. Compared row IDs, mass-action selection IDs, CSV and Excel XML in 18 scenarios, including explicit selection, exclusions and restricted access. No mass action ran.
* Checked the installed sales model against the SQL projection. For an order with 3.5 units ordered, 1 shipped, 0.25 refunded and 0.25 canceled, the expected remaining quantity was 2.25 on 2.4.8-p5 and 2 on 2.4.9. Verified fractional quantities, different shipped and pending lines, virtual items, configurable products and both bundle shipment modes.
* Used full, shipping and read-only Admin roles with compiled configuration. Confirmed authorized fields and blocked protected filters in both export formats. Rejected stale modifiers and invalid reference lists without leaving extra files. A saved partial-shipment bookmark on 2.4.9 narrowed the shipment operator's exported columns. The same role without that saved view could export additional authorized fields.
* In a browser on 2.4.9, Partial shipments returned two orders. A shared preset combining partial shipment and missing tracking returned one. Refresh kept the criteria and reset restored all 18. Enter opened the preview and Escape restored focus. An exact order list returned the two expected IDs. A saved Magento view survived a reload. The read-only role could see labels without the edit buttons or history, and lacked restricted product and shipment details.
* With 1,203 synthetic orders sharing a purchase date, the two formats each returned 1,203 unique IDs in seven pages of up to 200 rows. Checked 20-digit SKUs and tracking numbers and confirmed String cells in SpreadsheetML. A separate streaming writer test fed 65,536 records with two columns. XMLReader found two sheets with 65,536 and 2 rows respectively, including repeated headers.
* Two independent PHP processes tried the first label change at the same version. One succeeded and one received a conflict. An unchanged save kept the same version and a single audit entry. A stale grid row without a live order returned unavailable fulfillment and failed the label scope check. Restored a backup of the 2.4.8-p5 fixture to a separate database and compared orders, grid rows, items, versions, assignments and history row for row.

## Automated checks

Both installations passed the same checks.

| Check | Result per installation |
| --- | --- |
| Magento XML schema validation | 9 files |
| PHP unit tests | 123 tests, 1,085 assertions |
| Magento database tests | 12 tests, 85 assertions |
| JavaScript tests | 12 passed |
| Grid, selection, CSV and XML comparisons | 72 checks, 18 scenarios |

The PHP unit suite uses PHPUnit 12.5.50. Database tests ran through a small isolated harness using the installed Magento object manager, the Admin area, Magento's test bootstrap helper and a transaction rolled back at the end of each suite. The 2.4.8-p5 run used a separate PHPUnit toolchain with the application's own Magento classes. Node exercised the installed Magento JavaScript dependencies. These are focused tests of this module. PHP syntax checks and strict Composer validation passed. The runtime code passed PHPStan level 5 with Magento's generated classes available. The Magento2 coding standard reported no errors or warnings in PHP source and tests.

## Repeat the tests

From a Magento root with development dependencies and the module installed under `app/code`, run the following commands.

```sh
vendor/bin/phpunit --no-configuration --do-not-cache-result \
  --bootstrap app/code/KramKit/OrderGrid/Test/bootstrap.php \
  app/code/KramKit/OrderGrid/Test/Unit
MAGENTO_ROOT="$PWD" node --test app/code/KramKit/OrderGrid/Test/Js/*.cjs
```

Run `Test/Integration` through Magento's integration framework with the module enabled, the default 24-hour target and database isolation. The tests require an active transaction. Use a disposable database with the project's integration configuration. Keep live credentials out of the integration configuration.

## Collection performance

The [performance record](Performance.md) lists query timings, data shape and limitations for 100,000 and 1,000,000 orders. Check filter performance after bulk imports and under representative concurrency before rollout.

## Before stable release

Run a timed merchant pilot on representative orders. Verify the production database and search stack, native asynchronous grid refresh under import load, accessibility with assistive technology, localized Admin layouts, recovery, label retention and the merchant's exact role configuration. Check third-party replacements and custom shipping rules separately. Adobe Commerce, order archives, store restrictions imposed by other modules and alternative sales connections remain outside this local result.
