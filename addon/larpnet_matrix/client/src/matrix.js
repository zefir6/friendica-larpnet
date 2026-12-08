import { createClient, IndexedDBStore } from 'matrix-js-sdk';
import { initAsync as loadCryptoWasm } from '@matrix-org/matrix-sdk-crypto-wasm';
import { createRecoveryKeyCache } from './recovery.js';
import { claimDevice, retireDevice, cleanUpRetiredDevices, cryptoStorePrefix, deleteSyncStore, syncStoreName } from './deviceSlots.js';

// Saved session per device (`larpnet_chat_session:<deviceId>`). The
// unsuffixed key is the pre-slots single session, still read for the
// device it belongs to.
const SESSION_KEY = 'larpnet_chat_session';
const REPAIR_KEY_PREFIX = 'lnc_device_repair:';

function readSavedSession(deviceId) {
  for (const key of [SESSION_KEY + ':' + deviceId, SESSION_KEY]) {
    try {
      const saved = JSON.parse(localStorage.getItem(key) || 'null');
      if (saved?.device_id === deviceId) {
        return saved;
      }
    } catch (e) {
      // ignore unreadable entries
    }
  }
  return null;
}

function forgetSavedSession(deviceId) {
  try {
    localStorage.removeItem(SESSION_KEY + ':' + deviceId);
    if (JSON.parse(localStorage.getItem(SESSION_KEY) || 'null')?.device_id === deviceId) {
      localStorage.removeItem(SESSION_KEY);
    }
  } catch (e) {
    // ignore
  }
}

// Logs a retired device (deviceSlots.js) out on the server, which deletes
// it and its keys there: a dead device's one-time keys only make other
// devices' attempts to start an encrypted session with it fail. True once
// there is nothing left to do (done, token already invalid, or no token).
async function logoutRetiredDevice(cfg, deviceId) {
  const saved = readSavedSession(deviceId);
  if (!saved?.access_token) {
    return true;
  }
  try {
    await createClient({ baseUrl: cfg.homeserverUrl, accessToken: saved.access_token, userId: saved.user_id }).logout();
  } catch (e) {
    if (e?.httpStatus !== 401) {
      return false; // network etc.: retry next start
    }
  }
  forgetSavedSession(deviceId);
  return true;
}

// The mxid the server-minted JWT is for (its `sub` claim is the localpart)
// -- used only to decide whether a saved session belongs to the user who
// is logged into Friendica right now. Null if it can't be read.
function expectedUserId(cfg) {
  try {
    const payload = cfg.jwt.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
    return '@' + JSON.parse(atob(payload)).sub + ':' + cfg.serverName;
  } catch (e) {
    return null;
  }
}

// Reuses this browser's own saved Matrix session when it's still valid,
// otherwise does a fresh JWT login (and saves that session).
//
// This client used to do a fresh JWT login on EVERY load, and the chat
// widget reloads on every Friendica navigation -- so an active user did
// dozens of logins an hour and Synapse's login rate limit (rc_login,
// default burst 5 then ~1 per 5.5 minutes) locked chat out with 429
// M_LIMIT_EXCEEDED ("Nie udało się zalogować do czatu"), confirmed live on
// test.larpnet.pl. Persisting the access token was originally avoided
// because of the old Element-embedding bridge's "Unable to restore
// session" bug -- but that came from *Element* cold-starting a session a
// *different* SDK had created and seeded into its storage. Here it's this
// same client resuming its own session, for the same device_id, against
// the same per-(account, device) crypto store (cryptoDatabasePrefix below)
// -- the ordinary matrix-js-sdk restore path every Matrix web client uses.
//
// Only reused when it is for the same user (checked against the JWT's
// `sub`, so switching Friendica accounts in one browser never picks up the
// previous account's session) and the same device, and when /whoami still
// accepts the token. Anything else -- expired/revoked token, unreadable
// storage, a network blip -- falls back to the fresh login, so the worst
// case is exactly the old behaviour.
async function obtainSession(cfg, deviceId) {
  const expected = expectedUserId(cfg);
  try {
    const saved = readSavedSession(deviceId);
    if (expected && saved?.access_token && saved.user_id === expected && saved.device_id === deviceId) {
      const probe = createClient({ baseUrl: cfg.homeserverUrl, accessToken: saved.access_token, userId: saved.user_id });
      const who = await probe.whoami();
      if (who.user_id === saved.user_id && (!who.device_id || who.device_id === deviceId)) {
        return saved;
      }
    }
  } catch (e) {
    // Fall through to a fresh login.
  }

  const loginClient = createClient({ baseUrl: cfg.homeserverUrl });
  const res = await loginClient.login('org.matrix.login.jwt', {
    token: cfg.jwt,
    device_id: deviceId,
    initial_device_display_name: cfg.deviceName || 'larpnet web',
  });
  try {
    localStorage.setItem(
      SESSION_KEY + ':' + res.device_id,
      JSON.stringify({ user_id: res.user_id, device_id: res.device_id, access_token: res.access_token }),
    );
  } catch (e) {
    // Storage unavailable (private mode etc.) -- next load just logs in again.
  }
  return res;
}

