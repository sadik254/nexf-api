# Meta Pixel and Conversions API — frontend handoff

The API now supports marketplace-scoped Meta tracking. This is **not** tied to delivery groups: it uses separate Marketing Groups, managed only by a super admin. A group can contain NEXF, one or more stores, or one store by itself.

Each active group owns a Meta Pixel. It receives events only for its own products. On a mixed checkout, an order is split into one Purchase event per Marketing Group. The API calculates the amount from the saved order; do not calculate or submit an amount from the browser.

## Public pixel configuration

Load this after the shopper has granted marketing consent:

`GET /api/marketing/pixels`

Example response:

```json
[
  {
    "id": 4,
    "pixel_id": "123456789012345",
    "includes_house": true,
    "seller_ids": [12, 19]
  }
]
```

This response deliberately has no server token or group name. Treat it as public browser-Pixel configuration.

Map a product to a group as follows:

- product `seller_id: null` belongs to the active row with `includes_house: true`;
- a product with a seller belongs to the active row whose `seller_ids` contains that seller id;
- a product with no matching row has no Meta Pixel event.

Load one `fbq('init', pixel_id)` per distinct `pixel_id`; never expose or request CAPI tokens.

## Consent

Do not load Meta Pixel, set `_fbp` / `_fbc`, or send the `marketing` order field until the shopper has explicitly accepted marketing cookies. If consent is declined, make the normal checkout request with no `marketing` object. The order works normally and no attribution is created.

## Browser events

Fire these only for the product's mapped Marketing Group:

| Shopper action | Meta event | Required useful data |
| --- | --- | --- |
| Product page | `ViewContent` | `content_ids: [String(product.id)]`, `content_type: "product"`, `value`, `currency: "BDT"` |
| Add to cart | `AddToCart` | same product content data; quantity-adjusted value |
| Starts checkout | `InitiateCheckout` | group-specific cart products and group-specific estimated value |
| Order succeeds | `Purchase` | **only from `marketing_attributions` in the API response** |

For each event, use an ID that is stable for that one event action and pass it to Meta as both the Pixel `eventID` option and the backend CAPI field where applicable. Purchase deduplication depends on the same event name and `event_id` reaching Meta from browser and server.

Example browser call for a purchase:

```ts
fbq('track', 'Purchase', {
  content_type: 'product',
  contents: attribution.contents,
  value: attribution.value,
  currency: attribution.currency,
}, { eventID: attribution.event_id })
```

Do not fire a second generic, whole-marketplace Purchase event.

## Checkout request

Before calling `POST /api/customers/orders`, `POST /api/guest/orders`, or the equivalent normal order endpoint, generate a cryptographically random event ID for each active group represented in the cart (for example `crypto.randomUUID()`). Submit this only with consent:

```json
{
  "marketing": {
    "consent": true,
    "event_ids": {
      "4": "a713f6c2-7d84-4e0f-a3d3-7d6f5185f64b"
    },
    "fbp": "fb.1.1730000000000.123456789",
    "fbc": "fb.1.1730000000000.AbCdEf",
    "event_source_url": "https://nexflifestyle.com/checkout"
  }
}
```

`fbp`, `fbc`, and `event_source_url` are optional. Send `_fbc` only if it exists from a Meta click; do not invent one. Keep the existing normal checkout fields unchanged.

The successful `201` response adds:

```json
{
  "order": { "id": 88, "order_number": "NEXF-00088" },
  "marketing_attributions": [
    {
      "group_id": 4,
      "pixel_id": "123456789012345",
      "event_id": "a713f6c2-7d84-4e0f-a3d3-7d6f5185f64b",
      "value": 624.8,
      "currency": "BDT",
      "contents": [
        { "id": "42", "quantity": 1, "item_price": 554.8 }
      ]
    }
  ]
}
```

Fire exactly one browser `Purchase` for each row, using that row's `pixel_id`, `event_id`, `value`, `currency`, and `contents`. The backend sends the matching CAPI Purchase asynchronously. It has already frozen the group amount as:

`its line subtotal + its proportional delivery share − its proportional discount share`.

NEXF Balance, card/manual prepayment, and COD are payment sources, not a reduction in conversion value.

If the response has an empty `marketing_attributions` list, do not fire a Purchase event. Never retry browser Purchase from a page reload without storing the exact response event IDs and ensuring it was not already fired.

## Admin API for the future console page

All endpoints require an admin with `marketing_pixels.manage` (super admins have it by default):

- `GET /api/admin/marketing-groups`
- `POST /api/admin/marketing-groups`
- `POST /api/admin/marketing-groups/{id}`
- `POST /api/admin/marketing-groups/{id}/delete`

Create/update body:

```json
{
  "name": "NEXF and partner stores",
  "pixel_id": "123456789012345",
  "capi_access_token": "optional-token-on-create-or-replace-only",
  "clear_capi_access_token": false,
  "is_active": true,
  "includes_house": true,
  "seller_ids": [12, 19]
}
```

The API returns `has_capi_access_token`, never the actual token. A seller can belong to one Marketing Group only, and NEXF can belong to one group only. For a store's independent pixel, create a group with that one `seller_id` and `includes_house: false`.

## Important implementation rules

- Keep delivery group UI and Marketing Group UI separate.
- Do not use an order's total, paid amount, wallet amount, or an entire shared parcel as a group Pixel value.
- Do not use `seller_id: null` to mean both NEXF and sitewide in frontend logic. Here it means NEXF only when the public group has `includes_house: true`.
- Never send CAPI from the browser and never expose an access token.
- Keep consent state reversible: when consent is withdrawn, stop future browser events. Historical order records are not changed.
