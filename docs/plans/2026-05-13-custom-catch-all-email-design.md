# Custom Catch-All Email Design

## Goal

Let a gym choose the destination mailbox used by Mailcow catch-all provisioning for its custom domain.

## Current Flow

Custom-domain Mailcow provisioning creates a tenant domain, a default `reply@domain` mailbox, and a catch-all alias from `@domain` to `reply@domain`. Owner onboarding currently asks for a platform subdomain and managed sender prefix, but it does not let the gym choose the custom-domain catch-all inbox.

## Design

Add a catch-all inbox local-part input to the domain/email provisioning flow. The user enters a local part such as `hello`, `info`, or `members`; the UI shows the custom domain beside it so the choice reads as `hello@theirgym.com`. If the input is blank, provisioning keeps the existing `reply@domain` default.

`MailcowProvisioningService` will accept an optional catch-all local part for tenant-domain provisioning. It will normalize and validate the local part, ensure that mailbox is included in the created tenant mailboxes, and point the catch-all alias at the chosen mailbox. Provisioning metadata remains stored in `gym.settings.mailcow.provisioning.reply_mailbox` and `gym.settings.mailcow.provisioning.catch_all_alias.goto`, so existing inbound routing can keep using the same settings shape.

## Validation

The local part should be lowercase after normalization and only allow a conservative email-safe shape. Blank values fall back to the configured default `reply` local part.

## Testing

Tests should prove that:

- the onboarding screen renders a catch-all inbox field when a custom domain exists
- submitting a custom catch-all local part provisions the chosen mailbox
- the Mailcow catch-all alias points at the chosen mailbox
- blank input preserves the current `reply@domain` behavior