// The device's Olm account no longer matches what the server has for it
// (see deviceSlots.js): Synapse rejects every key upload with 400 "One time
// key ... already exists", and nothing on the client can fix that account.
// Start over as a new device -- history comes back from key backup like on
// any new device. At most once an hour per account, so a server-side
// problem can't turn this into a loop.
async function repairDevice(cfg, client, userId, deviceId) {
  const key = REPAIR_KEY_PREFIX + userId;
  try {
    if (Date.now() - Number(localStorage.getItem(key) || 0) < 3600 * 1000) {
      return;
    }
    localStorage.setItem(key, String(Date.now()));
  } catch (e) {
    return; // without storage we couldn't rate-limit this
  }
  console.warn('larpnet chat: device keys out of sync with the server, replacing device', deviceId);
  // From here on this device is never used again; its server logout and
  // store deletion also happen on the next start if they don't finish now.
  retireDevice(userId, deviceId);
  // Give the background key backup a moment to upload room keys this
  // device still holds only locally.
  await new Promise((r) => setTimeout(r, 5000));
  client.stopClient();
  await Promise.race([cleanUpRetiredDevices(userId, (id) => logoutRetiredDevice(cfg, id)), new Promise((r) => setTimeout(r, 5000))]);
  location.reload();
}

function isOneTimeKeyConflict(path, err) {
  return (
    typeof path === 'string' &&
    path.endsWith('/keys/upload') &&
    err?.httpStatus === 400 &&
    /One time key .* already exists/.test(String(err?.data?.error || err?.message || ''))
  );
}

/**
 * The rooms and messages of the last visit, kept per device in IndexedDB (as
 * every full Matrix web client does): the chat shows them at once and asks
 * the server only for what is new, instead of for everything on every page.
 * Messages are stored as they came, still encrypted. Per device because the
 * saved position in /sync also decides which room keys the server still
 * queues for it. Undefined (the SDK's in-memory store) if it can't be used.
 */
async function openSyncStore(userId, deviceId, makeClient) {
  const store = new IndexedDBStore({ indexedDB, localStorage, dbName: syncStoreName(userId, deviceId) });
  const client = makeClient(store);
  try {
    // Never wait long for a cache.
    await Promise.race([
      store.startup(),
      new Promise((_, reject) => setTimeout(() => reject(new Error('timed out')), 3000)),
    ]);
    return client;
  } catch (e) {
    console.warn('larpnet chat: no local copy of conversations', e);
    return makeClient(undefined);
  }
}

/**
 * Resolves once the server has told us everything up to now; until then the
 * client may be showing the local copy. Saves the copy right after, so the
 * next page starts from here (the SDK itself saves only every 5 minutes).
 */
function waitForLiveSync(client, userId, deviceId) {
  return new Promise((resolve) => {
    const onSync = (state, _prev, data) => {
      if (state === 'SYNCING') {
        client.removeListener('sync', onSync);
        Promise.resolve(client.store.save(true)).catch((e) => console.warn('larpnet chat: saving the local copy failed', e));
        resolve();
      } else if (state === 'ERROR' && data?.error?.httpStatus === 400 && client.store.getSyncToken()) {
        // The server doesn't accept the saved position (its database was
        // reset or restored): drop the local copy and start from scratch.
        client.removeListener('sync', onSync);
        client.stopClient();
        Promise.resolve(client.store.destroy())
          .catch(() => {})
          .then(() => deleteSyncStore(userId, deviceId))
          .then((deleted) => deleted && location.reload());
      }
    };
    client.on('sync', onSync);
  });
}

