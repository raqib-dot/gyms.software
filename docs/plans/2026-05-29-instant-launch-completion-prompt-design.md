# Instant Launch Completion Prompt Design

## Goal

When a server node launch finishes, the operator should see an immediate user-facing `done` prompt on the launch status page. If the launch data indicates hardware is required, the page should also generate a feedback email draft.

## Approach

The launch status API remains the source of truth. `ServerNodeLaunchService::sanitizedStatusPayload()` will add a `completion_prompt` object only for succeeded launches. The Blade polling UI will render that object inline, keep the existing diagnostic/status display, and poll running launches more frequently so the prompt appears quickly without introducing a new realtime transport.

## Hardware Feedback

Hardware requirements are detected from explicit launch payload flags such as `hardware_required`, `requires_hardware`, `needs_hardware`, or non-empty hardware requirement fields. When hardware is required, the API returns a generated mailto draft addressed to a configurable feedback address.

## Testing

Feature tests cover the status API contract for both normal completion and hardware-required completion. The view includes a stable prompt container and client-side rendering reads only from the sanitized status payload.
