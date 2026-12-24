import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'preact/hooks';
import { Fragment } from 'preact';
import { Composer } from './Composer.jsx';
import { resolveDisplayName, profileUrlForUserId, avatarUrlForUserId, formatMessageTime, formatFullTime, formatDayLabel, isSameDay, isDirectRoom, membershipNotice } from './matrix.js';
import { Avatar } from './Avatar.jsx';
import { getUploadLimitBytes, uploadEncryptedAttachment } from './mediaAttachments.js';
import { isChatActive, onChatActivityChange, markRoomRead, setRoomAtBottom } from './notifications.js';
import { ImageMessage, FileMessage } from './AttachmentMessage.jsx';
import { ensureFreshOutboundSession } from './sessionFreshness.js';
import { discard, isBeingSent, isNotSent, onOutboxChange, resend, sendInOrder, trackUnfinished, waitingMessages } from './outbox.js';
import { mentionCandidates, mentionLinks, mentionsUser, splitMentions } from './mentions.js';
import { splitLinks } from './links.js';
import { ReactionsSheet, MessageActionsSheet, longPressProps } from './MessageSheets.jsx';

// Quick reactions, same set and order as the apps (iOS 1.67 / Android 0.42.0).
const QUICK_REACTIONS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

// A reply's body may start with the quoted original ("> <@user> text"
// lines, then a blank line) from older clients; the quote is shown from the
// replied-to event instead, so drop it.
function stripReplyFallback(body) {
  if (typeof body !== 'string' || !body.startsWith('> ')) {
    return body;
  }
  const lines = body.split('\n');
  let i = 0;
  while (i < lines.length && lines[i].startsWith('>')) {
    i++;
  }
  return lines.slice(i).join('\n').replace(/^\n/, '');
}

function firstLine(text) {
  return (text || '').split('\n').find((l) => l.trim()) || '';
}

// Same 60-second window as the iOS/Android ChatMessageGrouping.
const GROUP_GAP_MS = 60 * 1000;
// How long after a wheel/touch/key event a scroll still counts as the user's.
const USER_INPUT_WINDOW_MS = 250;

