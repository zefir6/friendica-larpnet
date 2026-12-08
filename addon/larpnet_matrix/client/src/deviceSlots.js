/**
 * One Matrix device per *running* chat, not one per browser.
 *
 * The crypto store (IndexedDB, see matrix.js's cryptoDatabasePrefix) holds
 * the device's Olm account. matrix-sdk-crypto assumes a single process owns
 * it: two chats running on the same store at once (two tabs, the corner
 * widget plus the full-screen page, ...) each keep their own in-memory copy
 * and save it back over the other's. Confirmed on test.larpnet.pl
 * 2026-11-22: a device's saved account went back to before keys it had
 * already published, after which every `/keys/upload` failed with 400 "One
 * time key ... already exists" and the device never uploaded keys again.
 *
 * So instead of one device ID per browser, each account has a few device
 * "slots" in this browser. A running chat holds its slot with a Web Lock
 * (released automatically when the page goes away) and only ever opens that
 * slot's store. One chat open: always slot 0, nothing changes. Several at
 * once: each gets its own device, side by side. A slot's device stays
 * registered while closed, keeps receiving room keys, and is reused next
 * time.
 *
 * Device IDs are also never reused for a *fresh* store: if the slot's store
 * is gone (cleared site data, the 2026-09 store rename), the slot gets a new
 * device ID. Re-creating an Olm account under an existing device ID left
 * the server holding one-time keys signed by the old identity, so nobody
 * could start an encrypted session with that device.
 */
import { isChatInView } from './notifications.js';
import { askForSlot, whenInView } from './slotSharing.js';

const SLOT_COUNT = 3;
// Waiting for another chat's slot: how often to ask, and when to tell the user.
const ASK_AGAIN_MS = 1500;
const TELL_USER_MS = 3000;
// How long a new page waits for slot 0 before taking another slot. A
// Friendica navigation reloads the chat iframe, and the old page's lock is
// only released once it has unloaded: then it is worth waiting. Otherwise
// slot 0 belongs to a chat in another tab and waiting only delays this one.
const HANDOVER_WAIT_MS = 2500;
const OTHER_TAB_WAIT_MS = 250;
// sessionStorage (so this tab only): when a chat here was last unloaded.
const UNLOADED_KEY = 'lnc_chat_unloaded';
const UNLOADED_RECENTLY_MS = 10000;
const LEGACY_DEVICE_ID_KEY = 'larpnet_chat_device_id';
const DEVICES_KEY_PREFIX = 'larpnet_chat_devices:';
const RETIRED_KEY_PREFIX = 'larpnet_chat_retired:';

function storageGet(key) {
  try {
    return localStorage.getItem(key);
  } catch (e) {
    return null;
  }
}

function storageSet(key, value) {
  try {
    localStorage.setItem(key, value);
  } catch (e) {
    /* storage unavailable: a new device next time, same as before */
  }
}

function readDeviceIds(userId) {
  try {
    const ids = JSON.parse(storageGet(DEVICES_KEY_PREFIX + userId) || '[]');
    return Array.isArray(ids) ? ids : [];
  } catch (e) {
    return [];
  }
}

function writeDeviceIds(userId, ids) {
  storageSet(DEVICES_KEY_PREFIX + userId, JSON.stringify(ids));
}

function newDeviceId() {
  return 'larpnet_web_' + crypto.randomUUID();
}

export function cryptoStorePrefix(userId, deviceId) {
  return `${userId}::${deviceId}`;
}

/** Name of the device's local copy of conversations (matrix.js's openSyncStore()). */
export function syncStoreName(userId, deviceId) {
  return `larpnet-sync:${userId}::${deviceId}`;
}

export function deleteSyncStore(userId, deviceId) {
  // The SDK puts its own prefix before the name it is given.
  return deleteDatabase('matrix-js-sdk:' + syncStoreName(userId, deviceId));
}

// True/false when the browser can list databases, null when it can't
// (then the caller keeps the existing device ID, i.e. the old behaviour).
async function cryptoStoreExists(userId, deviceId) {
  if (!indexedDB.databases) {
    return null;
  }
  try {
    const name = cryptoStorePrefix(userId, deviceId) + '::matrix-sdk-crypto';
    return (await indexedDB.databases()).some((d) => d.name === name);
  } catch (e) {
    return null;
  }
}

/**
 * Resolves with a release function once the lock is held, or null if it
 * isn't available (ifAvailable) or the wait was aborted (signal).
 */
function requestLock(name, options) {
  return new Promise((resolve) => {
    navigator.locks
      .request(name, options, (lock) => {
        if (!lock) {
          resolve(null);
          return undefined;
        }
        // Held until release() is called or the page goes away.
        return new Promise((release) => resolve(release));
      })
      .catch(() => resolve(null));
  });
}

function handoverWait() {
  try {
    const unloaded = Number(sessionStorage.getItem(UNLOADED_KEY) || 0);
    return Date.now() - unloaded < UNLOADED_RECENTLY_MS ? HANDOVER_WAIT_MS : OTHER_TAB_WAIT_MS;
  } catch (e) {
    return HANDOVER_WAIT_MS;
  }
}

window.addEventListener('pagehide', () => {
  try {
    sessionStorage.setItem(UNLOADED_KEY, String(Date.now()));
  } catch (e) {
    /* storage unavailable: handoverWait() then always waits */
  }
});

function lockName(userId, slot) {
  return `lnc-chat-slot:${userId}:${slot}`;
}

