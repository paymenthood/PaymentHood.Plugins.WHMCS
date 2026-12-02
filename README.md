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
- **Webhook Authentication**: Bearer token validation for incoming webhooks, plus HMAC signature validation when a signing secret is stored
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
│       └── paymenthood-payment-profiles-hook.php                # Payment profiles management hook
│
└── modules/
    ├── addons/
    │   ├── paymenthood/
    │   │   ├── paymenthoodhandler.php                           # Core handler class (business logic)
    │   │   └── templates/
    │   │       ├── connection-status.php                        # Which project is connected (admin pages)
    │   │       └── manage-subscription.tpl                      # Customer-facing subscription UI
    │   └── paymenthoodconnect/                                  # "PaymentHood Connection" addon module
    │       ├── paymenthoodconnect.php                           # Admin page: connect, connect to another project, disconnect
    │       └── paymenthoodconnection.php                        # The connect protocol and the stored connection
    │
    ├── gateways/
    │   ├── paymenthood.php                                      # Gateway configuration & entry point
    │   ├── callback/
    │   │   └── paymenthood.php                                  # Webhook & return URL handler
    │   └── paymenthood/
    │       ├── get-payment-profiles.php                         # Payment profiles API endpoint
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
1. The admin presses **Connect PaymentHood**. The plugin makes a random state and a secret code verifier, keeps them in the admin's WHMCS session for 15 minutes, and sends the browser to `https://console.paymenthood.com/connect` with the SHA-256 of the verifier (the code challenge) and the address to come back to
2. On PaymentHood's console the merchant signs in, chooses one of their projects (or makes their first) and confirms
3. The console sends the browser back with the project id and a code that lives one minute. The plugin checks the admin, the pending connect and its state, uses the pending connect up, and only then trades the code and the verifier for the project's two app keys, server to server (`POST /api/projects/{projectId}/connections`)
4. The project id and name, both app ids, both keys and both webhook signing secrets are stored together, and only for a complete answer; each app is then told the webhook token (`PATCH /api/apps/{appId}`)

**Key Functions:**
- `paymenthoodconnect_output()` - The admin page and its three actions (connect, callback, disconnect)
- `PaymentHoodConnection::storeConnection()` / `clearConnection()` - Stores or removes the connection in one database transaction
- `PaymentHoodConnection::registerWebhook()` - Tells an app which token to send with its webhooks

---

#### 🔄 **Callback Handler** (`modules/gateways/callback/paymenthood.php`)
Handles payment notifications and return URLs:
- **POST requests**: Webhook notifications from PaymentHood
- **GET requests**: Customer return after payment

**Payment State Processing:**
- `Captured` → Marks invoice as paid, applies payment
- `Failed` → Cancels invoice, logs failure
- `Processing` → Maintains pending state

**Security Features:**
- Webhook token validation via Bearer authentication (constant-time comparison)
- Webhook signature validation (HMAC-SHA256 over the timestamp and the raw request body, 5 minute window) when a signing secret is stored for the active app. A webhook with a missing, malformed, stale or wrong signature is refused with HTTP 401 and the invoice is not touched. Without a stored secret only the Bearer token is checked, as before.
- The webhook body is not trusted for payment state: the callback re-reads the payment from the PaymentHood API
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
- `callApi()` - Generic API communication wrapper
- `paymenthood_getPaymentBaseUrl()`, `paymenthood_getPaymentAppBaseUrl()`, `paymenthood_ConsoleUrl()` - PaymentHood's addresses: production's, or another deployment's from `configuration.php` (see [Another PaymentHood Deployment](#another-paymenthood-deployment))

**Subscription Detection:**
- Automatically identifies recurring services
- Shows appropriate payment method options in checkout

---

#### ⏰ **Cron Hook** (`includes/hooks/paymenthood-cron-hook.php`)
Automated background task that:
- Runs after each WHMCS cron execution
- Identifies unpaid invoices with due dates matching subscription renewal dates
- Attempts automatic payment using saved payment methods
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
   /path/to/whmcs/modules/addons/paymenthood/templates/connection-status.php
   /path/to/whmcs/modules/addons/paymenthood/templates/manage-subscription.tpl
   /path/to/whmcs/modules/addons/paymenthoodconnect/paymenthoodconnect.php
   /path/to/whmcs/modules/addons/paymenthoodconnect/paymenthoodconnection.php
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

### Upgrading from 1.3.x or earlier
Upload all the new files over the old ones. A shop that an earlier version activated needs no reconnect: its app IDs, keys and webhook signing secrets stay where they were stored, so it keeps taking payments, in the sandbox or live mode it was in. The gateway does not need the addon to take payments.

The **Activate PaymentHood** button is gone. To see the connection, connect to another project, fetch new keys or disconnect, activate the **PaymentHood Connection** addon as in Step 3. Until the shop is connected again its project is shown by its ID alone, because earlier versions did not store the project's name. Versions before 1.4.0 can no longer be connected, because PaymentHood no longer answers their activation.

---

## ⚙️ Configuration

### Connection
**Addons → PaymentHood Connection** shows which PaymentHood project this WHMCS is connected to (its name, the project ID, the live app ID and the sandbox app ID) and has two actions:
- **Connect to another project**: runs the connect again. On PaymentHood's console you choose the project: the same one, to fetch its keys and webhook signing secrets anew, or another one, to move this WHMCS to it. A connect replaces the connection that was there before, whole
- **Disconnect**: removes the stored project, both app IDs, both keys, both webhook signing secrets and the webhook token. PaymentHood then takes no payments until the shop is connected again

