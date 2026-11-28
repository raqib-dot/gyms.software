# Terminals & Kiosks

Every kiosk view in Gyms Software is controlled by a terminal license. Manage all terminal licensing, pairing, and behavior in **[Terminals](/settings/kiosk/links)**.

## Recommended setup flow for any terminal

1. Open **[Terminals](/settings/kiosk/links)**.
2. Expand the terminal card you want to configure.
3. Click **Issue License** if no active license exists.
4. On your kiosk device, install and launch the Gyms Software kiosk app (or open the generated terminal URL in browser kiosk mode).
5. In **Connection Details**, click **Expand QR code** and scan the terminal link QR in the kiosk app.
6. Complete unlock using the terminal **Kiosk Secret** (enter manually or scan the secret QR).
7. Configure terminal options and click **Save Settings**.
8. Validate with one live sign-in/check-out/registration event.

![Connection Details for terminal pairing](./assets/images/terminal-guides/terminal-signin-connection-details.png)
![Sign-in terminal launch QR preview](./assets/images/terminal-guides/terminal-signin-link-qr-preview.png)
![Sign-in terminal settings blocks](./assets/images/terminal-guides/terminal-signin-active-license-setup.png)
![Live Sign-in kiosk home after pairing](./assets/images/terminal-guides/kiosk-signin-home-options.png)

## Terminal type comparison

| Terminal Type | Primary Use | Typical Launch URL |
| --- | --- | --- |
| **[Sign-in & Registration](/settings/kiosk/links#signin-and-registration-terminal)** | Member sign-in plus optional registration entry point | `/kiosk/{token}` |
| **[Sign-out](/settings/kiosk/links#signout-terminal)** | Member sign-out flow and optional feedback routing | `/kiosk/{token}/checkout` |
| **[Registration](/settings/kiosk/links#registration-terminal)** | Dedicated member and visitor registration | `/kiosk/{token}/registration` |
| **[Classes](/settings/kiosk/links#classes-terminal)** | Member class browse/book kiosk | `/kiosk/{token}/classes` |
| **[POS](/settings/kiosk/links#pos-terminal)** | Reception checkout terminal | `/kiosk/{token}/pos` |

## Sign-in & Registration terminal settings

Use **[Sign-in & Registration Terminal](/settings/kiosk/links#signin-and-registration-terminal)** for your main entrance kiosk.

1. Review **Authentication Methods** for **PIN**, **QR Code**, and **Fingerprint**.
2. Review **Registration & Payments** for fingerprint pre-check, fingerprint collection, OTP, and payment behavior.
3. Click **Save Settings** after each change.

![Sign-in authentication methods](./assets/images/terminal-guides/terminal-signin-auth-methods-detailed.png)
![Registration and payment settings](./assets/images/terminal-guides/terminal-signin-registration-payments.png)

## Other terminal types

Use **[Sign-out Terminal](/settings/kiosk/links#signout-terminal)** for check-out flows.

![Sign-out terminal summary](./assets/images/terminal-guides/terminal-signout-summary.png)

Use **[Registration Terminal](/settings/kiosk/links#registration-terminal)** for self-service onboarding.

![Registration terminal summary](./assets/images/terminal-guides/terminal-registration-summary.png)

Use **[Classes Terminal](/settings/kiosk/links#classes-terminal)** for class booking workflows.

![Classes terminal summary](./assets/images/terminal-guides/terminal-classes-summary.png)

Use **[POS Terminal](/settings/kiosk/links#pos-terminal)** for front desk sales and checkout.

![POS terminal summary](./assets/images/terminal-guides/terminal-pos-summary.png)

## Dedicated kiosk view articles

- [Sign-in Kiosk Setup and Pairing](./terminal-guides/sign-in-kiosk-setup-and-pairing.md)
- [Kiosk Front-End Views (PIN, QR, Fingerprint, Member Registration, Visitor Entry)](./terminal-guides/kiosk-front-end-views.md)

## Final validation checklist

1. Confirm license is active in **[Terminals](/settings/kiosk/links)**.
2. Confirm the kiosk launches the expected screen.
3. Confirm activity is recorded in **[Monitoring station](/dashboard/activity)**.
