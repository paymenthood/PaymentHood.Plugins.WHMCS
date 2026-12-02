import { Page, expect } from '@playwright/test';
import { cfg, CONNECT_ADDON } from '../fixtures/config.js';

/**
 * Drives the connect of this WHMCS to a PaymentHood project.
 *
 * The plugin's connection page (the admin page of its "PaymentHood Connection"
 * addon) sends the browser to the PaymentHood Console's /connect page (real
 * sandbox login). There the merchant signs in, chooses one of their projects (or
 * makes their first) and confirms, and the console sends the browser back to the
 * connection page with a code the plugin trades for the project's two app keys.
 *
 * The PaymentHood Console is EXTERNAL and not part of this repo. Its connect page
 * has stable test ids:
 *   connect-project-{projectId}   radio of one of the merchant's projects
 *   connect-project-new           radio of "a new project"
 *   connect-new-project-name      name field of the new project
 *   connect-submit, connect-cancel
 * Its sign-in form has none, so those selectors stay deliberately generic. If the
 * sign-in fails, record the real flow with:  npx playwright codegen <console-url>
 * and tighten loginToConsoleIfNeeded().
 */
export class GatewayActivationPage {
  constructor(private readonly page: Page) {}

  /** Opens the plugin's connection page in the WHMCS admin. */
  async open(): Promise<void> {
    await this.page.goto(`${cfg.whmcs.adminURL}/addonmodules.php?module=${CONNECT_ADDON}`, {
      waitUntil: 'domcontentloaded',
    });
    await expect(
      this.page.getByTestId('paymenthood-connect'),
      'Connect button on the PaymentHood Connection page (is the addon active, with access for this admin?)',
    ).toBeVisible();
  }

  /** True when the connection page shows a connected project. */
  async isConnected(): Promise<boolean> {
    return (await this.page.getByTestId('paymenthood-connected').count()) > 0;
  }

  /** The id of the connected project, as the connection page shows it. */
  async connectedProjectId(): Promise<string> {
    return (await this.page.getByTestId('paymenthood-project-id').innerText()).trim();
  }

  /**
   * Press the connect button, complete the merchant login and the choice of a
   * project on the PaymentHood Console, and wait for the redirect back into WHMCS.
   */
  async connect(): Promise<void> {
    await this.open();
    if (await this.isConnected()) return;

    await this.page.getByTestId('paymenthood-connect').click();

    // We are now leaving WHMCS for the PaymentHood Console (external origin).
    await this.page.waitForURL((url) => !url.href.startsWith(cfg.whmcs.baseURL), {
      timeout: 60_000,
      waitUntil: 'commit',
    });
    await this.loginToConsoleIfNeeded();
    await this.chooseProjectAndConfirm();

    // Back in WHMCS: the connection page, at its clean address, says how it went.
    await this.page.waitForURL(new RegExp(`addonmodules\\.php\\?module=${CONNECT_ADDON}&paymenthood_notice=`, 'i'), {
      timeout: 60_000,
    });
    expect(this.page.url(), 'no code and no state is left in the address bar').not.toMatch(
      /authorizationCode|paymenthood_state|projectId/i,
    );
    await expect(this.page.getByTestId('paymenthood-notice')).toContainText(/now connected/i, { timeout: 30_000 });
    await expect(this.page.getByTestId('paymenthood-connected')).toBeVisible();

    if (cfg.paymenthood.projectId) {
      expect((await this.connectedProjectId()).toLowerCase()).toBe(cfg.paymenthood.projectId.toLowerCase());
    }
  }

  // --- External PaymentHood Console steps ------------------------------------

  /** The console shows its connect page at once when the merchant has a session, else its sign-in form. */
  private async loginToConsoleIfNeeded(): Promise<void> {
    const connectSubmit = this.page.getByTestId('connect-submit');
    const emailField = this.page.locator('input[type="email"], input[name="email"], input[name="username"]').first();
    await expect(connectSubmit.or(emailField).first(), 'console connect page or sign-in form').toBeVisible({
      timeout: 60_000,
    });
    if (await connectSubmit.isVisible()) return;

    await emailField.fill(cfg.paymenthood.merchantEmail);
    const passwordField = this.page.locator('input[type="password"], input[name="password"]').first();
    if (!(await passwordField.isVisible().catch(() => false))) {
      // A sign-in in two steps asks for the password after the email.
      await this.page.getByRole('button', { name: /continue|next|sign in|log in|login/i }).first().click();
    }
    await passwordField.fill(cfg.paymenthood.merchantPass);
    await this.page.getByRole('button', { name: /sign in|log in|login|continue/i }).first().click();
  }

  /**
   * On the console's /connect page: choose the project and confirm.
   *
   * With PH_PROJECT_ID set, that project is chosen; with PH_NEW_PROJECT_NAME set, a
   * new project of that name is made. With neither, the console's own choice
   * stands: the merchant's newest project, or, when they have none yet, a first
   * project named after this shop.
   */
  private async chooseProjectAndConfirm(): Promise<void> {
    const connectSubmit = this.page.getByTestId('connect-submit');
    await expect(connectSubmit, "Connect button on the console's connect page").toBeVisible({ timeout: 60_000 });
    expect(new URL(this.page.url()).pathname, "the console's connect page").toBe('/connect');

    if (cfg.paymenthood.projectId) {
      // The console writes a project id in lower case.
      await this.page.getByTestId(`connect-project-${cfg.paymenthood.projectId.toLowerCase()}`).check();
    } else if (cfg.paymenthood.newProjectName) {
      await this.page.getByTestId('connect-project-new').check();
      // The test id may sit on the field's <input> or on an element around it.
      await this.page
        .locator('input[data-testid="connect-new-project-name"], [data-testid="connect-new-project-name"] input')
        .first()
        .fill(cfg.paymenthood.newProjectName);
    }

    await connectSubmit.click();
  }
}
