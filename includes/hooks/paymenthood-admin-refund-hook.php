<?php
/**
 * A PaymentHood refund's notice in the admin area.
 *
 * A refund WHMCS does not record (one above the shop's daily limits, which waits for a person's approval; one the shop's
 * key may not make; one PaymentHood refused) is told by paymenthood_refund() through PaymentHoodHandler::flagRefundNotice():
 * WHMCS itself shows only that the refund failed. This hook shows the notice on the next admin page, once, in a dialog
 * with its message and a Close button.
 */

require_once __DIR__ . '/../../modules/addons/paymenthood/paymenthoodhandler.php';

add_hook('AdminAreaFooterOutput', 1, function ($vars) {
    try {
        $notice = PaymentHoodHandler::consumeRefundNotice();
        if (!$notice) {
            // No refund notice waits: nothing at all is added, so admin pages are untouched in the normal case.
            return '';
        }

        $config = json_encode([
            'message' => isset($notice['message']) ? (string) $notice['message'] : '',
        ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);

        if ($config === false) {
            return '';
        }

        return <<<HTML
<style>
.phrn-backdrop{position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:99998;display:flex;
 align-items:center;justify-content:center;padding:16px;}
.phrn-modal{background:#fff;color:#1f2937;border-radius:10px;max-width:440px;width:100%;
 box-shadow:0 20px 45px rgba(0,0,0,.25);font-family:inherit;overflow:hidden;}
.phrn-head{padding:18px 20px 0;font-size:17px;font-weight:600;}
.phrn-body{padding:12px 20px 4px;font-size:13px;line-height:1.55;}
.phrn-body p{margin:0 0 12px;}
.phrn-foot{padding:12px 20px 18px;display:flex;justify-content:flex-end;}
.phrn-btn{padding:9px 17px;border-radius:7px;border:1px solid transparent;font-size:13px;font-weight:600;
 cursor:pointer;background:#2563eb;color:#fff;}
</style>
<script>
(function () {
    var CONFIG = {$config};

    function open() {
        if (document.querySelector('.phrn-backdrop')) {
            return;
        }

        var backdrop = document.createElement('div');
        backdrop.className = 'phrn-backdrop';
        backdrop.innerHTML =
            '<div class="phrn-modal" role="dialog" aria-modal="true" aria-labelledby="phrn-title">'
            + '<div class="phrn-head" id="phrn-title">PaymentHood refund</div>'
            + '<div class="phrn-body"><p></p></div>'
            + '<div class="phrn-foot"><button type="button" class="phrn-btn" id="phrn-close">Close</button></div>'
            + '</div>';
        // The message as text, never as markup.
        backdrop.querySelector('.phrn-body p').textContent = CONFIG.message;
        document.body.appendChild(backdrop);

        var close = function () {
            if (backdrop.parentNode) { backdrop.parentNode.removeChild(backdrop); }
        };

        var closeBtn = backdrop.querySelector('#phrn-close');
        closeBtn.addEventListener('click', close);
        document.addEventListener('keydown', function onEsc(event) {
            if (event.key === 'Escape') { close(); document.removeEventListener('keydown', onEsc); }
        });
        closeBtn.focus();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', open);
    } else {
        open();
    }
})();
</script>
HTML;
    } catch (\Throwable $e) {
        // A refund's notice must never take the admin area down.
        PaymentHoodHandler::safeLogModuleCall('admin_refund_notice_hook_error', [], [
            'error' => $e->getMessage(),
            'file'  => basename($e->getFile()),
            'line'  => $e->getLine(),
        ]);
        return '';
    }
});
