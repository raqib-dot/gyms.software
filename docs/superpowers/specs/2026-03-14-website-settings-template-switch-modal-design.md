# Website Settings Template Switch Modal Design

## Goal

Move template switching out of the main `/settings/website` workspace so the page primarily edits the currently active template's content, images, pages, and publish state.

## Approved Behavior

- The main page focuses on the current template, not the full template gallery.
- Template switching happens in a separate modal.
- Choosing a template inside the modal does not apply it immediately.
- The owner must click `Apply template` to update the editing workspace.
- Existing content, page toggles, and image assignments remain in place when the template changes.

## UI Shape

- `Overview` becomes a current-theme control surface:
  - current template name
  - current template preview
  - summary/highlights
  - `Change template` action
- The template gallery moves into a modal with:
  - current selection state
  - pending candidate state
  - `Cancel` and `Apply template` actions
- The form keeps a single authoritative `template_key` value for submit.

## Alpine State

- `selectedTemplateKey`: the currently applied editing template
- `pendingTemplateKey`: the template currently selected inside the modal
- `templateModalOpen`: modal visibility

## Interaction Rules

- Opening the modal seeds `pendingTemplateKey` from `selectedTemplateKey`
- Clicking cards only changes `pendingTemplateKey`
- Clicking `Apply template` copies `pendingTemplateKey` to `selectedTemplateKey`
- Clicking `Cancel` closes the modal without changing `selectedTemplateKey`
- Existing media assignments are preserved

## Testing

- Render test should verify:
  - template switch modal markup exists
  - `Change template` trigger exists
  - `template_key` is no longer presented as the main page radio grid
