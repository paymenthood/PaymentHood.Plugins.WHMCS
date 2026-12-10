<?php
/**
 * WHMCS Report: PaymentHood Transactions
 *
 * URL: /admin/reports.php?report=paymenthood_transactions
 *
 * Notes:
 * - WHMCS includes report files in a scope where PHP "use" import statements can cause a fatal error.
 * - Therefore this file uses fully-qualified class names (no "use" imports).
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

$debug = isset($_GET['debug']) && (string) $_GET['debug'] === '1';
if ($debug && function_exists('logActivity')) {
    logActivity('PaymentHood report loaded: paymenthood_transactions');
}

// Resolve PaymentHood API base URL via the shared handler.
$handlerPath = ROOTDIR . '/modules/addons/paymenthood/paymenthoodhandler.php';
if (!class_exists('PaymentHoodHandler')) {
    if (!is_file($handlerPath)) {
        throw new \RuntimeException('PaymentHood handler not found at: ' . $handlerPath);
    }
    require_once $handlerPath;
}
if (!class_exists('PaymentHoodHandler') || !method_exists('PaymentHoodHandler', 'consolePaymentUrl')) {
    throw new \RuntimeException('PaymentHoodHandler::consolePaymentUrl() not available');
}

$reportdata = [];
$reportdata['title'] = 'PaymentHood Transactions';

// Simple status filter via URL: /admin/reports.php?report=paymenthood_transactions&status=Unpaid
$status = isset($_GET['status']) ? trim((string) $_GET['status']) : '';

try {
    $customFields = \WHMCS\Database\Capsule::table('tblcustomfields')
        ->where('type', 'invoice')
        ->whereIn('fieldname', ['paymenthood_provider', 'paymenthood_app_id', 'paymenthood_payment_id'])
        ->pluck('id', 'fieldname');

    $providerFieldId = isset($customFields['paymenthood_provider']) ? (int) $customFields['paymenthood_provider'] : 0;
    $appIdFieldId = isset($customFields['paymenthood_app_id']) ? (int) $customFields['paymenthood_app_id'] : 0;
    $paymentIdFieldId = isset($customFields['paymenthood_payment_id']) ? (int) $customFields['paymenthood_payment_id'] : 0;

    if ($debug && function_exists('logActivity')) {
        logActivity(
            'PaymentHood report: providerFieldId=' . ($providerFieldId ?: 'NULL')
            . ' appIdFieldId=' . ($appIdFieldId ?: 'NULL')
            . ' paymentIdFieldId=' . ($paymentIdFieldId ?: 'NULL')
            . ' status=' . ($status ?: 'ALL')
        );
    }

    $query = \WHMCS\Database\Capsule::table('tblorders as o')
        ->leftJoin('tblclients as c', 'o.userid', '=', 'c.id')
        ->leftJoin('tblcurrencies as cur', 'c.currency', '=', 'cur.id')
        ->leftJoin('tblinvoices as i', 'o.invoiceid', '=', 'i.id')
        ->leftJoin('tblaccounts as a', function ($join) {
            $join->on('a.invoiceid', '=', 'i.id')
                ->where('a.gateway', '=', 'paymenthood');
        })
        ->where('o.paymentmethod', 'paymenthood')
        ->select([
            'o.id as order_id',
            'o.userid as client_id',
            'o.amount as amount',
            'i.id as invoice_id',
            'i.status as invoice_status',
            'c.firstname',
            'c.lastname',
            'c.companyname',
            'cur.code as currency_code',
            'a.fees as transaction_fee',
        ])
        ->orderBy('o.id', 'desc');

    if ($providerFieldId > 0) {
        $query->leftJoin('tblcustomfieldsvalues as cf_provider', function ($join) use ($providerFieldId) {
            $join->on('cf_provider.relid', '=', 'i.id')
                ->where('cf_provider.fieldid', '=', $providerFieldId);
        });
        $query->addSelect('cf_provider.value as provider');
    }

    if ($appIdFieldId > 0) {
        $query->leftJoin('tblcustomfieldsvalues as cf_appid', function ($join) use ($appIdFieldId) {
            $join->on('cf_appid.relid', '=', 'i.id')
                ->where('cf_appid.fieldid', '=', $appIdFieldId);
        });
        $query->addSelect('cf_appid.value as paymenthood_app_id');
    }

    if ($paymentIdFieldId > 0) {
        $query->leftJoin('tblcustomfieldsvalues as cf_paymentid', function ($join) use ($paymentIdFieldId) {
            $join->on('cf_paymentid.relid', '=', 'i.id')
                ->where('cf_paymentid.fieldid', '=', $paymentIdFieldId);
        });
        $query->addSelect('cf_paymentid.value as paymenthood_payment_id');
    }

    if ($status !== '') {
        $query->where('i.status', $status);
    }

    $rows = $query->limit(500)->get();

    if ($debug && function_exists('logActivity')) {
        logActivity('PaymentHood report: rows=' . $rows->count());
    }

    $reportdata['tableheadings'] = ['Order ID', 'Invoice ID', 'Client', 'Payment Method', 'Provider', 'Amount', 'Fee', 'Details'];
    $reportdata['tablevalues'] = [];
    $reportdata['tablesort'] = true;

    // An amount in its client's currency (the store's default for a client that names none), in that currency's decimals.
    $defaultCurrency = (string) \WHMCS\Database\Capsule::table('tblcurrencies')->where('default', 1)->value('code');
    $money = function ($amount, $currencyCode) use ($defaultCurrency): string {
        $code = strtoupper(trim(is_string($currencyCode) && trim($currencyCode) !== '' ? $currencyCode : $defaultCurrency));
        return htmlspecialchars(PaymentHoodCurrency::format($amount, $code) . ($code !== '' ? ' ' . $code : ''));
    };

    foreach ($rows as $row) {
        $clientName = '';
        if (!empty($row->companyname)) {
            $clientName = (string) $row->companyname;
        } else {
            $clientName = trim((string) $row->firstname . ' ' . (string) $row->lastname);
        }
        if ($clientName === '') {
            $clientName = 'Client #' . (int) $row->client_id;
        }

        $provider = isset($row->provider) && $row->provider !== '' ? (string) $row->provider : '-';
        
        $currencyCode = $row->currency_code ?? null;
        $fee = isset($row->transaction_fee) && $row->transaction_fee > 0 ? $money($row->transaction_fee, $currencyCode) : '-';

        $detailsCell = '-';
        $paymenthoodAppId = isset($row->paymenthood_app_id) ? trim((string) $row->paymenthood_app_id) : '';
        $paymenthoodPaymentId = isset($row->paymenthood_payment_id) ? trim((string) $row->paymenthood_payment_id) : '';
        if ($paymenthoodAppId !== '' && $paymenthoodPaymentId !== '') {
            $detailsUrl = PaymentHoodHandler::consolePaymentUrl($paymenthoodAppId, $paymenthoodPaymentId);
            $detailsCell = '<a class="btn btn-default btn-sm" target="_blank" rel="noopener noreferrer" href="' . htmlspecialchars($detailsUrl) . '">Details</a>';
        }

        $invoiceCell = '-';
        if (!empty($row->invoice_id)) {
            $invoiceCell = '<a href="invoices.php?action=edit&id=' . (int) $row->invoice_id . '">#' . (int) $row->invoice_id . '</a>';
        }

        $reportdata['tablevalues'][] = [
            '<a href="orders.php?action=view&id=' . (int) $row->order_id . '">' . (int) $row->order_id . '</a>',
            $invoiceCell,
            '<a href="clientssummary.php?userid=' . (int) $row->client_id . '">' . htmlspecialchars($clientName) . '</a>',
            'PaymentHood',
            htmlspecialchars($provider),
            $money($row->amount, $currencyCode),
            $fee,
            $detailsCell,
        ];
    }

} catch (\Throwable $e) {
    if (function_exists('logActivity')) {
        logActivity('PaymentHood report error: ' . $e->getMessage());
    }

    $reportdata['tableheadings'] = ['Error'];
    $reportdata['tablevalues'] = [[htmlspecialchars($e->getMessage())]];
}
