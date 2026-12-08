// Sharing the device slots (deviceSlots.js) between more chats than there are
// slots: the one the user is looking at gets the slot of the one out of view
// the longest. That one reloads into a paused page, which gives its slot up
// like any page going away, and starts again, in the same conversation, once
// it's back in view.
import { isChatActive, isChatInView, onChatActivityChange } from './notifications.js';

const PAUSED_HASH = '#paused=';
const OFFER_WAIT_MS = 150;

const pageId = crypto.randomUUID();
const channelName = (userId) => 'lnc-chat-slots:' + userId;

function openChannel(name) {
  return typeof BroadcastChannel === 'undefined' ? null : new BroadcastChannel(name);
}

/** Resolves once the chat is on screen (in a visible tab, its panel open). */
export function whenInView() {
  return new Promise((resolve) => {
    if (isChatInView()) {
      resolve();
      return;
    }
    const stop = onChatActivityChange(() => {
      if (isChatInView()) {
        stop();
        resolve();
      }
    });
  });
}

/**
 * For a page that was paused: waits until it's in view again, then returns
 * {roomId} of the conversation that was open (null: the list). Returns null at
 * once for any other page. The mark stays in the address until then, so a tab
 * the browser itself reloads stays paused.
 */
export async function resumeIfPaused() {
  if (!location.hash.startsWith(PAUSED_HASH)) {
    return null;
  }
  const roomId = decodeURIComponent(location.hash.slice(PAUSED_HASH.length)) || null;
  if (window.parent !== window) {
    // The bubble's badge counts by itself again (matrix-chat-widget.js).
    window.parent.postMessage({ type: 'larpnet-chat-paused' }, location.origin);
  }
  await whenInView();
  history.replaceState(null, '', location.pathname + location.search);
  return { roomId };
}

/**
 * Lets other chats of this account ask for this one's slot. isBusy(): true
 * while pausing would lose something. openRoomId(): what to come back to.
 */
export function offerSlot(userId, { isBusy, openRoomId }) {
  const channel = openChannel(channelName(userId));
  if (!channel) {
    return () => {};
  }
  let lastSeen = Date.now();
  // Runs when the view changes, so also at the moment it goes out of view.
  const stop = onChatActivityChange(() => {
    lastSeen = Date.now();
  });
  // `force`: the user asked for it, so a chat in view but not in use may go too.
  const canPause = (force) => !isBusy() && !(force ? isChatActive() : isChatInView());
  channel.onmessage = ({ data }) => {
    if (data.type === 'who' && canPause(data.force)) {
      channel.postMessage({ type: 'offer', to: data.from, from: pageId, lastSeen });
    } else if (data.type === 'give' && data.to === pageId && canPause(data.force)) {
      history.replaceState(null, '', location.pathname + location.search + PAUSED_HASH + encodeURIComponent(openRoomId() || ''));
      location.reload();
    }
  };
  return () => {
    stop();
    channel.close();
  };
}

/** Asks the chat out of view the longest, if any, to give up its slot. */
export function askForSlot(userId, force = false) {
  // A chat started in the background and never opened just goes away.
  const background = openChannel('lnc-chat-slots');
  background?.postMessage('need-slot');
  background?.close();

  const channel = openChannel(channelName(userId));
  if (!channel) {
    return;
  }
  const offers = [];
  channel.onmessage = ({ data }) => {
    if (data.type === 'offer' && data.to === pageId) {
      offers.push(data);
    }
  };
  channel.postMessage({ type: 'who', from: pageId, force });
  setTimeout(() => {
    const oldest = offers.sort((a, b) => a.lastSeen - b.lastSeen)[0];
    if (oldest) {
      channel.postMessage({ type: 'give', to: oldest.from, force });
    }
    channel.close();
  }, OFFER_WAIT_MS);
}
