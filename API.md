# Quince Withdrawal: Admin API

Quince Withdrawal lets an outside system (a CRM, a helpdesk, an accounting system)
**handle withdrawal statements from start to finish**: read them, record a statement
the customer sent outside the shop, move it through its statuses and report the refund.

Every status change through the API runs **the same service as the buttons in the back
office**: the same e-mails to the customer, the same native merchandise return, the
same rules for which change is allowed. The API cannot do anything the back office
cannot.

---

## 1. Authentication

PrestaShop Admin API, OAuth2, `client_credentials`:

```bash
php bin/console prestashop:api-client create my-tool \
  --name="My tool" \
  --scopes=quince_withdrawal_read,quince_withdrawal_write
```

```http
POST /admin-api/access_token
Content-Type: application/x-www-form-urlencoded

grant_type=client_credentials&client_id=my-tool&client_secret=…&scope=quince_withdrawal_read quince_withdrawal_write
```

| Scope | What for |
|---|---|
| `quince_withdrawal_read` | the list and a single statement (sections 3 and 4) |
| `quince_withdrawal_write` | recording a statement, status changes and the settlement (sections 5 to 7) |

`shopId` is required on every request **as a query parameter**, also on writes. Without
it the list returns an empty `[]` and everything else returns `404`. The module never
takes the shop or the statement id from the request body.

---

## 2. Statuses

```
submitted ──confirm──▶ acknowledged ──accept──▶ accepted
    │                       │
    └────────reject─────────┴──▶ rejected
```

| Status | Meaning |
|---|---|
| `submitted` | the customer filed the statement; the shop has not confirmed it yet |
| `acknowledged` | the shop confirmed it. For goods the module has created the native merchandise return in the "Waiting for package" state; for a service or digital content there is nothing to send back |
| `accepted` | the shop accepted the return. This is the shop's consent, **not the refund itself**: the refund is recorded separately (section 7) |
| `rejected` | rejected with a reason |

A change that is not allowed (for example accepting a `submitted` statement) returns
`422` with the reason.

---

## 3. List: `/quince-withdrawal/statements`

```http
GET /admin-api/quince-withdrawal/statements?shopId=1&updatedSince=2026-12-01T00:00:00%2B01:00&limit=50&page=1
```

| Parameter | Meaning |
|---|---|
| `shopId` | required |
| `updatedSince` | ISO 8601; returns statements changed since that moment. None means from the start |
| `limit` | 50 by default, 200 at most |
| `page` | 1 by default |

Statements are ordered by the time of their last change, oldest first, so the list
returns new statements and statements whose status or settlement changed. For the next
poll pass the `updatedAt` of the last statement on the page as `updatedSince`. **The
response is a plain array.**

---

## 4. Single statement: `/quince-withdrawal/statements/{id}`

```http
GET /admin-api/quince-withdrawal/statements/{id}?shopId=1
```

`404` when the `id` does not exist or belongs to another shop. Every write endpoint
answers with the same object, after the change.

### 4.1 Response shape

```json
{
  "id": 7,
  "reference": "ODST/2026/000007",
  "shopId": 1,
  "orderId": 1520,
  "orderReference": "XKBKNABJK",
  "customerId": 42,
  "customerName": "John Test",
  "customerEmail": "customer.test@example.com",
  "status": "acknowledged",
  "reason": "",
  "rejectReason": null,
  "submittedAt": "2026-12-03T14:05:12+01:00",
  "updatedAt": "2026-12-04T09:10:40+01:00",
  "orderReturnId": 31,
  "orderSlipId": null,
  "items": [
    {
      "idOrderDetail": 2804,
      "productName": "Oil drainer 80 l",
      "quantity": 1,
      "unitPrice": 4481.14,
      "totalPrice": 4481.14,
      "mode": "standard"
    }
  ],
  "kind": "goods",
  "deadline": "2026-12-17",
  "earlyPerformanceConsent": null,
  "settlementStatus": "pending",
  "settlementAmount": null,
  "settlementCurrency": null,
  "settlementMethod": null,
  "settlementDocument": null,
  "settlementSource": null,
  "settledAt": null,
  "channel": "shop_form",
  "enteredBy": null,
  "note": null,
  "externalId": null,
  "sendConfirmation": null
}
```

| Field | Notes |
|---|---|
| `reference` | the statement's own number: `ODST/<year>/<id padded to six digits>` |
| `reason` | what the customer wrote. The law does not require a reason, so it is often empty |
| `submittedAt` | ISO 8601 with seconds and offset. The deadline for the refund runs from this moment |
| `updatedAt` | the last change; the cursor of the list |
| `orderReturnId` | the native merchandise return created on `confirm` for goods; `null` before that and for a service or digital content |
| `orderSlipId` | the credit slip, when the shop issued one in PrestaShop |
| `items` | the order lines the statement covers. A statement always covers **the whole order**. `mode` says how the law treats the line: `standard`, `custom_made`, `sealed_hygiene`, `service` or `digital` |
| `kind` | `goods` or `service_or_digital` |
| `deadline` | the last day of the withdrawal period, computed by the module with the same rules the back office uses. The period runs from the date the order reached the status chosen in the module settings: delivered for goods, the start of the service for a service, delivered for digital content. `null` while the order has not reached that status. Compare it with `submittedAt` rather than computing the period yourself |
| `earlyPerformanceConsent` | for a service or digital content: the customer's consent to start before the withdrawal period ends, with `mode`, `statement` (the text the customer accepted) and `dateAdd`. `null` when the order has none |
| `settlement*`, `settledAt` | the refund, as reported in section 7 |
| `channel` | `shop_form` for a statement from the shop's form; `email`, `post` or `other` for one recorded through section 5 |
| `enteredBy`, `note`, `externalId` | filled for a statement recorded through section 5. `note` is internal: never shown to the customer and never printed on the PDF |
| `sendConfirmation` | used only when writing (section 5); always `null` when reading. Reading does not tell whether the e-mail went out |

