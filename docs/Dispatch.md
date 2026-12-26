# Dispatch deadlines

Go to **Stores > Configuration > Sales > Admin Order Grid Enhancements > Order Queue**. Set a default for all stores or override the dispatch settings at website or store-view scope. Magento applies its usual scope inheritance. The business calendar uses the order's store-view timezone from **General > General > Locale Options**.

## Elapsed hours

The default deadline is 24 hours after order placement. **First Shipment Target (Hours)** accepts a whole number from 1 to 8760. All elapsed hours count, including weekends and holidays.

## Business calendar

Set **Use Business Calendar for Dispatch** to **Yes** and review these settings.

| Setting | Default | How to configure it |
| --- | --- | --- |
| Order Cutoff Time | 14:00 | Enter a local time in 24-hour `HH:MM` format. An order placed at or before this time on a working date is due that day. |
| Daily Ship-by Time | 17:00 | Enter a local time in 24-hour `HH:MM` format, at or after the cutoff. |
| Working Weekdays | Monday through Friday | Select at least one weekday. |
| Dispatch Holidays | Empty | Enter up to 366 local dates, one per line, in `YYYY-MM-DD` format. Add dates for each year you need to cover. |

Orders placed after the cutoff, on a nonworking weekday, or on a holiday are due at the ship-by time on the next working date. A `14:00` cutoff includes an order placed at `14:00:00`. An order placed at `14:00:01` is past the cutoff. For example, a Friday order placed after cutoff is due on Tuesday when Saturday and Sunday are nonworking and Monday is a holiday.

When a timezone change skips a configured time, the calendar uses the first valid instant after the gap. When the time occurs twice, it uses the later occurrence. The calendar skips local dates omitted by timezone changes. Magento order timestamps and deadline comparisons use UTC.

An eligible order reaches **Dispatch overdue** at its deadline. **Due soon** covers deadlines after the current time and up to two hours ahead. The grid uses the current settings to calculate deadlines, including for existing orders. If deployed configuration supplies an invalid calendar, affected orders use their effective elapsed-hours policy. A missing order store uses the default policy.
