<?php
/**
 * PaymentHood Connection (WHMCS addon module)
 *
 * The admin page where this WHMCS is connected to a PaymentHood project, connected to another one, or disconnected.
 *
 * It is an addon module because that is the admin controller WHMCS gives a module: WHMCS runs
 * paymenthoodconnect_output() only inside its admin area (addonmodules.php), for a signed-in admin whose role was
 * given access to this module under System Settings > Addon Modules. A gateway module has no such entry point. Its
 * file is loaded on public pages too (every getGatewayVariables() call loads it), which is how the old activation,
 * run from that file, could be reached by any visitor.
 *
 * The module is named "paymenthoodconnect", not "paymenthood": an addon and a gateway of one name would both declare
 * paymenthood_config().
 */

if (!defined("WHMCS")) {
    die("This file cannot be accessed directly");
}

require_once __DIR__ . '/../paymenthood/paymenthoodhandler.php';
require_once __DIR__ . '/paymenthoodconnection.php';

function paymenthoodconnect_config()
{
    return [
        'name' => 'PaymentHood Connection',
        'description' => 'Connects this WHMCS to a PaymentHood project, shows which project is connected, and disconnects it. '
            . 'Used together with the PaymentHood payment gateway.',
        'version' => '1.6.0',
        'author' => 'OmegaHood LLC',
        'fields' => [],
    ];
}

function paymenthoodconnect_activate()
{
    return [
        'status' => 'success',
        'description' => 'PaymentHood Connection is active. Give your administrator role access to it (Configure > Access Control), '
            . 'then open Addons > PaymentHood Connection.',
    ];
}

/**
 * Deactivating this module only takes its admin page away. The stored connection is the gateway's, and it stays.
 */
function paymenthoodconnect_deactivate()
{
    return [
        'status' => 'success',
        'description' => 'PaymentHood Connection is deactivated. The stored connection is kept and the PaymentHood gateway goes on '
            . 'taking payments; activate this module again to change or remove the connection.',
    ];
}

/**
 * The admin page, and the three things it does: start a connect (POST), take PaymentHood's answer to one (the
 * callback, GET) and disconnect (POST).
 */