/**
 * Returns once there is something to show. `live` resolves when the server
 * has caught us up: anything that decides by what rooms exist (creating or
 * merging conversations) must wait for it.
 *
 * `onWaiting` is called when this browser already runs as many chats for
 * this account as there are device slots, and none of them could step aside
 * (see deviceSlots.js).
 */
export async function loginAndStart(cfg, { onWaiting } = {}) {
  const userId = expectedUserId(cfg) || 'unknown';
  // The crypto module takes a while to load: start now, alongside the
  // session check. initRustCrypto() below waits for this same load.
  loadCryptoWasm().catch(() => {});
  const { deviceId } = await claimDevice(userId, onWaiting);
  // Not awaited: finishing earlier repairs must not delay the chat.
  cleanUpRetiredDevices(userId, (id) => logoutRetiredDevice(cfg, id)).catch((e) =>
    console.warn('larpnet chat: cleaning up retired devices failed', e),
  );
  const res = await obtainSession(cfg, deviceId);

  // recoveryKeyCache backs cryptoCallbacks.getSecretStorageKey -- the crypto
  // stack calls into it whenever it needs the recovery key (e.g. to restore
  // key backup on this device). See recovery.js's own docblock for the full
  // cross-device history story; the caller (App.jsx) drives setup/restore
  // via getRecoveryStatus() once the client is ready.
  const recoveryKeyCache = createRecoveryKeyCache();
  const client = await openSyncStore(res.user_id, res.device_id, (store) =>
    createClient({
      baseUrl: cfg.homeserverUrl,
      userId: res.user_id,
      accessToken: res.access_token,
      deviceId: res.device_id,
      cryptoCallbacks: recoveryKeyCache.cryptoCallbacks,
      ...(store ? { store } : {}),
    }),
  );

  // Rust-crypto backend. cryptoDatabasePrefix MUST be unique per
  // (account, device) -- left unset, the SDK opens one hardcoded-named
  // IndexedDB database shared by *every* account and *every* device on
  // this origin (confirmed by reading matrix-js-sdk's client.js: no
  // cryptoDatabasePrefix -> a fixed default name in the underlying WASM
  // store). Without this, two tabs open to different accounts (or even the
  // same account, two devices) fight over the same store -- confirmed live
  // as both a hard crash ("account in the store doesn't match the account
  // in the constructor") switching accounts in one tab, and later as an
  // indefinite hang opening the store while some *other* tab anywhere in
  // the browser still held it open.
  //
  // NB: `client.initRustCrypto()`'s own public option is
  // `cryptoDatabasePrefix`, NOT `storePrefix` -- `storePrefix` is only the
  // name of the *lower-level* rust-crypto/index.js parameter that
  // `cryptoDatabasePrefix` gets translated into internally. Passing
  // `storePrefix` directly here is silently ignored (unknown key on a
  // plain object), which is exactly what happened on the first attempt at
  // this fix -- confirmed live: `indexedDB.databases()` still showed only
  // the old fixed-name database after deploying that version.
  //
  // Cross-signing/secret-storage/key-backup setup itself is NOT done here
  // -- it's a one-time-ever, user-facing flow (see recovery.js), not
  // something to trigger silently on every login.
  //
  // The crypto stack sends its requests (key uploads among them) through
  // client.http; this is where a device's keys being out of sync with the
  // server shows up -- see repairDevice().
  const authedRequest = client.http.authedRequest.bind(client.http);
  client.http.authedRequest = async (method, path, ...rest) => {
    try {
      return await authedRequest(method, path, ...rest);
    } catch (err) {
      if (isOneTimeKeyConflict(path, err)) {
        repairDevice(cfg, client, res.user_id, res.device_id);
      }
      throw err;
    }
  };
  await client.initRustCrypto({ cryptoDatabasePrefix: cryptoStorePrefix(res.user_id, res.device_id) });

  // Both listeners before starting: with a local copy the first sync states
  // can arrive while startClient() is still running.
  const prepared = waitForInitialSync(client);
  const live = waitForLiveSync(client, res.user_id, res.device_id);
  await client.startClient({ initialSyncLimit: 30 });
  // startClient() resolves once the sync loop is STARTED, not once rooms
  // are actually populated -- calling findOrCreateDirectRoom() right after
  // it (before this) saw an empty room list every time and created a fresh
  // duplicate DM room on every single popup open. Wait for the first
  // completed sync (state -> 'PREPARED') before the caller looks at rooms --
  // and `live` before it creates any, as this may be the local copy.
  await prepared;

  // Best-effort: give the crypto store's IndexedDB connection a chance to
  // close cleanly before this browsing context is torn down (chat is
  // embedded in an <iframe> again, so a Friendica page navigation destroys
  // it -- see js/matrix-chat-widget.js's docblock for the history here).
  // Not a guarantee -- pagehide handlers aren't given unlimited time -- but
  // better than doing nothing, and cheap to attempt.
  window.addEventListener('pagehide', () => {
    try {
      client.stopClient();
    } catch (e) {
      // best-effort only; nothing useful to do if this fails during teardown
    }
  });

  return { client, recoveryKeyCache, live };
}

