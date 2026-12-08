import { useEffect, useLayoutEffect, useRef, useState } from 'preact/hooks';
import { EmojiPicker } from './EmojiPicker.jsx';
import { replaceShortcodes, searchShortcodes } from './emojiShortcodes.js';
import { OPEN_MENTION_RE, buildMentions, searchMentions } from './mentions.js';

// A just-closed ":name:" right before the caret -- replaced live as you type.
const CLOSED_SHORTCODE_RE = /:([a-z0-9_+-]+):$/i;
// An open ":na" at the start or after whitespace -- offers suggestions.
// Requiring that boundary keeps "12:30" or "http://" from popping the list.
const OPEN_SHORTCODE_RE = /(^|\s):([a-z0-9_+-]{2,})$/i;

// Taking focus on its own only makes sense with a real keyboard: on a phone
// it would pop the on-screen keyboard over the conversation (or the emoji
// picker) the moment a room opens.
const hasFinePointer = () => window.matchMedia?.('(pointer: fine)').matches ?? true;

// Keeps the caret in the message box: on mount, whenever focusKey changes
// (another room, the corner panel reopened), when focusBlocked goes back to
// false (a modal or the lightbox closed), and after the composer's own
// buttons -- which never take focus themselves, see keepFocus below.
// focusRef.current is set to a function that focuses the box on any device:
// Reply calls it from its click, so a phone opens its keyboard too.
// mentionCandidates: the room's people for "@" suggestions (mentions.js).
export function Composer({ onSend, onSendFile, uploadLimitBytes, focusKey, focusBlocked, focusRef, mentionCandidates }) {
  const [text, setText] = useState('');
  // A file is being uploaded. Text never waits: it's sent in the background
  // (outbox.js), so the box is free for the next message at once.
  const [uploading, setUploading] = useState(false);
  const [showEmoji, setShowEmoji] = useState(false);
  const [uploadError, setUploadError] = useState('');
  // null, or {kind, items, index, start, end}: the suggestion list (kind
  // 'emoji' or 'mention') and which slice of `text` (the ":query" or
  // "@query") a pick replaces.
  const [suggest, setSuggest] = useState(null);
  const fileInputRef = useRef(null);
  const inputRef = useRef(null);
  // Caret position to restore after a re-render that changed the text
  // around it (shortcode replaced by a shorter emoji).
  const pendingCaretRef = useRef(null);
  // People picked from the "@" suggestions since the last send.
  const pickedRef = useRef([]);

  const focusInput = () => {
    if (!focusBlocked && hasFinePointer()) {
      inputRef.current?.focus();
    }
  };
  useEffect(focusInput, [focusKey, focusBlocked]);
  if (focusRef) {
    focusRef.current = () => inputRef.current?.focus();
  }

  useLayoutEffect(() => {
    if (pendingCaretRef.current != null && inputRef.current) {
      inputRef.current.setSelectionRange(pendingCaretRef.current, pendingCaretRef.current);
      pendingCaretRef.current = null;
    }
  });

  const updateSuggestions = (value, caret) => {
    const before = value.slice(0, caret);
    const mm = mentionCandidates?.length ? OPEN_MENTION_RE.exec(before) : null;
    if (mm) {
      const people = searchMentions(mentionCandidates, mm[2]);
      if (people.length) {
        setSuggest({ kind: 'mention', items: people, index: 0, start: caret - mm[2].length - 1, end: caret });
        return;
      }
    }
    const m = OPEN_SHORTCODE_RE.exec(before);
    const items = m ? searchShortcodes(m[2]) : [];
    setSuggest(items.length ? { kind: 'emoji', items, index: 0, start: caret - m[2].length - 1, end: caret } : null);
  };

  const handleInput = (e) => {
    const el = e.currentTarget;
    let value = el.value;
    let caret = el.selectionStart ?? value.length;
    const before = value.slice(0, caret);
    const m = CLOSED_SHORTCODE_RE.exec(before);
    if (m) {
      const replaced = replaceShortcodes(m[0]);
      if (replaced !== m[0]) {
        value = before.slice(0, m.index) + replaced + value.slice(caret);
        caret = m.index + replaced.length;
        pendingCaretRef.current = caret;
      }
    }
    setText(value);
    updateSuggestions(value, caret);
  };

  const acceptSuggestion = (item) => {
    let insert = item.emoji;
    if (suggest.kind === 'mention') {
      insert = '@' + item.name + ' ';
      pickedRef.current.push({ userId: item.userId, name: item.name });
    }
    const value = text.slice(0, suggest.start) + insert + text.slice(suggest.end);
    pendingCaretRef.current = suggest.start + insert.length;
    setText(value);
    setSuggest(null);
    inputRef.current?.focus();
  };

  const handleKeyDown = (e) => {
    if (!suggest) {
      if (e.key === 'Escape' && showEmoji) {
        e.preventDefault();
        setShowEmoji(false);
      }
      return;
    }
    const count = suggest.items.length;
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      e.preventDefault();
      const step = e.key === 'ArrowDown' ? 1 : -1;
      setSuggest({ ...suggest, index: (suggest.index + step + count) % count });
    } else if (e.key === 'Enter' || e.key === 'Tab') {
      // Picks the suggestion instead of sending the message.
      e.preventDefault();
      acceptSuggestion(suggest.items[suggest.index]);
    } else if (e.key === 'Escape') {
      e.preventDefault();
      setSuggest(null);
    }
  };

  const submit = (e) => {
    e.preventDefault();
    // Also covers shortcodes that never went through live replacement
    // (pasted text, or typed with the caret moved in between).
    const body = replaceShortcodes(text.trim());
    if (!body) {
      return;
    }
    onSend(body, buildMentions(body, pickedRef.current, mentionCandidates));
    pickedRef.current = [];
    setText('');
    setSuggest(null);
  };

  // At the caret, not appended: the input keeps focus (and its caret) while
  // the picker is open.
  const pickEmoji = (emoji) => {
    const el = inputRef.current;
    const start = el?.selectionStart ?? text.length;
    const end = el?.selectionEnd ?? text.length;
    setText(text.slice(0, start) + emoji + text.slice(end));
    pendingCaretRef.current = start + emoji.length;
    focusInput();
  };

  const openFilePicker = () => {
    setUploadError('');
    fileInputRef.current?.click();
  };

  const handleFileChosen = async (e) => {
    const file = e.currentTarget.files?.[0];
    e.currentTarget.value = '';
    if (!file) {
      return;
    }
    if (uploadLimitBytes != null && file.size > uploadLimitBytes) {
      setUploadError(`Plik jest za duży (limit serwera: ${Math.floor(uploadLimitBytes / 1024 / 1024)} MB)`);
      return;
    }
    setUploading(true);
    setUploadError('');
    try {
      await onSendFile(file);
    } catch (err) {
      console.error('larpnet chat: attachment send failed', err);
      setUploadError('Nie udało się wysłać pliku');
    } finally {
      setUploading(false);
      focusInput();
    }
  };

  // mousedown default is what moves focus onto a clicked button; the send
  // button then gets disabled (empty box) and focus drops to <body>.
  const keepFocus = (e) => e.preventDefault();

  return (
    <div
      class="lnc-composer-wrap"
      // Also from the emoji picker's own search box.
      onKeyDown={(e) => {
        if (e.key === 'Escape' && showEmoji && !e.defaultPrevented) {
          e.preventDefault();
          setShowEmoji(false);
          focusInput();
        }
      }}
    >
      {uploadError && <div class="lnc-composer-error">{uploadError}</div>}
      {showEmoji && (
        <EmojiPicker onPick={pickEmoji} onClose={() => setShowEmoji(false)} onMouseDown={keepFocus} />
      )}
      {suggest && (
        <div class="lnc-emoji-suggest" role="listbox">
          {suggest.items.map((item, i) => (
            <button
              type="button"
              key={item.userId || item.name}
              role="option"
              aria-selected={i === suggest.index}
              class={'lnc-emoji-suggest-item' + (i === suggest.index ? ' lnc-emoji-suggest-item-active' : '')}
              // mousedown, not click: keeps focus (and the caret) in the input.
              onMouseDown={(e) => {
                e.preventDefault();
                acceptSuggestion(item);
              }}
            >
              {suggest.kind === 'mention' ? (
                <>
                  <span>{item.name}</span>
                  <span class="lnc-mention-suggest-login">@{item.localpart}</span>
                </>
              ) : (
                <>
                  <span class="lnc-emoji-suggest-emoji">{item.emoji}</span>
                  <span>:{item.name}:</span>
                </>
              )}
            </button>
          ))}
        </div>
      )}
      <form class="lnc-composer" onSubmit={submit}>
        <button
          type="button"
          class="lnc-composer-icon-btn"
          title="Dodaj plik"
          disabled={uploading}
          onMouseDown={keepFocus}
          onClick={openFilePicker}
        >
          <i class="ri ri-attachment-line" aria-hidden="true"></i>
        </button>
        <input ref={fileInputRef} type="file" class="lnc-hidden-file-input" onChange={handleFileChosen} />
        <button
          type="button"
          class="lnc-composer-icon-btn"
          title="Emoji"
          onMouseDown={keepFocus}
          onClick={() => setShowEmoji((v) => !v)}
        >
          <i class="ri ri-emotion-line" aria-hidden="true"></i>
        </button>
        <input
          ref={inputRef}
          type="text"
          value={text}
          placeholder="Napisz wiadomość…"
          onInput={handleInput}
          onKeyDown={handleKeyDown}
          onClick={() => setShowEmoji(false)}
          onBlur={() => setSuggest(null)}
        />
        <button type="submit" class="lnc-send-btn" title="Wyślij" aria-label="Wyślij" disabled={!text.trim()} onMouseDown={keepFocus}>
          <i class="ri ri-send-plane-2-fill" aria-hidden="true"></i>
        </button>
      </form>
    </div>
  );
}
