# How to configure a QR Code for member authentication

Use this guide to issue or refresh member QR credentials and verify that the kiosk can accept QR-based sign-ins.

## Deep links

- Members directory: [/members](/members)
- Member profile pattern: [/members/{member-id}](/members/{member-id})
- Terminal authentication settings: [/settings/kiosk/links](/settings/kiosk/links)

## Steps

1. Open **All Members** and select the member profile you want to configure.

![Step 1: Open the member directory and select a member](../assets/images/how-to/qr-step-1-members-directory.png)

2. In the member profile, find **Sign-in QR Code** and either copy the payload or click **Regenerate QR**.

![Step 2: Use the Sign-in QR Code card on the member profile](../assets/images/how-to/qr-step-2-member-qr-card.png)

3. Go to **Terminals** and confirm QR is enabled inside the Sign-in terminal authentication methods, then click **Save Configuration**.

![Step 3: Confirm QR is enabled in terminal authentication methods](../assets/images/how-to/qr-step-3-terminal-auth-options.png)

## Validation check

- Perform a live scan at the kiosk terminal.
- Confirm the event appears in [/dashboard/activity](/dashboard/activity).