function waitForInitialSync(client) {
  return new Promise((resolve, reject) => {
    const onSync = (state) => {
      if (state === 'PREPARED') {
        client.removeListener('sync', onSync);
        resolve();
      } else if (state === 'ERROR') {
        client.removeListener('sync', onSync);
        reject(new Error('Initial sync failed'));
      }
    };
    client.on('sync', onSync);
  });
}

// Larpnet display name for a Matrix userId, or null if it doesn't match
// anyone in `contacts` (config.contacts, the same nickname->name list the
// "+ Nowy czat" picker uses). Matrix's own displayname for a user is only
// set once *they themselves* have opened chat at least once (see
// larpnet_matrix_sync_profile() -- it pushes the logged-in user's own
// name to their own Matrix profile, not anyone else's), so someone who's
// never opened chat would otherwise show as their raw @localpart:server
// mxid in the room list/timeline. Preferring the Friendica name we already
// know avoids that regardless of whether the other party has logged in.
export function resolveDisplayName(userId, contacts) {
  const localpart = /^@([^:]+):/.exec(userId || '')?.[1];
  if (!localpart) {
    return null;
  }
  return contacts?.find((c) => c.nickname.toLowerCase() === localpart)?.name || null;
}

// The name to show for a room -- shared by the room list AND the
// conversation header (both must show the same thing: who you're actually
// talking to, never your own name).
export function roomDisplayName(room, client, contacts) {
  const others = room
    .getMembersWithMembership('join')
    .concat(room.getMembersWithMembership('invite'))
    .filter((m) => m.userId !== client.getUserId());

  // 1:1 DM (the dominant case): prefer the Friendica name we already know
  // over Matrix's own room-name calculation, which falls back to the raw
  // mxid whenever the other party has never opened chat themselves (see
  // resolveDisplayName()'s own comment).
  if (others.length === 1) {
    const resolved = resolveDisplayName(others[0].userId, contacts);
    if (resolved) {
      return resolved;
    }
  }

  // Group rooms (or a 1:1 DM with no Friendica match, e.g. an unpublished
  // profile): matrix-js-sdk's own default room-name calculation already
  // handles multi-member summaries reasonably.
  const name = room.name;
  if (name && name !== 'Empty room') {
    return name;
  }

  return others[0]?.name || others[0]?.userId || 'Rozmowa';
}

// Locale-aware relative timestamp ("5 min temu" / "5 minutes ago"), via the standard Intl API
// rather than hand-rolling pl/en strings -- mirrors the iOS/Android clients' own RelativeTime
// helpers. The locale is the user's Larpnet language (setChatLocale(), from config.locale), not
// the browser's: an English browser on the Polish site showed "13 hours ago" / "28 Oct".
const RELATIVE_TIME_UNITS = [
  ['year', 31536000],
  ['month', 2592000],
  ['day', 86400],
  ['hour', 3600],
  ['minute', 60],
];
let chatLocale;
let relativeTimeFormatter = new Intl.RelativeTimeFormat(undefined, { numeric: 'auto' });

export function setChatLocale(locale) {
  try {
    relativeTimeFormatter = new Intl.RelativeTimeFormat(locale || undefined, { numeric: 'auto' });
    chatLocale = locale || undefined;
  } catch (e) {
    // Unknown tag: keep the browser default.
  }
}

export function formatRelativeTime(timestampMs) {
  const diffSeconds = (timestampMs - Date.now()) / 1000;
  for (const [unit, secondsInUnit] of RELATIVE_TIME_UNITS) {
    if (Math.abs(diffSeconds) >= secondsInUnit) {
      return relativeTimeFormatter.format(Math.round(diffSeconds / secondsInUnit), unit);
    }
  }
  return relativeTimeFormatter.format(Math.round(diffSeconds), 'second');
}

