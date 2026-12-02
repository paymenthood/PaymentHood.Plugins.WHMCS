import { Page, expect } from '@playwright/test';
import { cfg, CONNECT_ADDON } from '../fixtures/config.js';

/**
 * WHMCS admin area: login, activate the PaymentHood gateway and its connection addon, and read order status.
 *
 * NOTE: WHMCS admin markup is fairly stable across versions, but selectors here
 * are best-effort. If your build differs, run `npx playwright codegen <adminURL>`
 * to capture exact selectors and adjust the few marked spots.
 */
export class AdminPage {
  constructor(private readonly page: Page) {}

  async login(): Promise<void> {
    await this.page.goto(`${cfg.whmcs.adminURL}/login.php`, { waitUntil: 'domcontentloaded' });
    await this.page.fill('#username, input[name="username"]', cfg.whmcs.adminUser);
    await this.page.fill('#password, input[name="password"]', cfg.whmcs.adminPass);
    await this.page.click('#login, button[type="submit"], input[type="submit"]');
    // Admin dashboard / sidebar present once logged in.
    await expect(this.page.locator('#header, .navbar, #main-menu')).toBeVisible({ timeout: 30_000 });
  }

  /**
   * Activate the PaymentHood gateway module if it isn't already.
   * Goes to System Settings > Payment Gateways > All Payment Gateways.
   */
  async activateGatewayModule(): Promise<void> {
    await this.page.goto(`${cfg.whmcs.adminURL}/configgateways.php`, { waitUntil: 'domcontentloaded' });

    // The "All Payment Gateways" tab lists every available module with an Activate link.
    const allTab = this.page.getByRole('link', { name: /all payment gateways/i });
    if (await allTab.count()) {
      await allTab.first().click();
    }

    // Already active? The visible gateways table will contain "PaymentHood".
    const activeRow = this.page.locator('tr', { hasText: /paymenthood/i });
    if (await activeRow.count()) {
      // Could be in the active list already; nothing to do for module activation.
      return;
    }

    // Otherwise click the Activate control next to PaymentHood in the all-gateways grid.
    // WHMCS renders these as cards/links named after the gateway.
    const activateLink = this.page.getByRole('link', { name: /paymenthood/i }).first();
    await activateLink.click();
    await this.page.getByRole('button', { name: /activate/i }).first().click().catch(() => {});
  }

  /**
   * Activate the "PaymentHood Connection" addon module if it isn't already, and
   * give the Full Administrator role access to it (System Settings > Addon
   * Modules). Its admin page is where WHMCS is connected to a PaymentHood project.
   *
   * WHMCS renders one row per addon: an anchor <a name="MODULE">, the buttons
   * #MODULE_disable / #MODULE_configure, and an inline settings form in
   * <td id="MODULEconfig"> whose access checkboxes are named access[MODULE][roleId].
   */
  async activateConnectAddon(): Promise<void> {
    await this.page.goto(`${cfg.whmcs.adminURL}/configaddonmods.php`, { waitUntil: 'domcontentloaded' });

    // The named anchor is an empty element: wait for it to be there, not to be visible.
    const anchor = this.page.locator(`a[name="${CONNECT_ADDON}"]`).first();
    await anchor.waitFor({ state: 'attached', timeout: 15_000 });

    if (!(await this.page.locator(`#${CONNECT_ADDON}_disable`).count())) {
      await Promise.all([
        this.page.waitForLoadState('domcontentloaded'),
        anchor.locator('xpath=ancestor::tr[1]').locator('input[value="Activate"]:not([disabled])').click(),
      ]);
      await this.page.locator(`#${CONNECT_ADDON}_configure`).waitFor({ timeout: 15_000 });
    }

    const settings = this.page.locator(`#${CONNECT_ADDON}config`);
    if (!(await settings.isVisible())) {
      await this.page.locator(`#${CONNECT_ADDON}_configure`).click();
      await settings.waitFor({ state: 'visible', timeout: 10_000 });
    }

    // Access Control: role 1 is "Full Administrator".
    const fullAdministrator = this.page.locator(`input[type="checkbox"][name="access[${CONNECT_ADDON}][1]"]`);
    if (!(await fullAdministrator.isChecked())) {
      await fullAdministrator.check();
      await Promise.all([
        this.page.waitForLoadState('domcontentloaded'),
        settings.locator('input[type="submit"], button[type="submit"]').first().click(),
      ]);
    }
  }

  /** Direct link to the PaymentHood gateway settings page (sandbox mode, checkout message, connection status). */
  async openGatewaySettings(): Promise<void> {
    await this.page.goto(`${cfg.whmcs.adminURL}/configgateways.php`, { waitUntil: 'domcontentloaded' });
    const link = this.page.getByRole('link', { name: /paymenthood/i }).first();
    if (await link.count()) {
      await link.click();
    }
  }

  /**
   * Read the order status WHMCS recorded for a given invoice via the admin orders list.
   * Used as a UI cross-check of the DB assertion.
   */
  async getOrderStatusForInvoice(invoiceId: number): Promise<string | null> {
    // Orders list filtered — fall back to scanning. Admin order detail is reachable
    // from the invoice page "Related Order" link in most themes.
    await this.page.goto(`${cfg.whmcs.adminURL}/invoices.php?action=edit&id=${invoiceId}`, {
      waitUntil: 'domcontentloaded',
    });
    const statusBadge = this.page.locator('text=/Active|Pending|Cancelled|Fraud/i').first();
    if (await statusBadge.count()) {
      return (await statusBadge.innerText()).trim();
    }
    return null;
  }
}
