# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this repo is

This is **Larpnet** — a fork of [Friendica](https://friendi.ca) (an ActivityPub-federated social network) customized for a Polish LARP community. The `develop` branch tracks upstream Friendica; the `larpnet` branch is the production fork. All custom work lives on `larpnet`. When merging upstream Friendica updates, merge `develop` → `larpnet`.

## Development environment

The dev stack is in `.docker/`. Copy `.docker/.dist.env` to `.docker/.env.local` and adjust if needed (defaults work out of the box).

```bash
docker compose -f .docker/compose.yaml up -d   # start stack (nginx + php-fpm + mariadb + redis)
docker compose -f .docker/compose.yaml down     # stop
```

App runs at `http://localhost:8080`. phpMyAdmin at `http://localhost:8086`.

Install PHP deps (needed for linting/tests outside Docker):
```bash
composer install
```

## Common commands

```bash
# Tests
composer test                  # all tests
composer test:unit             # unit tests only
phpunit tests/src/Unit/Object/PostTest.php   # single test file

# Code quality
composer cs:check              # check code style (php-cs-fixer)
composer cs:fix                # auto-fix code style
composer phpstan               # static analysis (src/)
composer phpstan-addons        # static analysis (addon/)
composer phpmd                 # mess detector

# Database schema
composer db:update-structure   # regenerates database.sql from static/dbstructure.config.php
```

## Architecture

### Request lifecycle

`index.php` → `src/App.php` bootstraps the Dice DI container → `src/App/Router.php` dispatches to a `src/Module/**` class → module `run()` renders output.

Routes are declared in `static/routes.config.php` as `'path' => [Module::class, [HTTP_METHODS]]`.

### Dependency injection

All services are accessed via `DI::*()` static methods (`src/DI.php`), which proxy to a [Dice](https://r.je/dice) container. Wire new services in `static/dependencies.config.php`.

### Data layer

- **Models** (`src/Model/`) contain business logic and query the database directly via `DBA` / `Post::select*` helpers.
- **Database schema** is the source of truth in `static/dbstructure.config.php`. Changes there must be followed by `composer db:update-structure` to regenerate `database.sql`.
- Posts are stored across `post`, `post-user`, and related tables (not `item` — that table no longer exists).

### Background workers

`src/Worker/` contains worker classes. Each has a static `execute()` method. Workers are dispatched via `Worker::add()` and run by the background daemon (`bin/console.php daemon`).

### Addon system

Addons in `addon/<name>/` register callbacks with `Hook::register()`. The main hook points are `addon_settings`, `addon_settings_post`, `page_end`, and protocol-level hooks.

### Privacy levels (`src/Model/Item.php`)

| Constant | Value | Behaviour |
|---|---|---|
| `Item::PUBLIC` | 0 | Visible to everyone, federated |
| `Item::PRIVATE` | 1 | Visible to explicitly listed recipients |
| `Item::UNLISTED` | 2 | Unlisted, federated |
| `Item::SERVER_ONLY` | 3 | (**larpnet custom**) "Only Larpnet" — publicly visible, including to anonymous visitors, never federated |

## Larpnet-specific files

All files below are larpnet additions or patches. When rebasing onto a new Friendica release, these need careful conflict resolution.

**Important:** every patched core file must have a corresponding `COPY` line in `Dockerfile` AND an entry in `larpnet-entrypoint.sh`. The Friendica entrypoint only rsyncs files when the Friendica version changes — `larpnet-entrypoint.sh` is a wrapper that unconditionally copies the patched files on every container start so larpnet redeployments always land. `Dockerfile`'s `COPY` list and `larpnet-entrypoint.sh`'s file list are the authoritative source of truth for exactly which files are patched — if this table and those files ever disagree, trust the deploy files and fix the table.

| Path | Purpose |
|---|---|
| `build-version.txt` | Not a source file — generated at image-build time by the `Dockerfile` from the `GIT_SHA` build arg (passed by `.github/workflows/build.yml`/`build.sh`), then kept fresh on disk by `larpnet-entrypoint.sh` like every other patched file. Publicly servable as a static file, no PHP involved — see "Checking what's actually deployed" above. |
| `addon/larpnet_banner/` | Per-user profile banner image (uploaded via addon settings, injected as CSS background on profile pages) |
| `addon/larpnet_calendar/` | Generates private iCal subscription URL for each user's events |
| `addon/larpnet_wifi/` | **Optional, LARP-venue-specific** — provisions MikroTik venue WiFi credentials for larp events; see `scripts/larpnet-wifi-provision.sh`, `scripts/larpnet-wifi.conf.example` and `scripts/larpnet-wifi.cron` for the companion provisioning script and its cron schedule. A fork with no physical venue/WiFi concept can drop it cleanly: remove its `COPY` line from `Dockerfile` and its matching entry from `larpnet-entrypoint.sh`'s copy loop — nothing else in the codebase depends on it |
| `src/Worker/NtfyPush.php` | Background worker: sends push notification via [ntfy](https://ntfy.sh) when a notification is created. Configured with admin-level `larpnet_notifications/ntfy_url` + `ntfy_token`, per-user `ntfy_topic`. (The `larpnet_notifications` config/pconfig namespace is a settings bucket name, independent of the theme name below.) |
| `src/Worker/NtfyPushMail.php` | Background worker: sends an ntfy push notification when a new direct message arrives, dispatched by the `src/Model/Mail.php` patch below |
| `src/Model/LarpnetPush.php` | Shared ntfy helpers (auto-provision the per-user topic, send to the ntfy relay) used by `NtfyPush`/`NtfyPushMail` and by `LarpnetPushConfig` below |
| `src/Module/Api/Mastodon/LarpnetPushConfig.php` | API endpoint (routed in `static/routes.config.php`) that hands a native client (e.g. the Android app) the ntfy relay URL, its auto-provisioned topic, and a read-only token — the native-client equivalent of what `view/theme/larpnet/theme.php` injects into the browser as `window.LarpnetPush` |
| `addon/larpnet_fcm/` | Firebase Cloud Messaging push for the native Android app, running alongside ntfy. Self-contained: declares its own `fcm-token` DB table via the `dbstructure_definition` hook (picked up next admin-dashboard visit or `bin/console dbstructure update`, no core schema patch needed) and its own registration endpoint (`POST /larpnet_fcm`, OAuth `push` scope) via the legacy addon-module URL dispatch. Sends via FCM's HTTP v1 API with a hand-rolled RS256 JWT + Google OAuth2 exchange (no SDK dependency — see "Building and deploying" note below on why). Configured with admin-level `larpnet_notifications/fcm_service_account_json`. While moving to another Firebase project, also set `larpnet_notifications/fcm_legacy_service_account_json` (the old project's key): `larpnet_fcm_send_message()` sends through the main key and, only when FCM answers `SENDER_ID_MISMATCH` (a token from an app build still on the other project), again through the legacy key. Remove the legacy key once the Android installs have updated. `larpnet_fcm_send_data_message()` is a second, data-only (no plaintext `notification` block) send path reused by `addon/larpnet_matrix/`'s push gateway (below) for Matrix message pushes, kept separate from the plaintext `larpnet_fcm_send_to_tokens()` used for classic Friendica notifications so the two can never be mixed up. |
| `src/Worker/FcmPush.php` | Background worker: sends the actual FCM push. Kept in core (not the addon) only because `Core\Worker::execute()` hardcodes the `Friendica\Worker` namespace for dispatch — it `require_once`s the addon file to reach the real send logic. This is a hard path coupling: `src/Worker/FcmPush.php` and `addon/larpnet_fcm/` must always be deployed together (both are already in `Dockerfile`/`larpnet-entrypoint.sh`, so this holds as long as no one drops one without the other) |
| `addon/larpnet_apns/` | Apple Push Notification service push for the native iOS app's classic Friendica notifications (likes, comments, follows, mentions, DMs) — the iOS counterpart of `addon/larpnet_fcm/` above, same `dbstructure_definition`-declared token table (`apns-token`) and `POST /larpnet_apns` registration endpoint shape. Deliberately separate from `addon/larpnet_matrix/`'s own push gateway (below), which is Matrix-chat-specific and must never carry plaintext message content — this addon sends real title/body alerts straight to Apple, same as `larpnet_fcm_send_to_tokens()` already does for Android. Reuses `larpnet_matrix_apns_deliver()` (JWT signing + the actual HTTP/2 call to Apple) via a cross-addon `require_once` rather than duplicating that ~90-line ES256/DER-conversion implementation, since both addons send through the exact same Apple Developer account/app/key. |
| `src/Worker/ApnsPush.php` | Background worker: sends the actual APNs push for classic notifications. Same hard path coupling with `addon/larpnet_apns/` as `src/Worker/FcmPush.php` has with `addon/larpnet_fcm/`, for the same `Core\Worker::execute()` namespace reason. |
| `src/Model/Subscription.php` | One-line patch: dispatches `NtfyPush` worker on push subscription notification, plus a `Hook::callAll('push_notification', ...)` that `addon/larpnet_fcm/` and `addon/larpnet_apns/` both hook into |
| `src/Model/Mail.php` | One-line patch: dispatches `NtfyPushMail` worker on new direct message, plus a `Hook::callAll('push_notification_mail', ...)` that `addon/larpnet_fcm/` and `addon/larpnet_apns/` both hook into |
| `addon/larpnet_matrix/` | Login bridge to the self-hosted Synapse Matrix homeserver, AND the same-origin host for larpnet's own minimal chat client (`client/`, Preact + matrix-js-sdk — see the addon's own `CLAUDE.md`). Mints a 60s HS256 JWT per larpnet user that the client trades at Synapse's `/login` (`org.matrix.login.jwt`), so no second chat password exists. `GET /larpnet_matrix` serves the client's HTML shell for web users (fresh JWT + optional `?dm=<nickname>` target injected inline — see `src/Model/Profile.php` below), `GET /larpnet_matrix/<asset path>` serves the client's own built JS/CSS/wasm (`client/dist/`, built by the `matrix-client-builder` Docker stage, never committed); `POST /larpnet_matrix` returns identity + JWT as JSON for OAuth2-authenticated native apps. Inert unless the `LARPNET_MATRIX_*` env vars are set. `larpnet_matrix_localpart()` is the single source of truth for "nickname → Matrix localpart", shared with `src/Model/Profile.php` via `require_once` so the two can't drift. `larpnet_matrix_sync_profile()` also pushes displayname + avatar to the Matrix profile (throttled hourly, pconfig-tracked) via a server-side login against `LARPNET_MATRIX_INTERNAL_URL` — a separate, internal-network-only URL from `LARPNET_MATRIX_HOMESERVER_URL` (now same-origin with the main site — see `larpnet-config`'s test/staging stack), since the container has no general internet egress and can't reach the latter itself. That sync only ever covers the current viewer and (since `larpnet_matrix_content()`) the active `?dm=` target; a `cron`-hooked `larpnet_matrix_cron()` eventually syncs everyone else too (capped per tick), so nobody shows up as a raw mxid to other users just for never having opened chat — see the addon's own `CLAUDE.md` for why this can't be live-verified on the test stack specifically (no worker daemon there by design). Replaced an earlier design embedding a separately-hosted `vectorim/element-web` in an iframe, dropped after a reliably reproducible session-restore corruption bug — see the addon's own `CLAUDE.md` for the root cause and why owning the client fixed it. Also implements the Matrix Push Gateway API (`POST /larpnet_matrix/push`, shared-secret-authed via `LARPNET_MATRIX_PUSH_SECRET`) for the native apps' background message notifications — a small custom endpoint here rather than a separate Sygnal deployment; dispatches to `larpnet_fcm_send_data_message()` (Android, data-only) or `larpnet_matrix_apns_deliver()` (iOS, a hand-rolled APNs ES256-JWT sender also reused by `addon/larpnet_apns/` above for classic notifications), never sending real message content to Apple/Google — see the addon's own `CLAUDE.md`. |
| `src/Model/Profile.php` | Patched `getVCardHtml()` to add a "Chat" deep link (`larpnet_matrix?dm=<nickname>`) to another local user's `/profile/<nickname>` page. `getMatrixChatLink()` (public — also called from `src/Module/Contact.php` below) reaches into `addon/larpnet_matrix/` via `require_once` to call `larpnet_matrix_chat_link_for_nickname()`, which re-validates the nickname against the real user table itself (not just a regex check) — safe to call from any context, not just one that already guarantees a genuinely local nickname. Same reach-into-the-addon pattern as `src/Worker/FcmPush.php` + `addon/larpnet_fcm/` below. |
| `src/Module/Contact.php` | Patched `getContactTemplateVars()` (used by the contact list AND the local Site Directory — both render contact rows via `contact/entry.tpl`) to add the same "Chat" entry to a contact's photo-menu, via `Profile::getMatrixChatLink($contact['nick'])`. Unlike the profile-page call site, this one calls it with an arbitrary contact's `nick` field — safe specifically because `getMatrixChatLink()` re-validates it's a real local user rather than trusting the field. Also swaps the row avatar source from `Model\Contact::getThumb()` (80px) to `getPhoto()` (320px, an already-public wrapper, no further core change needed) since `contact/entry.tpl` now renders it larger. |
| `src/Module/BaseProfile.php` | Patched `getTabsHTML()` to tag the owner-only tabs ("Personal notes", "Scheduled posts" — already omitted entirely for a visitor, this only affects the owner's own tab bar) with `'group' => 'owner'`, read by `common_tabs.tpl` to set them visually apart from the public tabs. (An earlier version of this did the tagging via a `profile_tabs` hook in `addon/larpnet_banner/` instead, to avoid patching a new core file — reverted after finding Friendica only re-registers an addon's hooks via a **daily** cron job or an admin manually clicking "Reload addons" in Admin → Addons, not on every deploy; the direct core patch here takes effect immediately on every deploy instead.) |
| `view/theme/larpnet/` | Main custom theme (based on Frio). Includes Web Push/PWA browser notifications via ntfy (service worker, "Enable notifications" nav button), the "Only Larpnet" ACL visibility panel, and profile-banner integration with `addon/larpnet_banner/`. |
| `src/Protocol/ActivityPub/Transmitter.php` | Patched `createPermissionBlockForItem()` to exclude `SERVER_ONLY` from followers/PUBLIC_COLLECTION recipients |
| `src/Worker/Notifier.php` | Patched `activityPubDelivery()` to skip AP delivery for `SERVER_ONLY` posts entirely |
| `src/Content/Item.php` | Patched `getACL()` to handle `visibility=local` → `private = SERVER_ONLY` |
| `src/Core/ACL.php` | Patched `getFullSelectorHTML()` to pass local option labels and detect existing SERVER_ONLY posts |
| `src/Model/Item.php` | Patched to add `SERVER_ONLY = 3` privacy constant; also threads the viewing `$uid` into `addQuestions()` so the poll template (below) knows whether to render a vote form or read-only results |
| `src/Content/Conversation/PostTemplateBuilder.php` | Patched `fetchPrivacy()` to handle `SERVER_ONLY` — this superseded `src/Object/Post.php` (deleted upstream in a post-rendering rewrite) as of the 2026.08-rc merge; re-apply this same one-line `match` arm if it moves again |
| `src/Module/Item/Compose.php` | Patched to allow the compose page with themes that extend Frio (not just Frio itself); also adds the local poll-creation fields (options/multiple/expiry) to the compose form's variables |
| `src/Module/Item/Display.php` | Patched to allow anonymous/logged-out visitors to view `SERVER_ONLY` posts |
| `src/Module/Post/Share.php` | Patched to block sharing of `SERVER_ONLY` posts |
| `src/Module/Privacy/PermissionTooltip.php` | Patched to label `SERVER_ONLY` posts |
| `src/Module/Manifest.php` | Patched to serve larpnet-branded PWA icons for the larpnet theme |
| `src/App/Page.php` | Patched to use larpnet icon as apple-touch-icon default for the larpnet theme |
| `src/Module/FriendSuggest.php` | Upstream bugfix: use the resolved user-contact id instead of the public contact id, fixing a "Contact not found" error when suggesting friends |
| `view/lang/pl/strings.php` | **Known limitation, Polish-only:** adds Polish translations for larpnet's custom top-nav labels ("Contacts posts", "Your posts", "People", "Larpnet" — see the `LARPNET_NAV_LABEL_*` constants in `view/theme/larpnet/theme.php`) set via the `nav_info` hook — English falls back to the literal `t()` argument, no `view/lang/en/` entry needed. This is a *core-file patch* carrying hand-maintained translations, not a themeable i18n layer — it isn't regenerated by Friendica's normal string-extraction tooling. A non-Polish fork can safely drop it from the same two file-lists (`Dockerfile`'s `COPY` list, `larpnet-entrypoint.sh`'s copy loop) since English already works without it; adapting it to a third language means hand-editing this file the same way. Redesigning this into a proper themeable translation layer is a deeper, deferred change |
| `src/Security/Authentication.php` | Upstream bugfix: persist `$return_path` to the session before `setForUser()` may redirect to `/2fa`, so OAuth authorization (and any other `return_path`-carrying login) survives the two-factor detour instead of landing on the site root. Also skips the first-login "upload a profile photo" redirect when a `return_path` is pending -- a brand-new account's first login from a native app's OAuth sheet otherwise landed on `settings/profile/photo/new` and the app never got its token |
| `src/Module/Api/Mastodon/Statuses.php` | Patched to accept `visibility=local` from Mastodon API clients, mapping to `SERVER_ONLY` — mirrors `Content\Item::getACL()`'s handling of the same value from the classic web compose form; also wires up the previously-unused `poll` request param to actually create a local (non-federated) poll via `Model\Post\Question::createFromOptions()` |
| `src/Object/Api/Mastodon/Status.php` | Patched to expose `SERVER_ONLY` posts as Mastodon API visibility `local` |
| `src/Module/Api/Mastodon/Timelines/PublicTimeline.php` | Patched so the local/community timeline (`?local=true`) includes `SERVER_ONLY` posts alongside `PUBLIC` ones -- they're meant to be visible to everyone on this server (see `Item::SERVER_ONLY`), unlike the federated (non-local) branch of the same query, which still excludes them |
| `src/Module/Api/Mastodon/Conversations.php` | Patched `rawContent()` to enumerate conversations from the caller's own `mail` rows instead of the `conv` table directly — a `conv` row is only ever created under the sender's uid, so the original query returned nothing for conversations the caller only received |
| `src/Factory/Api/Mastodon/Conversation.php` | Patched `createFromConvId()` to resolve the other participant from `mail.contact-id` (invariant across a thread) instead of deriving it from message senders, which returned an empty `accounts` list for a one-way (never-replied-to) thread |
| **Wall + password reset page** | The larpnet `theme.php` `nav_info` hook puts "Wall" (`/profile/<nick>`, your profile with your posts) first in the user menu. `src/Module/LostPass.php` passes extra labels to the larpnet `pwdreset.tpl`: a clear "Your password has been reset" page with the generated password in a copy box and a Log in button |
| **Hidden posts (web)** | "Remove locally" on someone else's post only hides it (`src/Model/Item.php` `deleteForUser()` no longer deletes your stored copy; own posts are still deleted). `mod/item.php`'s ajax drop answers the uri-id when it only hid, and the larpnet `js/textedit.js` `dropItem()` then keeps the post in the page and shows "Post hidden. Undo · Hidden posts". `/hidden-posts` (`src/Module/LarpnetHiddenPosts.php`, `view/templates/larpnet_hidden_posts.tpl`, linked from the user menu via `theme.php`) lists them with "Show again" |
| `src/Module/Directory.php` | The People page (`/directory`, larpnet `directory_header.tpl`) links logged-in users to their own contacts (`/contact`) and leaves out their own profile |
| `src/Factory/Api/Mastodon/Status.php` | `replies_count` of a top-level post counts every comment in the thread (`parent-uri-id`), not only direct replies -- the apps show it under the post, and a 7-comment discussion read "2". A comment's own count stays direct replies |
| `src/Module/Api/Mastodon/Conversations/Read.php` | Threads `$uid` through to `createFromConvId()` for the fix above; also fixes an inverted empty-id check that required an id to be *absent* to error |
| `src/Module/Api/Mastodon/Accounts/UpdateCredentials.php` | Upstream bugfix: cast `net-publish`/`manually-approve` (ints from the DB) to bool before returning them as `discoverable`/`locked`, otherwise `BaseModule::getRequestValue()`'s int-coercion branch silently collapsed any incoming `true` to `false` |
| `src/Module/Api/Twitter/DirectMessagesEndpoint.php` | Upstream bugfix: a search term matching an account the caller has no contact relationship with used to silently drop the contact filter and return the caller's entire mailbox instead of zero results |
| `static/routes.config.php` | Registers the `LarpnetPushConfig` API route; also repoints `POST /api/v1/polls/{id}/votes` from `Unimplemented` to the new local-voting `Polls\Votes` module, and registers `POST /item/{id}/vote` for the classic web UI (see the polls section below) |
| `src/Module/Conversation/Timeline.php` | Also leaves out posts you hid (`post-user.hidden`, see Hidden posts) on the Larpnet tab, which `selectOriginThread()` doesn't check. Upstream bugfix: the "Local Community" tab's `selectItems()` never filtered out soft-deleted posts (`Post::selectOriginThread()` goes through the plain `selectView()`, unlike the `*ForUser` query methods, which inject `NOT deleted` automatically) — deleting your own public wall post (locally or globally) removed it from your own feed and the DB (`post-user.deleted = 1` for every uid), but it kept reappearing on the Local Community page on every reload since that one query path never excluded deleted rows |
| **Polls (local voting/creation, not federated)** | Upstream Friendica only ever landed the *inbound* half of polls (receive/store/display a remote `Question` via ActivityPub). Larpnet adds the missing write path -- poll creation and voting -- but scoped to this instance only: no `Transmitter.php`/`Notifier.php` changes, so a larpnet-created poll federates out as a plain post (no `oneOf`/`anyOf`) and a larpnet user's vote never reaches a poll's remote origin server. All of the files below share one validated entry point, `Model\Post\Question::vote()`/`createFromOptions()`/`validatePoll()`, so the API, the classic web form, and the poll-limit numbers advertised at `/api/v2/instance` can't drift out of sync. |
| `static/dbstructure.config.php` | Adds the `post-question-option-vote` table (per-user local vote tracking; upstream never tracked this) |
| `src/Model/Post/Question.php` | Adds `getByURIId()`, `validatePoll()`, `createFromOptions()`, `vote()`, `optionPlaceholders()`/`expiryOptions()` (shared editor-form data, used by both `Compose.php` and `StatusEditor.php`) and the `VOTE_*`/`MAX_OPTIONS` (20)/`MAX_CHARACTERS_PER_OPTION`/`MIN_EXPIRATION`/`MAX_EXPIRATION` constants -- the single source of truth for poll-creation limits and voting rules |
| `src/Model/Post/QuestionOptionVote.php` | New file. Reads/writes the `post-question-option-vote` table and bumps the cached `post-question(-option)` reply/voter counts on a vote |
| `src/Factory/Api/Mastodon/Poll.php` | Patched to populate the Mastodon API `Poll` entity's `voted`/`own_votes` from `QuestionOptionVote` instead of hardcoding `false`/`[]` |
| `src/Module/Api/Mastodon/Polls/Votes.php` | New file. Implements `POST /api/v1/polls/{id}/votes` (see `static/routes.config.php` above) |
| `src/Object/Api/Mastodon/InstanceV2/Polls.php` | Patched to accept real `max_options`/`max_characters_per_option`/`min_expiration`/`max_expiration` via constructor (previously always zero, i.e. advertised as unsupported) |
| `src/Module/Api/Mastodon/InstanceV2.php` | Patched to pass `Model\Post\Question`'s limit constants into `InstanceEntity\Polls` |
| `src/Module/Api/Mastodon/Instance.php` | Same `InstanceEntity\Polls` constructor patch as `InstanceV2.php` above -- the v1 `/api/v1/instance` endpoint builds its own (v2-shaped) `Configuration` object too |
| `mod/item.php` | Patched `item_insert()` to validate and persist `poll_options[]`/`poll_multiple`/`poll_expires_in` from the classic web compose form |
| `src/Module/Item/Vote.php` | New file. Classic web UI vote submission handler, `POST /item/{id}/vote` |
| `src/Content/Conversation/StatusEditor.php` | Patched `renderEditor()` to pass poll-creation fields (`Question::optionPlaceholders()`/`expiryOptions()`) into `jot.tpl`, so the quick "New Post" popup jot modal offers poll creation too, not just the full `/compose` page |
| `src/Module/Home.php` | One-line patch: a logged-in user hitting `/` is redirected to `community` (the Larpnet tab) instead of upstream's default `network` (Contacts posts) tab |
| `src/Util/Network.php` | Upstream bugfix in `isEmailDomainAllowed()` (registration): a non-empty "Allowed email domains" list rejects unlisted domains again (upstream #13920 had turned it into a mere exception list for "Disallowed email domains", so it restricted nothing), and both admin textareas accept one domain per line, commas, semicolons, or a leading `@` (upstream split on commas only, so a one-per-line list was one entry that matched nothing). Logic lives in `getEmailDomainStatusByLists()` (allowed / needs approval / rejected), tested in `tests/src/Util/NetworkTest.php` |
| `src/Module/Register.php` | With open registration and the larpnet admin option `system.larpnet_approve_outside_allowed_email` on, an address outside "Allowed email domains" (but not on the disallowed list) registers as under the APPROVE policy: blocked account, `register` approval entry, admin notification, "pending" email. The form then shows the note to the admin as optional, and an empty note gets a default text. Also passes `$appsh`/`$appst`/`$appsurl` so the larpnet theme's `register.tpl` links the phone apps (info.larpnet.pl/#smartfon) |
| `src/Module/Admin/Site.php` | Adds that option's checkbox (shown by `view/theme/larpnet/templates/admin/site.tpl` only, not frio/base) |
| **Registration anti-spam + email confirmation** | Every new web-form account is created unconfirmed (`verified=0, blocked=1`, invisible and unable to log in) and activated only through the emailed link or 6-digit code. Accounts registered in the native apps skip the email: the app's Play Integrity / App Attest proof stands in for it, so they are active (with a token for the app) or in the approval queue at once. Before that: Cloudflare Turnstile (web), Play Integrity / App Attest (apps), a form-timing check and a risk score that sends doubtful registrations to the normal approval queue (after email confirmation, so admins only see confirmed addresses) or refuses them. Settings: `bin/console config larpnet <key> <value>` -- `turnstile_site_key`/`turnstile_secret_key` (Turnstile off until both are set), `registration_approval_score` (3), `registration_reject_score` (10), `registration_home_countries` ("PL", from `CF-IPCountry`), `registration_min_seconds` (3), `registration_ip_daily_limit` (5), `registration_unattested` ("reject", or "approve" to let unverifiable app installs through into the approval queue -- for emulator/simulator testing), `registration_appattest_development` (1), `play_integrity_service_account_json` (falls back to `larpnet_notifications.fcm_service_account_json`). |
| `src/Model/LarpnetRegistration.php` | New file. Unconfirmed account + confirmation email (link and code), `confirmByToken()`/`confirmByCode()` (5 tries per code), `resend()` (4 emails, 1 a minute), then activation or `Register::createForApproval()`. Unconfirmed accounts are deleted after 48 h like `User::deny()` (no `userd` row, nickname free again) -- lazily, on every registration request, no cron. Per-IP attempt log (HMAC, IPv6 by /64) for the rate limit. Tables `larpnet-registration`, `larpnet-registration-ip` in `static/dbstructure.config.php` |
| `src/Model/LarpnetRegistrationRisk.php` | New file. The risk score; `score()` is pure and unit tested (`tests/src/Model/LarpnetRegistrationRiskTest.php`). The findings go into the admin's approval note |
| `src/Util/LarpnetTurnstile.php` | New file. Turnstile siteverify. Cloudflare unreachable = approval queue, not refusal |
| `src/Security/LarpnetAttestation/` | New. `Attestation` (single-use challenges in the cache, dispatch per platform), `PlayIntegrity` (Google `decodeIntegrityToken`; GitHub-release builds pass as `UNRECOGNIZED_VERSION` signed with a certificate from `LarpnetAppLinks::androidFingerprints()`), `AppAttest` (Apple's attestation checks against the embedded App Attest root CA), `Cbor`. Tests in `tests/src/Security/LarpnetAttestation/` (App Attest against a generated fake Apple chain) |
| `src/Module/Api/Mastodon/LarpnetRegistration.php` | New file. Native-app registration: `POST /api/v1/larpnet/registration/challenge`, `POST /api/v1/accounts`, `POST /api/v1/larpnet/registration/{confirm,resend,claim}`, authenticated by the app's OAuth `client_id`/`client_secret` (Friendica's app-level tokens can't POST). `POST /api/v1/accounts` creates the account through `LarpnetRegistration::createFromApp()` (no email) and returns an access token for that app unless it needs approval, so the person is logged in straight away. An account waiting for approval gets a one-time `claim` instead (hash in pconfig `larpnet.registration_claim*`, 30 days, only for the app that registered); the app polls `POST /api/v1/larpnet/registration/claim` and gets its token once an admin approved it, so it never needs the browser login. `confirm`/`resend` only serve older app builds that still expect an emailed code |
| `src/Module/LarpnetRegisterVerify.php`, `view/templates/larpnet_register_verify.tpl` | New. `/register/verify/<token>` (the email link) and `/register/verify` (code entry and resend for the registration started in this browser) |
| `src/Module/Register.php` (anti-spam) | `larpnetRegister()` handles every non-additional registration: password now always asked and required (upstream emailed a generated one), Turnstile, timing from the form token's timestamp, risk score, `LarpnetRegistration::createPending()`. Upstream's post-create OPEN/APPROVE branches were removed (dead code). Turnstile widget in the larpnet `register.tpl` |
| **Registration feedback (tester report, 2026-12)** | Polish for everyone: `src/Core/L10n.php` ignores the browser's Accept-Language unless `bin/console config larpnet browser_language 1`, so `system.language` (pl) is used for pages and new accounts (a user's own language setting and `?lang=` still win). The larpnet `register.tpl` asks only email, username (labelled as the login, `autocomplete="username"`) and password; `Register::post()` fills the display name from the username and drops the repeat-email check for it. The first login goes to `/welcome` (`src/Module/LarpnetWelcome.php`, `view/templates/larpnet_welcome.tpl`: display name, then the profile photo upload) instead of straight to the photo upload (`src/Security/Authentication.php`). `LarpnetRegistration::pendingAccount()` lets the login (`Authentication::withPassword()`) and `src/Module/LostPass.php` say "not confirmed yet" / "waiting for approval" instead of "Login failed" / "No valid account found"; password reset on an unconfirmed account re-sends the confirmation email (`resendForUid()`). The verify page names the account and the address the email went to. Polish strings at the end of `view/lang/pl/strings.php`. |
| **SEO (search engines + link previews)** | Upstream blockbot 403'd every search engine, and post pages had broken meta tags. Everything below shares `src/Util/LarpnetSeo.php`. What may be indexed follows each user's existing "Allow your profile to be searchable globally?" setting (`profile.net-publish` / `contact.unsearchable`); "Only Larpnet" posts are `noindex` unless `bin/console config larpnet seo_index_server_only 1`. |
| `addon/blockbot/blockbot.php` | Patched copy of the upstream friendica-addons file. Also lets a `Synapse/` User-Agent reach `/oauth/token` and `/api/v1/accounts/verify_credentials` (our Synapse's "Zaloguj przez Larpnet" SSO, larpnet-config `write_synapse_sso_config`) (the rest of the addon still comes from the upstream clone): `blockbot_larpnet_is_allowed_searchbot()` lets Googlebot, Bingbot, DuckDuckBot, Yandex, Seznam, Applebot, Qwant, Mojeek through before the crawler/searchbot rejects. Needs its own `COPY` in the final Dockerfile stage because the builder's friendica-addons clone would overwrite it. Re-diff against upstream on every Friendica upgrade (the commit adding it is the unmodified upstream file, the next one the larpnet change) |
| `src/Util/LarpnetSeo.php` | New file. Multibyte-safe excerpts, escaping, meta/OG/Twitter tag and JSON-LD builders, `NOINDEX_MODULES`, and `defaultHead()` (site-wide defaults) |
| `src/App/Page.php` | (also listed above) calls `LarpnetSeo::defaultHead()` before rendering `<head>`, and gives the logged-out front page a descriptive title |
| `src/Module/Item/Display.php` | (also listed above) `addMetaTags()` rewritten: real description, post image/avatar as `og:image`, canonical, `article:*` dates, `DiscussionForumPosting` JSON-LD, page title "<post title> – <author>" |
| `src/Module/Profile/Profile.php`, `src/Module/Profile/Conversations.php` | Call `LarpnetSeo::profileHead()` (description, canonical, `og:type=profile`, `ProfilePage` JSON-LD). `/profile/<nick>` itself is served by `Conversations` (via `Profile\Index`), `/profile/<nick>/profile` by `Profile` |
| `src/Module/RobotsTxt.php` | More disallows (login-only pages that return 200), `/photo` and `/avatar` allowed, `Sitemap:` line |
| **Native apps open links** | `src/Module/WellKnown/LarpnetAppLinks.php` (new; `androidFingerprints()` also feeds Play Integrity) serves `/.well-known/apple-app-site-association` and `/.well-known/assetlinks.json` for `/display/`, `/profile/`, `/item/`, `/objects/` (never `/oauth/`). Android's Play signing key comes from `bin/console config larpnet android_cert_sha256 "AA:BB:..."`. Route in `static/routes.config.php`; `addon/blockbot/blockbot.php` lets both paths through; `src/Module/Manifest.php` lists `related_applications`. `view/theme/larpnet/js/app-banner.js` offers "Open" via `larpnet://open?url=` (Android `intent://` with the Play fallback; iOS tries the scheme, then the App Store); Safari's banner gets `app-argument`. |
| **Browser handler for fediverse links** | `src/Module/LarpnetOpenLink.php` (new, `/open-link?target=%s`) turns `web+mastodon://follow` into `contact/follow`, `web+mastodon://share` into `compose?body=`, and `web+ap://` into `search?q=https://...`. Registered per browser by the "Fediverse links" button that `view/theme/larpnet/js/protocol-handler.js` adds to Settings > Display. |
| **Groups and pages from your account** | Logged in, `register?type=group|group-restricted|group-private|page|news` shows `register_linked.tpl` (`Register::larpnetLinkedAccountForm()`: name, address, kind) instead of the signup form, whose larpnet `register.tpl` has no account-type field (so the old path made *personal* accounts). `larpnetCreateLinkedAccount()` creates it through `src/Model/LarpnetLinkedAccount.php` with the parent's email and a random password (reached only via /delegation), sets `parent-uid`, `account-type` and `page-flags` from `LARPNET_LINKED_TYPES`, and passes `larpnet_linked` so `User::create()` skips the "First Last" name rule. |
| **Groups and pages in the apps** | `src/Module/Api/Mastodon/LarpnetLinkedAccounts.php` (new): `GET/POST /api/v1/larpnet/linked_accounts` (list / create, same model as the web form) and `POST /api/v1/larpnet/linked_accounts/{uid}/token` (a token for the *calling app* for that group/page, so the app can act as it). `LarpnetLinkedAccount::forUser()` only covers a person's own linked accounts and ones in `manage` given to them; a group's/page's token lists nothing, so it can never get a person's token. |
| **Co-admins of groups and pages** | `src/Module/Settings/Delegation.php` (rewritten) + larpnet `settings/delegation.tpl`: as a person, "Groups and pages" lists your groups/pages with Switch and Co-admins (switches via `/delegation?next=settings/delegation`, patched in `src/Module/User/Delegation.php`, whose larpnet `delegation.tpl` adds a Co-admins button per group/page) and New group / New page; as a group/page, owner + co-admins (`manage` rows) with Add/Remove (POST + form token; upstream used GET links) and a name filter. Candidates: `LarpnetLinkedAccount::coAdminCandidates()` -- Larpnet people among the group's/page's contacts. A co-admin's session is read-only, and the upstream "parent user" form is only shown to a person with no groups/pages (upstream let a co-admin detach a page from its owner without a password). Entry points: user menu "Co-admins" while acting as a group/page (`theme.php`), Settings tab renamed in `src/Module/BaseSettings.php`, nav "Add Account" becomes "Groups and pages". |
| `src/Module/LarpnetSitemap.php` | New file, routed as `/sitemap.xml` in `static/routes.config.php`; cached for an hour |
| `src/Module/Home.php`, `src/Module/Admin/Site.php` | (also listed above) "Front page text" in Admin > Site (`larpnet.home_text`, BBCode): rendered server-side next to the login form for logged-out visitors (larpnet `home.tpl` only), and its start becomes the front page meta description (`LarpnetSeo::homeDescription()`) |
| `view/templates/item/compose.tpl` | Adds the poll-creation fields (up to `Question::MAX_OPTIONS` option inputs, multiple-choice checkbox, expiry select) as their own toggle-able section (dedicated toolbar icon, independent of the visibility/permissions panel) on the "post" compose form |
| `view/templates/content/question.tpl` | Replaced the read-only result list with a vote `<form>` (radios/checkboxes per `Question::MAX_OPTIONS`) shown to a logged-in local user who hasn't voted yet and whose poll hasn't expired; falls back to the original read-only results otherwise |
| `view/templates/widget/filter.tpl` | Smarty 4.6 compatibility: `$selected !== null` instead of calling the unregistered PHP function `is_null()`, which Smarty 4.6 deprecates (a warning in the log on every template compile) |

**Why `addon/larpnet_fcm/` hand-rolls FCM instead of using the `kreait/firebase-php` SDK:** that SDK's cache layer (`beste/in-memory-cache`) hard-requires `psr/cache ^2.0||^3.0` at every version, which conflicts with `divineomega/password_exposed`'s `psr/cache ^1.0` pin (used by `src/Model/User.php` for password-breach checking) — a real, unavoidable dependency conflict, not a version-pinning nuance. Bundling the SDK in the addon's own `vendor/` doesn't help either: `Psr\Cache\CacheItemPoolInterface` is a single global PHP class, so whichever `vendor/autoload.php` loads first (root's) wins for the whole request regardless of which addon's `vendor/` tree declares a conflicting version. Resolving this would require bumping `password_exposed` to `^5`, which renamed its namespace (`DivineOmega\PasswordExposed` → `JordJD\PasswordExposed` after a maintainer handoff) — a fork-local patch to security-adjacent core code, for an unrelated push-notification feature. Hand-rolling the ~50 lines of RS256 JWT signing (`openssl_sign()`) and FCM HTTP v1 calls (`DI::httpClient()`) avoided that entirely.

## Building and deploying

Merging to `larpnet` alone does **not** publish anything — publishing to prod requires a deliberate release. After merging:

```bash
git checkout larpnet && git pull
git tag release-$(date +%Y.%m.%d)      # add -2, -3 suffix if releasing more than once a day
git push origin release-$(date +%Y.%m.%d)
```

Pushing a `release-*` tag triggers CI (`.github/workflows/build.yml`), which retags the current `:prod` as `:oldprod` (a one-step rollback target), then builds and publishes the new image as `:latest`, `:prod`, and the immutable `:prod-{GIT_SHA}` (a permanent audit trail of every image ever put in prod).

For a manual/local build:
```bash
cp .env.example .env       # fill in REGISTRY_URL, REGISTRY_USER, REGISTRY_PASSWORD
./build.sh                 # builds and pushes only the versioned tag {FRIENDICA_VERSION}-{GIT_SHA}, e.g. 2026.05-2393b52
./build.sh --release       # also promotes to prod (:latest/:prod/:prod-<sha>, rotating :oldprod) - must be run from larpnet; break-glass equivalent of the release-* tag flow for when CI is unavailable
```

If the registry is behind Cloudflare and upload fails, open an SSH tunnel and set `REGISTRY_PUSH_URL=localhost:5000` in `.env`.

### Checking what's actually deployed

A release tag (or `watchtower`'s auto-pull on `larpnet-test`) publishing a new image is not the same as the running container serving it — "restarted" has looked done before while prod kept serving the old code (see `friendica_larpnet_release_process` in the operator's own notes). `GET /build-version.txt` (plain text, served directly by nginx, no PHP involved — see the `location /` fallthrough in `larpnet-config`'s `nginx.conf.template`) answers "what's actually running right now" directly:

```bash
curl -s "https://larpnet.pl/build-version.txt?x=$RANDOM"
curl -s "https://test.larpnet.pl/build-version.txt?x=$RANDOM"
```

Two lines, `git_sha=<short sha>` and `built_at=<UTC build timestamp>` — baked into the image at build time (`ARG GIT_SHA` in the `Dockerfile`, passed by both `.github/workflows/build.yml` and `build.sh`) and reinstalled fresh from the image on every container start by `larpnet-entrypoint.sh`, the same way every other larpnet-patched file is. Compare `git_sha` against `git rev-parse --short HEAD` on the branch you expect to be live, instead of inferring deploy state from an unrelated asset's `Last-Modified` header or just trusting that a restart command was run. Deliberately just a commit sha and a timestamp — nothing about environment, paths, or secrets — so this is safe to leave world-readable.

### Applying the database schema after deploy

This is now automatic. `larpnet-entrypoint.sh` runs `bin/dbstructure-auto-update.sh` on every container start (after copying the patched files/theme/addons, before handing off to `php-fpm`), which applies any pending schema changes (e.g. the `post-question-option-vote` table added for polls). `bin/console.php dbstructure update` is a no-op when the schema is already current, so this runs unconditionally and cheaply on every start, not just after an upgrade — nobody needs to SSH in and run anything by hand after a normal `docker compose pull && up -d`.

Lives under `bin/`, not `scripts/` — `.dockerignore` excludes `scripts/` entirely (it's host-side tooling, like `dbstructure-safe-update.sh` below, never meant to be baked into the image). The first attempt at this feature put the script under `scripts/`, which silently dropped it from the build; the container then crash-looped on every start (`larpnet-entrypoint.sh`'s `set -e` turned the resulting "No such file" into a dead entrypoint) and took down `test.larpnet.pl` until reverted. `bin/` already holds `console.php` and is guaranteed to be in the image, so that's where this lives now.

It has the same self-healing as the older docker-host script (below) for MySQL error 1553 ("Cannot drop index ... needed in a foreign key constraint") — a class of failure where an addon or core table's foreign-key-backed index needs to change and Friendica's schema differ doesn't drop the FK constraint first, which otherwise aborts the *entire* update. It detects that specific failure, drops the offending FK constraint itself (via PHP's PDO, since it's running inside the container already), and retries.

This exact error previously took down an upgrade because `addon/larpnet_fcm/`'s `dbstructure_definition` hook declared a `'foreign'` key on `fcm-token`.`application-id` without a matching entry in `'indexes'` — fixed at the source in that file, but the self-healing stays as a general safety net for any other table that hits the same class of problem in the future.

**Manual/local-dev fallback:** `scripts/dbstructure-safe-update.sh` still exists for running the same self-healing update from the docker *host* (via `docker compose exec` + a `mysql` CLI) without restarting the container — e.g. after editing `static/dbstructure.config.php` and wanting to apply it immediately instead of waiting for the next restart:

```bash
./scripts/dbstructure-safe-update.sh
```

Edit `COMPOSE_FILE`/`FRIENDICA_SERVICE`/`DB_SERVICE` at the top of that script (or override via env vars) to match the target host's compose setup — these differ between `friendica-larpnet` (dev, `.docker/compose.yaml`, services `php`/`db`) and the deployed larpnet-test/prod hosts (services named e.g. `friendica-test`).
