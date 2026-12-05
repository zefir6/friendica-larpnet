// @mentions in chat messages (tracker #20). Same wire format as Element and
// the Larpnet apps: the plain body keeps "@Name", formatted_body links it to
// https://matrix.to/#/<mxid>, and m.mentions.user_ids lists who was meant
// (intentional mentions, Matrix 1.7), so clients highlight and notify it.

// "@" at the start or after whitespace, then what has been typed so far.
export const OPEN_MENTION_RE = /(^|\s)@([^\s@]{0,30})$/u;
// "@localpart" typed in full without picking a suggestion.
const TYPED_LOCALPART_RE = /(^|\s)@([a-z0-9._=\-/]+)/giu;

const MAX_SUGGESTIONS = 8;

export function fold(s) {
  return (s || '')
    .normalize('NFD')
    .replace(/\p{M}/gu, '')
    .replace(/ł/g, 'l')
    .replace(/Ł/g, 'L')
    .toLowerCase();
}

export function localpartOf(userId) {
  const i = userId.indexOf(':');
  return userId.slice(1, i < 0 ? undefined : i);
}

// Everyone in the room you could mention: joined and invited, not you.
export function mentionCandidates(room, myUserId, nameOf) {
  if (!room) {
    return [];
  }
  return room
    .getMembersWithMembership('join')
    .concat(room.getMembersWithMembership('invite'))
    .filter((m) => m.userId !== myUserId)
    .map((m) => ({ userId: m.userId, name: nameOf(m.userId), localpart: localpartOf(m.userId) }))
    .sort((a, b) => a.name.localeCompare(b.name, 'pl'));
}

// Matches the start of any word of the name, or of the Larpnet login.
export function searchMentions(candidates, query) {
  const q = fold(query);
  return candidates
    .filter((c) => !q || fold(c.localpart).startsWith(q) || fold(c.name).split(/\s+/).some((w) => w.startsWith(q)) || fold(c.name).startsWith(q))
    .slice(0, MAX_SUGGESTIONS);
}

function escapeHtml(s) {
  return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function escapeRegExp(s) {
  return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

// The mentions in a message about to be sent: names picked from the
// suggestions (still in the text) and "@login" typed by hand. Returns null
// when there are none; otherwise {formatted, userIds} for the event.
export function buildMentions(body, picked, candidates) {
  const byId = new Map((candidates || []).map((c) => [c.userId, c]));
  const byLocalpart = new Map((candidates || []).map((c) => [c.localpart.toLowerCase(), c]));
  const found = []; // {start, end, userId}
  const taken = (start, end) => found.some((f) => start < f.end && end > f.start);

  // Longest names first, so "@Ania Nowak" wins over a picked "@Ania".
  const pickedValid = (picked || []).filter((p) => byId.has(p.userId)).sort((a, b) => b.name.length - a.name.length);
  for (const p of pickedValid) {
    const re = new RegExp('(^|\\s)(@' + escapeRegExp(p.name) + ')(?=$|[\\s.,!?;:)])', 'gu');
    let m;
    while ((m = re.exec(body))) {
      const start = m.index + m[1].length;
      const end = start + m[2].length;
      if (!taken(start, end)) {
        found.push({ start, end, userId: p.userId });
      }
    }
  }
  let m;
  TYPED_LOCALPART_RE.lastIndex = 0;
  while ((m = TYPED_LOCALPART_RE.exec(body))) {
    const c = byLocalpart.get(m[2].toLowerCase());
    const start = m.index + m[1].length;
    const end = start + 1 + m[2].length;
    if (c && !taken(start, end)) {
      found.push({ start, end, userId: c.userId });
    }
  }
  if (!found.length) {
    return null;
  }
  found.sort((a, b) => a.start - b.start);
  let html = '';
  let at = 0;
  for (const f of found) {
    html += escapeHtml(body.slice(at, f.start));
    html += '<a href="https://matrix.to/#/' + escapeHtml(f.userId) + '">' + escapeHtml(body.slice(f.start, f.end)) + '</a>';
    at = f.end;
  }
  html += escapeHtml(body.slice(at));
  return { formatted: html.replace(/\n/g, '<br>'), userIds: [...new Set(found.map((f) => f.userId))] };
}

function decodeEntities(s) {
  return s
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>')
    .replace(/&quot;/g, '"')
    .replace(/&#39;/g, "'")
    .replace(/&amp;/g, '&');
}

// Mention links in a received message's formatted_body: [{userId, text}].
export function mentionLinks(content) {
  const html = content?.format === 'org.matrix.custom.html' ? content.formatted_body : null;
  if (typeof html !== 'string') {
    return [];
  }
  // A reply fallback (<mx-reply>) quotes another message; its links aren't ours.
  const own = html.replace(/<mx-reply>[\s\S]*?<\/mx-reply>/gi, '');
  const out = [];
  const re = /<a\s[^>]*href=["']https:\/\/matrix\.to\/#\/((?:@|%40)[^"'?]+)[^"']*["'][^>]*>([\s\S]*?)<\/a>/gi;
  let m;
  while ((m = re.exec(own))) {
    let userId;
    try {
      userId = decodeURIComponent(m[1]);
    } catch (e) {
      continue;
    }
    const text = decodeEntities(m[2].replace(/<[^>]*>/g, '')).trim();
    if (text) {
      out.push({ userId, text });
    }
  }
  return out;
}

// Splits the plain body into text and mention segments, following the
// formatted_body's links in order. Element writes the name without "@",
// we write it with; both are found.
export function splitMentions(body, links) {
  if (typeof body !== 'string' || !links.length) {
    return [{ text: body }];
  }
  const segments = [];
  let at = 0;
  for (const link of links) {
    const name = link.text.replace(/^@/, '');
    let i = body.indexOf('@' + name, at);
    let len = name.length + 1;
    if (i < 0) {
      i = body.indexOf(name, at);
      len = name.length;
    }
    if (i < 0) {
      continue;
    }
    if (i > at) {
      segments.push({ text: body.slice(at, i) });
    }
    segments.push({ text: body.slice(i, i + len), userId: link.userId });
    at = i + len;
  }
  if (at < body.length) {
    segments.push({ text: body.slice(at) });
  }
  return segments;
}

// Whether a received message mentions this user.
export function mentionsUser(content, userId, links) {
  const ids = content?.['m.mentions']?.user_ids;
  if (Array.isArray(ids)) {
    return ids.includes(userId);
  }
  return (links || mentionLinks(content)).some((l) => l.userId === userId);
}
