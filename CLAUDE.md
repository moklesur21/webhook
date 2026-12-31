# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

A Freemius → Brevo integration packaged as an Astra child theme ("webhook"). Freemius fires webhook events (install, trial, purchase, cancel, uninstall, marketing opt-in/out) of two products — Customer History (7511, `ch`) and Win-Back (45267, `wb`) — at a REST endpoint on this site; the handler adds the user's contact to Brevo lifecycle lists and sets its attributes, so email automations run off accurate state.

Owned by the ch repo's marketing relay since 15 Dec 2026 (hq's ruling); the Brevo design it serves is ch's `PureDevs_Lifecycle_Emails_v2.md` ("How Brevo picks the track") and guide C, section C4.

The git repository root is this theme directory (`wp-content/themes/webhook`) inside a full local WordPress install (MAMP at `/Applications/MAMP/htdocs/webhook`) that is **not** part of the repo. Work happens on `dev`; `main` is for PRs/releases.

## Development

There is no build or lint tooling — plain PHP executed by WordPress. The tests are two plain PHP scripts, CLI-only.

- Syntax-check a file: `php -l functions.php`
- Offline test, after every change to `functions.php`: `php tests/offline-test.php` — no WordPress, no network, no key; runs `pd_fsw_handle()` against a Brevo and an event table kept in memory. To see a change make a difference, run the same checks on an older version: `git show <commit>:functions.php > <file>`, then `php tests/offline-test.php <file>`.
- Live end-to-end test (fires signed synthetic events of both products at the endpoint, each with its own product's secret, and verifies contact state in the real Brevo account): `php tests/lifecycle-test.php --inbox='<address pattern with {n}>' --n=<first number> --cleanup` — CLI-only; uses five contacts n to n+4; auto-reads config by bootstrapping the surrounding WP install; refuses to run while Brevo holds any automation unless `--allow-automations`. Use only test-inbox addresses (ch's is `yeasir+brevo-test-{n}@puredevs.com`; 1–6 belong to ch's G3 test). For a second run within a day take new numbers: the webhook remembers a purchase by address for a day.
- Write test events in the shapes Freemius really sends: no install on a website trial or on any `license.created`, no licence object on a `payment.created`, and nothing on a trial's licence that says it is a trial. Tidier made-up events once hid two faults from the live test.
- The endpoint is `POST /wp-json/puredevs/v1/freemius?token=…` (needs pretty permalinks). It rejects anything without the URL token **and** a valid `X-Signature` HMAC-SHA256 of the raw body keyed with the secret of the product the envelope's `plugin_id` names (`pd_fsw_verify_product()`): a body signed with one product's key never passes as the other's, and an unknown `plugin_id` is a 401.
- Recent raw payloads are kept for inspection in the `pd_fsw_recent_payloads` option (last 20, non-autoloaded). Use these to confirm real Freemius field names — the payload extractors are best-effort across payload shapes and expect verification against live traffic.
- Debug logging goes to the PHP error log with prefix `[pd-fs-webhook]`, only when `WP_DEBUG` is on.

## Architecture

Two files, two prefixes:

- **`functions.php`** (`pd_fsw_*`) — the entire webhook pipeline: config readers, an idempotency/event-log table (`{$wpdb->prefix}pd_fs_events`, self-healing schema via option-gated `dbDelta`; it is also the webhook's memory, see the invariants), a thin Brevo v3 HTTP client, payload extractors, the per-event-type router `pd_fsw_route_event()`, and the REST endpoint (auth in `pd_fsw_authorize()`, handling in `pd_fsw_handle()`).
- **`inc/brevo-freemius-settings.php`** (`pdbf_*`) — a self-contained Settings → "Brevo & Freemius" screen that only *stores* the `pd_*` options (API key, the list IDs, the webhook token and each product's secret). Deliberately portable: it can also run as a plugin or mu-plugin. Do not rename its option keys without updating the consumers in `functions.php`.

### Config precedence

Every setting resolves **wp-config constant → `wp_options` row → default** (`pd_fsw_cfg()` / `pdbf_opt()`). Constants (`PD_BREVO_API_KEY`, `PD_FS_URL_TOKEN`, `PD_FS_SECRET_KEY` (Customer History), `PD_FS_SECRET_KEY_WB` (Win-Back), `PD_FS_PRODUCT_ID_CH`/`_WB` (default 7511/45267), `PD_BREVO_LIST_*` (`FREE`, `TRIAL`, `PRO`, `TRIAL_WB`, `PRO_WB`, `UNINSTALLED`, `LEADS`), `PD_FS_TRIAL_MAX_DAYS` (default 45; constant only), `PD_FS_*_EVENTS`) always win; the settings screen shows a field disabled when a constant overrides it. The event-type → branch mapping in the router is itself configurable through `PD_FS_*_EVENT*` constants — a constant set on a server overrides the defaults below, so check for one when changing them.

### Request lifecycle

`pd_fsw_authorize()` (token + the named product's HMAC, constant-time) → `pd_fsw_handle()` decodes, dedupes by event id against `pd_fs_events`, captures the raw payload → takes the contact's lock and dedupes once more → `pd_fsw_route_event( …, $product )` picks a branch → `pd_fsw_sync()` performs the one state-sync primitive (upsert attributes, join lists — never leave one). Return contract: 200 for every event that was handled, ignored, held or a duplicate; **500 on any Brevo failure, or when the lock is not free, without marking the event processed**, so Freemius retries. Preserve that — swallowing an exception or marking early breaks retry semantics.

**The lock:** events of one contact are handled one at a time (MySQL `GET_LOCK` on the email, 20 seconds, released in `finally`). A purchase sends several events in the same second, and each reads the contact before it writes.

### Invariants the router encodes (don't break these)

- **Add-only** (guide C4): the webhook joins lists and writes attributes; it never takes a contact off a list. Brevo's automations do all removing, branching and exiting, and their exit guards rely on a contact staying on every list it joined. `pd_fsw_sync()` has no "leave" parameter on purpose.
- **Lists by product**: trial → *Trial — Active* (ch) / *Trial — Win-Back* (wb); paid → *Customers — Pro* (ch) / *Customers — Win-Back* (wb); free install with consent → *Free — Opted In* (ch only — Win-Back has no free plan, so its install never creates a contact); `install.uninstalled` of either → *Uninstalled*. `install.deactivated` is not an uninstall and is ignored.
- **A website trial is not a purchase** (`pd_fsw_is_purchase()`). Freemius sends `license.created` for a website trial too. `payment.created` always counts as a purchase; `subscription.created` counts unless the subscription itself is still in a trial; `license.created` counts only when no `user.trial.started` has named that licence and it is lifetime or runs longer than `PD_FS_TRIAL_MAX_DAYS`. Anything else is `held`: nothing is written. Never read the install's `trial_ends` to decide this: after a purchase it still holds the old trial's.
- **So a gifted licence of `PD_FS_TRIAL_MAX_DAYS` or fewer joins no list by itself**: nothing on it tells it from a trial's, and a wrong join cannot be taken back. Add that contact to the customers list by hand.
- **The order of events does not matter.** A purchase after a trial ends as `PLAN` = `pro` and does not move the trial's end, whichever event comes first. The webhook remembers through the event table's `status`, which holds `trial:<license id>` (a website trial's start) and `paid:<product>` (a purchase) beside `processed`, `ignored`, `skipped` and `held`. The column takes 20 characters at most. Never clear old rows: a trial's licence runs out weeks after the row that names it.
- **`PRODUCT`** (`ch`|`wb`) is written on every branch that may add a contact; `wb` is never overwritten by `ch` (a Win-Back store has both plugins and came for Win-Back). **`PLAN` and `CH_TRIAL_END` are Customer History's**: a Win-Back event never writes them, so a Win-Back cancel or expiry cannot touch a Customer History customer.
- **Creation is gated**: a Brevo contact is only ever created on marketing opt-in, trial start, or paid conversion (`$may_create` in `pd_fsw_sync()`). Free users without consent are never stored; update-only branches skip unknown contacts.
- **Empty values are dropped** before upsert, so a missing payload field never blanks existing data. Extractors return `''` (not a guess) when a field is absent — notably `MARKETING_OPTIN` returns `''` rather than `'no'` so unrelated events can't downgrade consent.
- **`SOURCE` is first-touch only** — written solely when creating the contact.
- **The webhook never writes `ONBOARDED`, `PERSONAL_HOLD` or `OPTED_IN`** — those belong to Brevo automations / manual outreach. It writes consent as both `MARKETING_OPTIN` and `FS_MARKETING` (`FS_MARKETING` = `yes` can also mean the buyer was never asked, so since 30 Dec 2026 Brevo sets `OPTED_IN` from the list *Free — Opted In* only, not from it); `TRIAL_SOURCE` is `web` for `user.trial.*` and `plugin` for `install.trial.*`; `FIRSTNAME` only when the contact has none.
- **Brevo returns a category attribute (PLAN, INSTALL_STATUS, …) as its option number**, not the label written: `pd_fsw_contact_attr()` maps it back through `pd_fsw_category_labels()` (cached 12 h). Compare labels only through it.
- Trial dates come from the payload only, never derived from an assumed trial length. A website trial's payload has no end date, so its end is the event's `created` plus the payload's `days`; trial-extension events refresh dates without touching lists.
- Trial expiry or cancellation, licence expiry or cancellation, and a refund only write attributes (Customer History's `PLAN` back to `free`; nothing for Win-Back): the contact stays on every list, and Brevo decides what follows. The end of a trial (`install.trial.*`, or the trial's own licence running out) never lowers the `PLAN` of a contact who has bought.
