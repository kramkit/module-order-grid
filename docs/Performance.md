# Order collection measurements

## Partial shipments in 1.1.0

On 26 December 2026 we compared the same **Sales → Orders** filter with the [optional index](PartialIndex.md) disabled and enabled. Each Magento Open Source installation had one million orders. The indexed first page with its exact total took about 0.7 seconds on this local workload.

| Magento Open Source | PHP | Live median | Indexed median | Indexed slowest | Speedup |
| --- | --- | ---: | ---: | ---: | ---: |
| 2.4.8-p5 | 8.4.18 | 10,338.5 ms | 657.2 ms | 703.6 ms | 15.7× |
| 2.4.9 | 8.5.3 | 10,811.9 ms | 710.2 ms | 733.0 ms | 15.2× |

The native Admin data provider applied the partial filter and purchase date descending. Timings start at `getSearchResult()`, load 50 enriched rows and finish after `getTotalCount()`. Both modes used compiled dependency injection, a local Admin account, the same payment joins and the same data. For the live run the index state was disabled inside a rolled-back transaction. Each mode discarded its first request. The live median uses three measured requests and the indexed median uses five. Median page reads alone were 7.1 ms and 7.0 ms with the index. Counting all matching rows across the native joins took most of the remaining time.

### Reproduction and accuracy

* Use a disposable database per version. We used MySQL 8.4.8 with a 256 MiB InnoDB buffer pool, one store and the installed sales tables. Each of `sales_order`, `sales_order_grid` and `sales_order_item` had 1,000,000 rows. Refresh optimizer statistics after loading the data. Run one environment at a time.
* Use order IDs from 1 to 1,000,000 and purchase dates starting at 2024-01-01 00:00 UTC plus one minute per ID. Use physical processing orders, one simple item per order, two units ordered and none canceled or refunded. Set units shipped to zero for IDs divisible by four, one for a remainder of one and two otherwise. This test isolates shipped quantities. It does not require shipment documents.
* Run the broad filter without a store, date or reference constraint. Build the index and wait for zero pending changes. Repeat the same query, including the exact total. Both modes returned 250,000 orders. The sorted ID list matched 1.0.0 and the expected sequence from 1 through 999,997 in steps of four. The first 50 grid IDs ran from 999,997 through 999,801 in descending steps of four.
* In a separate collection check, requesting the count before the page took a median of 310.5 ms on 2.4.8-p5 and 329.9 ms on 2.4.9 with the index. Restricting that check to the last 1,440 orders matched 360 and took 10.2 ms and 10.6 ms respectively. The earlier 1.0.0 collection run on these tables measured 10,827.9 ms and 10,603.1 ms before DI compilation. Use the paired Admin measurements above for a like-for-like comparison.

The index stores clean matches plus pending order IDs. A bounded probe of up to 4,096 positions can favor the native date index for dense early pages. It never supplies IDs or estimated counts to the user. Sparse searches, additional filters and deep pages can use different plans. Pending IDs require live checks. These short local runs exclude installation, backfill, application startup, HTTP and browser rendering. Measure on representative order sizes, stores, extensions, modification rates and concurrency before setting a service target.

## Historical 1.0.0 measurements

The release run used Magento Open Source 2.4.8-p5 with PHP 8.4.18, compiled dependency injection and a 256 MiB MySQL 8.4.8 buffer pool. Synthetic compact tables were mapped through Magento's resource connection. The query included the order count and the first 50 rows by descending purchase date. The native comparison used the same report with enhancements denied. These figures exclude application startup, HTTP and browser rendering.

All orders were physical and processing. Every order contained a single line with two units. One quarter had no shipment, one quarter shipped one unit and one half shipped both. Each shipped order had a single shipment. References included a rare SKU every 500th order and a missing tracking reference on shipped IDs divisible by 101. Indexed lookup columns and current optimizer statistics were available. This intentionally concentrates active orders and gives broad fulfillment searches a large candidate set.

Each case discarded one warm-up. Times in milliseconds show the median and the slowest measured run. Five samples at 100,000 and three at 1,000,000 are too few to estimate production tail latency.

