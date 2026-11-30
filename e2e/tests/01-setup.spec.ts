import { test, expect } from '@playwright/test';
import { AdminPage } from '../pages/AdminPage.js';
import { GatewayActivationPage } from '../pages/GatewayActivationPage.js';
import { cfg } from '../fixtures/config.js';
import { getGatewaySetting, isGatewayActivated } from '../utils/db.js';

/**
 * Step 1–3 of the user's goal: install the plugin on the local server and
 * complete the setup (activate the gateway and its connection addon, then connect
 * WHMCS to a PaymentHood license against the real sandbox).
 *
 * File installation itself is done by `npm run deploy` (copies plugin files into
 * WHMCS_ROOT). This spec drives the WHMCS-admin side of the setup.
 */
test.describe('Setup: install & connect PaymentHood gateway', () => {
  test('admin connects WHMCS to a PaymentHood license via PaymentHood Console (sandbox)', async ({ page }) => {
    const admin = new AdminPage(page);
    const connection = new GatewayActivationPage(page);

    await admin.login();
    await admin.activateGatewayModule();
    await admin.activateConnectAddon();

    // Start the connect in WHMCS, choose the license on the real PaymentHood console, come back.
    await connection.connect();

    // Confirm the connection in the UI: the license, and its two apps, as text.
    await expect(page.getByTestId('paymenthood-connected')).toBeVisible();
    await expect(page.getByTestId('paymenthood-license-id')).toHaveText(
      /^[0-9a-f]{8}-([0-9a-f]{4}-){3}[0-9a-f]{12}$/i,
    );
    await expect(page.getByTestId('paymenthood-live-app-id')).not.toBeEmpty();
    await expect(page.getByTestId('paymenthood-sandbox-app-id')).not.toBeEmpty();

    // And, if DB verification is enabled, confirm what was stored too.
    if (cfg.db.enabled) {
      expect(await isGatewayActivated(), 'tblpaymentgateways activated flag should be 1').toBe(true);
      expect(await getGatewaySetting('licenseId'), 'the stored license is the one the page shows').toBe(
        await connection.connectedLicenseId(),
      );
    }
  });
});
