<?php
use WHMCS\Database\Capsule;

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

require_once __DIR__ . '/paymenthoodmerchantapi.php';
require_once __DIR__ . '/paymenthoodinvoice.php';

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

    /**
     * Why a store connected before 1.5.0 takes no payment: its key is a token of PaymentHood's earlier API, which
     * PaymentHood no longer takes.
     */
    const CONNECT_AGAIN = 'This WHMCS was connected to PaymentHood by a version of its module before 1.5.0, whose keys PaymentHood no longer takes: connect it again under Addons > PaymentHood Connection.';

    /**
     * The note of the order this module makes for an invoice paid without one (handleInvoice()), the invoice's id after
     * it. Such an order is no checkout's: it never makes its invoice a new order's (PaymentHoodInvoice).
     */
    const OWN_ORDER_NOTE = 'Linked to existing invoice #';

    /** The client-area pages, in WHMCS's root folder, where a customer pays: an invoice, a checkout, Add Funds, an upgrade. */
    private const CUSTOMER_PAYMENT_PAGES = ['viewinvoice.php', 'cart.php', 'clientarea.php', 'upgrade.php'];

    /**
     * PaymentHood's addresses, each under the configuration.php constant that replaces it: the merchant API, which every
     * call goes to, and the console, whose pages the admins are sent to. A test WHMCS defines both to use another
     * PaymentHood deployment; a store defines none.
     */
    private const SERVICE_URLS = [
        'PAYMENTHOOD_API_URL' => 'https://merchant-api.paymenthood.com',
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
     * The invoice's currency code: its client's currency, as WHMCS bills a client in one (an invoice has no currency of
     * its own), or the store's default currency for a client that names none (0 or null); null for no invoice id. An
     * invoice without its client, a currency that is not there, and a database error are let out as errors, to try again
     * once the data is right: never the default currency in place of the client's.
     */
    public static function getInvoiceCurrencyCode(int $invoiceId): ?string
    {
        if ($invoiceId <= 0) {
            return null;
        }

        $clientId = (int) Capsule::table('tblinvoices')->where('id', $invoiceId)->value('userid');
        $client = $clientId > 0 ? Capsule::table('tblclients')->where('id', $clientId)->first() : null;
        if ($client === null) {
            throw new \RuntimeException("Invoice #$invoiceId has no client in WHMCS, so its currency is not known.");
        }

        $currencyId = (int) ($client->currency ?? 0);
        $code = $currencyId > 0
            ? Capsule::table('tblcurrencies')->where('id', $currencyId)->value('code')
            : Capsule::table('tblcurrencies')->where('default', 1)->value('code');
        if (!is_string($code) || preg_match('/\A[A-Za-z]{3}\z/', trim($code)) !== 1) {
            throw new \RuntimeException($currencyId > 0
                ? "Currency #$currencyId of client #$clientId (invoice #$invoiceId) is not in WHMCS's currencies."
                : "WHMCS has no default currency for invoice #$invoiceId's client #$clientId.");
        }

        return strtoupper(trim($code));
    }

    /**
     * The currency the session's customer pays in, whose gateways the checkout lists: a signed-in client's own (an invoice
     * is in its client's currency), else the currency the visitor chose for the cart, else the store's default. Null where
     * none can be read: the checkout then lists every gateway, as a list of none would leave the customer no way to pay.
     */
    public static function sessionCurrencyCode(): ?string
    {
        $session = function (string $name): int {
            return isset($_SESSION[$name]) && is_numeric($_SESSION[$name]) ? (int) $_SESSION[$name] : 0;
        };

        try {
            $clientId = $session('uid');
            $currencyId = $clientId > 0
                ? (int) Capsule::table('tblclients')->where('id', $clientId)->value('currency')
                : $session('currency');
            $code = $currencyId > 0 ? Capsule::table('tblcurrencies')->where('id', $currencyId)->value('code') : null;
            if (!is_string($code) || trim($code) === '') {
                $code = Capsule::table('tblcurrencies')->where('default', 1)->value('code');
            }
        } catch (\Throwable $e) {
            return null;
        }

        return is_string($code) && preg_match('/\A[A-Za-z]{3}\z/', trim($code)) === 1 ? strtoupper(trim($code)) : null;
    }

    /** The customer's details: WHMCS's gateway params where it gave them, else the client's row (the cron has none). */
    private static function clientDetails(int $clientId, array $params): array
    {
        $client = $params['clientdetails'] ?? [];
        if (is_array($client) && !empty($client)) {
            return $client;
        }

        try {
            $row = Capsule::table('tblclients')->where('id', $clientId)->first();
            if ($row) {
                return [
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

        return [];
    }

    /**
     * What a payment of the invoice is for, as its order's description, which the payment page shows: the invoice's first
     * line that says something (its description, else its type), null where it has none or could not be read.
     */
    private static function orderDescription(int $invoiceId): ?string
    {
        try {
            $lines = Capsule::table('tblinvoiceitems')->where('invoiceid', $invoiceId)->orderBy('id', 'asc')->get();
        } catch (\Throwable $e) {
            return null;
        }

        foreach ($lines as $line) {
            $description = is_string($line->description ?? null) ? trim((string) $line->description) : '';
            if ($description === '' && (float) ($line->amount ?? 0) == 0.0) {
                continue;
            }

            $type = is_string($line->type ?? null) ? trim((string) $line->type) : '';
            return $description !== '' ? $description : ($type !== '' ? $type : 'Item');
        }

        return null;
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

    public static function getCustomerAppInactiveMessage(): string
    {
        return self::APP_INACTIVE_CUSTOMER_MESSAGE;
    }

    /** The console's page of the app's project billing, where an unpaid or ended project is paid again; null for no app. */
    public static function getManageProjectsUrl(?string $appId): ?string
    {
        $appId = is_string($appId) ? trim($appId) : '';
        return $appId === '' ? null : self::consoleAppUrl($appId, 'billing');
    }

    /** The console's page of the app's gateways (payment profiles). */
    public static function consoleGatewaysUrl(string $appId): string
    {
        return self::consoleAppUrl($appId, 'gateways');
    }

    /** The console's page of a payment: by its id, or the number PaymentHood's earlier API gave it. */
    public static function consolePaymentUrl(string $appId, string $paymentId): string
    {
        return self::consoleAppUrl($appId, 'payments/' . rawurlencode($paymentId));
    }

    /**
     * The console's page of an app's shop, where its keys are revoked and its events stopped; the console's apps, where
     * the merchant finds it, when the app or the shop is not known.
     */
    public static function consoleShopUrl(string $appId, string $shopId): string
    {
        return $appId !== '' && $shopId !== ''
            ? self::consoleAppUrl($appId, 'shops/' . rawurlencode($shopId))
            : rtrim(self::paymenthood_ConsoleUrl(), '/') . '/apps';
    }

    /** A page of an app in PaymentHood's console: {console}/apps/{appId}/{page}. */
    private static function consoleAppUrl(string $appId, string $page): string
    {
        return rtrim(self::paymenthood_ConsoleUrl(), '/') . '/apps/' . rawurlencode($appId) . '/' . $page;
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
     * earlierVersion: the connection was made by a version before 1.5.0, whose keys (tokens of PaymentHood's earlier API)
     * PaymentHood no longer takes, so it takes no payment until the store is connected again.
     *
     * @return array{connected: bool, earlierVersion: bool, projectId: string, projectName: string, liveAppId: string, sandboxAppId: string}
     */
    public static function getConnection(): array
    {
        $read = function (string $setting): string {
            $value = self::getGatewaySetting($setting);
            return is_string($value) ? trim($value) : '';
        };

        $connected = $read('activated') === '1';
        return [
            'connected' => $connected,
            'earlierVersion' => $connected
                && (!PaymentHoodMerchantApi::isKey($read('LiveAppToken')) || !PaymentHoodMerchantApi::isKey($read('SandboxAppToken'))),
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

    /** The app's activity as PaymentHood tells it now (GET /v1/apps/{appId}): marked or cleared; the state as it was otherwise. */
    public static function refreshAppInactiveState(): array
    {
        $state = self::getAppInactiveState();

        $credentials = self::getGatewayCredentials();
        $appId = isset($credentials['appId']) && is_string($credentials['appId']) ? trim($credentials['appId']) : '';
        $key = isset($credentials['token']) && is_string($credentials['token']) ? trim($credentials['token']) : '';
        if ($appId === '' || !PaymentHoodMerchantApi::isKey($key)) {
            return $state;
        }

        $reply = PaymentHoodMerchantApi::call('GET', $appId, $key, []);
        $app = is_array($reply['json']) ? $reply['json'] : [];
        $projectEndTime = isset($app['projectEndTime']) && is_string($app['projectEndTime']) ? trim($app['projectEndTime']) : '';

        // The answer names the app and the key's shop and scopes, no secret; only what is acted on is logged.
        self::safeLogModuleCall('refresh_app_inactive_state', ['appId' => $appId], [
            'httpCode' => $reply['status'],
            'isActive' => $app['isActive'] ?? null,
            'projectEndTime' => $projectEndTime !== '' ? $projectEndTime : null,
        ]);

        if ($reply['status'] !== 200 || !isset($app['isActive']) || !is_bool($app['isActive'])) {
            // An inactive app's refusal was marked by the call itself.
            return PaymentHoodMerchantApi::isAppInactive($reply) ? self::getAppInactiveState() : $state;
        }

        if ($app['isActive']) {
            self::clearAppInactiveState();
        } else {
            self::markAppInactive($appId, 'PaymentHood app is inactive.'
                . ($projectEndTime !== '' ? ' Project end time: ' . $projectEndTime : ''));
            self::forgetCheckoutOffers($appId);
        }

        return self::getAppInactiveState();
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
     * (webhookAuthorizationHeaderParameter, or authorizationHeaderParameter of an event subscription), its key (apiKey),
     * its webhook signing secret, and a connect's code (authorizationCode) and code verifier. Pure (no I/O), so it can be
     * tested outside WHMCS.
     *
     * Blank first, cut afterwards: a value that is cut in half no longer looks like the field this replaces.
     */
    public static function redactSecrets(string $text): string
    {
        $redacted = preg_replace(
            '/("(?:webhookAuthorizationHeaderParameter|authorizationHeaderParameter|authorizationCode|apiKey|webhookSigningSecret|codeVerifier)"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/i',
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
     * A payment of the invoice that WHMCS did not record as it is, and that the shop's admins are to check: captured, then
     * refunded, disputed, held for review or on hold before WHMCS recorded it. They hear of it in the activity log and by
     * email, as of a failed checkout (reportCheckoutFailure()); its caller tells them once per payment and what it shows,
     * by the invoice's note, which it writes only once this went through (PaymentHoodInvoice::tellOnce()).
     *
     * @param string $what The invoice's note of it, which says what became of the invoice.
     * @return bool Whether it went through; where it did not (logged), the caller tells them on a later read.
     */
    public static function reportPaymentToCheck(int $invoiceId, string $appId, string $paymentId, string $what): bool
    {
        // The period ends the number, as in a failed checkout's subject.
        $subject = "A PaymentHood payment of Invoice ID: {$invoiceId} needs a check.";

        try {
            // The email first: one that did not go through leaves no activity line, and both go on a later read.
            $link = self::consolePaymentUrl($appId, $paymentId);
            sendAdminNotification('system', $subject,
                '<p>' . htmlspecialchars($what) . '</p>'
                . '<p>Check the payment in PaymentHood\'s console: <a href="' . htmlspecialchars($link) . '">' . htmlspecialchars($paymentId)
                . '</a>.</p>');
            logActivity($subject);
            return true;
        } catch (\Throwable $e) {
            self::safeLogModuleCall('payment_check_report_failed', ['invoiceId' => $invoiceId, 'paymentId' => $paymentId],
                ['error' => $e->getMessage()]);
            return false;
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
        if ($marker !== '') {
            PaymentHoodInvoice::appendNote($invoiceId, $noteLine, $marker);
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

        // In the currency's decimals, one of its minor units of rounding allowed (a cent, a yen, a fils): rounded first, as
        // a one-cent difference computed in floats is 0.0100000000000051, not 0.01.
        $decimals = PaymentHoodCurrency::decimalsOf($paymentCurrency);
        $differs = function ($other) use ($amount, $decimals): bool {
            return round(abs($amount - self::toMoney($other)), $decimals) > round(10 ** -$decimals, $decimals);
        };
        if (isset($invoice['balance']) && $differs($invoice['balance'])) {
            $result['amountMismatch'] = true;
        }

        $captured = $payment['capturedAmount'] ?? null;
        if ($captured !== null && $differs($captured)) {
            $result['capturedMismatch'] = true;
        }

        return $result;
    }

    /**
     * True when WHMCS already has a transaction with this id for the PaymentHood gateway. A database error is let out:
     * read as "not recorded", it would record the payment twice.
     */
    public static function isTransactionRecorded(string $transactionId, string $gateway = self::PAYMENTHOOD_GATEWAY): bool
    {
        if ($transactionId === '' || $transactionId === 'N/A') {
            return false;
        }

        return Capsule::table('tblaccounts')
            ->where('transid', $transactionId)
            ->where('gateway', $gateway)
            ->exists();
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
                            'notes' => self::OWN_ORDER_NOTE . $invoiceId,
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
                return self::startCheckout($params, $invoiceId, $clientId, (string) $appId, (string) $token, $useSandbox);
            }

            // Initial render: show Pay button UI
            // If we reach here, it's NOT a checkout flow (those redirect above)
            self::safeLogModuleCall('handler_render_ui', [
                'invoiceId' => $invoiceId,
                'isInvoicePayment' => $isInvoicePayment
            ], []);

            return self::renderInvoiceUI((string) $invoiceId, $appId, $token, $useSandbox);

        } catch (\Throwable $ex) {
            // Its class and message: a trace holds the arguments of every call, a key among them.
            self::safeLogModuleCall('handler_invoice_exception', [
                'invoiceId' => $params['invoiceid'] ?? null,
                'clientId' => $params['clientdetails']['userid'] ?? null
            ], [
                'class' => get_class($ex),
                'error' => $ex->getMessage(),
            ]);
            $isSandbox = self::isSandboxModeEnabled();
            $sandboxNotice = $isSandbox ? self::renderTemplate('sandbox-notice') : '';

            self::reportCheckoutFailure($invoiceId, $ex->getMessage());

            if ($ex instanceof PaymentHoodAppInactiveException) {
                return $sandboxNotice . self::renderAppInactiveError($ex->getAppId() ?? (is_string($appId) ? $appId : null),
                    $ex->getMessage());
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

    /**
     * The payment start. PaymentHood takes one payment per invoice: the invoice's open payment is continued with a
     * new checkout session, one that ended is shown as ended, and a payment is made only where there is none.
     */
    private static function startCheckout(array $params, int $invoiceId, int $clientId, string $appId, string $key, bool $useSandbox): string
    {
        // A token of PaymentHood's earlier API makes no call: the customer is told the payment could not start, and the
        // admins why.
        if (!PaymentHoodMerchantApi::isKey($key)) {
            throw new \RuntimeException(self::CONNECT_AGAIN);
        }

        // A payment is made for an unpaid invoice alone, the Pay button's form too: checkInvoiceStatus() answers null for
        // any other invoice.
        $existing = $invoiceId > 0 ? self::checkInvoiceStatus((string) $invoiceId, $appId, $key) : null;
        if ($existing === null) {
            self::safeLogModuleCall('handler_payment_not_started', ['invoiceId' => $invoiceId], [
                '_result' => 'No PaymentHood payment is made for an invoice that is not unpaid.',
            ]);
            return ($useSandbox ? self::renderTemplate('sandbox-notice') : '') . self::renderTemplate('invoice-missing-redirect');
        }

        $currency = (string) ($params['currency'] ?? '');
        if (($existing['exists'] ?? false) === true) {
            if (empty($existing['isOpen'])) {
                return self::renderInvoiceUI((string) $invoiceId, $appId, $key, $useSandbox, $existing);
            }

            if (!self::isForInvoiceNow($existing, $params)) {
                return self::paymentOutdated($invoiceId, $existing, $params, $useSandbox);
            }

            return self::notOfferedPage($invoiceId, $appId, $key, $currency, $useSandbox)
                ?? self::openCheckout($invoiceId, $appId, $key, (string) $existing['paymentId'], $useSandbox, self::payerLanguage($params));
        }

        $notOffered = self::notOfferedPage($invoiceId, $appId, $key, $currency, $useSandbox);
        if ($notOffered !== null) {
            return $notOffered;
        }

        $request = self::paymentRequest($clientId, $invoiceId, $params['amount'] ?? 0, $currency, $params);
        $request['returnUrl'] = rtrim((string) self::getSystemUrl(), '/') . '/modules/gateways/callback/paymenthood.php?invoiceid=' . $invoiceId;
        $reply = PaymentHoodMerchantApi::call('POST', $appId, $key, ['payments'], [], $request);

        // Only the invoice's own payment, with its id, is opened to the customer.
        if (($reply['status'] === 201 || $reply['status'] === 200) && is_array($reply['json'])
            && PaymentHoodMerchantApi::view($reply['json'])['actionable'] && ($reply['json']['referenceId'] ?? null) === (string) $invoiceId) {
            $payment = PaymentHoodMerchantApi::view($reply['json']);
            self::safeLogModuleCall('handler_payment_created', [
                'invoiceId' => $invoiceId,
                'amount' => $request['amount'],
                '_note' => "PaymentHood payment made for invoice #$invoiceId (201), or the one made before with the same input (200).",
            ], [
                'httpCode' => $reply['status'],
                'paymentId' => $payment['paymentId'],
                'status' => $payment['status'],
            ]);

            if ($useSandbox && $invoiceId > 0) {
                self::appendInvoiceNoteIfMissing($invoiceId, '[PaymentHood Sandbox]', '[PaymentHood Sandbox] Sandbox Mode enabled for this payment.'
                    . ($currency !== '' ? ' Currency: ' . $currency . '.' : ''));
            }

            return $payment['isOpen']
                ? self::openCheckout($invoiceId, $appId, $key, $payment['paymentId'], $useSandbox, self::payerLanguage($params))
                : self::renderInvoiceUI((string) $invoiceId, $appId, $key, $useSandbox, self::paymentStatus($payment, $invoiceId));
        }

        if (PaymentHoodMerchantApi::isAppInactive($reply)) {
            throw new PaymentHoodAppInactiveException($appId);
        }

        $sandboxNotice = $useSandbox ? self::renderTemplate('sandbox-notice') : '';

        // The invoice has a payment made with other input: shown, and as ended where it is open for another amount than
        // the invoice's now.
        if ($reply['status'] === 409 && PaymentHoodMerchantApi::problem($reply)['code'] === 'referenceConflict') {
            $existing = self::checkInvoiceStatus((string) $invoiceId, $appId, $key);
            if (($existing['exists'] ?? false) === true) {
                return !empty($existing['isOpen']) && !self::isForInvoiceNow($existing, $params)
                    ? self::paymentOutdated($invoiceId, $existing, $params, $useSandbox)
                    : self::renderInvoiceUI((string) $invoiceId, $appId, $key, $useSandbox, $existing);
            }

            return $sandboxNotice . self::renderTemplate('error-general', [
                'errorMessage' => 'We could not load your payment just now. Please try again in a moment.',
            ]);
        }

        if (PaymentHoodMerchantApi::isCurrencyRefusal($reply)) {
            $manageUrl = self::consoleGatewaysUrl($appId);
            return $sandboxNotice . self::renderTemplate('error-currency', ['manageUrl' => $manageUrl]);
        }

        if ($reply['status'] === 201 || $reply['status'] === 200) {
            throw new \RuntimeException('PaymentHood answered the payment without its id, or with a payment of another reference: '
                . PaymentHoodMerchantApi::describe($reply));
        }

        throw new \RuntimeException('PaymentHood refused the payment: ' . PaymentHoodMerchantApi::describe($reply));
    }

    /**
     * The customer's language as a language tag (pt-BR), which PaymentHood's checkout link takes as `lang` and shows its
     * page in where it has it: the client area's language as the customer sees it now, else the client's own, else the
     * store's; null where WHMCS names none it has a locale for. A language is cosmetic: it never stops a payment.
     */
    private static function payerLanguage(array $params): ?string
    {
        try {
            $name = (string) (\WHMCS\Session::get('Language') ?? '');
            if ($name === '') {
                $name = (string) ($params['clientdetails']['language'] ?? '');
            }
            if ($name === '') {
                $name = (string) (\WHMCS\Config\Setting::getValue('Language') ?? '');
            }
            if ($name === '') {
                return null;
            }

            foreach (\WHMCS\Language\ClientLanguage::getLocales() as $locale) {
                if (strcasecmp((string) ($locale['language'] ?? ''), $name) === 0) {
                    $tag = str_replace('_', '-', (string) ($locale['locale'] ?? ''));
                    return preg_match('/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*\z/', $tag) === 1 ? $tag : null;
                }
            }
        } catch (\Throwable $e) {
            self::safeLogModuleCall('handler_language_unknown', [], ['_result' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Sends the customer to pay the payment: a checkout session's link, made now, as one lasts a day, in the customer's
     * language. The invoice is bound to the payment's app first, so the payment's event acts on it whichever mode an
     * earlier try was made in. No look goes with it: WHMCS has none a server can read, and the page follows the device.
     */
    private static function openCheckout(int $invoiceId, string $appId, string $key, string $paymentId, bool $useSandbox,
        ?string $language = null): string
    {
        if (!PaymentHoodInvoice::bindApp($invoiceId, $appId)) {
            return ($useSandbox ? self::renderTemplate('sandbox-notice') : '') . self::renderTemplate('error-general', [
                'errorMessage' => 'We could not start your payment just now. Please try again in a moment.',
            ]);
        }

        $reply = PaymentHoodMerchantApi::call('POST', $appId, $key, ['payments', $paymentId, 'checkout-sessions'], [], new \stdClass());
        $session = is_array($reply['json']) ? $reply['json'] : [];
        $url = isset($session['url']) && is_string($session['url']) ? $session['url'] : '';
        if ($reply['status'] === 201 && preg_match('~\Ahttps://~i', $url) === 1) {
            // The link is the payer's secret: the session is logged by its id.
            self::safeLogModuleCall('handler_checkout_session_created', [
                'invoiceId' => $invoiceId,
                'paymentId' => $paymentId,
            ], [
                'sessionId' => $session['sessionId'] ?? null,
                'expireTime' => $session['expireTime'] ?? null,
                '_result' => 'Customer redirected to PaymentHood. Waiting for payment completion or its event.',
            ]);

            return self::redirectPage($language === null ? $url
                : $url . (strpos($url, '?') === false ? '?' : '&') . 'lang=' . rawurlencode($language));
        }

        if (PaymentHoodMerchantApi::isAppInactive($reply)) {
            throw new PaymentHoodAppInactiveException($appId);
        }

        // Paid or ended since it was read: shown as it is now.
        if ($reply['status'] === 409 && PaymentHoodMerchantApi::problem($reply)['code'] === 'paymentNotOpen') {
            $existing = self::checkInvoiceStatus((string) $invoiceId, $appId, $key);
            if (($existing['exists'] ?? false) === true && empty($existing['isOpen'])) {
                return self::renderInvoiceUI((string) $invoiceId, $appId, $key, $useSandbox, $existing);
            }
        }

        throw new \RuntimeException('PaymentHood could not open the checkout: ' . PaymentHoodMerchantApi::describe($reply));
    }

    /**
     * What PaymentHood's checkout page offers a payer in a currency (checkoutOffer()): a way to pay through a gateway of the
     * app that takes it; none (or the store holds no key); none as the app takes no payments (its project unpaid or closed);
     * or not known, as the app's gateways could not be read.
     */
    const OFFERED = 'offered';
    const NOT_OFFERED = 'notOffered';
    const OFFER_APP_INACTIVE = 'appInactive';
    const OFFER_UNKNOWN = 'unknown';

    /**
     * How long an offer is kept for every visitor, in seconds, and one not known; and the gateway setting that keeps them,
     * by app and currency.
     */
    const CHECKOUT_OFFER_SECONDS = 300;
    const CHECKOUT_OFFER_FAILED_SECONDS = 60;
    const CHECKOUT_OFFER_SETTING = 'checkoutOffers';

    /**
     * What PaymentHood's checkout page offers a payer in the currency (any currency where none is named): one of OFFERED,
     * NOT_OFFERED, OFFER_APP_INACTIVE and OFFER_UNKNOWN, from the app's gateways (PaymentHoodMerchantApi::checkoutWays(),
     * a read of 5 seconds at most). Kept for every visitor in a gateway setting, by app and currency, for
     * CHECKOUT_OFFER_SECONDS (one not known for CHECKOUT_OFFER_FAILED_SECONDS), so the cart and the invoices ask PaymentHood
     * once in a while, not at each view; dropped where a read finds the app taking no payments (forgetCheckoutOffers()),
     * and at a connect, as the keys it replaces read them.
     *
     * @return array{offer: string, reason: string} reason: why an offer is not known, PaymentHood's answer as describe()
     *     writes it; '' for any other offer.
     */
    public static function checkoutOffer(string $appId, string $key, ?string $currency): array
    {
        if (trim($appId) === '' || !PaymentHoodMerchantApi::isKey($key)) {
            return ['offer' => self::NOT_OFFERED, 'reason' => ''];
        }

        $name = $appId . '|' . ($currency ?? '');
        $kept = self::keptOffers();
        if (isset($kept[$name])) {
            return ['offer' => $kept[$name]['offer'], 'reason' => (string) ($kept[$name]['reason'] ?? '')];
        }

        $ways = PaymentHoodMerchantApi::checkoutWays($appId, $key, $currency);
        if ($ways['offered'] !== null) {
            $found = ['offer' => $ways['offered'] ? self::OFFERED : self::NOT_OFFERED, 'reason' => ''];
        } elseif (PaymentHoodMerchantApi::isAppInactive($ways['reply'])) {
            // The refusal marked the app inactive, as a payment start's does (PaymentHoodMerchantApi::call()).
            $found = ['offer' => self::OFFER_APP_INACTIVE, 'reason' => ''];
        } else {
            $found = ['offer' => self::OFFER_UNKNOWN, 'reason' => substr(PaymentHoodMerchantApi::describe($ways['reply']), 0, 500)];
        }

        // Read again just before it is written, so what another request kept meanwhile stays; what is past its time goes.
        $kept = self::keptOffers();
        $kept[$name] = $found + ['at' => time()];
        self::saveGatewaySetting(self::CHECKOUT_OFFER_SETTING, (string) json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $found;
    }

    /**
     * Drops the offers kept of an app (checkoutOffer()) in every currency: none stands once a read finds the app taking no
     * payments. A connect drops them all, with the keys it replaces.
     */
    public static function forgetCheckoutOffers(string $appId): void
    {
        $kept = json_decode((string) self::getGatewaySetting(self::CHECKOUT_OFFER_SETTING), true);
        if (!is_array($kept) || $kept === []) {
            return;
        }

        $prefix = $appId . '|';
        $left = array_filter($kept, function ($name) use ($prefix): bool {
            return strncmp((string) $name, $prefix, strlen($prefix)) !== 0;
        }, ARRAY_FILTER_USE_KEY);
        if (count($left) !== count($kept)) {
            self::saveGatewaySetting(self::CHECKOUT_OFFER_SETTING,
                $left === [] ? '' : (string) json_encode($left, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    }

    /** The offers kept that are still within their time, by app and currency: each {offer, reason, at}. */
    private static function keptOffers(): array
    {
        $kept = json_decode((string) self::getGatewaySetting(self::CHECKOUT_OFFER_SETTING), true);
        $now = time();

        return array_filter(is_array($kept) ? $kept : [], function ($entry) use ($now): bool {
            $offer = is_array($entry) ? ($entry['offer'] ?? null) : null;
            $at = is_array($entry) && is_int($entry['at'] ?? null) ? $entry['at'] : null;
            return in_array($offer, [self::OFFERED, self::NOT_OFFERED, self::OFFER_APP_INACTIVE, self::OFFER_UNKNOWN], true)
                && $at !== null && $now - $at >= 0
                && $now - $at < ($offer === self::OFFER_UNKNOWN ? self::CHECKOUT_OFFER_FAILED_SECONDS : self::CHECKOUT_OFFER_SECONDS);
        });
    }

    /**
     * The page of an invoice PaymentHood's checkout page can't take now (checkoutOffer()), null where it offers a way to
     * pay: the currency notice, with the app's gateways in the console, where no gateway of the app offers one in its
     * currency, as a payer sent there would find none; the inactive app's notice, as a payment start shows it; and a short
     * notice that paying is not available just now where the gateways could not be read. No payment is started, and the
     * admins hear of an app that takes no payments, and why the gateways could not be read.
     */
    private static function notOfferedPage(int $invoiceId, string $appId, string $key, string $currency, bool $useSandbox): ?string
    {
        $currency = strtoupper(trim($currency));
        $found = self::checkoutOffer($appId, $key, $currency !== '' ? $currency : null);
        if ($found['offer'] === self::OFFERED) {
            return null;
        }

        $results = [
            self::NOT_OFFERED => 'No gateway of the app that takes the currency has a way to pay on PaymentHood\'s checkout page.',
            self::OFFER_APP_INACTIVE => 'The app takes no payments: its project is unpaid or closed.',
            self::OFFER_UNKNOWN => 'The app\'s gateways could not be read: whether PaymentHood\'s checkout page offers a way to pay is not known.',
        ];
        self::safeLogModuleCall('handler_checkout_not_offered', ['invoiceId' => $invoiceId, 'appId' => $appId, 'currency' => $currency], [
            'offer' => $found['offer'],
            'reason' => $found['reason'] !== '' ? $found['reason'] : null,
            '_result' => $results[$found['offer']] . ' No payment is started.',
        ]);

        $sandboxNotice = $useSandbox ? self::renderTemplate('sandbox-notice') : '';
        if ($found['offer'] === self::OFFER_APP_INACTIVE) {
            self::reportCheckoutFailure($invoiceId, 'PaymentHood app is inactive.');
            return $sandboxNotice . self::renderAppInactiveError($appId);
        }

        if ($found['offer'] === self::OFFER_UNKNOWN) {
            self::reportCheckoutFailure($invoiceId, 'The app\'s payment gateways could not be read, so the customer was told paying is '
                . 'temporarily unavailable: ' . $found['reason']);

            return $sandboxNotice . self::renderTemplate('error-general', [
                'errorMessage' => 'This payment method is temporarily unavailable. Please try again in a few minutes.',
            ]);
        }

        return $sandboxNotice . self::renderTemplate('error-currency', ['manageUrl' => self::consoleGatewaysUrl($appId)]);
    }

    /** The invoice's currency code, '' where it can't be read (getInvoiceCurrencyCode() refuses). */
    private static function invoiceCurrencyOrNone(int $invoiceId): string
    {
        try {
            return (string) self::getInvoiceCurrencyCode($invoiceId);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Whether an open payment asks what the invoice asks now: the amount due and the currency WHMCS gives the payment page,
     * which a new payment would be made for. One made before the invoice changed is never paid as it was.
     */
    private static function isForInvoiceNow(array $existing, array $params): bool
    {
        $currency = strtoupper(trim((string) ($params['currency'] ?? '')));
        return $currency !== '' && strtoupper(trim((string) ($existing['currency'] ?? ''))) === $currency
            && is_numeric($params['amount'] ?? null)
            && PaymentHoodMerchantApi::isSameAmount($params['amount'], $existing['amount'] ?? null, $currency);
    }

    /**
     * An open payment of an invoice that changed since it was made: PaymentHood takes one payment per invoice, so the
     * invoice is shown as one that can no longer be paid online, and the shop's admins hear of it.
     */
    private static function paymentOutdated(int $invoiceId, array $existing, array $params, bool $useSandbox): string
    {
        self::reportCheckoutFailure($invoiceId, "This invoice's PaymentHood payment " . $existing['paymentId'] . ' is for '
            . $existing['amount'] . ' ' . $existing['currency'] . ', but the invoice now asks for ' . ($params['amount'] ?? '?') . ' '
            . ($params['currency'] ?? '?') . '. PaymentHood takes one payment per invoice: settle the invoice another way.');

        return ($useSandbox ? self::renderTemplate('sandbox-notice') : '') . self::renderTemplate('invoice-payment-ended');
    }

    /** A payment of an invoice, as both the checkout and a renewal send it. */
    private static function paymentRequest(int $clientId, int $invoiceId, $amount, string $currency, array $params): array
    {
        $client = self::clientDetails($clientId, $params);
        $customer = ['customerId' => (string) $clientId];
        $names = ['givenName' => ['firstname', 'firstName'], 'familyName' => ['lastname', 'lastName'], 'email' => ['email']];
        foreach ($names as $field => $whmcsFields) {
            foreach ($whmcsFields as $whmcsField) {
                $value = $client[$whmcsField] ?? null;
                if (is_string($value) && trim($value) !== '') {
                    $customer[$field] = trim($value);
                    break;
                }
            }
        }

        $telephone = PaymentHoodMerchantApi::telephone($client);
        if ($telephone !== null) {
            $customer['telephone'] = $telephone;
        }

        $order = ['id' => (string) $invoiceId];
        $description = self::orderDescription($invoiceId);
        if ($description !== null) {
            $order['description'] = $description;
        }

        return [
            'referenceId' => (string) $invoiceId,
            'amount' => ['value' => PaymentHoodMerchantApi::money($amount, $currency), 'currency' => strtoupper(trim($currency))],
            'captureMode' => 'automatic',
            'customer' => $customer,
            'order' => $order,
        ];
    }

    /**
     * checkInvoiceStatus()'s answer for a payment of the invoice. An open one takes a new checkout session; one without its
     * id, or in a status this plugin does not know, is not open. standing is PaymentHoodInvoice::standing()'s; isReversed
     * a captured payment whose money went back (refunded in full, a dispute lost).
     */
    private static function paymentStatus(array $payment, int $invoiceId): array
    {
        return [
            'exists' => true,
            'paymentId' => $payment['paymentId'] !== '' ? $payment['paymentId'] : 'N/A',
            'status' => $payment['state'],
            'amount' => $payment['amount'],
            'currency' => $payment['currency'],
            'isOpen' => $payment['actionable'] && $payment['isOpen'],
            'isReversed' => !empty($payment['isReversed']),
            'isLostToDispute' => !empty($payment['isReversed']) && ($payment['dispute'] ?? null) === 'lost',
            'standing' => PaymentHoodInvoice::standing($invoiceId, $payment),
        ];
    }

    /**
     * The invoice page's PaymentHood part where no checkout is opened now: the Pay button for an invoice with no payment,
     * or with one nobody paid yet (pressing it opens a new checkout session of that payment, startCheckout(), and
     * showing the page makes none); the end of paying online where its payment failed, or its money went back; that the
     * payment is with the shop to check where it is captured, not recorded and held (PaymentHoodInvoice::standing()); and
     * for any other payment (paid, on its way) that it is not paid here again.
     *
     * @param array|null $paymentStatus checkInvoiceStatus()'s answer when the caller has it already; asked for otherwise.
     */
    public static function renderInvoiceUI($invoiceId, $appId, $key, bool $useSandbox = false, ?array $paymentStatus = null): string
    {
        $sandboxNotice = $useSandbox ? self::renderTemplate('sandbox-notice') : '';

        // A store not connected, or connected before 1.5.0, takes no payment: no Pay button that could only fail, and the
        // shop's admins hear why.
        if (!PaymentHoodMerchantApi::isKey($key)) {
            self::reportCheckoutFailure((int) $invoiceId, is_string($key) && trim($key) !== '' ? self::CONNECT_AGAIN
                : 'This WHMCS is not connected to PaymentHood: connect it under Addons > PaymentHood Connection.');

            return $sandboxNotice . self::renderTemplate('invoice-missing-redirect');
        }

        $paymentStatus = $paymentStatus ?? self::checkInvoiceStatus((string) $invoiceId, (string) $appId, (string) $key);
        $exists = ($paymentStatus['exists'] ?? false) === true;

        // PaymentHood takes one payment per invoice, and this one's failed or expired, or its money went back (refunded in
        // full, a dispute lost): the invoice can't be paid online any more, so the customer is told to pay another way and
        // the shop's admins hear of it.
        // A dispute lost has its own notice (PaymentHoodInvoice::tellOnce()): the admins hear of it once.
        $isReversed = !empty($paymentStatus['isReversed']);
        if ($exists && (($paymentStatus['status'] ?? '') === 'Failed' || $isReversed)) {
            if (empty($paymentStatus['isLostToDispute'])) {
                self::reportCheckoutFailure((int) $invoiceId, "This invoice's PaymentHood payment " . ($paymentStatus['paymentId'] ?? '')
                    . ($isReversed ? ' did not go through (its money went back)' : ' ended as Failed') . ', and PaymentHood takes one payment per invoice.');
            }

            return $sandboxNotice . self::renderTemplate('invoice-payment-ended');
        }

        self::safeLogModuleCall('handler_render_invoice_ui', [
            'invoiceId' => $invoiceId,
        ], [
            'paymentExists' => $exists,
            'isOpen' => !empty($paymentStatus['isOpen']),
            'standing' => $paymentStatus['standing'] ?? null,
        ]);

        // Captured, and held back from the invoice for the shop to check (refunded in part, disputed, held for review): the
        // customer is told so, and pays it no other way meanwhile (the payment profiles hook hides the others).
        if ($exists && ($paymentStatus['standing'] ?? '') === 'held') {
            return $sandboxNotice . self::renderTemplate('invoice-payment-held');
        }

        if ($exists && empty($paymentStatus['isOpen'])) {
            return $sandboxNotice . self::renderTemplate('invoice-missing-redirect');
        }

        $currency = $exists ? (string) ($paymentStatus['currency'] ?? '') : self::invoiceCurrencyOrNone((int) $invoiceId);
        $notOffered = self::notOfferedPage((int) $invoiceId, (string) $appId, (string) $key, $currency, $useSandbox);
        if ($notOffered !== null) {
            return $notOffered;
        }

        self::safeLogModuleCall('handler_pay_button_rendered', [
            'invoiceId' => $invoiceId
        ], []);

        return $sandboxNotice . self::renderTemplate('invoice-pay-form', [
            'formAction' => self::getSystemUrl() . 'viewinvoice.php?id=' . $invoiceId,
            'invoiceId' => (string) $invoiceId,
            'gateway' => self::PAYMENTHOOD_GATEWAY,
        ]);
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
            self::retryRenewals();

            // Get RENEWAL invoices ONLY for recurring/subscription products that use paymentHood
            // Initial purchases are paid manually via hosted payment page
            // Auto-payment is only for renewals (when duedate = nextduedate)
            $invoices = self::$dueRenewals !== null ? call_user_func(self::$dueRenewals) : Capsule::table('tblinvoices as i')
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
                    self::renewInvoice((string) $clientId, (string) $invoiceId);
                } catch (\Exception $ex) {
                    // Positional, not named, arguments: PHP 7.4 has none. A PDO error's code is a string, which \Exception refuses.
                    throw new \Exception(
                        "Error processing auto-payment for Invoice #{$invoiceId}: " . $ex->getMessage(),
                        (int) $ex->getCode(),
                        $ex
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

    /**
     * How long after its last change a renewal's payment that is not paid is applied by the cron: while its events could
     * still be on their way (PaymentHood retries a live app's event for 10 days), and a day more.
     */
    const RENEWAL_APPLY_SECONDS = 950400;

    /**
     * The gateway setting of the payments whose application did not go through, by the cron or the client area: invoice id
     * => appId, since, and expired where it was left to an admin (retryRenewals()).
     */
    const RENEWAL_RETRY_SETTING = 'renewalRetries';

    /**
     * @var callable|null Replaces the cron's query of the renewals due in the plain-PHP checks, whose stand-in database has
     *                    no join: function (): iterable of rows (invoiceId, userid, total, duedate, billingcycle, nextduedate).
     */
    public static $dueRenewals = null;

    /** How long the cron applies such a renewal again: as long as PaymentHood sends a live app's event. */
    const RENEWAL_RETRY_SECONDS = 864000;

    /**
     * One renewal invoice of the cron: charged where it has no payment yet (createAutoPayment()), and the payment its
     * pre-check read applied as its event applies it (settlePaidRenewal()), so a renewal whose events were all missed is
     * recorded, failed or held for the shop's check all the same. A paid one is applied whatever its age; any other only
     * while its events could still be on their way (RENEWAL_APPLY_SECONDS): the cron takes every unpaid renewal of any
     * age, and its first run after an update would otherwise work off their old payments at once, mailing their customers
     * and the admins.
     */
    private static function renewInvoice(string $clientId, string $invoiceId): array
    {
        $result = self::createAutoPayment($clientId, $invoiceId);
        // The payment read is logged by its id and state, as the module log keeps no payment whole.
        self::safeLogModuleCall('processUnpaidInvoices-createAutoPayment', 'result', array_diff_key($result, ['payment' => true])
            + (isset($result['payment']['state']) ? ['paymentState' => $result['payment']['state']] : []));

        // One whose application was left to an admin (retryRenewals()) is never applied by the cron again.
        $payment = $result['payment'] ?? null;
        if (is_array($payment) && (($payment['state'] ?? '') === 'Captured' || self::isRecentlyChanged($payment))
            && empty(self::renewalRetries()[(string) (int) $invoiceId]['expired'])) {
            self::settlePaidRenewal((int) $invoiceId, $result);
        }

        return $result;
    }

    /** Whether a payment changed within RENEWAL_APPLY_SECONDS, by its updateTime; one that tells none did not. */
    private static function isRecentlyChanged(array $payment): bool
    {
        $changed = PaymentHoodMerchantApi::utcTime($payment['raw']['updateTime'] ?? null);
        return $changed !== null && time() - $changed <= self::RENEWAL_APPLY_SECONDS;
    }

    /**
     * A renewal's payment the pre-check read, applied as its event applies it (PaymentHoodInvoice::apply(), which reads it
     * again under the invoice's lock): a paid one recorded (its payment's id the transaction, its captured amount and its
     * fee), a failed one or one whose money went back noted and its customer mailed once, one held for the shop's check
     * noted and its admins told once. One whose application did not go through is applied again at the cron's next runs
     * (rememberRenewal()).
     */
    private static function settlePaidRenewal(int $invoiceId, array $result): void
    {
        $payment = $result['payment'] ?? null;
        $appId = (string) ($result['appId'] ?? '');
        $settled = is_array($payment)
            ? PaymentHoodInvoice::apply($invoiceId, $appId, $payment, PaymentHoodInvoice::SOURCE_CRON)
            : ['processed' => false, 'outcome' => PaymentHoodInvoice::OUTCOME_PENDING];

        self::safeLogModuleCall('processUnpaidInvoices - renewal payment applied', [
            'invoiceId' => $invoiceId,
            'transactionId' => $result['paymentId'] ?? null,
            'paymentState' => $payment['state'] ?? null,
        ], $settled);
        self::rememberRenewal($invoiceId, $appId, !$settled['processed']);
    }

    /**
     * A payment the client area applied whose application did not go through (its order not accepted, say), left to the
     * cron's next runs as a renewal's is (rememberRenewal()): the client area may not be seen again, and the invoice may
     * have left the cron's unpaid scan.
     */
    public static function retryLater(int $invoiceId, string $appId): void
    {
        self::rememberRenewal($invoiceId, $appId, true);
    }

    /**
     * Keeps a payment whose application did not go through for the cron's next runs (retryRenewals()), or lets it go once
     * it did. One that is still unpaid is found by the cron's scan again; one that left it (its capture recorded, and an
     * order WHMCS did not accept) would never be. One left to an admin stays so: it is never tried again, nor for a fresh
     * period.
     */
    private static function rememberRenewal(int $invoiceId, string $appId, bool $isPending): void
    {
        $retries = self::renewalRetries();
        $key = (string) $invoiceId;
        if ($isPending === isset($retries[$key]) || !empty($retries[$key]['expired'])) {
            return;
        }

        if ($isPending) {
            $retries[$key] = ['appId' => $appId, 'since' => time()];
        } else {
            unset($retries[$key]);
        }

        self::saveGatewaySetting(self::RENEWAL_RETRY_SETTING, (string) json_encode((object) $retries));
    }

    /** Marks a payment's retry left to an admin (retryRenewals()), the setting read again so this run's other changes stay. */
    private static function expireRenewal(int $invoiceId): void
    {
        $retries = self::renewalRetries();
        $key = (string) $invoiceId;
        if (isset($retries[$key]) && empty($retries[$key]['expired'])) {
            $retries[$key]['expired'] = time();
            self::saveGatewaySetting(self::RENEWAL_RETRY_SETTING, (string) json_encode((object) $retries));
        }
    }

    /** @return array<string, array{appId: string, since: int, expired?: int}> */
    private static function renewalRetries(): array
    {
        $retries = json_decode((string) self::getGatewaySetting(self::RENEWAL_RETRY_SETTING), true);
        return is_array($retries) ? $retries : [];
    }

    /**
     * The payments whose application did not go through, applied again, the invoice's payment read by its reference in the
     * app it was applied in, whatever the invoice's status now (an application is the same however often it runs), and let
     * go once it went through. Its deadline is checked first: one that did not go through for RENEWAL_RETRY_SECONDS is left
     * to an admin, logged once, and marked so: neither this worker nor the cron's scan applies that invoice again, in this
     * run or a later one (renewInvoice()). One of the other mode's app (the shop switched since) is not applied, as a
     * sandbox payment never settles a live store's invoice; it waits, or meets its deadline.
     */
    private static function retryRenewals(): void
    {
        $retries = self::renewalRetries();
        if ($retries === []) {
            return;
        }

        $currentAppId = trim((string) (self::getGatewayCredentials()['appId'] ?? ''));
        foreach ($retries as $key => $retry) {
            $invoiceId = (int) $key;
            $appId = is_string($retry['appId'] ?? null) ? $retry['appId'] : '';
            if (!empty($retry['expired'])) {
                continue;
            }

            if (time() - (int) ($retry['since'] ?? 0) > self::RENEWAL_RETRY_SECONDS) {
                self::safeLogModuleCall('processUnpaidInvoices - renewal not settled', ['invoiceId' => $invoiceId, 'appId' => $appId], [
                    '_note' => "ATTENTION: PaymentHood's payment of invoice #$invoiceId was applied, and a step of it (an order WHMCS did not accept, say) did not go through for 10 days: finish it by hand. The cron applies the invoice no more.",
                ]);
                self::expireRenewal($invoiceId);
                continue;
            }

            if ($appId === '' || $appId !== $currentAppId) {
                continue;
            }

            $found = PaymentHoodMerchantApi::findPayment($appId, PaymentHoodMerchantApi::appKey($appId), (string) $invoiceId);
            if ($found['payment'] !== null) {
                $applied = PaymentHoodInvoice::apply($invoiceId, $appId, PaymentHoodMerchantApi::view($found['payment']), PaymentHoodInvoice::SOURCE_CRON);
                self::rememberRenewal($invoiceId, $appId, !$applied['processed']);
            }
        }
    }

    private static function createAutoPayment(string $clientId, string $invoiceId)
    {
        try {
            $credentials = self::getGatewayCredentials();

            // What is left to pay, never the total: a renewal paid in part (credit, another payment) is charged its balance.
            $invoice = localAPI('GetInvoice', ['invoiceid' => (int) $invoiceId]);
            $invoice = is_array($invoice) && ($invoice['result'] ?? '') === 'success' ? $invoice : [];
            $balance = $invoice['balance'] ?? null;
            if (!is_numeric($balance)) {
                return ['status' => 'error', 'rawdata' => "Auto-payment skipped: WHMCS did not answer invoice #{$invoiceId}'s balance."];
            }

            // Read now, not when the batch was selected: an invoice paid, moved to another gateway or given to another
            // client meanwhile is not charged.
            if (($invoice['status'] ?? '') !== 'Unpaid' || strtolower(trim((string) ($invoice['paymentmethod'] ?? ''))) !== self::PAYMENTHOOD_GATEWAY
                || (int) ($invoice['userid'] ?? 0) !== (int) $clientId) {
                self::safeLogModuleCall('createAutoPayment - not eligible', ['invoiceId' => $invoiceId, 'clientId' => $clientId], [
                    'status' => $invoice['status'] ?? null,
                    'paymentmethod' => $invoice['paymentmethod'] ?? null,
                    'userid' => $invoice['userid'] ?? null,
                    '_result' => 'Not charged: the invoice is no longer an unpaid PaymentHood invoice of this client.',
                ]);
                return ['status' => 'error', 'rawdata' => "Auto-payment skipped: invoice #{$invoiceId} is no longer an unpaid PaymentHood invoice of client #{$clientId}."];
            }

            if ((float) $balance < 0.01) {
                return ['status' => 'error', 'rawdata' => "Auto-payment skipped: invoice #{$invoiceId} has nothing left to pay."];
            }

            return self::chargeRenewal((string) $credentials['appId'], (string) $credentials['token'], (int) $clientId,
                (int) $invoiceId, $balance, self::getInvoiceCurrencyCode((int) $invoiceId));
        } catch (\Throwable $ex) {
            self::safeLogModuleCall('handler_exception', ['invoiceId' => $invoiceId], ['class' => get_class($ex), 'error' => $ex->getMessage()]);
            return [
                'status' => 'error',
                'rawdata' => $ex->getMessage(),
            ];
        }
    }

    /**
     * A renewal: the invoice's payment looked up by its reference first, then a charge of the customer's default saved
     * method, which PaymentHood makes within the call. The payment's event records it in WHMCS; a renewal sent again with
     * its reference is answered, never charged twice.
     */
    private static function chargeRenewal(string $appId, string $key, int $clientId, int $invoiceId, $amount, ?string $currency): array
    {
        if (!PaymentHoodMerchantApi::isKey($key)) {
            return ['status' => 'error', 'rawdata' => "Auto-payment skipped for invoice #{$invoiceId}: " . self::CONNECT_AGAIN];
        }

        // A payment that could not be read is unknown, never none: nothing is charged then.
        $found = PaymentHoodMerchantApi::findPayment($appId, $key, (string) $invoiceId);
        if (!$found['known']) {
            return [
                'status' => 'error',
                'rawdata' => "Auto-payment skipped: invoice #{$invoiceId}'s payment could not be read: " . PaymentHoodMerchantApi::describe($found['reply']),
            ];
        }

        if ($found['payment'] !== null) {
            return self::renewalOfPayment($appId, $invoiceId, $found['payment']);
        }

        if ($currency === null || $currency === '') {
            return ['status' => 'error', 'rawdata' => "Auto-payment skipped: invoice #{$invoiceId} has no currency code."];
        }

        // The invoice is bound to this app before it is charged: the charge's event, which may come before its answer,
        // acts on it whichever mode an earlier try was made in.
        if (!PaymentHoodInvoice::bindApp($invoiceId, $appId)) {
            return ['status' => 'error', 'rawdata' => "Auto-payment skipped: invoice #{$invoiceId} could not be bound to its app now."];
        }

        $request = self::paymentRequest($clientId, $invoiceId, $amount, $currency, []);
        $request['savedPaymentMethod'] = new \stdClass();
        $reply = PaymentHoodMerchantApi::call('POST', $appId, $key, ['payments'], [], $request, PaymentHoodMerchantApi::CHARGE_TIMEOUT);
        if (($reply['status'] === 201 || $reply['status'] === 200) && is_array($reply['json'])) {
            $payment = PaymentHoodMerchantApi::view($reply['json']);
            self::safeLogModuleCall('createAutoPayment - charged', ['invoiceId' => $invoiceId], [
                'httpCode' => $reply['status'],
                'paymentId' => $payment['paymentId'],
                'status' => $payment['status'],
                'failureReason' => $reply['json']['failureReason'] ?? null,
            ]);

            // An answer without the invoice's payment tells nothing of the charge: the next run reads it by its reference.
            if (!$payment['actionable'] || ($reply['json']['referenceId'] ?? null) !== (string) $invoiceId) {
                return ['status' => 'error', 'rawdata' => "Auto-payment of invoice #{$invoiceId}: PaymentHood answered without the invoice's payment."];
            }

            return $payment['state'] === 'Failed'
                ? ['status' => 'error', 'rawdata' => "Auto-payment failed for invoice #{$invoiceId}: " . ($reply['json']['failureReason'] ?? $payment['stateLabel'])]
                : ['status' => 'success', 'paymentId' => $payment['paymentId']];
        }

        // Another payment took the invoice's reference meanwhile (the customer's checkout): it is read, and taken as the
        // pre-check takes one.
        if ($reply['status'] === 409 && PaymentHoodMerchantApi::problem($reply)['code'] === 'referenceConflict') {
            $winner = PaymentHoodMerchantApi::findPayment($appId, $key, (string) $invoiceId);
            if ($winner['payment'] !== null) {
                return self::renewalOfPayment($appId, $invoiceId, $winner['payment']);
            }
        }

        return ['status' => 'error', 'rawdata' => "Auto-payment failed for invoice #{$invoiceId}: " . PaymentHoodMerchantApi::describe($reply)];
    }

    /**
     * What the renewal does with the payment its invoice has already: one ended, or a checkout's that nobody paid, is not
     * charged again, and one on its way waits. The cron applies each as its event would (its 'payment', which
     * renewInvoice() applies): one paid is recorded, one failed or whose money went back noted, one held told to the
     * shop's admins, as its events may all have been missed.
     */
    private static function renewalOfPayment(string $appId, int $invoiceId, array $found): array
    {
        $payment = PaymentHoodMerchantApi::view($found);
        self::safeLogModuleCall('createAutoPayment - pre-check found existing payment', [
            'invoiceId' => $invoiceId,
            'paymentId' => $payment['paymentId'],
            'status' => $payment['status'],
        ]);

        if (!$payment['actionable']) {
            return ['status' => 'error', 'rawdata' => "Auto-payment skipped: invoice #{$invoiceId}'s payment is in a state this plugin does not act on."];
        }

        $read = ['paymentId' => $payment['paymentId'], 'appId' => $appId, 'payment' => $payment];
        if ($payment['state'] === 'Captured') {
            return ['status' => 'paid'] + $read;
        }

        if ($payment['state'] === 'Failed' || $payment['state'] === 'Refunded') {
            return [
                'status' => 'error',
                'rawdata' => "Auto-payment skipped: invoice #{$invoiceId}'s payment is {$payment['stateLabel']}, and PaymentHood takes one payment per invoice.",
            ] + $read;
        }

        // A payment made for the customer's checkout, which nobody paid: the customer pays it, or it expires.
        if ($payment['status'] === 'created') {
            return [
                'status' => 'error',
                'rawdata' => "Auto-payment skipped: invoice #{$invoiceId} has an unpaid checkout payment in PaymentHood. The customer must complete payment manually or the payment must expire.",
            ] + $read;
        }

        // On its way at its provider, or held: not charged again.
        return ['status' => 'success'] + $read;
    }

    /**
     * The invoice's PaymentHood payment, for its page: null for an invoice that is not unpaid (no payment is made for it),
     * ['exists' => false] for none, or paymentStatus()'s answer. A payment that could not be read (unknown) is shown as
     * none: making one with the same input answers the payment that is there, and one of other input is refused
     * (referenceConflict).
     */
    public static function checkInvoiceStatus(string $invoiceId, string $appId, string $key): ?array
    {
        $status = Capsule::table('tblinvoices')->where('id', $invoiceId)->value('status');
        self::safeLogModuleCall('handler_check_invoice_status', [
            'invoiceId' => $invoiceId
        ], [
            'status' => $status
        ]);

        if ($status !== 'Unpaid') {
            return null;
        }

        // A token of PaymentHood's earlier API reads nothing: its Pay button starts no payment either (startCheckout()).
        if (!PaymentHoodMerchantApi::isKey($key)) {
            return ['exists' => false];
        }

        $found = PaymentHoodMerchantApi::findPayment($appId, $key, $invoiceId);
        return $found['payment'] !== null
            ? self::paymentStatus(PaymentHoodMerchantApi::view($found['payment']), (int) $invoiceId)
            : ['exists' => false];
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

    // ── A refund's notice ───────────────────────────────────────────────
    //
    // A refund WHMCS does not record (one waiting for a person's approval, one the shop's key may not make, one PaymentHood
    // refused) is told to the admin in a dialog on the next admin page (includes/hooks/paymenthood-admin-refund-hook.php):
    // WHMCS itself says only that the refund failed. WHMCS may run the refund over AJAX, drawing no admin page in that
    // request, so the notice waits in the gateway's settings, and in the session for a page of the same request.

    /** Session key of the notice; the name of the two-factor prompt it replaced, so no other key is left behind. */
    const REFUND_NOTICE_SESSION_KEY = 'paymenthood_refund_2fa';

    /** Gateway setting of the notice; the prompt's name too, so its row is reused, not left behind. */
    const REFUND_NOTICE_SETTING = 'refund2faPrompt';

    /** How long a notice waits to be shown, in seconds. */
    const REFUND_NOTICE_TTL = 180;

    /** Makes sure a session exists before $_SESSION is touched: a gateway refund does not always run with one started. */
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

    public static function flagRefundNotice(int $invoiceId, string $message): void
    {
        $notice = [
            'invoiceId' => $invoiceId,
            'message' => $message,
            'at' => time(),
        ];

        $stored = false;
        try {
            self::saveGatewaySetting(self::REFUND_NOTICE_SETTING, json_encode($notice));
            // saveGatewaySetting() handles its own errors and returns nothing: read back, so the log tells a dialog never
            // shown from a notice never stored.
            $stored = (string) self::getGatewaySetting(self::REFUND_NOTICE_SETTING) !== '';
        } catch (\Throwable $e) {
            $stored = false;
        }

        if (self::ensureSession()) {
            $_SESSION[self::REFUND_NOTICE_SESSION_KEY] = $notice;
        }

        self::safeLogModuleCall('refund_notice_set', ['invoiceId' => $invoiceId], [
            'storedInDb' => $stored,
            'storedInSession' => session_status() === PHP_SESSION_ACTIVE,
        ]);
    }

    /** The notice to show, read and cleared, as a reload must not show it again; null for none, or one too old. */
    public static function consumeRefundNotice(): ?array
    {
        $notice = null;

        if (self::ensureSession() && !empty($_SESSION[self::REFUND_NOTICE_SESSION_KEY])) {
            $notice = $_SESSION[self::REFUND_NOTICE_SESSION_KEY];
            unset($_SESSION[self::REFUND_NOTICE_SESSION_KEY]);
        }

        $stored = self::getGatewaySetting(self::REFUND_NOTICE_SETTING);
        if (!is_array($notice)) {
            $decoded = is_string($stored) && $stored !== '' ? json_decode($stored, true) : null;
            if (is_array($decoded)) {
                $notice = $decoded;
            }
        }

        // The stored copy is always cleared, a stale one too, so it never shows on a later page.
        if (is_string($stored) && $stored !== '') {
            try {
                self::saveGatewaySetting(self::REFUND_NOTICE_SETTING, '');
            } catch (\Throwable $e) {
                // A stale notice is not worth failing the page for.
            }
        }

        if (!is_array($notice)) {
            return null;
        }

        // One older than its time belongs to a refund the admin has long left.
        $at = isset($notice['at']) ? (int) $notice['at'] : 0;
        if ($at > 0 && (time() - $at) > self::REFUND_NOTICE_TTL) {
            return null;
        }

        return $notice;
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
     * The addresses to call, given the constants configuration.php defines: production's, or both of another deployment's.
     * A partial set throws, as a connect would trade one deployment's code at another's API; so does a plain-http address,
     * as the keys travel in a header.
     */
    public static function serviceUrls(array $defined): array
    {
        if ($defined === []) {
            return self::SERVICE_URLS;
        }

        $missing = array_values(array_diff(array_keys(self::SERVICE_URLS), array_keys($defined)));
        if ($missing !== []) {
            throw new \RuntimeException('PaymentHood: configuration.php defines ' . implode(', ', array_keys($defined))
                . ' but not ' . implode(', ', $missing) . '. Define both PaymentHood addresses, or none.');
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
