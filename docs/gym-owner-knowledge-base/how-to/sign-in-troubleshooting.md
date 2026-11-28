# Sign-in troubleshooting

Use this runbook when a member cannot sign in at the kiosk or when authentication behavior looks inconsistent.

## Deep links

- Monitoring station: [/dashboard/activity](/dashboard/activity)
- Edit member pattern: [/members/{member-id}/edit](/members/{member-id}/edit)
- Terminal authentication settings: [/settings/kiosk/links](/settings/kiosk/links)
- Support Tickets: [/support-tickets](/support-tickets)

## Steps

1. Open **Monitoring station** and inspect **Current Sign-In Verification** while the member retries the sign-in.

![Step 1: Watch current sign-in verification](../assets/images/how-to/troubleshoot-step-1-current-signin.png)

2. Check **Recent Sign-In History** for repeat failures (for example invalid PIN, QR mismatch, or fingerprint mismatch).

![Step 2: Review live sign-in history](../assets/images/how-to/troubleshoot-step-2-live-history.png)

3. Open the member edit screen and regenerate credentials from **Access Credentials** (for example, click **Generate PIN**).

![Step 3: Regenerate member credentials](../assets/images/how-to/troubleshoot-step-3-member-pin-reset.png)

4. Validate terminal method availability in **Sign-in & Registration Terminal** and click **Save Configuration** after any change.

![Step 4: Confirm terminal authentication method configuration](../assets/images/how-to/qr-step-3-terminal-auth-options.png)

## Escalation path

If the issue persists after credential reset and terminal verification, create a support ticket: [/support-tickets](/support-tickets).
