# Tickets 229 and 232: frontend handoff

The backend changes are local and have not been deployed. Review the backend and coordinate the frontend changes before deployment.

When an order has more than one affected parcel, staff must select the affected parcels and enter the amount for each. The sum must equal the refund amount. A single affected parcel is assigned automatically when the selection is omitted.

## Courier results and collection

`store_groups[]` carries `delivery_result` (`partial`, `not_received`, or null), `delivery_result_at`, and `collected_amount`. A null amount is unknown, not zero. Do not infer it from Steadfast's webhook `cod_amount`; enter the amount shown in the merchant panel. Courier times without a timezone are interpreted as Bangladesh time. An older courier update is ignored.

- NEXF admin or super admin with `orders.manage`: `POST /admin/orders/{order}/groups/{group}/delivery-result`.
- A store owner or store staff with `orders.manage`: `POST /seller/orders/{order}/groups/{group}/delivery-result` for a parcel that the store itself ships. In a shared delivery group, this is the shipping main store.

Both receive `{ "collected_amount": 130 }` and return `{ "order": ... }`. The seller receives its scoped order view. A store can enter the amount once; NEXF can correct it afterward. The value must be between zero and the parcel's `cod_amount`. Show validation errors on `collected_amount` or `status`. A zero-COD parcel records zero automatically. A partial can become `not_received` based on the API's rule. A correction cannot change the status of a parcel selected in `refund_parcels`; other parcels can continue through fulfilment.

## Refunds and wallet

Use `refund_requires_manual` from the admin order response; do not infer the destination from `customer_id` alone. An eligible account sends `{ "amount": 600 }` to `POST /admin/orders/{order}/refunded`. Manual refunds send `{ "amount": 600, "method": "bkash", "number": "01711000000", "reference": "TRX8KD02LQ" }`; `reference` may be null. `POST /admin/orders/{order}/refunded/delete` clears or reverses the refund. Both require `orders.manage` and return `{ "order": ... }`. Refund details are not exposed to stores.

For multiple affected parcels, include `"parcels": [{ "group_id": 12, "amount": 200 }, { "group_id": 13, "amount": 400 }]`. Each amount must be positive, each group can occur once, and only partial, not-received or cancelled parcels of the order can be selected. Admin order list/detail and refund responses return the saved selection as `refund_parcels` in the same shape. When correcting a refund without changing its amount, the existing selection can be omitted and is retained. If the amount changes, submit the updated selection. The API reports selection errors on `parcels`.

On a return requiring a manual refund, select `refund_to: "original"` and send `method`, `number`, and optional `reference` when marking it refunded. Only NEXF can record a manual return refund. NEXF's return responses include `refunded_method`, `refunded_number`, and `refunded_reference`; store and shopper responses do not. New manual return refunds reduce the store payout; older ones keep their previous treatment.

Cashback overpayments are recovered from available balance and then future rewards, without creating a negative balance. A corrected previous-balance collection is reversed or credited again automatically; wallet history may include `previous_balance_reversal`. The earlier review flag and filter are removed. Refund corrections and previous-balance reversals can make the wallet negative; checkout and withdrawals cannot spend a negative balance.

## Sales and reports

Original order and item prices, quantities and totals remain checkout snapshots. For orders with courier results, list and detail responses expose `sale_calculation_pending` on the order, `realized_sale_amount` on each visible item and `realized_shipping_amount` on each visible parcel. A null value means unknown; do not replace it with the original amount or show it as zero. A `not_received` parcel has zero realized sale and shipping and is not pending. Known parcels remain usable when another is unknown. Update the Orders sheet to use these calculated amounts for courier outcomes while retaining the original prices and quantities for order history.

Only fully delivered parcels count their units toward reseller monthly targets. Units from partial and not-received parcels are excluded, because the courier does not identify which items were kept.

## Historical results

After review and deployment, `php artisan courier:backfill-results` is a read-only preview; it prints current statuses and skips parcels that may have been manually corrected. `--invoice=NEXF-00021-NEXF` limits it to one exact invoice and allows a manually corrected parcel to be applied after review. `--apply` changes results and statuses but must not change historical rewards, wallet balances, send notices or fire ad events. Old partial amounts remain unknown until manually entered. An old store parcel retains its pre-backfill payout until its amount is entered. Review the command output before any production application; the known panel amounts are NEXF-00009: 0, NEXF-00021: 730, NEXF-00038: 130.
