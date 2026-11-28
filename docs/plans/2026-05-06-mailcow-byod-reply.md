# Mailcow BYOD Reply Routing Implementation Plan

**Goal:** Automatically provision Mailcow reply catch-all routing for gym BYOD custom domains and wire those domains into Reach conversations.

**Architecture:** Extend the existing Laravel Mailcow services. `MailcowProvisioningService` provisions domain/mailbox/catch-all, `ReachConversationRouteRegistry` maps custom domains to gyms, and `ReachConversationMailboxService` emits per-thread reply addresses on the tenant domain when catch-all is provisioned.

**Tech Stack:** Laravel 12, PHPUnit, Laravel HTTP fake, Eloquent JSON settings.

---

### Task 1: Mailcow Provisioning Shape

**Files:**
- Test: `tests/Feature/MailcowProvisioningServiceTest.php`
- Modify: `app/Services/MailcowProvisioningService.php`
- Modify: `config/services.php`
- Modify: `.env.master.example`
- Modify: `.env.slave.example`

**Step 1: Write the failing test**

Add a test that fakes Mailcow API responses and asserts provisioning a gym with `custom_domain = theirgym.com` sends:

- `POST /api/v1/add/domain`
- `POST /api/v1/add/mailbox` with `local_part=reply`
- `POST /api/v1/add/alias` with `address=@theirgym.com` and `goto=reply@theirgym.com`

Also assert the returned result includes `reply_mailbox` and `catch_all_alias`.

**Step 2: Run test to verify it fails**

Run: `php artisan test --filter=MailcowProvisioningServiceTest`

Expected: FAIL because the service does not create a catch-all alias or return those result keys yet.

**Step 3: Implement minimal service changes**

Update `MailcowProvisioningService` to normalize the reply local part, create `reply@domain`, create catch-all alias `@domain -> reply@domain`, and treat duplicate messages as success.

Add config defaults for `ms01.gym.software`, reply local part, catch-all toggle, and MX host.

**Step 4: Run test to verify it passes**

Run: `php artisan test --filter=MailcowProvisioningServiceTest`

Expected: PASS.

### Task 2: Tenant Route Registry

**Files:**
- Test: `tests/Feature/ReachConversationRouteRegistryTest.php`
- Modify: `app/Services/ReachConversationRouteRegistry.php`

**Step 1: Write the failing test**

Create an active gym with `custom_domain = theirgym.com` and provisioning metadata showing `mode = catch_all_domain`. Assert `resolveByRecipient('c-token@theirgym.com')` returns scope `gym`, the gym id, inbound domain `theirgym.com`, and inbound mode `catch_all_domain`.

**Step 2: Run test to verify it fails**

Run: `php artisan test --filter=ReachConversationRouteRegistryTest`

Expected: FAIL because the registry currently returns no gym routes.

**Step 3: Implement minimal route registry changes**

Populate the `gyms` route map from active gyms with custom domains and build gym routes using catch-all mode when provisioning metadata confirms it.

**Step 4: Run test to verify it passes**

Run: `php artisan test --filter=ReachConversationRouteRegistryTest`

Expected: PASS.

### Task 3: Outbound Reply Address

**Files:**
- Test: `tests/Feature/ReachConversationMailboxServiceTest.php`
- Modify: `app/Services/ReachConversationMailboxService.php`

**Step 1: Write the failing test**

Create a gym with `custom_domain = theirgym.com` and Mailcow provisioning status `provisioned`. Call `startOutboundThread` for that gym and assert the returned `reply_to` and conversation `recipient_email` end with `@theirgym.com`.

**Step 2: Run test to verify it fails**

Run: `php artisan test --filter=ReachConversationMailboxServiceTest`

Expected: FAIL because gym outbound currently uses mode `off` and no domain.

**Step 3: Implement minimal mailbox changes**

Resolve the gym by id. If the gym has a custom domain and provisioning metadata confirms catch-all mode, return catch-all inbound state using `alias_local_part@custom_domain`.

**Step 4: Run test to verify it passes**

Run: `php artisan test --filter=ReachConversationMailboxServiceTest`

Expected: PASS.

### Task 4: Admin Provision Button

**Files:**
- Test: `tests/Feature/AdminGymMailcowProvisioningButtonTest.php`
- Modify: `app/Http/Controllers/Admin/AdminGymController.php`
- Modify: `resources/views/admin/gyms/edit.blade.php`
- Modify: `routes/web.php`

**Step 1: Write the failing tests**

Assert the admin gym edit page shows a Step 2 Mailcow provisioning button for BYOD custom domains, and that posting to the provision route calls Mailcow, stores provisioning metadata, and redirects back to the edit page.

**Step 2: Implement the route, controller action, and UI**

Add `admin.gyms.mailcow.provision`, call `MailcowProvisioningService::provisionTenantDomain()`, sync the gym to its hosting node when needed, and display the current mailbox, catch-all alias, MX, DKIM, and status in the custom-domain setup area.

### Task 5: Verification

**Files:**
- Existing PHP and Blade files touched by previous tasks.

**Step 1: Run focused tests**

Run:

```bash
vendor/bin/phpunit --no-coverage tests/Feature/MailcowProvisioningServiceTest.php
vendor/bin/phpunit --no-coverage tests/Feature/ReachConversationRouteRegistryTest.php
vendor/bin/phpunit --no-coverage tests/Feature/ReachConversationMailboxServiceTest.php
vendor/bin/phpunit --no-coverage tests/Feature/AdminGymMailcowProvisioningButtonTest.php
```

Expected: PASS.

**Step 2: Run project checks**

Run:

```bash
composer test
```

Expected: PASS, or record any pre-existing failures with exact output.
