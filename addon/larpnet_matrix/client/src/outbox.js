// Sending without making the user wait: a message shows in the conversation
// the moment it's sent, while the device check (sessionFreshness.js),
// encryption and the request run behind it, one message at a time per room
// so the order is kept and the check never discards a session in use.
//
// Between send and the SDK's own local echo (which only exists once the check
// is done) the message is a stand-in event here. It has the id the echo will
// get, so the bubble stays the same element when the echo takes over.
import { EventStatus, MatrixEvent } from 'matrix-js-sdk';
import { ensureFreshOutboundSession } from './sessionFreshness.js';

const waiting = new Map(); // roomId -> MatrixEvent[]
const tails = new Map(); // roomId -> promise of the last queued send
const listeners = new Set();
let unfinished = 0;

const notify = () => listeners.forEach((fn) => fn());

export function onOutboxChange(fn) {
  listeners.add(fn);
  return () => listeners.delete(fn);
}

/** Messages sent but not yet in the room's timeline. */
export function waitingMessages(roomId) {
  return waiting.get(roomId) || [];
}

// Leaving the page now would lose the message: let the browser ask.
const warnBeforeLeaving = (e) => {
  e.preventDefault();
  e.returnValue = '';
};

/** Counts the promise as something leaving the page would lose. */
export function trackUnfinished(promise) {
  if (unfinished++ === 0) {
    window.addEventListener('beforeunload', warnBeforeLeaving);
  }
  return promise.finally(() => {
    if (--unfinished === 0) {
      window.removeEventListener('beforeunload', warnBeforeLeaving);
    }
  });
}

/** Anything still being sent, or failed and waiting for "Ponów"? */
export function hasUnsent(client) {
  return unfinished > 0 || client.getRooms().some((room) => room.getLiveTimeline().getEvents().some(isNotSent));
}

function enqueue(roomId, task) {
  const result = trackUnfinished((tails.get(roomId) || Promise.resolve()).then(task));
  tails.set(roomId, result.catch(() => {}));
  return result;
}

/** Rejects if sending fails; the message then stays in the timeline as not sent. */
export function sendInOrder(client, roomId, content) {
  const txnId = client.makeTxnId();
  const standIn = new MatrixEvent({
    type: 'm.room.message',
    event_id: '~' + roomId + ':' + txnId,
    room_id: roomId,
    sender: client.getUserId(),
    origin_server_ts: Date.now(),
    content,
  });
  standIn.setStatus(EventStatus.SENDING);
  waiting.set(roomId, [...waitingMessages(roomId), standIn]);
  notify();

  return enqueue(roomId, async () => {
    await ensureFreshOutboundSession(client, roomId);
    try {
      // Adds the local echo before returning its promise. Deliberately not
      // awaited in here: the echo gets its final id before the promise
      // resolves, and the stand-in must be gone by then (shown twice otherwise).
      return client.sendMessage(roomId, null, content, txnId);
    } finally {
      waiting.set(roomId, waitingMessages(roomId).filter((ev) => ev !== standIn));
      notify();
    }
  });
}

export function isNotSent(ev) {
  return ev.status === EventStatus.NOT_SENT;
}

export function isBeingSent(ev) {
  return [EventStatus.SENDING, EventStatus.ENCRYPTING, EventStatus.QUEUED].includes(ev.status);
}

export function resend(client, roomId, ev) {
  return enqueue(roomId, async () => {
    // Tapped twice, or removed meanwhile.
    if (isNotSent(ev)) {
      await ensureFreshOutboundSession(client, roomId);
      await client.resendEvent(ev, client.getRoom(roomId));
    }
  });
}

export function discard(client, ev) {
  if (isNotSent(ev)) {
    client.cancelPendingEvent(ev);
  }
}
