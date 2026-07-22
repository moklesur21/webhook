# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A Freemius → Brevo integration packaged as an Astra child theme ("webhook"). Freemius fires webhook events (install, trial, purchase, cancel, uninstall, marketing opt-in/out) at a REST endpoint on this site; the handler syncs the user's contact in Brevo — attributes and lifecycle list membership — so email automations run off accurate state.

The git repository root is this theme directory (`wp-content/themes/webhook`) inside a full local WordPress install (MAMP at `/Applications/MAMP/htdocs/webhook`) that is **not** part of the repo. Work happens on `dev`; `main` is for PRs/releases.

## Development

There is no build, lint, or test tooling — plain PHP executed by WordPress.

- Syntax-check a file: `php -l functions.php`
- Live end-to-end test (fires signed synthetic Freemius events at the endpoint, verifies contact state in the real Brevo account): `php tests/lifecycle-test.php --email=<test address> [--cleanup]` — CLI-only; auto-reads config by bootstrapping the surrounding WP install.
- The endpoint is `POST /wp-json/puredevs/v1/freemius?token=…` (needs pretty permalinks). It rejects anything without the URL token **and** a valid `X-Signature` HMAC-SHA256 of the raw body keyed with the Freemius product secret.
- Recent raw payloads are kept for inspection in the `pd_fsw_recent_payloads` option (last 20, non-autoloaded). Use these to confirm real Freemius field names — the payload extractors are best-effort across payload shapes and expect verification against live traffic.
- Debug logging goes to the PHP error log with prefix `[pd-fs-webhook]`, only when `WP_DEBUG` is on.

## Architecture

Two files, two prefixes:

- **`functions.php`** (`pd_fsw_*`) — the entire webhook pipeline: config readers, an idempotency/event-log table (`{$wpdb->prefix}pd_fs_events`, self-healing schema via option-gated `dbDelta`), a thin Brevo v3 HTTP client, payload extractors, the per-event-type router `pd_fsw_route_event()`, and the REST endpoint (auth in `pd_fsw_authorize()`, handling in `pd_fsw_handle()`).
- **`inc/brevo-freemius-settings.php`** (`pdbf_*`) — a self-contained Settings → "Brevo & Freemius" screen that only *stores* the `pd_*` options (API key, five list IDs, webhook token/secret). Deliberately portable: it can also run as a plugin or mu-plugin. Do not rename its option keys without updating the consumers in `functions.php`.

### Config precedence

Every setting resolves **wp-config constant → `wp_options` row → default** (`pd_fsw_cfg()` / `pdbf_opt()`). Constants (`PD_BREVO_API_KEY`, `PD_FS_URL_TOKEN`, `PD_FS_SECRET_KEY`, `PD_BREVO_LIST_*`, `PD_FS_*_EVENTS`) always win; the settings screen shows a field disabled when a constant overrides it. The event-type → branch mapping in the router is itself configurable through `PD_FS_*_EVENT*` constants.

### Request lifecycle

`pd_fsw_authorize()` (token + HMAC, constant-time) → `pd_fsw_handle()` decodes, dedupes by event id against `pd_fs_events`, captures the raw payload → `pd_fsw_route_event()` picks a branch → `pd_fsw_sync()` performs the one state-sync primitive (upsert attributes, join lists, leave lists). Return contract: 200 for processed/ignored/duplicate; **500 on any Brevo failure without marking the event processed**, so Freemius retries. Preserve that — swallowing an exception or marking early breaks retry semantics.

### Invariants the router encodes (don't break these)

- **Creation is gated**: a Brevo contact is only ever created on marketing opt-in, trial start, or paid conversion (`$may_create` in `pd_fsw_sync()`). Free users without consent are never stored; update-only branches skip unknown contacts.
- **Empty values are dropped** before upsert, so a missing payload field never blanks existing data. Extractors return `''` (not a guess) when a field is absent — notably `MARKETING_OPTIN` returns `''` rather than `'no'` so unrelated events can't downgrade consent.
- **`SOURCE` is first-touch only** — written solely when creating the contact.
- **The webhook never writes `ONBOARDED` or `PERSONAL_HOLD`** — those belong to Brevo automations / manual outreach.
- Trial dates come from the payload only, never derived from an assumed trial length; trial-extension events refresh dates without touching lists.
- `install.trial.cancelled` routes with the *expired* group, not the cancel group — the cancel branch strips the Pro list, which is wrong for someone who was only ever on a trial.