| Query | 100k median | 100k max | 1M median | 1M max |
| --- | ---: | ---: | ---: | ---: |
| Native page | 147.6 | 151.4 | 2,030.2 | 2,528.8 |
| Enhanced page | 151.2 | 154.0 | 1,579.8 | 1,653.2 |
| Two exact order references | 1.6 | 1.7 | 1.9 | 2.2 |
| Exact rare SKU | 5.1 | 5.2 | 22.1 | 22.5 |
| Missing tracking | 183.5 | 188.5 | 2,172.5 | 2,174.7 |
| Partial shipments | 821.1 | 1,017.5 | 11,990.1 | 16,625.9 |

The million-order filters matched two order numbers, 2,000 rare SKUs, 7,425 missing tracking cases and 250,000 partially shipped orders. The broad partial-shipment filter is expensive. It checks for a shipped line and a line with quantity outstanding, which may be separate items. Limit the date range on large stores. With the purchase date narrowed to a window of 1,440 orders, the same partial filter found 360 orders. Two runs of five samples measured medians of 24.3 ms and 19.0 ms. The release corrects a duplicated purchase date qualifier encountered in the 2.4.8-p5 grid when using this combination. A grouped alternative on the same million-order sample measured 18,589.2 ms median. It was slower and was discarded.

These are short, sequential samples on a shared host. Do not infer a native-grid speedup from the default page timings. Production acceptance requires measurements on the merchant's mix of line counts, order states, indexes and concurrent activity.

## Earlier beta workload

The local benchmark used Magento Open Source 2.4.9, PHP 8.4.18 and MySQL 8.4.8 with a 128 MiB InnoDB buffer pool. The host was shared with other workloads. The two sample sizes used compact indexed InnoDB tables mapped through Magento's resource connection in a disposable database. The benchmark retained the installed grid plugins, including the native Braintree join. Synthetic rows used fewer columns than a complete sales database.

Each block of 100,000 numbered orders contained one item per order. Three out of four orders had one shipment and the rest were processing. Every 101st order in the block lacked a tracking number when shipped. Each block had 75,000 shipments and 74,257 tracks. The rare SKU appeared on every 500th order. The order age increased by one minute with each position in a block. Two store views used 24-hour and 48-hour elapsed targets. Separate small fixtures covered multiple shipments, duplicate tracks, whitespace, long text, child items and historical documents.

Each iteration used the actual `sales_order_grid_data_source` collection, set the first page to 50 rows sorted by purchase date descending, read the total count and loaded the page. Timing began before collection creation. Native and enhanced cases used the same code with different field grants. Additional fields load after pagination in up to two detail queries per 500 IDs. This budget excludes access checks, table metadata, grid counts, the main page query and on-demand label history.

## Earlier beta results

Times below are median and nearest-rank p95 in milliseconds. Each case discarded one warm-up, then measured 12 iterations for default pages or five for filters. With these sample sizes p95 is the maximum. The benchmark measured the beta query design before the final display-only pairing of shipment numbers with tracking numbers. The pairing reuses the same detail batch. A separate final-code check loaded 50 rows from the million-order dataset with 40 orders showing a shipment-to-tracking pair.

| First page plus count | 100k median | 100k p95 | 1M median | 1M p95 |
| --- | ---: | ---: | ---: | ---: |
| Native fields | 257 | 295 | 2,097 | 2,438 |
| Enhanced fields | 184 | 223 | 2,091 | 2,660 |
| SKU contains RARE-500 | 48 | 57 | 690 | 902 |
| Age at least 1,000 hours | 116 | 116 | 1,276 | 1,442 |
| Missing tracking | 258 | 261 | 3,040 | 3,211 |
| First shipment overdue | 197 | 219 | 2,135 | 2,846 |

On one million orders, the earlier correlated tracking filter had a median of 7,849 ms. The revised query identifies shipments without a matching nonblank number and selects their distinct order IDs. The median fell to 3,040 ms with the same 7,430 matching orders. A comparison of the two sorted ID sets confirmed exact agreement. The default medians were close and the enhanced p95 was higher. The sample does not support a claim that loading additional fields speeds up native pages.

A first 100k run immediately after creating and filling the compact tables measured a 2,500 ms enhanced median against a 211 ms native median. After refreshing the test tables' optimizer statistics, the repeated run produced the 100k figures above. The difference warrants checking query plans and statistics on a representative staging copy after imports. The module never changes database statistics on its own.

These results exclude HTTP, browser rendering and page bootstrap. A short synthetic run cannot predict production latency. Evaluate real line counts, table widths, store and date filters, concurrent jobs and third-party joins before setting a service target. Use the native date or store filters to narrow broad searches where appropriate. Profile unsampled filters, including split shipments, independently.
