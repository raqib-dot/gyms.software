# Authentication & Access

Use this guide to control member authentication methods, biometric setup, and live verification.

## Configure authentication methods at terminal level

Authentication options are controlled in **[Terminals](/settings/kiosk/links)**, especially under **Sign-in & Registration Terminal**.

![Terminal authentication options](./assets/images/terminal-guides/terminal-signin-auth-options.png)

1. Open **[Terminals](/settings/kiosk/links)**.
2. Expand **Sign-in & Registration Terminal**.
3. Enable or disable methods (PIN, QR, Fingerprint) as needed.
4. Click **Save Configuration**.

## What each authentication method looks like on kiosk

### PIN entry

![PIN kiosk entry screen](./assets/images/terminal-guides/kiosk-pin-entry-screen.png)

### QR entry

![QR kiosk entry screen](./assets/images/terminal-guides/kiosk-qr-entry-screen.png)

### Fingerprint entry

![Fingerprint kiosk entry screen](./assets/images/terminal-guides/kiosk-fingerprint-entry-screen.png)

## PIN and QR access controls

Member-level PIN and QR details are managed from member records in **[All Members](/members)**.

### PIN management

![PIN management](./assets/images/member-management/member-edit-pin-management.png)

Use the member edit screen to generate or reset PIN values when a member cannot authenticate.

### QR management

![QR management](./assets/images/member-management/member-profile-qr-card.png)

Use the member profile QR card to regenerate QR credentials if scans fail or credentials need rotation.

## Fingerprint biometric access

> **Note:** Fingerprint biometric authentication requires the **Plus Subscription**. If you do not see this option, navigate to **[Settings > Billing](/settings/billing)** to upgrade your plan.

First, confirm package eligibility in **[Billing](/settings/billing)**.

![Billing plan comparison](./assets/images/authentication-access/billing-plan-comparison.png)

If required, choose an upgrade option in **[Billing](/settings/billing)**.

![Billing upgrade paths](./assets/images/authentication-access/billing-upgrade-paths.png)

Then configure biometric engine connectivity in **[Integrations](/settings/integrations)**.

![Biometric integration settings](./assets/images/authentication-access/integrations-biometric-engine.png)

## Live verification and issue detection

Use **[Monitoring station](/dashboard/activity)** to confirm authentication events in real time.

### Current verification

![Current sign-in verification](./assets/images/authentication-access/activity-current-signin.png)

### Recent history

![Live sign-in history](./assets/images/authentication-access/activity-live-signin-history.png)

### Previous sign-in reference

![Previous sign-in](./assets/images/authentication-access/activity-previous-signin.png)

## Operational best practices

1. Keep only necessary authentication methods enabled.
2. Reset member credentials immediately when authentication fails.
3. Re-test at kiosk after every terminal or integration change.
4. Confirm outcomes in **[Monitoring station](/dashboard/activity)**.
