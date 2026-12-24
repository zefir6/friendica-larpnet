# CLAUDE.md

Guidance for this addon specifically. See the repo root `CLAUDE.md` for the
overall project.

## What this addon is

A login bridge to a self-hosted Matrix/Synapse homeserver, AND the
same-origin host for larpnet's own minimal Matrix web client
(`client/`) -- see `larpnet_matrix.php`'s own docblock for the request-level
behavior (routes, JWT contract, profile sync).

**This replaced an earlier design** that redirected into a separately
hosted `vectorim/element-web` container (on its own `chat.<domain>`
subdomain), via a small SSO bridge page. That design was abandoned after
live testing surfaced a reliably reproducible "Unable to restore session"
crypto-store corruption bug. The **confirmed** root cause: the old bridge
page's `?jwt=` handoff skipped a real login and hand-seeded a previous
session's tokens into `localStorage` whenever one already existed, leaving
Element's crypto engine to cold-boot-restore a session it never itself
logged into. This client (`client/src/matrix.js`) never does that: it
only ever resumes a session *it* created, for the same `device_id`,
against the same per-(account, device) crypto store. It originally did a
fresh JWT login on every boot instead, but with the widget reloading on
every Friendica navigation that tripped Synapse's login rate limit (429
`M_LIMIT_EXCEEDED`, confirmed live 2026-10-09). So `obtainSession()` now
reuses its own saved session after checking it with `/whoami`, and falls
back to a fresh JWT login on any doubt -- see its doc comment.
That fix alone is embedding-independent (iframe or popup window, it holds
either way) -- see `js/matrix-chat-widget.js`'s own docblock for a second,
separately-suspected-but-never-fully-confirmed failure mode (destroying and
recreating the iframe across Friendica page navigations racing IndexedDB
teardown) and the current mitigation for it. The widget went iframe ->
popup window -> back to iframe over the course of this addon's development
-- if session-restore corruption ever recurs, re-read that docblock before
re-deriving the history from scratch.

## Why there's no interactive device-verification (SAS/emoji) UI

The client never shows Element-style "Verify this device by comparing
emoji" prompts. A single device can encrypt and decrypt messages in a room
it's a member of without that -- interactive verification establishes
*trust between two devices currently online together*, which is a
different feature from cross-device history recovery (see below, which
this client *does* now implement).

Recovery-key handling is covered by "Encryption modes" below -- the
server *does* hold a per-user recovery passphrase now, in standard mode,
by deliberate product decision.

## `initRustCrypto()` needs a per-(account, device) `cryptoDatabasePrefix`

`matrix.js`'s `loginAndStart()` passes
`cryptoDatabasePrefix: \`${res.user_id}::${res.device_id}\`` to
`client.initRustCrypto()`. **Do not drop this, and do not rename the key
to `storePrefix`** -- `storePrefix` is only the name of the *lower-level*
`rust-crypto/index.js` parameter this gets translated into internally;
passing `storePrefix` directly to the public `client.initRustCrypto()` is
silently ignored (unknown key on a plain object, no error). This is not
hypothetical -- it's exactly what the first attempt at this fix did, and
it shipped and was live-verified as still broken (`indexedDB.databases()`
in a real browser still showed only the old fixed-name database after
deploying it) before the key name was corrected.

Leaving this option unset (or wrong) makes matrix-js-sdk open one
hardcoded-named IndexedDB database shared by *every* account and *every*
device on this origin. Discovered live, the hard way, in two forms:
- Switching Friendica accounts in the same browser without a full storage
  wipe crashed with `Error: the account in the store doesn't match the
  account in the constructor` -- the new account's client tried to open the
  previous account's now-mismatched store.
- Separately, chat login hung *indefinitely* at "Opening Rust CryptoStore"
  in a **completely fresh tab with a freshly-generated device id** -- some
  *other* tab anywhere in the browser (any account, any device) still had
  that one shared store open, and IndexedDB's own `onblocked` semantics
  don't time out on their own. Clearing `localStorage`/IndexedDB in the
  stuck tab didn't help, because the block was held by a *different* tab
  this client has no way to see or close.

Per-(account, device) store names make every login open its own
independent database, so no login can ever be blocked by, or corrupt, any
other account's or device's store -- this isn't a workaround, it's the
actual fix; the bug was never about "a stray tab," it was about not
namespacing the store at all.

## Encryption modes (standard vs. private)

