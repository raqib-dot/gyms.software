# How to set up a Sign-in kiosk terminal

Use this guide to pair a physical kiosk device to your Sign-in terminal, unlock it, and confirm member entry is live.

## Step 1: Open the terminal setup

1. Open **[Terminals](/settings/kiosk/links)**.
2. Expand **Sign-in & Registration Terminal**.
3. Confirm you have at least one active license, or click **Issue License**.

![Sign-in terminal active license setup](../assets/images/terminal-guides/terminal-signin-active-license-setup.png)

## Step 2: Launch your kiosk app/device

1. Install and open the Gyms Software kiosk app on the kiosk device.
2. Select the Sign-in setup flow inside the app.
3. Keep the device ready to scan a QR code.

## Step 3: Pair the device to the Sign-in URL

1. In **Connection Details**, click **Expand QR code** on the **Sign-in URL** row.
2. Scan that QR in the kiosk app.

![Sign-in URL QR preview](../assets/images/terminal-guides/terminal-signin-link-qr-preview.png)

## Step 4: Unlock with kiosk secret

1. Back in **[Terminals](/settings/kiosk/links)**, copy the **Kiosk Secret** or open its QR.
2. Enter or scan the secret on the kiosk unlock screen.
3. Confirm the kiosk reaches the Sign-in home view.

![Sign-in kiosk home](../assets/images/terminal-guides/kiosk-signin-home-options.png)

## Step 5: Configure entry behavior

1. In **Authentication Methods**, enable the entry modes you want to support.
2. In **Registration & Payments**, set registration rules for your kiosk.
3. Click **Save Settings**.

![Authentication methods block](../assets/images/terminal-guides/terminal-signin-auth-methods-detailed.png)
![Registration and payment block](../assets/images/terminal-guides/terminal-signin-registration-payments.png)

## Step 6: Validate front-end flows

1. Test **PIN** entry.
2. Test **QR** entry.
3. Test **Fingerprint** entry if enabled.
4. Test **Start registration** and confirm **Member registration** and **Visitor entry** cards appear.
5. Confirm events in **[Monitoring station](/dashboard/activity)**.

![PIN entry view](../assets/images/terminal-guides/kiosk-pin-entry-screen.png)
![QR entry view](../assets/images/terminal-guides/kiosk-qr-entry-screen.png)
![Fingerprint entry view](../assets/images/terminal-guides/kiosk-fingerprint-entry-screen.png)
![Member and visitor registration choices](../assets/images/terminal-guides/kiosk-registration-choice-member-visitor.png)
