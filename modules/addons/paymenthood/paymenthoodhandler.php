<?php
use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

class PaymentHoodAppInactiveException extends \RuntimeException
{
    /** @var string|null */
    private $appId;

    public function __construct(?string $appId = null, string $message = 'PaymentHood app is inactive.')
    {
        parent::__construct($message !== '' ? $message : 'PaymentHood app is inactive.');
        $appId = is_string($appId) ? trim($appId) : '';
        $this->appId = $appId !== '' ? $appId : null;
    }

    public function getAppId(): ?string
    {
        return $this->appId;
    }
}

class PaymentHoodHandler
{
    const PAYMENTHOOD_GATEWAY = 'paymenthood';

    /**
     * The addon module whose admin page connects this WHMCS to a PaymentHood project. Not "paymenthood": an addon and
     * a gateway of one name would both declare paymenthood_config().
     */
    const CONNECT_ADDON_MODULE = 'paymenthoodconnect';

    private const APP_INACTIVE_EXCEPTION_NAME = 'PaymentHood.Services.Exceptions.AppInactiveException';
    private const APP_INACTIVE_CUSTOMER_MESSAGE = 'Payment service is temporarily unavailable. Please contact the administrator.';
    private const APP_INACTIVE_FLAG_SETTING = 'AppInactiveDetected';
    private const APP_INACTIVE_APP_ID_SETTING = 'AppInactiveAppId';
    private const APP_INACTIVE_MESSAGE_SETTING = 'AppInactiveMessage';
    private const APP_INACTIVE_AT_SETTING = 'AppInactiveAt';

    /** The client-area pages, in WHMCS's root folder, where a customer pays: an invoice, a checkout, Add Funds, an upgrade. */
    private const CUSTOMER_PAYMENT_PAGES = ['viewinvoice.php', 'cart.php', 'clientarea.php', 'upgrade.php'];

    /** PaymentHood's last error on a payment it cancelled because nobody used it in time. */
    private const UNUSED_PAYMENT_EXPIRY_ERROR = 'Created state has reached its timeout';

    /**
     * PaymentHood's addresses, each under the configuration.php constant that replaces it. A test WHMCS defines all
     * three to use another PaymentHood deployment; a store defines none.
     */
    private const SERVICE_URLS = [
        'PAYMENTHOOD_API_URL' => 'https://merchant-api.paymenthood.com/api/v1',
        'PAYMENTHOOD_CONSOLE_API_URL' => 'https://console-api.paymenthood.com/api',
        'PAYMENTHOOD_CONSOLE_URL' => 'https://console.paymenthood.com',
    ];

    private static function toMoney($value): float
    {
        if ($value === null) {
            return 0.0;
        }
        if (is_string($value)) {
            $value = trim($value);
        }
        return (float) $value;
    }

    /**
     * Extract total fee (appFee + providerFee) from PaymentHood feeBreakdown.
     * Treats null/missing values as 0. Returns 0.0 if feeBreakdown is absent.
     *
     * @param array|null $paymentData Full payment response from PaymentHood API
     * @return float Total fee (appFee + providerFee)
     */
    public static function extractTotalFee($paymentData): float
    {
        if (!is_array($paymentData)) {
            return 0.0;
        }

        $feeBreakdown = $paymentData['feeBreakdown'] ?? null;
        if (!is_array($feeBreakdown)) {
            return 0.0;
        }

        $appFee = self::toMoney($feeBreakdown['appFee'] ?? null);
        $providerFee = self::toMoney($feeBreakdown['providerFee'] ?? null);

        $totalFee = $appFee + $providerFee;

        // Sanity: fee should not be negative
        return $totalFee >= 0 ? round($totalFee, 2) : 0.0;
    }