function paymenthoodconnect_output($vars)
{
    // WHMCS runs this only in its admin area, for a signed-in admin whose role has access to this module. Asked again
    // here, so that this page answers for itself.
    $adminId = PaymentHoodHandler::isAdminArea() ? PaymentHoodConnection::currentAdminId() : 0;
    if ($adminId <= 0) {
        echo '<div class="alert alert-danger">This page is for a signed-in WHMCS administrator.</div>';
        return;
    }

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $postedAction = $method === 'POST' ? paymenthoodconnect_param($_POST, 'paymenthood_action') : '';

    $result = null;
    if ($postedAction === 'connect') {
        $result = paymenthoodconnect_start($adminId);
    } elseif ($postedAction === 'disconnect') {
        $result = paymenthoodconnect_disconnect($adminId);
    } elseif ($method === 'GET' && paymenthoodconnect_param($_GET, 'paymenthood_action') === 'callback') {
        $result = paymenthoodconnect_callback($adminId);
    }

    if ($result === null) {
        paymenthoodconnect_render(paymenthoodconnect_param($_GET, 'paymenthood_notice'),
            paymenthoodconnect_param($_GET, 'paymenthood_warnings') === '1');
        return;
    }

    if (isset($result['redirect'])) {
        paymenthoodconnect_redirect($result['redirect']);
    }

    // The answer of every action is shown at the page's clean address, so that no code, no state and no form to send
    // again is left in the address bar or behind the browser's reload.
    $cleanUrl = paymenthoodconnect_resultUrl($result);
    if (!headers_sent()) {
        paymenthoodconnect_redirect($cleanUrl);
    }

    echo '<script>if (window.history && history.replaceState) { history.replaceState(null, "", '
        . json_encode($cleanUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . '); }</script>';
    paymenthoodconnect_render($result['notice'], !empty($result['warnings']));
}

/**
 * The page's clean address that shows an action's result: its notice, and whether it has warnings of keys or shops'
 * events not confirmed retired or stopped, or left as they were. The warnings stay in the admin's session (PaymentHoodConnection::keepWarnings()),
 * so the address names no app.
 *
 * @param array{notice: string, warnings?: bool} $result
 */
function paymenthoodconnect_resultUrl(array $result): string
{
    return PaymentHoodHandler::getConnectionPageUrl() . '&paymenthood_notice=' . rawurlencode($result['notice'])
        . (!empty($result['warnings']) ? '&paymenthood_warnings=1' : '');
}

/**
 * An action's result, with whether its page shows the warnings kept for the admin.
 *
 * @return array{notice: string, warnings?: bool}
 */
function paymenthoodconnect_result(string $notice, bool $warnings): array
{
    return $warnings ? ['notice' => $notice, 'warnings' => true] : ['notice' => $notice];
}

/**
 * The start action: makes the pending connect and names the address on PaymentHood's console to go to. Showing the
 * page never does this; only this action does, and only for a POST that carries WHMCS's CSRF token.
 *
 * @return array{redirect: string}|array{notice: string}
 */
function paymenthoodconnect_start(int $adminId): array
{
    if (!paymenthoodconnect_hasCsrfToken()) {
        return paymenthoodconnect_refuse($adminId, 'invalid_token');
    }
    if (!PaymentHoodHandler::isWhmcsGatewayActivated()) {
        return paymenthoodconnect_refuse($adminId, 'gateway_inactive');
    }
    // The pending connect lives in the session and the way to the console is a redirect: without either there is
    // nothing to start.
    if (!PaymentHoodConnection::hasSession() || headers_sent()) {
        return paymenthoodconnect_refuse($adminId, 'cannot_start');
    }

    // The host the admin starts the connect at: a copy of the store is told from the store by it (retireKeys()).
    $pending = PaymentHoodConnection::newPendingConnect($adminId, time(), PaymentHoodConnection::requestHost($_SERVER));
    $returnUrl = PaymentHoodConnection::buildReturnUrl(
        PaymentHoodHandler::getSystemUrl(),
        PaymentHoodConnection::adminFolderName(),
        $pending['state']
    );
    if ($returnUrl === null) {
        return paymenthoodconnect_refuse($adminId, 'system_url');
    }

    PaymentHoodConnection::savePendingConnect($pending);
    PaymentHoodHandler::safeLogModuleCall('connect_started', ['adminId' => $adminId], []);

    return [
        'redirect' => PaymentHoodConnection::buildConsoleConnectUrl(
            $returnUrl,
            PaymentHoodConnection::codeChallenge($pending['codeVerifier']),
            PaymentHoodConnection::defaultCurrency()
        ),
    ];
}

/**
 * The callback: the browser comes back from PaymentHood's console with the project the admin chose and a code.
 *
 * The checks run in this order, and each one that fails stores nothing: a signed-in admin with access to this page
 * (checked before this is called); a pending connect of this admin, at most 15 minutes old; its state in the address;
 * a project id and a code. The pending connect is then used up, and only after that is PaymentHood called.
 *
 * @param callable|null $send Replaces the HTTP calls in the plain-PHP checks (tests/connect-check.php).
 * @return array{notice: string, warnings?: bool}
 */
function paymenthoodconnect_callback(int $adminId, ?callable $send = null): array
{
    $pending = PaymentHoodConnection::readPendingConnect();
    $pendingState = PaymentHoodConnection::checkPendingConnect($pending, $adminId, time());
    if ($pendingState === 'expired') {
        PaymentHoodConnection::removePendingConnect();
        return paymenthoodconnect_refuse($adminId, 'pending_expired');
    }
    if ($pendingState !== 'ok') {
        return paymenthoodconnect_refuse($adminId, 'no_pending');
    }

    // An answer with another state is not this connect's: the pending connect stays for the one that is.
    if (!hash_equals($pending['state'], paymenthoodconnect_param($_GET, 'paymenthood_state'))) {
        return paymenthoodconnect_refuse($adminId, 'state_mismatch');
    }

    $projectId = paymenthoodconnect_param($_GET, 'projectId');
    $authorizationCode = paymenthoodconnect_param($_GET, 'authorizationCode');
    $isUsable = PaymentHoodConnection::isProjectId($projectId) && PaymentHoodConnection::isBearerToken($authorizationCode);

    // This is the answer the pending connect was waiting for, so the pending connect is used up here, whatever the
    // answer turns out to be: its verifier is read, it is removed for good, and only then is PaymentHood called. A
    // callback works once.
    $codeVerifier = $pending['codeVerifier'];
    // The host the connect was started at: the console sends every connect back to the System URL's, a copy's too.
    $startHost = isset($pending['host']) && is_string($pending['host']) ? $pending['host'] : null;
    PaymentHoodConnection::removePendingConnect(true);

    if (paymenthoodconnect_param($_GET, 'error') !== '') {
        return paymenthoodconnect_refuse($adminId, 'cancelled');
    }
    if (!$isUsable) {
        return paymenthoodconnect_refuse($adminId, 'bad_callback');
    }
    if (!PaymentHoodHandler::isWhmcsGatewayActivated()) {
        return paymenthoodconnect_refuse($adminId, 'gateway_inactive');
    }

    $reply = PaymentHoodConnection::requestConnection($projectId, $authorizationCode, $codeVerifier, $send);
    if ($reply['httpCode'] !== 200) {
        return paymenthoodconnect_refuse($adminId, PaymentHoodConnection::failureNotice($reply['httpCode'], $reply['body']), [
            'projectId' => $projectId,
            'httpCode' => $reply['httpCode'],
            'curlError' => $reply['error'],
        ]);
    }

    // All of the answer or none of it: an answer that lacks an app, a key or the project it was asked for stores
    // nothing, and what was connected before stays as it was.
    $connection = PaymentHoodConnection::parseConnection(json_decode($reply['body'], true), $projectId);
    if ($connection === null) {
        return paymenthoodconnect_refuse($adminId, 'incomplete_answer', ['projectId' => $projectId]);
    }

    try {
        // The keys this connection replaces, read with no call between the read and the store that removes them.
        $replaced = PaymentHoodConnection::heldApps();
        $stored = PaymentHoodConnection::storeConnection($connection);
    } catch (\Throwable $e) {
        // Only what kind of error: a database error's message can quote the keys it was writing.
        return paymenthoodconnect_refuse($adminId, 'store_failed', [
            'projectId' => $projectId,
            'exception' => get_class($e),
        ]);
    }

    // The replaced keys are retired once the new ones are stored, not before: a store that failed keeps its connection,
    // working, with its keys. They go before the new shops are subscribed, so an old shop's end can't follow its new
    // subscription; whatever PaymentHood says of them, the new connection goes on.
    $warnings = PaymentHoodConnection::retireKeys($adminId, $replaced, $startHost, $connection, $send);
    PaymentHoodConnection::keepWarnings($warnings, time());

    // What a connect does once the keys are stored: each shop is subscribed to its payment events.
    PaymentHoodHandler::clearAppInactiveState();
    PaymentHoodConnection::createInvoiceCustomFields();
    $registered = [];
    foreach (['live', 'sandbox'] as $kind) {
        $app = $connection[$kind];
        $registered[$kind] = PaymentHoodConnection::subscribeEvents($app['appId'], $app['shopId'], $app['token'],
            $stored['webhookToken'], $send);
    }
    $liveRegistered = $registered['live'];
    $sandboxRegistered = $registered['sandbox'];

    PaymentHoodHandler::safeLogModuleCall('connect_completed', [
        'adminId' => $adminId,
        'projectId' => $connection['projectId'],
        'liveAppId' => $connection['live']['appId'],
        'liveShopId' => $connection['live']['shopId'],
        'sandboxAppId' => $connection['sandbox']['appId'],
        'sandboxShopId' => $connection['sandbox']['shopId'],
    ], [
        'firstConnect' => $stored['firstConnect'],
        'webhookTokenIsNew' => $stored['webhookTokenIsNew'],
        'liveWebhookSigningSecretStored' => $connection['live']['signingSecret'] !== '',
        'sandboxWebhookSigningSecretStored' => $connection['sandbox']['signingSecret'] !== '',
        'liveEventsSubscribed' => $liveRegistered,
        'sandboxEventsSubscribed' => $sandboxRegistered,
    ]);

    if ($liveRegistered && $sandboxRegistered) {
        return paymenthoodconnect_result('connected', $warnings !== []);
    }

    // A shop that was not subscribed gets no events at all: a failed step, named by its app.
    return paymenthoodconnect_result('connected_events_failed' . ($liveRegistered ? '_sandbox' : ($sandboxRegistered ? '_live' : '')),
        $warnings !== []);
}

/**
 * The disconnect action: ends the shops' event subscriptions and retires the store's keys at PaymentHood, then removes
 * the stored connection. Only for a POST that carries WHMCS's CSRF token.
 *
 * @param callable|null $send Replaces the HTTP calls in the plain-PHP checks (tests/connect-check.php).
 * @return array{notice: string, warnings?: bool}
 */
function paymenthoodconnect_disconnect(int $adminId, ?callable $send = null): array
{
    if (!paymenthoodconnect_hasCsrfToken()) {
        return paymenthoodconnect_refuse($adminId, 'invalid_token');
    }

    $projectId = PaymentHoodHandler::getConnection()['projectId'];

    // One snapshot of both apps, read before any call: every call is made with it, and the connection is cleared only
    // while it is still that one, so a connect another admin stored meanwhile stays. Each key ends its shop's events and
    // retires itself; the connection then goes whatever PaymentHood answered, as a PaymentHood out of reach never keeps
    // the store connected, and the admin is told what could not be confirmed.
    try {
        $snapshot = PaymentHoodConnection::heldApps();
    } catch (\Throwable $e) {
        return paymenthoodconnect_refuse($adminId, 'disconnect_failed', ['exception' => get_class($e)]);
    }
    $warnings = PaymentHoodConnection::retireKeys($adminId, $snapshot, PaymentHoodConnection::requestHost($_SERVER), null, $send);
    $now = time();
    PaymentHoodConnection::keepWarnings($warnings, $now);
    // A disconnect that finds no key (sent twice, say) shows the warnings still waiting, never hides them.
    $showWarnings = $warnings !== []
        || (!PaymentHoodConnection::holdsKeys($snapshot) && PaymentHoodConnection::waitingWarnings($now) !== []);
    try {
        $cleared = PaymentHoodConnection::clearConnection($snapshot);
    } catch (\Throwable $e) {
        return paymenthoodconnect_refuse($adminId, 'disconnect_failed', ['exception' => get_class($e)]);
    }

    if (!$cleared) {
        PaymentHoodHandler::safeLogModuleCall('connect_disconnect_superseded', ['adminId' => $adminId, 'projectId' => $projectId], []);
        return paymenthoodconnect_result('disconnect_superseded', $showWarnings);
    }

    // A connect that was started and not finished is not finished after a disconnect either, and the notice about an
    // inactive app was about the project that is gone.
    PaymentHoodConnection::removePendingConnect();
    PaymentHoodHandler::clearAppInactiveState();

    PaymentHoodHandler::safeLogModuleCall('connect_disconnected', [
        'adminId' => $adminId,
        'projectId' => $projectId,
    ], []);

    return paymenthoodconnect_result('disconnected', $showWarnings);
}

/**
 * Whether the request carries WHMCS's own CSRF token of this admin's session.
 *
 * generate_token('plain') is the token WHMCS puts in its admin forms. The posted one is compared with it here, in
 * constant time, and then given to WHMCS's own check_token(), which ends the request itself when it disagrees.
 */
function paymenthoodconnect_hasCsrfToken(): bool
{
    if (!function_exists('generate_token') || !function_exists('check_token')) {
        return false;
    }

    $expected = generate_token('plain');
    $posted = paymenthoodconnect_param($_POST, 'token');
    if (!is_string($expected) || $expected === '' || $posted === '' || !hash_equals($expected, $posted)) {
        return false;
    }

    check_token('WHMCS.admin.default', $posted);
    return true;
}

/**
 * An action that did not go through: said in the module log by its reason, never by what the request carried (no
 * code, no state, no address), and shown to the admin as that reason's notice.
 *
 * @return array{notice: string}
 */
function paymenthoodconnect_refuse(int $adminId, string $reason, array $details = []): array
{
    PaymentHoodHandler::safeLogModuleCall('connect_refused', array_merge(['adminId' => $adminId], $details), [
        'reason' => $reason,
    ]);

    return ['notice' => $reason];
}

/** A request value as a string; '' when it is absent or not a single value. */
function paymenthoodconnect_param(array $source, string $name): string
{
    return isset($source[$name]) && is_string($source[$name]) ? $source[$name] : '';
}

/** Sends the browser on and ends the request. */
function paymenthoodconnect_redirect(string $url): void
{
    header('Location: ' . $url, true, 302);
    exit;
}

/** The notice of a connect whose subscription to the payment events failed for one app, or both. */
function paymenthoodconnect_eventsFailedNotice(string $apps): string
{
    return 'One step of the connect failed. This WHMCS is connected to the project shown below, but PaymentHood could not be '
        . 'told to send it the payment events of ' . $apps . ': until it is, an invoice is marked paid only when its customer '
        . 'comes back from the payment page, a renewal the cron charges is recorded only at the cron\'s next run, and refunds '
        . 'and failed payments are not seen. Press "Connect to another project" and choose the same project to try again; Utilities > Logs > '
        . 'Module Log (gateway_event_subscription_completed) has PaymentHood\'s answer.';
}

/**
 * The warning of a key a connect or a disconnect could not confirm retired, or of a shop's events it could not confirm
 * stopped, in the words every PaymentHood plugin uses, with the shop's page in PaymentHood's console as the link (the
 * console's apps where the app or the shop is not known); and of a key and events left as they were, in one sentence
 * that says why.
 *
 * @param array{warning: string, app: string, appId: string, shopId: string, reason: string, address: string, during: string} $warning
 *        What PaymentHoodConnection::waitingWarnings() gave.
 */
function paymenthoodconnect_retirementWarning(array $warning): string
{
    $escape = function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };

    $app = $warning['app'] === 'sandbox' ? 'Sandbox' : 'Live';
    $link = PaymentHoodHandler::consoleShopUrl(PaymentHoodConnection::isAppId($warning['appId']) ? $warning['appId'] : '',
        PaymentHoodConnection::isProjectId($warning['shopId']) ? $warning['shopId'] : '');
    $linked = '<a href="' . $escape($link) . '" target="_blank" rel="noopener">' . $escape('its shop\'s page') . '</a>';

    if ($warning['warning'] === 'left') {
        $see = ' (see ' . $linked . ')';
        switch ($warning['reason']) {
            case 'another_address':
                $why = $escape("PaymentHood sends the events of the $app app's shop to "
                    . PaymentHoodConnection::addressShown($warning['address']) . ', so its key and events were left as they were');
                break;
            case 'another_host':
                $why = $escape("This site is reached at {$warning['address']}, though WHMCS's System URL names "
                    . PaymentHoodConnection::systemHost() . ", so the key and events of the $app app's shop were left as they were");
                break;
            case 'no_request_host':
                $why = $escape("This site could not tell the host it was reached at, so the key and events of the $app app's shop "
                    . 'were left as they were') . $see;
                break;
            case 'no_system_url':
                $why = $escape("WHMCS has no System URL to tell this site's events address by, so the key and events of the $app "
                    . "app's shop were left as they were") . $see;
                break;
            case 'no_app_id':
                $why = $escape("This site does not hold the $app app's id, so its key and the events of its shop were left as they "
                    . 'were') . $see;
                break;
            default:
                $why = $escape("PaymentHood could not be asked where it sends the events of the $app app's shop, so its key and "
                    . 'events were left as they were') . $see;
        }
        $done = $warning['during'] === 'connect' ? 'replaced' : 'cleared';

        return '<div class="alert alert-warning" data-testid="paymenthood-key-and-events-left-' . $escape($warning['app']) . '">'
            . $why . $escape("; only this site's connection was $done.") . '</div>';
    }

    $events = $warning['warning'] === 'events';
    $words = $events
        ? "PaymentHood could not confirm that the store's events of the $app app were stopped, so it may still send them; stop them in the PaymentHood console, on "
        : "PaymentHood could not confirm that the store's key of the $app app was retired; if it is still active, revoke it in the PaymentHood console, on ";

    return '<div class="alert alert-warning" data-testid="paymenthood-' . ($events ? 'events-not-stopped-' : 'key-not-retired-')
        . $escape($warning['app']) . '">' . $escape($words) . $linked . '.</div>';
}

