# Onboarding Step 4 Existing Provisioning Design

## Goal

Let owner onboarding Step 4 pass when the gym already has its platform domain and email inbox provisioned.

## Current Behavior

Step 4 always expects the owner to submit the subdomain and email form. The controller then calls the platform routing provisioner, the managed Mailcow sender provisioner, and, when a custom domain exists, tenant Mailcow catch-all provisioning. If those resources already exist in gym settings, the step still does not mark itself complete automatically.

## Design

Step 4 should derive completion from existing provisioning state before asking the owner to reprovision anything. A gym can pass Step 4 when:

- `gym.subdomain` exists
- `settings.mail.managed_sender.status` is `provisioned`
- `settings.mail.managed_sender.address` exists
- if `gym.custom_domain` exists, `settings.mailcow.provisioning.status` is `provisioned` and a catch-all destination mailbox exists

When these conditions are true, the controller should update `settings.owner_onboarding_wizard.domain_email` with the same summary fields used by a fresh provisioning run: `completed`, `subdomain`, `hostname`, `sender_email`, optional `catch_all_mailbox`, and `completed_at`.

If the owner submits Step 4 while the resources already exist, the controller should skip external Cloudflare/Mailcow calls and just persist the completed wizard state. If anything is missing, the current provisioning behavior remains unchanged.

## Testing

Tests should prove that:

- showing the onboarding page auto-completes Step 4 when platform sender and catch-all inbox are already provisioned
- submitting Step 4 skips external provisioners when existing provisioning satisfies the step
- the existing fresh provisioning tests still pass