Neither changes **Use Sandbox Mode**: a shop keeps the mode it had. Only a shop that is connected for the very first time starts in sandbox mode.

### Gateway Settings
A connect stores, together and only when PaymentHood's answer is complete:
- **Project**: The project's ID and name
- **App IDs**: Your live and your sandbox PaymentHood application identifiers
- **Access Tokens**: One bearer token (API key) per app
- **Webhook Token**: Auto-generated for webhook authentication, one per connected project. A connect to another project makes a new one
- **Webhook Signing Secret**: Received from PaymentHood at the connect, one per app (sandbox and live). Stored with the app credentials, never shown back and never logged

### Webhook Configuration
Webhooks are automatically registered when the shop is connected:
- **Endpoint**: `https://yourdomain.com/modules/gateways/callback/paymenthood.php`
- **Authentication**: Bearer token (auto-generated), plus the HMAC signature when a signing secret is stored
- **Events**: Payment state changes

The signing secret is fetched only during a connect. If the secret is rotated in PaymentHood, open **Addons → PaymentHood Connection**, click **Connect to another project** and choose the same project again, so WHMCS picks up the new one; until then signed webhooks are refused with 401. Plugin installs that have not been connected since signing was introduced keep working on the Bearer token alone.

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

The connect never logs the code, the code verifier, the state, a key, the webhook token, a signing secret or the address it was called with.

### Plain-PHP Checks
Seven scripts check the parts that need no WHMCS and no network; each exits 1 when an expectation fails:
```bash
php tests/connect-check.php              # connecting, disconnecting, and what may be logged
php tests/webhook-signature-check.php    # webhook signature verification
php tests/captured-payment-check.php     # when a captured payment is recorded
php tests/order-payload-check.php        # the order sent with a payment: categories PaymentHood accepts
php tests/checkout-failure-check.php     # how a customer's failed checkout reaches the administrators
php tests/payment-start-check.php        # where a payment may start, and how a used invoice is told apart
php tests/service-address-check.php      # PaymentHood's addresses, and another deployment's from configuration.php
```

### Another PaymentHood Deployment
The module calls PaymentHood's production. A test WHMCS can call another PaymentHood deployment instead, by defining all three of its addresses in WHMCS's `configuration.php`:
```php
define('PAYMENTHOOD_API_URL', 'https://api.example.test/api/v1');              // payments
define('PAYMENTHOOD_CONSOLE_API_URL', 'https://console-api.example.test/api'); // connecting, apps, payment methods
define('PAYMENTHOOD_CONSOLE_URL', 'https://console.example.test');             // the console's pages and links
```
All three or none: with a partial set, or an address that is not `https://`, every PaymentHood call fails with an error that names the constant. A store defines none of them. After a switch, connect again under **Addons → PaymentHood Connection**, as a project and its keys belong to one deployment.

### Testing Checklist
- [ ] Connection to a PaymentHood project successful
- [ ] Connect to another project and Disconnect work
- [ ] Manual payment creates hosted page
- [ ] Webhook authentication works
- [ ] Payment state updates invoice
- [ ] Cron processes due invoices
- [ ] Duplicate payment handling
- [ ] Customer portal displays payment methods

---

## 🔐 Security Considerations

### Best Practices
1. **HTTPS Required**: All communication must use TLS/SSL
2. **Webhook Validation**: Always validates the Bearer token; also validates the HMAC signature when a signing secret is stored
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
- The webhook signing secret is used as the literal `whsec_...` string and is compared in constant time; a refusal is logged with its reason (`missing`, `malformed`, `outside_window`, `mismatch`), never with the secret, the header or the body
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

### Issue: Webhooks Not Received
**Solutions**:
1. Verify webhook URL is accessible externally
2. Check firewall/security rules
3. Ensure webhook token was registered during the connect (the connection page warns when it was not; connect again to the same project)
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

[PaymentHood](https://www.paymenthood.com) is a payment orchestration platform that connects your store to 40+ payment providers through a single integration — with automatic routing, failover, webhook verification and server-side confirmation handled for you. Add or switch providers from a dashboard without touching code, and charge one-time or recurring invoices on WHMCS.

- 🔌 **One integration, 40+ providers** — PayPal, Stripe, Adyen, Paystack, Razorpay, Binance Pay and more
- 🆓 **Free** — no per-transaction fee from PaymentHood; you pay only your provider's processing fees
- 🔁 **Automatic routing & failover** between providers
- 🧾 **Recurring / subscription billing** with automatic renewals
- 🛡️ **Signed webhooks + server-side verification** built in

**Links:** [Website](https://www.paymenthood.com) · [WHMCS integration](https://www.paymenthood.com/integrations/whmcs/) · [Installation guide](https://www.paymenthood.com/integrations/whmcs/installation/) · [Developers](https://www.paymenthood.com/developer/) · [Create a free account](https://www.paymenthood.com/pricing/)

## 📄 Project

This plugin is proprietary software provided by PaymentHood. All rights reserved.

---

## 🔄 Version History

### Version 1.4.1 (Current)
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