/**
 * What the page says after an action, by the action's result: the alert's kind and its text.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function paymenthoodconnect_notices(): array
{
    return [
        'connected' => ['success', 'This WHMCS is now connected to the project shown below.'],
        'connected_events_failed' => ['danger', paymenthoodconnect_eventsFailedNotice('the live app and the sandbox app')],
        'connected_events_failed_live' => ['danger', paymenthoodconnect_eventsFailedNotice('the live app')],
        'connected_events_failed_sandbox' => ['danger', paymenthoodconnect_eventsFailedNotice('the sandbox app')],
        'disconnected' => ['success', 'Disconnected. PaymentHood takes no payments until this WHMCS is connected again.'],
        'disconnect_superseded' => ['warning', 'The store was connected again while it was being disconnected, so that newer connection was kept.'],
        'cancelled' => ['info', 'The connect was cancelled on PaymentHood. Nothing was changed.'],
        'invalid_token' => ['danger', 'The security token of the form was missing or out of date. Nothing was changed; please try again.'],
        'gateway_inactive' => ['danger', 'Activate the PaymentHood payment gateway first (System Settings > Payment Gateways). Nothing was changed.'],
        'cannot_start' => ['danger', 'The connect could not be started: this page has no WHMCS session to keep it in, or could not send you on to PaymentHood. Nothing was changed.'],
        'system_url' => ['danger', 'The WHMCS System URL (System Settings > General Settings) is not a usable web address, so PaymentHood has no address to send you back to. Nothing was changed.'],
        'no_pending' => ['danger', 'No connect is waiting for this answer. Press the connect button on this page, in this browser, and finish it within 15 minutes. Nothing was changed.'],
        'pending_expired' => ['danger', 'The connect took longer than 15 minutes. Nothing was changed; please start it again.'],
        'state_mismatch' => ['danger', 'This answer does not belong to the connect that was started here. Nothing was changed.'],
        'bad_callback' => ['danger', 'PaymentHood sent back an answer that cannot be used. Nothing was changed; please start the connect again.'],
        'code_expired' => ['danger', 'PaymentHood\'s code ran out before it was used (it lives one minute). Nothing was changed; please start the connect again.'],
        'code_refused' => ['danger', 'PaymentHood refused the code: it was not made for this connect, or it belongs to another project. Nothing was changed.'],
        'project_closed' => ['danger', 'That project is closed. Nothing was changed; please connect to another project.'],
        'incomplete_answer' => ['danger', 'PaymentHood\'s answer was not complete, so none of it was stored. Nothing was changed.'],
        'store_failed' => ['danger', 'The connection could not be saved in the WHMCS database. The status below says whether this WHMCS is still connected; if it is not, connect again.'],
        'connect_failed' => ['danger', 'PaymentHood could not be reached, or it refused the connect. Nothing was changed; Utilities > Logs > Module Log (paymenthood) has the details.'],
        'disconnect_failed' => ['danger', 'The connection could not be removed from the WHMCS database. The status below says whether this WHMCS is still connected; if it is, try again.'],
    ];
}

/**
 * The page: which project is connected, and the buttons. Showing it starts nothing and makes no state; the only
 * token in it is WHMCS's own CSRF token.
 *
 * @param bool $warnings Whether the action whose notice this is has warnings to show (the address says so).
 */
