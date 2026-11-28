# Request: keep the current application live until a new deployment is ready

Please add an **Atomic deployment / Zero-downtime deployment** option in NodePanel, available through both the site settings and public API. We need it for the main Gyms Software application and every client node, including existing sites and newly provisioned `home_v1` sites.

## Problem

The current NodePanel implementation checks out new code directly into the directory being served, then runs the deployment commands there. Composer installation, frontend compilation and migrations can therefore leave visitors using partially updated code, dependencies or assets. This can produce server errors while deploying, and a failed build can leave the application broken.

Staging only the frontend assets does not protect the PHP application or its dependencies. The complete release needs to be prepared separately.

## Required behaviour

1. **Prepare a separate release.** Fetch and check out the exact deployment commit into a new release directory. Run Composer, the frontend build and configured preparation commands there while the current release continues handling requests.
2. **Keep persistent data shared.** Preserve `.env`, uploads, sessions, logs, application cache and node identity across releases. Keep application code, dependencies, asset manifests and compiled views isolated per release. Preparing a release must not clear caches or compiled files required by the live version.
3. **Verify the candidate before switching.** Require successful commands and a readiness check against the candidate itself, not the public URL still serving the old release. Allow a command or private HTTP check with configurable timeout. For Laravel, verify that it boots, connects to its database and has the expected built assets.
4. **Switch atomically.** Change a stable `current` symlink or equivalent routing target in one operation after preparation passes. Configure Nginx/PHP-FPM path resolution and OPcache handling so a request uses one consistent release. Existing requests should be allowed to finish.
5. **Handle failures and rollback.** A failed checkout, build, migration or readiness check must leave the old release selected. Check the public application after switching and automatically restore the previous release if that check fails. Keep deployment logs and provide a manual rollback action.
6. **Support Laravel lifecycle hooks.** Provide separate preparation and post-activation hooks. Run application and tenant migrations before activation when they are backward compatible. Gracefully restart queue workers after activation, and keep worker/scheduler commands attached to the stable current path. Application rollback must not automatically reverse database migrations.
7. **Retain releases and assets.** Make retention configurable and protect the active and previous releases from cleanup. Keep older hashed assets reachable for browsers that loaded a page before deployment; merely keeping them in an unserved release directory is insufficient.
8. **Support existing sites and automation.** Provide a safe one-time conversion that preserves the currently installed version and shared files before changing the document root or running another checkout. Expose deployment mode, readiness checks, hooks and retention through the API so our launcher can configure every new client node. Serialize overlapping manual and webhook deployments per site.

## Acceptance test

Continuously request representative pages, API endpoints and their assets during a deliberately slow deployment. Visitors should keep receiving the old working version until the candidate passes readiness checks, then receive the new complete version. Force failures at checkout, dependency installation, frontend build, migration and candidate readiness: the previous version must remain available. Also verify post-activation rollback, active sessions/uploads, existing requests and overlapping deployment requests.

## Implementation starting points

In the inspected NodePanel checkout:

- `app/Services/AgentTaskDispatcher.php`: `queueGitSync()` and `queueGitRelease()` currently send `deployment_mode: in_place`.
- `agent/internal/task/git_deploy.go`: sync checks out directly into `working_dir`; release runs commands in that same directory.
- `app/Services/Sites/SitePathResolver.php`: defines the checkout and document-root layout.

This should be a supported NodePanel deployment mode, so applications can opt in without maintaining separate deployment engines in their repositories.
