# Courier Booking API, version 1

For developers whose business ships with a courier company that runs on HisabOKitab. Your system books parcels with that courier, prints their labels and follows them.

> **You sell on HisabOKitab yourself?** You don't need this. Open **Settings › Integrations › Couriers**, choose **Courier on HisabOKitab** and paste your API key.

## Quick start

1. **Get a key.** Your courier gives you one, or you make it in their shipper portal under **Account**. It starts with `ship_` and is shown once.
2. **Check it works:**

   ```bash
   curl -H "Authorization: Bearer ship_YOUR_KEY" https://hisabokitab.com/api/courier/v1/me
   ```

3. **Read the cities** the courier delivers to with `GET /cities`. Use those names when you book.
4. **Book** with `POST /parcels`, up to 100 at once, and print each label.

There is no test mode: a parcel you book is real. Cancel a test one before the courier collects it.

## Conventions

- Base URL: `https://hisabokitab.com/api/courier/v1`
- HTTPS only. Requests and responses are JSON, UTF-8.
- Money is a string with two decimals, in PKR: `"1250.00"`.
- Times are ISO 8601 with an offset.
- Ignore fields you don't recognise. We may add fields within v1.
- A key belongs to one shipper of one courier and reaches nothing else.
- Up to 120 requests a minute per key. Over that you get `429`; wait and try again.

### Errors

```json
{"error": {"code": "validation_failed", "message": "Some of the values aren't valid.", "fields": {"weight_kg": ["Enter the weight in kg, like 0.5."]}}}
```

| Status | Code | Meaning |
|---|---|---|
| 401 | `unauthenticated` | The key is missing, wrong or turned off |
| 404 | `not_found` | You have no parcel with that number |
| 422 | `validation_failed` | See `fields` |
| 429 | `rate_limited` | Too many requests |

## Endpoints

### `GET /me`

Which courier and shipper the key is for, and your COD: `ready` to be paid to you, `coming` (collected, not at the office yet) and `out` (still to collect).

### `GET /cities`

The names of the cities the courier takes parcels for.

### `POST /quote`

Send `city`, `weight_kg` and `cod_amount`. Returns `delivery`, `fuel`, `cod_fee`, their `total`, and `return`, what a returned parcel costs instead. Before sales tax, on your own rates.

### `POST /parcels`

```json
{
  "parcels": [
    {
      "reference": "ORDER-1001",
      "receiver_name": "Ayesha Khan",
      "receiver_phone": "0300 1234567",
      "receiver_address": "House 12, Street 4, Gulberg",
      "city": "Lahore",
      "weight_kg": 0.5,
      "cod_amount": 2500,
      "pieces": 1,
      "contents": "Shoes",
      "special_instructions": "Call before coming"
    }
  ]
}
```

| Field | Needed | Notes |
|---|---|---|
| `reference` | Yes | Your own number for this parcel, up to 60 characters. **Booking the same reference again never makes a second parcel** |
| `receiver_name`, `receiver_phone`, `receiver_address` | Yes | A phone the rider can call |
| `city` | Yes | A name from `GET /cities` |
| `weight_kg` | Yes | |
| `cod_amount` | No | Cash to collect. Blank or 0: none |
| `pieces` | No | 1 if you leave it out |
| `length_cm`, `width_cm`, `height_cm` | No | All three or none, for a big light box |
| `contents`, `special_instructions` | No | Printed for the rider |

Each parcel stands alone, and the answer lists them in the order you sent:

```json
{
  "data": [
    {"reference": "ORDER-1001", "result": "booked", "parcel": {"tracking_number": "CR123456789", "status": "booked", "charge": "210.00"}},
    {"reference": "ORDER-1002", "result": "refused", "errors": {"city": "The courier doesn't deliver to \"Lahroe\". Use a name from its city list."}}
  ],
  "meta": {"booked": 1, "refused": 1}
}
```

`result` is `booked`, `already_booked` (this reference was booked before; you get that parcel) or `refused`. The status is `200` if any parcel is booked, `422` if all were refused.

**If a request times out, send the same list again.** What was booked comes back as `already_booked`.

### `GET /parcels`

100 at a time, oldest first. Send `cursor` with the last answer's `meta.next_cursor` for the next page. Filter with `status`, or with `updated_since` to fetch only what changed.

### `GET /parcels/{tracking_number}`

One parcel, with its `history`.

### `GET /parcels/{tracking_number}/label`

The label as a PDF, 4 × 6 inches. Add `?layout=a4` for an A4 page.

### `POST /parcels/{tracking_number}/cancel`

Until the courier has collected it. After that, ask them to return it. Cancelling frees the reference, so you can book it again.

## Statuses

| Status | Meaning |
|---|---|
| `booked` | Waiting to be collected |
| `picked_up` | Collected from you |
| `at_office` | At one of the courier's offices |
| `in_transit` | Between the courier's branches |
| `forwarded` | Given to a partner courier for the last part |
| `out_for_delivery` | With the rider |
| `attempted` | Tried and not delivered. It goes out again or comes back |
| `delivered` | Done. Its COD is owed to you |
| `returning` | On its way back to you |
| `returned` | You have it back |
| `lost` | Lost or damaged. Talk to the courier |
| `cancelled` | Cancelled before it went out |

Treat a status you don't know as "on its way".
