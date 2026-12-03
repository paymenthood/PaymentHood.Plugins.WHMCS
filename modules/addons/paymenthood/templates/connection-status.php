<?php
// Variables: $connection (array, from PaymentHoodHandler::getConnection()), $sandboxMode (bool|null: null leaves the mode out)
//
// Which PaymentHood project this WHMCS is connected to: the project's name and the ids as text, never a key, a token
// or a secret. Shown on the gateway's settings page and on the PaymentHood Connection addon's page.
if (!defined('WHMCS')) {
	die('This file cannot be accessed directly');
}

$escape = function ($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
};
$cellStyle = 'padding:2px 14px 2px 0;';

// A shop that was connected by a version before 1.4.0 has no project name stored, and one from before the project id
// was stored has neither. It is connected all the same, and is shown by what is known of it.
$projectName = (string) ($connection['projectName'] ?? '');
$projectId = (string) ($connection['projectId'] ?? '');
?>
<?php if (!empty($connection['connected'])): ?>
	<div data-testid="paymenthood-connected">
		<div style="color:#28a745;font-weight:bold;">
			&#10003;
			<?php if ($projectName !== ''): ?>
				Connected to project <span data-testid="paymenthood-project-name"><?= $escape($projectName) ?></span>
			<?php elseif ($projectId !== ''): ?>
				Connected to project <?= $escape($projectId) ?>
			<?php else: ?>
				Connected to a PaymentHood project
			<?php endif; ?>
		</div>
		<?php if (!empty($connection['earlierVersion'])): ?>
			<div data-testid="paymenthood-connect-again" style="margin-top:8px;color:#842029;font-weight:bold;">
				Connect again: this connection was made by a version of this module before 1.5.0, whose keys PaymentHood no
				longer takes, so PaymentHood takes no payments until it is connected again (the same project keeps its payments).
			</div>
		<?php endif; ?>
		<table style="margin-top:8px;">
			<tr>
				<td style="<?= $cellStyle ?>">Project ID</td>
				<?php if ($projectId !== ''): ?>
					<td><code data-testid="paymenthood-project-id"><?= $escape($projectId) ?></code></td>
				<?php else: ?>
					<td data-testid="paymenthood-project-id-unknown">not known (connect again to show it)</td>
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
		<div style="font-weight:bold;">Not connected to a PaymentHood project</div>
		<div>PaymentHood takes no payments until this WHMCS is connected.</div>
	</div>
<?php endif; ?>