// Absolute time for a single message: just HH:MM today, with the date
// otherwise (and the year once it's not this year).
const sameDay = (a, b) => a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
export function formatMessageTime(timestampMs) {
  const d = new Date(timestampMs);
  const now = new Date();
  const opts = { hour: '2-digit', minute: '2-digit' };
  if (!sameDay(d, now)) {
    opts.day = 'numeric';
    opts.month = 'short';
    if (d.getFullYear() !== now.getFullYear()) {
      opts.year = 'numeric';
    }
  }
  return d.toLocaleString(chatLocale, opts);
}

export function formatFullTime(timestampMs) {
  return new Date(timestampMs).toLocaleString(chatLocale, { dateStyle: 'full', timeStyle: 'short' });
}

// Day separator label in the timeline: "Dzisiaj" / "Wczoraj" (via
// Intl.RelativeTimeFormat, so it follows the chat locale), else the date.
export function formatDayLabel(timestampMs) {
  const d = new Date(timestampMs);
  const now = new Date();
  const yesterday = new Date(now);
  yesterday.setDate(now.getDate() - 1);
  if (sameDay(d, now) || sameDay(d, yesterday)) {
    const label = relativeTimeFormatter.format(sameDay(d, now) ? 0 : -1, 'day');
    return label.charAt(0).toUpperCase() + label.slice(1);
  }
  const opts = { weekday: 'long', day: 'numeric', month: 'long' };
  if (d.getFullYear() !== now.getFullYear()) {
    opts.year = 'numeric';
  }
  return d.toLocaleDateString(chatLocale, opts);
}

export function isSameDay(aMs, bMs) {
  return sameDay(new Date(aMs), new Date(bMs));
}

// A relative app link (profile/<nick>) as a full https:// URL, for copying.
export function absoluteUrl(path) {
  return new URL(path, document.baseURI).href;
}

// One-line preview of a room's newest message for the room list:
// "Ty: …" for your own, "Zdjęcie"/"Plik" for attachments. '' if nothing
// readable is loaded yet (or it couldn't be decrypted).
export function lastMessagePreview(room, client) {
  const events = room.getLiveTimeline().getEvents();
  for (let i = events.length - 1; i >= 0; i--) {
    const ev = events[i];
    if (ev.getType() !== 'm.room.message' || ev.isRedacted?.()) {
      continue;
    }
    if (ev.isDecryptionFailure?.()) {
      return '';
    }
    const content = ev.getContent();
    let text = content.msgtype === 'm.image' ? 'Zdjęcie' : content.msgtype === 'm.file' ? 'Plik' : String(content.body || '');
    text = text.replace(/\s+/g, ' ').trim();
    return ev.getSender() === client.getUserId() && text ? 'Ty: ' + text : text;
  }
  return '';
}

// Larpnet profile page for a local user's mxid, or null for anyone on
// another homeserver. The localpart is the lowercased nickname
// (larpnet_matrix_localpart()); config.contacts has the real-cased one
// when the user is listed, otherwise Friendica's /profile/ lookup is
// case-insensitive anyway.
export function profileUrlForUserId(userId, serverName, contacts) {
  const m = /^@([^:]+):(.+)$/.exec(userId || '');
  if (!m || m[2] !== serverName) {
    return null;
  }
  const nickname = contacts?.find((c) => c.nickname.toLowerCase() === m[1])?.nickname || m[1];
  return 'profile/' + encodeURIComponent(nickname);
}

// Friendica profile photo (80px) for a local user's mxid, or null for
// anyone on another homeserver -- same lookup as profileUrlForUserId().
// Public and same-origin, so a plain <img> works; a Matrix avatar_url would
// need an authenticated media fetch (Synapse's authenticated media) per
// image instead.
export function avatarUrlForUserId(userId, serverName, contacts) {
  const m = /^@([^:]+):(.+)$/.exec(userId || '');
  if (!m || m[2] !== serverName) {
    return null;
  }
  const nickname = contacts?.find((c) => c.nickname.toLowerCase() === m[1])?.nickname || m[1];
  return avatarUrlForNickname(nickname);
}

