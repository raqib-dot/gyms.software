# Owner Website Expression Editor Implementation Plan

> **For Claude:** REQUIRED SUB-SKILL: Use superpowers:executing-plans to implement this plan task-by-task.

**Goal:** Build a safe, Expression Web-inspired editor inside `/settings/website` so gym owners can edit custom website sections with a page list, toolbar, live preview, and inspector.

**Architecture:** Keep the existing Laravel Blade form and Alpine-powered settings surface. Reuse the current safe HTML storage fields and server sanitizer, then add a sandboxed iframe preview so unsaved owner HTML can be viewed without executing scripts in the settings page.

**Tech Stack:** Laravel Blade, PHP feature tests, Alpine.js, Tailwind CSS, Vite.

---

### Task 1: Add Editor Contract Test

**Files:**
- Modify: `tests/Feature/SettingsWebsiteConfigurationTest.php`

**Step 1: Write the failing test**

Add assertions to `test_website_settings_page_exposes_safe_html_section_editor` for the visual editor shell:

```php
$response->assertSee('data-website-visual-editor="1"', false);
$response->assertSee('data-website-editor-toolbar="1"', false);
$response->assertSee('data-website-editor-canvas="1"', false);
$response->assertSee('data-website-editor-inspector="1"', false);
$response->assertSee(':srcdoc="websiteEditorPreviewDocument(websiteEditorPage)"', false);
$response->assertSee('sandbox=""', false);
```

**Step 2: Run test to verify it fails**

Run: `php artisan test --no-coverage tests/Feature/SettingsWebsiteConfigurationTest.php --filter=website_settings_page_exposes_safe_html_section_editor`

Expected: FAIL because the Expression-style editor shell does not exist yet.

### Task 2: Add Alpine Editor Helpers

**Files:**
- Modify: `resources/js/settings/website-media-studio.js`

**Step 1: Implement editor state**

Add `websiteEditorMode`, `websiteEditorDevice`, `websiteEditorPage`, and normalized page metadata from `config.editorPages`.

**Step 2: Implement preview helpers**

Add methods for page labels, active textarea IDs, reading current HTML, generating sandboxed `srcdoc`, changing modes/devices/pages, and inserting safe snippets into the active textarea.

**Step 3: Verify JavaScript build**

Run: `npm run build`

Expected: Vite build succeeds.

### Task 3: Replace Plain HTML Grid With Editor Surface

**Files:**
- Modify: `resources/views/settings/website.blade.php`

**Step 1: Pass page metadata to Alpine config**

Add `editorPages` to `$mediaStudioConfig`.

**Step 2: Build the editor shell**

Replace the current custom HTML card grid with:

- Top toolbar: save, page/mode/device controls.
- Left page list: Home, Classes, Memberships, Contact.
- Center canvas: sandboxed iframe preview in design/split mode and code editor in code/split mode.
- Right inspector: show toggle, snippet buttons, active page textarea, saved preview.

Keep existing form field names:

```html
custom_sections[home][enabled]
custom_sections[home][html]
```

**Step 3: Verify feature test**

Run: `php artisan test --no-coverage tests/Feature/SettingsWebsiteConfigurationTest.php --filter=website_settings_page_exposes_safe_html_section_editor`

Expected: PASS.

### Task 4: Regression Verification

**Files:**
- Existing touched files only.

**Step 1: Run focused website settings tests**

Run:

```bash
php artisan test --no-coverage tests/Feature/SettingsWebsiteConfigurationTest.php --filter='website_settings_page_lists|safe_html_section_editor|custom_html_sections_are_sanitized|template_picker_has_mobile_optimized_selection_and_save_controls|template_picker_cards_update_selection_reactively_when_clicked'
```

**Step 2: Run tenant rendering tests**

Run:

```bash
php artisan test --no-coverage tests/Feature/TenantWebsiteTemplateRenderingTest.php --filter='published_tenant_root_renders_selected_template_homepage|published_tenant_homepage_renders_sanitized_owner_custom_html_sections|published_tenant_can_render_classes_memberships_and_contact_pages|strength_template_header_uses_mobile_safe_menu_layout'
```

**Step 3: Run frontend build and diff checks**

Run:

```bash
npm run build
git diff --check
```

Expected: All commands exit 0.
