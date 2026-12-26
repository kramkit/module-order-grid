# Changelog

## 1.1.0-rc.1 · 2026-12-26

Public release candidate for staging and merchant acceptance. The runtime files match the locally tested 1.1.0 build.

Review the [index guide](docs/PartialIndex.md) before enabling acceleration or rolling back.

* Added an optional, resumable index for partial shipments. Setup creates two tables. The explicit build command installs six MySQL triggers and starts the scan.
* Added incremental cron refresh and CLI status, build, rebuild, refresh and disable actions. Pending orders are evaluated live even before refresh. Incomplete or unverified builds use the live filter.
* Optimized the first pages of dense purchase-date searches while preserving Magento totals, filters and selection. For indexed descending purchase dates, equal dates now default to descending order ID. Explicit order ID sorting takes precedence.
* Compared complete result sets, native exports and [million-order performance](docs/Performance.md) on both supported local test installations.

## 1.0.0 · 2026-12-26

Local release for the native Magento Open Source Orders grid. See the [verification record](docs/Verification.md) for the tested versions and scope.

* Added fulfillment progress, physical quantity left and outstanding SKUs. The module uses the installed sales model's refund rule and the recorded shipment mode of bundles.
* Added exact matching for up to 50 order numbers, SKUs or tracking references per filter. Preserved the standard text filters for partial matches.
* Expanded to nine work views, grouped shared presets, added manual refresh and kept saved views and keyboard navigation available.
* Added paged Excel XML output with text identifiers, numeric measures, repeated headers across sheets and cleanup after interrupted writes. Equal explicit sort values use order ID for consistent pagination.
* Fixed date range queries when a payment integration qualifies the native purchase date twice. CSV checks stale permissions and list syntax before file creation.
* Hardened role changes, stale filter handling and read-only label controls. Label requests check that an order still exists. Conflicting or uncertain writes require a reload.

The beta label schema is unchanged. Replace the module files and refresh DI, Admin assets and caches as described in [installation and upgrades](README.md#installation-and-upgrades).

## 0.4.0-beta.1 · 2026-12-26

* Added an accessible order preview, seven work views and validated shared view definitions.
* Added independent dispatch signals, a two-hour warning and store calendars with local cutoffs, holidays and daylight-saving rules.
* Expanded to 31 columns including document references, split shipments, the exact shipments without tracking and shipment-to-tracking pairs.
* Added separate field permissions and restricted exports, including stale filter protection.
* Added versioned team labels, form-key-protected changes and a transactional history of the actor, previous labels, new labels and UTC timestamp.
* Optimized broad missing-tracking filters and supported tables with mixed text collations.
* Corrected the Knockout template path. Replace the old module directory and refresh Admin static assets on upgrade.

This upgrade requires Magento schema setup for the three label tables. See [installation and upgrades](README.md#installation-and-upgrades) and [verification](docs/Verification.md).

## 0.1.0-alpha.1 · 2026-12-26

* Added a prioritized, read-only order queue and a configurable first-shipment target for each store view.
* Added ten optional columns including per-shipment tracking coverage, purchased amounts, age, quantities and historical product summaries.
* Integrated column filters, native selections, CSV and Excel XML exports with role checks.
* Limited detail reads to batches of selected IDs and preserved the default grid's paging and count queries.

This is a local prerelease for testing. See the [verification record](docs/Verification.md) for measured behavior and outstanding acceptance work.