The original design kept the recovery key strictly user-held ("the
operator must never know it"). In practice that was too cumbersome: users
skipped the prompt, lost keys, and saw empty conversations on new devices
(see the larpnet-android/iOS "Unlock chat history" history). As of
2026-10 there are two modes, per user, stored in the `larpnet-matrix-escrow`
table (declared in `static/dbstructure.config.php`):

- **standard (default for everyone, including pre-existing accounts):**
  `larpnet_matrix_escrow_get()` lazily generates a random 256-bit
  passphrase, stores it secretbox-encrypted with `LARPNET_MATRIX_ESCROW_KEY`
  (per-deployment env var -- without it escrow is off and every client
  behaves like private mode), and hands it to the user's own authenticated
  clients: native apps get it as `encryption` in `POST /larpnet_matrix`,
  the web client fetches it from `POST /larpnet_matrix/encryption`
  (session + `X-CSRF-Token`, never inlined into the page HTML). Clients use
  it as an ordinary Matrix recovery *passphrase*, so the existing
  setUp/reset/restore code on every platform works unchanged. **Threat
  model: the operator (anyone with the DB and the env key) can decrypt the
  user's backed-up history.** That is the accepted trade-off of this mode.
- **private (opt-in from chat settings on any client):** the client
  rotates secret storage + key backup to a key only the user knows
  (`resetRecovery()`), and only *then* calls `set_private`, which deletes
  our copy. Protects messages from then on. Backups encrypted under the old
  escrowed key are deleted by the reset, but an operator could have copied
  them before -- the UI only promises "no access to new messages".
  Switching back (`prepare_standard` -> reset -> `confirm`) issues a brand-new
  passphrase.

`state` = `pending` (passphrase issued, not yet applied to the Matrix
account) or `active`. The client decision tree lives in
`client/src/encryption.js`'s `ensureEncryption()` and is mirrored in the
native clients -- keep them in step:

| server state | device status | action |
|---|---|---|
| pending | needs_setup | `setUpRecovery(passphrase)`, confirm |
| pending | ready | `resetRecovery(passphrase)`, confirm (force-migrates a legacy user-chosen key; this device's keys get re-uploaded) |
| pending | needs_restore | try restore with passphrase (another device may have applied it); else prompt for the OLD key once ("legacy" prompt), then migrate |
| active | needs_restore | restore with passphrase; on failure fall back to the manual prompt -- **never reset** |
| active | needs_setup | `setUpRecovery(passphrase)` |

**Why a locked device never force-resets:** `bootstrapSecretStorage()`
only exports cross-signing private keys it holds locally, so a reset from a
device that was never unlocked would create secret storage *without* them,
and re-creating cross-signing needs a UIA stage these JWT-only accounts
don't have (see below). So a legacy account migrates from whichever of the
user's devices is (or gets) unlocked first. Users who have lost their old
key and have no unlocked device are currently stuck with the manual
prompt. A clean fix for them would need a full cross-signing identity
reset, which needs Synapse's admin
`_allow_cross_signing_replacement_without_uia` window first -- not built,
pending a decision on giving this addon a Synapse admin token.

**Old app builds are rejected at chat login.** Android < 0.23.0 and iOS <
1.31 predate standard mode: on an account with no secret storage they make
the user create their *own* recovery key, which leaves every other client
(web included) asking for it -- seen live on prod 2026-10-10, right after a
`reset-chat-e2ee.sh` wipe. `POST /larpnet_matrix` now answers those builds
(identified by their `larpnet-android/<ver>` / `larpnet-ios/<ver>`
User-Agent; anything else passes) with `426 app_update_required` --
`larpnet_matrix_outdated_app_min_version()`. Raise the floor per deployment
with `LARPNET_MATRIX_MIN_ANDROID_VERSION` / `LARPNET_MATRIX_MIN_IOS_VERSION`.
For iOS this is a range, not a floor: only 1.8 <= v < 1.31 is rejected
(`LARPNET_MATRIX_LEGACY_IOS_FROM`). The App Store release reset the version
to 1.6 on 2026-10-14, below the old test-build numbers, so a plain floor
locked every current iOS build out of chat. Never number an iOS release
inside 1.8-1.30 again (go from 1.7 to 1.34+ or 2.0).
Not 401/403: larpnet-ios force-logs-out on those.

Admin support: the passphrase for a user can be recovered with the DB row
and the env key (`sodium_crypto_secretbox_open` over base64-decoded
`passphrase-enc`, nonce = first 24 bytes, key = `sha256(LARPNET_MATRIX_ESCROW_KEY)`).

## Cross-device key recovery (`client/src/recovery.js`)

Each browser/profile is a separate Matrix "device" with its own independent
E2EE identity. Without cross-signing + key backup, a new device (or the
same account in a different browser) can never decrypt messages from
before it existed -- confirmed as a real, reported problem (a user's own
message showed as undecryptable in a second browser). `recovery.js` fixes
this with the standard Matrix answer: a client-side-generated recovery key
("Security Phrase" in Element terms) that encrypts a server-side backup of
room keys. `App.jsx` drives two flows off `getRecoveryStatus()`:

- **`needs_setup`** (first ever device for this account): `setUpRecovery()`
  bootstraps cross-signing + secret storage + key backup, and returns the
  generated key for `RecoveryKeyModal` to show the user exactly once. We
  keep no copy anywhere -- if they lose it, see the last bullet below.
- **`needs_restore`** (secret storage already exists remotely, this device
  just doesn't have the key yet): `RecoveryKeyModal` prompts for the
  existing recovery key; `restoreFromRecoveryKey()` decodes it and runs
  all three steps in the next section below, in order. Skippable -- the
  device still works for *sending* new messages either way, but (until
  this three-step dance completes) those messages won't be recoverable by
  *any* device either, including this account's own future devices -- see
  below for why.

**`getRecoveryStatus()`'s per-device check, and why `isSecretStorageReady()`
is the wrong one -- confirmed live, this was shipped broken once already:**
`crypto.isSecretStorageReady()` is an ACCOUNT-level check -- once *any*
device has ever bootstrapped secret storage, it returns `true` on *every*
device of that account forever after, including ones that have never
unlocked it themselves. A version of this file that gated on it sent a
brand-new device straight to `'ready'` with **no prompt at all**, while
that device was completely unable to decrypt anything -- confirmed by
sending a real message from that "ready" device to another account, then
opening a genuinely fresh third device and getting
`"Nie można odszyfrować wiadomości"` with no way to fix it through the UI.
The correct per-device signal is `getActiveSessionBackupVersion()`: `null`
until *this specific device* has actually loaded/enabled the backup
decryption key.

**`restoreFromRecoveryKey()` is three steps, not two -- confirmed live,
shipped broken *twice* before landing correctly:**
1. `loadSessionBackupPrivateKeyFromSecretStorage()` -- reads the actual
   backup decryption key (a *different* secret, `m.megolm_backup.v1`) out
   of secret storage using the recovery key, and caches it locally.
   Skipping this makes step 2 throw `"No decryption key found in crypto
   store"` even with the right recovery key already cached via
   `getSecretStorageKey` -- confirmed live. This is also what makes
   `getActiveSessionBackupVersion()` go non-null.
2. `restoreKeyBackup()` -- downloads and decrypts whatever *other*
   devices have already backed up. The "read old history" half.
3. **`bootstrapCrossSigning()`, called again** -- easy to assume this
   step is unnecessary once 1-2 succeed, since `getRecoveryStatus()`
   already reports `'ready'` at that point. It's not: without it,
   `crypto.checkKeyBackupAndEnable()` keeps reporting the backup as
   *untrusted* (confirmed live: `[RustBackupManager] Key backup present
   on server but not trusted: not enabling key backup`, repeating on
   every sync), which means this device's own *new* outgoing messages
   are silently never uploaded to backup either -- steps 1-2 alone only
   fix reading, not being read *from* in the future. Calling
   `bootstrapCrossSigning()` again on a device that didn't create the
   keys is safe specifically because secret storage is already unlocked
   at this point: the SDK takes a different, UIA-free internal path that
   just imports and caches the existing keys locally (confirmed live via
   its own log line: `"Cross-signing private keys not found locally, but
   they are available in secret storage, reading storage and caching
   locally"`) -- it does not attempt to create or overwrite anything, so
   this is not the same operation as `setUpRecovery()`'s first-ever call
   and does not carry the same "never call this on an account that
   already has keys" warning that applies to `resetEncryption()`.
   Isolated and verified safe in a disposable Node script against the
   real account *before* this was ever tried live, given how badly the
   `resetEncryption()` experiment went earlier this session.

Only `resetKeyBackup()` -- called internally by `setUpRecovery()`'s
`bootstrapSecretStorage({ setupNewKeyBackup: true })` -- generates and
caches the backup decryption key directly *and* establishes trust in one
call, which is why the device that runs *setup* doesn't need any of this
three-step dance but every device that *restores* does.

**Empirically confirmed against `test.larpnet.pl`'s Synapse this session
(important, non-obvious constraints for anyone touching this again):**

- A **first-ever** `POST /keys/device_signing/upload` for an account needs
  no User-Interactive-Auth (UIA) at all, even though this addon's accounts
  are JWT-only (no password ever set). This is why `setUpRecovery()`'s
  `authUploadDeviceSigningKeys` callback can just do `makeRequest({})` and
  succeed.
- **Overwriting *existing* cross-signing keys is a different story**:
  Synapse demands a UIA stage for that, and a JWT-only account has *none*
  available (`flows: []` in the 401 body) -- there is no `m.login.dummy`
  fallback offered here. **Never call `client.getCrypto().resetEncryption()`**
  (or otherwise try to re-bootstrap cross-signing on an account that already
  has it) -- it is not just blocked, it is destructive on failure: confirmed
  live that a failed reset can delete the account's existing key backup
  (an early, UIA-free step in `resetEncryption()`'s sequence) *before*
  hitting the UIA wall on cross-signing, leaving the account with no key
  backup and no way to create a new one via the client either. `setUpRecovery()`
  must only ever be called when `getRecoveryStatus()` says `needs_setup`
  (i.e. cross-signing/secret storage have *never* existed for this account)
  -- that check is the whole safety mechanism.
- **Resetting the recovery key on purpose (`resetRecovery()`, exposed in
  Settings) -- built and confirmed live, this section previously flagged
  it as untested:** from a device that already has cross-signing ready
  locally, `bootstrapSecretStorage({ setupNewSecretStorage: true, setupNewKeyBackup: true, createSecretStorageKey: ... })`
  rotates *just* the secret-storage key and the key-backup version, without
  touching cross-signing at all -- confirmed live to avoid the
  `device_signing/upload` UIA wall entirely, exactly as this section
  originally guessed. This is also the fix for "a user genuinely loses
  their recovery key": there's no way to recover the *old* one, but this
  device (already unlocked) can issue a fresh one at any time.

  **One non-obvious extra step:** resetting the backup version alone is
  not enough to stop a *brand-new* message from leaking under the old
  session. The room's *currently active* megolm outbound session survives
  the reset untouched, and the very next message sent in that room
  re-uploads that *same* session to the fresh backup version. Fixed by
  calling `crypto.forceDiscardSession(roomId)` for every joined room
  *before* the `bootstrapSecretStorage()` call, forcing a genuinely new
  outbound session on the next send. `resetRecovery()` does this for every
  currently-joined room; don't drop it if this is ever refactored.

  **What this reset does *not* achieve, confirmed by live-testing the
  deployed feature on test.larpnet.pl (not just a spike) -- read the UI
  copy literally, it undersells this correctly:** `forceDiscardSession`
  only stops *new* messages from reusing the old session. It does nothing
  about the *inbound* sessions the resetting device already holds locally
  for messages it has already decrypted -- and that device's ordinary
  background key-backup upload keeps re-archiving those already-cached
  sessions into the fresh backup version as it runs. In a live test, a
  genuinely fresh device (new device_id, empty crypto store, confirmed via
  network trace) that restored via the *new* passphrase right after a
  reset could still decrypt every pre-reset message, not just post-reset
  ones -- because the still-logged-in resetting device had already
  re-uploaded them. Explicitly discussed with the user and this is fine:
  the intended use case for this feature is "I forgot my old
  passphrase/key and want to set a new one," not "shred my history on
  every device." A device that already has the keys locally is *supposed*
  to keep working after a reset -- that's a feature, not a leak. Achieving
  a real history-shred (matching what e.g. Element's "reset cryptographic
  identity" flow does) would require the resetting device to also discard
  its own local crypto store and become a new device_id/login, which
  `resetRecovery()` deliberately does not do. Don't "fix" this without
  raising it with the user first -- it was a deliberate call, not an
  oversight.
- **User-chosen passphrases, not just random keys (`setUpRecovery()`/
  `resetRecovery()`'s optional `passphrase` argument) -- built and confirmed
  live:** `crypto.createRecoveryKeyFromPassphrase(passphrase)` derives the
  real secret from the phrase via PBKDF2 (per the Matrix spec) and stores
  the salt/iterations -- not the phrase -- in the key's public metadata.
  `restoreFromRecoveryKey()` tries the input as an encoded recovery key
  first, and if that fails to decode, re-derives it as a passphrase using
  `deriveRecoveryKeyFromPassphrase()` against that same public metadata.
  Confirmed live: the derived bytes exactly match the original private key.
  Still entirely client-side either way -- this addon's PHP side never
  sees the phrase any more than it ever saw the random key.

## Chat header shows who you're talking TO, never your own name

`App.jsx`'s header briefly showed `config.displayName` (the *viewer's* own
larpnet name, injected by `larpnet_matrix_content()`) -- backwards: a chat
header should say who you're talking to, not remind you who you are. Fixed
by computing the header title from the selected room via the same
`roomDisplayName()` helper the room list already used (moved into
`matrix.js` so both share it), and dropping the now-unused
`config.displayName` field entirely (`larpnet_matrix_content()` no longer
injects it). If this regresses, check that the header is deriving its title
from `client.getRoom(selectedRoomId)` + `roomDisplayName()`, not from
anything describing the logged-in user.

## Popup layout and timeline scrolling

- **Popup layout setting** (`lnc_popup_layout` in localStorage, Settings ->
  "Lista rozmów obok czatu"): `'switch'` (default) shows the room list *or*
  the conversation in the corner popup, full width, with a "←" back button;
  `'side'` keeps them side by side and widens the popup (420px -> 680px).
  The panel width lives in the *parent* page (`view/theme/larpnet/css/matrix-chat-widget.css`),
  so the client tells `js/matrix-chat-widget.js` via
  `postMessage({type: 'larpnet-chat-layout', layout})` (same-origin + iframe
  source checked), and the widget also reads the same localStorage key on
  page load. Full-page mode ignores the setting. Narrow iframes (<= 600px,
  e.g. phones) always use single-pane.
- **Timeline scrolling needs `min-height: 0`** on `.lnc-conversation` and
  `.lnc-timeline` (flex items default to content height, so without it the
  conversation grew and pushed the composer off-screen instead of scrolling),
  and every ancestor of `#app` needs a real `height`, not just min-height
  (full page is a standalone document since 2026-11: `html, body, #app` are
  `height: 100%`, no site nav or card around it).
  `Conversation.jsx` "sticks to bottom" only while the user is near the
  bottom; a ResizeObserver re-scrolls after async image decrypts/backfill.
  Only user input (wheel, touch, key, pointer) scrolling upward unpins. Judging
  by distance or direction alone, a pending scroll event that ran after content
  grew or shrank left a room opened above its newest message (2026-11).

## Display settings, profile links, emoji shortcodes

- Local-only (localStorage) preferences, like `lnc_popup_layout` above:
  `lnc_show_timestamps` (relative times in the room list),
  `lnc_show_message_times` (absolute time beside every message, default
  off; a full-date tooltip on each bubble is always there) and
  `lnc_room_list_width` (side-by-side layouts only, set by dragging
  `.lnc-resizer`, clamped 180-480px and to leave the conversation 280px;
  double-click resets to 280).
- Full-screen chat on a window >= 1100px shows room info as a right-hand
  column (`RoomInfoModal` with `variant="panel"`), Messenger-style; "Info"
  toggles it (`lnc_info_panel`). Narrower windows and the corner popup keep
  the overlay.
- Member names in Room info and sender names above incoming messages link
  to `/profile/<nickname>` via `matrix.js`'s `profileUrlForUserId()` (local
  mxids only). Full page opens a new tab; the corner popup uses
  `target="_top"` so the parent page navigates and the widget survives.
- `:wave:`-style shortcodes come from the `gemoji` package (GitHub's names,
  same as Slack/Discord) via `client/src/emojiShortcodes.js`. `Composer.jsx`
  replaces a just-closed `:name:` live, offers suggestions after `:xx`
  (only at start or after whitespace, so `12:30` doesn't trigger it;
  Enter/Tab picks instead of sending), and runs `replaceShortcodes()` over
  the whole message on send for pasted text. Unknown names stay as typed.
- The user's own mxid is shown copyable in chat Settings and in the
  `/settings/addons` "Czat" panel (`larpnet_matrix_addon_settings()`).

## Matrix displayname sync -- why it matters for names shown to *other* users

Matrix's own displayname for an account is only ever set by that account
setting it on itself. `larpnet_matrix_sync_profile()` pushes the
currently-authenticated user's own larpnet name to their own Matrix profile
on each throttled page load -- but that only ever covers the *viewer*.
Anyone who's never opened chat has no Matrix displayname at all, so they'd
show up to *everyone else* as a raw `@localpart:server` mxid -- in the room
list, and in any group room they're a member of (matrix-js-sdk's own
multi-member room-name summary reads each member's real Matrix
displayname, so this isn't just a room-list cosmetic issue).

Three layers close this gap, each covering what the one before it misses:
1. `client/src/matrix.js`'s `resolveDisplayName()` -- client-side, maps a
   mxid back to a Friendica name via `config.contacts` (same list the
   picker uses). Instant, but only covers 1:1 DMs with a *published*
   profile, and doesn't fix group-room naming (that comes from Matrix's
   own summary, not this client's rendering).
2. `larpnet_matrix_content()` syncing the active `?dm=` target's own
   Matrix profile, not just the viewer's. Fixes it at the source (once
   synced, *everyone* sees that person's real name, including in group
   rooms), but only for users someone has actually opened a DM with via
   that route (not e.g. someone only ever reached through the picker).
3. `larpnet_matrix_cron()` (registered on the `cron` hook) -- eventually
   syncs every local user, closing the remaining gap (picker-only
   contacts, group members never DMed directly). **Only fires on a
   deployment with an active worker daemon.** The test stack deliberately
   has none (see root `CLAUDE.md`'s "Test/staging environment" isolation
   design) -- this is inert there by construction, not a bug, and can't be
   live-verified on `test.larpnet.pl` for that reason. Verify it (if ever
   in doubt) on a deployment that actually runs a worker, or by invoking
   `larpnet_matrix_cron()` manually.

**All three of the above were completely inert for a long time before
anyone noticed**, because of one thing none of them had anything to do
with: `larpnet_matrix_sync_profile()`'s server-side calls to Synapse (via
`LARPNET_MATRIX_INTERNAL_URL`) were being silently blocked by Friendica's
own SSRF protection the whole time (`system.block_private_addresses`,
default `true` -- `src/Util/Network.php`'s `isPrivateTarget()`, checked by
every `DI::httpClient()` call). An internal Docker-network address is by
definition non-public, so every single sync attempt failed before ever
reaching Synapse -- and failed *silently*, because the failing calls' own
results were never checked either (see the "stop silently swallowing"
fix), so there was nothing to notice. Two separate, compounding bugs, both
now fixed: `larpnet_matrix_allow_internal_host()` (called from
`larpnet_matrix_settings()`, so it self-heals on any redeploy without
needing the addon disabled/re-enabled) adds
`LARPNET_MATRIX_INTERNAL_URL`'s own host to Friendica's documented escape
hatch, `system.allowed_internal_hosts`, rather than disabling the
protection wholesale.

**A third, separate bug was still masked underneath that one**: every
`DI::httpClient()->request()` call in `larpnet_matrix_sync_profile()` used
the option key `'header'` (singular) -- Friendica's HTTPClient (a Guzzle
wrapper) actually reads `'headers'` (plural, Guzzle's own
`RequestOptions::HEADERS`), as an **associative** array (`['Name' =>
'value']`, not `"Name: value"` strings -- see `src/Model/GServer.php` for
a confirmed-correct example elsewhere in core). This meant **no header was
ever actually sent on any of these calls**, `Authorization` included.
Login still worked (Synapse's JWT login doesn't require auth), which is
exactly why the SSRF fix above looked like it had worked -- the account
got auto-created, just with Synapse's own bare-localpart default
displayname, because every *authenticated* call after login
(`GET`/`PUT .../profile`, media upload) failed with `M_MISSING_TOKEN`.

**The 2026.08-rc upstream merge broke the SSRF fix again (found 2026-12-06):**
core now reads `system.allowed_internal_hosts` as a comma-separated *string*
(`Network::isRestrictedHost()` casts it with `(string)`), while this addon
had stored an array -- "Array" matched nothing, so profile sync, the web
pusher registration and the keyshare cron were all blocked again (log:
"Array to string conversion" in `Network.php`, then return code 0).
`larpnet_matrix_allow_internal_host()` now writes the string and rewrites
an old array on the next request.

If profile sync ever seems inert (or half-working -- account exists but
name never updates) again, check this and the SSRF entry above, not the
three layers earlier in this section -- they were never actually the
problem, twice now.

## Push notifications: custom Matrix push gateway, not Sygnal

`POST /larpnet_matrix/push` implements the Matrix Push Gateway API
(https://spec.matrix.org/latest/push-gateway-api/) directly in this addon,
for the native iOS/Android clients' background message notifications.
Deliberately not a separately deployed Sygnal instance -- the contract is
one HTTP call in (`{notification: {event_id, room_id, counts, devices: [...]}}`),
one JSON object out (`{rejected: [...]}`), and both delivery backends (FCM,
APNs) already need hand-rolled provider-auth signing code in this
codebase regardless (see `addon/larpnet_fcm`'s RS256 JWT and
`larpnet_matrix_apns_jwt()`'s ES256 JWT) -- running a whole extra Python
service for one HTTP relay would be more deployment surface for no real
benefit. See `larpnet_matrix_push_notify()`'s own doc comment for the
full request/response shape.

**Auth**: a shared secret (`LARPNET_MATRIX_PUSH_SECRET` env var, same
per-deployment convention as `LARPNET_MATRIX_JWT_SECRET`) passed as
`?key=` on the URL a client registers as its pusher's `data.url` --
Synapse itself defines no gateway-auth mechanism (a gateway is normally
just trusted once a homeserver is configured to reach it), so this is
defense in depth against something unrelated on the internet triggering
FCM/APNs sends through this endpoint, not a real trust boundary between
us and our own homeserver.

**App ID contract** (plus the server-registered `pl.larpnet.web`, see
"Chat notifications" above): `LARPNET_MATRIX_APP_ID_ANDROID` (`pl.larpnet.android`)
and `LARPNET_MATRIX_APP_ID_IOS` (`pl.larpnet.ios`) are the exact `app_id`
values each native client must register with Synapse
(`POST /_matrix/client/v3/pushers/set`) -- a cross-repo contract, the same
way `OAUTH_REDIRECT_URI` has to byte-for-byte match between
`larpnet-android` and this server. `pushkey` is simply the raw FCM
registration token (Android) or APNs device token (iOS); this gateway is
stateless and keeps no registration table of its own -- Synapse's own
pusher table is the only place that mapping lives, which is also why a
dead pushkey just gets returned in `rejected` rather than looked up or
deleted anywhere here.

**How a client learns this gateway's own URL**: `push_gateway_url` in
`larpnet_matrix_identity()`'s response (so both `larpnet_matrix_content()`
for web and `larpnet_matrix_post()` for native apps carry it, though only
native apps register a pusher at all) -- computed by
`larpnet_matrix_push_gateway_url()` as this site's own base URL plus
`?key=<LARPNET_MATRIX_PUSH_SECRET>`, or null if the secret isn't
configured. The secret is deliberately never handed to a client on its
own: only this pre-built URL, since the client ships inside a public app
binary and must never be able to reconstruct or leak the raw secret in
isolation. Each native client's pusher registration sets
`data.format = "event_id_only"` on the Matrix side too (`PushFormat.EVENT_ID_ONLY`
in the Kotlin/Swift bindings) -- redundant with this gateway only ever
forwarding `event_id`/`room_id` regardless, but it's the flag that makes
Synapse itself omit full content from the `/push/v1/notify` call in the
first place, so both layers agree on the same "never send content"
guarantee independently.

**Never leaks plaintext to Apple/Google.** For Android: only `event_id`/
`room_id` go into the FCM message, and it's sent via
`larpnet_fcm_send_data_message()` (data-only, no `notification` block) --
never the existing `larpnet_fcm_send_to_tokens()`, which always includes
a real plaintext title/body and exists only for classic Friendica
notifications. For iOS: the APNs alert text is always the same static
placeholder (`"Larpnet" / "New message"`) with `mutable-content: 1`, so
Apple's servers see nothing beyond that placeholder -- the real
sender/preview is filled in on-device by the Notification Service
Extension after it decrypts the referenced event locally via
MatrixRustSDK's `NotificationClient`, same pattern Element X's iOS client
uses for encrypted rooms. A pure `content-available`-only background push
was deliberately not used instead: it doesn't invoke the NSE for content
modification and has no delivery-time guarantee, whereas an alert push
does both. As of 2026-10, `content-available: 1` is also set *alongside*
the alert (see `larpnet_matrix_apns_send()`'s own doc comment) so the main
app additionally gets a best-effort background wake to run a Matrix
catch-up sync -- additive only, the alert/NSE guarantees above are
unchanged.

**Config: env vars, same as this addon's other `LARPNET_MATRIX_*` settings**
(deliberately not admin-config the way `larpnet_fcm`'s
`fcm_service_account_json` is -- both are valid places in this codebase
for a secret to live, this one just follows the convention already
established for everything else `larpnet_matrix_settings()` reads,
rather than introducing a second pattern):
- `LARPNET_MATRIX_APNS_KEY_ID`, `LARPNET_MATRIX_APNS_TEAM_ID` -- plain
  strings from the Apple Developer portal's Keys page.
- `LARPNET_MATRIX_APNS_KEY_PEM_B64` -- the `.p8` file's contents,
  **base64-encoded** (`base64 -i AuthKey_XXXX.p8 | tr -d '\n'`), not the
  raw PEM: a `.p8` key is multi-line, and a literal embedded newline in
  a `.env` file's value isn't reliably supported across every
  parser/deployment tool in this project's chain (docker compose,
  systemd `EnvironmentFile`, ...). `larpnet_matrix_apns_send()`
  `base64_decode()`s it back before use.
- `LARPNET_MATRIX_APNS_TOPIC` -- optional, defaults to `pl.larpnet.ios`.
- `LARPNET_MATRIX_APNS_USE_SANDBOX` -- optional bool (`true`/`1`),
  defaults false/production. Only set this for a build run straight
  from Xcode onto a device with a development provisioning profile --
  TestFlight and App Store builds both use the production APNs
  environment regardless of which internal/external track they're on.
- `LARPNET_MATRIX_PUSH_LOG` -- optional bool, default off. On, every
  push gateway delivery and every FCM/APNs failure (missing config
  included) is appended to `larpnet-push.log` in Friendica's base dir
  (`/var/www/html`, i.e. `html_data/` on the docker host; nginx denies
  `*.log`). Off, failures still go to `friendica.log` as warnings. See
  `larpnet_matrix_push_log()`.

Same Apple Developer account/app either way, so (unlike
`LARPNET_MATRIX_JWT_SECRET`, deliberately per-deployment since test and
prod are separate Matrix homeservers with separate user data) these five
vars are the same values on both `test.larpnet.pl` and prod once both
are wired for push -- no need to mint a second APNs key for test.

**The DER-to-raw ECDSA signature conversion
(`larpnet_matrix_der_ecdsa_to_raw()`) is not optional and easy to get
wrong.** `openssl_sign()` on an EC key always produces a DER-encoded
signature (a SEQUENCE of two INTEGERs); JWS ES256 (what APNs' auth JWT
requires) instead needs the raw, fixed-width 64-byte R||S concatenation.
A DER signature handed to APNs as-is is simply rejected -- there is no
PHP built-in for this conversion. Verified correct via 200 real
sign/convert/reconstruct-DER/`openssl_verify()` round trips in a scratch
script before this shipped (not just eyeballed against the RFC), since a
subtly wrong byte-padding here would silently produce a JWT that fails
verification 100% of the time in production while looking
completely fine in code review.

## Chat notifications, unread counts, mute (2026-10)

- **Gateway URL path.** Synapse rejects any HTTP pusher whose `data.url`
  path isn't exactly `/_matrix/push/v1/notify` (a query string is fine).
  Until 2026-10 `push_gateway_url` was `.../larpnet_matrix/push`, so every
  native `pushers/set` failed and **chat push never reached a phone**. It
  is now `<base>/_matrix/push/v1/notify?key=…`, and larpnet-config's nginx
  maps that exact path onto `larpnet_matrix/push`. Without that nginx
  location the request lands on Synapse and push breaks again.
- **Server-side device.** `larpnet_matrix_server_token()` logs in once per
  user with the fixed `device_id` `LARPNET_SERVER` and caches the token in
  pconfig (`server_token`). Profile sync, mutes and the web pusher all use
  it. Profile sync used to create a new device on every hourly run.
- **Web/ntfy chat push.** `larpnet_matrix_ensure_web_pusher()` registers a
  pusher with app_id `pl.larpnet.web`, pushkey = the user's ntfy topic, in
  the *full* format. It runs on chat open, `POST /larpnet_matrix` and cron.
  The gateway (`larpnet_matrix_push_deliver_web()`) sends sender and room
  name only (never text; it's E2EE) to ntfy, tagged `larpnet-chat`, with
  `room`/`event` in the click URL. Browsers get it via Web Push or SSE
  (`view/theme/larpnet/js/sw.js` handles chat specially). The
  ntfy-flavoured Android build gets it on the same topic and decrypts the
  preview locally.
- **Badge-only pushes.** Synapse calls the gateway with an empty
  `event_id` (counts only) whenever read receipts change the count. These
  never alert, and are the only "read on another device" signal:
  - iOS gets an `aps.badge` + `content-available` push (`type:
    chat_counts`, `unread`), which wakes the app to catch up and remove
    notifications of chats that are now read.
  - Android gets a normal-priority FCM data message `type: chat_counts`
    (empty `event_id`, `unread`) for the same purpose. App builds before
    0.29 ignore it (no `event_id`).
  - Web stores the count in pconfig `unread_rooms` for
    `GET /larpnet_matrix/unread`, which feeds the corner bubble's badge.
  - Normal pushes carry `unread` as well: FCM data `unread`, APNs
    `aps.badge`, plus `type: chat`. APNs chat pushes set
    `apns-collapse-id` = event id, so a Synapse retry replaces rather than
    repeats; classic `larpnet_apns` pushes use `social:<nid>` /
    `mail:<id>` and `thread-id: social`.
- **FCM access token is cached** (55 min, `DI::cache()`). Minting one per
  send made the gateway answer Synapse slowly, which caused retries and
  duplicate notifications. Delivery stays synchronous (Synapse needs the
  `rejected` list, and the test stack has no worker daemon).
- **Badge semantics.** The count is the number of rooms with unread
  notifications (Synapse's default `group_unread_count_by_room`). Muted
  rooms never count.
- **Mute.** `POST /larpnet_matrix/mute` takes `{action: list|mute|unmute,
  room_id, until?}` and always returns `{mutes: {roomId: untilMs|null}}`.
  Auth is the same as `/encryption`.
  - Applying a mute writes a per-room override push rule (rule_id = room
    id, `actions: []`, the same shape the Rust SDK/Element call Mute), so
    Synapse stops pushing everywhere.
  - Timed mutes are stored in account data `pl.larpnet.mute_until` (for
    display) and pconfig `mute_expiries`. `larpnet_matrix_cron()` and every
    `list` call lift expired ones.
  - Clients never write the push rule themselves, so expiry stays
    server-enforced.
- **Read receipts.** Every client now sends them (web:
  `client/src/notifications.js` `markRoomRead()`, only while
  `isChatActive()`: document visible and focused, and the widget panel
  open, which the widget posts as `larpnet-chat-panel`). Before this, no
  client sent any, so unread counts never cleared from our own apps.
- **Web client wiring.**
  - The iframe posts `larpnet-chat-unread` to the widget for a live badge.
  - The client reports `{roomId, active}` to the service worker, which
    skips notifications for a room on screen.
  - `?room=` in the chat URL opens that room.

## Warm-up: every web user gets an E2EE device (2026-10)

A message is only encrypted to the devices its recipients have *when it
is sent*. Someone who had never opened chat had no device with keys (the
server's `LARPNET_SERVER` device never uploads any), so the first message
to them was encrypted to nobody and showed "Nie można odszyfrować
wiadomości" forever. Reproduced on test.larpnet.pl 2026-10-23: test
Synapse had 7 chat accounts for 92 Friendica users.

Fix: `view/theme/larpnet/js/matrix-chat-widget.js` (`maybeWarmUp()`)
loads the chat iframe into the *closed* panel once per 24 h per account
(localStorage `lnc_warmup_<nickname>`; a 10 min claim keeps a second tab
from booting a second client on the same crypto store). The normal boot
creates the device and, in standard mode, key backup; `App.jsx` posts
`larpnet-chat-ready` afterwards. Later warm-ups let that device collect
queued room keys and back them up for the user's other devices. Opening
the bubble reuses the running iframe. Nothing changes while the panel is
closed: no read receipts (`isChatActive()`), and notifications come from
the service worker, not the client.

Not covered: a user who never visits the site or opens an app after this
shipped. The native apps create their device at launch (`ensureClient()`)
but only run `ensureEncryption()` on the chat screen, so app-only users
still get no backup until they open chat.

## Key files

| Path | Purpose |
|---|---|
| `larpnet_matrix.php` | JWT minting/login bridge + same-origin static asset host for `client/dist/` + profile sync + the push gateway (`POST /larpnet_matrix/push`, see above). |
| `client/` | The chat client itself (Preact + matrix-js-sdk). `npm run build` (via `build.mjs`) produces `client/dist/`, which is never committed (see `client/.gitignore`) -- built fresh by the `matrix-client-builder` stage in the repo root `Dockerfile`, same "never trust a local copy" rule as `vendor/`. |
| `client/build.mjs` | esbuild bundling + the manual wasm-copy step -- see its own comments for why esbuild's `new URL(..., import.meta.url)` asset convention does **not** apply here (confirmed empirically: esbuild does not support that pattern, unlike Vite/Webpack) and what actually resolves the WASM path instead. |
| `client/src/recovery.js` | Cross-device E2EE history recovery (recovery-key setup/restore/reset) -- see "Cross-device key recovery" above. |
| `client/src/RoomInfoModal.jsx` | Per-conversation member list (add/remove) + rename (group rooms only) + leave. Plain Matrix Client-Server API wrappers (`client.invite`/`kick`/`leave`/`setRoomName`) -- no crypto involved, no UIA surprises like the recovery-key flows above. |
| `client/src/RoomList.jsx` | The room list itself, plus a per-row delete ("×" button, low-opacity by default so it's discoverable on touch too, not hover-only) -- same `client.leave()` call `RoomInfoModal`'s "Opuść rozmowę" uses, just reachable without opening the room first. Both call `App.jsx`'s shared `handleRoomLeft(roomId)`, which only clears the open conversation if the room just left is the one currently selected (deleting some other room from the list must not kick you out of an unrelated open conversation). |
| `client/src/sessionFreshness.js` | `ensureFreshOutboundSession()`, called before every web send: force-refreshes the room members' device lists and discards the outbound Megolm session when the device set differs from the one last used (per-room signature in localStorage) -- see "Stale outbound session" below. |
| `client/src/encryption.js` | Standard/private encryption modes: the `/larpnet_matrix/encryption` client, `ensureEncryption()` (run once per session) and the mode switches -- see "Encryption modes" above. |
| `client/src/SettingsModal.jsx` | Encryption mode + switch, "show my phrase" (standard), restore/reset entry points (private), timestamps toggle. |

## Making changes

- If you touch the JWT claim shape or the `window.LARPNET_CHAT_CONFIG` shape
  `larpnet_matrix_content()` injects, update both the PHP side and
  `client/src/matrix.js`/`main.jsx` together -- they're one contract split
  across two languages, not independently versioned.
- Client asset requests are served through `larpnet_matrix_serve_asset()`,
  not nginx -- there is no separate static-file location for this addon in
  `larpnet-config`'s nginx config, by design (same-origin, no CORS/storage
  partitioning concerns to work around).

## Stale outbound session (2026-11)

Web device IDs are persistent, so the outbound Megolm session lived in
IndexedDB indefinitely and was reused without ever refreshing members'
device lists. A recipient device not covered by the key share (e.g. a phone
that re-registered after a chat reset) then showed "Nie można odszyfrować
wiadomości" for web-sent messages, while native-app messages (fresh
sessions) decrypted fine. `sessionFreshness.js` runs before `send`/`sendFile`
in `Conversation.jsx`: `getUserDeviceInfo(members, true)`, compare with the
last-used device set (`localStorage` `lnc-megolm-devices:<deviceId>:<roomId>`), and
`forceDiscardSession()` on a difference or when unknown (first send after
deploy rotates once per room). Best-effort: failures are logged, the send
proceeds. Needs verifying web -> phone on test.larpnet.pl.

## Device slots: one device per running chat (2026-11)

matrix-sdk-crypto assumes one process owns a crypto store. With one device
ID per browser, two chats running at once (two tabs, widget + full page)
each saved their in-memory Olm account over the other's. Seen on test
2026-11-22: a device's account went back to before keys it had already
published, and every `/keys/upload` since failed with 400 "One time key ...
already exists" -- the device never uploaded keys again.

`client/src/deviceSlots.js`: each account has up to 3 device slots per
browser (`larpnet_chat_devices:<mxid>` in localStorage). A running chat
holds its slot with a Web Lock (`lnc-chat-slot:<mxid>:<n>`, released when
the page goes away) and only opens that slot's store. One chat: always slot
0 (which adopts the old shared `larpnet_chat_device_id` if the account has a
store under it). A new page waits 2.5 s for slot 0 first, so a Friendica
navigation doesn't create extra devices. Multiple chats at once are
intended -- don't replace this with a single-tab lock (user decision).

All slots busy (`client/src/slotSharing.js`, 2026-12): the chat on screen asks
over BroadcastChannel `lnc-chat-slots:<mxid>`, and the one out of view the
longest reloads to `#paused=<roomId>`, freeing its slot; it starts again in
that conversation once in view. Never while it has a draft, something being
sent or not sent, or the recovery dialog open (`isBusy` in `App.jsx`). Only
if none can step aside for 3 s is there a message, with "Użyj czatu tutaj".

- A slot whose crypto store is missing gets a new device ID. Replaced
  devices go on `larpnet_chat_retired:<mxid>` and are never used again
  (not even via the legacy shared ID). `cleanUpRetiredDevices()` logs each
  one out with its saved session (`larpnet_chat_session:<deviceId>`) and
  deletes its store, retried on every start until both succeed. Re-creating an account under an old device ID left the
  server with one-time keys signed by the old identity (zefir's Safari
  device on test, 2026-09-24 store rename).
- Self-repair: `matrix.js` wraps `client.http.authedRequest`; on the
  "already exists" 400 from `/keys/upload` it retires the device, waits
  5 s for key backup, stops the client, runs the cleanup above (Synapse
  deletes the device's keys on logout) and reloads as a new device. At most once an hour per
  account (`lnc_device_repair:<mxid>`).

## Chat message sound and "Czat" in person menus (2026-11)

- **Sound.** Same 10 sounds, keys and default (`double_glass`) as the apps,
  plus "system" (browser's sound) and "silent". Per browser, localStorage
  `lnc_chat_sound`, picked in chat Settings. A web notification can't carry
  a sound, so `view/theme/larpnet/js/chat-sound.js` (loaded on every theme
  page and in both chat documents) plays it: on a chat push `sw.js` posts
  `larpnet-chat-sound-request` to every window, one page plays it (Web Lock
  + last id in localStorage) and answers `larpnet-chat-sound-played`, and
  the notification is shown with `silent: true` (never together with
  `renotify`: that throws). No answer within 1.5 s (no page open, autoplay
  blocked before any click) = the browser's sound. The pages copy the choice
  into the worker's Cache Storage (`larpnet-prefs`), since a worker can't
  read localStorage. Files: `view/theme/larpnet/sounds/chat_<key>.mp3`.
- **"Wiadomość" -> "Czat".** `contact_photo_menu` / `item_photo_menu` hooks
  replace the legacy private message with chat for local users (matched by
  profile URL, not nick). Remote contacts keep "Message". The larpnet
  `hovercard.tpl` override renders it and opens the corner chat.

## Groups, reactions, replies, drag & drop (2026-12)

Same features as the apps (iOS 1.67 / Android 0.42.0):
- **Nowa grupa** (`RoomList` button -> `ContactPicker` with `multi`): tick 2+ people,
  optional name -> `matrix.js` `createGroupRoom()` (encrypted, not a DM, no m.direct).
- **Group photo**: Room info "Zdjęcie grupy" -> `mediaAttachments.js` `setRoomPhoto()`
  (canvas -> JPEG <= 1024 px, unencrypted upload, `m.room.avatar` state). Room photos show
  in the list, header and info panel through `Avatar.jsx` `RoomAvatar`, which loads the
  mxc thumbnail with the access token (`mxcThumbnailUrl()`; authenticated media can't be
  an `<img src>`), falling back to the 1:1 partner's Larpnet photo.
- **Reactions**: hover toolbar on a message -> 👍 ❤️ 😂 😮 😢 🙏 (`m.reaction`,
  `m.annotation`); chips under the bubble, yours outlined. Messenger-style since
  2026-12 (`MessageSheets.jsx`, same as the apps): clicking a chip opens "who reacted"
  (`ReactionsSheet`: Wszystkie + a tab per emoji; your own rows remove yours), it no
  longer adds or removes anything; on touch screens holding a message (`longPressProps`,
  450 ms) opens `MessageActionsSheet` (quick reactions with yours highlighted -- picking
  it again removes it --, Odpowiedz, Kopiuj) and the hover toolbar is hidden.
- **Replies**: hover toolbar -> reply bar above the composer; sends `m.in_reply_to`;
  the quoted original is rendered from the replied-to event (`stripReplyFallback()` drops
  an older client's "> " fallback text from the body).
- **Drag & drop**: dropping files on the conversation sends them like the attach button
  (same upload-limit check).
- **Membership log** (2026-12): group rooms (not m.direct DMs, unless they gained a third
  person) show who joins, leaves, is invited, removed or blocked as centred notices
  between messages, from `matrix.js` `membershipNotice()`. Name/photo changes (join ->
  join) are skipped. Present tense with a colon ("Ania dodaje: Kuba") so Polish needs
  neither gendered verb forms nor declined names.
- **Added, not invited** (2026-12): Synapse's `auto_accept_invites` (homeserver.yaml,
  `only_from_local_users: true`, see larpnet-config CLAUDE.md) joins a Larpnet user the
  moment they are invited, even if they have never opened chat, and writes `m.direct` for
  DMs. The clients' own auto-join stays as the fallback (invites older than the setting,
  a server without it). People on other servers still get a real invite, so the log says
  "zaprasza" / "odrzuca zaproszenie" only for them. The push for being added is still the
  `invite` event, but by the time an app fetches it the room is already joined.
- **Reactions overlap the bubble** (2026-12): `.lnc-reactions` is pulled up 9px over the
  bubble's bottom edge, inset 10px from its outer corner, pills with a ring in the page
  colour, Messenger-style.

## Other Matrix apps: "Zaloguj przez Larpnet" (2026-12, test first)

Chat accounts have no password (JWT only), so ordinary Matrix clients can't log in by
themselves. Synapse offers SSO through Larpnet's own OAuth instead (larpnet-config
`write_synapse_sso_config`, `oidc_providers` idp `larpnet`): plain OAuth2, userinfo =
`/api/v1/accounts/verify_credentials`, `allow_existing_users`, localpart = lowercased
nickname. Synapse calls `/oauth/token` and verify_credentials with a `Synapse/` User-Agent,
which the larpnet blockbot patch lets through on just those two paths.
Chat Settings shows "Inne aplikacje Matrix" (steps: app, homeserver, "Kontynuuj z Larpnet",
recovery phrase) only when `/_matrix/client/v3/login` lists `m.login.sso`.

## Late joiners: server-side key handover (2026-12, `keyshare.php`)

Megolm keys only reach devices that exist when a message is sent. Someone invited
to a group (or DM) who opens chat days later had no device then, so everything
before their join was "Nie można odszyfrować" (toperz and borsuk on prod,
2026-12-03, fixed by hand; plan doc: claude.ai artifact 5RuyaYAYXu1FJhLAfVxJUZ).
`larpnet_matrix_keyshare_cron()` (from `larpnet_matrix_cron()`, at most every
5 min, 120 s budget) fixes this from the key backups:

- **Donors**: standard-mode users with `state = active`. Their backup private key
  is unlocked with the escrowed passphrase (PBKDF2 -> SSSS -> `m.megolm_backup.v1`)
  and checked against the live backup version's public key.
- **Rooms**: every room in a donor's backup with `history_visibility` `shared` or
  `world_readable`. Members who are `join` or `invite` (not left/banned) get every
  session missing from their own backup (or present only from a later index),
  re-encrypted to their backup *public* key (`forwarded_count + 1`,
  `is_verified: false`). Invitees too, so the keys are there the moment their
  client hits an undecryptable event (clients ask the backup per session then).
  Own-passphrase users receive but never donate.
- **Bootstrap for people who never opened chat**: a member without a backup, in
  standard mode, `pending`, with no device except `LARPNET_SERVER`, no secret
  storage and no cross-signing gets what `setUpRecovery(passphrase)` would make:
  cross-signing keys, SSSS keyed by the escrowed passphrase, a backup signed by
  the master key; escrow goes `active`. Their first client then just restores
  (`active` + `needs_restore`). The "no other device" check is what keeps this
  from racing a client's own first setup (a second `device_signing/upload` needs
  UIA these accounts can't do). Refusals are re-checked daily.
  "Other device" ignores leftovers: a device with no E2EE device keys that was
  last seen over an hour ago, or never (`larpnet_matrix_only_stale_devices()`).
  Old logins that never got to crypto blocked the bootstrap for ~28 prod
  accounts (oczko; tracker row 10, 2026-12-03). Verified on test the same day:
  a fresh keyless device still blocks, the same device aged 2 h does not, and
  the bootstrapped account's next client restored and read the history.
- **Skipping work**: donor backup indexes are cached per version+etag, and a room
  is skipped while its fingerprint (donor session ids + local members + their
  backup versions) is unchanged (`DI::keyValue()`, keys `lnm_ks_*`: `key-value.k` is only 50 bytes).
  A room is only marked done when every recipient succeeded.
- Logs uid/room/count only, never keys.
- Crypto was cross-checked against matrix-js-sdk and matrix-sdk-crypto-wasm in both
  directions (PBKDF2, SSSS key check + secrets, backup encrypt/decrypt incl. the
  8-byte empty-string MAC, canonical JSON + ed25519) before shipping.
- Limits: only history the room's *current* visibility allows; sessions no donor
  ever backed up (all members private, or the sender's device never uploaded) stay
  undecryptable. Needs a worker (cron) -- on test run it by hand.
- **Verified on test.larpnet.pl 2026-12-03** with matrix-js-sdk + this client's
  `recovery.js` in Node: a donor restored from a server-bootstrapped setup; a user
  who had never opened chat was bootstrapped and handed 3 sessions by one cron pass,
  then their first device restored silently and decrypted all 3 earlier messages.
  The next pass took 0.4 s (fingerprints).
- **Restore race found on the way** (affects every new device, not just this):
  `bootstrapCrossSigning()` right after the first sync failed 3/4 times with
  "importCrossSigningKeys failed to import the keys" because the device hadn't
  downloaded its own public identity yet, leaving the backup untrusted (no uploads
  of its own keys). `restoreFromRecoveryKey()` now calls
  `userHasCrossSigningKeys(ownId, true)` first (fresh `/keys/query`): 5/5 after.
  Native apps use the Rust SDK's `recover()`, not this code -- not checked there.
- **Cross-signing self-heal (2026-12-04, `larpnet_matrix_repair_cross_signing()`):** the
  iOS/Android apps' recovery setup made secret storage + a backup but never cross-signing
  (tracker #3), so their devices showed as unverified and FluffyChat failed on unlock. Each
  cron pass (`larpnet_matrix_repair_cross_signing_cron()`) checks standard/active users with
  no published master key, at most daily (`lnm_xs_<uid>` = `ok` once done, else the time
  of the last try). It opens the EXISTING secret storage with the escrowed passphrase
  (refuses unless the key description is PBKDF2 and its MAC matches), refuses if any
  `m.cross_signing.*` secret exists, uploads new keys (first upload, no UIA; a 401 means a
  client got there first: stop), stores the 3 seeds under the same key id, signs every
  device with keys (`/keys/signatures/upload`) and adds a master signature to the backup.
  Never creates secret storage or a backup. Verified on test with an app-like account: a
  new device restored silently, with cross-signing ready and the backup trusted. Still
  needed in the apps themselves (own-passphrase users can't be healed here). Accounts
  with secrets stored but no keys published (zefir's old state) are refused on purpose:
  those need the keys re-published from the stored secrets, by hand.
- **Native apps (checked in matrix-rust-sdk source, 2026-12-03):** no restore race --
  `SecretStore::import_secrets()` (used by `recover()`) does a fresh own `/keys/query`
  before `import_cross_signing_keys()`. The FFI `ClientBuilder` defaults to
  `BackupDownloadStrategy::AfterDecryptionFailure`, so the apps fetch a handed-over key
  from backup on the next undecryptable event. Android sets `autoEnableCrossSigning(true)`:
  the bootstrap's cross-signing upload is the lock (whoever uploads second gets UIA and
  stops), so PBKDF2 runs before it and the backup is created before `default_key`.

## Reply focus and @mentions (2026-12, tracker #19/#20)

- **Reply focuses the message box**, on phones too: the Reply button calls the
  Composer's `focusRef` function inside its own click handler (a focus from a
  later effect wouldn't open a phone keyboard). Room changes still only
  auto-focus with a fine pointer.
- **@mentions** (`client/src/mentions.js`): "@" at the start or after a space
  suggests the room's people (name words or login, diacritics ignored), in
  the same list as `:emoji:`. Sent like Element and the apps: body keeps
  "@Name", `formatted_body` links it to `https://matrix.to/#/<mxid>`,
  `m.mentions.user_ids` lists them plus the author of the message replied
  to. "@login" typed by hand counts too. Received mentions render as profile
  links; a message mentioning you gets an accent ring.
- Rooms are E2EE, so Synapse can't see `m.mentions`: server push for a
  mention follows the room's normal rules (a muted room stays silent). The
  apps' notification clients evaluate the rules on the decrypted event.

## Fast start: cached files, local copy, background start (2026-12)

"Logowanie do czatu…" took 2+ s on a fast line, though the login itself was
already reused. Measured on test: 2.3 MB of client files downloaded on every
start, a full initial `/sync`, and up to 2.5 s waiting for slot 0 whenever
another tab had a chat open.

- **Files**: served under `larpnet_matrix/v-<hash of their content>/` and
  cached for good (`larpnet_matrix_client_version()`). A path segment, not a
  query: the crypto wasm's URL is relative to `app.js`.
- **Local copy**: `IndexedDBStore` per device (`matrix.js` `openSyncStore()`),
  saved after the first live sync. `loginAndStart()` returns as soon as that
  copy can be shown; `live` resolves once the server has caught us up.
  **Anything that joins, merges or creates rooms must await `live`**, or it
  acts on an outdated room list (duplicate DMs). The bubble's badge also
  waits for it. A saved position the server rejects (400) drops the copy.
- **Slots**: the 2.5 s wait for slot 0 only applies right after a chat in the
  same tab was unloaded (sessionStorage `lnc_chat_unloaded`), else 250 ms.
- **Background start** (`matrix-chat-widget.js`): for accounts that opened the
  chat in the last 14 days, on screens from 768 px, one per browser (Web Lock
  `lnc-chat-background`), in the visible tab. It stops after 20 s hidden, or
  when a chat waiting for a slot asks (BroadcastChannel `lnc-chat-slots`).
  Hovering over the bubble also starts it.

## Sending doesn't block the message box (2026-12)

All messages go through `client/src/outbox.js` `sendInOrder()`: shown at once
as a stand-in event, then device check (`sessionFreshness.js`), encryption and
request in the background, one at a time per room. Don't call
`client.sendMessage()` directly: it would skip the check or overtake the queue.
A failed message stays in the timeline as "Nie wysłano" with Ponów/Usuń.

## Escape

Closes the innermost open thing, the corner popup last. Whatever handles it
must call `preventDefault()`: element handlers first, then `Conversation.jsx`
(document), then `App.jsx` (window), which posts `larpnet-chat-close` to
`matrix-chat-widget.js`. The full-page chat has no popup to close.
