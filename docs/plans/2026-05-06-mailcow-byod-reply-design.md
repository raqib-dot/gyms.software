# Mailcow BYOD Reply Routing Design

## Goal

Provision Mailcow automatically for each gym custom domain so inbound replies reach the Reach conversations inbox.

## Scope

When a gym has a BYOD custom domain, such as `theirgym.com`, the platform should provision Mailcow for that domain on `ms01.gym.software`, create `reply@theirgym.com`, add a catch-all alias for the domain, and route inbound Mailcow webhook deliveries into the correct gym inbox.

Platform mail remains anchored on `gyms.software`.

## Architecture

The existing inbound pipeline already accepts Mailcow webhooks at `/api/internal/mailcow/inbound`, stores raw MIME, resolves a route, and queues `ProcessReachInboundEmailJob`. The implementation should extend the missing route/provisioning layer rather than replace that pipeline.

Provisioning remains in `App\Services\MailcowProvisioningService`. It should be idempotent and safe to run when a gym is created or when `custom_domain` changes. The service should create the Mailcow domain, create the tenant reply mailbox, create a catch-all alias `@domain -> reply@domain`, fetch DKIM, and store status in `gyms.settings.mailcow.provisioning`.

Admins can also trigger the same provisioning path from Step 2 of the gym custom-domain setup screen. The button is useful for BYOD domains that are added before API credentials are ready, or when a failed provisioning attempt needs to be retried after DNS or Mailcow access is fixed.

Routing belongs in `App\Services\ReachConversationRouteRegistry`. Tenant routes should be built from active gyms with `custom_domain` values and Mailcow provisioning metadata. A recipient like `c-token@theirgym.com` or `reply@theirgym.com` should resolve to that gym.

Outbound conversation reply addresses should use per-thread local parts on the tenant BYOD domain when the gym has Mailcow catch-all mode available. That keeps conversation matching reliable without needing to create Mailcow aliases for each conversation.

## Data Flow

1. Gym custom domain is saved.
2. `Gym` model calls `MailcowProvisioningService::autoProvisionTenantDomain`.
3. Mailcow API receives idempotent create requests for the domain, `reply` mailbox, and catch-all alias.
4. Provisioning metadata is saved under the gym settings JSON.
5. Reach outbound messages for that gym get reply-to addresses like `c-token@theirgym.com`.
6. Mailcow catches inbound mail for the domain and posts raw MIME to the existing webhook.
7. The route registry maps the recipient domain to the gym.
8. `ProcessReachInboundEmailJob` persists the message into the conversation inbox.

## Error Handling

Mailcow API failures should not block gym saves. Auto-provisioning records a failed status with the error message and timestamp.

Duplicate Mailcow domain/mailbox/alias responses are treated as success so provisioning can be retried safely.

If a domain is missing or provisioning is disabled, auto-provisioning is skipped and records no destructive change.

## Configuration

Default Mailcow host/MX should be `ms01.gym.software`. API credentials must remain secret and be supplied through environment or encrypted settings, never hard-coded.

## Testing

Add focused tests around:

- provisioning creates `reply@domain` and `@domain -> reply@domain`
- route registry resolves a BYOD domain to the owning gym
- outbound conversations use the BYOD catch-all domain for reply addresses
- admin Step 2 can manually provision and persist Mailcow reply inbox metadata
