# Sign-in Kiosk Setup and Pairing

Use this guide when preparing a new Sign-in kiosk device or re-pairing a replaced device.

## Step 1: Issue or confirm an active Sign-in terminal license

1. Open **[Terminals](/settings/kiosk/links)**.
2. Expand **Sign-in & Registration Terminal**.
3. If no license is active, click **Issue License**.
4. Confirm at least one **Active License & Setup** block is visible.

![Sign-in terminal active license setup](../assets/images/terminal-guides/terminal-signin-active-license-setup.png)

## Step 2: Launch the kiosk app on the device

1. Install the Gyms Software kiosk app on the kiosk device (or use browser kiosk mode).
2. Open the app and choose the Sign-in terminal flow.
3. Keep the app on the setup/scan screen.

## Step 3: Pair with the terminal link QR

1. In **Connection Details**, find the **Sign-in URL** row.
2. Click **Expand QR code**.
3. Scan the QR from the kiosk app to load the correct terminal URL.

![Sign-in URL QR preview](../assets/images/terminal-guides/terminal-signin-link-qr-preview.png)

## Step 4: Unlock the terminal with the kiosk secret

1. In **Connection Details**, copy the **Kiosk Secret** or open the secret QR.
2. Enter or scan that secret on the kiosk unlock screen.
3. Confirm the Sign-in home screen loads.

![Terminal connection details header](../assets/images/terminal-guides/terminal-signin-connection-details.png)
![Sign-in kiosk home](../assets/images/terminal-guides/kiosk-signin-home-options.png)

## Step 5: Set authentication and registration behavior

1. In the same terminal card, review **Authentication Methods**.
2. Enable the methods you want the kiosk to expose (**PIN**, **QR Code**, **Fingerprint**).
3. Review **Registration & Payments** options.
4. Click **Save Settings**.

![Authentication methods block](../assets/images/terminal-guides/terminal-signin-auth-methods-detailed.png)
![Registration and payment block](../assets/images/terminal-guides/terminal-signin-registration-payments.png)

## Step 6: Validate end-to-end

1. Perform one test sign-in on the kiosk.
2. Confirm the event appears in **[Monitoring station](/dashboard/activity)**.
3. If needed, rotate and re-pair from **[Terminals](/settings/kiosk/links)**.