---

## 5. Recording a statement sent outside the shop

```http
POST /admin-api/quince-withdrawal/statements?shopId=1
Content-Type: application/json

{
  "orderId": 1520,
  "submittedAt": "2026-12-03T14:05:12+01:00",
  "channel": "email",
  "enteredBy": "Anna (customer service)",
  "externalId": "TICKET-48211",
  "reason": "",
  "note": "Customer wrote to the general mailbox.",
  "sendConfirmation": true
}
```

For a withdrawal the customer sent by e-mail, by post or another unambiguous way. A
statement from the shop's own form never goes through this endpoint. The statement
gets the same number, PDF, e-mail and `withdrawal.submitted` event as one from the
form, with the date of filing taken from the request.

| Field | Required | Notes |
|---|---|---|
| `orderId` | yes | an order of this shop; `404` otherwise |
| `submittedAt` | yes | ISO 8601 **with an offset**, for example `2026-12-03T14:05:12+01:00`. Not in the future, not before the order |
| `channel` | yes | `email`, `post` or `other`. `shop_form` is reserved |
| `enteredBy` | yes | who recorded it, at most 255 characters |
| `externalId` | yes | the id on the side of the writing system, at most 64 characters |
| `reason` | no | the customer's reason, if they gave one |
| `note` | no | internal note |
| `sendConfirmation` | no | send the customer the standard e-mail with the PDF confirmation; `true` by default |

- **Idempotent by `externalId`.** A second `POST` with an `externalId` that already
  exists returns that statement unchanged instead of creating another one, so a retry
  after a timeout is safe.
- **One statement per order**, from either channel. A `POST` for an order that already
  has a statement returns `409` with the id and number of the existing one.
- **A late statement is still recorded**, not rejected automatically. `deadline` in the
  response already shows whether the period has passed; the shop decides through
  `reject`.

---

## 6. Status changes

```http
POST /admin-api/quince-withdrawal/statements/{id}/confirm?shopId=1
POST /admin-api/quince-withdrawal/statements/{id}/accept?shopId=1
POST /admin-api/quince-withdrawal/statements/{id}/reject?shopId=1
```

| Endpoint | From | To | Body |
|---|---|---|---|
| `confirm` | `submitted` | `acknowledged` | `{}` |
| `accept` | `acknowledged` | `accepted` | `{}` |
| `reject` | `submitted` or `acknowledged` | `rejected` | `{"rejectReason": "…"}`, required |

`confirm` on goods creates the native merchandise return with all lines of the order.
`accept` changes the status only: it does not issue a credit slip.

---

## 7. Settlement: reporting the refund

```http
PATCH /admin-api/quince-withdrawal/statements/{id}/settlement?shopId=1
Content-Type: application/merge-patch+json

{
  "settlementStatus": "refunded",
  "settlementAmount": 4481.14,
  "settlementCurrency": "PLN",
  "settlementMethod": "bank_transfer",
  "settlementDocument": "KOR/2026/12/0005",
  "settlementSource": "accounting",
  "settledAt": "2026-12-05T11:20:00+01:00"
}
```

For a shop whose invoices and credit notes come from an outside accounting system (an
option in the module settings): that system reports when and how the money went back
to the customer. This is the only place that records that the refund happened.

| Field | Notes |
|---|---|
| `settlementStatus` | `pending` or `refunded`; anything else returns `422` |
| `settlementAmount`, `settlementCurrency` | the amount refunded |
| `settlementMethod`, `settlementSource` | free text of the reporting system |
| `settlementDocument` | the credit note number from the outside system, if any |
| `settledAt` | when the refund was made, ISO 8601 |

A field sent as `null` is cleared; a field left out keeps its current value.

---

## 8. Events

With [Quince Events](https://github.com/quinceproject/quince_events) installed and a
receiver set up there, the module also sends signed webhooks, whatever made the change
(the customer's form, the back office or this API):

| Event | When |
|---|---|
| `withdrawal.submitted` | a new statement, from the form or from section 5 |
| `withdrawal.acknowledged` | `confirm` |
| `withdrawal.accepted` | `accept` |
| `withdrawal.rejected` | `reject`; carries `reject_reason` |
| `withdrawal.settled` | a settlement with `settlementStatus` `refunded`; carries the settlement fields |

Their `data` carries `id_withdrawal`, `reference`, `id_order`, `status` and `customer`
(`id_customer`, `email`, `name`). The envelope (type, shop, signature, retries) is
described in the Quince Events README.

---

## 9. What the module does not do

- **No partial withdrawal.** A statement covers the whole order.
- **No automatic credit slip.** `accept` does not issue one: the shop issues it in
  PrestaShop or the outside system reports the refund through section 7.
- **No deleting.** Statements cannot be deleted through the API.
