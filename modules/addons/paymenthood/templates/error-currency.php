<?php
// Variables: $manageUrl (string)
?>
<div class="alert alert-warning" role="alert">
    <strong>PaymentHood is not configured for this currency.</strong><br>
    No payment gateway of this app offers a way to pay in this currency on PaymentHood's checkout page yet.<br>
    Please configure your gateways in the PaymentHood Console:
    <a href="<?= htmlspecialchars($manageUrl) ?>" target="_blank" rel="noopener noreferrer">Manage PaymentHood Gateways</a>.
</div>
