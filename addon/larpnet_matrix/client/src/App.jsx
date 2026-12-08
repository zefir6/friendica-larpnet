import { useEffect, useLayoutEffect, useRef, useState, useCallback } from 'preact/hooks';
import {
  loginAndStart,
  dmTargetMxid,
  knownDirectRoomId,
  findOrCreateDirectRoom,
  createGroupRoom,
  roomAvatarMxc,
  roomDisplayName,
  consolidateDuplicateDirectRooms,
  autoJoinLocalInvites,
  avatarUrlForUserId,
  roomPeerUserId,
  profileUrlForUserId,
} from './matrix.js';
import { setUpRecovery, resetRecovery, restoreFromRecoveryKey } from './recovery.js';
import { encryptionApi, ensureEncryption, switchToPrivate, switchToStandard, DeviceLockedError } from './encryption.js';
import { unreadRoomCount, setReportedRoom, reportUnreadToParent, onPanelOpened, roomBeingRead, onChatActivityChange } from './notifications.js';
import { RoomList } from './RoomList.jsx';
import { Avatar, RoomAvatar } from './Avatar.jsx';
import { Conversation } from './Conversation.jsx';
import { ContactPicker } from './ContactPicker.jsx';
import { RecoveryKeyModal } from './RecoveryKeyModal.jsx';
import { hasUnsent } from './outbox.js';
import { offerSlot, resumeIfPaused } from './slotSharing.js';
import { RoomInfoModal } from './RoomInfoModal.jsx';
import { SettingsModal } from './SettingsModal.jsx';

// "Pełny ekran" opens this same chat (same room, same everything -- just
// window.location.href, which already includes any ?dm=/room state the
// current view has) as a real new browser tab, rather than trying to
// resize/maximize the overlay in place. A resized overlay was still just
// the same cramped iframe with more CSS around it; a real tab gets a
// genuinely bigger, independently-scrollable window with its own tab-level
// back/forward/reload, which is what people actually want out of "full
// screen". Works the same whether this is running inside the widget's
// iframe overlay or already as its own top-level tab (opening a second tab
// of yourself in that case is harmless, if a little redundant).
//
// Appends ?full=1 -- larpnet_matrix_content() reads that server-side to
// decide whether to wrap the client in the site's normal page chrome (nav
// bar included) instead of the bare document the corner-bubble iframe
// gets. Using URL/searchParams rather than string concatenation so this
// doesn't double up if the current page is already a `full` tab itself.
function openInNewTab() {
  const url = new URL(window.location.href);
  url.searchParams.set('full', '1');
  window.open(url.toString(), '_blank', 'noopener');
}

const ROOM_LIST_DEFAULT_WIDTH = 280;
const ROOM_LIST_MIN_WIDTH = 180;
const ROOM_LIST_MAX_WIDTH = 480;
const CONVERSATION_MIN_WIDTH = 280;