export function avatarUrlForNickname(nickname) {
  return 'photo/avatar/' + encodeURIComponent(nickname) + '.jpg';
}

// The other member of a 1:1 room, or null for a group (or an empty room).
export function roomPeerUserId(room, client) {
  const others = room
    .getMembersWithMembership('join')
    .concat(room.getMembersWithMembership('invite'))
    .filter((m) => m.userId !== client.getUserId());
  return others.length === 1 ? others[0].userId : null;
}

export function dmTargetMxid(cfg) {
  if (!cfg.dm) {
    return null;
  }
  return '@' + cfg.dm + ':' + cfg.serverName;
}

// Adds roomId under targetMxid in the m.direct account-data map (merging,
// never overwriting other users' entries), creating the map if it doesn't
// exist yet. This is the actual Matrix-spec mechanism for "which room is
// my DM with this person" -- see findOrCreateDirectRoom()'s doc comment
// for why writing it here matters, not just reading it.
async function addDirectRoomAccountData(client, targetMxid, roomId) {
  const direct = client.getAccountData('m.direct')?.getContent() || {};
  const existingIds = direct[targetMxid] || [];
  if (existingIds.includes(roomId)) {
    return;
  }
  await client.setAccountData('m.direct', { ...direct, [targetMxid]: [...existingIds, roomId] });
}

// Auto-accepts room invites from other users on THIS homeserver -- the
// actual reason "messages never arrive": starting a chat creates an
// encrypted room and only *invites* the other person, and no client of ours
// ever joined an invited room. An invited user sees none of a room's
// timeline (Matrix only shows events to joined members), so the recipient's
// side stayed empty forever, even after reload, while the sender saw their
// own messages fine. Invites from other servers are left alone (prod
// federates; auto-joining arbitrary remote invites would be a spam vector).
//
// Runs over existing invites once at startup (backlog from before this
// fix) and then on every new invite. A joined DM is also added to our own
// m.direct (the inviter only wrote theirs), so findOrCreateDirectRoom() on
// this side resolves to the same room instead of creating a duplicate.
export function autoJoinLocalInvites(client) {
  const ownUserId = client.getUserId();
  const serverOf = (mxid) => mxid.slice(mxid.indexOf(':') + 1);
  const ownServer = serverOf(ownUserId);
  const inFlight = new Set();

  const tryJoin = async (room) => {
    if (room.getMyMembership() !== 'invite' || inFlight.has(room.roomId)) {
      return;
    }
    const inviteEvent = room.getMember(ownUserId)?.events?.member;
    const inviter = inviteEvent?.getSender() || room.getDMInviter?.();
    if (!inviter || serverOf(inviter) !== ownServer) {
      return;
    }
    inFlight.add(room.roomId);
    try {
      await client.joinRoom(room.roomId);
      if (inviteEvent?.getContent()?.is_direct) {
        await addDirectRoomAccountData(client, inviter, room.roomId);
      }
    } catch (e) {
      console.error('larpnet chat: auto-joining invite failed', room.roomId, e);
    } finally {
      inFlight.delete(room.roomId);
    }
  };

  client.on('Room.myMembership', (room, membership) => {
    if (membership === 'invite') {
      tryJoin(room);
    }
  });
  return Promise.all(client.getRooms().map(tryJoin));
}

// The room m.direct names for this person, or null. Only looks, so it is safe
// on the local copy too (see loginAndStart()).
export function knownDirectRoomId(client, targetMxid) {
  const direct = client.getAccountData('m.direct')?.getContent() || {};
  const room = (direct[targetMxid] || [])
    .map((roomId) => client.getRoom(roomId))
    .find((r) => r && r.getMyMembership() !== 'leave' && r.getMyMembership() !== 'ban');
  return room?.roomId || null;
}

