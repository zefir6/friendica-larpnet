import { useEffect, useRef, useState } from 'preact/hooks';
import { Avatar } from './Avatar.jsx';

// Messenger-style panels for one message:
// - ReactionsSheet: tapping a reaction shows who reacted with what ("Wszystkie" tab plus
//   one tab per emoji); your own rows remove your reaction.
// - MessageActionsSheet: holding a message (touch) shows the message with a row of
//   quick reactions above it (yours highlighted, picking it again removes it) and
//   Reply / Copy below.

/** Focus the panel so Escape and screen readers land in it. */
function useFocusOnOpen() {
  const ref = useRef(null);
  useEffect(() => {
    ref.current?.focus();
  }, []);
  return ref;
}

/**
 * reactions: Map key -> {senders: [mxid], mine: eventId|null, count}
 * nameOf(mxid), avatarOf(mxid) -> url|null, me: own mxid.
 * onRemove(key): take back your own reaction with that key.
 */
export function ReactionsSheet({ reactions, me, nameOf, avatarOf, onRemove, onClose }) {
  const [tab, setTab] = useState('all');
  const ref = useFocusOnOpen();
  const entries = Array.from(reactions.entries());
  const total = entries.reduce((n, [, r]) => n + r.senders.length, 0);
  // One row per person and emoji, you first.
  const rows = [];
  for (const [key, r] of entries) {
    if (tab !== 'all' && tab !== key) {
      continue;
    }
    for (const sender of r.senders) {
      rows.push({ key, sender });
    }
  }
  rows.sort((a, b) => (a.sender === me ? -1 : 0) - (b.sender === me ? -1 : 0));

  return (
    <div class="lnc-sheet-backdrop" onClick={onClose}>
      <div
        class="lnc-sheet lnc-reactions-sheet"
        role="dialog"
        aria-modal="true"
        aria-label="Reakcje"
        tabIndex={-1}
        ref={ref}
        onClick={(e) => e.stopPropagation()}
      >
        <div class="lnc-sheet-grabber" aria-hidden="true"></div>
        <div class="lnc-reactions-tabs" role="tablist">
          <button type="button" role="tab" aria-selected={tab === 'all'} class={tab === 'all' ? 'lnc-tab-active' : ''} onClick={() => setTab('all')}>
            Wszystkie {total}
          </button>
          {entries.map(([key, r]) => (
            <button key={key} type="button" role="tab" aria-selected={tab === key} class={tab === key ? 'lnc-tab-active' : ''} onClick={() => setTab(key)}>
              {key} {r.senders.length}
            </button>
          ))}
        </div>
        <ul class="lnc-reactions-list">
          {rows.map(({ key, sender }) => {
            const own = sender === me;
            const name = own ? 'Ty' : nameOf(sender);
            const body = (
              <>
                <Avatar url={avatarOf(sender)} name={name} size={36} />
                <span class="lnc-reactions-name">
                  {name}
                  {own && <span class="lnc-reactions-hint">Kliknij, aby usunąć</span>}
                </span>
                <span class="lnc-reactions-key">{key}</span>
              </>
            );
            return (
              <li key={key + sender}>
                {own ? (
                  <button type="button" class="lnc-reactions-row" onClick={() => onRemove(key)} aria-label={`Usuń swoją reakcję ${key}`}>
                    {body}
                  </button>
                ) : (
                  <div class="lnc-reactions-row">{body}</div>
                )}
              </li>
            );
          })}
        </ul>
      </div>
    </div>
  );
}

/**
 * quick: the quick-reaction emojis; mineKeys: Set of keys you already reacted with.
 * preview: the message, as rendered in the timeline. onCopy is null for a message
 * without text.
 */
export function MessageActionsSheet({ quick, mineKeys, mine, preview, onReact, onReply, onCopy, onClose }) {
  const ref = useFocusOnOpen();
  return (
    <div class="lnc-sheet-backdrop lnc-actions-backdrop" onClick={onClose}>
      <div
        class={'lnc-actions-overlay' + (mine ? ' lnc-actions-mine' : '')}
        role="dialog"
        aria-modal="true"
        aria-label="Wiadomość"
        tabIndex={-1}
        ref={ref}
        onClick={(e) => e.stopPropagation()}
      >
        <div class="lnc-actions-reactions" role="group" aria-label="Zareaguj">
          {quick.map((key) => (
            <button
              key={key}
              type="button"
              class={mineKeys.has(key) ? 'lnc-actions-reaction-mine' : ''}
              aria-pressed={mineKeys.has(key)}
              aria-label={mineKeys.has(key) ? `Usuń reakcję ${key}` : `Zareaguj ${key}`}
              onClick={() => onReact(key)}
            >
              {key}
            </button>
          ))}
        </div>
        <div class="lnc-actions-preview" aria-hidden="true">{preview}</div>
        <div class="lnc-actions-menu">
          <button type="button" onClick={onReply}>
            <i class="ri ri-reply-line" aria-hidden="true"></i> Odpowiedz
          </button>
          {onCopy && (
            <button type="button" onClick={onCopy}>
              <i class="ri ri-file-copy-line" aria-hidden="true"></i> Kopiuj
            </button>
          )}
        </div>
      </div>
    </div>
  );
}

// One press at a time, and the timeline re-renders during a press (sync, receipts), so
// the state lives here rather than in each render's handlers.
const press = { timer: null, start: null, fired: false };

function cancelPress() {
  clearTimeout(press.timer);
  press.timer = null;
}

/**
 * Long press (touch and pen only; a mouse has the hover toolbar) on an element:
 * calls onLongPress after 450 ms without moving. Returns props to spread on it. A
 * long press also swallows the click and the browser's own menu that follow it.
 */
export function longPressProps(onLongPress) {
  return {
    onPointerDown: (e) => {
      press.fired = false;
      cancelPress();
      if (e.pointerType === 'mouse') {
        return;
      }
      press.start = { x: e.clientX, y: e.clientY };
      press.timer = setTimeout(() => {
        press.timer = null;
        press.fired = true;
        navigator.vibrate?.(10);
        onLongPress();
      }, 450);
    },
    onPointerMove: (e) => {
      if (press.timer && press.start && Math.hypot(e.clientX - press.start.x, e.clientY - press.start.y) > 10) {
        cancelPress();
      }
    },
    onPointerUp: cancelPress,
    onPointerCancel: cancelPress,
    onContextMenu: (e) => {
      if (press.fired || press.timer) {
        e.preventDefault();
      }
    },
    onClickCapture: (e) => {
      if (press.fired) {
        press.fired = false;
        e.preventDefault();
        e.stopPropagation();
      }
    },
  };
}
