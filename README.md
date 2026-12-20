# PaymentHood WHMCS Plugin

> A comprehensive payment gateway integration for WHMCS that enables seamless payment processing through PaymentHood's platform with support for one-time payments, recurring subscriptions, and automated payment handling.

[![WHMCS](https://img.shields.io/badge/WHMCS-Compatible-green.svg)](https://www.whmcs.com/)
[![PaymentHood](https://img.shields.io/badge/PaymentHood-Integration-blue.svg)](https://paymenthood.com/)
[![PHP](https://img.shields.io/badge/PHP-7.4%2B-purple.svg)](https://www.php.net/)

---

## 🌟 Features

### Core Payment Capabilities
- **One-Time Payments**: Process single invoice payments
- **Recurring Subscriptions**: Automatic payment handling for subscription-based services
- **Auto-Capture**: Immediate payment capture upon authorization
- **Multi-Currency Support**: Process payments in various currencies

### Advanced Functionality
- **Machine-to-Machine Communication**: Secure server-to-server integration between WHMCS and PaymentHood core servers
- **Webhook Support**: Real-time payment status notifications
- **Automated Payment Processing**: Cron-based auto-payment for due invoices
- **Payment Method Management**: Customer portal for managing saved payment methods
- **Invoice Synchronization**: Automatic status updates based on payment state
- **Duplicate Payment Prevention**: Intelligent handling of duplicate payment attempts

### Security & Reliability
- **Admin-Only Connection**: Only a signed-in WHMCS administrator can connect the shop to a PaymentHood project, connect it to another one, or disconnect it; no public page can
- **Event Authentication**: Each event of PaymentHood's is checked by its Bearer token and its Standard Webhooks signature
- **Secure Credential Storage**: Encrypted storage of API credentials
- **Comprehensive Logging**: Detailed module call logging for debugging
- **Error Handling**: Graceful fallback mechanisms
- **Failed Checkouts Reported**: When a customer cannot start a payment, or the list of payment methods does not load, the shop's administrators get a line in the activity log and a system email (once a day per invoice), as the customer may never tell them

---

## 📁 Project Structure

```
PaymentHood.Plugins.WHMCS/
│
├── README.md                                                    # This file
│
├── includes/
│   └── hooks/
│       ├── paymenthood-checkout-label-hook.php                  # Checkout label customization hook
│       ├── paymenthood-cron-hook.php                            # Cron job hook for automated payments
│       └── paymenthood-payment-profiles-hook.php                # The app's gateways, shown at checkout when PaymentHood is chosen
│
└── modules/
    ├── addons/
    │   ├── paymenthood/
    │   │   ├── paymenthoodhandler.php                           # Core handler class (business logic)
    │   │   ├── paymenthoodmerchantapi.php                       # PaymentHood's merchant API: calls, payments, events
    │   │   ├── paymenthoodcurrency.php                          # Each currency's decimals (ISO 4217), and amounts in them
    │   │   ├── paymenthoodinvoice.php                           # A payment's state applied to its WHMCS invoice
    │   │   ├── paymenthoodcallback.php                          # The callback's answers: events and the customer's return
    │   │   └── templates/
    │   │       ├── connection-status.php                        # Which project is connected (admin pages)
    │   │       └── manage-subscription.tpl                      # Customer-facing subscription UI
    │   └── paymenthoodconnect/                                  # "PaymentHood Connection" addon module
    │       ├── paymenthoodconnect.php                           # Admin page: connect, connect to another project, disconnect
    │       ├── paymenthoodconnection.php                        # The connect protocol and the stored connection
    │       ├── paymenthood-logo.png                             # Addon logo
    │       └── whmcs.json                                       # Addon metadata for Apps & Integrations
    │
    ├── gateways/
    │   ├── paymenthood.php                                      # Gateway configuration & entry point
    │   ├── callback/
    │   │   └── paymenthood.php                                  # Webhook & return URL handler
    │   └── paymenthood/
    │       ├── get-payment-profiles.php                         # The checkout's ways to pay (the app's gateways)
    │       ├── icon-proxy.php                                   # Payment provider icon proxy
    │       ├── paymenthood-logo.png                             # Module logo
    │       └── whmcs.json                                       # Module metadata for Apps & Integrations
    │
    └── reports/
        └── paymenthood_transactions.php                         # Transactions report module
```

### Component Details

#### 🔧 **Gateway Module** (`modules/gateways/paymenthood.php`)
The main gateway configuration file that defines:
- Gateway metadata and display name
- The gateway settings page: sandbox mode, the checkout message, and which PaymentHood project is connected (read-only)
- Payment link generation for invoices
- Refunds

**Key Functions:**
- `paymenthood_config()` - Gateway configuration settings
- `paymenthood_link()` - Generates payment button/link for invoices
- `paymenthood_refund()` - Refunds a payment from the WHMCS admin area

WHMCS loads this file on public pages too (the callback, the cart, an invoice), so nothing in it reads a request to connect or changes the stored connection.

---

#### 🔗 **Connection Addon** (`modules/addons/paymenthoodconnect/`)
The **PaymentHood Connection** addon module is the admin page (**Addons → PaymentHood Connection**) where the shop is connected to a PaymentHood project, connected to another project, or disconnected. WHMCS opens an addon's admin page only for a signed-in administrator whose role was given access to it, and every action on the page is a form post that carries WHMCS's CSRF token.

**How a connect works:**
1. The admin presses **Connect PaymentHood**. The plugin makes a random state and a secret code verifier, keeps them in the admin's WHMCS session for 15 minutes, and sends the browser to `https://console.paymenthood.com/connect` with the SHA-256 of the verifier (the code challenge), the address to come back to, and `apiVersion=3`, the connect's protocol
2. On PaymentHood's console the merchant signs in, chooses one of their projects (or makes their first) and its shop, and confirms
3. The console sends the browser back with the project id and a code that lives one minute. The plugin checks the admin, the pending connect and its state, uses the pending connect up, and only then trades the code and the verifier for the project's two app keys, server to server, on PaymentHood's merchant API (`POST https://merchant-api.paymenthood.com/v1/projects/{projectId}/connections` with `{"authorizationCode": "...", "codeVerifier": "...", "apiVersion": 3}` and no key: the code is its own proof)
4. The project id and name, both app ids, both keys (`ph_live_…` and `ph_sandbox_…`, each app's `apiKey`), both shop ids and both webhook signing secrets are stored together, and only for a complete answer; each app's shop is then subscribed to its payment events, with the callback's address and the webhook token as its Bearer token (`PUT /v1/apps/{appId}/event-subscription`, with that app's key: the key's own shop)

An answer of anything but shop keys of the merchant API (`ph_…`), each with its shop and its signing secret, is refused, and nothing of it is stored.

**How a disconnect works:** the admin presses **Disconnect**. Both apps' ids and keys are read once, before any call, and every call is made with them. For each key, the live slot's, then the sandbox slot's, the key first reads its shop's event subscription (`GET /v1/apps/{appId}/event-subscription`), as a copy of the store (a staging site made from its database) holds the store's own keys, and another store may have taken the shop: whose the shop's events are decides.
- Posted to this WHMCS's own callback, the one under its System URL, where the admin's request (the disconnect's, or the one that started a reconnect) came to the System URL's host and port: the key ends the subscription (`PUT /v1/apps/{appId}/event-subscription` with `{"url":null}`), so PaymentHood sends no more events to a callback that now refuses them, then retires itself (`DELETE /v1/apps/{appId}/key`, with that key as its Bearer token), so the keys WHMCS no longer holds are no keys at PaymentHood either.
- Posted to another site's address: neither the subscription nor the key is touched, as that site, a copy of this one or the store that took the shop, gets the shop's events and pays with the same key.
- No subscription, on the System URL's host as above: the key is retired.
- Reached at another host than the System URL's: this site is a copy whose System URL was not changed, as a copy made from the store's database carries the store's, so neither the subscription nor the key is touched. Where the request names no host, neither is.
- A key refused (`401`) works no more: there is nothing to retire.
- No answer that says (none, a timeout, a `5xx` or another status), no System URL to compare with, or no app id to ask with: neither is touched.

The connection here is cleared all the same, and where a key and its shop's events were left, the page says what and why in one sentence, such as "PaymentHood sends the events of the Live app's shop to staging.example.com, so its key and events were left as they were; only this site's connection was cleared." or "This site is reached at staging.example.com, though WHMCS's System URL names shop.example.com, so the key and events of the Live app's shop were left as they were; only this site's connection was cleared." (with a link to the shop's page in PaymentHood's console where whose they are could not be told). The address is compared by the rule every PaymentHood plugin uses: the scheme and the host in any case, a port written as the scheme's default (443 of `https`, 80 of `http`) the same as none, and the path and the query exactly as written, nothing decoded (`%2F` is no `/`); `http` and `https` are two addresses. The read waits 5 seconds at most, each other call 10. Any shop key the store holds is retired, whatever slot it sits in, under that slot's app id, and is named by its own mode (`ph_live_` or `ph_sandbox_`); every key's form is checked before the first call, and a token kept by a connection of a version before 1.5.0 is not sent. The connection is then removed, whatever PaymentHood answered, but only where it is still the one read at the start: a connect another admin stored meanwhile is kept, and the page says so ("The store was connected again while it was being disconnected, so that newer connection was kept."). Where PaymentHood did not confirm a step it was sent (a key's `DELETE` answered anything but `204`, a shop's end anything but `200`), the page warns of it, in the words every PaymentHood plugin uses, with a link to the shop's page in PaymentHood's console (to the console's apps where the app or the shop is not known): "PaymentHood could not confirm that the store's key of the {Live|Sandbox} app was retired; if it is still active, revoke it in the PaymentHood console, on its shop's page." and "PaymentHood could not confirm that the store's events of the {Live|Sandbox} app were stopped, so it may still send them; stop them in the PaymentHood console, on its shop's page." The warnings stay in the admin's WHMCS session for an hour: a later connect or disconnect adds its own and erases none, and a Disconnect sent twice, which finds no key the second time, still shows them.

**A connect that replaces a connection** (**Connect to another project**, or a connect to the same project again) retires the replaced keys the same way, once PaymentHood's answer is complete and stored: the keys it replaces are read with no call between that read and the store, and a connect that is refused, answers something the plugin refuses or can't be stored leaves the connection as it was, working, and retires nothing. Each replaced shop's subscription is read with its old key before the new shops are subscribed, and decides as at a disconnect: a copy of the store that reconnects leaves the store's key and events. A replaced shop that the new connection subscribes again (same app, same shop) is not ended, as its new subscription replaces the old one, and a key the new connection holds is never read with nor retired. The new connection goes on as ever whatever PaymentHood answers, takes the events of the shops it subscribes, and the page shows the same warnings and sentences as Disconnect's for each replaced key or shop, ending "only this site's connection was replaced."

**Key Functions:**
- `paymenthoodconnect_output()` - The admin page and its three actions (connect, callback, disconnect)
- `PaymentHoodConnection::storeConnection()` / `clearConnection()` - Stores or removes the connection in one database transaction
- `PaymentHoodConnection::subscribeEvents()` - Subscribes an app's shop to its payment events
- `PaymentHoodConnection::retireKeys()` - Ends each shop's event subscription that posts to this WHMCS and retires each app's key at PaymentHood, at a disconnect or for the keys a connect replaces

---

#### 🔄 **Callback Handler** (`modules/gateways/callback/paymenthood.php`, its answers made by `modules/addons/paymenthood/paymenthoodcallback.php`)
Handles payment notifications and return URLs:
- **POST requests**: Events from PaymentHood's merchant API (a CloudEvent per change of a payment, `payment.updated`, or a `test` event). A body of another shape (a webhook of PaymentHood's earlier API, which is gone) is refused with 400
- **GET requests**: Customer return after payment, sent on to the invoice's page, which says paid only once the invoice is paid

**Payment State Processing** (`modules/addons/paymenthood/paymenthoodinvoice.php`, class `PaymentHoodInvoice`, one path for the customer's return, an event and the renewal cron; the payment's `status` in brackets). The payment is read again by its id, in its app, once the invoice's lock is taken, and that read is applied: a read taken before a refund, and applied after waiting for the lock while another request applied that refund, would otherwise record a payment refunded since. The read again is checked as the first read is (the payment's id, a status this version acts on, the invoice's reference) and given 8 seconds, fewer than another request waits for the lock; one that does not pass is not applied now (an event is answered 503, the customer's return shows the invoice's pending page):
- `Captured` (`captured`, ready to fulfil) → Records the captured amount, in the currency it was captured in, once (the WHMCS transaction id is PaymentHood's payment id, the fee PaymentHood's plus the provider's), and accepts every pending order of the invoice once it is paid; a part captured leaves the invoice with its balance and its orders pending. A payment that tells no captured amount or currency is not recorded (it is logged for an admin), and one recorded before 1.5.0, under the number PaymentHood's earlier API gave it, is not recorded again under its id
- Captured, not ready to fulfil, and not recorded (as the client area takes it: by its id, or a capture recorded before 1.5.0 of its captured amount), on an invoice still to be paid (`Unpaid`, `Payment Pending`, `Collections`): a first read that shows several steps at once, its earlier events missed, or come after → Never marks the invoice paid, and binds it to the payment. Its notes name it plainly, as a client reads them on the invoice and its PDF:
  - Refunded in full, or its dispute lost: the payment did not go through. A renewal's invoice stays unpaid and its customer is mailed once (`PaymentHood renewal payment … failed: it was refunded in full (paid 10.00 USD, refunded 10.00 USD).`); a new order's invoice is cancelled with its orders (`PaymentHood payment … did not go through: …`) only where the module may cancel it, as for a failed payment (below). A dispute lost is told to the admins too, once: the invoice's page then sends no second notice of it
  - Refunded in part, a refund on its way or of an outcome unknown, a refund of a capture that tells no amount (or of nothing captured), disputed, held for review or on hold; or its money gone back from an invoice the module may not cancel: nothing is recorded, and the invoice stays unpaid. The admins get a system email and an activity line, `A PaymentHood payment of Invoice ID: N needs a check.`, then the invoice is noted (`PaymentHood payment …, refunded in part: paid 10.00 USD, refunded 4.00 USD. It is being checked: this invoice is not marked paid until then.`): once per payment and what it shows (its state, its amounts, its dispute, its review hold; amounts compared as written one way, 4.0 as 4.00), so a refund that grows, a dispute that comes or a review hold added is told again; an email that did not go through is sent on a later read. See [Payments to Check](#payments-to-check)
- `Refunded` (`captured` with a refunded amount) → Marks the invoice Refunded where it is Paid, the payment was refunded in full, and its capture covered the invoice's total and was all it was paid: its one incoming transaction (by the payment's id, or a number PaymentHood's earlier API gave it at its captured amount), no credit applied. Otherwise the invoice stays as it is, as WHMCS keeps an invoice it refunds in part, and is noted so: a refund in part, one payment of several (another one's number of the earlier API among them), an unpaid invoice whose installment went back (its balance due again), a cancelled invoice; an invoice marked Refunded before stays so. Its notes are kept with the refund below them, only where WHMCS recorded the payment's capture on the invoice (by its id, or a capture recorded under the number the earlier API gave its payment). A refund in full is at least what the payment captured (a positive amount), in its currency, to its last decimal, with nothing on its way. Each succeeded refund WHMCS did not record is added to the invoice's transactions once, by its refund id, in the invoice's currency only, naming the capture it refunds (its `refundid`, as WHMCS's own refund does). A refund started from WHMCS is WHMCS's to record from its answer: it is left to that answer for 10 minutes, and to WHMCS's write for 2 minutes after a request claimed it (the event answered 503 meanwhile), then added, its answer lost, its claiming request ended without WHMCS's write, or its refund made after a person's approval. A payment refunded with no succeeded refund yet is applied again later, and a refund recorded here that failed since is noted on the invoice for an admin to reverse
- `Failed` (`failed`, `canceled`, `expired`) → Cancels a new order's invoice, then every pending order of it, where the module may cancel it: the invoice is unpaid, still to be paid through PaymentHood, has no incoming transaction of a positive amount (of any gateway) and no credit applied, and pending orders alone await it (none accepted or active), one at least a checkout's (the order this module makes for an invoice paid without one is none). Its note names the payment (`PaymentHood payment … did not go through: it failed.`), and an invoice the module cancelled so has its pending orders cancelled on a later delivery where WHMCS did not cancel them the first time. A renewal's invoice (a hosting service's that recurs; a service addon's or a domain's, Active or Suspended), or one the module may not cancel (standalone, an order of it accepted by hand, moved to another gateway, paid in part), stays unpaid (`PaymentHood payment … failed: this invoice stays unpaid.`), its orders as they are, and its customer is mailed once per payment, whichever of these the invoice is taken for. A payment that expired unused sends no "payment failed" mail. An invoice an admin cancelled by hand is never touched: its orders are never cancelled, and its payment's refund changes nothing of it. What WHMCS writes after these reads is not seen
- Anything else (`created`, `pending`, `authorized`, or captured and held for review, disputed or on hold where WHMCS recorded its capture, or on an invoice that is paid or cancelled) → Changes nothing yet; nor does a payment in a status this version does not know, or without its id

An invoice is bound to the app it was last sent to pay in (its `paymenthood_app_id`, written before the customer is sent to pay or a renewal is charged): a payment of the other app changes nothing of it, and a capture so left is logged for an admin.

Every step that changes an invoice runs under the invoice's lock and reads the invoice, its custom fields and its notes again inside it, and every answer of WHMCS is checked. A step that did not go through (the lock not taken, WHMCS refusing, the database) leaves the payment unapplied: an event is answered 503 and PaymentHood sends it again (in production it retries a live app's event for 10 days, then shows it as failed on the shop's Events card in PaymentHood's console, where **Send all now** sends all of the shop's failed events again, and its waiting ones at once; on stage, and a sandbox app's, for 15 minutes), the customer's return shows the invoice's pending page, and an invoice whose status, or kind (a renewal or a new order), could not be read is never cancelled.

**Security Features:**
- Webhook token validation via Bearer authentication (constant-time comparison)
- An event is checked by its Standard Webhooks signature (`webhook-id`, `webhook-timestamp` within 5 minutes, `webhook-signature`), with the signing secret of the app its `source` names. The live app's events are always taken; the sandbox app's only while the store is in sandbox mode (others are answered 200 and skipped), so a test payment never settles or cancels an invoice of a live store. An unsigned, stale or wrongly signed event, or one of an app this store is not connected to, or holds no current key of (a connection made before 1.5.0), is refused and no invoice is touched. A signed event whose payment names no invoice of this WHMCS (its reference is no invoice's number, or one this WHMCS does not have, as a payment of another store of the shop) touches no invoice either: it is answered 200 and skipped, as PaymentHood would send a refused one again for days, and logged for an admin. It is answered 2xx only when it was processed, 4xx when it can never be, 5xx when it may be later (PaymentHood sends it again)
- The event's body is not trusted for payment state: the callback re-reads the payment from the PaymentHood API (an event's by its id, which must be the event's), reads it again by its id under the invoice's lock before it changes the invoice, and takes an invoice by its number alone, as the module writes it
- Payment is recorded once per PaymentHood transaction, under a per-invoice lock
- A captured payment is not recorded automatically if the invoice is Cancelled or in a different currency; it is logged for admin review
- HTTPS-only communication

---

#### 🎯 **Core Handler** (`modules/addons/paymenthood/paymenthoodhandler.php`)
Central business logic class containing:

**Payment Processing:**
- `handleInvoice()` - Main invoice payment flow
- `createAutoPayment()` - Automated recurring payments
- `checkInvoiceStatus()` - Payment state verification

**System Integration:**
- `getGatewayCredentials()` - Retrieves stored API credentials
- `getSystemUrl()` - Dynamic URL generation
- `paymenthood_getPaymentBaseUrl()`, `paymenthood_ConsoleUrl()` - PaymentHood's addresses, the merchant API's and the console's: production's, or another deployment's from `configuration.php` (see [Another PaymentHood Deployment](#another-paymenthood-deployment))

**Merchant API** (`modules/addons/paymenthood/paymenthoodmerchantapi.php`, class `PaymentHoodMerchantApi`): the store calls PaymentHood's merchant API at `https://merchant-api.paymenthood.com/v1/apps/{appId}` with its shop's key (`ph_…`, from a connect of 1.5.0 or later), and makes every call of its own there, its connect's among them; it calls no other API of PaymentHood's. A store that still holds a token of PaymentHood's earlier API, from a connect before 1.5.0, makes no call with it: its admin pages say to connect again, a payment start shows the customer a plain message and tells the admins why, and a renewal is not charged. Every call has a 10 second connect timeout and a 30 second total timeout (a renewal's charge 60 seconds); a refusal is a problem (RFC 9457), logged by its status, code and trace id, never with the key.
- A payment starts as `POST /v1/apps/{appId}/payments` (the invoice's id as its reference and its order, the amount in its currency's own decimals, as ISO 4217 has them: `1234` of JPY, `12.50` of USD, automatic capture, the customer with their telephone in E.164, the return address) and `POST .../payments/{paymentId}/checkout-sessions`, whose link the customer is sent to, with the customer's language added as `lang` (the client area's language as they see it now, else the client's own, else the store's, as its locale's tag: `pt-BR`), which PaymentHood's page opens in where it has it; its look follows the customer's device. The invoice's open payment gets a new session while it asks what the invoice asks now (its amount due and currency); one made for another amount, or one that ended, is shown as ended, and the admins hear of the first. Only the invoice's own payment, with its id, is opened, and the invoice is bound to the payment's app first. An amount with a fraction its currency can't hold (a yen fraction from tax) is sent as it is, never rounded: PaymentHood refuses it, the customer is told the payment could not start, and the admins hear PaymentHood's reason
- A payment is made for an unpaid invoice alone
- The invoice's payment is looked up as `GET /v1/apps/{appId}/payments?referenceId={invoiceId}&pageSize=1`; an answer without its list, an entry that is no payment, or a payment of another reference, leaves it unknown: the renewal cron charges nothing then. The invoice page keeps credit and the other payment methods blocked while the invoice's payment may still be paid or settle (created, pending, authorized, captured and ready but not recorded yet, or unknown); while it is captured, not recorded and held for the shop to check (refunded in part, disputed, held for review, on hold), where the page says the payment is being checked; and while its money went back from a new order's invoice that is about to be cancelled. Once it failed, was canceled or expired, or its money went back from a renewal's invoice, or from one the client was sent to pay another way, the client pays another way, and the page says it can no longer be paid online. A checkout is blocked only by a payment in progress (the client's latest unpaid PaymentHood invoice may be an older one, held). Where the client area alone reads a payment that its events and the customer's return would have applied (a capture ready and not recorded, a hold not noted and told, a new order's invoice not cancelled, a renewal's failure not noted), it applies it, as they would, under the invoice's lock; one that does not go through there (an order WHMCS did not accept) is the cron's to finish. The app's status is `GET /v1/apps/{appId}`; only the app of the mode in use marks the app inactive on the admin pages, or clears it
- A capture is recorded with the payment's fee, PaymentHood's and the provider's together (`fees.platformFee` and `fees.providerFee`), and its provider (`provider.type`), which the invoice's notes, its transaction and the transactions report name as PaymentHood's list of providers does (`GET /v1/providers`, which needs no key, kept an hour: `authorizeNet` is `Authorize.Net`), or, where the list can't be read, by its word with a capital (`AuthorizeNet`)
- Links into PaymentHood's console go to the app's pages: `/apps/{appId}/gateways`, `/apps/{appId}/payments/{paymentId}` (by the payment's id, or the number PaymentHood's earlier API gave a payment it made) and `/apps/{appId}/billing` (an inactive app's project)
- The checkout page's ways to pay are the app's gateways in the currency the customer pays in (`GET /v1/apps/{appId}/gateways?currency=…`, with the shop's key: a signed-in client's currency, else the cart's, else the store's default; every gateway where none can be read): a card row where a gateway takes a card on PaymentHood's card form, a bank account row where one takes a bank account typed on it, then a row for each provider whose gateway sends the payer to the provider's own page, named as the provider (never as a gateway's own name in the console, the merchant's label), with the provider's logo. A logo on `checkout.paymenthood.com` is fetched through the store's icon proxy, which fetches from that host alone; one on another host, a white-label checkout's own domain, is loaded by the payer's browser as it is
- PaymentHood is offered only where its checkout page offers a way to pay in the currency: a gateway that takes it has a way to pay there (`waysToPay`; a gateway with none is one the app's checkout methods leave out, and a payer sent there with only such gateways would find no way to pay). The cart's checkout lists PaymentHood only then, not where the app takes no payments (its project unpaid or closed), nor where the app's gateways can't be read. In place of an invoice's Pay button, or of the start of its payment, the payer is shown the currency notice where none has a way to pay, the inactive app's notice where the app takes no payments, and a short notice that this payment method is temporarily unavailable where the gateways could not be read; no payment is made, and the admins hear of the last two. Every read of the app's gateways (the cart's, an invoice's, the payer's browser's list of the ways to pay) waits 5 seconds at most, so no page is held long. The cart's and the invoices' answer is kept for every visitor, by app and currency, for 5 minutes (a failed read for one), in a setting of the gateway; a connect drops it with the keys it replaces, and any read that finds the app taking no payments drops the app's at once

**Subscription Detection:**
- Automatically identifies recurring services
- Shows appropriate payment method options in checkout

---

#### ⏰ **Cron Hook** (`includes/hooks/paymenthood-cron-hook.php`)
Automated background task that:
- Runs after each WHMCS cron execution
- Identifies unpaid invoices with due dates matching subscription renewal dates
- Attempts automatic payment using saved payment methods: `POST /v1/apps/{appId}/payments` with `savedPaymentMethod: {}` (the customer's default saved method), charged within the call for the invoice's balance (what is left to pay), in its client's currency (the store's default only for a client that names none); the payment's event records it. WHMCS is asked again before the charge: an invoice paid, moved to another gateway or given to another client since the batch chose it is not charged. An invoice whose payment is paid, failed, or a checkout payment nobody paid is not charged again, nor one whose balance, currency or payment could not be read, or whose client or client's currency is not in WHMCS (the next run tries again). The payment the cron finds is applied as its event applies it, so a renewal whose events were all missed is recorded, noted or told to the admins all the same: a paid one whatever its age, any other while its events could still come (11 days since its last change), so the first run after an update does not mail the customers of old unpaid renewals at once. A payment whose application by the cron, or by the client area, did not go through (its capture recorded, then an order WHMCS did not accept) is applied again at the cron's next runs, whatever the invoice's status, for 10 days; then it is left to an admin with an ATTENTION line in the module log, and the cron applies that invoice no more, neither then nor later. One of the sandbox app waits while the store is live
- Processes only invoices with recurring billing cycles
- Logs all auto-payment attempts

**Targeted Invoices:**
- Status: `Unpaid`
- Due date matches hosting next due date
- Billing cycle: Not `Free` or `One Time`
- Has recurring services attached

---

#### 🎨 **Customer Portal** (`modules/addons/paymenthood/templates/manage-subscription.tpl`)
Smarty template for subscription management:
- Displays verified payment methods
- Shows provider and masked card numbers
- Links to PaymentHood customer panel
- Add new payment methods interface

---

## 🚀 Installation

### Prerequisites
- WHMCS 8.0 or higher. Compatible with the latest WHMCS, 9.1 (version 1.3.0 was tested on 9.1.0: activation, one-time payment and webhook signature verification)
- PHP 7.4 or higher (WHMCS 9.0 and later themselves require PHP 8.2 or higher)
- cURL extension enabled
- MySQL/MariaDB database
- Valid PaymentHood merchant account

### Step 1: File Installation
1. Download the plugin files
2. **IMPORTANT**: Upload ALL directories and files to your WHMCS installation root while preserving the exact folder structure:
   ```
   /path/to/whmcs/includes/hooks/paymenthood-checkout-label-hook.php
   /path/to/whmcs/includes/hooks/paymenthood-cron-hook.php
   /path/to/whmcs/includes/hooks/paymenthood-payment-profiles-hook.php
   /path/to/whmcs/modules/addons/paymenthood/paymenthoodhandler.php
   /path/to/whmcs/modules/addons/paymenthood/paymenthoodmerchantapi.php
   /path/to/whmcs/modules/addons/paymenthood/paymenthoodcurrency.php
   /path/to/whmcs/modules/addons/paymenthood/paymenthoodinvoice.php
   /path/to/whmcs/modules/addons/paymenthood/templates/connection-status.php
   /path/to/whmcs/modules/addons/paymenthood/templates/manage-subscription.tpl
   /path/to/whmcs/modules/addons/paymenthoodconnect/paymenthoodconnect.php
   /path/to/whmcs/modules/addons/paymenthoodconnect/paymenthoodconnection.php
   /path/to/whmcs/modules/addons/paymenthoodconnect/paymenthood-logo.png
   /path/to/whmcs/modules/addons/paymenthoodconnect/whmcs.json
   /path/to/whmcs/modules/gateways/paymenthood.php
   /path/to/whmcs/modules/gateways/callback/paymenthood.php
   /path/to/whmcs/modules/gateways/paymenthood/get-payment-profiles.php
   /path/to/whmcs/modules/gateways/paymenthood/icon-proxy.php
   /path/to/whmcs/modules/gateways/paymenthood/paymenthood-logo.png
   /path/to/whmcs/modules/gateways/paymenthood/whmcs.json
   /path/to/whmcs/modules/reports/paymenthood_transactions.php
   ```
3. Verify that the `modules/addons/paymenthood/` directory exists with the `paymenthoodhandler.php` file inside it
4. Ensure all PHP files have proper read permissions (typically 644)

### Step 2: WHMCS Configuration
1. Log in to WHMCS Admin Panel
2. Navigate to **System Settings → Payment Gateways**
3. Click on **All Payment Gateways** tab
4. Find **PaymentHood** and click **Activate**

### Step 3: Connect to PaymentHood
1. Navigate to **System Settings → Addon Modules**, find **PaymentHood Connection** and click **Activate**
2. Click **Configure** on it, tick your administrator role under **Access Control** and save. Only the roles ticked there can connect or disconnect the shop
3. Open **Addons → PaymentHood Connection** (the PaymentHood gateway settings page links to it) and click **Connect PaymentHood**
4. You'll be redirected to PaymentHood Console. Sign in with your merchant credentials
5. Choose the project to connect this WHMCS to (or make your first) and confirm
6. You'll be redirected back to WHMCS, where the page shows the project you are connected to

Finish the connect within 15 minutes, in the browser you started it in. The address PaymentHood sends you back to is built from the WHMCS **System URL** and is always `https://` (except on `localhost`), so open the admin area through that address.

### Step 4: Verify Installation
- **Addons → PaymentHood Connection** and the gateway settings page show "Connected to project", with the project ID, the live app ID and the sandbox app ID
- **Utilities → Logs → Module Log** has a `connect_completed` entry for the module `paymenthood`
- Test with a sample invoice. A shop connected for the first time starts in sandbox mode; untick **Use Sandbox Mode** in the gateway settings to take live payments

### Upgrading to 1.6.0
PaymentHood's merchant API serves its paths under `/v1/` alone, where they were under `/v2/`, so an earlier version of this module no longer reaches it: update to this version. From 1.5.0 or later, upload the new files over the old ones, the new `modules/addons/paymenthood/paymenthoodmerchantapi.php` among them (from 1.5.0 to 1.5.4, the new `modules/addons/paymenthood/paymenthoodcurrency.php` too, and from 1.5.0 or 1.5.1, the new `modules/addons/paymenthood/templates/invoice-payment-held.php`): the shop stays connected, its keys and its payment events go on as they are, and nothing is to be set. `modules/addons/paymenthood/paymenthoodv2.php` is no longer used, and may be deleted. From any version before 1.5.0, the update is the same two steps:
1. Upload all the new files over the old ones, `modules/addons/paymenthood/paymenthoodmerchantapi.php`, `paymenthoodinvoice.php` and `paymenthoodcallback.php` among them. `modules/addons/paymenthood/templates/invoice-continue.php` is no longer used, and may be deleted.
2. Connect the shop again: open **Addons → PaymentHood Connection**, click **Connect to another project** and choose the same project and its shop. Coming from 1.3.x or earlier, first activate the **PaymentHood Connection** addon and give your administrator role access to it, as in Step 3: it replaces the **Activate PaymentHood** button.

Until the shop is connected again, it takes no PaymentHood payments: an earlier version's keys were tokens of PaymentHood's earlier API, which it no longer takes. The connection page and the gateway settings say so. The connect stores the shop's keys and its project's name, subscribes the shop to its payment events, and keeps the shop's mode (sandbox or live) and its other settings. Payments made before stay as they are: a refund of one finds it by its invoice, and a capture recorded before is never recorded twice. When a subscription fails, the connection page says so as a failed step, naming the app, and **Utilities → Logs → Module Log** (`gateway_event_subscription_completed`) has PaymentHood's answer: connect again to the same project.

---

## ⚙️ Configuration

### Connection
**Addons → PaymentHood Connection** shows which PaymentHood project this WHMCS is connected to (its name, the project ID, the live app ID and the sandbox app ID) and has two actions:
- **Connect to another project**: runs the connect again. On PaymentHood's console you choose the project: the same one, to fetch its keys and webhook signing secrets anew, or another one, to move this WHMCS to it. A connect replaces the connection that was there before, whole, and retires its keys at PaymentHood once the new connection is stored, as **Disconnect** does; where one is not retired, the page warns of it, linked to its old shop's page
- **Disconnect**: ends each shop's event subscription that posts to this WHMCS and retires its key at PaymentHood (a shop whose events another site gets, a copy of the store or a store that took the shop, keeps both, as that site pays with the key), then removes the stored project, both app IDs, both keys, both webhook signing secrets and the webhook token, unless another admin connected the store meanwhile. PaymentHood then takes no payments until the shop is connected again. Where PaymentHood can't be reached, or does not confirm a key retired or a shop's events stopped, the shop is disconnected all the same, and the page warns of each, with a link to its shop's page in PaymentHood's console

Neither changes **Use Sandbox Mode**: a shop keeps the mode it had. Only a shop that is connected for the very first time starts in sandbox mode.

### Gateway Settings
A connect stores, together and only when PaymentHood's answer is complete:
- **Project**: The project's ID and name
- **App IDs**: Your live and your sandbox PaymentHood application identifiers
- **Access Tokens**: One key per app: a merchant API key of the app's shop (`ph_live_…`, `ph_sandbox_…`)
- **Shop IDs**: The shop each key is of, in each app (`LiveShopId`, `SandboxShopId`)
- **Webhook Token**: Auto-generated for webhook authentication, one per connected project. A connect to another project makes a new one
- **Webhook Signing Secret**: Received from PaymentHood at the connect, one per app (sandbox and live). Stored with the app credentials, never shown back and never logged

### Payment Events
Each shop is subscribed to its payment events when it is connected, and its subscription is ended when it is disconnected, where it still posts to this WHMCS:
- **Endpoint**: `https://yourdomain.com/modules/gateways/callback/paymenthood.php` (your WHMCS System URL)
- **Events**: an event is a CloudEvent with the payment's id; the callback reads the payment back and acts on it. It carries the webhook token as its Bearer token and is signed per Standard Webhooks with the app's signing secret

The signing secret is fetched only during a connect. If the secret is rotated in PaymentHood, open **Addons → PaymentHood Connection**, click **Connect to another project** and choose the same project again, so WHMCS picks up the new one; until then its events are refused with 401.

### Refunds
A refund from the WHMCS admin area (**Refund through Gateway**) refunds the payment of the WHMCS transaction being refunded, whole. The transaction's id is the payment's: it is read (`GET /v1/apps/{appId}/payments/{paymentId}`) in the app the invoice records it was paid in, whichever mode the store is in now (a transaction recorded before 1.5.0, a number, is the invoice's payment, found by its reference), with its refunds (`GET .../payments/{paymentId}/refunds`), and refunded as `POST .../payments/{paymentId}/refunds` with the refund's own reference, one per refund of the transaction, not per try: `invoice-{id}-refund-{8 hex digits of the transaction}-{n}`. A try sent again names the same refund while that refund is on its way, made and not recorded in the invoice, waiting for approval, or of an outcome lost at its provider: PaymentHood answers it, or sends it on where it stopped, rather than make another, so **Refund again** is always safe. After one that failed, was rejected or is recorded, the next number. No refund is made where the payment's refunds could not be read:
- The shop's key refunds only with the shop's **Refund payments** scope, which is off by default: turn it on for the shop on the **Shops** page of PaymentHood's console. No two-factor code is asked
- A refund above the shop's daily refund limits waits for a person's approval on that page. WHMCS records nothing until then, and the admin is told so; once it is made, PaymentHood's event marks the invoice Refunded and adds the refund to its transactions
- A refund answered made, or on its way at its provider, is recorded in WHMCS at once, as WHMCS books a refund, and noted on the invoice first, with the time: that note is the request's claim of the refund for 2 minutes. One that PaymentHood's event recorded meanwhile is refused as recorded already, so WHMCS adds no second row; so is one a second request answers while the first one's claim holds (a double click, two admins), whose admin is told to refresh the invoice. A claim older than 2 minutes is a request's that ended without WHMCS's write: **Refund again** takes it over, and WHMCS records the refund. If its provider fails a refund recorded on its way, the invoice notes it and the module log tells an admin to reverse its transaction by hand: WHMCS keeps no undo of a refund
- An answer that was lost (no answer, a server's error) or that names no status this module knows, a 202 among them, is read back by the reference first. A refund made is recorded; one its provider refused, which can come back as a 500, tells why; one on its way may have stopped before PaymentHood sent it, and **Refund again** records it. None found is no proof none is made, as a proxy may answer while PaymentHood still works on the try: the invoice notes it, and the admin is sent to the payment in PaymentHood's console before refunding any other way. One that could not be read back either (a list holding an entry that is no refund among them) is noted on the invoice, and the admin is told to refund again
- PaymentHood's event adds a refund started from WHMCS that WHMCS did not record once it is 10 minutes old and no request's claim of it holds, noted or claimed on the invoice or not; before that, the event is answered 503 and PaymentHood sends it again. In production PaymentHood retries a live app's event for 10 days, then shows it as failed on the shop's Events card in PaymentHood's console, where **Send all now** sends all of the shop's failed events again, and its waiting ones at once; on stage, and a sandbox app's, it retries for 15 minutes: there a refund whose answer was lost is recorded by **Refund again**, or by hand. A refund an admin added by hand under another id stands for it, and is not added again; a refund's id on another invoice, or as money in, is not this invoice's
- A part of a payment, a payment of another invoice, or one taken in another currency than the invoice's (or in one PaymentHood or WHMCS did not tell), is refused before PaymentHood is asked, as PaymentHood refunds a payment whole. The amounts are compared to the currency's last decimal (a refund of 10.000 KWD is no refund of a 10.004 KWD capture), and the refund carries the amount WHMCS records (`amount`), which PaymentHood refuses where it is not the payment's whole captured amount
- A payment whose provider cannot refund through PaymentHood is refunded in the provider's dashboard, then recorded with **Mark as refund** on the payment in PaymentHood's console; the invoice is then marked Refunded
- What WHMCS does not record (an approval to wait for, a lost answer, a refund recorded already, a scope to turn on, a payment refunded already, a refund on its way that was made outside this WHMCS, which the admin finds in PaymentHood's console) is shown to the admin in a dialog, and written to the gateway log

### Payments to Check
A payment PaymentHood captured that WHMCS did not record, and that is not ready to fulfil (refunded in part, disputed, held for review, on hold), or whose money went back from an invoice the module does not cancel, is held for the shop to check: the admins get a system email and an activity line, `A PaymentHood payment of Invoice ID: N needs a check.`, with a link to the payment in PaymentHood's console, and the invoice's notes name the payment and what it paid and refunded. The invoice stays unpaid, and its client is shown that the payment is being checked, with no other way to pay. WHMCS's own overdue reminders, and for a renewal its automatic suspension, keep running on it as on any unpaid invoice: settle it soon. To keep a service from being suspended meanwhile, tick **Override Auto-Suspend** on it (the client's **Products/Services** tab) and enter a date: WHMCS waits until then to suspend it if it is still unpaid. Leave the invoice's due date as it is: the module takes a renewal by its due date. To settle it:
- **The payment is to stay** (refunded in part, the rest kept): record it in WHMCS in two steps, as the note names it (say, paid 10.00 USD, refunded 4.00 USD):
  1. **Add Payment** on the invoice: the payment method PaymentHood, the amount it paid before its refund (10.00), and the PaymentHood payment ID the note names as the transaction ID.
  2. Read the invoice's transactions first: PaymentHood's event may have booked the refund since step one (a refund transaction of its refund ID). Enter only what is refunded and not booked yet, and skip this step where all of it is booked. On the invoice's **Refund** tab, refund that transaction for that amount (4.00 where none is booked), its **Refund Type** **Manual Refund Processed Externally**: WHMCS records the refund, and sends nothing to the gateway. Leave **Reverse Payment** unticked: ticked, it undoes the payment's effects, such as moving the service's next due date back. Never refund through the gateway, which would ask PaymentHood to refund the payment again.

  WHMCS then shows the invoice Paid, where what was paid covers it, with the payment of 10.00 and the refund of 4.00 among its transactions; refunding a Paid invoice also makes a credit note (see WHMCS's [Invoices](https://docs.whmcs.com/Invoices), Refund a Transaction). Neither step sends PaymentHood anything, and the module books nothing of them a second time: a later read of the payment finds its capture recorded under its ID, and takes the refund recorded by hand for PaymentHood's
- **The money goes back**: refund the rest in PaymentHood's console. Refunded in full, the payment did not go through: a new order's invoice is cancelled with its orders where the module may cancel it (see `Failed` above), and otherwise stays unpaid for another way to pay, as a renewal's does
- **A review hold**: release it in PaymentHood's console. The payment is then ready, and its next read records it, with nothing to do in WHMCS
- **A dispute**: its outcome settles it. Won, the payment is ready, and its next read records it; lost, it did not go through, as a payment refunded in full

### Cron Configuration
Ensure WHMCS cron is running regularly:
```bash
*/5 * * * * php -q /path/to/whmcs/crons/cron.php
```

The PaymentHood cron hook runs automatically after each WHMCS cron execution.

---

## 💳 Payment Flow

### Customer Payment Journey

#### One-Time Payment
1. Customer views unpaid invoice
2. Clicks "Pay Now with PaymentHood" button
3. Redirected to PaymentHood hosted checkout
4. Enters payment details
5. Payment processed and captured
6. Redirected back to WHMCS with success message
7. Invoice automatically marked as paid

#### Recurring Subscription
1. System detects invoice with recurring service
2. Cron job identifies due invoice
3. Attempts auto-payment with saved payment method
4. If successful, invoice marked as paid
5. If failed, customer receives payment reminder
6. Customer can manually pay or update payment method

## 🛠️ Development & Debugging

### Logging
All operations are logged via WHMCS's `logModuleCall()`:
- Navigate to **Utilities → Logs → Module Log**
- Filter by module: **paymenthood**

### Common Log Actions
- `link called` - Payment button generation
- `callback-status-check` - Webhook received
- `processUnpaidInvoices` - Cron execution
- `connect_started`, `connect_completed`, `connect_disconnected` - A connect was started or completed, or the shop was disconnected (with the admin, the project ID and the app IDs)
- `connect_refused` - A connect or disconnect that did not go through, with its reason (`invalid_token`, `no_pending`, `pending_expired`, `state_mismatch`, `code_expired`, `code_refused`, `project_closed`, `incomplete_answer`, ...)
- `disconnect_event_subscription_end`, `connect_event_subscription_end` - A shop's event subscription at a disconnect, or a replaced one at a connect, with the app ID and the shop: `ended` (`200`); `not_ended`, with PaymentHood's status and a reason of the module's own (`unreachable`, `refused`, `unexpected_status`); or `not_sent`: `no_subscription` (none to end), `another_address` (another site's, left with its key), `subscription_not_read` (with PaymentHood's status), `key_refused` (`401`: the key works no more), `another_host` (the admin's request came to another host than the System URL's: a copy of the store), `no_request_host`, `no_system_url`, `no_app_id`, or `same_shop` (one the connect subscribes again). Nothing of PaymentHood's answer nor of the transport's error is logged
- `disconnect_key_retirement`, `connect_key_retirement` - An app's key at a disconnect, or a replaced one at a connect, with the app ID and its shop, the app named by the key's own mode: `retired` (`204`); `not_retired`, with PaymentHood's status and a reason of the module's own (`unreachable`, `refused`, `unexpected_status`); or `not_sent` (`outdated_key`, a token of a connect before 1.5.0, `key_kept`, a key the connect keeps, or the reason its shop's subscription was left: `another_address`, `subscription_not_read`, `key_refused`, `another_host`, `no_request_host`, `no_system_url`, `no_app_id`); `connect_disconnect_superseded` - a disconnect that kept the connection another admin stored meanwhile
- `gateway_event_subscription_completed` - A shop's subscription to its payment events at a connect, with its result
- `callback_event_refused` - An event that was not taken, with its reason (`bearer_mismatch`, `signature_mismatch`, `signature_outside_window`, `unknown_app`, `outdated_key`, `payment_not_read`, `payment_mismatch`, ...); `callback_event_skipped` - one taken with nothing to do (`test`, `type_skipped`, `sandbox_event_in_live_mode`, and `not_an_invoice` or `unknown_invoice` for a payment of no invoice of this WHMCS, with its payment ID and reference)
- `callback_invoice_lock_not_taken`, `callback_payment_not_read_again`, `callback_whmcs_refused`, `callback_refund_answer_awaited` - A payment not applied now, as the invoice's lock was not taken, the payment could not be read again under it, WHMCS refused a step (with WHMCS's message), or a refund started from WHMCS is not booked by WHMCS yet; a later callback applies it
- `callback_payment_of_another_app`, `callback_captured_amount_unknown`, `callback_refund_not_booked`, `callback_refund_failed_after_booking`, `callback_payment_to_check`, `processUnpaidInvoices - renewal not settled` - What an admin settles by hand (their note starts with ATTENTION where money moved): a payment of another app than the one the invoice was sent to pay in, a capture PaymentHood told no amount or currency of, a refund in another currency than the invoice's, a refund recorded in WHMCS that failed since, a capture WHMCS did not record that the shop is to check (see [Payments to Check](#payments-to-check)), a renewal the cron recorded whose next step did not go through for 10 days; `payment_check_report_failed` - an email to the admins of a payment to check that did not go through, sent on a later read
- `api_refused` - A call to the merchant API that was refused, with its status, problem code and trace id
- `handler_checkout_not_offered` - An invoice PaymentHood's checkout page can't take now, with why (`offer`): no way to pay in its currency (`notOffered`), an app that takes no payments (`appInactive`), or gateways that could not be read (`unknown`, with PaymentHood's answer as `reason`). No payment is started, and the customer is shown the matching notice

The connect never logs the code, the code verifier, the state, a key, the webhook token, a signing secret or the address it was called with. No call logs a key, and a checkout session's link, the payer's own, is logged by its session id alone.

### Plain-PHP Checks
Eleven scripts check the parts that need no WHMCS and no network; each exits 1 when an expectation fails:
```bash
php tests/connect-check.php              # connecting, disconnecting (a shop's events another installation takes left), and what may be logged
php tests/event-check.php                # events: Bearer token, signature, app by source and mode, the payment's state, provider names
php tests/callback-check.php             # the callback's answers: an event 200 only once processed, else 503; the return's page
php tests/invoice-apply-check.php        # what a payment's state does to its invoice: record, accept, cancel, refund, bind, retry, hold
php tests/merchant-api-check.php         # the calls (payment, renewal, refund, app state, ways to pay and when PaymentHood is offered), the icon proxy's hosts; an old token calls nothing
php tests/captured-payment-check.php     # when a captured payment is recorded
php tests/order-payload-check.php        # the order sent with a payment: what it says it is for
php tests/checkout-failure-check.php     # how a customer's failed checkout reaches the administrators
php tests/payment-start-check.php        # where a payment may start
php tests/service-address-check.php      # PaymentHood's addresses, and another deployment's from configuration.php
php tests/currency-decimals-check.php    # amounts in their currency's decimals (JPY none, USD two, KWD three): sent, refunded, matched, read back
```

### Another PaymentHood Deployment
The module calls PaymentHood's production. A test WHMCS can call another PaymentHood deployment instead, by defining both of its addresses in WHMCS's `configuration.php`:
```php
define('PAYMENTHOOD_API_URL', 'https://api.example.test');          // every call (the merchant API)
define('PAYMENTHOOD_CONSOLE_URL', 'https://console.example.test');  // the console's pages and links, the connect's among them
```
Both or none: with one alone, or an address that is not `https://`, every PaymentHood call fails with an error that names the constant. A store defines neither. The merchant API is called at `PAYMENTHOOD_API_URL`'s origin (`https://api.example.test/v1/apps/...`); an address written for an earlier version, ending in `/api/v1`, works as it is. `PAYMENTHOOD_CONSOLE_API_URL`, which versions before 1.6.0 read, is read no more. After a switch, connect again under **Addons → PaymentHood Connection**, as a project and its keys belong to one deployment.

### Testing Checklist
- [ ] Connection to a PaymentHood project successful
- [ ] Connect to another project and Disconnect work
- [ ] A payment opens PaymentHood's checkout
- [ ] Events are taken (Bearer token and signature)
- [ ] Payment state updates invoice
- [ ] Cron processes due invoices
- [ ] Duplicate payment handling
- [ ] Customer portal displays payment methods

---

## 🔐 Security Considerations

### Best Practices
1. **HTTPS Required**: All communication must use TLS/SSL
2. **Event Validation**: Validates each event's Bearer token and its Standard Webhooks signature
3. **SQL Injection Prevention**: Uses Capsule ORM with parameterized queries
4. **XSS Protection**: All output is HTML-escaped
5. **CSRF Protection**: WHMCS built-in token validation
6. **Credential Storage**: Tokens stored in database, never logged
7. **Admin-Only Connection**: Connecting, connecting to another project and disconnecting are actions of the PaymentHood Connection addon's admin page: a signed-in administrator whose role has access to it, by a form post with WHMCS's CSRF token. The gateway module, the callback and the hooks, which WHMCS also runs for visitors, cannot start or complete a connect

### Connection Security
- PaymentHood gives keys only for a code together with the secret (the code verifier) behind the challenge the code was made for, and that secret never leaves the WHMCS server except in the server-to-server call
- The answer from PaymentHood's console is accepted only for the connect this admin started: a random state, kept in the admin's session, valid 15 minutes and used once
- The address PaymentHood sends the admin back to is built from the WHMCS System URL and admin folder, never from request headers, and is `https://` except on `localhost`
- An answer that lacks an app or a key stores nothing, so the keys of two projects are never stored side by side

### Token Security
- Access tokens never exposed to frontend
- Webhook tokens use cryptographically secure random generation
- An event's signature is checked as Standard Webhooks has it: HMAC-SHA256 with the key the `whsec_…` secret stands for (its base64), over the event's id, timestamp and raw body, compared in constant time
- A refused event is logged with its reason (`signature_missing`, `signature_mismatch`, `signature_outside_window`, ...), never with the secret, the header or the body
- Bearer authentication for all API calls

---

## 🐛 Troubleshooting

### Issue: Connecting Doesn't Work
**Solutions**:
1. **Addons → PaymentHood Connection** is missing or says access is denied: activate the **PaymentHood Connection** addon under **System Settings → Addon Modules** and tick your administrator role under its **Access Control**
2. The **Connect PaymentHood** button is greyed out: activate the PaymentHood gateway first (**System Settings → Payment Gateways**)
3. "No connect is waiting for this answer" after coming back from PaymentHood: start the connect from the page's button and finish it within 15 minutes in the same browser. Check that your WHMCS System URL (**System Settings → General Settings → General**) is the `https://` address you open the admin area with: PaymentHood sends you back to that address, and a different one has no session of yours
4. "PaymentHood's code ran out": the code lives one minute; start the connect again
5. Any other refusal is named, with its reason, in **Utilities → Logs → Module Log** as `connect_refused`

### Issue: Events Not Received
**Solutions**:
1. Verify webhook URL is accessible externally
2. Check firewall/security rules
3. Ensure the shop's events were subscribed at the connect (the connection page says when they were not; connect again to the same project)
4. Review module logs for authentication failures

### Issue: Duplicate Payment Errors
**Solution**: The plugin automatically handles duplicates by checking existing payment state. If invoice was cancelled, it can be recreated.

### Issue: Auto-Payments Not Running
**Solutions**:
1. Verify WHMCS cron is executing
2. Check that services have non-free billing cycles
3. Ensure invoice due date matches hosting next due date
4. Review cron hook logs

### Issue: Payment Methods Not Showing
**Solution**: Ensure customer has completed at least one payment with saved payment method option selected.

---

## 📊 Database Tables Used

The plugin interacts with standard WHMCS tables:
- `tblpaymentgateways` - Gateway configuration storage
- `tblinvoices` - Invoice status updates
- `tblinvoiceitems` - Subscription detection
- `tblhosting` - Billing cycle information
- `tblmodulelog` - Debug logging
- `tblconfiguration` - System URL retrieval

---

## 🤝 Support & Contribution

### Getting Help
- **PaymentHood Support**: support@paymenthood.com
- **WHMCS Forums**: Include "PaymentHood" in your post title

### Contributing
Contributions are welcome! Please:
1. Fork the repository
2. Create a feature branch
3. Follow PSR-12 coding standards
4. Include comprehensive comments
5. Test thoroughly before submitting PR

---

## About PaymentHood

[PaymentHood](https://www.paymenthood.com) is a payment gateway that connects your store to 40+ payment providers through a single integration — with webhook verification and server-side confirmation handled for you. Add or switch providers in the PaymentHood console without touching code, and charge one-time or recurring invoices on WHMCS.

- 🔌 **One integration, 40+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🧾 **Recurring / subscription billing** with automatic renewals
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [WHMCS integration](https://www.paymenthood.com/integrations/whmcs/) · [Installation guide](https://www.paymenthood.com/integrations/whmcs/installation/) · [Developers](https://www.paymenthood.com/developer/) · [Create a free account](https://www.paymenthood.com/pricing/)

## 📄 Project

This plugin is proprietary software provided by PaymentHood. All rights reserved.

---

## 🔄 Version History

### Version 1.6.1 (Current)
- New: PaymentHood's checkout page opens in the customer's language: the link the customer is sent to names the client area's language as they see it, else the client's own, else the store's. Where WHMCS has no locale for it, the page takes the browser's language, as before.

### Version 1.6.0
- Change: the module calls PaymentHood's merchant API at its new paths (`/v1/…`, where they were `/v2/…`), the only ones PaymentHood serves now, so an earlier version of the module no longer reaches it. A payment's provider and fee are read by their new names (`provider`, `fees.platformFee`), and an event is taken whose `source` names its app as `/apps/{appId}`, or as `/v2/apps/{appId}` in an event made before the change, which a person may send again for 90 days.
- Change: every call goes to the merchant API. The connect trades its code there (`POST /v1/projects/{projectId}/connections`, the code in the body, the connect's protocol `apiVersion=3`), each shop's events are subscribed and ended there (`PUT /v1/apps/{appId}/event-subscription`), a key is retired there (`DELETE /v1/apps/{appId}/key`), and the checkout reads its ways to pay there (`GET /v1/apps/{appId}/gateways`). The console API is called no more, and a test WHMCS's `PAYMENTHOOD_CONSOLE_API_URL` is read no more.
- Change: the checkout lists the ways to pay of the customer's currency alone (a signed-in client's, else the cart's, else the store's default): a card row, a bank account row where a gateway takes a bank account typed on PaymentHood's checkout page, and each provider once, named as the provider (no longer as a gateway's own name in the console), with its logo.
- Change: PaymentHood is offered at checkout only where its checkout page offers a way to pay in the currency, through a gateway with a way to pay there (`waysToPay`): the cart's checkout no longer lists it otherwise, nor where the app takes no payments or its gateways can't be read, and an invoice's Pay button shows the currency notice in its place, where a payer would have found no way to pay; the inactive app's notice where the app takes no payments; or a short notice that the payment method is temporarily unavailable where the gateways could not be read, the admins told why. Every read of the app's gateways, the payer's browser's list of the ways to pay among them, waits 5 seconds at most, and the cart's and the invoices' answer is kept for every visitor, by app and currency, for 5 minutes (a failed read for one), so a cart page is not held by it; a connect drops it, and any read that finds the app taking no payments drops the app's at once.
- Fix: a refund compares amounts to the last decimal of their currency, and sends the amount WHMCS records for PaymentHood to check it is the payment's whole. Before, amounts were compared to two decimals, so a refund of 10.000 KWD of a 10.004 KWD capture went through: PaymentHood refunded 10.004 while WHMCS recorded 10.000. A payment's fees are totalled, and an open payment and a capture recorded under its number are matched, to their currency's last decimal too.
- Fix: a disconnect or a reconnect on a copy of the store (a staging site made from its database, which holds the store's own keys) no longer stops the store. Each shop's event subscription is read with its key first, before a reconnect sets the new one: posted to this WHMCS's own callback, by the rule every PaymentHood plugin compares a callback's address by (the scheme and host in any case, a default port the same as none, the path and query exactly as written, `http` and `https` two addresses), and the admin's request came to the System URL's host and port (a copy made from the store's database carries the store's System URL), it is ended and the key retired; posted to another site, neither is touched, as that site pays with the key; with none, on the System URL's host, the key is retired; a key refused (`401`) has nothing to retire; and where the read does not say, or the request came to another host or to none known, neither is touched. The connection here is cleared in every case, and the page says in one sentence what was left and why. Connecting still takes the events of the shops it subscribes.
- Change: a payment's provider is named as PaymentHood names it, read from its list of providers and kept an hour (`Authorize.Net`, where it was `AuthorizeNet`), in the invoice's notes, its transaction and the transactions report.
- Security: the store's icon proxy fetches logos from `checkout.paymenthood.com` alone. It no longer fetches from the storage host earlier versions allowed, whose account is gone and whose name anyone could take, nor from any other `paymenthood.com` host. A logo on a white-label checkout's own domain is loaded by the payer's browser as it is.
- Change: a disconnect, or a connect that replaces a connection, ends a shop's events whether or not WHMCS knows the shop's id, as the key ends its own shop's; a key whose app id WHMCS does not know is not retired, and the page warns of it.
- Change: the module log's actions and reasons name no API version: `api_refused`, `api_unexpected_payment`, `callback_event_refused`, `callback_event_skipped`, `callback_captured_recorded_under_number` and the reason `outdated_key` (were `api_v2_refused`, `api_v2_unexpected_payment`, `callback_event_v2_refused`, `callback_event_v2_skipped`, `callback_captured_recorded_by_v1`, `app_not_v2` and `not_a_v2_key`).
- Upgrading: upload the new files over the old ones, the new `modules/addons/paymenthood/paymenthoodmerchantapi.php` among them; `modules/addons/paymenthood/paymenthoodv2.php` is no longer used, and may be deleted. The shop stays connected, and nothing is to be set.

### Version 1.5.5
- Fix: an invoice in a currency whose amounts have other than two decimals, such as Japanese yen (JPY, none) or Kuwaiti dinar (KWD, three), pays. Its amount is sent in the currency's own decimals (`1500` yen, not `1500.00`), as PaymentHood's merchant API refuses an amount of more decimals than its currency has; a refund's amount, the amounts read back and the transactions report go the same way. Amounts of two-decimal currencies, USD and EUR among them, are as before.
- Upgrading: upload the new files over the old ones, the new `modules/addons/paymenthood/paymenthoodcurrency.php` among them; the shop stays connected and nothing is to be set.

### Version 1.5.4
- Fix: a payment that is for no invoice of this WHMCS, such as a payment made outside WHMCS or one of another store, no longer leaves PaymentHood reporting events not delivered. Before, the store refused the payment's events, PaymentHood sent them again for 10 days, and mailed you that they were not delivered. Now they are accepted and skipped: no invoice is touched, and each is noted once in the module log (`callback_event_v2_skipped`, with the payment's ID and reference). An event that is not signed by PaymentHood is still refused.

### Version 1.5.3
- Fix: **Disconnect** retires the store's keys at PaymentHood. Before, it removed them from WHMCS alone, and they stayed valid at PaymentHood until a later connect replaced them. Now both apps' ids and keys are read once, before any call, and each key first ends its shop's event subscription (`PUT /api/apps/{appId}/shops/{shopId}/event-subscription` with `{"url":null}`), so PaymentHood no longer sends the shop's events to a callback that refuses them, retrying them for days and mailing the merchant about them, then retires itself (`DELETE /api/shop-keys/current`, with that key), each call waiting 10 seconds at most; any v2 key is retired whatever slot it sits in, named by its own mode, and a version 1 token, kept by a connection of a version before 1.5.0, is not sent. The connection is then removed as before, unless another admin connected the store meanwhile, whose newer connection is kept and the admin told so. Where PaymentHood can't be reached, or does not confirm a key retired or a shop's events stopped, WHMCS is disconnected all the same, and the page warns of each ("PaymentHood could not confirm that the store's key of the Live app was retired; if it is still active, revoke it in the PaymentHood console, on its shop's page.", and the same of a shop's events), with a link to its shop's page in PaymentHood's console; the warnings stay for an hour, and a Disconnect sent twice still shows them. The module log has a line for each shop's end (`disconnect_event_subscription_end`) and each key (`disconnect_key_retirement`), with PaymentHood's status and a reason of the module's own, never the key nor anything of PaymentHood's answer.
- Fix: a connect that replaces a connection (**Connect to another project**, or a connect to the same project again) retires the replaced keys the same way, once its own answer is complete and stored, before its shops are subscribed: before, they stayed valid at PaymentHood. A connect that fails, its store among them, retires nothing; a replaced shop it subscribes again is not ended, and the page shows the same warnings for each replaced key or shop not confirmed, linked to its old shop's page.

### Version 1.5.2
- Fix: a payment that is already past several steps when WHMCS first reads it is never marked paid. PaymentHood tells the store that a payment changed, and the store reads the payment back; when its earlier events were missed, or came after, that read can show a payment captured and already refunded, disputed or held for review. Before, a payment refunded before WHMCS recorded it changed nothing and left no note, and one disputed or held for review was noted only by its state, so nobody heard of it. Now:
  - Refunded in full, or its dispute lost, before WHMCS recorded it: the payment did not go through. No transaction is recorded, no service is set up and no payment mail is sent: a renewal's invoice stays unpaid (its customer gets the "payment failed" mail once), as with a failed payment, and a new order's invoice is cancelled with its orders, where the module may cancel it (below). Until then its customer is offered no other way to pay it. The invoice's note names what was paid and refunded. A dispute lost is told to the administrators too, once.
  - Refunded in part, disputed, held for review or on hold before WHMCS recorded it, or its money gone back from an invoice the module may not cancel: nothing is recorded, and the invoice stays unpaid. The administrators get a system email and a line in the activity log, `A PaymentHood payment of Invoice ID: N needs a check.`, then the invoice's note names what was paid, refunded or disputed, once per payment and what it shows, so a refund that grows, a dispute that comes or a review hold added is told again. Meanwhile the customer's invoice page says the payment is being checked, and offers no other way to pay (another gateway, credit). How to settle it: [Payments to Check](#payments-to-check).
  - The invoice's notes name the payment plainly, as your customer reads them on the invoice and its PDF.
  - Where only the customer's invoice page reads a payment, its events and return missed, the page applies it as they would: a payment ready to fulfil recorded, the note, the administrators' email, a new order's cancel.
- Fix: a payment that did not go through (failed, canceled, expired, or its money gone back) cancels a new order's invoice only where it is unpaid, still to be paid through PaymentHood, with no incoming payment of any kind and no credit applied, and only pending orders awaiting it, one at least a checkout's. A standalone invoice (the order this module makes for an invoice paid without one is no checkout's), or one with an order accepted by hand, moved to another gateway or paid in part, stays unpaid, noted, and its customer is mailed once. A service addon's or a domain's renewal invoice goes as a renewal, as a hosting service's does. The cancel's note names the payment (`PaymentHood payment … did not go through: it failed.`), and only an invoice the module cancelled for it has its pending orders cancelled on a later event: one an administrator cancelled by hand is never touched.
- Fix: a read of a payment taken before its refund, and applied after waiting for the invoice's lock while another request applied that refund, could record the payment and set up its service. The module now reads the payment again once it holds the lock, given 8 seconds, checked as the first read is, and applies that read; one that cannot be read so is applied later: its event is answered 503, and PaymentHood sends it again.
- Fix: the renewal cron applies the payment it finds as its event would, so a renewal whose events were all missed is recorded, noted, or told to the administrators all the same: a paid one whatever its age, as before, and any other while its events could still come (11 days since its last change), so the first run after this update does not work off old invoices at once. A renewal it recorded whose order WHMCS did not accept, or a payment the invoice's page recorded so, is tried again at its next runs, for 10 days, then left to the administrators in the module log, and never applied by the cron again.
- Fix: a payment refunded in part no longer marks its invoice Refunded, nor does one of several payments of an invoice refunded in full: as WHMCS's own refund in part, the invoice stays as it is, the refund noted and added to its transactions. An invoice is marked Refunded only where it is Paid, its PaymentHood payment covered its total and was all it was paid, and is refunded in full: an unpaid invoice whose installment went back stays unpaid, and a cancelled one stays cancelled. A refund in full is compared to the last decimal, and one of a payment that tells no captured amount, or captured nothing, is never taken for one in full. An invoice an earlier version marked Refunded for a refund in part stays as it is.
- Fix: a renewal whose payment's money went back says on its page that it can no longer be paid online, as one whose payment failed. A new order's checkout is no longer blocked by an older invoice held for the shop to check.

### Version 1.5.1
- Fix: a refund made from WHMCS whose answer was lost is recorded once, and never twice. Before, WHMCS recorded nothing of it, and its event took it for one WHMCS had recorded and was answered as processed, so it was never added to the invoice's transactions; and as each try had a reference of its own, **Refund again** could not bring it back. Now a refund has one reference, not one per try: **Refund again** names the same refund, PaymentHood answers it rather than make another, and WHMCS records it. A refund that failed or was rejected gives way to the next. An answer lost, or naming no status this module knows, is read back by the reference first: a provider's refusal, which can come back as a 500, tells its reason, and a try PaymentHood shows no refund of yet sends the admin to PaymentHood's console before refunding any other way. A second request of the same refund, before WHMCS wrote the first one's row, records nothing; after 2 minutes, **Refund again** takes over a claim whose request ended without WHMCS's write, and records the refund. A refund started from WHMCS that WHMCS did not record is added by its event once it is 10 minutes old, noted on the invoice or not: until then its event is answered 503, and PaymentHood sends it again (in production for 10 days, then shows it as failed on the shop's Events card in PaymentHood's console, where **Send all now** sends all of the shop's failed events again, and its waiting ones at once; on stage and for a sandbox app for 15 minutes). One WHMCS was answered for is left to WHMCS while its request's claim holds (2 minutes), and one the event recorded meanwhile is refused as recorded already, so WHMCS adds no second row. A refund whose answer was lost under 1.5.0 was taken by its event then: add it to the invoice's transactions by hand.
- Fix: a refund the event adds names the capture it refunds, as WHMCS's own refund does, so WHMCS no longer offers that capture for another refund. A refund's id is looked for in the invoice's own transactions only, never on another invoice or as money in; another payment's refund on the invoice no longer stands for this payment's; and a refund an admin added by hand under another id stands for it, where its event used to fail for a day.
- Fix: a refund WHMCS recorded at once, on its way at its provider, that its provider failed after is noted on the invoice and logged for an admin to reverse by hand, as WHMCS keeps no undo of a refund.
- Change: a refund on its way that was made outside this WHMCS sends the admin to PaymentHood's console.

### Version 1.5.0
- New: the module calls PaymentHood's merchant API version 2, alone: PaymentHood no longer serves version 1. A connect asks for keys of the project's shop (`ph_live_…`, `ph_sandbox_…`), stores them with the shop's id, and subscribes the shop to its payment events. A payment starts as a payment with a checkout session, a renewal charges the customer's default saved method within the call, and the invoice follows the payment's events (CloudEvents, signed per Standard Webhooks, checked with the signing secret of the app the event names). The live app's events are always taken, the sandbox app's only in sandbox mode, so a test payment never settles or cancels an invoice of a live store.
- Connect again after updating: a shop connected by an earlier version holds version 1 tokens, which PaymentHood no longer takes, so it takes no payment until an administrator connects it again under **Addons → PaymentHood Connection**; its admin pages say so. A connect whose event subscription failed says so as a failed step, naming the app.
- Refunds: the payment of the WHMCS transaction being refunded, in the app the invoice records; a shop's key refunds with the shop's **Refund payments** scope and no two-factor code; a refund above the shop's daily limits waits for a person's approval in PaymentHood's console, and the admin is told so, and once made it is added to the invoice's transactions. A part of a payment, or a payment in another currency than the invoice's, is refused, as PaymentHood refunds a payment whole.
- Fix: a captured payment is recorded by the amount captured, never the amount asked for; its orders are accepted only once its invoice is paid, every pending one; a failed payment never cancels an invoice whose status or kind could not be read, and cancels its orders only once the invoice is cancelled; a failed renewal mails its customer once per payment; a refund keeps the invoice's notes, and changes only an invoice WHMCS recorded the payment's capture on. Each runs under the invoice's lock, with the invoice's custom fields and notes read and written inside it, and a step WHMCS or the database refused is tried again with the event's next delivery. The renewal cron records a payment it finds paid the same way.
- Removed: version 1's paths: its hosted page and auto-payment, its webhooks and their HMAC signature, and the authenticator code of its refunds (the refund form's code field and its dialog). A body of another shape than an event is refused with 400.
- Fix: the renewal cron charges the invoice's balance (what is left to pay, never the total) in its client's currency. The currency was read from a column WHMCS's invoices do not have, so a renewal named none.
- Fix: the customer's return says a payment succeeded only once its invoice is paid; a part paid shows the invoice pending.
- Fix: an open payment made before its invoice changed (another amount or currency) is never paid for the old amount: the invoice is shown as one that can no longer be paid online, and the admins are told. A renewal is charged only while WHMCS still answers it as an unpaid PaymentHood invoice of its client.
- Change: the invoice page and the checkout block credit and the other payment methods only while the invoice's payment may still be paid or settle; an invoice whose PaymentHood payment failed, was canceled, expired or was refunded is paid another way.
- Fix: no exception's trace is logged any more (the class and the message are), as a trace holds the arguments of every call.
- Fix: links into PaymentHood's console open the console's pages again (`/apps/{appId}/gateways`, `/apps/{appId}/payments/{paymentId}`, `/apps/{appId}/billing`), where the old addresses showed "Nothing at this address".
- Fix: every call to PaymentHood has a 10 second connect timeout and a 30 second total timeout (a renewal's charge 60 seconds), where a call that hung used to hold the page or the cron.
- Fix: an event of a payment WHMCS has already recorded no longer logs an "already paid, may be double-charged" warning.
- Fix: the module runs on PHP 7.4 again, as it says: a PHP 8 named argument in the cron's auto-payment made PHP 7.4 refuse the whole handler file.

### Version 1.4.2
- Security: the customer's return from the payment page names its invoice by its number alone. Before, a crafted return
  address could name another invoice's payment, and its state (paid, failed or refunded) was applied to the invoice it
  named: an unpaid invoice could be cancelled with its order. Every address the module builds to read a payment now
  encodes its parts. Update to this version.

### Version 1.4.1
- Fix: WHMCS's own invoice mails, its cron, the admin area and API requests no longer start a PaymentHood payment. Before, drawing an invoice mail's pay link started one (WHMCS draws it for every invoice mail, even when the template doesn't show it); nobody used it, PaymentHood cancelled it about an hour later, and as PaymentHood takes one payment per invoice, the invoice could no longer be paid and its renewal was lost. A payment now starts only when the customer pays: the invoice page's **Pay Now** button, or the page the checkout leads to. The checkout's own submission, which draws the order's mails, starts none.
- Fix: a payment that PaymentHood cancelled because nobody used it is recorded as expired, not failed. The invoice's note reads `Payment provider state: Expired`, a renewal invoice no longer sends the customer an "Invoice Payment Failed" mail, and a new order's invoice is cancelled with the note `Payment expired unused via PaymentHood`.
- Fix: a customer whose invoice already has a PaymentHood payment is no longer told to try again later. Paying again, or a checkout, resumes the payment in progress: the module asks PaymentHood each time, where it used to remember the payment's address in the customer's session, which outlived the payment. An invoice whose payment failed or expired says that it can no longer be paid online and asks the customer to contact the shop, and the shop's administrators get the report (once a day per invoice).
- Fix: the invoice note's `Payment provider state` line follows the payment's state, where it used to keep the first one, and an invoice the module cancels keeps its earlier notes, with the reason added below them.
- New: a test WHMCS can use another PaymentHood deployment, from three constants in `configuration.php` (see [Another PaymentHood Deployment](#another-paymenthood-deployment)). A store sets none and keeps calling PaymentHood's production.
- Change: the module calls PaymentHood's new addresses, `merchant-api.paymenthood.com` for payments and `console-api.paymenthood.com` for connecting; the old `api.` and `appapi.` addresses no longer answer. Connect again under **Addons → PaymentHood Connection** after updating.

### Version 1.4.0
- Security: connecting the shop to PaymentHood is now an action of a signed-in WHMCS administrator only. Before, the activation could be completed by a request to a public page, with no administrator signed in. The **Activate PaymentHood** button and that handler are gone. Update to this version.
- New: the **PaymentHood Connection** addon module (**Addons → PaymentHood Connection**). It shows which project is connected (name, project ID, live and sandbox app IDs), connects to another project and disconnects. Activate it under **System Settings → Addon Modules** and give your administrator role access.
- New connect protocol: a state and a code verifier kept in the admin's session for 15 minutes, a return address built from the System URL (always `https://` except on `localhost`), and a server-to-server `POST /api/projects/{projectId}/connections` that shows the verifier. PaymentHood no longer answers the old activation, so earlier versions can no longer be connected.
- Fix: a connect no longer switches sandbox mode on. Only a shop connected for the very first time starts in sandbox mode; a live shop that connects again stays live.
- Fix: an incomplete answer from PaymentHood stores nothing. Before, a missing app kept the previous project's keys beside the new project ID.
- Fix: a connect to another project makes a new webhook token instead of sending the previous project's token to the new project's apps.
- Logging: the webhook token can no longer reach the module log through the app-status check (`refresh_app_inactive_state`) or a refused webhook's `Authorization` header.
- Fix: Add Funds invoices can be paid. Their line went to PaymentHood with the category `Service`, which PaymentHood does not accept, so it refused every such payment and the customer saw its raw error. Every line is now `DigitalGoods`.
- New: when a customer cannot start a payment, or the list of payment methods does not load, the shop's administrators get a line in the activity log (`PaymentHood could not start a payment for Invoice ID: N.` or `PaymentHood could not list the payment methods.`) and a system email with PaymentHood's answer, once a day per invoice. The customer sees a plain message instead of PaymentHood's answer.

### Version 1.3.0
- New: webhook signature verification. When PaymentHood returns a webhook signing secret at activation, the callback checks the HMAC signature of every webhook and refuses an invalid one with HTTP 401 before touching the invoice. Without a stored secret only the Bearer token is checked, as before. Re-run **Activate PaymentHood** to fetch the secret (from 1.4.0: connect again under **Addons → PaymentHood Connection**).
- Fix: a captured payment is recorded once per transaction under a per-invoice lock, and is not recorded automatically for a Cancelled invoice, a different currency or an invalid amount; it is logged for admin review.
- Logging: webhook signature results are logged (`callback_webhook_signature_checked`, `callback_webhook_signature_refused`); authorization codes, signing secrets and the webhook token are no longer written to the module log.

### Version 1.2.4
- Fix: the gateway module no longer changes PHP's global error settings (`display_errors`, `display_startup_errors`, `error_reporting`) when WHMCS loads it. This stops cart and checkout pages from answering HTTP 500 on unrelated PHP warnings and avoids exposing server paths to visitors.
- See the GitHub releases page for the full changelog: https://github.com/paymenthood/PaymentHood.Plugins.WHMCS/releases

### Version 1.2.3
- See the GitHub releases page for the full changelog: https://github.com/paymenthood/PaymentHood.Plugins.WHMCS/releases

### Version 1.0.0
- Initial release
- OAuth2 activation flow
- Hosted payment pages
- Webhook integration
- Auto-payment for subscriptions
- Customer payment method management

---

## 📞 Contact

**PaymentHood**  
Website: https://paymenthood.com  
Email: support@paymenthood.com  

---

<div align="center">
  <strong>Built with ❤️ for seamless payment processing</strong>
</div>