// Finds an existing 1:1 room with this other member, or creates one.
//
// Primary lookup is the m.direct account-data event ({ [userId]: [roomId,
// ...] }) -- the actual spec mechanism every well-behaved Matrix client
// (including MatrixRustSDK's own Client::get_dm_room(), used by the iOS/
// Android apps) relies on to recognize "this room is my DM with them".
// This client used to never read OR write that event, using only a plain
// "exactly 2 members" heuristic instead -- which meant a room this client
// created was invisible to the mobile apps' lookup (and, symmetrically, a
// room *they* created could be invisible to this heuristic if their
// member-count assumption ever didn't hold), so starting a chat with the
// same person from the phone and then from web ended up creating two
// separate rooms instead of continuing the same conversation. Confirmed
// live: MatrixRustSDK's get_dm_room() reads direct_targets(), sourced from
// this same m.direct account data, nothing else.
//
// The old member-count heuristic is kept as a fallback (for rooms created
// before this fix, before m.direct was ever written for them) -- if it
// finds a match, this backfills m.direct so every client agrees on it from
// then on, self-healing existing duplicate-prone rooms without needing a
// migration script.
export async function findOrCreateDirectRoom(client, targetMxid) {
  const knownRoomId = knownDirectRoomId(client, targetMxid);
  if (knownRoomId) {
    return knownRoomId;
  }

  const existing = client.getRooms().find((room) => {
    const members = room.getMembersWithMembership('join').concat(room.getMembersWithMembership('invite'));
    return members.length === 2 && members.some((m) => m.userId === targetMxid);
  });
  if (existing) {
    await addDirectRoomAccountData(client, targetMxid, existing.roomId);
    return existing.roomId;
  }

  const { room_id } = await client.createRoom({
    is_direct: true,
    invite: [targetMxid],
    initial_state: [
      { type: 'm.room.encryption', state_key: '', content: { algorithm: 'm.megolm.v1.aes-sha2' } },
    ],
  });
  await addDirectRoomAccountData(client, targetMxid, room_id);
  return room_id;
}

// Cleans up the leftover duplicate DM rooms from before findOrCreateDirectRoom()
// read/wrote m.direct (see its doc comment) -- those old rooms are real,
// separate rooms on the server, not just a display glitch, so fixing the
// lookup going forward doesn't remove the ones that already exist. Confirmed
// live on a real account: the same contact ("oczko") had 4+ separate DM
// rooms, and which one a given client happened to open depended on lookup
// order -- explaining reports like "this conversation is empty" on one
// client while another shows real history for what looks like the same
// person.
//
// Run once per session, after sync. For every 1:1-shaped room (exactly 2
// members, matching findOrCreateDirectRoom's own heuristic) grouped by the
// other participant:
// - if more than one room has real messages, this is ambiguous (possibly
//   two genuinely separate historical conversations) -- leave all of them
//   alone, just repoint m.direct at whichever was most recently active so
//   new chats go to the right place;
// - otherwise, the room with a message (or, if none have one, the oldest
//   by room-creation time -- the duplicate is always the one created later
//   by a client that failed to find the original) is canonical: point
//   m.direct at it and leave the empty duplicates, since a room with zero
//   messages has nothing to lose by leaving it (the same action the room
//   list's own "Delete this conversation" swipe already performs on
//   purpose).
export async function consolidateDuplicateDirectRooms(client) {
  const ownUserId = client.getUserId();
  const rooms = client
    .getRooms()
    .filter((r) => r.getMyMembership() === 'join' || r.getMyMembership() === 'invite');

  const byTarget = new Map();
  for (const room of rooms) {
    const members = room.getMembersWithMembership('join').concat(room.getMembersWithMembership('invite'));
    if (members.length !== 2) {
      continue;
    }
    const other = members.find((m) => m.userId !== ownUserId);
    if (!other) {
      continue;
    }
    const list = byTarget.get(other.userId) || [];
    list.push(room);
    byTarget.set(other.userId, list);
  }

  // Checks for a message-shaped event whether or not it's currently
  // decryptable -- this device may not have unlocked chat history yet (see
  // the "Unlock chat history" flow), in which case a room with real history
  // still shows its messages as the raw 'm.room.encrypted' wire type until
  // decrypted. Treating only 'm.room.message' as "has content" would
  // misclassify that room as empty and risk leaving it instead of the
  // actually-empty duplicate.
  const hasMessage = (room) =>
    room
      .getLiveTimeline()
      .getEvents()
      .some((ev) => ev.getType() === 'm.room.message' || ev.getType() === 'm.room.encrypted');
  const createdAt = (room) => room.currentState.getStateEvents('m.room.create', '')?.getTs() ?? Infinity;

  for (const [targetMxid, roomsForTarget] of byTarget) {
    if (roomsForTarget.length < 2) {
      continue;
    }

    const withMessages = roomsForTarget.filter(hasMessage);
    let canonical;
    let duplicatesToLeave;
    if (withMessages.length > 1) {
      canonical = [...withMessages].sort(
        (a, b) => (b.getLastActiveTimestamp() || 0) - (a.getLastActiveTimestamp() || 0),
      )[0];
      duplicatesToLeave = [];
    } else if (withMessages.length === 1) {
      canonical = withMessages[0];
      duplicatesToLeave = roomsForTarget.filter((r) => r !== canonical);
    } else {
      const sortedByAge = [...roomsForTarget].sort((a, b) => createdAt(a) - createdAt(b));
      canonical = sortedByAge[0];
      duplicatesToLeave = sortedByAge.slice(1);
    }

    const direct = client.getAccountData('m.direct')?.getContent() || {};
    const existingIds = direct[targetMxid] || [];
    if (existingIds.length !== 1 || existingIds[0] !== canonical.roomId) {
      await client.setAccountData('m.direct', { ...direct, [targetMxid]: [canonical.roomId] });
    }

    for (const dup of duplicatesToLeave) {
      try {
        await client.leave(dup.roomId);
      } catch (e) {
        console.error('larpnet chat: failed to leave duplicate DM room', dup.roomId, e);
      }
    }
  }
}