export function App({ config }) {
  // Server-injected, one-shot, never changes during the component's
  // lifetime (same as the rest of `config` -- see the mount effect's own
  // comment below) -- the only signal this component has for "full-screen
  // tab vs. corner-bubble iframe", used to drop chrome that only makes
  // sense in one of the two (see render below and the .lnc-app-fullpage
  // rules in style.css).
  const isFullPage = !!config.fullPage;
  const [client, setClient] = useState(null);
  const [recoveryKeyCache, setRecoveryKeyCache] = useState(null);
  const [status, setStatus] = useState('loading'); // loading | waiting-slot | ready | error
  const takeOverRef = useRef(null);
  const [error, setError] = useState(null);
  // False while showing the local copy from the last visit.
  const [isLive, setIsLive] = useState(false);
  const [selectedRoomId, setSelectedRoomId] = useState(null);
  // null | 'new_chat' | 'add_member' -- which purpose the ContactPicker
  // overlay is open for, so the same picker component can drive either
  // "start a new DM" (findOrCreateDirectRoom) or "invite to the currently
  // open room" (client.invite) without duplicating the picker itself.
  const [pickerMode, setPickerMode] = useState(null);
  const [roomListCollapsed, setRoomListCollapsed] = useState(false);
  const [showRoomInfo, setShowRoomInfo] = useState(false);
  const [showSettings, setShowSettings] = useState(false);
  // Bumped to put the caret back in the message box: a conversation
  // picked (even the one already open), or the corner panel reopened.
  const [focusToken, setFocusToken] = useState(0);
  const refocusComposer = () => setFocusToken((t) => t + 1);
  useEffect(() => onPanelOpened(refocusComposer), []);
  // null once resolved (nothing to show); 'needs_setup', 'needs_restore' or
  // 'needs_restore_legacy' render RecoveryKeyModal -- see encryption.js's
  // ensureEncryption() for when each happens. 'reset' is the setup flow
  // triggered from Settings (private mode only), 'private' the
  // standard->private switch, 'show_phrase' shows the escrowed passphrase.
  const [recoveryPrompt, setRecoveryPrompt] = useState(null);
  // {mode, state, passphrase} from POST /larpnet_matrix/encryption, or null
  // if that failed (then everything behaves like private mode).
  const [encryption, setEncryption] = useState(null);
  const [recoveryKeyToShow, setRecoveryKeyToShow] = useState(null);
  // Bumped on any client event that could change what's on screen (new
  // room, new message, membership change...) -- components re-read live
  // state off `client` directly rather than duplicating it, so this is
  // just a re-render trigger, not a data store.
  const [tick, setTick] = useState(0);
  const bump = useCallback(() => setTick((t) => t + 1), []);
  // Local-only display preference (Settings), not synced to the account --
  // matches the iOS/Android clients' own "Show timestamps in chat list" toggle.
  const [showTimestamps, setShowTimestamps] = useState(() => localStorage.getItem('lnc_show_timestamps') !== 'false');
  const handleShowTimestampsChange = (value) => {
    setShowTimestamps(value);
    localStorage.setItem('lnc_show_timestamps', value ? 'true' : 'false');
  };
  // Same, for an absolute time next to every message (off by default).
  const [showMessageTimes, setShowMessageTimes] = useState(() => localStorage.getItem('lnc_show_message_times') === 'true');
  const handleShowMessageTimesChange = (value) => {
    setShowMessageTimes(value);
    localStorage.setItem('lnc_show_message_times', value ? 'true' : 'false');
  };
  // Room list width in side-by-side layouts, dragged via the divider next
  // to it (double-click resets). Local-only, like the settings above.
  const [roomListWidth, setRoomListWidth] = useState(() => {
    const saved = parseInt(localStorage.getItem('lnc_room_list_width'), 10);
    return saved >= ROOM_LIST_MIN_WIDTH && saved <= ROOM_LIST_MAX_WIDTH ? saved : ROOM_LIST_DEFAULT_WIDTH;
  });
  const bodyRef = useRef(null);
  const resizingRef = useRef(false);
  const handleResizeStart = (e) => {
    resizingRef.current = true;
    e.currentTarget.setPointerCapture(e.pointerId);
    e.preventDefault();
  };
  const handleResizeMove = (e) => {
    if (!resizingRef.current || !bodyRef.current) {
      return;
    }
    const rect = bodyRef.current.getBoundingClientRect();
    // Always leave the conversation at least CONVERSATION_MIN_WIDTH.
    const max = Math.max(ROOM_LIST_MIN_WIDTH, Math.min(ROOM_LIST_MAX_WIDTH, rect.width - CONVERSATION_MIN_WIDTH));
    setRoomListWidth(Math.round(Math.min(max, Math.max(ROOM_LIST_MIN_WIDTH, e.clientX - rect.left))));
  };
  const handleResizeEnd = () => {
    if (!resizingRef.current) {
      return;
    }
    resizingRef.current = false;
    localStorage.setItem('lnc_room_list_width', String(roomListWidth));
  };
  const handleResizeReset = () => {
    setRoomListWidth(ROOM_LIST_DEFAULT_WIDTH);
    localStorage.removeItem('lnc_room_list_width');
  };
  // Corner-bubble popup only, also local-only: 'switch' (default) shows
  // either the room list or the open conversation, full width, never both
  // -- the popup is too narrow for the room list beside a conversation.
  // 'side' keeps them side by side, and has js/matrix-chat-widget.js widen
  // the popup to fit (it reads the same localStorage key on page load,
  // and the postMessage below applies a change live).
  const [popupLayout, setPopupLayout] = useState(() => localStorage.getItem('lnc_popup_layout') === 'side' ? 'side' : 'switch');
  const handlePopupLayoutChange = (value) => {
    setPopupLayout(value);
    localStorage.setItem('lnc_popup_layout', value);
  };
  useEffect(() => {
    if (!isFullPage && window.parent !== window) {
      window.parent.postMessage({ type: 'larpnet-chat-layout', layout: popupLayout }, location.origin);
    }
  }, [isFullPage, popupLayout]);
  // Even with 'side' chosen, a narrow popup (phone: the widget goes
  // full-screen there) falls back to single-pane rather than squeezing.
  const [isNarrow, setIsNarrow] = useState(() => window.matchMedia('(max-width: 600px)').matches);
  useEffect(() => {
    const mq = window.matchMedia('(max-width: 600px)');
    const onChange = () => setIsNarrow(mq.matches);
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);
  const singlePane = !isFullPage && (popupLayout === 'switch' || isNarrow);

  // Full-screen chat on a wide window shows room info as a permanent
  // right-hand column (Messenger-style) instead of the "Info" overlay;
  // "Info" then toggles it, remembered in localStorage (lnc_info_panel).
  const [isWide, setIsWide] = useState(() => window.matchMedia('(min-width: 1100px)').matches);
  useEffect(() => {
    const mq = window.matchMedia('(min-width: 1100px)');
    const onChange = () => setIsWide(mq.matches);
    mq.addEventListener('change', onChange);
    return () => mq.removeEventListener('change', onChange);
  }, []);
  const infoAsPanel = isFullPage && isWide;
  const [infoPanelOpen, setInfoPanelOpen] = useState(() => localStorage.getItem('lnc_info_panel') !== 'false');
  const handleInfoPanelChange = (value) => {
    setInfoPanelOpen(value);
    localStorage.setItem('lnc_info_panel', value ? 'true' : 'false');
  };

  // For offerSlot(), which outlives the render that calls it.
  const pauseStateRef = useRef({});
  pauseStateRef.current = { selectedRoomId, recoveryPrompt };

  useEffect(() => {
    let cancelled = false;
    let stopOffering = () => {};
    (async () => {
      try {
        const resumed = await resumeIfPaused();
        const requestedRoomId = resumed ? resumed.roomId : config.room;
        const { client: c, recoveryKeyCache: rkc, live } = await loginAndStart(config, {
          onWaiting: (takeOver) => {
            if (!cancelled) {
              takeOverRef.current = takeOver;
              setStatus('waiting-slot');
            }
          },
        });
        if (cancelled) {
          return;
        }
        c.on('Room', bump);
        c.on('Room.timeline', bump);
        // Own messages: sending -> sent / not sent.
        c.on('Room.localEchoUpdated', bump);
        c.on('Room.name', bump);
        c.on('RoomMember.membership', bump);
        c.on('sync', bump);
        // A new E2EE message arrives over /sync still encrypted
        // ('m.room.encrypted') -- Room.timeline fires and bumps a
        // re-render, but Conversation.jsx only shows events whose type
        // has become 'm.room.message', which matrix-js-sdk only sets
        // once decryption actually completes. The megolm room key often
        // arrives via a separate to-device event a beat after the
        // message itself, so decryption (and this event) can genuinely
        // finish *after* that first Room.timeline-triggered render.
        // Without listening here too, the message stays invisible until
        // some unrelated event happens to trigger another re-render --
        // the likely cause of "sender sends, it never shows up on the
        // other side" reports.
        c.on('Event.decrypted', bump);
        // Unread markers and mute state: receipts (ours or another
        // device's), Synapse's per-room counts, and push rules / mute
        // expiries (both account data).
        c.on('Room.receipt', bump);
        c.on('Room.UnreadNotifications', bump);
        c.on('accountData', bump);
        setClient(c);
        setRecoveryKeyCache(rkc);
        setStatus('ready');
        stopOffering = offerSlot(c.getUserId(), {
          openRoomId: () => pauseStateRef.current.selectedRoomId,
          isBusy: () =>
            !!pauseStateRef.current.recoveryPrompt ||
            hasUnsent(c) ||
            !!document.querySelector('.lnc-composer input[type="text"]')?.value.trim(),
        });

        // ?room= from a chat notification's click URL. Only a room this
        // account is actually in; anything else just shows the list.
        // ?dm= opens at once too if we already know the conversation.
        const openRequestedRoom = () => {
          if (requestedRoomId && c.getRoom(requestedRoomId)?.getMyMembership() === 'join') {
            setSelectedRoomId(requestedRoomId);
            setRoomListCollapsed(singlePane);
            return true;
          }
          return false;
        };
        const roomOpened = openRequestedRoom();
        const targetMxid = resumed ? null : dmTargetMxid(config);
        const knownDmRoomId = targetMxid ? knownDirectRoomId(c, targetMxid) : null;
        if (knownDmRoomId) {
          setSelectedRoomId(knownDmRoomId);
          setRoomListCollapsed(singlePane);
        }

        // Up to here this may be the local copy from the last visit. What
        // follows joins, merges and creates rooms: only once it's current.
        await live;
        if (cancelled) {
          return;
        }
        setIsLive(true);
        if (!roomOpened) {
          openRequestedRoom();
        }

        // Before consolidation: a pending invite only becomes a real (joined)
        // room once accepted, and consolidation should see it as one.
        try {
          await autoJoinLocalInvites(c);
        } catch (e) {
          console.error('larpnet chat: auto-joining invites failed', e);
        }
        if (cancelled) {
          return;
        }

        // Runs once per session, after the initial sync `loginAndStart()`
        // already waited for -- see its own doc comment for why leftover
        // duplicate DM rooms exist at all, and consolidateDuplicateDirectRooms()'s
        // for how it picks which one survives.
        try {
          await consolidateDuplicateDirectRooms(c);
        } catch (e) {
          console.error('larpnet chat: duplicate DM room consolidation failed', e);
        }
        if (cancelled) {
          return;
        }

        // Standard mode: silently sets up / unlocks with the server-held
        // passphrase, no prompt. Private mode (or no escrow on this
        // deployment): returns the old manual prompt kind -- key generation
        // is then deferred until the user picks random-vs-phrase in the
        // modal itself, see handleChooseSetup below.
        let enc = null;
        try {
          enc = await encryptionApi(config, 'get');
        } catch (e) {
          console.error('larpnet chat: could not fetch encryption mode', e);
        }
        if (cancelled) {
          return;
        }
        setEncryption(enc);
        try {
          const prompt = await ensureEncryption(c, rkc, config, enc);
          if (!cancelled && prompt) {
            setRecoveryPrompt(prompt);
          }
        } catch (e) {
          console.error('larpnet chat: automatic encryption setup failed', e);
        }
        // This device now exists (and, in standard mode, backs up its keys):
        // the corner widget records the warm-up as done.
        if (!cancelled && window.parent !== window) {
          window.parent.postMessage({ type: 'larpnet-chat-ready' }, location.origin);
        }

        if (targetMxid) {
          const roomId = await findOrCreateDirectRoom(c, targetMxid);
          // Already open since the start: leave the user where they are now.
          if (!cancelled && roomId !== knownDmRoomId) {
            setSelectedRoomId(roomId);
            // Same rule as selectRoom() below -- full page keeps the list
            // docked. (singlePane is this first render's value; the mount
            // effect only runs once, and isFullPage never changes.)
            setRoomListCollapsed(singlePane);
          }
        }
      } catch (e) {
        console.error('larpnet chat: login failed', e);
        if (!cancelled) {
          setError(e);
          setStatus('error');
        }
      }
    })();
    return () => {
      cancelled = true;
      stopOffering();
    };
    // config is injected once by the server for this page load; it never
    // changes during the component's lifetime.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Which room is on screen, for the service worker (no notification for
  // a room the user is looking at), and the unread total for the corner
  // bubble's badge. Cheap enough to recompute on every tick.
  useEffect(() => {
    setReportedRoom(selectedRoomId);
  }, [selectedRoomId]);
  // Escape closes the innermost open thing, the corner popup last. Whatever
  // handles it calls preventDefault(): elements first (composer, pickers),
  // then Conversation.jsx on document, then this on window. Layout effects:
  // a plain effect swaps the handler only after the next paint, and a quick
  // second Escape would still get the old one.
  useLayoutEffect(() => {
    const onEscape = (e) => {
      if (e.key !== 'Escape' || e.defaultPrevented || e.isComposing) {
        return;
      }
      // Not the recovery dialog: its own buttons decide, the popup just hides.
      if (!recoveryPrompt && (showSettings || showRoomInfo || pickerMode)) {
        e.preventDefault();
        setShowSettings(false);
        setShowRoomInfo(false);
        setPickerMode(null);
        return;
      }
      if (window.parent !== window) {
        e.preventDefault();
        window.parent.postMessage({ type: 'larpnet-chat-close' }, location.origin);
      }
    };
    window.addEventListener('keydown', onEscape);
    return () => window.removeEventListener('keydown', onEscape);
  }, [recoveryPrompt, showSettings, showRoomInfo, pickerMode]);

  // The conversation being read right now doesn't count (see
  // roomBeingRead()), and counts again once the panel closes, the tab
  // loses focus or the user scrolls up.
  const reading = roomBeingRead();
  const unreadTotal = client && isLive ? unreadRoomCount(client.getRooms().filter((r) => r.roomId !== reading)) : null;
  useEffect(() => onChatActivityChange(bump), [bump]);
  useEffect(() => {
    if (unreadTotal !== null) {
      reportUnreadToParent(unreadTotal);
    }
  }, [unreadTotal]);

  if (status === 'loading') {
    return <div class="lnc-status">Otwieranie czatu…</div>;
  }
  if (status === 'waiting-slot') {
    return (
      <div class="lnc-status lnc-status-waiting">
        Czat jest otwarty w kilku innych oknach.
        <button type="button" class="lnc-footer-btn" onClick={() => takeOverRef.current?.()}>
          Użyj czatu tutaj
        </button>
      </div>
    );
  }
  if (status === 'error') {
    return <div class="lnc-status lnc-status-error">Nie udało się zalogować do czatu.<br />{String(error?.message || error)}</div>;
  }

  const rooms = client
    .getRooms()
    .filter((r) => r.getMyMembership() === 'join' || r.getMyMembership() === 'invite')
    .sort((a, b) => (b.getLastActiveTimestamp() || 0) - (a.getLastActiveTimestamp() || 0));

  // Selecting a conversation (here, or via ?dm= on load) switches the
  // single-pane popup from the list to the conversation ("←" brings the
  // list back). Side-by-side layouts (full page, or the widened popup)
  // keep the list docked -- that's their whole point; it only hides when
  // the user presses the "Rozmowy" toggle, never on its own.
  const selectRoom = (roomId) => {
    setSelectedRoomId(roomId);
    setRoomListCollapsed(singlePane);
    refocusComposer();
  };

  const handlePick = async (nickname) => {
    setPickerMode(null);
    const targetMxid = '@' + nickname + ':' + config.serverName;
    if (pickerMode === 'add_member') {
      await client.invite(selectedRoomId, targetMxid);
      return;
    }
    const roomId = await findOrCreateDirectRoom(client, targetMxid);
    selectRoom(roomId);
  };

  // "Nowa grupa": several people at once, optional name; opens the new room.
  const handleCreateGroup = async (nicknames, name) => {
    const roomId = await createGroupRoom(client, nicknames.map((n) => '@' + n + ':' + config.serverName), name);
    setPickerMode(null);
    selectRoom(roomId);
  };

  const handleChooseSetup = async (passphrase) => {
    const key = await setUpRecovery(client, passphrase);
    setRecoveryKeyToShow(key);
  };

  const handleChooseReset = async (passphrase) => {
    const key = await resetRecovery(client, passphrase);
    setRecoveryKeyToShow(key);
  };

  const handleConfirmRecoverySetup = () => {
    setRecoveryPrompt(null);
    setRecoveryKeyToShow(null);
  };

  const handleSubmitRecoveryRestore = async (text) => {
    const ok = await restoreFromRecoveryKey(client, recoveryKeyCache, text);
    if (ok) {
      setRecoveryPrompt(null);
      // A legacy user-chosen key just unlocked this device -- now it can
      // migrate to standard mode cleanly (see ensureEncryption()).
      if (recoveryPrompt === 'needs_restore_legacy') {
        try {
          await ensureEncryption(client, recoveryKeyCache, config, encryption);
          setEncryption(await encryptionApi(config, 'get'));
        } catch (e) {
          console.error('larpnet chat: migration to standard encryption failed', e);
        }
      }
    }
    return ok;
  };

  const handleChoosePrivate = async (passphrase) => {
    const key = await switchToPrivate(client, config, passphrase);
    setEncryption(await encryptionApi(config, 'get'));
    setRecoveryKeyToShow(key);
  };

  // Returns an error message for SettingsModal to show, or null on success.
  const handleSwitchToStandard = async () => {
    try {
      setEncryption(await switchToStandard(client, config));
      return null;
    } catch (e) {
      console.error('larpnet chat: switch to standard encryption failed', e);
      if (e instanceof DeviceLockedError) {
        return 'Najpierw odblokuj historię czatu na tym urządzeniu (przycisk powyżej).';
      }
      return 'Nie udało się zmienić trybu. Odśwież stronę i spróbuj ponownie.';
    }
  };

  const handleOpenPrivate = () => {
    setShowSettings(false);
    setRecoveryPrompt('private');
  };

  const handleShowPhrase = () => {
    setShowSettings(false);
    setRecoveryPrompt('show_phrase');
  };

  const handleSkipRecoveryRestore = () => setRecoveryPrompt(null);

  const handleOpenReset = () => {
    setShowSettings(false);
    setRecoveryPrompt('reset');
  };

  // On-demand re-entry to the restore flow -- until this existed, a user who
  // dismissed the auto-prompt (or whose session ended before completing it)
  // had no way back in short of clearing site data and hoping it re-prompts:
  // `getRecoveryStatus()` only ever runs once, in the mount effect above, so
  // a dismissed 'needs_restore' prompt never reappears for the rest of that
  // page load. Safe to open even when already unlocked -- restoreFromRecoveryKey
  // is a plain SDK `recover()` call, a no-op re-verify in that case, not
  // destructive.
  const handleOpenRestore = () => {
    setShowSettings(false);
    setRecoveryPrompt('needs_restore');
  };

  // Shared by RoomInfoModal's "Opuść rozmowę" (always the currently open
  // room) and RoomList's per-row delete (any room, not necessarily the
  // open one) -- only reset the open conversation if the room that was
  // just left is the one currently showing, so deleting some other room
  // from the list doesn't kick you out of an unrelated open conversation.
  const handleRoomLeft = (roomId) => {
    setShowRoomInfo(false);
    if (roomId === selectedRoomId) {
      setSelectedRoomId(null);
      setRoomListCollapsed(false);
    }
  };

  // The header shows who you're talking TO, never your own name (own name
  // was an earlier, actually-backwards design -- see git history) --
  // falls back to a generic label when no conversation is open yet (e.g.
  // right after opening the bare bubble with no ?dm= target).
  const selectedRoom = selectedRoomId ? client.getRoom(selectedRoomId) : null;
  const headerTitle = selectedRoom ? roomDisplayName(selectedRoom, client, config.contacts) : 'Czat';
  // The other person in a 1:1 (null for groups) and their Larpnet profile.
  const peerUserId = selectedRoom ? roomPeerUserId(selectedRoom, client) : null;
  const peerProfileUrl = peerUserId ? profileUrlForUserId(peerUserId, config.serverName, config.contacts) : null;

  const existingMemberNicknames = selectedRoom
    ? new Set(
        selectedRoom
          .getMembersWithMembership('join')
          .concat(selectedRoom.getMembersWithMembership('invite'))
          .map((m) => /^@([^:]+):/.exec(m.userId)?.[1]?.toLowerCase())
          .filter(Boolean),
      )
    : new Set();

  // 1:1 peers of the conversations in the list, newest first -- the
  // picker's "Ostatnie" section.
  const recentPeerNicknames = rooms
    .map((r) => /^@([^:]+):(.+)$/.exec(roomPeerUserId(r, client) || ''))
    .filter((m) => m && m[2] === config.serverName)
    .map((m) => m[1]);

  // Single-pane: the list until a conversation is picked (selectRoom()
  // collapses it), then only the conversation, with "←" back to the list.
  const showingList = !singlePane || !selectedRoomId || !roomListCollapsed;
  const showingConversation = !singlePane || !showingList;

  return (
    <div class={'lnc-app' + (isFullPage ? ' lnc-app-fullpage' : '') + (singlePane ? ' lnc-app-singlepane' : '')}>
      <div class="lnc-header">
        {/* Full page has no site nav around it (it fills the window like
            Messenger), so the logo is the way back to Larpnet. */}
        {isFullPage && (
          <a class="lnc-home-link" href="./" title="Wróć do Larpnetu">
            <span class="lnc-home-logo" aria-hidden="true"></span>
            <span class="lnc-home-text">Larpnet</span>
          </a>
        )}
        {singlePane ? (
          showingConversation && (
            <button type="button" class="lnc-header-btn" title="Wróć do rozmów" aria-label="Wróć do rozmów" onClick={() => setRoomListCollapsed(false)}>
              <i class="ri ri-arrow-left-line" aria-hidden="true"></i>
            </button>
          )
        ) : (
          <button
            type="button"
            class="lnc-header-btn"
            title={roomListCollapsed ? 'Pokaż rozmowy' : 'Zwiń rozmowy'}
            aria-label={roomListCollapsed ? 'Pokaż rozmowy' : 'Zwiń rozmowy'}
            onClick={() => setRoomListCollapsed((c) => !c)}
          >
            <i class={'ri ' + (roomListCollapsed ? 'ri-menu-unfold-line' : 'ri-menu-fold-line')} aria-hidden="true"></i>
          </button>
        )}
        <span class="lnc-header-title">
          {showingConversation && selectedRoom && peerProfileUrl ? (
            // 1:1: the person's avatar + name lead to their Larpnet profile.
            <a class="lnc-header-person" href={peerProfileUrl} target={isFullPage ? '_blank' : '_top'} rel="noopener" title={'Profil: ' + headerTitle}>
              <RoomAvatar client={client} mxc={roomAvatarMxc(selectedRoom)} fallbackUrl={avatarUrlForUserId(peerUserId, config.serverName, config.contacts)} name={headerTitle} size={32} />
              <span class="lnc-header-title-text">{headerTitle}</span>
            </a>
          ) : (
            <>
              {showingConversation && selectedRoom && (
                <RoomAvatar client={client} mxc={roomAvatarMxc(selectedRoom)} fallbackUrl={avatarUrlForUserId(peerUserId, config.serverName, config.contacts)} name={headerTitle} size={32} />
              )}
              <span class="lnc-header-title-text">{showingConversation ? headerTitle : 'Rozmowy'}</span>
            </>
          )}
        </span>
        {selectedRoom && showingConversation && (
          <button
            type="button"
            class={'lnc-header-btn' + (infoAsPanel && infoPanelOpen ? ' lnc-header-btn-active' : '')}
            title={infoAsPanel ? (infoPanelOpen ? 'Ukryj informacje o rozmowie' : 'Pokaż informacje o rozmowie') : 'Informacje o rozmowie'}
            aria-label="Informacje o rozmowie"
            onClick={() => (infoAsPanel ? handleInfoPanelChange(!infoPanelOpen) : setShowRoomInfo(true))}
          >
            <i class="ri ri-information-line" aria-hidden="true"></i>
          </button>
        )}
        <button type="button" class="lnc-header-btn" title="Ustawienia" aria-label="Ustawienia" onClick={() => setShowSettings(true)}>
          <i class="ri ri-settings-3-line" aria-hidden="true"></i>
        </button>
      </div>
      <div class="lnc-body" ref={bodyRef}>
        <RoomList
          rooms={rooms}
          selectedRoomId={selectedRoomId}
          onSelect={selectRoom}
          client={client}
          onNewChat={() => setPickerMode('new_chat')}
          onNewGroup={() => setPickerMode('new_group')}
          collapsed={singlePane ? !showingList : roomListCollapsed}
          contacts={config.contacts}
          serverName={config.serverName}
          onLeft={handleRoomLeft}
          showTimestamps={showTimestamps}
          width={singlePane ? undefined : roomListWidth}
        />
        {!singlePane && !roomListCollapsed && (
          <div
            class="lnc-resizer"
            role="separator"
            aria-orientation="vertical"
            title="Przeciągnij, aby zmienić szerokość (dwuklik przywraca)"
            onPointerDown={handleResizeStart}
            onPointerMove={handleResizeMove}
            onPointerUp={handleResizeEnd}
            onPointerCancel={handleResizeEnd}
            onDblClick={handleResizeReset}
          />
        )}
        {showingConversation && (
          <Conversation
            client={client}
            roomId={selectedRoomId}
            contacts={config.contacts}
            serverName={config.serverName}
            linkTarget={isFullPage ? '_blank' : '_top'}
            showMessageTimes={showMessageTimes}
            focusToken={focusToken}
            focusBlocked={!!(pickerMode || showRoomInfo || showSettings || recoveryPrompt)}
          />
        )}
        {infoAsPanel && infoPanelOpen && showingConversation && selectedRoom && (
          <RoomInfoModal
            key={selectedRoom.roomId}
            variant="panel"
            title={headerTitle}
            avatarUrl={avatarUrlForUserId(peerUserId, config.serverName, config.contacts)}
            profileUrl={peerProfileUrl}
            client={client}
            config={config}
            room={selectedRoom}
            contacts={config.contacts}
            serverName={config.serverName}
            linkTarget="_blank"
            onClose={() => handleInfoPanelChange(false)}
            onLeft={handleRoomLeft}
            onAddMember={() => setPickerMode('add_member')}
          />
        )}
      </div>
      {/* Pointless once already viewing the full-screen page -- it would
          just open the same URL in yet another new tab. Corner-bubble mode
          keeps it: that's the only place "open full screen" is a real,
          useful action. */}
      {!isFullPage && (
        <div class="lnc-footer">
          <button type="button" class="lnc-footer-btn" title="Otwórz w nowej karcie" onClick={openInNewTab}>
            <i class="ri ri-fullscreen-line" aria-hidden="true"></i>
            Pełny ekran
          </button>
        </div>
      )}
      {pickerMode && (
        <ContactPicker
          title={pickerMode === 'add_member' ? 'Dodaj osobę' : pickerMode === 'new_group' ? 'Nowa grupa' : 'Nowy czat'}
          multi={pickerMode === 'new_group'}
          onCreateGroup={handleCreateGroup}
          contacts={(config.contacts || []).filter((c) => !existingMemberNicknames.has(c.nickname.toLowerCase()))}
          recentNicknames={recentPeerNicknames}
          onPick={handlePick}
          onClose={() => setPickerMode(null)}
        />
      )}
      {showRoomInfo && selectedRoom && !infoAsPanel && (
        <RoomInfoModal
          client={client}
          config={config}
          room={selectedRoom}
          profileUrl={peerProfileUrl}
          contacts={config.contacts}
          serverName={config.serverName}
          linkTarget={isFullPage ? '_blank' : '_top'}
          onClose={() => setShowRoomInfo(false)}
          onLeft={handleRoomLeft}
          onAddMember={() => {
            setShowRoomInfo(false);
            setPickerMode('add_member');
          }}
        />
      )}
      {showSettings && (
        <SettingsModal
          onClose={() => setShowSettings(false)}
          onResetRecovery={handleOpenReset}
          onRestoreRecovery={handleOpenRestore}
          encryption={encryption}
          onSwitchToPrivate={handleOpenPrivate}
          onSwitchToStandard={handleSwitchToStandard}
          onShowPhrase={handleShowPhrase}
          showTimestamps={showTimestamps}
          onShowTimestampsChange={handleShowTimestampsChange}
          showMessageTimes={showMessageTimes}
          onShowMessageTimesChange={handleShowMessageTimesChange}
          userId={client.getUserId()}
          profileUrl={profileUrlForUserId(client.getUserId(), config.serverName, config.contacts)}
          linkTarget={isFullPage ? '_blank' : '_top'}
          popupLayout={popupLayout}
          onPopupLayoutChange={isFullPage ? undefined : handlePopupLayoutChange}
        />
      )}
      {(recoveryPrompt === 'needs_setup' || recoveryPrompt === 'reset' || recoveryPrompt === 'private') && (
        <RecoveryKeyModal
          mode={recoveryPrompt === 'needs_setup' ? 'setup' : recoveryPrompt}
          recoveryKey={recoveryKeyToShow}
          onChoose={{ reset: handleChooseReset, private: handleChoosePrivate }[recoveryPrompt] || handleChooseSetup}
          onConfirmSetup={handleConfirmRecoverySetup}
          onSkip={recoveryPrompt === 'private' ? handleSkipRecoveryRestore : undefined}
        />
      )}
      {(recoveryPrompt === 'needs_restore' || recoveryPrompt === 'needs_restore_legacy') && (
        <RecoveryKeyModal
          mode="restore"
          legacy={recoveryPrompt === 'needs_restore_legacy'}
          onSubmitRestore={handleSubmitRecoveryRestore}
          onSkip={handleSkipRecoveryRestore}
        />
      )}
      {recoveryPrompt === 'show_phrase' && encryption?.passphrase && (
        <RecoveryKeyModal
          mode="show_phrase"
          recoveryKey={encryption.passphrase}
          onConfirmSetup={handleConfirmRecoverySetup}
        />
      )}
    </div>
  );
}
