<?php

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../../addons/paymenthood/paymenthoodhandler.php';
require_once __DIR__ . '/../../addons/paymenthood/paymenthoodcallback.php';
require_once __DIR__ . '/../../../vendor/autoload.php';

// PaymentHood's callback: its events (POST), and the customer's return from the payment page (GET).
// PaymentHoodCallback reads the payment, applies it to its invoice and makes the answer, which is sent here.

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method === 'POST') {
    $answer = PaymentHoodCallback::post((string) file_get_contents('php://input'), PaymentHoodHandler::collectRequestHeaders(),
        PaymentHoodCallback::authorizationHeader(), time());
} elseif ($method === 'GET') {
    $answer = PaymentHoodCallback::browserReturn($_GET['invoiceid'] ?? null);
} else {
    $answer = ['status' => 405, 'body' => 'Method not allowed', 'headers' => []];
}

http_response_code($answer['status']);
foreach ($answer['headers'] as $header) {
    header($header);
}
echo $answer['body'];
exit;
