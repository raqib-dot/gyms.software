# How to add and configure a fingerprint reader

Use this workflow to enable biometric authentication end-to-end: subscription entitlement, integration settings, terminal methods, and member enrollment.

> Note: Fingerprint biometric authentication requires the Plus Subscription. If you do not see this option, navigate to Settings > Billing to upgrade your plan.

## Deep links

- Billing: [/settings/billing](/settings/billing)
- Integrations: [/settings/integrations](/settings/integrations)
- Terminal authentication settings: [/settings/kiosk/links](/settings/kiosk/links)
- Member edit pattern: [/members/{member-id}/edit](/members/{member-id}/edit)

## Steps

1. Open **Billing** and confirm your active package includes biometric/fingerprint capability.

![Step 1: Verify biometric support in plan comparison](../assets/images/how-to/fingerprint-step-1-billing-plan-comparison.png)

2. In **Integrations**, configure **Biometric URL** and **Biometric API Key**, then click **Save**.

![Step 2: Configure biometric integration settings](../assets/images/how-to/fingerprint-step-2-biometric-integration.png)

3. In **Terminals**, enable **Fingerprint** in Sign-in authentication methods, then click **Save Configuration**.

![Step 3: Enable fingerprint in terminal authentication methods](../assets/images/how-to/fingerprint-step-3-terminal-auth-options.png)

4. Open the member edit page and use the **Fingerprint** card to enroll or re-enroll the member template.

![Step 4: Enroll fingerprint from member edit](../assets/images/how-to/fingerprint-step-4-member-enrollment.png)

## Validation check

- Ask the member to authenticate once at the kiosk.
- Confirm the result in [/dashboard/activity](/dashboard/activity).