async function acquireSlot(userId, onWaiting) {
  if (!navigator.locks) {
    return { slot: 0, release: () => {} };
  }
  let release = await requestLock(lockName(userId, 0), { ifAvailable: true });
  if (release) {
    return { slot: 0, release };
  }
  const abort = new AbortController();
  const timer = setTimeout(() => abort.abort(), handoverWait());
  release = await requestLock(lockName(userId, 0), { signal: abort.signal });
  clearTimeout(timer);
  if (release) {
    return { slot: 0, release };
  }
  for (let slot = 1; slot < SLOT_COUNT; slot++) {
    release = await requestLock(lockName(userId, slot), { ifAvailable: true });
    if (release) {
      return { slot, release };
    }
  }

  // Every slot is in use. Only a chat on screen queues for one: it can have
  // the slot of a chat that isn't (slotSharing.js). Asked again now and then,
  // as that one may be busy sending, or hidden only later.
  await whenInView();
  const ask = () => isChatInView() && askForSlot(userId);
  ask();
  const asking = setInterval(ask, ASK_AGAIN_MS);
  const telling = setTimeout(() => onWaiting?.(() => askForSlot(userId, true)), TELL_USER_MS);
  const waiting = new AbortController();
  return new Promise((resolve) => {
    let won = false;
    for (let slot = 0; slot < SLOT_COUNT; slot++) {
      requestLock(lockName(userId, slot), { signal: waiting.signal }).then((rel) => {
        if (!rel) {
          return;
        }
        if (won) {
          rel();
          return;
        }
        won = true;
        waiting.abort();
        clearInterval(asking);
        clearTimeout(telling);
        resolve({ slot, release: rel });
      });
    }
  });
}

/**
 * Claims a free device slot for `userId` in this browser and returns its
 * device ID. Keep the returned `release` for as long as the client runs
 * (the page unloading releases it anyway). `onWaiting(takeOver)` is called if
 * no chat out of view gives up its slot; takeOver() asks the others too.
 */
export async function claimDevice(userId, onWaiting) {
  const { slot, release } = await acquireSlot(userId, onWaiting);
  const ids = readDeviceIds(userId);
  const retired = readRetired(userId);
  let deviceId = ids[slot] || null;
  if (retired.includes(deviceId)) {
    deviceId = null;
  }
  // Before slots, every account in a browser shared one device ID. Slot 0
  // adopts it for an account that already has a crypto store under it, so
  // existing users keep their device (and its keys) -- once only: after
  // that the slot list holds it, and a retired one is never adopted again.
  if (!deviceId && slot === 0 && !ids.length) {
    const legacy = storageGet(LEGACY_DEVICE_ID_KEY);
    if (legacy && !retired.includes(legacy) && (await cryptoStoreExists(userId, legacy)) !== false) {
      deviceId = legacy;
    }
  }
  if (deviceId && (await cryptoStoreExists(userId, deviceId)) === false) {
    // Its store is gone, so it can never decrypt anything again.
    retireDevice(userId, deviceId);
    deviceId = null;
  }
  if (!deviceId) {
    deviceId = newDeviceId();
  }
  ids[slot] = deviceId;
  writeDeviceIds(userId, ids);
  return { deviceId, slot, release };
}

/**
 * Retires a device for good (see matrix.js's repairDevice()): its slot gets
 * a new device next start, and neither the slot list nor the legacy shared
 * ID can ever bring it back. Its server-side logout and store deletion are
 * finished by cleanUpRetiredDevices(), retried on every start until done.
 */
export function retireDevice(userId, deviceId) {
  writeDeviceIds(
    userId,
    readDeviceIds(userId).map((id) => (id === deviceId ? null : id)),
  );
  const retired = readRetired(userId);
  if (!retired.includes(deviceId)) {
    retired.push(deviceId);
    storageSet(RETIRED_KEY_PREFIX + userId, JSON.stringify(retired));
  }
}

function readRetired(userId) {
  try {
    const ids = JSON.parse(storageGet(RETIRED_KEY_PREFIX + userId) || '[]');
    return Array.isArray(ids) ? ids : [];
  } catch (e) {
    return [];
  }
}

function deleteDatabase(name) {
  return new Promise((resolve) => {
    try {
      const req = indexedDB.deleteDatabase(name);
      req.onsuccess = () => resolve(true);
      req.onerror = () => resolve(false);
      // Still open somewhere: the delete completes once it closes.
      req.onblocked = () => resolve(false);
    } catch (e) {
      resolve(false);
    }
  });
}

/**
 * For each retired device: `logout(deviceId)` (resolving true once the
 * device is gone from the server, or there's nothing left to do), then
 * delete its local crypto store. Retired IDs stay listed (so they are never
 * reused) but are only processed until both steps succeed.
 */
export async function cleanUpRetiredDevices(userId, logout) {
  let done = [];
  try {
    done = JSON.parse(storageGet(RETIRED_KEY_PREFIX + userId + ':done') || '[]');
  } catch (e) {
    // unreadable: just redo the (idempotent) cleanup
  }
  for (const deviceId of readRetired(userId)) {
    if (done.includes(deviceId)) {
      continue;
    }
    if (!(await logout(deviceId))) {
      continue;
    }
    const prefix = cryptoStorePrefix(userId, deviceId);
    const deleted =
      (await deleteDatabase(prefix + '::matrix-sdk-crypto')) &&
      (await deleteDatabase(prefix + '::matrix-sdk-crypto-meta')) &&
      (await deleteSyncStore(userId, deviceId));
    if (deleted) {
      done.push(deviceId);
      storageSet(RETIRED_KEY_PREFIX + userId + ':done', JSON.stringify(done));
    }
  }
}