    private static function getInvoiceCurrencyCode(int $invoiceId): ?string
    {
        if ($invoiceId <= 0) {
            return null;
        }

        try {
            $currencyCode = Capsule::table('tblinvoices as i')
                ->join('tblcurrencies as c', 'c.id', '=', 'i.currency')
                ->where('i.id', $invoiceId)
                ->value('c.code');

            $currencyCode = is_string($currencyCode) ? trim($currencyCode) : '';
            return $currencyCode !== '' ? $currencyCode : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Build a best-effort PaymentHood customerOrder payload using WHMCS data.
     * Skips fields when WHMCS doesn't have the data.
     */
    private static function buildCustomerOrderPayload(
        int $clientId,
        int $invoiceId,
        ?string $currency,
        $amount,
        array $params = []
    ): array {
        $customerOrder = [];

        $currency = is_string($currency) ? trim($currency) : '';
        if ($currency === '' && $invoiceId > 0) {
            $currency = self::getInvoiceCurrencyCode($invoiceId) ?? '';
        }

        // Customer info (prefer WHMCS gateway params; fall back to DB)
        $client = $params['clientdetails'] ?? [];
        if (!is_array($client) || empty($client)) {
            try {
                $row = Capsule::table('tblclients')->where('id', $clientId)->first();
                if ($row) {
                    $client = [
                        'userid' => $row->id ?? $clientId,
                        'firstname' => $row->firstname ?? null,
                        'lastname' => $row->lastname ?? null,
                        'email' => $row->email ?? null,
                        'phonenumber' => $row->phonenumber ?? null,
                        'address1' => $row->address1 ?? null,
                        'address2' => $row->address2 ?? null,
                        'postcode' => $row->postcode ?? null,
                        'city' => $row->city ?? null,
                        'state' => $row->state ?? null,
                        'country' => $row->country ?? null,
                        'datecreated' => $row->datecreated ?? null,
                    ];
                }
            } catch (\Throwable $e) {
                // ignore
            }
        }

        $customer = [];
        if ($clientId > 0) {
            $customer['customerId'] = (string) $clientId;
        }

        $accountCreated = $client['datecreated'] ?? $client['dateCreated'] ?? null;
        if (is_string($accountCreated) && trim($accountCreated) !== '') {
            $customer['accountCreatedTime'] = trim($accountCreated);
        }

        $firstName = $client['firstname'] ?? $client['firstName'] ?? null;
        $lastName = $client['lastname'] ?? $client['lastName'] ?? null;
        if (is_string($firstName) && trim($firstName) !== '') {
            $customer['firstName'] = trim($firstName);
        }
        if (is_string($lastName) && trim($lastName) !== '') {
            $customer['lastName'] = trim($lastName);
        }

        $email = $client['email'] ?? null;
        if (is_string($email) && trim($email) !== '') {
            $customer['email'] = trim($email);
        }

        $phone = $client['phonenumber'] ?? $client['phoneNumber'] ?? null;
        if (is_string($phone) && trim($phone) !== '') {
            $customer['phoneNumber'] = trim($phone);
        }

        // Address
        $address = [];
        $a1 = $client['address1'] ?? $client['streetAddressLine1'] ?? null;
        $a2 = $client['address2'] ?? $client['streetAddressLine2'] ?? null;
        $zip = $client['postcode'] ?? $client['zipCode'] ?? null;
        $city = $client['city'] ?? null;
        $state = $client['state'] ?? null;
        $countryCode = $client['country'] ?? $client['countryCode'] ?? null;

        if (is_string($a1) && trim($a1) !== '') {
            $address['streetAddressLine1'] = trim($a1);
        }
        if (is_string($a2) && trim($a2) !== '') {
            $address['streetAddressLine2'] = trim($a2);
        }
        if (is_string($zip) && trim($zip) !== '') {
            $address['zipCode'] = trim($zip);
        }
        if (is_string($city) && trim($city) !== '') {
            $address['city'] = trim($city);
        }
        if (is_string($state) && trim($state) !== '') {
            $address['state'] = trim($state);
        }
        if (is_string($countryCode) && trim($countryCode) !== '') {
            $address['countryCode'] = trim($countryCode);
            // WHMCS typically stores country as ISO2; if we don't know the name, keep it consistent
            $address['country'] = trim($countryCode);
        }

        if (!empty($address)) {
            $customer['address'] = $address;
        }

        if (!empty($customer)) {
            $customerOrder['customer'] = $customer;
        }

        // Order identifiers/description
        if ($invoiceId > 0) {
            $customerOrder['customId'] = (string) $invoiceId;
        }

        // Amount breakdown + items (invoice-aware when possible)
        $invoice = null;
        if ($invoiceId > 0) {
            try {
                $invoice = Capsule::table('tblinvoices')->where('id', $invoiceId)->first();
            } catch (\Throwable $e) {
                $invoice = null;
            }
        }

        $subtotal = $invoice ? self::toMoney($invoice->subtotal ?? 0) : 0.0;
        $tax1 = $invoice ? self::toMoney($invoice->tax ?? 0) : 0.0;
        $tax2 = $invoice ? self::toMoney($invoice->tax2 ?? 0) : 0.0;
        $credit = $invoice ? self::toMoney($invoice->credit ?? 0) : 0.0;
        $invoiceTotal = $invoice ? self::toMoney($invoice->total ?? 0) : 0.0;
        $totalTax = $tax1 + $tax2;

        // PaymentHood validates: apiTotal + totalTax + shipping + handling - discount - shippingDiscount == paymentAmount
        // WHMCS invoice: invoiceTotal = subtotal + totalTax - credit
        //                subtotal      + totalTax            - credit  == paymentAmount ✓
        // So apiTotal = subtotal (pre-tax), totalTax separate, discount = credit.
        $hasTax = $totalTax > 0.0;
        if ($invoice) {
            $apiTotal = $subtotal;
            $discount = $credit;
        } else {
            // No invoice breakdown — flat charge with no tax/discount split.
            $apiTotal = self::toMoney($amount);
            $discount = 0.0;
            $hasTax = false;
            $totalTax = 0.0;
        }

        // Only include totalTax when > 0; sending 0 (not null) triggers PaymentHood's
        // per-item tax checks even when there is no tax to distribute.
        $amountPayload = [
            'total' => $apiTotal,
            'handling' => 0,
            'insurance' => 0,
            'discount' => $discount > 0.0 ? $discount : 0,
            'shipping' => 0,
            'shippingDiscount' => 0,
        ];
        if ($hasTax) {
            $amountPayload['totalTax'] = $totalTax;
        }
        $customerOrder['amount'] = $amountPayload;

        // Build items from invoice lines when available.
        // ValidateAmount rules (only enforced when Items is non-null):
        //   • If TotalTax != null → every item.Tax must be non-null, Sum(item.Tax × qty) = TotalTax
        //   • Sum((item.Amount + item.Tax) × qty) = Total + TotalTax
        $items = [];
        if ($invoiceId > 0 && $invoice) {
            try {
                $invoiceItems = Capsule::table('tblinvoiceitems')
                    ->where('invoiceid', $invoiceId)
                    ->orderBy('id', 'asc')
                    ->get();

                // Pre-compute taxable subtotal for proportional tax allocation.
                $taxableSubtotal = 0.0;
                foreach ($invoiceItems as $ii) {
                    if ((string) ($ii->taxed ?? '') === '1') {
                        $taxableSubtotal += self::toMoney($ii->amount ?? 0);
                    }
                }

                $builtItems = [];
                $taxAllocated = 0.0;
                $lastTaxedIdx = -1;

                foreach ($invoiceItems as $ii) {
                    $desc = is_string($ii->description ?? null) ? trim((string) $ii->description) : '';
                    $lineAmount = self::toMoney($ii->amount ?? 0);
                    $type = is_string($ii->type ?? null) ? trim((string) $ii->type) : '';
                    $relid = (int) ($ii->relid ?? 0);

                    if ($desc === '' && $lineAmount == 0.0) {
                        continue;
                    }

                    // Tax is always present on every item (0 when not taxed) because
                    // PaymentHood rejects the payload if any item.Tax is null while
                    // Amount.TotalTax is non-null.
                    $taxForItem = 0.0;
                    if ($hasTax && (string) ($ii->taxed ?? '') === '1' && $taxableSubtotal > 0.0) {
                        $taxForItem = round(($lineAmount / $taxableSubtotal) * $totalTax, 2);
                        $taxAllocated += $taxForItem;
                        $lastTaxedIdx = count($builtItems);
                    }

                    $item = [
                        'name' => ($desc !== '' ? $desc : ($type !== '' ? $type : 'Item')),
                        'description' => '',
                        'amount' => $lineAmount,
                        'quantity' => 1,
                        'tax' => $taxForItem,
                        'sku' => ($type !== '' && $relid > 0) ? ($type . ':' . $relid) : '',
                        // PaymentHood takes only DigitalGoods or PhysicalGoods and refuses the whole payment for any
                        // other name; everything WHMCS bills, Add Funds credit included, is digital.
                        'category' => 'DigitalGoods',
                    ];

                    if ($currency !== '') {
                        $item['currency'] = $currency;
                    }

                    $builtItems[] = $item;
                }

                // Fix rounding so Sum(item.Tax × qty) == totalTax exactly.
                if ($hasTax && $lastTaxedIdx >= 0) {
                    $remainder = round($totalTax - $taxAllocated, 2);
                    if (abs($remainder) >= 0.01) {
                        $builtItems[$lastTaxedIdx]['tax'] = round(
                            (float) $builtItems[$lastTaxedIdx]['tax'] + $remainder,
                            2
                        );
                    }
                }

                $items = $builtItems;
            } catch (\Throwable $e) {
                $items = [];
            }
        }

        if (!empty($items)) {
            $customerOrder['items'] = array_values($items);
            if (!isset($customerOrder['description']) && isset($items[0]['name'])) {
                $customerOrder['description'] = (string) $items[0]['name'];
            }
        }

        return $customerOrder;
    }

    private static function normalizeYesNoToBool($rawValue): bool
    {
        if (is_string($rawValue)) {
            $normalized = strtolower(trim($rawValue));
            if (in_array($normalized, ['on', '1', 'yes', 'true'], true)) {
                return true;
            }
            if (in_array($normalized, ['', '0', 'no', 'false'], true)) {
                return false;
            }
            // Any other non-empty string (including corrupted long strings) => treat as enabled
            return $normalized !== '';
        }

        return !empty($rawValue);
    }

    public static function isAdminArea(): bool
    {
        return defined('ADMINAREA') && (bool) ADMINAREA;
    }

    /**
     * Whether this request is a customer's own page that may start a payment: a browser request to one of WHMCS's
     * client-area pages, and a POST only from the invoice page's Pay button. WHMCS also draws the gateway's link for
     * its mails: in its cron (02:00 invoice mails), in the admin area, in API and callback requests, and while it
     * answers a form posted to the checkout; a payment started there expires unused, and PaymentHood then refuses
     * another payment for the same invoice.
     */
    public static function isCustomerPaymentPage(): bool
    {
        return self::isCustomerPaymentRequest(PHP_SAPI, self::isAdminArea(), $_SERVER,
            defined('ROOTDIR') ? (string) ROOTDIR : null);
    }

    /** {@see isCustomerPaymentPage()} on given inputs, so it can be tested outside WHMCS. */
    public static function isCustomerPaymentRequest(string $sapi, bool $isAdminArea, array $server, ?string $rootDir): bool
    {
        if ($sapi === 'cli' || $isAdminArea || empty($server['REQUEST_METHOD'])) {
            return false;
        }

        $script = (string) ($server['SCRIPT_FILENAME'] ?? '');
        $page = self::entryScript($server);
        if (!in_array($page, self::CUSTOMER_PAYMENT_PAGES, true)) {
            return false;
        }

        // WHMCS answers a form posted to the checkout, the client area or an upgrade with a redirect, and draws that
        // submission's mails meanwhile (seen on dev, 2026-12-01: the checkout's own POST drew "Customer Invoice" and
        // started its payment). The one form that pays is the invoice page's Pay button.
        if (strtoupper((string) $server['REQUEST_METHOD']) === 'POST' && $page !== 'viewinvoice.php') {
            return false;
        }

        // The client-area pages are in WHMCS's root folder; a module's or a callback's file of the same name is not.
        if ($rootDir === null) {
            return true;
        }

        $scriptDir = realpath(dirname($script));
        return $scriptDir !== false && $scriptDir === realpath($rootDir);
    }

    /**
     * The file name of the request's entry script. The one reading of the request for both "may a payment start" and
     * "is this the invoice page", so the two can never disagree.
     */
    private static function entryScript(array $server): string
    {
        return basename((string) ($server['SCRIPT_FILENAME'] ?? ''));
    }

    /**
     * Whether PaymentHood cancelled this payment because nobody used it in time. The customer never tried to pay, so
     * the invoice is not marked failed and no "payment failed" mail goes out.
     */
    public static function isUnusedPaymentExpiry(array $payment): bool
    {
        return ($payment['paymentState'] ?? '') === 'Failed'
            && stripos((string) ($payment['lastError'] ?? ''), self::UNUSED_PAYMENT_EXPIRY_ERROR) !== false;
    }

    /** Whether PaymentHood refused a new payment because the invoice already has one: it takes one per invoice. */
    public static function isDuplicateReferenceError(string $error): bool
    {
        return stripos($error, 'DuplicateReferenceIdException') !== false
            || stripos($error, 'ProviderReferenceId already used') !== false;
    }

    public static function getCustomerAppInactiveMessage(): string
    {
        return self::APP_INACTIVE_CUSTOMER_MESSAGE;
    }

    public static function getManageProjectsUrl(?string $appId): ?string
    {
        $appId = is_string($appId) ? trim($appId) : '';
        if ($appId === '') {
            return null;
        }

        return rtrim(self::paymenthood_ConsoleUrl(), '/') . '/' . urlencode($appId) . '/projects';
    }

    public static function getGatewaySetting(string $setting)
    {
        $setting = trim($setting);
        if ($setting === '') {
            return null;
        }

        try {
            return Capsule::table('tblpaymentgateways')
                ->where('gateway', self::PAYMENTHOOD_GATEWAY)
                ->whereRaw('LOWER(setting) = ?', [strtolower($setting)])
                ->orderBy('id', 'desc')
                ->value('value');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The connection to a PaymentHood project as the admin pages show it: the project's name and the ids, never a key,
     * a token or a secret. Read-only. A project is connected, changed and removed only by the PaymentHood Connection
     * addon's admin page (modules/addons/paymenthoodconnect), never from here.
     *
     * @return array{connected: bool, projectId: string, projectName: string, liveAppId: string, sandboxAppId: string}
     */
    public static function getConnection(): array
    {
        $read = function (string $setting): string {
            $value = self::getGatewaySetting($setting);
            return is_string($value) ? trim($value) : '';
        };

        return [
            'connected' => $read('activated') === '1',
            'projectId' => $read('projectId'),
            'projectName' => $read('projectName'),
            'liveAppId' => $read('LiveAppId'),
            'sandboxAppId' => $read('SandboxAppId'),
        ];
    }

    /** The PaymentHood Connection addon's page, as a link from another page of the WHMCS admin area. */
    public static function getConnectionPageUrl(): string
    {
        return 'addonmodules.php?module=' . self::CONNECT_ADDON_MODULE;
    }

    public static function saveGatewaySetting(string $setting, $value): void
    {
        $setting = trim($setting);
        if ($setting === '') {
            return;
        }

        try {
            Capsule::connection()->transaction(function () use ($setting, $value) {
                $rows = Capsule::table('tblpaymentgateways')
                    ->where('gateway', self::PAYMENTHOOD_GATEWAY)
                    ->whereRaw('LOWER(setting) = ?', [strtolower($setting)])
                    ->orderBy('id', 'desc')
                    ->get();

                $keepId = null;
                foreach ($rows as $row) {
                    if ($keepId === null) {
                        $keepId = $row->id;
                    } else {
                        Capsule::table('tblpaymentgateways')->where('id', $row->id)->delete();
                    }
                }

                if ($keepId !== null) {
                    Capsule::table('tblpaymentgateways')->where('id', $keepId)->update(['value' => $value]);
                    return;
                }

                Capsule::table('tblpaymentgateways')->insert([
                    'gateway' => self::PAYMENTHOOD_GATEWAY,
                    'setting' => $setting,
                    'value' => $value,
                ]);
            });
        } catch (\Throwable $e) {
            self::safeLogModuleCall('save_gateway_setting_error', [
                'setting' => $setting,
            ], [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public static function clearAppInactiveState(): void
    {
        self::saveGatewaySetting(self::APP_INACTIVE_FLAG_SETTING, '0');
        self::saveGatewaySetting(self::APP_INACTIVE_APP_ID_SETTING, '');
        self::saveGatewaySetting(self::APP_INACTIVE_MESSAGE_SETTING, '');
        self::saveGatewaySetting(self::APP_INACTIVE_AT_SETTING, '');
    }

    public static function markAppInactive(?string $appId, $value): void
    {
        $message = self::extractAppInactiveErrorMessage($value);
        $appId = is_string($appId) ? trim($appId) : '';

        self::saveGatewaySetting(self::APP_INACTIVE_FLAG_SETTING, '1');
        self::saveGatewaySetting(self::APP_INACTIVE_APP_ID_SETTING, $appId);
        self::saveGatewaySetting(self::APP_INACTIVE_MESSAGE_SETTING, $message);
        self::saveGatewaySetting(self::APP_INACTIVE_AT_SETTING, date('Y-m-d H:i:s'));
    }

    public static function getAppInactiveState(): array
    {
        $flag = self::getGatewaySetting(self::APP_INACTIVE_FLAG_SETTING);
        $isActiveFlag = is_string($flag) ? trim($flag) : (string) $flag;

        return [
            'isInactive' => in_array(strtolower($isActiveFlag), ['1', 'on', 'yes', 'true'], true),
            'appId' => self::getGatewaySetting(self::APP_INACTIVE_APP_ID_SETTING),
            'message' => self::getGatewaySetting(self::APP_INACTIVE_MESSAGE_SETTING),
            'detectedAt' => self::getGatewaySetting(self::APP_INACTIVE_AT_SETTING),
        ];
    }

    public static function refreshAppInactiveState(): array
    {
        $state = self::getAppInactiveState();

        $credentials = self::getGatewayCredentials();
        $appId = isset($credentials['appId']) && is_string($credentials['appId']) ? trim($credentials['appId']) : '';
        $token = isset($credentials['token']) && is_string($credentials['token']) ? trim($credentials['token']) : '';

        if ($appId === '') {
            $appId = isset($state['appId']) && is_string($state['appId']) ? trim($state['appId']) : '';
        }

        if ($appId === '' || $token === '') {
            return $state;
        }

        $url = self::paymenthood_getPaymentAppBaseUrl() . '/apps/' . urlencode($appId);
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPGET, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            "Authorization: Bearer {$token}",
            'Accept: application/json',
        ]);

        $response = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // The answer is the app's settings, and PaymentHood puts the webhook token in them: it is blanked before the
        // answer is cut, so that a cut through the middle of the token cannot leave part of it in the log.
        self::safeLogModuleCall('refresh_app_inactive_state', [
            'appId' => $appId,
            'url' => $url,
        ], [
            'httpCode' => $httpCode,
            'curlError' => $curlError !== '' ? $curlError : null,
            'responseSnippet' => is_string($response) ? substr(self::redactSecrets($response), 0, 500) : null,
        ]);

        if ($response !== false && self::isAppInactiveError($response)) {
            self::markAppInactive($appId, $response);
            return self::getAppInactiveState();
        }

        if ($response !== false && $httpCode >= 200 && $httpCode < 300) {
            $decoded = json_decode($response, true);
            $isActive = null;
            if (is_array($decoded) && array_key_exists('isActive', $decoded)) {
                $isActive = filter_var($decoded['isActive'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($isActive === null) {
                    $isActive = (bool) $decoded['isActive'];
                }
            }

            if ($isActive === false) {
                $projectExpirationTime = '';
                if (is_array($decoded) && isset($decoded['projectExpirationTime']) && is_string($decoded['projectExpirationTime'])) {
                    $projectExpirationTime = trim($decoded['projectExpirationTime']);
                }

                $message = 'PaymentHood app is inactive.';
                if ($projectExpirationTime !== '') {
                    $message .= ' Project expiration time: ' . $projectExpirationTime;
                }

                self::markAppInactive($appId, $message);
                return self::getAppInactiveState();
            }

            self::clearAppInactiveState();
            return self::getAppInactiveState();
        }

        return $state;
    }

    private static function extractAppIdFromUrl(string $url): ?string
    {
        if (preg_match('~/apps/([^/]+)~', $url, $matches) !== 1) {
            return null;
        }

        $appId = urldecode((string) ($matches[1] ?? ''));
        $appId = trim($appId);
        return $appId !== '' ? $appId : null;
    }

    private static function collectNestedStrings($value): array
    {
        $strings = [];

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed !== '') {
                $strings[] = $trimmed;
            }
            return $strings;
        }

        if (!is_array($value)) {
            return $strings;
        }

        foreach ($value as $item) {
            foreach (self::collectNestedStrings($item) as $nested) {
                $strings[] = $nested;
            }
        }

        return $strings;
    }

    public static function isAppInactiveError($value): bool
    {
        $haystacks = [];

        if ($value instanceof \Throwable) {
            $haystacks[] = $value->getMessage();
        } elseif (is_string($value)) {
            $haystacks[] = $value;
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $haystacks = array_merge($haystacks, self::collectNestedStrings($decoded));
            }
        } elseif (is_array($value)) {
            $haystacks = self::collectNestedStrings($value);
        }

        foreach ($haystacks as $haystack) {
            if (!is_string($haystack) || $haystack === '') {
                continue;
            }

            if (stripos($haystack, self::APP_INACTIVE_EXCEPTION_NAME) !== false || stripos($haystack, 'AppInactiveException') !== false) {
                return true;
            }
        }

        return false;
    }

    public static function extractAppInactiveErrorMessage($value): string
    {
        $haystacks = [];

        if ($value instanceof \Throwable) {
            $haystacks[] = $value->getMessage();
        } elseif (is_string($value)) {
            $haystacks[] = trim($value);
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $haystacks = array_merge($haystacks, self::collectNestedStrings($decoded));
            }
        } elseif (is_array($value)) {
            $haystacks = self::collectNestedStrings($value);
        }

        foreach ($haystacks as $haystack) {
            if (!is_string($haystack)) {
                continue;
            }

            $haystack = trim($haystack);
            if ($haystack === '') {
                continue;
            }

            if (stripos($haystack, self::APP_INACTIVE_EXCEPTION_NAME) !== false || stripos($haystack, 'AppInactiveException') !== false) {
                return $haystack;
            }
        }

        return 'PaymentHood app is inactive.';
    }

    private static function createAppInactiveException(?string $appId, $value): PaymentHoodAppInactiveException
    {
        self::markAppInactive($appId, $value);
        return new PaymentHoodAppInactiveException($appId, self::extractAppInactiveErrorMessage($value));
    }

    public static function renderAppInactiveError(?string $appId = null, ?string $details = null): string
    {
        $isAdminArea = self::isAdminArea();
        $errorMessage = $isAdminArea
            ? 'PaymentHood app is inactive. Please review the project in the PaymentHood console.'
            : self::getCustomerAppInactiveMessage();

        $details = $isAdminArea && is_string($details) ? trim($details) : '';

        return self::renderTemplate('error-general', [
            'errorMessage' => $errorMessage,
            'details' => $details !== '' ? $details : null,
            'actionUrl' => $isAdminArea ? self::getManageProjectsUrl($appId) : null,
            'actionLabel' => 'Manage PaymentHood Project',
        ]);
    }

    /**
     * Best-effort check for whether WHMCS considers this gateway module activated.
     *
     * Important: WHMCS's getGatewayVariables() will hard-stop execution (die/exit)
     * when the gateway is not activated. So we must not call getGatewayVariables()
     * unless this returns true.
     */
    public static function isWhmcsGatewayActivated(): bool
    {
        try {
            $type = Capsule::table('tblpaymentgateways')
                ->where('gateway', self::PAYMENTHOOD_GATEWAY)
                ->whereRaw('LOWER(setting) = ?', ['type'])
                ->value('value');

            $type = is_string($type) ? trim($type) : $type;
            return $type !== null && $type !== '';
        } catch (\Throwable $e) {
            // If DB is unavailable for some reason, treat as not activated to stay safe.
            return false;
        }
    }

    /**
     * Returns true when sandbox mode is enabled (IsSandboxActivated).
     * - Prefers WHMCS gateway variables when available
     * - Falls back to tblpaymentgateways when gateway variables are unavailable
     * - Attempts decrypt on long non-standard values if decrypt() is available
     *
     * This method is read-only (does not write to the DB).
     */
    public static function isSandboxModeEnabled(): bool
    {
        // Ensure WHMCS gateway helpers are available in all contexts (addon, hooks, cron, etc.)
        if (!function_exists('getGatewayVariables') && defined('ROOTDIR')) {
            $gatewayFunctionsPath = ROOTDIR . '/includes/gatewayfunctions.php';
            if (is_file($gatewayFunctionsPath)) {
                require_once $gatewayFunctionsPath;
            }
        }
        if (!function_exists('decrypt') && defined('ROOTDIR')) {
            $functionsPath = ROOTDIR . '/includes/functions.php';
            if (is_file($functionsPath)) {
                require_once $functionsPath;
            }
        }

        $rawSandboxValue = null;

        // Only call getGatewayVariables() when the gateway is activated.
        // Otherwise WHMCS will die with: Gateway Module "paymenthood" Not Activated
        if (function_exists('getGatewayVariables') && self::isWhmcsGatewayActivated()) {
            $gatewayVars = getGatewayVariables(self::PAYMENTHOOD_GATEWAY);
            $rawSandboxValue = $gatewayVars['IsSandboxActivated'] ?? null;
        }

        if ($rawSandboxValue === null) {
            $rawSandboxValue = Capsule::table('tblpaymentgateways')
                ->where('gateway', self::PAYMENTHOOD_GATEWAY)
                ->whereRaw('LOWER(setting) = ?', ['issandboxactivated'])
                ->value('value');
        }

        if ($rawSandboxValue === null) {
            $rawSandboxValue = '';
        }

        // If a long non-standard value is stored, try to decrypt it.
        if (is_string($rawSandboxValue)) {
            $trimmed = trim($rawSandboxValue);
            $normalized = strtolower($trimmed);
            $isStandard = in_array($normalized, ['on', '1', 'yes', 'true', '', '0', 'no', 'false'], true);

            if (!$isStandard && $trimmed !== '' && strlen($trimmed) > 10 && function_exists('decrypt')) {
                try {
                    $rawSandboxValue = (string) decrypt($trimmed);
                } catch (\Throwable $e) {
                    // Ignore decrypt failure; fall back to best-effort normalization
                }
            } else {
                $rawSandboxValue = $trimmed;
            }
        }

        return self::normalizeYesNoToBool($rawSandboxValue);
    }

    /**
     * Render a PHP template from modules/addons/paymenthood/templates/ and return its output.
     * Variables in $vars are extracted into the template's local scope.
     *
     * @param string $template  Template filename without .php extension
     * @param array  $vars      Variables to expose inside the template
     * @return string           Rendered HTML
     */
    public static function renderTemplate(string $template, array $vars = []): string
    {
        $templatePath = __DIR__ . '/templates/' . $template . '.php';
        if (!is_file($templatePath)) {
            return '<!-- PaymentHood: template "' . htmlspecialchars($template) . '" not found -->';
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        include $templatePath;
        return (string) ob_get_clean();
    }

    /**
     * A PaymentHood API answer with every credential in it blanked, safe to cut and log: an app's webhook token
     * (webhookAuthorizationHeaderParameter), its key (authorizationCode), its webhook signing secret and a connect's
     * code verifier. Pure (no I/O), so it can be tested outside WHMCS.
     *
     * Blank first, cut afterwards: a value that is cut in half no longer looks like the field this replaces.
     */
    public static function redactSecrets(string $text): string
    {
        $redacted = preg_replace(
            '/("(?:webhookAuthorizationHeaderParameter|authorizationCode|webhookSigningSecret|codeVerifier)"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/i',
            '$1"[redacted]"',
            $text
        );

        // preg_replace() gives null when it could not finish; the unblanked text must not be logged in its place.
        return is_string($redacted) ? $redacted : '[not logged: the answer could not be checked for credentials]';
    }

    /**
     * A customer could not pay (invoice 0: the list of payment methods did not load). The shop's admins hear of it in
     * the activity log and by email, as the customer may never tell them. Once a day per invoice, however often the
     * customer retries; the module log keeps every failure.
     */
    public static function reportCheckoutFailure(int $invoiceId, string $error): void
    {
        // The period ends the number, so a report of invoice 69 never counts as one of invoice 6973.
        $subject = $invoiceId > 0
            ? "PaymentHood could not start a payment for Invoice ID: {$invoiceId}."
            : 'PaymentHood could not list the payment methods.';

        try {
            // WHMCS may append " - User ID: N" to an activity line, so only its start is compared.
            $reportedToday = Capsule::table('tblactivitylog')
                ->where('description', 'like', $subject . '%')
                ->where('date', '>=', date('Y-m-d H:i:s', time() - 86400))
                ->exists();
            if ($reportedToday) {
                return;
            }

            logActivity($subject);
            sendAdminNotification('system', $subject,
                '<p>' . htmlspecialchars($subject) . ' The customer may not be able to pay.</p>'
                . '<p>PaymentHood answered:</p><pre>' . htmlspecialchars(substr($error, 0, 2000)) . '</pre>');
        } catch (\Throwable $e) {
            // The customer's page must still render; the failure to report is logged instead.
            self::safeLogModuleCall('checkout_failure_report_failed', ['invoiceId' => $invoiceId], ['error' => $e->getMessage()]);
        }
    }

    /**
     * Safe wrapper for logging that works across WHMCS contexts
     * @param string $action Action being performed
     * @param array|string $request Request data or simple string data
     * @param array $response Response data
     * @param string $trace Optional trace information
     */
    public static function safeLogModuleCall($action, $request = [], $response = [], $trace = null)
    {
        // Convert string request to array for consistency
        if (is_string($request)) {
            $request = ['data' => $request];
        }

        // In some WHMCS contexts (like addons), logModuleCall might not be available
        if (function_exists('logModuleCall')) {
            if ($trace !== null) {
                return logModuleCall(self::PAYMENTHOOD_GATEWAY, $action, $request, $response, $trace);
            }
            return logModuleCall(self::PAYMENTHOOD_GATEWAY, $action, $request, $response);
        }

        // Fallback logging for contexts where logModuleCall isn't available
        $logData = [
            'module' => self::PAYMENTHOOD_GATEWAY,
            'action' => $action,
            'request' => $request,
            'response' => $response,
            'timestamp' => date('Y-m-d H:i:s')
        ];
        if ($trace !== null) {
            $logData['trace'] = $trace;
        }
        error_log('PaymentHood Module: ' . json_encode($logData));
    }

    private static function appendInvoiceNoteIfMissing(int $invoiceId, string $marker, string $noteLine): void
    {
        if ($invoiceId <= 0 || $marker === '' || $noteLine === '') {
            return;
        }

        try {
            $existing = Capsule::table('tblinvoices')
                ->where('id', $invoiceId)
                ->value('notes');

            $existing = is_string($existing) ? $existing : '';
            if ($existing !== '' && stripos($existing, $marker) !== false) {
                return;
            }

            $newNotes = trim($existing);
            $newNotes = $newNotes !== '' ? ($newNotes . "\n" . $noteLine) : $noteLine;

            Capsule::table('tblinvoices')
                ->where('id', $invoiceId)
                ->update(['notes' => $newNotes]);
        } catch (\Throwable $e) {
            self::safeLogModuleCall('appendInvoiceNoteIfMissing_error', [
                'invoiceId' => $invoiceId,
            ], [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private static function ensureInvoiceFunctionsLoaded(): void
    {
        if (!function_exists('addInvoicePayment') && defined('ROOTDIR')) {
            $invoiceFunctionsPath = ROOTDIR . '/includes/invoicefunctions.php';
            if (is_file($invoiceFunctionsPath)) {
                require_once $invoiceFunctionsPath;
            }
        }
    }

    public static function recordInvoicePayment(
        int $invoiceId,
        ?string $transactionId,
        $amount,
        $fee = 0.0,
        string $gateway = self::PAYMENTHOOD_GATEWAY
    ): void {
        self::ensureInvoiceFunctionsLoaded();

        if (!function_exists('addInvoicePayment')) {
            throw new \RuntimeException('WHMCS addInvoicePayment() is not available in the current context.');
        }

        addInvoicePayment(
            $invoiceId,
            $transactionId ?: '',
            self::toMoney($amount),
            self::toMoney($fee),
            $gateway
        );
    }

    /** How far the signed time may be from this clock, either way. Do not widen without asking the owner. */
    const WEBHOOK_SIGNATURE_TOLERANCE_SECONDS = 300;

    /**
     * The webhook signing secret of the app that is currently in use (sandbox or live), or '' when none is stored.
     *
     * Kept out of getGatewayCredentials() on purpose: that array is passed around widely and must never be able to
     * carry the secret into a log line. An empty string means "signing is not set up here", and the callback then
     * relies on the bearer token alone, as installs from before signing did.
     */
    public static function getWebhookSigningSecret(): string
    {
        $setting = self::isSandboxModeEnabled() ? 'SandboxWebhookSigningSecret' : 'LiveWebhookSigningSecret';

        // Not getGatewaySetting(): that returns null on a database error, which would read as "no secret" and
        // skip the check. Let a failed read surface instead.
        $value = Capsule::table('tblpaymentgateways')
            ->where('gateway', self::PAYMENTHOOD_GATEWAY)
            ->whereRaw('LOWER(setting) = ?', [strtolower($setting)])
            ->orderBy('id', 'desc')
            ->value('value');

        return is_string($value) ? trim($value) : '';
    }

    /** Request headers as name => value, from $_SERVER (HTTP_X_FOO_BAR) and getallheaders() when available. */
    public static function collectRequestHeaders(): array
    {
        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (is_string($key) && strpos($key, 'HTTP_') === 0 && is_string($value)) {
                $headers[substr($key, 5)] = $value;
            }
        }

        if (function_exists('getallheaders')) {
            $all = getallheaders();
            if (is_array($all)) {
                foreach ($all as $name => $value) {
                    if (is_string($value)) {
                        $headers[$name] = $value;
                    }
                }
            }
        }

        return $headers;
    }

    /**
     * Pick the signature header out of a request's headers: any header whose name ends in "-Signature" (underscores
     * from $_SERVER count as dashes, case ignored) and whose value carries a "v1=" pair.
     *
     * The sender names the header after a brand that is a runtime setting on its side, so the name is not hardcoded
     * here. Which header held the value proves nothing; only the HMAC does.
     *
     * @param array<string,mixed> $headers
     */
    public static function selectWebhookSignatureHeader(array $headers): ?string
    {
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value) || trim($value) === '') {
                continue;
            }

            $normalized = strtolower(str_replace('_', '-', $name));
            if (substr($normalized, -10) === '-signature' && strpos($value, 'v1=') !== false) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Check the HMAC signature on a webhook. Pure (no I/O), so it can be tested outside WHMCS.
     *
     * Signed value = "{t}.{rawBody}", HMAC-SHA256 keyed with the secret as the literal "whsec_..." string (not
     * base64-decoded), compared as raw bytes in constant time. $rawBody must be the bytes read off the wire:
     * re-encoding the JSON changes key order and whitespace and the signature can never match.
     *
     * Every secret given is tried and compared, matched or not, so which one signed the request is not readable
     * from the time taken. The header is parsed by key (a later "vN=" pair is ignored); only t and v1 are read.
     *
     * @param string[] $secrets Current secret, plus the previous one during a rotation.
     * @param int|null $age     Seconds the signed time is behind $now (negative when ahead), once the header was
     *                          readable. For the log: an outside_window refusal is a clock problem and this tells
     *                          which clock.
     * @return string 'valid', 'missing', 'malformed', 'outside_window', 'mismatch' or 'unverifiable'
     */
    public static function verifyWebhookSignature(string $rawBody, ?string $header, array $secrets, int $now, ?int &$age = null): string
    {
        $age = null;

        if ($header === null || trim($header) === '') {
            return 'missing';
        }

        $usable = [];
        foreach ($secrets as $secret) {
            if (is_string($secret) && $secret !== '') {
                $usable[] = $secret;
            }
        }
        if ($usable === []) {
            return 'unverifiable';
        }

        $t = null;
        $v1 = null;
        foreach (explode(',', $header) as $piece) {
            $position = strpos($piece, '=');
            if ($position === false || $position === 0) {
                continue;
            }

            $key = trim(substr($piece, 0, $position));
            $value = trim(substr($piece, $position + 1));
            if ($key === 't') {
                $t = $value;
            } elseif ($key === 'v1') {
                $v1 = $value;
            }
        }

        // t is digits only and a date a person could have signed with (year 9999 at the latest); v1 is a SHA-256 in hex.
        if ($t === null || $v1 === null
            || !preg_match('/^[0-9]{1,12}$/', $t) || (int) $t > 253402300799
            || !preg_match('/^[0-9a-fA-F]{64}$/', $v1)) {
            return 'malformed';
        }

        $timestamp = (int) $t;
        $age = $now - $timestamp;
        if (abs($age) > self::WEBHOOK_SIGNATURE_TOLERANCE_SECONDS) {
            return 'outside_window';
        }

        $presented = hex2bin($v1);
        $signedValue = $timestamp . '.' . $rawBody;

        $matched = false;
        foreach ($usable as $secret) {
            $expected = hash_hmac('sha256', $signedValue, $secret, true);
            $equal = hash_equals($expected, $presented);
            $matched = $matched || $equal;
        }

        return $matched ? 'valid' : 'mismatch';
    }

    /**
     * Decide whether a Captured PaymentHood payment may be recorded against a WHMCS invoice.
     * Pure (no I/O), so it can be unit-tested outside WHMCS.
     *
     * Blocks: invoice already Paid or Cancelled, a payment currency that differs from the invoice currency (money in another
     * currency cannot be recorded against the invoice as-is), and a non-positive amount.
     * Does NOT block an amount that differs from the invoice balance: WHMCS records a partial payment or an
     * overpayment truthfully, so the mismatch is only reported for an admin to review.
     *
     * @param array $invoice WHMCS GetInvoice result (status, balance, currencycode)
     * @param array $payment PaymentHood payment (amount, currency, capturedAmount)
     * @return array{record: bool, reason: string, amountMismatch: bool, capturedMismatch: bool}
     */
    public static function evaluateCapturedPayment(array $invoice, array $payment): array
    {
        $result = ['record' => true, 'reason' => 'ok', 'amountMismatch' => false, 'capturedMismatch' => false];

        if (($invoice['status'] ?? '') === 'Paid') {
            $result['record'] = false;
            $result['reason'] = 'already_paid';
            return $result;
        }

        // WHMCS documents that a payment cannot be added to a Cancelled invoice (AddInvoicePayment API). A one-time
        // checkout that failed cancels its invoice, so a late success for the same invoice lands here: the customer
        // has paid and an admin has to settle it by hand, which the caller logs prominently.
        if (($invoice['status'] ?? '') === 'Cancelled') {
            $result['record'] = false;
            $result['reason'] = 'invoice_cancelled';
            return $result;
        }

        $amount = self::toMoney($payment['amount'] ?? null);
        if ($amount <= 0) {
            $result['record'] = false;
            $result['reason'] = 'invalid_amount';
            return $result;
        }

        $paymentCurrency = strtoupper(trim((string) ($payment['currency'] ?? '')));
        $invoiceCurrency = strtoupper(trim((string) ($invoice['currencycode'] ?? '')));
        // Only a real ISO code is compared; anything else (a missing or unexpected shape) is not a reason to refuse money.
        $comparable = preg_match('/^[A-Z]{3}$/', $paymentCurrency) === 1 && preg_match('/^[A-Z]{3}$/', $invoiceCurrency) === 1;
        if ($comparable && $paymentCurrency !== $invoiceCurrency) {
            $result['record'] = false;
            $result['reason'] = 'currency_mismatch';
            return $result;
        }

        // Rounded to cents first: a one-cent difference computed in floats is 0.0100000000000051, not 0.01.
        if (isset($invoice['balance']) && round(abs($amount - self::toMoney($invoice['balance'])), 2) > 0.01) {
            $result['amountMismatch'] = true;
        }

        $captured = $payment['capturedAmount'] ?? null;
        if ($captured !== null && round(abs($amount - self::toMoney($captured)), 2) > 0.01) {
            $result['capturedMismatch'] = true;
        }

        return $result;
    }

    /**
     * True when WHMCS already has a transaction with this id for the PaymentHood gateway.
     */
    public static function isTransactionRecorded(string $transactionId, string $gateway = self::PAYMENTHOOD_GATEWAY): bool
    {
        if ($transactionId === '' || $transactionId === 'N/A') {
            return false;
        }

        try {
            return Capsule::table('tblaccounts')
                ->where('transid', $transactionId)
                ->where('gateway', $gateway)
                ->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function invoiceLockName(int $invoiceId): string
    {
        return 'paymenthood_invoice_' . $invoiceId;
    }

    /**
     * Serialises the check-then-record step of two callbacks for the same invoice (the webhook and the customer's
     * browser return usually arrive together). Uses a MySQL named lock, which belongs to this request's connection
     * and is dropped by MySQL if the request dies. Returns false when the lock could not be taken; the caller
     * still re-checks the invoice, so a failure here only narrows the protection and never blocks a payment.
     */
    public static function acquireInvoiceLock(int $invoiceId, int $timeoutSeconds = 10): bool
    {
        try {
            $row = Capsule::selectOne('SELECT GET_LOCK(?, ?) AS acquired', [self::invoiceLockName($invoiceId), $timeoutSeconds]);
            return $row !== null && (int) $row->acquired === 1;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function releaseInvoiceLock(int $invoiceId): void
    {
        try {
            Capsule::selectOne('SELECT RELEASE_LOCK(?) AS released', [self::invoiceLockName($invoiceId)]);
        } catch (\Throwable $e) {
            // The lock dies with the connection anyway.
        }
    }

    public static function handleInvoice(array $params)
    {
        $appId = null;
        $token = null;
        $useSandbox = false;
        $invoiceId = (int) ($params['invoiceid'] ?? 0);

        try {
            $clientId = (int) ($params['clientdetails']['userid'] ?? 0);

            $isInvoicePayment = $invoiceId > 0;
            $cartProducts = $_SESSION['cart']['products'] ?? [];
            $isCartCheckout = !$isInvoicePayment && !empty($cartProducts);

            $credentials = self::getGatewayCredentials();
            $appId = $credentials['appId'];
            $token = $credentials['token'];
            $useSandbox = !empty($credentials['useSandbox']);

            $orderId = null;

            // If this is an invoice payment, ensure a WHMCS order exists linked to the invoice
            if ($isInvoicePayment) {
                $orderId = Capsule::table('tblorders')
                    ->where('invoiceid', $invoiceId)
                    ->value('id');

                if (!$orderId) {
                    // Check if there's an orphan order (order with no invoice) for this user
                    // This can happen when WHMCS creates an order during checkout before invoice assignment
                    // Try multiple search strategies to find the orphan order

                    // Strategy 1: Match by payment method and status
                    $orphanOrder = Capsule::table('tblorders')
                        ->where('userid', $clientId)
                        ->where('paymentmethod', self::PAYMENTHOOD_GATEWAY)
                        ->whereIn('status', ['Pending', 'Active'])
                        ->where(function ($query) use ($invoiceId) {
                            $query->whereNull('invoiceid')
                                ->orWhere('invoiceid', 0);
                        })
                        ->orderBy('id', 'desc')
                        ->first();

                    // Strategy 2: If not found, look for recent order without payment method set
                    if (!$orphanOrder) {
                        $orphanOrder = Capsule::table('tblorders')
                            ->where('userid', $clientId)
                            ->whereIn('status', ['Pending', 'Active'])
                            ->where(function ($query) use ($invoiceId) {
                                $query->whereNull('invoiceid')
                                    ->orWhere('invoiceid', 0);
                            })
                            ->where('date', '>=', date('Y-m-d H:i:s', strtotime('-10 minutes')))
                            ->orderBy('id', 'desc')
                            ->first();
                    }

                    self::safeLogModuleCall('handler_invoice_order_search', [
                        'invoiceId' => $invoiceId,
                        'clientId' => $clientId,
                        '_note' => "Invoice #$invoiceId has no linked order. Searching for an unlinked (orphan) order for client #$clientId to associate with this invoice.",
                    ], [
                        'orphanOrderFound' => $orphanOrder ? 1 : 0,
                        'orphanOrderId' => $orphanOrder ? $orphanOrder->id : null,
                        'orphanOrderPaymentMethod' => $orphanOrder ? $orphanOrder->paymentmethod : null,
                        '_result' => $orphanOrder
                            ? "Found orphan order #{$orphanOrder->id} (method: {$orphanOrder->paymentmethod}) — will be linked to invoice #$invoiceId."
                            : "No orphan order found for client #$clientId. A new order will be created and linked to invoice #$invoiceId.",
                    ]);

                    if ($orphanOrder) {
                        // Link the existing orphan order to this invoice
                        Capsule::table('tblorders')
                            ->where('id', $orphanOrder->id)
                            ->update([
                                'invoiceid' => $invoiceId,
                                'paymentmethod' => self::PAYMENTHOOD_GATEWAY, // Ensure payment method is set
                                'notes' => ($orphanOrder->notes ? $orphanOrder->notes . "\n" : '') . 'Linked to invoice #' . $invoiceId
                            ]);

                        $orderId = $orphanOrder->id;

                        self::safeLogModuleCall('handler_invoice_order_linked', [
                            'invoiceId' => $invoiceId,
                            'orderId' => $orderId,
                            'orphanOrderId' => $orphanOrder->id,
                            '_note' => "Orphan order #$orderId was unlinked. It has now been associated with invoice #$invoiceId and its payment method set to PaymentHood.",
                        ], [
                            '_result' => "Order #$orderId is now linked to invoice #$invoiceId. Customer will be redirected to checkout.",
                        ]);
                    } else {
                        // Generate order number using WHMCS function
                        $orderNumber = Capsule::table('tblorders')->max('ordernum') + 1;

                        // Create a minimal order linked to invoice using direct DB insert
                        $orderId = Capsule::table('tblorders')->insertGetId([
                            'userid' => $clientId,
                            'ordernum' => $orderNumber,
                            'paymentmethod' => self::PAYMENTHOOD_GATEWAY,
                            'status' => 'Pending',
                            'amount' => $params['amount'] ?? 0,
                            'invoiceid' => $invoiceId,
                            'date' => date('Y-m-d H:i:s'),
                            'notes' => 'Linked to existing invoice #' . $invoiceId,
                        ]);

                        self::safeLogModuleCall('handler_invoice_order_created', [
                            'invoiceId' => $invoiceId,
                            'orderId' => $orderId,
                            'orderNumber' => $orderNumber,
                            '_note' => "No existing order found for invoice #$invoiceId. A new pending order #$orderId (order number: $orderNumber) has been created and linked to this invoice.",
                        ], [
                            '_result' => "New order #$orderId created and linked to invoice #$invoiceId. Customer will be redirected to checkout.",
                        ]);
                    }
                }
            }

            // Cart checkout: create order via AddOrder only if there are products
            if ($isCartCheckout) {
                $apiParams = [
                    'clientid' => $clientId,
                    'paymentmethod' => self::PAYMENTHOOD_GATEWAY,
                    'status' => 'Pending',
                    'sendemail' => true,
                    'sendinvoice' => true,
                    'notes' => 'Created by PaymentHood gateway',
                    'pid' => array_column($cartProducts, 'pid'),
                    'qty' => array_column($cartProducts, 'qty'),
                    'billingcycle' => array_column($cartProducts, 'billingcycle'),
                ];

                $apiResult = localAPI('AddOrder', $apiParams);
                self::safeLogModuleCall('handler_cart_order_created', [
                    'clientId' => $clientId,
                    'productCount' => count($cartProducts)
                ], [
                    'success' => ($apiResult['result'] ?? '') === 'success',
                    'orderId' => $apiResult['orderid'] ?? null
                ]);

                if (!isset($apiResult['result']) || $apiResult['result'] !== 'success') {
                    return self::renderTemplate('error-cart-order');
                }
            }

            // Detect if the customer is landing back from a PaymentHood attempt
            // (success, failure, cancel, pending) — in those cases show the UI,
            // don't loop them back to PaymentHood immediately.
            $returningFromGateway = !empty($_GET['paymentsuccess'])
                || !empty($_GET['paymentfailed'])
                || !empty($_GET['paymentcancelled'])
                || !empty($_GET['paymentpending']);

            // Fetch invoice status for the redirect decision.
            $invoiceStatus = '';
            if ($isInvoicePayment) {
                $invoiceStatus = (string) (Capsule::table('tblinvoices')
                    ->where('id', $invoiceId)
                    ->value('status') ?? '');
            }

            // Determine whether we are on the billing invoice detail page (viewinvoice.php).
            // On that page we must NEVER auto-redirect — the customer must see the invoice
            // and explicitly click Pay. Auto-redirect only applies to the checkout flow
            // (cart confirmation page, etc.) where the customer has already committed.
            $isViewInvoicePage = self::entryScript($_SERVER) === 'viewinvoice.php';

            // Redirect to PaymentHood when:
            // 1. Customer explicitly submitted the payment form (POST with paymentmethod=paymenthood)
            //    — covers both the invoice Pay button and the cart checkout submit.
            // 2. Customer is in the checkout flow (not on viewinvoice.php), invoice is Unpaid,
            //    and they are not returning from a previous gateway attempt.
            $shouldRedirect = (
                ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['paymentmethod'] ?? '') === self::PAYMENTHOOD_GATEWAY) ||
                (!$isViewInvoicePage && $isInvoicePayment && $invoiceStatus === 'Unpaid' && !$returningFromGateway)
            );

            if ($shouldRedirect) {
                $amount = $params['amount'];
                $currency = $params['currency'];
                $clientEmail = $params['clientdetails']['email'] ?? '';

                // PaymentHood takes one payment per invoice: one already started is resumed (WHMCS may draw this
                // link more than once, and a checkout's own mail may have started it), and one that ended is shown
                // as ended. Asked each time, as a remembered address outlives its payment.
                if ($isInvoicePayment) {
                    $existing = self::checkInvoiceStatus((string) $invoiceId, (string) $appId, (string) $token);
                    if (($existing['exists'] ?? false) === true) {
                        if (($existing['status'] ?? '') === 'Created' && !empty($existing['redirectUrl'])) {
                            return self::redirectPage($existing['redirectUrl']);
                        }

                        return self::renderInvoiceUI((string) $invoiceId, (string) $appId, (string) $token, false, $useSandbox, $existing);
                    }
                }

                // Check if invoice contains any recurring/subscription items
                $hasRecurringItem = false;
                if ($invoiceId) {
                    $hasRecurringItem = Capsule::table('tblinvoiceitems as ii')
                        ->join('tblhosting as h', 'ii.relid', '=', 'h.id')
                        ->where('ii.invoiceid', $invoiceId)
                        ->where('ii.type', 'Hosting')
                        ->whereNotIn('h.billingcycle', ['One Time', 'Free', ''])
                        ->exists();
                }

                $callbackUrl = rtrim(self::getSystemUrl(), '/') . '/modules/gateways/callback/paymenthood.php?invoiceid=' . $invoiceId;

                $customerOrder = self::buildCustomerOrderPayload($clientId, $invoiceId, (string) $currency, $amount, $params);

                $postData = [
                    'referenceId' => (string) $invoiceId,
                    'amount' => $amount,
                    'currency' => $currency,
                    'autoCapture' => true,
                    'webhookUrl' => $callbackUrl,
                    'customerOrder' => $customerOrder,
                    'returnUrl' => $callbackUrl,
                    'showPayRecurringInCheckout' => $hasRecurringItem,
                ];

                // Attach selected payment profile from session (set by checkout page profile picker)
                $selectedProfileId = $_SESSION['paymenthood_profile_id'] ?? null;
                if (!empty($selectedProfileId) && $selectedProfileId !== 'creditcard') {
                    $postData['paymentProfileId'] = (string) $selectedProfileId;
                }

                try {
                    $response = self::callApi(self::paymenthood_getPaymentBaseUrl() . "/apps/{$appId}/payments/hosted-page", $postData, $token);
                } catch (\Throwable $apiEx) {
                    $msg = (string) $apiEx->getMessage();
                    $needle = 'Can not find any profile for the app for specific currency';

                    if ($msg !== '' && stripos($msg, $needle) !== false) {
                        $manageUrl = rtrim(self::paymenthood_ConsoleUrl(), '/') . '/' . urlencode((string) $appId) . '/gateways';
                        $sandboxNotice = !empty($useSandbox) ? self::renderTemplate('sandbox-notice') : '';
                        return $sandboxNotice . self::renderTemplate('error-currency', ['manageUrl' => $manageUrl]);
                    }

                    throw $apiEx;
                }
                self::safeLogModuleCall('handler_payment_created', [
                    'invoiceId' => $invoiceId,
                    'amount' => $amount,
                    'currency' => $currency,
                    '_note' => "PaymentHood hosted checkout session created for invoice #$invoiceId ($amount $currency). Customer is now being redirected to the PaymentHood checkout page.",
                ], [
                    'paymentId' => $response['paymentId'] ?? null,
                    'redirectUrl' => $response['redirectUrl'] ?? null,
                    '_result' => 'Customer redirected to PaymentHood. Waiting for payment completion or webhook callback.',
                ]);

                if (empty($response['redirectUrl'])) {
                    return '<p>Payment gateway returned an invalid response.</p>';
                }

                // Record sandbox usage in invoice notes (do not overwrite existing notes).
                if (!empty($useSandbox) && !empty($invoiceId)) {
                    $currencySafe = is_string($currency) ? trim($currency) : '';
                    $noteLine = '[PaymentHood Sandbox] Sandbox Mode enabled for this payment.'
                        . ($currencySafe !== '' ? (' Currency: ' . $currencySafe . '.') : '');
                    self::appendInvoiceNoteIfMissing((int) $invoiceId, '[PaymentHood Sandbox]', $noteLine);
                }

                return self::redirectPage($response['redirectUrl']);
            }

            // Initial render: show Pay button UI
            // If we reach here, it's NOT a checkout flow (those redirect above)
            self::safeLogModuleCall('handler_render_ui', [
                'invoiceId' => $invoiceId,
                'isInvoicePayment' => $isInvoicePayment
            ], []);

            return self::renderInvoiceUI((string) $invoiceId, $appId, $token, false, $useSandbox);

        } catch (\Throwable $ex) {
            self::safeLogModuleCall('handler_invoice_exception', [
                'invoiceId' => $params['invoiceid'] ?? null,
                'clientId' => $params['clientdetails']['userid'] ?? null
            ], [
                'error' => $ex->getMessage(),
                'trace' => $ex->getTraceAsString()
            ]);
            $isSandbox = self::isSandboxModeEnabled();
            $sandboxNotice = $isSandbox ? self::renderTemplate('sandbox-notice') : '';

            // PaymentHood takes one payment per invoice, so a second start found the first one (started between the
            // check above and this start): shown here, to continue or as ended, as on the invoice page.
            if ($invoiceId > 0 && is_string($appId) && is_string($token) && self::isDuplicateReferenceError($ex->getMessage())) {
                $existing = self::checkInvoiceStatus((string) $invoiceId, $appId, $token);
                if (($existing['exists'] ?? false) === true) {
                    return self::renderInvoiceUI((string) $invoiceId, $appId, $token, false, $useSandbox, $existing);
                }

                // The payment exists but could not be read just now: never offer a new one, which would be refused.
                return $sandboxNotice . self::renderTemplate('error-general', [
                    'errorMessage' => 'We could not load your payment just now. Please try again in a moment.',
                ]);
            }

            self::reportCheckoutFailure($invoiceId, $ex->getMessage());

            if ($ex instanceof PaymentHoodAppInactiveException || self::isAppInactiveError($ex)) {
                $inactiveAppId = $ex instanceof PaymentHoodAppInactiveException
                    ? $ex->getAppId()
                    : (is_string($appId) ? $appId : null);

                return $sandboxNotice . self::renderAppInactiveError($inactiveAppId, self::extractAppInactiveErrorMessage($ex));
            }

            // PaymentHood's own answer goes to the shop's admins, never to the customer.
            return $sandboxNotice . self::renderTemplate('error-general', [
                'errorMessage' => 'We could not start your payment. Please try again later, or contact us if it keeps failing.',
            ]);
        }
    }

    /**
     * The page's content that sends the browser to $url. Not header() and exit: that would stop WHMCS before it sends
     * the checkout's mails (Order Confirmation, Customer Invoice, New Order Notification). The page is hidden at once
     * and PHP completes normally.
     */
    private static function redirectPage(string $url): string
    {
        return '<style>html,body{display:none!important}</style>'
            . '<script>window.location.replace(' . json_encode($url) . ');</script>';
    }

    /** @param array|null $paymentStatus checkInvoiceStatus()'s answer when the caller has it already; asked for otherwise. */
    public static function renderInvoiceUI($invoiceId, $appId, $token, $autoSubmit = false, $useSandbox = false, ?array $paymentStatus = null)
    {
        // Check if payment already exists
        $paymentStatus = $paymentStatus ?? self::checkInvoiceStatus($invoiceId, $appId, $token);

        $sandboxNotice = $useSandbox ? self::renderTemplate('sandbox-notice') : '';

        // PaymentHood takes one payment per invoice, and this one's failed or expired: the invoice can't be paid
        // online any more, so the customer is told to order again and the shop's admins hear of it.
        if (($paymentStatus['exists'] ?? false) === true && ($paymentStatus['status'] ?? '') === 'Failed') {
            self::reportCheckoutFailure((int) $invoiceId, "This invoice's PaymentHood payment "
                . ($paymentStatus['paymentId'] ?? '') . ' ended as Failed, and PaymentHood takes one payment per invoice.');

            return $sandboxNotice . self::renderTemplate('invoice-payment-ended');
        }

        self::safeLogModuleCall('handler_render_invoice_ui', [
            'invoiceId' => $invoiceId,
            'autoSubmit' => $autoSubmit
        ], [
            'paymentExists' => $paymentStatus['exists'] ?? false,
            'redirectUrl' => $paymentStatus['redirectUrl'] ?? null
        ]);

        if ($paymentStatus && isset($paymentStatus['exists']) && $paymentStatus['exists'] === true) {
            // Payment exists - redirect immediately if auto-submit, otherwise show button
            $redirectUrl = $paymentStatus['redirectUrl'] ?? '';

            if ($redirectUrl) {
                if ($autoSubmit) {
                    self::safeLogModuleCall('handler_payment_auto_redirect', [
                        'invoiceId' => $invoiceId,
                        'redirectUrl' => $redirectUrl
                    ], []);
                    header('Location: ' . $redirectUrl);
                    exit;
                }

                self::safeLogModuleCall('handler_payment_continue_button', [
                    'invoiceId' => $invoiceId,
                    'redirectUrl' => $redirectUrl
                ], []);
                return $sandboxNotice . self::renderTemplate('invoice-continue', ['redirectUrl' => $redirectUrl]);
            }

            // Fallback: show a warning if redirect URL is missing
            self::safeLogModuleCall('handler_payment_missing_redirect', [
                'invoiceId' => $invoiceId
            ], [
                'error' => 'Payment exists but redirectUrl missing',
                'paymentId' => $paymentStatus['paymentId'] ?? null
            ]);
            return $sandboxNotice . self::renderTemplate('invoice-missing-redirect');
        } else {
            // No payment found, show the payment button
            $systemUrl = self::getSystemUrl();
            $formAction = $systemUrl . 'viewinvoice.php?id=' . $invoiceId;

            $html = $sandboxNotice . self::renderTemplate('invoice-pay-form', [
                'formAction' => $formAction,
                'invoiceId' => (string) $invoiceId,
                'gateway' => self::PAYMENTHOOD_GATEWAY,
            ]);

            // Add auto-submit JavaScript only if requested (checkout flow)
            $autoSubmitJs = '';
            if ($autoSubmit) {
                $autoSubmitJs = '<script>(function(){var f=document.getElementById("paymenthood-form");if(f){f.submit();}})();</script>';
                self::safeLogModuleCall('handler_pay_button_auto_submit', [
                    'invoiceId' => $invoiceId
                ], []);
            } else {
                self::safeLogModuleCall('handler_pay_button_rendered', [
                    'invoiceId' => $invoiceId
                ], []);
            }

            return $html . $autoSubmitJs;
        }
    }

    public static function processUnpaidInvoices()
    {
        self::safeLogModuleCall('handler_cron_unpaid_invoices_start', [], [
            '_note' => 'PaymentHood cron job started. Scanning for unpaid renewal invoices (due today) to auto-charge via saved payment profiles.',
        ]);

        // Check if PaymentHood gateway is activated
        $activated = Capsule::table('tblpaymentgateways')
            ->where('gateway', self::PAYMENTHOOD_GATEWAY)
            ->where('setting', 'activated')
            ->value('value');

        if ($activated != '1') {
            self::safeLogModuleCall('handler_cron_gateway_not_activated', [], [
                'activated' => $activated,
                'message' => 'PaymentHood gateway is not activated, skipping auto-payment processing'
            ]);
            return;
        }

        try {
            // Get RENEWAL invoices ONLY for recurring/subscription products that use paymentHood
            // Initial purchases are paid manually via hosted payment page
            // Auto-payment is only for renewals (when duedate = nextduedate)
            $invoices = Capsule::table('tblinvoices as i')
                ->join('tblinvoiceitems as ii', 'ii.invoiceid', '=', 'i.id')
                ->join('tblhosting as h', 'ii.relid', '=', 'h.id')
                ->where('i.status', 'Unpaid')
                ->where('i.paymentmethod', self::PAYMENTHOOD_GATEWAY)
                ->where('i.duedate', '<=', date('Y-m-d')) // only charge invoices that are due today or overdue
                ->where('i.date', '<=', date('Y-m-d H:i:s', strtotime('-2 hours'))) // skip invoices created in the last 2 hours
                ->where('ii.type', 'Hosting')
                ->whereNotIn('h.billingcycle', ['One Time', 'Free', ''])
                ->whereColumn('i.duedate', '=', 'h.nextduedate') // ONLY renewal invoices
                ->select('i.id as invoiceId', 'i.userid', 'i.total', 'i.duedate', 'h.billingcycle', 'h.nextduedate')
                ->distinct()
                ->get();

            foreach ($invoices as $invoice) {
                $invoiceId = $invoice->invoiceId;
                $clientId = $invoice->userid;

                self::safeLogModuleCall(
                    'processUnpaidInvoices',
                    [
                        'invoiceId' => $invoiceId,
                        'clientId' => $clientId,
                        'billingCycle' => $invoice->billingcycle,
                        'dueDate' => $invoice->duedate,
                        'nextDueDate' => $invoice->nextduedate
                    ]
                );

                try {
                    // Call paymentHood Auto-Payment API
                    self::safeLogModuleCall(
                        'processUnpaidInvoices-pre createAutoPayment',
                        ["ClientID: $clientId, InvoiceID: $invoiceId, Amount: {$invoice->total}"],
                        []
                    );
                    $result = self::createAutoPayment($clientId, $invoiceId, $invoice->total);
                    self::safeLogModuleCall('processUnpaidInvoices-createAutoPayment', 'result', $result);

                    // Handle result based on status
                    if ($result['status'] === 'success') {
                        // Payment created successfully, continue to next invoice
                        continue;
                    } elseif ($result['status'] === 'paid') {
                        // Payment already captured, mark invoice as paid
                        try {
                            $invoiceData = localAPI('GetInvoice', ['invoiceid' => $invoiceId]);
                            if ($invoiceData['status'] === 'Paid') {
                                PaymentHoodHandler::safeLogModuleCall('processUnpaidInvoices - already paid', [
                                    'invoiceId' => $invoiceId,
                                    'transactionId' => $result['paymentId']
                                ]);
                            } else {
                                self::recordInvoicePayment(
                                    (int) $invoiceId,
                                    isset($result['paymentId']) ? (string) $result['paymentId'] : null,
                                    $invoice->total,
                                    0,
                                    self::PAYMENTHOOD_GATEWAY
                                );

                                self::safeLogModuleCall('Invoice payment recorded', [
                                    'invoiceId' => $invoiceId,
                                    'transactionId' => $result['paymentId'] ?? null,
                                ], [
                                    'gateway' => self::PAYMENTHOOD_GATEWAY,
                                ]);
                            }
                        } catch (\Exception $apiEx) {
                            self::safeLogModuleCall('Error updating invoice to paid', ['invoiceId' => $invoiceId], ['error' => $apiEx->getMessage()]);
                        }
                    }

                } catch (\Exception $ex) {
                    throw new \Exception(
                        "Error processing auto-payment for Invoice #{$invoiceId}: " . $ex->getMessage(),
                        $ex->getCode(),
                        previous: $ex
                    );
                }
            }
        } catch (\Exception $ex) {
            self::safeLogModuleCall(
                'processUnpaidInvoices - Error',
                [],
                ['error' => $ex->getMessage()]
            );
        }
    }

    private static function createAutoPayment(string $clientId, string $invoiceId, string $amount)
    {
        try {
            $credentials = self::getGatewayCredentials();
            $appId = $credentials['appId'];
            $token = $credentials['token'];

            // Pre-check: does PaymentHood already have a payment for this referenceId?
            // This handles the case where the customer visited the invoice page (creating a
            // hosted-page session) but never completed payment, burning the referenceId.
            $existingUrl = self::paymenthood_getPaymentBaseUrl() . "/apps/{$appId}/payments/referenceId:$invoiceId";
            $existingPayment = self::callApi($existingUrl, [], $token, 'GET');
            $existingHttpCode = $existingPayment['_httpCode'] ?? null;

            if ($existingHttpCode !== 404 && !empty($existingPayment['paymentState'])) {
                $paymentState = $existingPayment['paymentState'];
                self::safeLogModuleCall('createAutoPayment - pre-check found existing payment', [
                    'invoiceId' => $invoiceId,
                    'paymentState' => $paymentState,
                    'hasRedirectUrl' => !empty($existingPayment['redirectUrl']),
                ]);

                if ($paymentState === 'Captured') {
                    return [
                        'status' => 'paid',
                        'paymentId' => $existingPayment['paymentId'] ?? $existingPayment['id'] ?? null,
                    ];
                }

                if ($paymentState === 'Failed') {
                    return [
                        'status' => 'error',
                        'rawdata' => "Auto-payment skipped: existing payment for invoice #{$invoiceId} is in Failed state and PaymentHood rejects reuse of the same referenceId.",
                    ];
                }

                // Pending — distinguish abandoned hosted-page from genuine auto-payment in-flight
                if (!empty($existingPayment['redirectUrl'])) {
                    return [
                        'status' => 'error',
                        'rawdata' => "Auto-payment skipped: invoice #{$invoiceId} has an abandoned hosted-page session in PaymentHood (state: {$paymentState}). The customer must complete payment manually or the session must expire.",
                    ];
                }

                // Genuine auto-payment in-flight — webhook is still expected
                return [
                    'status' => 'success',
                    'paymentId' => $existingPayment['paymentId'] ?? $existingPayment['id'] ?? null,
                ];
            }

            // No existing payment — proceed to create one
            $invoiceIdInt = (int) $invoiceId;
            $currency = self::getInvoiceCurrencyCode($invoiceIdInt);
            $customerOrder = self::buildCustomerOrderPayload((int) $clientId, $invoiceIdInt, $currency, $amount, []);

            self::safeLogModuleCall('createAutoPayment', ['appId' => $appId]);
            $callbackUrl = rtrim(self::getSystemUrl(), '/') . '/modules/gateways/callback/paymenthood.php?invoiceid=' . $invoiceId;

            $postData = [
                "referenceId" => $invoiceId,
                "amount" => $amount,
                "currency" => $currency,
                "autoCapture" => true,
                "webhookUrl" => $callbackUrl,
                "customerOrder" => $customerOrder,
            ];

            // Remove currency if unknown (avoid sending null/empty to API)
            if (empty($postData['currency'])) {
                unset($postData['currency']);
            }

            $response = self::callApi(self::paymenthood_getPaymentBaseUrl() . "/apps/{$appId}/payments/auto-payment", $postData, $token);
            self::safeLogModuleCall('createAutoPayment - result', $response);

            $httpCode = $response['_httpCode'] ?? null;

            // Fallback: handle unexpected duplicate reference response just in case
            if (isset($response['Message']) && strpos($response['Message'], 'ProviderReferenceId already used') !== false) {
                self::safeLogModuleCall('createAutoPayment - unexpected duplicate after pre-check', $response);
                return [
                    'status' => 'error',
                    'rawdata' => "Auto-payment failed: referenceId already used for invoice #{$invoiceId} despite pre-check passing.",
                ];
            }

            return [
                'status' => 'success',
                'paymentId' => $response['paymentId'] ?? $response['id'] ?? null,
            ];
        } catch (\Throwable $ex) {
            self::safeLogModuleCall('handler_exception', ['invoiceId' => $invoiceId], ['error' => $ex->getMessage()], $ex->getTraceAsString());
            return [
                'status' => 'error',
                'rawdata' => $ex->getMessage(),
            ];
        }
    }

    private static function callApi(string $url, array $data, string $token, string $method = 'POST'): array
    {
        try {
            $appId = self::extractAppIdFromUrl($url);
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                "Authorization: Bearer $token",
                "Content-Type: application/json"
            ]);

            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            }

            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($response !== false && self::isAppInactiveError($response)) {
                self::safeLogModuleCall('handler_api_app_inactive', [
                    'url' => $url,
                    'method' => $method,
                    'appId' => $appId,
                ], [
                    'httpCode' => $httpCode,
                    'response' => substr((string) $response, 0, 500),
                ]);
                throw self::createAppInactiveException($appId, $response);
            }

            if ($response !== false && $httpCode >= 200 && $httpCode < 300) {
                self::clearAppInactiveState();
            }

            if ($httpCode === 404) {
                self::safeLogModuleCall('API not found (404)', ['url' => $url], ['httpCode' => $httpCode, 'response' => $response]);
                return [
                    '_httpCode' => 404,
                    '_rawResponse' => $response,
                ];
            }

            if ($response === false) {
                throw new \Exception($curlError !== '' ? $curlError : 'PaymentHood API call failed');
            }

            if (!$response || $httpCode >= 400) {
                self::safeLogModuleCall('handler_api_error', [
                    'url' => $url
                ], [
                    'httpCode' => $httpCode,
                    'response' => substr($response, 0, 500)
                ]);
                throw new \Exception($response);
            }

            $decoded = json_decode($response, true);
            if (!is_array($decoded)) {
                $decoded = [];
            }

            $decoded['_httpCode'] = $httpCode;
            return $decoded;
        } catch (\Exception $ex) {
            self::safeLogModuleCall('app call error', isset($httpCode) ? $httpCode : null, [], $ex->getMessage());
            throw $ex;
        }
    }

    private static function cancelInvoice(string $invoiceId)
    {
        try {
            $command = 'UpdateInvoice';
            $postData = [
                'invoiceid' => $invoiceId,
                'status' => 'Cancelled',
            ];
            $results = localAPI($command, $postData);

            if ($results['result'] !== 'success') {
                throw new \Exception('Failed to cancel invoice: ' . ($results['message'] ?? 'Unknown error'));
            }

            self::safeLogModuleCall('invoice cancelled', ['invoiceId' => $invoiceId]);
        } catch (\Exception $ex) {
            self::safeLogModuleCall('invoice cancel error', ['invoiceId' => $invoiceId], ['error' => $ex->getMessage()]);
            throw $ex;
        }
    }

    public static function checkInvoiceStatus(string $invoiceId, string $appId, string $token)
    {
        $status = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('status');
        self::safeLogModuleCall('handler_check_invoice_status', [
            'invoiceId' => $invoiceId
        ], [
            'status' => $status
        ]);

        // If invoice is not unpaid, nothing to do.
        if ($status !== 'Unpaid') {
            return null;
        }

        $url = self::paymenthood_getPaymentBaseUrl() . "/apps/{$appId}/payments/referenceId:$invoiceId";

        try {
            $response = self::callApi($url, [], $token, 'GET');

            $httpCode = $response['_httpCode'] ?? null;

            // If payment API returns 404, we assume no existing payment.
            // Do NOT cancel invoice so client can try to pay again.
            if ($httpCode === 404) {
                self::safeLogModuleCall('checkInvoiceStatus - payment not found, allowing retry', [
                    'invoiceId' => $invoiceId,
                    'url' => $url,
                ], [
                    'httpCode' => $httpCode,
                ]);
                return ['exists' => false];
            }

            // If API returned something falsy (empty array / null) and it is not 404,
            // fall back to previous behaviour: cancel invoice.
            if (!$response) {
                self::safeLogModuleCall('checkInvoiceStatus - empty response, cancelling invoice', [
                    'invoiceId' => $invoiceId,
                    'url' => $url,
                ]);
                self::cancelInvoice($invoiceId);
                return ['exists' => false];
            }

            // Payment exists, return the payment information including redirectUrl
            return [
                'exists' => true,
                'paymentId' => $response['paymentId'] ?? $response['id'] ?? 'N/A',
                'status' => $response['paymentState'] ?? 'Unknown',
                'amount' => $response['amount'] ?? null,
                'currency' => $response['currency'] ?? null,
                'redirectUrl' => $response['redirectUrl'] ?? null,
            ];
        } catch (\Throwable $ex) {
            // On any exception, log and leave invoice untouched so customer can retry.
            self::safeLogModuleCall('checkInvoiceStatus_exception', [
                'invoiceId' => $invoiceId,
                'url' => $url,
            ], [
                'error' => $ex->getMessage(),
            ], $ex->getTraceAsString());
            return ['exists' => false];
        }
    }

    public static function getGatewaySandboxAppId()
    {
        try {
            $value = Capsule::table('tblpaymentgateways')
                ->where('gateway', self::PAYMENTHOOD_GATEWAY)
                ->whereRaw('LOWER(setting) = ?', ['sandboxappid'])
                ->value('value');

            $value = is_string($value) ? trim($value) : $value;
            return $value !== '' ? $value : null;
        } catch (\Throwable $e) {
            self::safeLogModuleCall('getGatewaySandboxAppId_error', [], [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public static function getGatewayLiveAppId()
    {
        try {
            $value = Capsule::table('tblpaymentgateways')
                ->where('gateway', self::PAYMENTHOOD_GATEWAY)
                ->whereRaw('LOWER(setting) = ?', ['liveappid'])
                ->value('value');

            $value = is_string($value) ? trim($value) : $value;
            return $value !== '' ? $value : null;
        } catch (\Throwable $e) {
            self::safeLogModuleCall('getGatewayLiveAppId_error', [], [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    public static function getGatewayCredentials()
    {
        $useSandbox = self::isSandboxModeEnabled();
        $appIdSetting = $useSandbox ? 'SandboxAppId' : 'LiveAppId';
        $tokenSetting = $useSandbox ? 'SandboxAppToken' : 'LiveAppToken';

        // Fetch credentials as stored in tblpaymentgateways.
        $rows = Capsule::table('tblpaymentgateways')
            ->where('gateway', 'paymenthood')
            ->whereIn('setting', [$appIdSetting, $tokenSetting, 'webhookToken', 'projectId'])
            ->get()
            ->keyBy('setting');

        $appId = isset($rows[$appIdSetting]) ? $rows[$appIdSetting]->value : null;
        $token = isset($rows[$tokenSetting]) ? $rows[$tokenSetting]->value : null;
        $webhookToken = isset($rows['webhookToken']) ? $rows['webhookToken']->value : null;
        $projectId = isset($rows['projectId']) ? $rows['projectId']->value : null;
        return ['appId' => $appId, 'token' => $token, 'webhookToken' => $webhookToken, 'projectId' => $projectId, 'useSandbox' => $useSandbox];
    }

    public static function getSystemUrl()
    {
        $systemUrl = Capsule::table('tblconfiguration')
            ->where('setting', 'SystemURL')
            ->value('value');

        if ($systemUrl) {
            // Ensure it ends with a slash
            return rtrim($systemUrl, '/') . '/';
        }

        return null;
    }

    public static function paymenthood_ConsoleUrl(): string
    {
        return self::serviceUrl('PAYMENTHOOD_CONSOLE_URL');
    }

    // ── Refund two-factor authentication ────────────────────────────────
    //
    // The refund and mark-as-refund endpoints are 2FA-protected. A missing or
    // wrong code comes back as a typed exception envelope rather than a plain
    // HTTP status:
    //
    //   {"TypeName":"Invalid2FaException", "TypeFullName":"...", ...}
    //
    // That case is recoverable: prompt for a code and retry. Any other API
    // error goes through the ordinary refund failure path.

    const REFUND_2FA_INVALID_CODE = 'invalid_code';

    /** Session key holding a one-shot prompt flag for the admin UI. */
    const REFUND_2FA_SESSION_KEY = 'paymenthood_refund_2fa';

    /**
     * Classify a PaymentHood API response as a 2FA failure.
     *
     * @param  mixed $response Decoded array or raw response body.
     * @return string|null One of the REFUND_2FA_* constants, or null.
     */
    public static function detectTwoFactorError($response)
    {
        $typeNames = [];
        $raw = '';

        if (is_string($response)) {
            $raw = $response;
            $decoded = json_decode($response, true);
            if (is_array($decoded)) {
                $response = $decoded;
            }
        }

        if (is_array($response)) {
            foreach (['TypeName', 'TypeFullName', 'typeName', 'typeFullName'] as $key) {
                if (isset($response[$key]) && is_string($response[$key])) {
                    $typeNames[] = $response[$key];
                }
            }
            if ($raw === '') {
                $raw = (string) json_encode($response);
            }
        }

        // Prefer the typed field; fall back to the raw body so a wrapped or
        // re-serialised envelope is still recognised.
        $haystacks = $typeNames !== [] ? $typeNames : [$raw];

        foreach ($haystacks as $haystack) {
            if (stripos($haystack, 'Invalid2FaException') !== false) {
                return self::REFUND_2FA_INVALID_CODE;
            }
        }

        return null;
    }

    /**
     * Read the authenticator code the operator supplied on the refund form.
     *
     * The field is injected into WHMCS's own refund form by the admin hook, so
     * it arrives in the same POST that triggers paymenthood_refund().
     */
    public static function readRefundOtpCode(): string
    {
        $code = isset($_REQUEST['paymenthood_otpcode']) ? (string) $_REQUEST['paymenthood_otpcode'] : '';
        $code = preg_replace('/\D/', '', $code);

        // Authenticator codes are 6 digits; 8 covers backup/recovery formats.
        if ($code === '' || strlen($code) < 6 || strlen($code) > 8) {
            return '';
        }

        return $code;
    }

    /**
     * Record that the admin UI should prompt for a code on this page render.
     */
    /**
     * Make sure a session exists before touching $_SESSION.
     *
     * A gateway refund does not always run with a started session, and the
     * prompt is useless if the flag is silently dropped.
     */
    private static function ensureSession(): bool
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return true;
        }

        if (session_status() === PHP_SESSION_DISABLED || headers_sent()) {
            return false;
        }

        return @session_start();
    }

    /** Gateway-setting key used as the session-independent prompt store. */
    const REFUND_2FA_STORE_SETTING = 'refund2faPrompt';

    /** How long a stored prompt stays valid, in seconds. */
    const REFUND_2FA_TTL = 180;

    public static function flagRefund2fa(string $reason, int $invoiceId, string $message = ''): void
    {
        $flag = [
            'reason'    => $reason,
            'invoiceId' => $invoiceId,
            'message'   => $message,
            'at'        => time(),
        ];

        // Primary store is the gateway settings table, not the session. WHMCS
        // may run the refund over AJAX, in which case no admin page is rendered
        // during that request and a session flag would have to survive until
        // the next one — assuming a session exists at all. The DB store has
        // neither problem, and is already how app-inactive state is kept.
        $stored = false;
        try {
            self::saveGatewaySetting(self::REFUND_2FA_STORE_SETTING, json_encode($flag));
            // saveGatewaySetting handles its own errors and returns nothing, so
            // read back rather than assume the write landed. This log line is
            // the only way to tell a missing prompt from a failed store.
            $stored = (string) self::getGatewaySetting(self::REFUND_2FA_STORE_SETTING) !== '';
        } catch (\Throwable $e) {
            $stored = false;
        }

        // Session too, so a prompt in the same request is picked up without a
        // second DB read.
        if (self::ensureSession()) {
            $_SESSION[self::REFUND_2FA_SESSION_KEY] = $flag;
        }

        // Confirms the prompt was recorded, so a missing dialog can be traced
        // to the admin hook rather than to the refund call.
        self::safeLogModuleCall('refund_2fa_flag_set', [
            'reason'    => $reason,
            'invoiceId' => $invoiceId,
        ], [
            'storedInDb'      => $stored,
            'storedInSession' => session_status() === PHP_SESSION_ACTIVE,
        ]);
    }

    /**
     * Read and clear the prompt flag. One-shot: a reload must not re-prompt.
     */
    public static function consumeRefund2faFlag()
    {
        $flag = null;

        if (self::ensureSession() && !empty($_SESSION[self::REFUND_2FA_SESSION_KEY])) {
            $flag = $_SESSION[self::REFUND_2FA_SESSION_KEY];
            unset($_SESSION[self::REFUND_2FA_SESSION_KEY]);
        }

        if (!is_array($flag)) {
            $raw = self::getGatewaySetting(self::REFUND_2FA_STORE_SETTING);
            $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $flag = $decoded;
            }
        }

        // Always clear the stored copy, including a stale one, so the prompt
        // cannot reappear on later page loads.
        $stored = self::getGatewaySetting(self::REFUND_2FA_STORE_SETTING);
        if (is_string($stored) && $stored !== '') {
            try {
                self::saveGatewaySetting(self::REFUND_2FA_STORE_SETTING, '');
            } catch (\Throwable $e) {
                // Nothing useful to do; a stale prompt is not worth failing on.
            }
        }

        if (!is_array($flag)) {
            return null;
        }

        // Ignore anything older than the TTL: it belongs to a refund the
        // operator has long since navigated away from.
        $at = isset($flag['at']) ? (int) $flag['at'] : 0;
        if ($at > 0 && (time() - $at) > self::REFUND_2FA_TTL) {
            return null;
        }

        return $flag;
    }

    public static function paymenthood_getPaymentAppBaseUrl(): string
    {
        return self::serviceUrl('PAYMENTHOOD_CONSOLE_API_URL');
    }

    public static function paymenthood_getPaymentBaseUrl(): string
    {
        return self::serviceUrl('PAYMENTHOOD_API_URL');
    }

    private static function serviceUrl(string $constant): string
    {
        $defined = [];
        foreach (array_keys(self::SERVICE_URLS) as $name) {
            if (defined($name)) {
                $defined[$name] = constant($name);
            }
        }

        return self::serviceUrls($defined)[$constant];
    }

    /**
     * The addresses to call, given the constants configuration.php defines: production's, or all three of another
     * deployment's. A partial set throws, as it would send one deployment's keys to another; so does a plain-http
     * address, as the keys travel in a header.
     */
    public static function serviceUrls(array $defined): array
    {
        if ($defined === []) {
            return self::SERVICE_URLS;
        }

        $missing = array_values(array_diff(array_keys(self::SERVICE_URLS), array_keys($defined)));
        if ($missing !== []) {
            throw new \RuntimeException('PaymentHood: configuration.php defines ' . implode(', ', array_keys($defined))
                . ' but not ' . implode(', ', $missing) . '. Define all three PaymentHood addresses, or none.');
        }

        $urls = [];
        foreach (array_keys(self::SERVICE_URLS) as $name) {
            $url = $defined[$name];
            $parts = is_string($url) ? parse_url($url) : false;
            // A base address: the API's paths are added to it, so nothing may follow its path.
            if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === ''
                || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
                throw new \RuntimeException("PaymentHood: $name in configuration.php must be an https:// address with a host"
                    . ' and no user, query or fragment.');
            }
            $urls[$name] = rtrim($url, '/');
        }

        return $urls;
    }
}
