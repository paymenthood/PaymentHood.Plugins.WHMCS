<?php
// Variables: $connection (array, from PaymentHoodHandler::getConnection()), $sandboxMode (bool|null: null leaves the mode out)
//
// Which PaymentHood license this WHMCS is connected to: the license's name and the ids as text, never a key, a token
// or a secret. Shown on the gateway's settings page and on the PaymentHood Connection addon's page.
if (!defined('WHMCS')) {
	die('This file cannot be accessed directly');
}

$escape = function ($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$cellStyle = 'padding:2px 14px 2px 0;';

// A shop that was connected by a version before 1.4.0 has no license name stored, and one from before the license id
// was stored has neither. It is connected all the same, and is shown by what is known of it.
$licenseName = (string) ($connection['licenseName'] ?? '');
$licenseId = (string) ($connection['licenseId'] ?? '');
?>
<?php if (!empty($connection['connected'])): ?>
	<div data-testid="paymenthood-connected">
		<div style="color:#28a745;font-weight:bold;">
			&#10003;
			<?php if ($licenseName !== ''): ?>
				Connected to license <span data-testid="paymenthood-license-name"><?= $escape($licenseName) ?></span>
			<?php elseif ($licenseId !== ''): ?>
				Connected to license <?= $escape($licenseId) ?>
			<?php else: ?>
				Connected to a PaymentHood license
			<?php endif; ?>
		</div>
		<table style="margin-top:8px;">
			<tr>
				<td style="<?= $cellStyle ?>">License ID</td>
				<?php if ($licenseId !== ''): ?>
					<td><code data-testid="paymenthood-license-id"><?= $escape($licenseId) ?></code></td>
				<?php else: ?>
					<td data-testid="paymenthood-license-id-unknown">not known (connect again to show it)</td>
				<?php endif; ?>
			</tr>
			<tr>
				<td style="<?= $cellStyle ?>">Live app ID</td>
				<td><code data-testid="paymenthood-live-app-id"><?= $escape($connection['liveAppId'] ?? '') ?></code></td>
			</tr>
			<tr>
				<td style="<?= $cellStyle ?>">Sandbox app ID</td>
				<td><code data-testid="paymenthood-sandbox-app-id"><?= $escape($connection['sandboxAppId'] ?? '') ?></code></td>
			</tr>
			<?php if (isset($sandboxMode)): ?>
				<tr>
					<td style="<?= $cellStyle ?>">Mode in use</td>
					<td data-testid="paymenthood-mode"><?= $sandboxMode ? 'Sandbox (test payments)' : 'Live' ?></td>
				</tr>
			<?php endif; ?>
		</table>
	</div>
<?php else: ?>
	<div data-testid="paymenthood-not-connected">
		<div style="font-weight:bold;">Not connected to a PaymentHood license</div>
		<div>PaymentHood takes no payments until this WHMCS is connected.</div>
	</div>
<?php endif; ?>
