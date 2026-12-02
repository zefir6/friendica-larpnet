import { useEffect, useRef, useState } from 'preact/hooks';
import { Avatar } from './Avatar.jsx';
import { avatarUrlForNickname } from './matrix.js';

/**
 * "Nowy czat" / "Dodaj osobę" picker. `contacts` is everyone chat knows
 * (config.contacts: every published local profile, with `followed` set for
 * people the viewer follows), so with no search it's split into sections
 * instead of one long A-Z list: people from recent 1:1 conversations
 * (`recentNicknames`, newest first), then people you follow, then everyone
 * else. A search matches name or nickname and shows one flat list.
 *
 * Keyboard: arrows move the highlight, Enter picks it, Escape closes.
 *
 * `multi` ("Nowa grupa"): picking ticks people instead of opening a chat;
 * a name field and "Utwórz grupę" (2+ people) call onCreateGroup(nicknames, name).
 */
export function ContactPicker({ title = 'Nowy czat', contacts, recentNicknames = [], onPick, onClose, multi = false, onCreateGroup }) {
  const [query, setQuery] = useState('');
  const [selected, setSelected] = useState([]);
  const [groupName, setGroupName] = useState('');
  const [creating, setCreating] = useState(false);
  const [createError, setCreateError] = useState(null);
  const pick = (nickname) => {
    if (!multi) {
      onPick(nickname);
      return;
    }
    setSelected((s) => (s.includes(nickname) ? s.filter((n) => n !== nickname) : [...s, nickname]));
  };
  const create = async () => {
    setCreating(true);
    setCreateError(null);
    try {
      await onCreateGroup(selected, groupName);
    } catch (e) {
      setCreateError('Nie udało się utworzyć grupy. Spróbuj ponownie.');
      setCreating(false);
    }
  };
  const [active, setActive] = useState(0);
  const listRef = useRef(null);
  const searchRef = useRef(null);

  const q = query.trim().toLowerCase();
  const byNick = new Map(contacts.map((c) => [c.nickname.toLowerCase(), c]));
  let sections;
  if (q) {
    const hits = contacts.filter((c) => c.name.toLowerCase().includes(q) || c.nickname.toLowerCase().includes(q));
    sections = [{ label: null, items: hits }];
  } else {
    const recent = recentNicknames.map((n) => byNick.get(n)).filter(Boolean).slice(0, 5);
    const used = new Set(recent.map((c) => c.nickname));
    const followed = contacts.filter((c) => c.followed && !used.has(c.nickname));
    followed.forEach((c) => used.add(c.nickname));
    const rest = contacts.filter((c) => !used.has(c.nickname));
    sections = [
      { label: 'Ostatnie', items: recent },
      { label: 'Obserwowani', items: followed },
      { label: recent.length || followed.length ? 'Wszyscy' : null, items: rest },
    ].filter((s) => s.items.length > 0);
  }
  const flat = sections.flatMap((s) => s.items);

  // The `autoFocus` attribute only applies on page load, not to an input
  // mounted later, so focus it explicitly or keyboard use goes nowhere.
  useEffect(() => searchRef.current?.focus(), []);
  useEffect(() => setActive(0), [q]);
  useEffect(() => {
    listRef.current?.querySelector('.lnc-picker-item-active')?.scrollIntoView({ block: 'nearest' });
  }, [active]);

  const onKeyDown = (e) => {
    if (e.key === 'Escape') {
      e.preventDefault();
      onClose();
    } else if (e.key === 'ArrowDown') {
      e.preventDefault();
      setActive((i) => Math.min(i + 1, flat.length - 1));
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      setActive((i) => Math.max(i - 1, 0));
    } else if (e.key === 'Enter' && flat[active]) {
      e.preventDefault();
      pick(flat[active].nickname);
    }
  };

  let index = -1;
  return (
    <div class="lnc-picker-overlay" onClick={onClose} onKeyDown={onKeyDown}>
      <div class="lnc-picker" role="dialog" aria-label={title} onClick={(e) => e.stopPropagation()}>
        <div class="lnc-picker-header">
          <span>{title}</span>
          <button type="button" class="lnc-picker-close" aria-label="Zamknij" onClick={onClose}><i class="ri ri-close-line" aria-hidden="true"></i></button>
        </div>
        {multi && (
          <div class="lnc-picker-group">
            <input
              type="text"
              class="lnc-picker-search"
              placeholder="Nazwa grupy (opcjonalnie)"
              value={groupName}
              onInput={(e) => setGroupName(e.currentTarget.value)}
            />
            <div class="lnc-picker-group-row">
              <span class="lnc-picker-group-hint">
                {selected.length < 2
                  ? 'Zaznacz co najmniej dwie osoby.'
                  : selected.map((n) => byNick.get(n.toLowerCase())?.name || n).join(', ')}
              </span>
              <button type="button" class="lnc-new-chat-btn lnc-picker-create" disabled={selected.length < 2 || creating} onClick={create}>
                {creating ? 'Tworzenie…' : 'Utwórz grupę (' + selected.length + ')'}
              </button>
            </div>
            {createError && <div class="lnc-recovery-error">{createError}</div>}
          </div>
        )}
        <input
          type="text"
          class="lnc-picker-search"
          placeholder="Szukaj po imieniu lub nicku…"
          value={query}
          onInput={(e) => setQuery(e.currentTarget.value)}
          ref={searchRef}
        />
        <div class="lnc-picker-list" ref={listRef}>
          {flat.length === 0 && <div class="lnc-room-list-empty">Nie znaleziono</div>}
          {sections.map((s) => (
            <div key={s.label || 'all'}>
              {s.label && <div class="lnc-picker-section">{s.label}</div>}
              {s.items.map((c) => {
                index += 1;
                const i = index;
                return (
                  <button
                    key={c.nickname}
                    type="button"
                    class={'lnc-picker-item' + (i === active ? ' lnc-picker-item-active' : '')}
                    onClick={() => pick(c.nickname)}
                    onMouseEnter={() => setActive(i)}
                  >
                    <Avatar url={avatarUrlForNickname(c.nickname)} name={c.name} size={32} />
                    <span class="lnc-picker-item-text">
                      <span class="lnc-picker-item-name">{c.name}</span>
                      <span class="lnc-picker-item-nick">@{c.nickname}</span>
                    </span>
                    {multi && (
                      <i
                        class={'ri lnc-picker-check ' + (selected.includes(c.nickname) ? 'ri-checkbox-circle-fill' : 'ri-checkbox-blank-circle-line')}
                        aria-hidden="true"
                      ></i>
                    )}
                  </button>
                );
              })}
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}
