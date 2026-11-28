# Localization Workflow

## Goal
Keep shared UI labels stable and make page copy easy to edit.

## Structure
- Shared/system labels: `lang/{locale}/settings.php`, `common.php`, `actions.php`, etc.
- Page-specific copy: `lang/{locale}/pages/<page_name>.php`

Example for Integrations page:
- `lang/en/pages/settings_integrations.php`
- `lang/es/pages/settings_integrations.php`
- `lang/pt_BR/pages/settings_integrations.php`

## How To Edit Page Text
1. Open the page file for your locale (for example `lang/en/pages/settings_integrations.php`).
2. Change the text value only.
3. Keep key names unchanged unless you are updating Blade references too.

Blade usage pattern:
```blade
{{ __('pages/settings_integrations.title') }}
{{ __('pages/settings_integrations.metrics.member_payments') }}
```

## How To Add A New Page
1. Create `lang/en/pages/<new_page>.php`.
2. Copy it to each supported locale directory under `lang/{locale}/pages/`.
3. Wire the page Blade to `__('pages/<new_page>...')` keys.
4. Replace placeholder translations later per locale.

## Recommended Rule
- Put high-change marketing/page copy in `pages/*`.
- Keep reusable/stable labels in grouped core files (`common`, `settings`, `actions`, etc.).