function paymenthoodconnect_render(string $noticeCode, bool $warnings = false): void
{
    $escape = function ($value) {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    };

    $connection = PaymentHoodHandler::getConnection();
    $connected = $connection['connected'];
    $gatewayActive = PaymentHoodHandler::isWhmcsGatewayActivated();
    $pageUrl = $escape(PaymentHoodHandler::getConnectionPageUrl());
    $html = '';

    // The notice comes in the address, so a link somebody made up can name one too. One that the stored connection
    // contradicts is not shown.
    $notices = paymenthoodconnect_notices();
    $contradicted = (strncmp($noticeCode, 'connected', 9) === 0 && !$connected)
        || ($noticeCode === 'disconnected' && $connected);
    if (isset($notices[$noticeCode]) && !$contradicted) {
        $html .= '<div class="alert alert-' . $notices[$noticeCode][0] . '" data-testid="paymenthood-notice">'
            . $escape($notices[$noticeCode][1]) . '</div>';

        // The warnings are those kept for this admin in the session; the address names none.
        if ($warnings) {
            foreach (PaymentHoodConnection::waitingWarnings(time()) as $warning) {
                $html .= paymenthoodconnect_retirementWarning($warning);
            }
        }
    }

    if (!$gatewayActive) {
        $html .= '<div class="alert alert-warning">The PaymentHood payment gateway is not activated in this WHMCS. '
            . 'Activate it under <a href="configgateways.php">System Settings &gt; Payment Gateways</a>, then connect it here.</div>';
    }

    $html .= '<div style="margin:16px 0;">' . PaymentHoodHandler::renderTemplate('connection-status', [
        'connection' => $connection,
        'sandboxMode' => $connected ? PaymentHoodHandler::isSandboxModeEnabled() : null,
    ]) . '</div>';

    $tokenField = '<input type="hidden" name="token" value="'
        . $escape(function_exists('generate_token') ? generate_token('plain') : '') . '">';

    $html .= '<form method="post" action="' . $pageUrl . '" style="display:inline-block;margin:0 8px 0 0;">'
        . $tokenField
        . '<input type="hidden" name="paymenthood_action" value="connect">'
        . '<button type="submit" class="btn btn-primary" data-testid="paymenthood-connect"' . ($gatewayActive ? '' : ' disabled') . '>'
        . ($connected ? 'Connect to another project' : 'Connect PaymentHood')
        . '</button></form>';

    if ($connected) {
        $html .= '<form method="post" action="' . $pageUrl . '" style="display:inline-block;margin:0;" '
            . 'onsubmit="return confirm(\'Disconnect this WHMCS from PaymentHood? It takes no PaymentHood payments until it is connected again.\');">'
            . $tokenField
            . '<input type="hidden" name="paymenthood_action" value="disconnect">'
            . '<button type="submit" class="btn btn-danger" data-testid="paymenthood-disconnect">Disconnect</button>'
            . '</form>';
    }

    $html .= '<p style="margin-top:16px;">'
        . ($connected
            ? 'Connecting again replaces this connection. On PaymentHood\'s console you choose the project: the same one, to fetch its keys and webhook signing secrets anew, or another one, to move this WHMCS to it. The sandbox or live mode this WHMCS uses does not change.'
            : 'The button takes you to PaymentHood\'s console. Sign in there, choose one of your projects (or make your first) and confirm; you are then sent back to this page.')
        . '</p>';

    $links = [];
    if ($connected && $connection['liveAppId'] !== '') {
        $links[] = '<a href="' . $escape(PaymentHoodHandler::consoleGatewaysUrl($connection['liveAppId']))
            . '" target="_blank" rel="noopener">Manage Live Gateways in PaymentHood Console</a>';
    }
    if ($connected && $connection['sandboxAppId'] !== '') {
        $links[] = '<a href="' . $escape(PaymentHoodHandler::consoleGatewaysUrl($connection['sandboxAppId']))
            . '" target="_blank" rel="noopener">Manage Sandbox Gateways in PaymentHood Console</a>';
    }
    $links[] = '<a href="configgateways.php">PaymentHood gateway settings</a>';
    $html .= '<p>' . implode(' &nbsp;|&nbsp; ', $links) . '</p>';

    echo $html;
}
