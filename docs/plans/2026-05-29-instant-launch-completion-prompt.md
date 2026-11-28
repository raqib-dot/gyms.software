# Instant Launch Completion Prompt Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Show a `done` user prompt as soon as a launch succeeds and generate a feedback email draft when hardware is required.

**Architecture:** Extend the existing launch status payload instead of adding a new endpoint. The polling Blade view consumes the new payload object, shows a stable prompt panel, and shortens active polling to make completion feel instant.

**Tech Stack:** Laravel 12, Blade, PHPUnit feature tests, vanilla JavaScript.

---

### Task 1: Add Failing Status API Coverage

**Files:**
- Modify: `tests/Feature/AdminServerNodeLaunchFeatureTest.php`

**Step 1:** Add a test asserting succeeded launch status JSON includes `completion_prompt.message = done` and no feedback email when no hardware is required.

**Step 2:** Add a test asserting a succeeded launch with `hardware_required = true` includes `completion_prompt.hardware_required = true`, a configured feedback recipient, and a mailto URL.

**Step 3:** Run `php artisan test tests/Feature/AdminServerNodeLaunchFeatureTest.php --filter=completion_prompt`.

### Task 2: Implement the Payload

**Files:**
- Modify: `app/Services/ServerNodeLaunchService.php`
- Modify: `config/mail.php`

**Step 1:** Add `completion_prompt` to `sanitizedStatusPayload()`.

**Step 2:** Add helpers for completion prompt creation, hardware detection, feedback email body, and mailto URL encoding.

**Step 3:** Add `mail.feedback.address` with `MAIL_FEEDBACK_ADDRESS` fallback.

**Step 4:** Re-run the targeted feature tests.

### Task 3: Wire the Launch Status UI

**Files:**
- Modify: `resources/views/admin/servers/launch-show.blade.php`

**Step 1:** Add a hidden completion prompt panel near the status card.

**Step 2:** Render `completion_prompt` during each poll, showing `done` and the generated email link when present.

**Step 3:** Reduce the non-terminal polling delay for active launches.

**Step 4:** Add a view assertion for the prompt container and run the targeted feature tests again.

### Task 4: Verify

**Files:**
- Run tests only.

**Step 1:** Run `php artisan test tests/Feature/AdminServerNodeLaunchFeatureTest.php`.

**Step 2:** Run `composer check:views`.
