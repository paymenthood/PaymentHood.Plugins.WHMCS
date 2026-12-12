<?php

require_once __DIR__ . '/../../modules/addons/paymenthood/paymenthoodhandler.php';

add_hook('ClientAreaPageCart', 1, function ($vars) {
    try {
        $action = $vars['action'] ?? '';
        if (strtolower((string) $action) !== 'checkout') {
            return [];
        }

        $gatewaysVar = $vars['gateways'] ?? null;
        if (!is_array($gatewaysVar)) {
            return [];
        }

        // WHMCS can provide gateways in different shapes depending on orderform/template.
        // Your output shows: $vars['gateways']['gateways'][sysname] = gatewayInfo
        $isNested = isset($gatewaysVar['gateways']) && is_array($gatewaysVar['gateways']);
        $gatewayList = $isNested ? $gatewaysVar['gateways'] : $gatewaysVar;
        $changed = false;

        foreach ($gatewayList as $idx => $gateway) {
            if (!is_array($gateway)) {
                continue;
            }

            $sysname = strtolower((string) ($gateway['sysname'] ?? ($gateway['module'] ?? $idx)));
            if ($sysname !== 'paymenthood') {
                continue;
            }

            // PaymentHood is offered only where its checkout page offers a way to pay in the cart's currency: a payer sent
            // there through gateways that offer none would find no way to pay. Where the app takes no payments, or its
            // gateways can't be read, it is not offered either.
            $credentials = PaymentHoodHandler::getGatewayCredentials();
            if (PaymentHoodHandler::checkoutOffer((string) ($credentials['appId'] ?? ''), (string) ($credentials['token'] ?? ''),
                    PaymentHoodHandler::sessionCurrencyCode())['offer'] !== PaymentHoodHandler::OFFERED) {
                unset($gatewayList[$idx]);
                $changed = true;
                continue;
            }

            if (!PaymentHoodHandler::isSandboxModeEnabled()) {
                continue;
            }

            $sandboxLabel = 'PaymentHood (Sandbox)';
            // Different orderform templates may use different keys.
            if (array_key_exists('name', $gateway)) {
                $gateways[$idx]['name'] = $sandboxLabel;
            }
            if (array_key_exists('displayname', $gateway)) {
                $gateways[$idx]['displayname'] = $sandboxLabel;
            }
            if (array_key_exists('paymentmethod', $gateway)) {
                $gatewayList[$idx]['paymentmethod'] = $sandboxLabel;
            }

            // Always update the displayed name key if present.
            if (array_key_exists('name', $gateway)) {
                $gatewayList[$idx]['name'] = $sandboxLabel;
            }
            if (array_key_exists('displayname', $gateway)) {
                $gatewayList[$idx]['displayname'] = $sandboxLabel;
            }
            $changed = true;
        }

        if (!$changed) {
            return [];
        }

        if ($isNested) {
            $gatewaysVar['gateways'] = $gatewayList;
            return ['gateways' => $gatewaysVar];
        }

        return ['gateways' => $gatewayList];
    } catch (\Throwable $e) {
        PaymentHoodHandler::safeLogModuleCall('paymenthood_checkout_label_hook_error', [], [
            'error' => $e->getMessage(),
        ]);

        return [];
    }
});