// True for a room listed in m.direct (a 1:1 DM). Group rooms never are
// (createGroupRoom() below writes no m.direct entry).
export function isDirectRoom(client, roomId) {
  const direct = client.getAccountData('m.direct')?.getContent() || {};
  return Object.values(direct).some((ids) => Array.isArray(ids) && ids.includes(roomId));
}

// One line for an m.room.member event in the conversation log ("Ania dodaje:
// Kuba"), or null when nothing about membership changed (a new name or photo
// is also an m.room.member join). Present tense, so no he/she verb forms.
// `nameOf(userId)` resolves display names.
//
// People on the same server are added, not invited: the homeserver accepts the
// invite for them at once (Synapse `auto_accept_invites`, with
// autoJoinLocalInvites() above as the fallback). So an invite between them
// reads "dodaje" and the join that follows says nothing new. Someone from
// another server still gets a real invite they can decline.
export function membershipNotice(ev, nameOf) {
  if (ev.getType() !== 'm.room.member') {
    return null;
  }
  const now = ev.getContent()?.membership;
  const before = ev.getPrevContent()?.membership;
  const target = nameOf(ev.getStateKey());
  const actor = nameOf(ev.getSender());
  const self = ev.getSender() === ev.getStateKey();
  const serverOf = (mxid) => (mxid || '').slice((mxid || '').indexOf(':') + 1);
  // Who sent the invite this event answers; Synapse puts it in `unsigned`.
  const inviter = now === 'invite' ? ev.getSender() : ev.getUnsigned()?.prev_sender || ev.getSender();
  const added = serverOf(inviter) === serverOf(ev.getStateKey());
  const wasInvited = before === 'invite' && !added;
  if (now === before && now !== 'invite') {
    return null;
  }
  switch (now) {
    case 'invite':
      return before === 'invite' ? null : actor + (added ? ' dodaje: ' : ' zaprasza: ') + target;
    case 'join':
      return before === 'invite' && added ? null : target + ' dołącza do rozmowy';
    case 'leave':
      if (self) {
        return wasInvited ? target + ' odrzuca zaproszenie' : target + ' opuszcza rozmowę';
      }
      return wasInvited ? actor + ' cofa zaproszenie: ' + target : actor + ' usuwa z rozmowy: ' + target;
    case 'ban':
      return actor + ' blokuje: ' + target;
    default:
      return null;
  }
}

// A new encrypted group conversation with `mxids` invited (not a DM: no
// is_direct, no m.direct entry, so it never stands in for anyone's 1:1).
// Same as the apps' createGroupRoom (iOS 1.67, Android 0.42.0).
export async function createGroupRoom(client, mxids, name) {
  const trimmed = (name || '').trim();
  const { room_id } = await client.createRoom({
    ...(trimmed ? { name: trimmed } : {}),
    invite: mxids,
    preset: 'private_chat',
    initial_state: [
      { type: 'm.room.encryption', state_key: '', content: { algorithm: 'm.megolm.v1.aes-sha2' } },
    ],
  });
  return room_id;
}

// The room's own photo (m.room.avatar), as an mxc:// URL, or null.
export function roomAvatarMxc(room) {
  return room?.currentState?.getStateEvents('m.room.avatar', '')?.getContent()?.url || null;
}
