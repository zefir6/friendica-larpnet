// Web addresses in plain message text, so they can be shown as links:
// http(s)://... and www.... Punctuation that ends a sentence (".", ",", "!",
// quotes, a closing bracket without its opening one) is left out of the link.
const URL_RE = /\b(?:https?:\/\/|www\.)[^\s<>"]+/gi;
const TRAILING = /[.,;:!?'"»”’…*_~]$/;

function trimUrl(url) {
  const count = (s, c) => s.split(c).length - 1;
  for (;;) {
    if (TRAILING.test(url)) {
      url = url.slice(0, -1);
      continue;
    }
    const pair = [['(', ')'], ['[', ']'], ['{', '}']].find(([open, close]) => url.endsWith(close) && count(url, open) < count(url, close));
    if (pair) {
      url = url.slice(0, -1);
      continue;
    }
    return url;
  }
}

// [{text}, {text, href}, ...]; href only ever http(s).
export function splitLinks(text) {
  if (typeof text !== 'string' || text === '') {
    return [{ text }];
  }
  const segments = [];
  let at = 0;
  for (const m of text.matchAll(URL_RE)) {
    if (m.index < at) {
      continue;
    }
    const url = trimUrl(m[0]);
    if (!/^(?:https?:\/\/|www\.)[^./]+\.?\S*$/i.test(url) || /^(?:https?:\/\/|www\.)$/i.test(url)) {
      continue;
    }
    if (m.index > at) {
      segments.push({ text: text.slice(at, m.index) });
    }
    segments.push({ text: url, href: /^www\./i.test(url) ? 'https://' + url : url });
    at = m.index + url.length;
  }
  if (at < text.length) {
    segments.push({ text: text.slice(at) });
  }
  return segments.length ? segments : [{ text }];
}
