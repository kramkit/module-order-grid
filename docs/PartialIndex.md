# Partial shipments on large order grids

The optional index accelerates **Sales → Orders → Partial shipments** and the equivalent **Fulfillment progress** filter. Other fulfillment states and the quantity shown on each row retain their existing calculations. Without the index you can still use the filter. Limit it by purchase date on large stores.

## Enable on staging

Use the native grid and a single transactional MySQL sales connection. Check that the deployment account can create and remove triggers on both sales tables. The Admin and cron connections must be able to read their definitions and creation times. Review existing triggers, replication, backup and restore procedures, and possible write contention before opting in. Test the cost of imports and checkout writes under your own load. Use the live filter if your hosting policy restricts trigger access.

After the [module upgrade](../README.md#installation-and-upgrades), run these commands from the Magento root in a quiet window.

```sh
bin/magento kramkit:order-grid:partial-index build
bin/magento kramkit:order-grid:partial-index status
```

The first build installs six AFTER triggers for insert, update and delete on `sales_order` and `sales_order_item`. It then scans order IDs in batches of up to 1,000. A batch commits its results and cursor together. The live filter stays available during the scan. Check for **Phase: ready**, **Filter: indexed** and **Capture and rule: verified**. Compare representative orders, totals and exports with the live results before rollout. See [local measurements](Performance.md) for the test conditions.

## Operation and recovery

| Action after `bin/magento kramkit:order-grid:partial-index` | Effect |
| --- | --- |
| `status` | Shows the mode, build cursor and target, and the number of orders awaiting reconciliation when active. IDs can have gaps. |
| `build --batches=10` | Starts or resumes a build. On a valid ready index it processes pending changes. Repeat to continue. |
| `refresh` | Reconciles pending orders on a ready index. Use `--batches=10` to bound work during continuing writes. |
| `rebuild` | Starts a fresh scan, including obsolete index rows. Optionally supply `--batches` and continue with `build`. |
| `disable` | Switches to live filtering and removes verified module triggers. Dormant index rows remain for the next build. |

The default Magento cron group runs `kramkit_order_grid_refresh_partial` every minute. It continues an opted-in build or refreshes up to five batches per run. CLI and cron share a writer lock. If another writer is active, wait for it to finish. Monitor pending orders and Magento logs. A backlog increases query cost. Resume a stopped scan with `build`. If verification fails, check permissions and the reported trigger names before running `rebuild`. The module refuses to overwrite or remove a conflicting definition.

The index retains matching order IDs and pending IDs. Changes to relevant order and item fields mark the affected orders pending in the source transaction. A rollback also rolls back the markers. The filter checks pending IDs against current sales rows as part of the same SQL statement, even between cron runs. Magento still controls which orders are present in its grid. Its own asynchronous grid refresh can delay new rows.

A missing or incomplete installation, a changed trigger signature or a changed Magento refund calculation makes the filter use live data. Operations that bypass row triggers, such as `TRUNCATE`, table swaps or partial restores, can leave undetectable gaps. Disable the index before those operations and rebuild afterward. Recheck status and results after platform upgrades and database restores. Keep the order, item and module tables consistent in backups.

## Rollback

Run `bin/magento kramkit:order-grid:partial-index disable` **before** disabling the Magento module, removing its code or rolling back to 1.0.0. Verify the command succeeds and status shows **Filter: live**. The Admin configuration switch alone leaves the triggers and cron job in place. If a reserved trigger has a conflicting definition, resolve ownership with the database administrator before removal. Preserve label data during a code rollback.