export function Conversation({ client, roomId, contacts, serverName, linkTarget, showMessageTimes, focusToken, focusBlocked }) {
  const scrollRef = useRef(null);
  const [uploadLimit, setUploadLimit] = useState(null);
  const [lightboxUrl, setLightboxUrl] = useState(null);
  // The message the next send replies to, and the one whose reaction row is open.
  const [replyTo, setReplyTo] = useState(null);
  // Set by the Composer: focuses the message box (Reply calls it).
  const composerFocusRef = useRef(null);
  const [reactingTo, setReactingTo] = useState(null);
  // Messenger-style panels: who reacted (tap a reaction), actions (hold a message).
  const [reactionsOf, setReactionsOf] = useState(null);
  const [actionsFor, setActionsFor] = useState(null);
  // Drag & drop: a file dragged over the conversation, and a failed drop.
  const [dragging, setDragging] = useState(false);
  const [dropError, setDropError] = useState(null);
  useEffect(() => {
    setReplyTo(null);
    setReactingTo(null);
    setReactionsOf(null);
    setActionsFor(null);
    setDropError(null);
  }, [roomId]);

  // Escape: see App.jsx's handler, which gets what isn't handled here.
  useLayoutEffect(() => {
    const onEscape = (e) => {
      if (e.key !== 'Escape' || e.defaultPrevented || e.isComposing || focusBlocked || !(lightboxUrl || reactionsOf || actionsFor || reactingTo || replyTo)) {
        return;
      }
      e.preventDefault();
      if (lightboxUrl) {
        setLightboxUrl(null);
      } else if (reactionsOf) {
        setReactionsOf(null);
      } else if (actionsFor) {
        setActionsFor(null);
      } else if (reactingTo) {
        setReactingTo(null);
      } else {
        setReplyTo(null);
      }
    };
    document.addEventListener('keydown', onEscape);
    return () => document.removeEventListener('keydown', onEscape);
  }, [focusBlocked, lightboxUrl, reactionsOf, actionsFor, reactingTo, replyTo]);

  const [, setOutboxTick] = useState(0);
  useEffect(() => onOutboxChange(() => setOutboxTick((t) => t + 1)), []);

  useEffect(() => {
    getUploadLimitBytes(client).then(setUploadLimit);
  }, [client]);

  // "Stick to bottom": opening a room lands on the newest message, and new
  // messages keep it there -- but only while the user is already at (or near)
  // the bottom, so scrolling up to read history isn't yanked back down by
  // every sync-triggered re-render. The ResizeObserver covers content that
  // grows *after* render: images decrypting asynchronously, and older
  // history landing via scrollback() below.
  const pinnedRef = useRef(true);
  const pinnedRoomRef = useRef(roomId);
  const observerRef = useRef(null);
  const lastScrollTopRef = useRef(0);
  const lastUserInputRef = useRef(-Infinity);
  const pointerDownRef = useRef(false);
  const noteUserInput = () => {
    lastUserInputRef.current = performance.now();
  };
  const userIsScrolling = () => pointerDownRef.current || performance.now() - lastUserInputRef.current < USER_INPUT_WINDOW_MS;
  // A scrollbar drag's pointerup can land outside the timeline.
  useEffect(() => {
    const release = () => {
      pointerDownRef.current = false;
    };
    window.addEventListener('pointerup', release);
    window.addEventListener('pointercancel', release);
    return () => {
      window.removeEventListener('pointerup', release);
      window.removeEventListener('pointercancel', release);
    };
  }, []);
  const scrollToBottomIfPinned = () => {
    const el = scrollRef.current;
    if (el && pinnedRef.current) {
      el.scrollTop = el.scrollHeight;
      lastScrollTopRef.current = el.scrollTop;
    }
  };
  const onTimelineScroll = () => {
    const el = scrollRef.current;
    const wasPinned = pinnedRef.current;
    const nearBottom = el.scrollHeight - el.scrollTop - el.clientHeight < 80;
    // Only the user scrolling up can unpin. Neither distance nor direction is
    // enough alone: a scroll event still pending from our own
    // scrollToBottomIfPinned() can run after content changed (a decrypted image
    // re-renders only itself) but before the ResizeObserver, and content
    // shrinking also moves scrollTop up, so layout alone could look like the
    // user scrolling away and strand the room above its newest message.
    if (nearBottom) {
      pinnedRef.current = true;
    } else if (el.scrollTop < lastScrollTopRef.current && userIsScrolling()) {
      pinnedRef.current = false;
    }
    lastScrollTopRef.current = el.scrollTop;
    setRoomAtBottom(pinnedRef.current ? roomId : null);
    if (pinnedRef.current && !wasPinned) {
      markReadIfActive();
    }
  };
  // Callback ref, so the observer follows the content element across the
  // "Wczytywanie…" -> loaded transition and room switches without effect deps.
  const contentRef = useCallback((node) => {
    observerRef.current?.disconnect();
    observerRef.current = null;
    if (node && typeof ResizeObserver !== 'undefined') {
      observerRef.current = new ResizeObserver(scrollToBottomIfPinned);
      observerRef.current.observe(node);
      // The timeline itself can shrink too (window resize, a taller composer).
      observerRef.current.observe(node.parentElement);
    }
    // scrollToBottomIfPinned only reads refs, so a stale closure is fine.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useLayoutEffect(() => {
    if (pinnedRoomRef.current !== roomId) {
      pinnedRoomRef.current = roomId;
      pinnedRef.current = true;
    }
    setRoomAtBottom(pinnedRef.current ? roomId : null);
    scrollToBottomIfPinned();
  });
  useEffect(() => () => setRoomAtBottom(null), []);

  // client.getRoom()'s live timeline only holds whatever's already cached locally -- for a
  // conversation with no *recent* activity, that can be nothing at all, even once this
  // session's decryption keys are in place (confirmed live: a real conversation with history
  // on other clients showed "No messages yet" here, on an unlock-chat-history-completed
  // session, until backward pagination was requested). matrix-js-sdk never backfills this on
  // its own; a client has to explicitly call scrollback(). Bounded at 3 rounds (~90 events) as
  // a sane first-open depth, stopping early once oldState.paginationToken is null (the actual
  // start of the room's timeline). New events land via the room's own 'Room.timeline' event,
  // already wired to a re-render in App.jsx -- no local state needed here.
  useEffect(() => {
    if (!roomId) {
      return;
    }
    let cancelled = false;
    (async () => {
      let current = client.getRoom(roomId);
      for (let i = 0; i < 3 && current && !cancelled; i++) {
        if (current.oldState.paginationToken === null) {
          break;
        }
        current = await client.scrollback(current, 30).catch(() => null);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [client, roomId]);

  // Read receipt for what's on screen: only while the user is actually
  // looking (see isChatActive()) and at the bottom of the timeline, so a
  // message that arrives while scrolled up into history, or while the
  // popup is closed, stays unread. Runs after every render (App re-renders
  // on each new event) plus whenever focus/visibility changes;
  // markRoomRead() itself skips rooms that are already read.
  const markReadIfActive = () => {
    const room = roomId && client.getRoom(roomId);
    if (room && pinnedRef.current && isChatActive()) {
      markRoomRead(client, room).catch((e) => console.warn('larpnet chat: read receipt failed', e));
    }
  };
  useEffect(markReadIfActive);
  useEffect(() => onChatActivityChange(markReadIfActive), [client, roomId]);

  if (!roomId) {
    return <div class="lnc-conversation lnc-status">Wybierz rozmowę</div>;
  }

  const room = client.getRoom(roomId);
  if (!room) {
    return <div class="lnc-conversation lnc-status">Wczytywanie…</div>;
  }

  // Sender avatars only in group rooms -- in a 1:1 the header already
  // shows who it is, same as the mobile apps.
  const isGroup =
    room
      .getMembersWithMembership('join')
      .concat(room.getMembersWithMembership('invite'))
      .filter((m) => m.userId !== client.getUserId()).length > 1;

  const liveEvents = room.getLiveTimeline().getEvents();
  // Just sent: after the timeline until the SDK's echo (same id) is in it.
  const liveIds = new Set(liveEvents.map((ev) => ev.getId()));
  const timelineEvents = liveEvents.concat(waitingMessages(roomId).filter((ev) => !liveIds.has(ev.getId())));
  const senderNameOf = (userId) => resolveDisplayName(userId, contacts) || room.getMember(userId)?.name || userId;
  // Group rooms also log who was added, removed, joined or left, as centred
  // notices between the messages. A 1:1 DM doesn't (its only membership
  // events are the two people starting it), unless it has become a group.
  const showMembership = isGroup || !isDirectRoom(client, roomId);
  const notices = new Map();
  const events = timelineEvents.filter((ev) => {
    if (ev.getType() === 'm.room.message') {
      return true;
    }
    const notice = showMembership ? membershipNotice(ev, senderNameOf) : null;
    if (notice) {
      notices.set(ev, notice);
    }
    return !!notice;
  });
  const isMessage = (ev) => !!ev && !notices.has(ev);
  const eventsById = new Map(events.filter(isMessage).map((ev) => [ev.getId(), ev]));

  // Reactions (m.reaction, m.annotation) per message: key -> {count, mine, senders}
  // where `mine` is our own reaction event id, so tapping it again takes it back,
  // and `senders` who reacted, in order, for the hover list.
  const reactions = new Map();
  for (const ev of timelineEvents) {
    if (ev.getType() !== 'm.reaction' || ev.isRedacted()) {
      continue;
    }
    const rel = ev.getContent()['m.relates_to'];
    if (!rel || rel.rel_type !== 'm.annotation' || !rel.event_id || !rel.key) {
      continue;
    }
    const perEvent = reactions.get(rel.event_id) || new Map();
    const entry = perEvent.get(rel.key) || { count: 0, mine: null, senders: [] };
    entry.count += 1;
    if (!entry.senders.includes(ev.getSender())) {
      entry.senders.push(ev.getSender());
    }
    if (ev.getSender() === client.getUserId()) {
      entry.mine = ev.getId();
    }
    perEvent.set(rel.key, entry);
    reactions.set(rel.event_id, perEvent);
  }

  // "Ty, Ania i Bartek" -- who reacted, you first.
  const reactionWho = (senders) => {
    const me = client.getUserId();
    const names = [...(senders.includes(me) ? ['Ty'] : []), ...senders.filter((u) => u !== me).map(senderNameOf)];
    return names.length > 1 ? names.slice(0, -1).join(', ') + ' i ' + names[names.length - 1] : names[0] || '';
  };

  const toggleReaction = async (ev, key) => {
    setReactingTo(null);
    setActionsFor(null);
    const mine = reactions.get(ev.getId())?.get(key)?.mine;
    try {
      if (mine) {
        await client.redactEvent(roomId, mine);
      } else {
        await ensureFreshOutboundSession(client, roomId);
        await client.sendEvent(roomId, 'm.reaction', { 'm.relates_to': { rel_type: 'm.annotation', event_id: ev.getId(), key } });
      }
    } catch (e) {
      console.warn('larpnet chat: reaction failed', e);
    }
  };

  // mention: null or {formatted, userIds} from mentions.js buildMentions().
  // m.mentions is always sent (intentional mentions): the people named, plus
  // the author of the message replied to, as Element and the apps do.
  const send = (body, mention) => {
    const content = { msgtype: 'm.text', body };
    if (mention?.formatted) {
      content.format = 'org.matrix.custom.html';
      content.formatted_body = mention.formatted;
    }
    const userIds = new Set(mention?.userIds || []);
    if (replyTo) {
      const target = replyTo;
      setReplyTo(null);
      content['m.relates_to'] = { 'm.in_reply_to': { event_id: target.getId() } };
      if (target.getSender() !== client.getUserId()) {
        userIds.add(target.getSender());
      }
    }
    content['m.mentions'] = { user_ids: [...userIds] };
    // Your own message is what you want to see, also when scrolled up.
    pinnedRef.current = true;
    // A failure shows on the message itself.
    sendInOrder(client, roomId, content).catch((e) => console.error('larpnet chat: send failed', e));
  };

  // Web addresses in a piece of plain text, as links (always a new tab).
  const renderLinks = (text, key) =>
    splitLinks(text).map((part, j) =>
      part.href ? (
        <a key={key + '-' + j} class="lnc-link" href={part.href} target="_blank" rel="noopener noreferrer">
          {part.text}
        </a>
      ) : (
        part.text
      ),
    );

  // Plain text with mentions shown as highlighted links to the person's profile, and web
  // addresses as links.
  const renderText = (content, links) =>
    splitMentions(stripReplyFallback(content.body), links).map((seg, i) => {
      if (!seg.userId) {
        return renderLinks(seg.text, i);
      }
      const cls = 'lnc-mention' + (seg.userId === client.getUserId() ? ' lnc-mention-me' : '');
      const url = profileUrlForUserId(seg.userId, serverName, contacts);
      return url ? (
        <a key={i} class={cls} href={url} target={linkTarget} rel="noopener" title={'Profil: ' + senderNameOf(seg.userId)}>
          {seg.text}
        </a>
      ) : (
        <span key={i} class={cls}>{seg.text}</span>
      );
    });

  const previewOf = (ev) => {
    const c = ev.getContent();
    if (ev.isDecryptionFailure?.()) {
      return 'Nie można odszyfrować wiadomości';
    }
    if (c.msgtype === 'm.image') {
      return '📷 Zdjęcie';
    }
    if (c.msgtype === 'm.file') {
      return '📎 ' + (c.body || 'Plik');
    }
    return firstLine(stripReplyFallback(c.body));
  };

  // Attachments are always sent via the room's normal E2EE megolm session --
  // uploadEncryptedAttachment() encrypts client-side before upload, so the
  // server (and its media store) only ever sees ciphertext, same guarantee
  // as message text in an encrypted room.
  const sendFile = async (file) => {
    const encryptedFile = await trackUnfinished(uploadEncryptedAttachment(client, file));
    const isImage = file.type.startsWith('image/');
    const content = {
      msgtype: isImage ? 'm.image' : 'm.file',
      body: file.name,
      file: encryptedFile,
      info: { mimetype: file.type || 'application/octet-stream', size: file.size },
    };
    await sendInOrder(client, roomId, content);
  };

  // Drag & drop: pictures (and other files) dropped on the conversation are
  // sent like the composer's attach button, checked against the upload limit.
  const hasFiles = (e) => Array.from(e.dataTransfer?.types || []).includes('Files');
  const onDragOver = (e) => {
    if (!hasFiles(e)) {
      return;
    }
    e.preventDefault();
    e.dataTransfer.dropEffect = 'copy';
    setDragging(true);
  };
  const onDragLeave = (e) => {
    if (!e.currentTarget.contains(e.relatedTarget)) {
      setDragging(false);
    }
  };
  const onDrop = async (e) => {
    if (!hasFiles(e)) {
      return;
    }
    e.preventDefault();
    setDragging(false);
    setDropError(null);
    for (const file of Array.from(e.dataTransfer.files)) {
      if (uploadLimit && file.size > uploadLimit) {
        setDropError('Plik „' + file.name + '” jest za duży.');
        continue;
      }
      try {
        await sendFile(file);
      } catch (e2) {
        setDropError('Nie udało się wysłać „' + file.name + '”.');
      }
    }
  };

  return (
    <div class="lnc-conversation" onDragOver={onDragOver} onDragLeave={onDragLeave} onDrop={onDrop}>
      {dragging && (
        <div class="lnc-drop-overlay">
          <i class="ri ri-image-add-line" aria-hidden="true"></i>
          <span>Upuść, aby wysłać</span>
        </div>
      )}
      <div
        class="lnc-timeline"
        ref={scrollRef}
        onScroll={onTimelineScroll}
        onWheel={noteUserInput}
        onTouchMove={noteUserInput}
        onKeyDown={noteUserInput}
        onPointerDown={() => {
          pointerDownRef.current = true;
        }}
      >
        <div ref={contentRef}>
          {events.map((ev, i) => {
            const mine = ev.getSender() === client.getUserId();
            // Consecutive messages from one sender (within GROUP_GAP_MS, same
            // day) form a run: the name shows once above the first, the
            // bubbles sit closer together and their inner corners tighten.
            const prev = events[i - 1];
            const next = events[i + 1];
            const newDay = !prev || !isSameDay(prev.getTs(), ev.getTs());
            if (notices.has(ev)) {
              return (
                <Fragment key={ev.getId()}>
                  {newDay && (
                    <div class="lnc-day-separator">
                      <span>{formatDayLabel(ev.getTs())}</span>
                    </div>
                  )}
                  <div class="lnc-membership-notice" title={formatFullTime(ev.getTs())}>
                    {notices.get(ev)}
                  </div>
                </Fragment>
              );
            }
            // A membership notice in between ends the run.
            const continued = !newDay && isMessage(prev) && prev.getSender() === ev.getSender() && ev.getTs() - prev.getTs() < GROUP_GAP_MS;
            const continues =
              isMessage(next) && next.getSender() === ev.getSender() && next.getTs() - ev.getTs() < GROUP_GAP_MS && isSameDay(next.getTs(), ev.getTs());
            const failed = ev.isDecryptionFailure?.();
            const content = ev.getContent();
            const senderName = senderNameOf(ev.getSender());
            const links = mentionLinks(content);
            const mentionsMe = !mine && !failed && mentionsUser(content, client.getUserId(), links);
            const replyId = content['m.relates_to']?.['m.in_reply_to']?.event_id;
            const replied = replyId ? eventsById.get(replyId) : null;
            const eventReactions = reactions.get(ev.getId());
            const profileUrl = profileUrlForUserId(ev.getSender(), serverName, contacts);
            const avatar = isGroup && <Avatar url={avatarUrlForUserId(ev.getSender(), serverName, contacts)} name={senderName} size={22} />;
            return (
              <Fragment key={ev.getId()}>
                {newDay && (
                  <div class="lnc-day-separator">
                    <span>{formatDayLabel(ev.getTs())}</span>
                  </div>
                )}
                <div
                  class={
                    'lnc-message' +
                    (mine ? ' lnc-message-mine' : '') +
                    (!mine && isGroup ? ' lnc-message-in-group' : '') +
                    (continued ? ' lnc-message-continued' : '') +
                    (continues ? ' lnc-message-continues' : '') +
                    (mentionsMe ? ' lnc-message-mentions-me' : '') +
                    (isBeingSent(ev) ? ' lnc-message-sending' : '')
                  }
                >
                  {/* Names only in groups: in a 1:1 the header already says
                      who it is (and links to their profile). */}
                  {!mine && !continued && isGroup && (
                    <div class="lnc-message-sender">
                      {profileUrl ? (
                        <a class="lnc-profile-link" href={profileUrl} target={linkTarget} rel="noopener" title={'Profil: ' + senderName}>
                          {avatar}
                          <span>{senderName}</span>
                        </a>
                      ) : (
                        <>
                          {avatar}
                          <span>{senderName}</span>
                        </>
                      )}
                    </div>
                  )}
                  <div class="lnc-message-line">
                    {!failed && ev.getId() && !ev.getId().startsWith('~') && (
                      <div class="lnc-message-actions">
                        <button type="button" class="lnc-icon-btn" title="Zareaguj" aria-label="Zareaguj" onClick={() => setReactingTo(reactingTo === ev.getId() ? null : ev.getId())}>
                          <i class="ri ri-emotion-line" aria-hidden="true"></i>
                        </button>
                        <button type="button" class="lnc-icon-btn" title="Odpowiedz" aria-label="Odpowiedz" onClick={() => {
                            setReplyTo(ev);
                            // In the click itself, so a phone opens its keyboard.
                            composerFocusRef.current?.();
                          }}>
                          <i class="ri ri-reply-line" aria-hidden="true"></i>
                        </button>
                        {reactingTo === ev.getId() && (
                          <div class="lnc-reaction-picker">
                            {QUICK_REACTIONS.map((key) => (
                              <button key={key} type="button" onClick={() => toggleReaction(ev, key)}>{key}</button>
                            ))}
                          </div>
                        )}
                      </div>
                    )}
                    <div
                      class="lnc-message-body"
                      title={formatFullTime(ev.getTs())}
                      {...(!failed && ev.getId() && !ev.getId().startsWith('~') ? longPressProps(() => setActionsFor(ev.getId())) : {})}
                    >
                      {replyId && (
                        <div class="lnc-reply-quote">
                          <span class="lnc-reply-quote-name">{replied ? senderNameOf(replied.getSender()) : 'Odpowiedź'}</span>
                          <span class="lnc-reply-quote-text">{replied ? previewOf(replied) : '…'}</span>
                        </div>
                      )}
                      {failed ? (
                        <em>Nie można odszyfrować wiadomości</em>
                      ) : content.msgtype === 'm.image' && content.file ? (
                        <ImageMessage client={client} content={content} onOpenLightbox={setLightboxUrl} />
                      ) : content.msgtype === 'm.file' && content.file ? (
                        <FileMessage client={client} content={content} />
                      ) : (
                        renderText(content, links)
                      )}
                    </div>
                    {showMessageTimes && <span class="lnc-message-time">{formatMessageTime(ev.getTs())}</span>}
                  </div>
                  {isNotSent(ev) && (
                    <div class="lnc-message-not-sent" role="alert">
                      <i class="ri ri-error-warning-line" aria-hidden="true"></i> Nie wysłano
                      <button type="button" onClick={() => resend(client, roomId, ev).catch((e) => console.error('larpnet chat: resend failed', e))}>
                        Ponów
                      </button>
                      <button type="button" onClick={() => discard(client, ev)}>Usuń</button>
                    </div>
                  )}
                  {eventReactions && eventReactions.size > 0 && (
                    <div class="lnc-reactions">
                      {Array.from(eventReactions.entries()).map(([key, r]) => (
                        <button
                          key={key}
                          type="button"
                          class={'lnc-reaction' + (r.mine ? ' lnc-reaction-mine' : '')}
                          onClick={() => setReactionsOf(ev.getId())}
                          aria-haspopup="dialog"
                          aria-label={key + ': ' + reactionWho(r.senders) + '. Pokaż, kto zareagował'}
                        >
                          {key}
                          {r.count > 1 && <span class="lnc-reaction-count">{r.count}</span>}
                          <span class="lnc-reaction-who" aria-hidden="true">
                            <span class="lnc-reaction-who-key">{key}</span>
                            {reactionWho(r.senders)}
                          </span>
                        </button>
                      ))}
                    </div>
                  )}
                </div>
              </Fragment>
            );
          })}
        </div>
      </div>
      {(() => {
        const ev = reactionsOf && events.find((e) => e.getId() === reactionsOf);
        const r = ev && reactions.get(ev.getId());
        if (!r || r.size === 0) {
          return null;
        }
        return (
          <ReactionsSheet
            reactions={r}
            me={client.getUserId()}
            nameOf={senderNameOf}
            avatarOf={(u) => avatarUrlForUserId(u, serverName, contacts)}
            onRemove={(key) => {
              // The last of your reactions gone and nobody else's left: nothing to show.
              if (r.size === 1 && r.get(key)?.senders.length === 1) {
                setReactionsOf(null);
              }
              toggleReaction(ev, key);
            }}
            onClose={() => setReactionsOf(null)}
          />
        );
      })()}
      {(() => {
        const ev = actionsFor && events.find((e) => e.getId() === actionsFor);
        if (!ev) {
          return null;
        }
        const content = ev.getContent();
        const text = content.msgtype === 'm.text' || content.msgtype === 'm.notice' || content.msgtype === 'm.emote' ? stripReplyFallback(content.body || '') : '';
        const mineKeys = new Set(Array.from(reactions.get(ev.getId())?.entries() || []).filter(([, x]) => x.mine).map(([k]) => k));
        return (
          <MessageActionsSheet
            quick={QUICK_REACTIONS}
            mineKeys={mineKeys}
            mine={ev.getSender() === client.getUserId()}
            preview={<div class="lnc-message-body">{text || previewOf(ev)}</div>}
            onReact={(key) => toggleReaction(ev, key)}
            onReply={() => {
              setActionsFor(null);
              setReplyTo(ev);
              composerFocusRef.current?.();
            }}
            onCopy={text ? () => {
              navigator.clipboard?.writeText(text).catch(() => {});
              setActionsFor(null);
            } : null}
            onClose={() => setActionsFor(null)}
          />
        );
      })()}
      {lightboxUrl && (
        <div class="lnc-lightbox" onClick={() => setLightboxUrl(null)}>
          <img src={lightboxUrl} alt="" />
        </div>
      )}
      {dropError && <div class="lnc-composer-error">{dropError}</div>}
      {replyTo && (
        <div class="lnc-reply-bar">
          <div class="lnc-reply-bar-text">
            <span class="lnc-reply-quote-name">
              {replyTo.getSender() === client.getUserId() ? 'Odpowiadasz sobie' : 'Odpowiadasz: ' + senderNameOf(replyTo.getSender())}
            </span>
            <span class="lnc-reply-quote-text">{previewOf(replyTo)}</span>
          </div>
          <button type="button" class="lnc-icon-btn" aria-label="Anuluj odpowiedź" title="Anuluj odpowiedź" onClick={() => setReplyTo(null)}>
            <i class="ri ri-close-line" aria-hidden="true"></i>
          </button>
        </div>
      )}
      <Composer
        onSend={send}
        onSendFile={sendFile}
        uploadLimitBytes={uploadLimit}
        focusKey={roomId + ':' + focusToken}
        focusBlocked={focusBlocked || !!lightboxUrl}
        focusRef={composerFocusRef}
        mentionCandidates={mentionCandidates(room, client.getUserId(), senderNameOf)}
      />
    </div>
  );
}
