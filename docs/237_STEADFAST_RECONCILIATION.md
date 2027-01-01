# 237: Steadfast shipped-parcel reconciliation

After deployment, leave `STEADFAST_RECONCILE_ENABLED` unset or false and run:

```sh
php artisan courier:reconcile-shipped
```

This preview makes read-only status requests. It does not change orders or create webhook events. It lists each eligible parcel's invoice, local status and Steadfast response. Eligible parcels have status `shipped`, a nonempty consignment ID, and provider `steadfast` either on the parcel or on a legacy item with the same consignment ID. A missing provider without matching item evidence is reported and skipped. A store parcel is checked with that store's connected credentials; NEXF parcels use NEXF's credentials. Missing credentials, malformed responses and network failures are skipped and reported. Requests are spaced by one second by default; `STEADFAST_RECONCILE_DELAY_MS` can adjust this if the courier specifies another rate.

Send the preview for review before the first applying run. `--invoice=EXACT-INVOICE` restricts either mode to one parcel. After review, `php artisan courier:reconcile-shipped --apply` processes final statuses only. A parcel changed during the request, a human cancellation or a refunded parcel is skipped. The next check uses the current state. Unknown and approval-pending statuses never change an order. Partial collection amounts and whether products were kept are not inferred.

Automatic daily processing is disabled by default. Once the preview and first run are approved, set `STEADFAST_RECONCILE_ENABLED=true` in the server environment, rebuild Laravel's configuration cache as appropriate, and ensure Laravel's scheduler runs every minute. The scheduled applying check runs at 03:00 Asia/Dhaka, with overlapping scheduled runs prevented. To pause it, set the flag to false and refresh the configuration cache. One failed parcel does not stop the others; the command exits nonzero if any check failed, and those parcels are eligible for the next run.

This does not backfill missing webhook records or restore stock. It checks current shipped parcels, not every old order. Use `courier:backfill-results` separately for historical saved webhooks, with its own preview and review.
