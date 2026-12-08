<?php

/**
 * Name: LARPnet Matrix Chat
 * Description: Login bridge AND same-origin host for larpnet's own minimal Matrix
 *   web client (client/, Preact + matrix-js-sdk -- see CLAUDE.md). Mints a
 *   60-second HS256 JWT per user that the client trades at Synapse's standard
 *   /login (type org.matrix.login.jwt) for a normal Matrix access token, so no
 *   second password exists. GET /larpnet_matrix serves the client's HTML shell
 *   for a logged-in web user, with a fresh JWT injected inline; GET
 *   /larpnet_matrix/<asset path> serves the client's own built JS/CSS/wasm
 *   (client/dist/, same-origin, no separate chat subdomain). POST
 *   /larpnet_matrix returns the identity + JWT as JSON to an OAuth2-authenticated
 *   native app. Inert unless the LARPNET_MATRIX_* environment variables are set.
 *
 *   GET /larpnet_matrix?dm=<nickname> deep-links straight into a DM with that
 *   other local user (src/Model/Profile.php's "Chat" link on a profile page
 *   builds this) -- the target's localpart is injected into the client's config
 *   and it resolves/creates the DM room itself on load.
 *
 *   GET /larpnet_matrix?full=1 (set by the client's own "Pełny ekran"
 *   button) renders the same client wrapped in the current theme's normal
 *   page chrome (nav bar included) instead of the bare standalone document
 *   the corner-bubble iframe gets -- see larpnet_matrix_content().
 *
 *   On each (throttled) page load, also pushes the user's larpnet display
 *   name + avatar to their Matrix profile via a server-side login against
 *   LARPNET_MATRIX_INTERNAL_URL -- see larpnet_matrix_sync_profile(). The
 *   active ?dm= target gets the same treatment (larpnet_matrix_content()),
 *   and a 'cron' hook (larpnet_matrix_cron()) eventually syncs everyone
 *   else too, so nobody shows up as a raw @localpart:server mxid to other
 *   users just for never having opened chat themselves.
 *
 *   Does NOT implement any device-verification UI -- see CLAUDE.md "Why
 *   there's no device verification UI". A single device can encrypt/decrypt
 *   without cross-signing; that's only needed for cross-device trust, which
 *   this client doesn't model. An earlier version of the previous
 *   (Element-embedding) design tried silently bootstrapping cross-signing
 *   with a separately-versioned matrix-js-sdk and broke Element's own session
 *   restore instead -- moot now that this addon owns the whole client.
 *
 *   POST /larpnet_matrix/encryption + the `encryption` field of POST
 *   /larpnet_matrix implement the standard/private chat encryption modes:
 *   by default this server holds each user's recovery passphrase so clients
 *   unlock history silently; users can opt into private mode from chat
 *   settings. See CLAUDE.md "Encryption modes".
 *
 *   POST /larpnet_matrix/mute (per-room mute, timed or permanent) and GET
 *   /larpnet_matrix/unread (badge count for the web chat bubble) -- see
 *   CLAUDE.md "Chat notifications, unread counts, mute".
 *
 *   POST /larpnet_matrix/push implements the Matrix Push Gateway API
 *   (https://spec.matrix.org/latest/push-gateway-api/) for the native
 *   iOS/Android clients -- Synapse calls this directly (not a browser
 *   session, no OAuth) whenever a pusher's room has a new event. See
 *   larpnet_matrix_push_notify() for the full contract and CLAUDE.md for
 *   why this is a small custom endpoint here rather than a separately
 *   deployed Sygnal instance.
 * Version: 2.2
 * Author: larpnet admin
 */

use Friendica\BaseModule;
use Friendica\Core\Hook;
use Friendica\Database\Database;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\Photo;
use Friendica\Model\User;
use Friendica\Module\BaseApi;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Strings;

require_once __DIR__ . '/keyshare.php';

function larpnet_matrix_install()
{
	Hook::register('app_menu', __FILE__, 'larpnet_matrix_app_menu');
	Hook::register('cron', __FILE__, 'larpnet_matrix_cron');
	Hook::register('addon_settings', __FILE__, 'larpnet_matrix_addon_settings');
	Hook::register('contact_photo_menu', __FILE__, 'larpnet_matrix_contact_photo_menu');
	Hook::register('item_photo_menu', __FILE__, 'larpnet_matrix_item_photo_menu');
	DI::logger()->info('installed addon larpnet_matrix');
}

/**
 * Hooks added after this addon was first enabled. Friendica only re-runs
 * larpnet_matrix_install() on a daily cron reload or an admin clicking
 * "Reload addons" (see root CLAUDE.md, src/Module/BaseProfile.php's entry)
 * -- and the test stack has no cron at all -- so a plain redeploy would
 * never pick them up. Called from larpnet_matrix_app_menu() (every page);
 * the config check keeps it at zero DB queries once done.
 */
const LARPNET_MATRIX_HOOKS_VERSION = 3;

function larpnet_matrix_ensure_hooks(): void
{
	if ((int) DI::config()->get('larpnet_matrix', 'hooks_version') >= LARPNET_MATRIX_HOOKS_VERSION) {
		return;
	}
	Hook::register('addon_settings', __FILE__, 'larpnet_matrix_addon_settings');
	Hook::register('contact_photo_menu', __FILE__, 'larpnet_matrix_contact_photo_menu');
	Hook::register('item_photo_menu', __FILE__, 'larpnet_matrix_item_photo_menu');
	DI::config()->set('larpnet_matrix', 'hooks_version', LARPNET_MATRIX_HOOKS_VERSION);
}

/**
 * Nickname of the local user whose profile URL this is, or null for anyone
 * else (remote contacts included, even when their nick matches a local one).
 * Compared with the user's own self-contact URL rather than this site's base
 * URL, which differs from it on a copied database (test has prod's URLs).
 * Cached per request: post menus ask once per post.
 */
function larpnet_matrix_local_nickname_for_url(string $url): ?string
{
	static $cache = [];
	if (array_key_exists($url, $cache)) {
		return $cache[$url];
	}
	$nick = null;
	if (preg_match('#/profile/([^/?\#]+)/?$#', $url, $m)) {
		$user = User::getByNickname(urldecode($m[1]), ['uid', 'nickname']);
		$self = $user ? Contact::selectFirst(['url'], ['uid' => $user['uid'], 'self' => true]) : null;
		if ($self && Strings::compareLink((string) $self['url'], $url)) {
			$nick = $user['nickname'];
		}
	}
	return $cache[$url] = $nick;
}

/**
 * "Czat" instead of the legacy private message ("Wiadomość") in a contact's
 * menu (hovercards, contact lists) for local users: new conversations go to
 * chat (Friendica DMs are being retired). Remote contacts keep "Message",
 * chat can't reach them. Entry: [label, link, new tab, nickname]; the
 * larpnet hovercard.tpl opens it in the corner chat via openMatrixChat().
 */
function larpnet_matrix_contact_photo_menu(array &$data): void
{
	$contact = $data['contact'] ?? [];
	if (!is_array($data['menu'] ?? null) || !empty($contact['self']) || !DI::userSession()->getLocalUserId()) {
		return;
	}
	$nick = larpnet_matrix_local_nickname_for_url((string) ($contact['url'] ?? ''));
	$link = $nick ? larpnet_matrix_chat_link_for_nickname($nick) : null;
	if (!$link || $nick === DI::userSession()->getLocalUserNickname()) {
		return;
	}
	$chat = [DI::l10n()->t('Chat'), $link, false, $nick];
	$menu = [];
	foreach ($data['menu'] as $key => $entry) {
		if ($key === 'pm') {
			$menu['chat'] = $chat;
		} elseif ($key !== 'chat') {
			$menu[$key] = $entry;
		}
	}
	$menu['chat'] = $menu['chat'] ?? $chat;
	$data['menu'] = $menu;
}

/**
 * Same for the menu on a post's or comment's author (label => link). A
 * "javascript:" value becomes the entry's onclick (Content\Item::photoMenu()).
 */
function larpnet_matrix_item_photo_menu(array &$data): void
{
	$item = $data['item'] ?? [];
	if (!is_array($data['menu'] ?? null) || !DI::userSession()->getLocalUserId()) {
		return;
	}
	$nick = larpnet_matrix_local_nickname_for_url((string) ($item['author-link'] ?? ''));
	$link = $nick ? larpnet_matrix_chat_link_for_nickname($nick) : null;
	if (!$link || $nick === DI::userSession()->getLocalUserNickname()) {
		return;
	}
	// Nicknames are Matrix localparts here ([a-z0-9._=-]), safe inside the attribute.
	$open    = "javascript:if (window.openMatrixChat) { openMatrixChat('" . $nick . "'); } else { location.href = '" . $link . "'; }";
	$message = DI::l10n()->t('Message');
	$label   = DI::l10n()->t('Chat');
	$menu    = [];
	foreach ($data['menu'] as $key => $value) {
		if ($key === $message) {
			$menu[$label] = $open;
		} else {
			$menu[$key] = $value;
		}
	}
	if (!isset($menu[$label])) {
		// Not a contact of the viewer, so there was no "Message": put it after "View Profile".
		$menu = [];
		foreach ($data['menu'] as $key => $value) {
			$menu[$key] = $value;
			if ($key === DI::l10n()->t('View Profile')) {
				$menu[$label] = $open;
			}
		}
		$menu[$label] = $menu[$label] ?? $open;
	}
	$data['menu'] = $menu;
}

/**
 * Read-only "Czat" panel in /settings/addons: the user's own Matrix address
 * (copyable, for adding them from another Matrix client) and, when escrow
 * is configured, the current encryption mode. Switching modes needs a
 * client that is logged into Matrix (it has to rotate secret storage
 * itself, see CLAUDE.md "Encryption modes"), so this only explains the
 * current mode and links to the chat's own settings.
 */
function larpnet_matrix_addon_settings(array &$data)
{
	$uid      = DI::userSession()->getLocalUserId();
	$settings = larpnet_matrix_settings();
	if (!$uid || !$settings) {
		return;
	}

	$html = '';
	$user = User::getById((int) $uid, ['nickname']);
	$sub  = larpnet_matrix_localpart($user['nickname'] ?? '');
	if ($sub) {
		$mxid  = htmlspecialchars('@' . $sub . ':' . $settings['server']);
		$html .= '<p><strong>Twój adres Matrix</strong></p>'
			. '<div class="input-group" style="max-width: 420px">'
			. '<input type="text" class="form-control" readonly value="' . $mxid . '" onfocus="this.select()">'
			. '<span class="input-group-btn"><button type="button" class="btn btn-default" '
			. 'onclick="var b=this;navigator.clipboard.writeText(this.closest(\'.input-group\').querySelector(\'input\').value).then(function(){b.textContent=\'Skopiowano\';setTimeout(function(){b.textContent=\'Kopiuj\'},1500)})">Kopiuj</button></span>'
			. '</div>'
			. '<p class="help-block">Pod tym adresem można Cię znaleźć z innych aplikacji Matrix.</p>';
	}

	$mode = larpnet_matrix_escrow_key() ? larpnet_matrix_escrow_get((int) $uid)['mode'] : LARPNET_MATRIX_MODE_UNAVAILABLE;
	if ($mode !== LARPNET_MATRIX_MODE_UNAVAILABLE) {
		$private = $mode === LARPNET_MATRIX_MODE_PRIVATE;
		$html   .= '<p><strong>Szyfrowanie: ' . ($private ? 'Prywatne' : 'Standardowe') . '</strong></p>'
			. ($private
				? '<p class="help-block">Tylko Ty znasz klucz odzyskiwania czatu. Administratorzy Larpnetu nie mają dostępu do Twoich wiadomości, ale na każdym nowym urządzeniu musisz wpisać swój klucz, a jego utrata oznacza utratę historii czatu.</p>'
				: '<p class="help-block">Larpnet przechowuje klucz odzyskiwania czatu za Ciebie, więc historia wiadomości działa automatycznie na każdym urządzeniu. Administratorzy serwera mogą technicznie uzyskać do niej dostęp. Jeśli chcesz tego uniknąć, włącz tryb prywatny.</p>')
			. '<p><a class="btn btn-default" href="larpnet_matrix?full=1">Zmień w ustawieniach czatu (⚙)</a></p>';
	}

	if ($html === '') {
		return;
	}

	$data = [
		'addon' => 'larpnet_matrix',
		'title' => 'Czat',
		'html'  => $html,
		// Read-only panel: an empty string (not absent -- Settings\Addons
		// falls back to a generic "Save Settings" button on null) hides it.
		'submit' => '',
	];
}

/**
 * Periodic bulk sync of every local user's Matrix displayname/avatar --
 * covers users who show up in a group room or get picked via the client's
 * own "+ Nowy czat" picker without ever having opened chat themselves
 * (larpnet_matrix_content()'s per-request sync only ever covers the
 * viewer and, since larpnet_matrix_dm_localpart() support was added, the
 * active ?dm= target -- this cron hook is what eventually catches
 * everyone else). Only fires where a worker daemon actually runs cron
 * jobs -- the test stack deliberately has none, see CLAUDE.md's
 * "Test/staging environment" isolation design, so this is inert there by
 * construction, not a bug.
 *
 * Capped at 20 syncs per tick, not "all users every tick": the existing
 * per-user hourly throttle in larpnet_matrix_sync_profile() means this is
 * a fast no-op for anyone already synced, but a large *unsynced* backlog
 * (e.g. right after this feature ships) would otherwise mean one cron
 * tick doing dozens of serial HTTP round-trips to Synapse. Capping spreads
 * that backlog over several ticks instead.
 */
function larpnet_matrix_cron(): void
{
	$settings = larpnet_matrix_settings();
	if (!$settings || !($settings['internal_url'] ?? null)) {
		return;
	}

	// Lift expired timed mutes (see larpnet_matrix_set_mute()). Only users
	// who have one carry the pconfig key, so this is one query otherwise.
	$muted = DBA::select('pconfig', ['uid'], ['cat' => 'larpnet_matrix', 'k' => 'mute_expiries']);
	while ($row = DBA::fetch($muted)) {
		larpnet_matrix_expire_mutes((int) $row['uid'], $settings);
	}
	DBA::close($muted);

	$synced = 0;
	foreach (User::getList(0, 1000, 'active', 'name') as $user) {
		if ($synced >= 20) {
			break;
		}
		$uid = (int) $user['uid'];
		if (time() - DI::pConfig()->get($uid, 'larpnet_matrix', 'synced_at', 0) < 3600) {
			continue;
		}
		$identity = larpnet_matrix_identity($uid, $settings);
		if (!$identity) {
			continue;
		}
		larpnet_matrix_sync_profile($uid, $identity, $settings);
		$synced++;
	}

	// Web pushers for everyone, not just users who opened chat since this
	// shipped: someone with browser notifications on should hear about a
	// first message even if they've never opened chat. Same cap as above.
	$registered = 0;
	foreach (User::getList(0, 1000, 'active', 'name') as $user) {
		if ($registered >= 20) {
			break;
		}
		$uid = (int) $user['uid'];
		if (time() - (int) DI::pConfig()->get($uid, 'larpnet_matrix', 'web_pusher_at', 0) < 86400) {
			continue;
		}
		larpnet_matrix_ensure_web_pusher($uid, $settings);
		$registered++;
	}

	// Late joiners: copy room keys into members' backups (keyshare.php).
	// Throttled: it reads every standard-mode user's backup version.
	if (time() - (int) DI::keyValue()->get('lnm_ks_at') >= 300) {
		DI::keyValue()->set('lnm_ks_at', time());
		try {
			larpnet_matrix_keyshare_cron($settings);
		} catch (\Throwable $e) {
			DI::logger()->error('larpnet_matrix: keyshare failed', ['exception' => $e]);
		}
	}
}

function larpnet_matrix_module() {}

function larpnet_matrix_app_menu(array &$data)
{
	larpnet_matrix_ensure_hooks();
	if (larpnet_matrix_settings()) {
		$data['app_menu'][] = '<a href="larpnet_matrix">' . DI::l10n()->t('Chat') . '</a>';
	}
}

/**
 * Deployment settings from the environment (per stack — test never shares
 * prod's secret, which is why this is not a DB config row: the test DB is a
 * copy of prod's). Null = not configured = feature off.
 *
 * 'internal_url', unlike the others, is optional: profile sync
 * (larpnet_matrix_sync_profile()) is skipped without it, everything else
 * still works. It's deliberately NOT the same value as 'url' -- friendica's
 * container has no general internet egress (see CLAUDE.md's Test/staging
 * environment isolation design), so it can't reach the public
 * chat-test.larpnet.pl the browser uses. It reaches Synapse directly
 * instead, over the internal network they both sit on.
 */
function larpnet_matrix_settings(): ?array
{
	$secret = getenv('LARPNET_MATRIX_JWT_SECRET');
	$server = getenv('LARPNET_MATRIX_SERVER_NAME');
	$url    = getenv('LARPNET_MATRIX_HOMESERVER_URL');
	if (!$secret || !$server || !$url) {
		return null;
	}
	$internal = rtrim((string) getenv('LARPNET_MATRIX_INTERNAL_URL'), '/') ?: null;
	if ($internal) {
		larpnet_matrix_allow_internal_host($internal);
	}
	return [
		'secret'       => $secret,
		'server'       => $server,
		'url'          => rtrim($url, '/'),
		'internal_url' => $internal,
	];
}

/**
 * Friendica's own SSRF protection (system.block_private_addresses,
 * defaulting to true -- see src/Util/Network.php's isPrivateTarget(),
 * checked by every DI::httpClient() call) blocks ANY outbound request to a
 * private/non-public address -- which LARPNET_MATRIX_INTERNAL_URL
 * necessarily is, since it's an internal Docker-network address. Every
 * larpnet_matrix_sync_profile() call was silently hitting this wall the
 * whole time (confirmed live: "profile sync login failed" with return
 * code "0" -- a blocked request, not a real HTTP response -- once logging
 * was actually turned on to see it at all; see git history for that whole
 * investigation).
 *
 * Fixed via Friendica's own documented escape hatch,
 * system.allowed_internal_hosts, adding just this one host rather than
 * disabling the protection wholesale. Deriving the host from the env var
 * itself (not hardcoding "synapse-test" or any other deployment's
 * hostname) means this works unmodified on any deployment.
 *
 * Called from larpnet_matrix_settings() (every request that uses this
 * addon at all) rather than only larpnet_matrix_install(), which runs
 * once when the addon is first enabled and would NOT re-fire just because
 * this code shipped after the addon was already enabled -- this way it
 * self-heals on a plain redeploy. Idempotent and cheap: only ever writes
 * when the host isn't already present.
 */
function larpnet_matrix_allow_internal_host(string $internalUrl): void
{
	$host = parse_url($internalUrl, PHP_URL_HOST);
	if (!$host) {
		return;
	}

	$current = DI::config()->get('system', 'allowed_internal_hosts', '');
	$allowed = larpnet_matrix_internal_host_list($current);
	if (!in_array($host, $allowed, true)) {
		$allowed[] = $host;
	}

	// Since the 2026.08-rc merge core reads this as a comma-separated string
	// (Network::isRestrictedHost() casts it with (string)). An array -- what this
	// function wrote before -- becomes "Array", matches nothing, and every request
	// to the internal Synapse URL was blocked again. Rewrite an old array too.
	$value = implode(',', $allowed);
	if ($current !== $value) {
		DI::config()->set('system', 'allowed_internal_hosts', $value);
	}
}

/**
 * system.allowed_internal_hosts as a list of hosts, whether it is stored as
 * core's comma-separated string or as the array older versions of this addon
 * wrote.
 *
 * @param mixed $value
 * @return string[]
 */
function larpnet_matrix_internal_host_list($value): array
{
	$items = is_array($value) ? $value : explode(',', (string) $value);
	$hosts = [];
	foreach ($items as $item) {
		$item = trim((string) $item);
		if ($item !== '' && !in_array($item, $hosts, true)) {
			$hosts[] = $item;
		}
	}
	return $hosts;
}

/**
 * The Matrix localpart for a larpnet nickname (lower-cased), or null if it
 * isn't valid for Matrix. Used by larpnet_matrix_chat_link_for_nickname()
 * below (itself the single source of truth every core-file call site goes
 * through, via src/Model/Profile.php's getMatrixChatLink()) so "can this
 * user be reached via chat" can't drift from what larpnet_matrix_identity()
 * actually mints.
 */
function larpnet_matrix_localpart(string $nickname): ?string
{
	$sub = strtolower($nickname);
	return preg_match('/^[a-z0-9._=\-\/+]+$/', $sub) ? $sub : null;
}

/**
 * The Chat deep link for a nickname, or null if chat isn't configured or
 * this isn't actually a real local user -- the single authoritative check
 * for "can this nickname be reached via chat," used from every core-file
 * call site that offers a Chat entry point (src/Model/Profile.php's own
 * profile page, src/Module/Contact.php's contact/directory listings, ...).
 * Unlike larpnet_matrix_localpart() alone, this re-validates against the
 * real user table rather than trusting the caller's context: a directory
 * or contact-list row's `nick` field is just a denormalized copy from
 * whenever the contact was added, not a guarantee it's a genuinely local
 * account (a remote contact could coincidentally share a nickname string
 * with an unrelated local user) -- same reasoning as
 * larpnet_matrix_dm_localpart()'s own re-validation of `?dm=`.
 */
function larpnet_matrix_chat_link_for_nickname(?string $nickname): ?string
{
	if (!$nickname || !larpnet_matrix_settings()) {
		return null;
	}
	$user = User::getByNickname($nickname, ['nickname']);
	if (!$user || !larpnet_matrix_localpart($user['nickname'])) {
		return null;
	}
	return 'larpnet_matrix?dm=' . urlencode($user['nickname']);
}

/**
 * Matrix identity + a fresh login JWT for a local user, or null if the
 * nickname isn't a valid Matrix localpart.
 */
function larpnet_matrix_identity(int $uid, array $settings): ?array
{
	$user = User::getById($uid, ['nickname']);
	$sub  = larpnet_matrix_localpart($user['nickname'] ?? '');
	if (!$sub) {
		return null;
	}

	$self = Contact::selectFirst(['name'], ['uid' => $uid, 'self' => true]);

	$now = time();
	return [
		'user_id'          => '@' . $sub . ':' . $settings['server'],
		'displayname'      => $self['name'] ?? $sub,
		'homeserver'       => $settings['url'],
		'login_type'       => 'org.matrix.login.jwt',
		'token'            => larpnet_matrix_jwt(['sub' => $sub, 'iss' => 'friendica', 'aud' => 'synapse', 'iat' => $now, 'exp' => $now + 60], $settings['secret']),
		'push_gateway_url' => larpnet_matrix_push_gateway_url(),
	];
}

/**
 * The URL a native client should register as its pusher's `data.url` (see
 * larpnet_matrix_push_notify()) -- already includes the shared secret as a
 * query param, since the client itself must never be handed
 * LARPNET_MATRIX_PUSH_SECRET on its own (it ships inside app binaries,
 * unlike this server process). Null (omit push registration client-side)
 * if the push gateway isn't configured on this deployment yet -- same
 * "safe no-op until configured" convention as the rest of this addon.
 */
function larpnet_matrix_push_gateway_url(): ?string
{
	$secret = getenv('LARPNET_MATRIX_PUSH_SECRET');
	if (!$secret) {
		return null;
	}
	// Synapse refuses any HTTP pusher whose data.url path isn't exactly
	// /_matrix/push/v1/notify (synapse/push/httppusher.py, a query string is
	// fine). Until 2026-10 this returned .../larpnet_matrix/push, so every
	// pushers/set from the native apps failed and chat push never reached a
	// phone. larpnet-config's nginx maps this exact path onto
	// larpnet_matrix/push (an exact `location =` beats the ^/_matrix regex
	// that proxies everything else under /_matrix to Synapse).
	return rtrim((string) DI::baseUrl(), '/') . '/_matrix/push/v1/notify?key=' . rawurlencode($secret);
}

function larpnet_matrix_jwt(array $claims, string $secret): string
{
	$b64   = fn (string $d): string => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
	$input = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode($claims));
	return $input . '.' . $b64(hash_hmac('sha256', $input, $secret, true));
}

/**
 * Chat encryption modes -- see CLAUDE.md "Encryption modes" for the full
 * model and threat model. In short:
 *
 * - 'standard' (default): this server generates and holds a per-user
 *   recovery *passphrase* (encrypted at rest with LARPNET_MATRIX_ESCROW_KEY)
 *   and hands it to the user's own authenticated clients, which use it to
 *   silently set up / unlock Matrix secret storage + key backup. The user
 *   never types anything. The operator CAN recover it.
 * - 'private': the user rotated secret storage to a key only they know,
 *   from a client, and the server dropped its copy.
 *
 * 'state' tracks whether the current passphrase has actually been applied
 * to the Matrix account yet: 'pending' tells a client to (re)create secret
 * storage with it (first setup, force-migrating a legacy user-chosen key,
 * or switching back from private), 'active' tells it to only ever *restore*
 * with it -- never reset -- so a transient failure can't wipe history.
 */
const LARPNET_MATRIX_MODE_STANDARD = 'standard';
const LARPNET_MATRIX_MODE_PRIVATE  = 'private';
// Escrow not configured on this deployment (no LARPNET_MATRIX_ESCROW_KEY):
// old user-held-key behaviour, no mode switching offered.
const LARPNET_MATRIX_MODE_UNAVAILABLE = 'unavailable';
const LARPNET_MATRIX_STATE_PENDING = 'pending';
const LARPNET_MATRIX_STATE_ACTIVE  = 'active';

/**
 * 32-byte secretbox key derived from LARPNET_MATRIX_ESCROW_KEY, or null if
 * unset -- escrow is then off and every client falls back to the old
 * user-held-key prompts, same "inert until configured" convention as the
 * rest of this addon. Per-stack env var, never a DB config row, for the
 * same reason as LARPNET_MATRIX_JWT_SECRET (test's DB is a copy of prod's).
 */
function larpnet_matrix_escrow_key(): ?string
{
	$raw = getenv('LARPNET_MATRIX_ESCROW_KEY');
	return $raw ? hash('sha256', $raw, true) : null;
}

function larpnet_matrix_escrow_seal(string $passphrase, string $key): string
{
	$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
	return base64_encode($nonce . sodium_crypto_secretbox($passphrase, $nonce, $key));
}

function larpnet_matrix_escrow_open(?string $sealed, string $key): ?string
{
	$bin = $sealed ? base64_decode($sealed, true) : false;
	if ($bin === false || strlen($bin) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
		return null;
	}
	$plain = sodium_crypto_secretbox_open(
		substr($bin, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
		substr($bin, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
		$key
	);
	return $plain === false ? null : $plain;
}

/**
 * 256 bits, base64url -- clients feed this straight into the Matrix SDKs'
 * passphrase-based recovery (enableRecovery(passphrase:) / recover() on the
 * Rust SDK, createRecoveryKeyFromPassphrase() on matrix-js-sdk), so no
 * platform needs any new crypto code to support it.
 */
function larpnet_matrix_escrow_new_passphrase(): string
{
	return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

/**
 * What a client needs to know: {mode, state, passphrase}. 'passphrase' is
 * null in private mode, when escrow isn't configured, or when the stored
 * value can't be decrypted (e.g. a prod DB copy on the test stack, which has
 * its own escrow key) -- every client treats null as "fall back to manual
 * prompts", never as "reset". Lazily creates a standard/pending row on first
 * call, so every user (new or pre-existing) starts out in standard mode.
 */
function larpnet_matrix_escrow_get(int $uid): array
{
	$key = larpnet_matrix_escrow_key();
	if (!$key) {
		// Not 'private': clients must not offer "switch back to standard" here,
		// there's nothing to switch to.
		return ['mode' => LARPNET_MATRIX_MODE_UNAVAILABLE, 'state' => LARPNET_MATRIX_STATE_ACTIVE, 'passphrase' => null];
	}

	$row = DBA::selectFirst('larpnet-matrix-escrow', ['mode', 'state', 'passphrase-enc'], ['uid' => $uid]);
	if (!$row) {
		// INSERT IGNORE + re-read: two clients racing on a user's very first
		// contact both end up with the one passphrase that won, so they can't
		// set up secret storage under two different secrets.
		DBA::insert('larpnet-matrix-escrow', [
			'uid'            => $uid,
			'mode'           => LARPNET_MATRIX_MODE_STANDARD,
			'state'          => LARPNET_MATRIX_STATE_PENDING,
			'passphrase-enc' => larpnet_matrix_escrow_seal(larpnet_matrix_escrow_new_passphrase(), $key),
			'updated'        => DateTimeFormat::utcNow(),
		], Database::INSERT_IGNORE);
		$row = DBA::selectFirst('larpnet-matrix-escrow', ['mode', 'state', 'passphrase-enc'], ['uid' => $uid]);
	}
	if (!$row) {
		// Most likely the larpnet-matrix-escrow table doesn't exist yet
		// (bin/dbstructure-auto-update.sh didn't run or failed on this start).
		DI::logger()->error('larpnet_matrix: could not create escrow row -- is the larpnet-matrix-escrow table missing?', ['uid' => $uid]);
		return ['mode' => LARPNET_MATRIX_MODE_UNAVAILABLE, 'state' => LARPNET_MATRIX_STATE_ACTIVE, 'passphrase' => null];
	}

	$passphrase = null;
	if ($row['mode'] === LARPNET_MATRIX_MODE_STANDARD) {
		$passphrase = larpnet_matrix_escrow_open($row['passphrase-enc'], $key);
		if ($passphrase === null) {
			DI::logger()->warning('larpnet_matrix: escrowed passphrase could not be decrypted (wrong LARPNET_MATRIX_ESCROW_KEY?)', ['uid' => $uid]);
		}
	}

	return ['mode' => $row['mode'], 'state' => $row['state'], 'passphrase' => $passphrase];
}

/**
 * A client applied the current passphrase to the account (setup or reset
 * succeeded): from now on clients only ever restore with it.
 */
function larpnet_matrix_escrow_confirm(int $uid): void
{
	DBA::update('larpnet-matrix-escrow', ['state' => LARPNET_MATRIX_STATE_ACTIVE, 'updated' => DateTimeFormat::utcNow()], ['uid' => $uid, 'mode' => LARPNET_MATRIX_MODE_STANDARD]);
}

/**
 * Only ever called by a client AFTER it rotated secret storage to the
 * user's own key -- dropping our copy first and then failing the rotation
 * would leave the account locked behind a passphrase nobody has.
 */
function larpnet_matrix_escrow_set_private(int $uid): void
{
	DBA::update('larpnet-matrix-escrow', [
		'mode'           => LARPNET_MATRIX_MODE_PRIVATE,
		'state'          => LARPNET_MATRIX_STATE_ACTIVE,
		'passphrase-enc' => null,
		'updated'        => DateTimeFormat::utcNow(),
	], ['uid' => $uid]);
}

/**
 * Switching back from private: a fresh passphrase, 'pending' until the
 * client confirms it reset secret storage with it. A brand-new one rather
 * than whatever was escrowed before, so the operator never regains access
 * to anything from the private period through an old copy.
 */
function larpnet_matrix_escrow_prepare_standard(int $uid): array
{
	$key = larpnet_matrix_escrow_key();
	if (!$key) {
		return larpnet_matrix_escrow_get($uid);
	}
	$passphrase = larpnet_matrix_escrow_new_passphrase();
	DBA::update('larpnet-matrix-escrow', [
		'mode'           => LARPNET_MATRIX_MODE_STANDARD,
		'state'          => LARPNET_MATRIX_STATE_PENDING,
		'passphrase-enc' => larpnet_matrix_escrow_seal($passphrase, $key),
		'updated'        => DateTimeFormat::utcNow(),
	], ['uid' => $uid], true);
	return ['mode' => LARPNET_MATRIX_MODE_STANDARD, 'state' => LARPNET_MATRIX_STATE_PENDING, 'passphrase' => $passphrase];
}

/**
 * POST /larpnet_matrix/encryption -- action=get|confirm|set_private|
 * prepare_standard, answers with larpnet_matrix_escrow_get()'s shape.
 * Authenticated either as an OAuth app (native clients) or as the
 * logged-in web session + X-CSRF-Token (the same-origin web client, which
 * gets the token via LARPNET_CHAT_CONFIG.csrfToken). Deliberately its own
 * endpoint rather than inlined into the chat page HTML: a long-lived
 * secret has no business sitting in a rendered (and potentially cached)
 * document.
 */
function larpnet_matrix_encryption_endpoint(): void
{
	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$uid = BaseApi::getCurrentUserID();
	if (empty($uid) || empty(BaseApi::getCurrentApplication())) {
		$uid = (int) DI::userSession()->getLocalUserId();
		if (!$uid || !BaseModule::checkFormSecurityToken('larpnet_matrix_encryption')) {
			http_response_code(401);
			echo json_encode(['error' => 'unauthorized']);
			exit;
		}
	}

	$action = $_POST['action'] ?? $_GET['action'] ?? 'get';
	if (!$action || $action === 'get') {
		$body = json_decode((string) file_get_contents('php://input'), true);
		$action = is_array($body) ? ($body['action'] ?? 'get') : 'get';
	}

	switch ($action) {
		case 'confirm':
			larpnet_matrix_escrow_confirm($uid);
			$result = larpnet_matrix_escrow_get($uid);
			break;
		case 'set_private':
			larpnet_matrix_escrow_set_private($uid);
			$result = larpnet_matrix_escrow_get($uid);
			break;
		case 'prepare_standard':
			$result = larpnet_matrix_escrow_prepare_standard($uid);
			break;
		case 'get':
			$result = larpnet_matrix_escrow_get($uid);
			break;
		default:
			http_response_code(400);
			echo json_encode(['error' => 'unknown_action']);
			exit;
	}

	echo json_encode($result);
	exit;
}

/**
 * The target of a ?dm=<nickname> deep link, resolved against the real user
 * table rather than trusting the query string directly -- only a nickname
 * that actually exists (and maps to a valid localpart) is returned. The
 * client builds the full mxid itself (localpart + the serverName it's
 * already given), so this stays a plain localpart, not a mxid.
 */
function larpnet_matrix_dm_localpart(): ?string
{
	$nickname = $_GET['dm'] ?? null;
	if (!$nickname) {
		return null;
	}

	$target = User::getByNickname($nickname, ['nickname']);
	return $target ? larpnet_matrix_localpart($target['nickname']) : null;
}

/**
 * The picker list for the client's own "start a new chat" button --
 * everyone else the existing Site Directory's local listing
 * (`Module\Api\Mastodon\Directory` with `local=true`) would show, with a
 * valid Matrix localpart. Deliberately queries `owner-view` on `net-publish`
 * directly, the same condition Directory's local branch uses, rather than
 * `Profile::searchProfiles()` -- those are two different flags
 * (`searchProfiles()`'s default, no-search path checks the classic
 * `publish` setting, not `net-publish`; see its own source), so reusing it silently excluded
 * anyone discoverable in Directory but not also opted into the older
 * `publish` setting from ever getting their real name resolved in chat
 * (room names and per-message sender names both fell back to their bare
 * mxid localpart for them). Querying the same table/condition Directory
 * itself uses keeps this list from drifting the way reusing the wrong
 * shared method did.
 */
function larpnet_matrix_contact_list(int $excludeUid): array
{
	$profiles = DBA::selectToArray('owner-view', ['uid', 'nickname', 'name'], ['net-publish' => true]);
	$followed = larpnet_matrix_followed_nicknames($excludeUid);

	$out = [];
	foreach ($profiles as $p) {
		if ((int) ($p['uid'] ?? 0) === $excludeUid) {
			continue;
		}
		$sub = larpnet_matrix_localpart($p['nickname'] ?? '');
		if (!$sub) {
			continue;
		}
		$out[] = [
			'nickname' => $p['nickname'],
			'name'     => $p['name'] ?: $p['nickname'],
			'followed' => isset($followed[strtolower($p['nickname'])]),
		];
	}

	usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));
	return $out;
}

/**
 * Lowercased nicknames of the local users $uid follows (rel SHARING or
 * FRIEND), as a set. The "+ Nowy czat" picker lists them in their own
 * "Obserwowani" section above everyone else.
 */
function larpnet_matrix_followed_nicknames(int $uid): array
{
	$prefix = Strings::normaliseLink(DI::baseUrl() . '/profile/');
	$rows   = DBA::select('contact', ['nurl'], [
		'uid'     => $uid,
		'rel'     => [Contact::SHARING, Contact::FRIEND],
		'self'    => false,
		'blocked' => false,
		'pending' => false,
		'deleted' => false,
	]);

	$out = [];
	while ($row = DBA::fetch($rows)) {
		$nurl = (string) ($row['nurl'] ?? '');
		if (str_starts_with($nurl, $prefix)) {
			$out[strtolower(substr($nurl, strlen($prefix)))] = true;
		}
	}
	DBA::close($rows);
	return $out;
}

/**
 * The fixed device_id every server-side login for a user reuses (profile
 * sync, mutes, the web pusher). Before this existed, each hourly profile
 * sync did a bare JWT login and so created a brand-new Matrix device every
 * time. A fixed id keeps it to one "Larpnet (serwer)" entry per account.
 * It never uploads E2EE keys, so other clients don't encrypt to it.
 */
const LARPNET_MATRIX_SERVER_DEVICE_ID = 'LARPNET_SERVER';

/**
 * An access token for $uid's server-side Matrix device, cached in pconfig
 * and re-minted via a JWT login when missing or when $fresh is set (the
 * caller saw a 401). Null if chat/internal_url isn't configured or the
 * login failed.
 */
function larpnet_matrix_server_token(int $uid, array $settings, bool $fresh = false): ?string
{
	$internal = $settings['internal_url'] ?? null;
	if (!$internal) {
		return null;
	}

	if (!$fresh) {
		$cached = DI::pConfig()->get($uid, 'larpnet_matrix', 'server_token');
		if ($cached) {
			return $cached;
		}
	}

	$identity = larpnet_matrix_identity($uid, $settings);
	if (!$identity) {
		return null;
	}

	$login = DI::httpClient()->request('POST', $internal . '/_matrix/client/v3/login', [
		'body' => json_encode([
			'type'                        => 'org.matrix.login.jwt',
			'token'                       => $identity['token'],
			'device_id'                   => LARPNET_MATRIX_SERVER_DEVICE_ID,
			'initial_device_display_name' => 'Larpnet (serwer)',
		]),
		'headers' => ['Content-Type' => 'application/json'],
	]);
	$token = $login->isSuccess() ? (json_decode($login->getBodyString(), true)['access_token'] ?? null) : null;
	if (!$token) {
		DI::logger()->warning('larpnet_matrix: server-side login failed', ['uid' => $uid, 'code' => $login->getReturnCode()]);
		return null;
	}

	DI::pConfig()->set($uid, 'larpnet_matrix', 'server_token', $token);
	return $token;
}

/**
 * One authenticated Client-Server API call as $uid's server-side device.
 * $path is relative to /_matrix/client/v3. Retries once with a fresh login
 * on 401 (token revoked, or a prod DB copy on the test stack). Returns
 * ['ok' => bool, 'code' => int, 'body' => array|null], or null if no token
 * could be obtained at all.
 */
function larpnet_matrix_server_request(int $uid, array $settings, string $method, string $path, ?array $body = null): ?array
{
	foreach ([false, true] as $fresh) {
		$token = larpnet_matrix_server_token($uid, $settings, $fresh);
		if (!$token) {
			return null;
		}
		$options = ['headers' => ['Authorization' => 'Bearer ' . $token]];
		if ($body !== null) {
			// (object) so an empty array still encodes as {} -- Synapse rejects [].
			$options['body']                       = json_encode((object) $body);
			$options['headers']['Content-Type'] = 'application/json';
		}
		$response = DI::httpClient()->request($method, $settings['internal_url'] . '/_matrix/client/v3' . $path, $options);
		// getReturnCode() is a string ("401") -- hence the casts here and in 'code'.
		if ((int) $response->getReturnCode() === 401 && !$fresh) {
			continue;
		}
		return [
			'ok'   => $response->isSuccess(),
			'code' => (int) $response->getReturnCode(),
			'body' => json_decode($response->getBodyString(), true),
		];
	}
	return null;
}

/**
 * Best-effort: pushes the larpnet account's display name + avatar to its
 * Matrix profile, as the user's server-side device
 * (larpnet_matrix_server_token()). Throttled to once an hour per user
 * (pconfig-tracked) -- this costs a handful of HTTP round-trips to Synapse,
 * no need to pay for it on every chat page load or DM navigation. Never
 * throws: a sync failure must not break the chat widget itself.
 */
function larpnet_matrix_sync_profile(int $uid, array $identity, array $settings): void
{
	$internal = $settings['internal_url'] ?? null;
	if (!$internal) {
		return;
	}

	if (time() - DI::pConfig()->get($uid, 'larpnet_matrix', 'synced_at', 0) < 3600) {
		return;
	}

	try {
		$mxid = rawurlencode($identity['user_id']);

		// The cached token may be stale (revoked, or a prod DB copy on test):
		// probe it with /whoami first and re-login once if it's rejected.
		$token = larpnet_matrix_server_token($uid, $settings);
		if ($token && (int) DI::httpClient()->request('GET', $internal . '/_matrix/client/v3/account/whoami', ['headers' => ['Authorization' => 'Bearer ' . $token]])->getReturnCode() === 401) {
			$token = larpnet_matrix_server_token($uid, $settings, true);
		}
		if (!$token) {
			DI::logger()->warning('larpnet_matrix: profile sync login failed', ['uid' => $uid]);
			return;
		}
		// Friendica's HTTPClient wraps Guzzle -- the request() option key is
		// 'headers' (plural, Guzzle's RequestOptions::HEADERS), taking an
		// ASSOCIATIVE array (['Name' => 'value'], not "Name: value" strings).
		// Every call below silently sent no headers at all until this was
		// fixed (confirmed live: login worked regardless since Synapse
		// doesn't require auth there, but every authenticated call after it
		// failed with M_MISSING_TOKEN -- Authorization was never actually
		// being sent).
		$auth = ['Authorization' => 'Bearer ' . $token];

		$current     = DI::httpClient()->request('GET', $internal . '/_matrix/client/v3/profile/' . $mxid, ['headers' => $auth]);
		$currentName = $current->isSuccess() ? (json_decode($current->getBodyString(), true)['displayname'] ?? null) : null;
		if ($currentName !== $identity['displayname']) {
			$displaynamePut = DI::httpClient()->request('PUT', $internal . '/_matrix/client/v3/profile/' . $mxid . '/displayname', [
				'body'    => json_encode(['displayname' => $identity['displayname']]),
				'headers' => [...$auth, 'Content-Type' => 'application/json'],
			]);
			// Was previously unchecked: a failure here was completely silent
			// (no warning, and synced_at still got marked below as if it had
			// worked, blocking a retry for another hour) -- this is what
			// masked profile sync never actually updating anyone's name.
			if (!$displaynamePut->isSuccess()) {
				DI::logger()->warning('larpnet_matrix: profile sync displayname update failed', [
					'uid'  => $uid,
					'code' => $displaynamePut->getReturnCode(),
					'body' => $displaynamePut->getBodyString(),
				]);
			}
		}

		// scale 4 = the small/avatar-sized rendition of the user's own
		// current profile photo -- same lookup src/Module/Photo.php uses
		// to serve /photo/profile/<uid>.jpg.
		$photo = Photo::selectFirst([], ['uid' => $uid, 'profile' => true, 'scale' => 4]);
		$tag   = $photo ? $photo['resource-id'] . '@' . $photo['edited'] : null;
		if ($photo && $tag !== DI::pConfig()->get($uid, 'larpnet_matrix', 'avatar_tag', '')) {
			$data = Photo::getImageDataForPhoto($photo);
			if ($data) {
				$upload = DI::httpClient()->request('POST', $internal . '/_matrix/media/v3/upload', [
					'body'    => $data,
					'headers' => [...$auth, 'Content-Type' => $photo['type']],
				]);
				$mxcUri = $upload->isSuccess() ? (json_decode($upload->getBodyString(), true)['content_uri'] ?? null) : null;
				if (!$mxcUri) {
					DI::logger()->warning('larpnet_matrix: profile sync avatar upload failed', [
						'uid'  => $uid,
						'code' => $upload->getReturnCode(),
						'body' => $upload->getBodyString(),
					]);
				} else {
					$avatarPut = DI::httpClient()->request('PUT', $internal . '/_matrix/client/v3/profile/' . $mxid . '/avatar_url', [
						'body'    => json_encode(['avatar_url' => $mxcUri]),
						'headers' => [...$auth, 'Content-Type' => 'application/json'],
					]);
					if (!$avatarPut->isSuccess()) {
						DI::logger()->warning('larpnet_matrix: profile sync avatar_url update failed', [
							'uid'  => $uid,
							'code' => $avatarPut->getReturnCode(),
							'body' => $avatarPut->getBodyString(),
						]);
					} else {
						DI::pConfig()->set($uid, 'larpnet_matrix', 'avatar_tag', $tag);
					}
				}
			}
		}

		DI::pConfig()->set($uid, 'larpnet_matrix', 'synced_at', time());
	} catch (\Throwable $e) {
		DI::logger()->warning('larpnet_matrix: profile sync failed', ['error' => $e->getMessage()]);
	}
}

/**
 * app_id of the pusher this server registers on every user's behalf (as
 * their server-side device) so chat messages reach the browser and the
 * ntfy-based Android build: pushkey = the user's ntfy topic, and the gateway
 * (larpnet_matrix_push_deliver_web()) forwards to ntfy via
 * Model\LarpnetPush::send(). Unlike the native pushers it uses the full
 * notification format: the browser can't decrypt anything, so the sender
 * and room names Synapse includes are all it will ever show.
 */
const LARPNET_MATRIX_APP_ID_WEB = 'pl.larpnet.web';

/**
 * Makes sure $uid has the web pusher (see LARPNET_MATRIX_APP_ID_WEB).
 * Cheap when nothing changed: one pconfig read. Re-asserted daily anyway,
 * in case Synapse dropped it (e.g. the server device was deleted).
 */
function larpnet_matrix_ensure_web_pusher(int $uid, array $settings): void
{
	$gateway = larpnet_matrix_push_gateway_url();
	if (!$gateway || !($settings['internal_url'] ?? null) || !DI::config()->get('larpnet_notifications', 'ntfy_url')) {
		return;
	}

	try {
		$topic = \Friendica\Model\LarpnetPush::getOrCreateTopic($uid);
		$want  = $topic . '|' . md5($gateway);
		$have  = (string) DI::pConfig()->get($uid, 'larpnet_matrix', 'web_pusher', '');
		if ($have === $want && time() - (int) DI::pConfig()->get($uid, 'larpnet_matrix', 'web_pusher_at', 0) < 86400) {
			return;
		}

		// The topic can change (LarpnetPush regenerates old-format ones), so
		// drop the pusher for the previous one rather than leaving it behind.
		$oldTopic = $have !== '' ? explode('|', $have)[0] : '';
		if ($oldTopic !== '' && $oldTopic !== $topic) {
			larpnet_matrix_server_request($uid, $settings, 'POST', '/pushers/set', [
				'kind' => null, 'app_id' => LARPNET_MATRIX_APP_ID_WEB, 'pushkey' => $oldTopic,
			]);
		}

		$result = larpnet_matrix_server_request($uid, $settings, 'POST', '/pushers/set', [
			'kind'                => 'http',
			'app_id'              => LARPNET_MATRIX_APP_ID_WEB,
			'pushkey'             => $topic,
			'app_display_name'    => 'Larpnet',
			'device_display_name' => 'Larpnet (przeglądarka)',
			'lang'                => 'pl',
			'data'                => ['url' => $gateway],
			'append'              => false,
		]);
		if (!($result['ok'] ?? false)) {
			DI::logger()->warning('larpnet_matrix: web pusher registration failed', ['uid' => $uid, 'result' => $result]);
			return;
		}
		DI::pConfig()->set($uid, 'larpnet_matrix', 'web_pusher', $want);
		DI::pConfig()->set($uid, 'larpnet_matrix', 'web_pusher_at', time());
	} catch (\Throwable $e) {
		DI::logger()->warning('larpnet_matrix: web pusher registration failed', ['uid' => $uid, 'error' => $e->getMessage()]);
	}
}

/**
 * Per-room mute, shared by every client. Muting is a standard Matrix
 * per-room override push rule (rule_id = room id, no actions -- the same
 * shape Element and the Rust SDK's RoomNotificationMode::Mute use), so
 * Synapse itself stops pushing to every pusher and stops counting the room
 * in notification counts. Timed mutes also record their expiry in account
 * data (LARPNET_MATRIX_MUTE_ACCOUNT_DATA, {rooms: {roomId: unixMillis}}) so
 * clients can show "until 14:30", and in pconfig 'mute_expiries' so
 * larpnet_matrix_cron() can lift them even if no client is running.
 */
const LARPNET_MATRIX_MUTE_ACCOUNT_DATA = 'pl.larpnet.mute_until';

/**
 * Applies one mute change. $until: null = permanent, int = unix millis,
 * 'off' = unmute. Returns false if a Matrix call failed.
 */
function larpnet_matrix_set_mute(int $uid, array $settings, string $roomId, int|string|null $until): bool
{
	$identity = larpnet_matrix_identity($uid, $settings);
	if (!$identity) {
		return false;
	}
	$rulePath = '/pushrules/global/override/' . rawurlencode($roomId);

	if ($until === 'off') {
		$rule = larpnet_matrix_server_request($uid, $settings, 'DELETE', $rulePath);
		// No rule = already unmuted (e.g. lifted from another client). Checked
		// with a GET rather than trusting the DELETE's error code, which
		// came back as a failure on test.larpnet.pl for a missing rule;
		// without this, cron would retry an expired mute forever.
		$ok = $rule && $rule['ok'];
		if (!$ok) {
			$exists = larpnet_matrix_server_request($uid, $settings, 'GET', $rulePath);
			$ok     = $exists && $exists['code'] === 404;
		}
	} else {
		$rule = larpnet_matrix_server_request($uid, $settings, 'PUT', $rulePath, [
			'conditions' => [['kind' => 'event_match', 'key' => 'room_id', 'pattern' => $roomId]],
			'actions'    => [],
		]);
		$ok = $rule && $rule['ok'];
	}
	if (!$ok) {
		DI::logger()->warning('larpnet_matrix: mute push rule update failed', ['uid' => $uid, 'room' => $roomId, 'result' => $rule]);
		return false;
	}

	$expiries = json_decode((string) DI::pConfig()->get($uid, 'larpnet_matrix', 'mute_expiries', '{}'), true) ?: [];
	if (is_int($until)) {
		$expiries[$roomId] = $until;
	} else {
		unset($expiries[$roomId]);
	}
	if ($expiries) {
		DI::pConfig()->set($uid, 'larpnet_matrix', 'mute_expiries', json_encode($expiries));
	} else {
		DI::pConfig()->delete($uid, 'larpnet_matrix', 'mute_expiries');
	}

	// Account data mirrors pconfig, for display only -- the push rule alone
	// decides whether the room is muted.
	$dataPath = '/user/' . rawurlencode($identity['user_id']) . '/account_data/' . LARPNET_MATRIX_MUTE_ACCOUNT_DATA;
	larpnet_matrix_server_request($uid, $settings, 'PUT', $dataPath, ['rooms' => (object) $expiries]);
	return true;
}

/**
 * {roomId: unixMillis|null} for every muted room (null = permanent),
 * read back from the push rules themselves so a mute set from another
 * Matrix client (e.g. Element) shows up too. Lifts expired timed mutes on
 * the way. Null if the push rules couldn't be read.
 */
function larpnet_matrix_list_mutes(int $uid, array $settings): ?array
{
	larpnet_matrix_expire_mutes($uid, $settings);

	$rules = larpnet_matrix_server_request($uid, $settings, 'GET', '/pushrules/');
	if (!$rules || !$rules['ok']) {
		return null;
	}
	$list = $rules['body']['global']['override'] ?? [];

	$expiries = json_decode((string) DI::pConfig()->get($uid, 'larpnet_matrix', 'mute_expiries', '{}'), true) ?: [];
	$mutes    = [];
	foreach ($list as $rule) {
		$id = $rule['rule_id'] ?? '';
		if (!str_starts_with($id, '!') || !($rule['enabled'] ?? true)) {
			continue;
		}
		$notifies = in_array('notify', $rule['actions'] ?? [], true)
			|| array_filter($rule['actions'] ?? [], fn ($a) => is_array($a) && ($a['set_tweak'] ?? '') === 'sound');
		if (!$notifies) {
			$mutes[$id] = $expiries[$id] ?? null;
		}
	}
	return $mutes;
}

/** Unmutes every timed mute of $uid whose expiry has passed. */
function larpnet_matrix_expire_mutes(int $uid, array $settings): void
{
	$expiries = json_decode((string) DI::pConfig()->get($uid, 'larpnet_matrix', 'mute_expiries', '{}'), true) ?: [];
	$nowMs    = (int) (microtime(true) * 1000);
	foreach ($expiries as $roomId => $until) {
		if ((int) $until <= $nowMs) {
			larpnet_matrix_set_mute($uid, $settings, (string) $roomId, 'off');
		}
	}
}

/**
 * POST /larpnet_matrix/mute -- the one mute API for every client.
 * Body (JSON or form): {action: 'list'} -> {mutes}; {action: 'mute',
 * room_id, until?: unixMillis} (no until = permanent); {action: 'unmute',
 * room_id}. Every answer carries the current {mutes: {roomId: until|null}}.
 * Auth is the same as larpnet_matrix_encryption_endpoint(): an app bearer
 * token, or the web session plus X-CSRF-Token.
 */
function larpnet_matrix_mute_endpoint(): void
{
	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$uid = BaseApi::getCurrentUserID();
	if (empty($uid) || empty(BaseApi::getCurrentApplication())) {
		$uid = (int) DI::userSession()->getLocalUserId();
		if (!$uid || !BaseModule::checkFormSecurityToken('larpnet_matrix_encryption')) {
			http_response_code(401);
			echo json_encode(['error' => 'unauthorized']);
			exit;
		}
	}

	$settings = larpnet_matrix_settings();
	if (!$settings || !($settings['internal_url'] ?? null)) {
		http_response_code(503);
		echo json_encode(['error' => 'chat_not_configured']);
		exit;
	}

	// JSON body (web, Android), else form fields or query params (iOS's API
	// client only sends query params) -- same leniency as /encryption.
	$body = json_decode((string) file_get_contents('php://input'), true);
	if (!is_array($body)) {
		$body = $_POST + $_GET;
	}
	$action = (string) ($body['action'] ?? 'list');
	$roomId = (string) ($body['room_id'] ?? '');

	if ($action === 'mute' || $action === 'unmute') {
		// Room version 12+ ids have no ":server" part ("!<hash>"), so only
		// the leading "!" and a sane charset are checked.
		if (!preg_match('/^![^\s\/]{1,255}$/', $roomId)) {
			http_response_code(400);
			echo json_encode(['error' => 'invalid_room_id']);
			exit;
		}
		$until = null;
		if ($action === 'unmute') {
			$until = 'off';
		} elseif (isset($body['until']) && $body['until'] !== '' && $body['until'] !== null) {
			$until = (int) $body['until'];
			if ($until <= (int) (microtime(true) * 1000)) {
				http_response_code(400);
				echo json_encode(['error' => 'until_in_past']);
				exit;
			}
		}
		if (!larpnet_matrix_set_mute((int) $uid, $settings, $roomId, $until)) {
			http_response_code(502);
			echo json_encode(['error' => 'matrix_failed']);
			exit;
		}
	} elseif ($action !== 'list') {
		http_response_code(400);
		echo json_encode(['error' => 'unknown_action']);
		exit;
	}

	$mutes = larpnet_matrix_list_mutes((int) $uid, $settings);
	if ($mutes === null) {
		http_response_code(502);
		echo json_encode(['error' => 'matrix_failed']);
		exit;
	}
	echo json_encode(['mutes' => (object) $mutes]);
	exit;
}

/**
 * GET /larpnet_matrix/unread -- {rooms: N|null} for the web chat bubble's
 * badge when no chat client is running in the page. N is Synapse's own
 * badge count (rooms with unread notifications, muted rooms excluded)
 * as last delivered to the user's web pusher, see
 * larpnet_matrix_push_deliver_web(). Null until the first push arrives.
 */
function larpnet_matrix_unread_endpoint(): void
{
	header('Content-Type: application/json');
	header('Cache-Control: no-store');

	$uid = (int) DI::userSession()->getLocalUserId();
	if (!$uid) {
		http_response_code(401);
		echo json_encode(['error' => 'unauthorized']);
		exit;
	}

	$rooms = DI::pConfig()->get($uid, 'larpnet_matrix', 'unread_rooms');
	echo json_encode(['rooms' => $rooms === null ? null : (int) $rooms]);
	exit;
}

/**
 * Extension -> Content-Type for files under client/dist/. Anything not
 * listed here is refused (see larpnet_matrix_serve_asset()) rather than
 * guessed, so this route can never be used to serve an arbitrary file type.
 */
const LARPNET_MATRIX_ASSET_TYPES = [
	'js'   => 'application/javascript; charset=utf-8',
	'css'  => 'text/css; charset=utf-8',
	'wasm' => 'application/wasm',
	'map'  => 'application/json; charset=utf-8',
];

/**
 * Serves one static file out of client/dist/ (the built chat client -- see
 * client/package.json's build script) and exits. Path segments come from
 * the request's own argv (e.g. GET /larpnet_matrix/pkg/foo.wasm ->
 * ['pkg', 'foo.wasm']), never trusted as a literal filesystem path: each
 * segment is checked against a plain filename pattern (rejects '..', '/',
 * hidden files) before being joined, and the final realpath() must still
 * land inside dist/ -- defense in depth, same spirit as core's
 * src/Module/Photo.php raw-response pattern this addon already follows for
 * the JSON API branch below.
 *
 * No cache-busting/hashed filenames in this build (see client/build.mjs),
 * so responses are marked no-cache rather than long-lived -- a redeploy
 * must not leave a browser tab stuck on a stale bundle indefinitely.
 */
function larpnet_matrix_serve_asset(array $segments): void
{
	// "v-<hash>/app.js": see larpnet_matrix_client_version(). An outdated hash
	// (a page opened just before a deploy) still gets the current file, but
	// must not keep it under the old address.
	$isVersioned = false;
	if (preg_match('/^v-[0-9a-f]+$/', $segments[0] ?? '')) {
		$isVersioned = array_shift($segments) === larpnet_matrix_client_version();
	}

	// Note: '..' (and '.') match the character class below on their own --
	// they must be rejected explicitly, not just by restricting characters.
	$safe = array_filter($segments, fn ($s) => $s !== '' && $s !== '.' && $s !== '..' && preg_match('/^[a-zA-Z0-9._-]+$/', $s));
	if (!$segments || count($safe) !== count($segments)) {
		http_response_code(404);
		exit;
	}

	$distRoot = realpath(__DIR__ . '/client/dist');
	$path     = $distRoot ? realpath($distRoot . '/' . implode('/', $segments)) : false;
	if (!$path || !$distRoot || !str_starts_with($path, $distRoot . DIRECTORY_SEPARATOR)) {
		http_response_code(404);
		exit;
	}

	$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
	if (!isset(LARPNET_MATRIX_ASSET_TYPES[$ext])) {
		http_response_code(404);
		exit;
	}

	header('Content-Type: ' . LARPNET_MATRIX_ASSET_TYPES[$ext]);
	if ($isVersioned) {
		// The PHP session adds its own "don't cache" headers.
		header_remove('Pragma');
		header_remove('Expires');
		header('Cache-Control: private, max-age=31536000, immutable');
	} else {
		header('Cache-Control: no-cache');
	}
	readfile($path);
	exit;
}

/**
 * Path segment for the client's files that changes with their content, so
 * browsers can keep them: app.js and the crypto module are over 2 MB
 * compressed and used to be downloaded again for every chat start. A path
 * segment rather than a query, because the crypto module's address is
 * computed relative to app.js (client/build.mjs).
 */
function larpnet_matrix_client_version(): string
{
	static $version = null;
	if ($version === null) {
		$hashes = '';
		foreach (['app.js', 'app.css', 'pkg/matrix_sdk_crypto_wasm_bg.wasm'] as $file) {
			$hashes .= @hash_file('xxh3', __DIR__ . '/client/dist/' . $file) ?: '-';
		}
		$version = 'v-' . substr(hash('sha256', $hashes), 0, 16);
	}
	return $version;
}

/**
 * GET /larpnet_matrix[/<asset path>] — with no extra path segments, the chat
 * client's HTML shell for a logged-in web user, with a fresh login JWT and
 * (if ?dm=<nickname> was given, see larpnet_matrix_dm_localpart()) a DM
 * target injected inline as window.LARPNET_CHAT_CONFIG. With extra path
 * segments, one of the client's own built static files (see
 * larpnet_matrix_serve_asset()) -- same route, same origin, so the browser
 * never talks to a separate chat host at all.
 */
/**
 * The chat client's colour scheme from the user's larpnet theme scheme:
 * 'auto' (the device's light/dark setting), 'dark' (dark or black) or 'light'.
 */
function larpnet_matrix_color_scheme(int $uid): string
{
	$schemeFile = __DIR__ . '/../../view/theme/larpnet/php/scheme.php';
	if (!is_file($schemeFile)) {
		return 'light';
	}
	require_once $schemeFile;

	return match (larpnet_scheme_get_current_for_user($uid)) {
		'auto'          => 'auto',
		'dark', 'black' => 'dark',
		default         => 'light',
	};
}

function larpnet_matrix_content(): string
{
	$argv = DI::args()->getArgv();
	if (($argv[1] ?? null) === 'unread') {
		larpnet_matrix_unread_endpoint();
	}
	if (count($argv) > 1) {
		larpnet_matrix_serve_asset(array_slice($argv, 1));
	}

	$uid = DI::userSession()->getLocalUserId();
	if (!$uid) {
		return '<p>' . DI::l10n()->t('Please log in to use chat.') . '</p>';
	}

	$settings = larpnet_matrix_settings();
	$identity = $settings ? larpnet_matrix_identity((int) $uid, $settings) : null;
	if (!$identity) {
		return '<p>' . DI::l10n()->t('Chat is not available.') . '</p>';
	}

	larpnet_matrix_sync_profile((int) $uid, $identity, $settings);
	larpnet_matrix_ensure_web_pusher((int) $uid, $settings);

	$dm = larpnet_matrix_dm_localpart();
	// Also sync the DM target's own Matrix name -- not just the viewer's.
	// Matrix's own displayname for someone is only ever set once *they*
	// open chat themselves (larpnet_matrix_sync_profile() only pushes the
	// currently-authenticated user's own name), so anyone who's never
	// opened chat would otherwise show up as a raw @localpart:server mxid
	// to everyone else -- in the room list, and in any group room they're
	// a member of (matrix-js-sdk's own multi-member name summary uses each
	// member's real Matrix displayname, so this fixes group naming too,
	// not just the client-side per-DM lookup in client/src/matrix.js).
	if ($dm) {
		$target = User::getByNickname($dm, ['uid']);
		if ($target) {
			$targetIdentity = larpnet_matrix_identity((int) $target['uid'], $settings);
			if ($targetIdentity) {
				larpnet_matrix_sync_profile((int) $target['uid'], $targetIdentity, $settings);
			}
		}
	}

	// client/src/App.jsx's "Pełny ekran" button opens this same URL with
	// ?full=1 appended -- that's the only signal this side has for "a real
	// top-level tab, not the corner-bubble iframe" (see
	// js/matrix-chat-widget.js); below it only changes the document's
	// title/icon/body class. Also threaded into $config as 'fullPage' below,
	// so App.jsx can tell the two contexts apart client-side too (it
	// otherwise has no awareness at all -- same component tree renders
	// identically in both today) and adjust its own chrome: full-screen
	// mode gets a light header with a Larpnet logo link back to the site,
	// and drops the now-pointless "Pełny ekran" button.
	$full = !empty($_GET['full']);

	$config = [
		'homeserverUrl' => $settings['url'],
		'serverName'    => $settings['server'],
		'jwt'           => $identity['token'],
		'dm'            => $dm,
		// ?room=<id> from a chat notification's click URL (see
		// larpnet_matrix_push_deliver_web()); the client opens it if joined.
		'room'          => is_string($_GET['room'] ?? null) && str_starts_with($_GET['room'], '!') ? $_GET['room'] : null,
		'deviceName'    => 'larpnet web',
		'contacts'      => larpnet_matrix_contact_list((int) $uid),
		'fullPage'      => $full,
		// The user's Larpnet language, for dates and times in the chat;
		// the browser's own locale is often English on a Polish site.
		'locale'        => DI::l10n()->getCurrentLang(),
		// For POST /larpnet_matrix/encryption (client/src/encryption.js) --
		// the escrowed passphrase itself is deliberately fetched rather than
		// inlined here, see larpnet_matrix_encryption_endpoint().
		'csrfToken'     => BaseModule::getFormSecurityToken('larpnet_matrix_encryption'),
	];

	// The module script tag works fine wherever it lands in the document
	// (browsers fetch/execute a <script type="module"> anywhere), so this
	// part of the body is shared by both modes.
	$body = '<div id="app"></div>'
		. '<script>window.LARPNET_CHAT_CONFIG = ' . json_encode($config) . ';</script>'
		// Chat message sound: the settings picker uses it, and in the full
		// page it is also what plays the sound on a chat push.
		. '<script src="view/theme/larpnet/js/chat-sound.js?lv=' . (int) @filemtime(__DIR__ . '/../../view/theme/larpnet/js/chat-sound.js') . '"></script>'
		. '<script type="module" src="larpnet_matrix/' . larpnet_matrix_client_version() . '/app.js"></script>';

	// Both modes are a raw standalone document, never wrapped in Friendica's
	// own page chrome (nav bar, sidebar): the corner-bubble iframe (see
	// js/matrix-chat-widget.js) because it sits inside another page, and the
	// full-screen page (?full=1) because it is meant to be the chat alone,
	// filling the window like Messenger. It used to be a normal module
	// return inside the site nav and a .generic-page-wrapper card, which left
	// the chat a smallish box with grey margins (2026-11). App.jsx puts a
	// Larpnet logo link in its own header in full-page mode as the way back.
	//
	// This document has no connection to the site's head.tpl, so it links
	// the site's own self-hosted fonts itself (same files head.tpl links).
	$head = '<meta charset="utf-8">'
		. '<meta name="viewport" content="width=device-width, initial-scale=1">'
		. '<title>' . ($full ? 'Czat | Larpnet' : 'Czat') . '</title>'
		. '<link rel="stylesheet" href="view/theme/larpnet/font/open_sans/open-sans.css">'
		. '<link rel="stylesheet" href="view/asset/remixicon/fonts/remixicon.css">'
		. '<link rel="stylesheet" href="larpnet_matrix/' . larpnet_matrix_client_version() . '/app.css">';
	if ($full) {
		$head .= '<link rel="icon" href="' . htmlspecialchars((string) (DI::config()->get('system', 'shortcut_icon') ?: 'view/theme/larpnet/img/larpnet-192.png')) . '">'
			. '<link rel="manifest" href="friendica.webmanifest">'
			. '<meta name="robots" content="noindex">';
	}

	// Light/dark follows the site's colour scheme (style.css, html[data-scheme]).
	$scheme = larpnet_matrix_color_scheme((int) $uid);
	$head .= '<meta name="color-scheme" content="' . ($scheme === 'auto' ? 'light dark' : $scheme) . '">';

	header('Content-Type: text/html; charset=utf-8');
	echo '<!doctype html><html lang="pl" data-scheme="' . $scheme . '"><head>' . $head . '</head>'
		. '<body' . ($full ? ' class="lnc-fullpage"' : '') . '>' . $body . '</body></html>';
	exit;
}

/**
 * POST /larpnet_matrix — JSON identity + JWT for the OAuth2-authenticated
 * native apps. Any valid app token will do (same trust as reading the user's
 * own timeline). The app then POSTs the token to {homeserver}/_matrix/client/v3/login
 * with type "org.matrix.login.jwt". Also includes `contacts` -- the same
 * nickname->displayname list larpnet_matrix_content() injects for the web
 * client (see larpnet_matrix_contact_list()) -- so a native client can
 * resolve names for users who've never opened chat themselves.
 */
function larpnet_matrix_post()
{
	// POST /larpnet_matrix/push -- Synapse calling our push gateway, not a
	// browser/OAuth session. Must be checked before anything below touches
	// BaseApi::getCurrentUserID(), which has no meaning for this caller.
	$argv = DI::args()->getArgv();
	if (($argv[1] ?? null) === 'push') {
		larpnet_matrix_push_notify();
	}
	if (($argv[1] ?? null) === 'encryption') {
		larpnet_matrix_encryption_endpoint();
	}
	if (($argv[1] ?? null) === 'mute') {
		larpnet_matrix_mute_endpoint();
	}

	header('Content-Type: application/json');

	$uid = BaseApi::getCurrentUserID();
	if (empty($uid) || empty(BaseApi::getCurrentApplication())) {
		http_response_code(401);
		echo json_encode(['error' => 'unauthorized']);
		exit;
	}

	$minVersion = larpnet_matrix_outdated_app_min_version($_SERVER['HTTP_USER_AGENT'] ?? '');
	if ($minVersion !== null) {
		// 426, not 401/403: larpnet-ios treats those as "session dead" and
		// force-logs the user out of the whole app.
		http_response_code(426);
		echo json_encode([
			'error'       => 'app_update_required',
			'message'     => 'Zaktualizuj aplikację Larpnet do wersji ' . $minVersion . ' lub nowszej, aby korzystać z czatu.',
			'min_version' => $minVersion,
		]);
		exit;
	}

	$settings = larpnet_matrix_settings();
	if (!$settings) {
		http_response_code(503);
		echo json_encode(['error' => 'chat_not_configured']);
		exit;
	}

	$identity = larpnet_matrix_identity($uid, $settings);
	if (!$identity) {
		http_response_code(422);
		echo json_encode(['error' => 'unsupported_nickname']);
		exit;
	}

	larpnet_matrix_sync_profile((int) $uid, $identity, $settings);
	larpnet_matrix_ensure_web_pusher((int) $uid, $settings);

	// Same nickname->displayname fallback the web client's
	// resolveDisplayName() uses (config.contacts, larpnet_matrix_content())
	// -- a native client needs it too, for anyone who's never opened chat
	// themselves and so has no Matrix displayname yet.
	$identity['contacts'] = larpnet_matrix_contact_list((int) $uid);

	// {mode, state, passphrase} -- see larpnet_matrix_escrow_get(). Saves
	// native clients a round trip on every launch; older app builds simply
	// ignore the unknown field.
	$identity['encryption'] = larpnet_matrix_escrow_get((int) $uid);

	header('Cache-Control: no-store');
	echo json_encode($identity);
	exit;
}

/**
 * Minimum native app versions allowed to log into chat, from the User-Agent
 * both apps already send (`larpnet-android/<versionName>`,
 * `larpnet-ios/<CFBundleShortVersionString>`). Builds older than these predate
 * standard encryption mode and, on an account with no secret storage, make the
 * user create their OWN recovery key -- which then leaves every other client
 * (web included) stuck asking for that key, undoing reset-chat-e2ee.sh. Seen
 * live on prod 2026-10-10. Overridable per deployment so a later client-side
 * fix can be enforced without a code change.
 */
const LARPNET_MATRIX_MIN_ANDROID_VERSION = '0.23.0';
const LARPNET_MATRIX_MIN_IOS_VERSION     = '1.31';

/**
 * iOS version numbers aren't monotonic, so the iOS check is a range, not
 * a plain floor. Native chat arrived in test build 1.8, and the
 * pre-standard-mode chat builds were 1.8-1.30. Then the App Store release
 * reset the numbering to 1.6 (2026-10-14), and 1.6/1.7 are current builds
 * with standard mode. Only [this, LARPNET_MATRIX_MIN_IOS_VERSION) is
 * rejected. Anything below 1.8 is either one of those new releases or a
 * build with no chat at all, so it can't make a recovery key either.
 * Future iOS releases must not be numbered inside this range again: skip
 * from 1.7 straight to 1.34+ (or 2.0).
 */
const LARPNET_MATRIX_LEGACY_IOS_FROM     = '1.8';

/**
 * The minimum version the caller must update to, or null if it may proceed.
 * Anything that isn't one of our apps' User-Agents (web, the iOS Notification
 * Service Extension's default one, scripts) is let through -- only a
 * positively identified outdated app build is rejected.
 */
function larpnet_matrix_outdated_app_min_version(string $userAgent): ?string
{
	if (!preg_match('#^larpnet-(android|ios)/(\d+(?:\.\d+)*)#', $userAgent, $m)) {
		return null;
	}
	if ($m[1] === 'android') {
		$min = getenv('LARPNET_MATRIX_MIN_ANDROID_VERSION') ?: LARPNET_MATRIX_MIN_ANDROID_VERSION;
		return version_compare($m[2], $min, '<') ? $min : null;
	}
	$min = getenv('LARPNET_MATRIX_MIN_IOS_VERSION') ?: LARPNET_MATRIX_MIN_IOS_VERSION;
	$legacyFrom = getenv('LARPNET_MATRIX_LEGACY_IOS_FROM') ?: LARPNET_MATRIX_LEGACY_IOS_FROM;
	return version_compare($m[2], $legacyFrom, '>=') && version_compare($m[2], $min, '<') ? $min : null;
}

/**
 * The two app_id values the native clients register their pushers with
 * (see POST /_matrix/client/v3/pushers/set in each client's own repo) --
 * single source of truth for the dispatch in larpnet_matrix_push_deliver()
 * below. Kept as plain constants (not e.g. reading the client's bundle id
 * from config) since they're a cross-repo contract: the iOS/Android app_id
 * a client registers with Synapse must byte-for-byte match one of these,
 * the same way OAUTH_REDIRECT_URI has to match between larpnet-android and
 * this server.
 */
const LARPNET_MATRIX_APP_ID_ANDROID = 'pl.larpnet.android';
const LARPNET_MATRIX_APP_ID_IOS     = 'pl.larpnet.ios';

/**
 * POST /larpnet_matrix/push -- the Matrix Push Gateway API
 * (https://spec.matrix.org/latest/push-gateway-api/notify/). Synapse POSTs
 * here whenever a pusher's room gets a new event; we forward to FCM
 * (Android) or APNs (iOS) and hand back which pushkeys were permanently
 * dead so Synapse can prune those pushers. Not an OAuth/session
 * endpoint -- Synapse is the caller, authenticated only by a shared secret
 * in the URL (see larpnet_matrix_push_notify_authorized() below), which is
 * why this branches off larpnet_matrix_post() before that function's own
 * BaseApi:: checks.
 *
 * Deliberately a small custom endpoint here rather than a separately
 * deployed Sygnal instance: the Push Gateway contract is just this one
 * HTTP call in, one JSON object out, and both delivery paths (FCM, APNs)
 * already need hand-rolled signing code in this codebase anyway (see
 * larpnet_fcm's RS256 JWT and larpnet_matrix_apns_jwt()'s ES256 JWT below)
 * -- running a whole extra Python service for this would be more
 * deployment surface for no real benefit.
 *
 * Never sends real message content to Apple/Google: for an encrypted
 * room, the event's own `content` here is already opaque megolm
 * ciphertext (so even forwarding it verbatim would leak nothing), but we
 * don't even do that -- only event_id/room_id are forwarded, and the
 * receiving app fetches + decrypts that one event itself via
 * MatrixRustSDK's NotificationClient before showing anything to the user.
 */
function larpnet_matrix_push_notify(): void
{
	header('Content-Type: application/json');

	if (!larpnet_matrix_push_notify_authorized()) {
		http_response_code(401);
		echo json_encode(['error' => 'unauthorized']);
		exit;
	}

	$body         = json_decode(file_get_contents('php://input'), true);
	$notification = is_array($body) ? ($body['notification'] ?? null) : null;
	$devices      = is_array($notification) ? ($notification['devices'] ?? null) : null;
	if (!is_array($devices)) {
		http_response_code(400);
		echo json_encode(['error' => 'invalid_body']);
		exit;
	}

	// Synapse also calls this with no event at all ("badge-only": event_id
	// empty, just counts) whenever the user's read receipts change the
	// unread count. Those must never show a notification. Before this
	// check, iOS got a "New message" placeholder banner for every one.
	// `type` (chat | chat_counts) is part of the push contract shared with
	// both apps -- see NOTIFICATION_REDESIGN_PLAN.md ("Push payload contract").
	$eventId = (string) ($notification['event_id'] ?? '');
	$data    = [
		'type'     => $eventId === '' ? 'chat_counts' : 'chat',
		'event_id' => $eventId,
		'room_id'  => (string) ($notification['room_id'] ?? ''),
	];
	$unread = $notification['counts']['unread'] ?? null;
	if ($unread !== null) {
		$data['unread'] = (string) (int) $unread;
	}

	$rejected = [];
	foreach ($devices as $device) {
		$appId   = $device['app_id']  ?? null;
		$pushkey = $device['pushkey'] ?? null;
		if (!$appId || !$pushkey) {
			continue;
		}
		if ($appId === LARPNET_MATRIX_APP_ID_WEB) {
			larpnet_matrix_push_deliver_web((string) $pushkey, $notification);
			// Logged too: a web line with no native one next to it means
			// the phone's pusher isn't registered with Synapse at all.
			larpnet_matrix_push_log('delivery', ['type' => $data['type'], 'app_id' => $appId]);
			continue;
		}
		$dead = larpnet_matrix_push_deliver((string) $appId, (string) $pushkey, $data);
		if ($dead) {
			$rejected[] = $pushkey;
		}
		// One line per native delivery, or a phone that silently stopped
		// getting chat pushes can't be told apart from one whose pusher
		// Synapse never calls. Only a prefix of the pushkey -- enough to
		// tell devices apart.
		larpnet_matrix_push_log('delivery', [
			'type'     => $data['type'],
			'app_id'   => $appId,
			'pushkey'  => substr((string) $pushkey, 0, 8),
			'rejected' => $dead,
		]);
	}

	echo json_encode(['rejected' => $rejected]);
	exit;
}

/**
 * A shared secret in the URL (LARPNET_MATRIX_PUSH_SECRET, same
 * env-var-per-deployment convention as the JWT secret in
 * larpnet_matrix_settings()) rather than any Matrix-level auth -- the Push
 * Gateway spec defines none, since a gateway is normally just told a
 * pushkey/app_id and trusts whichever homeserver was configured to reach
 * it. Since our gateway and homeserver are both ours, this is just
 * defense in depth against something else on the internet spamming
 * FCM/APNs sends through this endpoint, not a real trust boundary.
 * hash_equals() (not ===) to avoid a timing side-channel on the compare.
 */
function larpnet_matrix_push_notify_authorized(): bool
{
	$secret = getenv('LARPNET_MATRIX_PUSH_SECRET');
	return $secret && hash_equals($secret, (string) ($_GET['key'] ?? ''));
}

/**
 * Appends one line to the push log, `larpnet-push.log` in Friendica's base
 * directory (/var/www/html in the image, i.e. html_data/ on the docker
 * host), kept apart from friendica.log so push delivery can be read on
 * its own. nginx denies *.log, so it is never served. Rotated to
 * `.log.1` at 5 MB. Never carries message content or full push tokens.
 *
 * Off unless LARPNET_MATRIX_PUSH_LOG is true (larpnet-config's
 * env.example). Off, failures still reach friendica.log as warnings; only
 * the per-delivery lines are dropped.
 */
function larpnet_matrix_push_log(string $event, array $context = []): void
{
	if (!filter_var(getenv('LARPNET_MATRIX_PUSH_LOG') ?: '', FILTER_VALIDATE_BOOLEAN)) {
		if ($event !== 'delivery') {
			DI::logger()->warning('larpnet_matrix: push ' . $event, $context);
		}
		return;
	}

	$file = DI::basePath() . '/larpnet-push.log';
	if (@filesize($file) > 5 * 1024 * 1024) {
		@rename($file, $file . '.1');
	}
	$line = date('c') . ' ' . $event . ' ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
	if (@file_put_contents($file, $line, FILE_APPEND | LOCK_EX) === false) {
		DI::logger()->warning('larpnet_matrix: cannot write push log', ['file' => $file, 'event' => $event] + $context);
	}
}

/**
 * Dispatches one device's delivery by app_id (see the two
 * LARPNET_MATRIX_APP_ID_* constants above). An app_id we don't recognise
 * is logged and treated as delivered (not rejected) -- rejecting would
 * tell Synapse to prune that pusher, which is wrong for e.g. a future
 * third platform this server build just doesn't know about yet; silently
 * dropping the send is the safer failure mode.
 *
 * @return bool true only if the delivery layer confirmed $pushkey itself
 *   is permanently dead -- see larpnet_fcm_send_data_message()'s and
 *   larpnet_matrix_apns_send()'s own doc comments for why a transient
 *   failure must never return true here.
 */
function larpnet_matrix_push_deliver(string $appId, string $pushkey, array $data): bool
{
	$badgeOnly = $data['event_id'] === '';

	if ($appId === LARPNET_MATRIX_APP_ID_ANDROID) {
		// Reaches into the larpnet_fcm addon the same way
		// src/Worker/FcmPush.php and src/Model/Profile.php already reach
		// into larpnet_matrix/larpnet_fcm -- an established cross-addon
		// pattern in this codebase, not a new one.
		$fcmFile = __DIR__ . '/../larpnet_fcm/larpnet_fcm.php';
		if (!file_exists($fcmFile)) {
			DI::logger()->warning('larpnet_matrix: push notify for Android but larpnet_fcm addon is missing');
			return false;
		}
		require_once $fcmFile;
		// A badge-only push is the only signal that a chat was read on
		// another device: the app wakes, catches up and removes the
		// notifications of rooms that are now read ('chat_counts'). App
		// builds from before it ignore a push with no event_id.
		$dead = larpnet_fcm_send_data_message($pushkey, $data, $badgeOnly ? 'normal' : 'high');
	} elseif ($appId === LARPNET_MATRIX_APP_ID_IOS) {
		$dead = $badgeOnly
			? larpnet_matrix_apns_send_badge($pushkey, (int) ($data['unread'] ?? 0))
			: larpnet_matrix_apns_send($pushkey, $data);
	} else {
		DI::logger()->warning('larpnet_matrix: push notify for unrecognised app_id', ['app_id' => $appId]);
		return false;
	}

	// Only a real message push may prune a pusher. A badge-only push is
	// best-effort, and if Google/Apple refuse its payload (rather than the
	// token) the pusher would be deleted and every later chat push lost --
	// a token that really is dead gets pruned by the next message push.
	return $dead && !$badgeOnly;
}

/**
 * The web pusher's delivery (see LARPNET_MATRIX_APP_ID_WEB): $pushkey is
 * the user's ntfy topic, which the browser (Web Push or SSE, see
 * view/theme/larpnet/js/push.js) and the ntfy-flavoured Android build both
 * listen on. Also records Synapse's badge count for the web chat bubble
 * (larpnet_matrix_unread_endpoint()), from badge-only calls too.
 *
 * Only names go out, never message text: the event is E2EE, and the full
 * notification format gives us sender_display_name/room_name in clear.
 * The click URL carries room_id/event_id: sw.js opens that room, and the
 * Android ntfy listener uses them to fetch and decrypt the real preview.
 */
function larpnet_matrix_push_deliver_web(string $topic, array $notification): void
{
	$owner = DBA::selectFirst('pconfig', ['uid'], ['cat' => 'larpnet_notifications', 'k' => 'ntfy_topic', 'v' => $topic]);
	if (!$owner) {
		return;
	}
	$uid = (int) $owner['uid'];

	if (isset($notification['counts']['unread'])) {
		DI::pConfig()->set($uid, 'larpnet_matrix', 'unread_rooms', (int) $notification['counts']['unread']);
	}

	$eventId = (string) ($notification['event_id'] ?? '');
	$roomId  = (string) ($notification['room_id'] ?? '');
	if ($eventId === '' || $roomId === '') {
		return;
	}

	$sender = trim((string) ($notification['sender_display_name'] ?? '')) ?: 'Larpnet';
	$room   = trim((string) ($notification['room_name'] ?? ''));
	$title  = ($room !== '' && $room !== $sender) ? "$sender ($room)" : $sender;
	$invite = ($notification['type'] ?? '') === 'm.room.member';
	$body   = $invite ? 'Zaprasza Cię do rozmowy' : 'Nowa wiadomość';

	$click = rtrim((string) DI::baseUrl(), '/') . '/larpnet_matrix?full=1'
		. '&room=' . rawurlencode($roomId) . '&event=' . rawurlencode($eventId);

	\Friendica\Model\LarpnetPush::send($topic, $title, $body, $click, null, [
		'tags'     => [LARPNET_MATRIX_NTFY_CHAT_TAG],
		'priority' => 4,
	]);
}

/**
 * ntfy tag marking a chat message, read by view/theme/larpnet/js/sw.js and
 * larpnet-android's NtfyListenerService to tell chat pushes apart from
 * classic Friendica notifications on the same topic.
 */
const LARPNET_MATRIX_NTFY_CHAT_TAG = 'larpnet-chat';

/**
 * Badge-only APNs push: sets the app icon number after the user read
 * something elsewhere. Apple wants the 'alert' push type even for a payload
 * with only a badge ('background' must not carry one); without
 * mutable-content the NSE is not involved and nothing is shown. Priority 5:
 * not urgent, lets the device batch it.
 */
function larpnet_matrix_apns_send_badge(string $deviceToken, int $unread): bool
{
	return larpnet_matrix_apns_deliver($deviceToken, [
		'aps'    => [
			'badge' => $unread,
			// Best-effort background wake, so the app catches up and removes
			// the notifications of chats read on another device.
			'content-available' => 1,
		],
		'type'   => 'chat_counts',
		'unread' => (string) $unread,
	], '5');
}

/**
 * Sends one push to a single APNs device token via Apple's HTTP/2
 * provider API. The alert text is always the same static, generic
 * placeholder -- it exists only so `mutable-content: 1` gets this
 * delivered to the device's Notification Service Extension, which then
 * replaces the placeholder with the real decrypted sender/preview
 * (fetched+decrypted locally via MatrixRustSDK's NotificationClient)
 * before the banner is ever shown. Apple's own servers see nothing beyond
 * that placeholder, same "aps-push-type: alert" + "mutable-content"
 * pattern Element X's iOS client uses for encrypted rooms -- a pure
 * "content-available"-only background push would NOT invoke the NSE for
 * content modification and has no delivery-time guarantee, which is why
 * this isn't a silent/background push instead.
 *
 * `content-available: 1` is additionally set alongside the alert (not
 * instead of it, per the paragraph above): combined with `alert`, Apple
 * still delivers the banner and invokes the NSE with the same guarantees
 * as before, and *also* best-effort wakes the main app in the background
 * (`application:didReceiveRemoteNotification:fetchCompletionHandler:`,
 * gated on the app's `remote-notification` UIBackgroundMode) to run a
 * Matrix catch-up sync so an already-open/recently-backgrounded chat
 * screen doesn't sit on a stale timeline until its own long-poll resumes
 * on its own schedule. Best-effort only -- iOS can throttle/coalesce this
 * half under Low Power Mode or background-budget exhaustion -- but it is
 * strictly additive: the alert+NSE delivery path is unaffected either way.
 *
 * @return bool true if APNs reported $deviceToken itself as dead
 *   (BadDeviceToken/Unregistered/DeviceTokenNotForTopic). False covers
 *   both success and a transient failure (network error, ExpiredProviderToken,
 *   TooManyRequests, ...), which must NOT be reported to Synapse as
 *   rejected -- only a genuinely dead token should prune the pusher.
 */
function larpnet_matrix_apns_send(string $deviceToken, array $data): bool
{
	return larpnet_matrix_apns_deliver($deviceToken, [
		'aps' => [
			'alert' => [
				'title' => 'Larpnet',
				'body'  => DI::l10n()->t('New message'),
			],
			'mutable-content'   => 1,
			'content-available' => 1,
			'sound'             => 'default',
			// Synapse's count of rooms with unread notifications (muted rooms
			// excluded), see larpnet_matrix_push_notify().
			...(isset($data['unread']) ? ['badge' => (int) $data['unread']] : []),
		],
		...$data,
	], '10', $data['event_id'] ?? null);
}

/**
 * Shared low-level "sign an Apple provider-auth JWT, POST $payload to APNs'
 * HTTP/2 endpoint for $deviceToken" primitive. Extracted out of what used to
 * be `larpnet_matrix_apns_send()`'s own body so `addon/larpnet_apns` (the
 * iOS equivalent of `larpnet_fcm`, for classic Friendica notifications --
 * see that addon's own doc comment) can reuse it via a cross-addon
 * `require_once`, the same pattern `larpnet_fcm_send_data_message()` being
 * reused by this addon already established. Both addons send to the exact
 * same Apple Developer account/app (one Team ID, one Key ID, one topic), so
 * there is exactly one JWT signer and one HTTP call site for all outbound
 * APNs traffic in this codebase, not two independently-maintained ones.
 *
 * $payload is the full JSON body to send as-is (the caller builds its own
 * `aps` alert -- a generic placeholder here, a real title/body in
 * `larpnet_apns`) -- this function only owns the auth/transport, never the
 * content.
 *
 * @return bool true if APNs reported $deviceToken itself as dead
 *   (BadDeviceToken/Unregistered/DeviceTokenNotForTopic). False covers
 *   both success and a transient failure -- see `larpnet_matrix_apns_send()`'s
 *   own doc comment for why that distinction matters to callers.
 */
function larpnet_matrix_apns_deliver(string $deviceToken, array $payload, string $priority = '10', ?string $collapseId = null): bool
{
	$keyId     = getenv('LARPNET_MATRIX_APNS_KEY_ID');
	$teamId    = getenv('LARPNET_MATRIX_APNS_TEAM_ID');
	$keyPemB64 = getenv('LARPNET_MATRIX_APNS_KEY_PEM_B64');
	$topic     = getenv('LARPNET_MATRIX_APNS_TOPIC') ?: 'pl.larpnet.ios';
	$sandbox   = filter_var(getenv('LARPNET_MATRIX_APNS_USE_SANDBOX') ?: '', FILTER_VALIDATE_BOOLEAN);
	if (!$keyId || !$teamId || !$keyPemB64) {
		larpnet_matrix_push_log('apns_not_configured', ['missing' => 'LARPNET_MATRIX_APNS_KEY_ID/TEAM_ID/KEY_PEM_B64']);
		return false;
	}

	// Base64, not the raw PEM, in the env var: a .p8 key's contents are
	// multi-line, and a literal newline inside a .env file's value is not
	// reliably supported across every parser/deployment tool in this
	// project's chain (docker compose, systemd EnvironmentFile, ...) --
	// base64 sidesteps that entirely by construction, same reasoning as
	// why `LARPNET_MATRIX_APNS_KEY_PEM_B64` exists instead of a plain
	// `..._PEM` var.
	$keyPem = base64_decode($keyPemB64, true);
	if ($keyPem === false) {
		DI::logger()->warning('larpnet_matrix: LARPNET_MATRIX_APNS_KEY_PEM_B64 is not valid base64');
		return false;
	}

	$jwt = larpnet_matrix_apns_jwt((string) $keyId, (string) $teamId, $keyPem);
	if (!$jwt) {
		return false;
	}

	$host = $sandbox ? 'api.sandbox.push.apple.com' : 'api.push.apple.com';

	$response = DI::httpClient()->request('POST', "https://$host/3/device/$deviceToken", [
		'body'    => json_encode($payload),
		'headers' => [
			'authorization'  => 'bearer ' . $jwt,
			'apns-topic'     => (string) $topic,
			'apns-push-type' => 'alert',
			'apns-priority'  => $priority,
			'content-type'   => 'application/json',
			// Same id = the device replaces the notification instead of
			// showing it again -- a Synapse retry of the same event, or the
			// same classic notification sent twice. APNs caps it at 64 bytes.
			...($collapseId !== null && $collapseId !== '' && strlen($collapseId) <= 64
				? ['apns-collapse-id' => $collapseId] : []),
		],
		// APNs' HTTP/2 provider API requires an actual HTTP/2 connection --
		// it does not speak HTTP/1.1 on this endpoint. Guzzle/curl only
		// negotiate that when explicitly told to; without this option the
		// request fails outright regardless of the payload's correctness.
		'version' => 2.0,
	]);

	if ($response->isSuccess()) {
		return false;
	}

	$result = json_decode($response->getBodyString(), true);
	$reason = $result['reason'] ?? '';

	larpnet_matrix_push_log('apns_failed', [
		'code'   => $response->getReturnCode(),
		'reason' => $reason,
		'host'   => $host,
		'topic'  => $topic,
	]);

	return in_array($reason, ['BadDeviceToken', 'Unregistered', 'DeviceTokenNotForTopic'], true);
}

/**
 * The APNs provider auth token: a short-lived ES256-signed JWT, per
 * https://developer.apple.com/documentation/usernotifications/establishing-a-token-based-connection-to-apns.
 * $keyPem is the .p8 key's raw (already base64-decoded) contents -- see
 * larpnet_matrix_apns_send() for where LARPNET_MATRIX_APNS_KEY_PEM_B64
 * is read and decoded. Env-var-configured like the rest of this addon's
 * LARPNET_MATRIX_* settings, rather than admin-config the way
 * larpnet_fcm's fcm_service_account_json is -- both are equally valid
 * places to put a secret in this codebase; this one just follows the
 * convention already established for everything else this addon reads.
 */
function larpnet_matrix_apns_jwt(string $keyId, string $teamId, string $keyPem): ?string
{
	$b64 = fn (string $d): string => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');

	$header       = ['alg' => 'ES256', 'kid' => $keyId];
	$claims       = ['iss' => $teamId, 'iat' => time()];
	$signingInput = $b64(json_encode($header)) . '.' . $b64(json_encode($claims));

	$pkey = openssl_pkey_get_private($keyPem);
	if (!$pkey) {
		DI::logger()->warning('larpnet_matrix: failed to load APNs private key');
		return null;
	}

	$derSignature = '';
	if (!openssl_sign($signingInput, $derSignature, $pkey, OPENSSL_ALGO_SHA256)) {
		DI::logger()->warning('larpnet_matrix: failed to sign APNs auth JWT');
		return null;
	}

	// ES256 (RFC 7518 section 3.4) needs the raw, fixed-width R||S
	// concatenation (32 bytes each for P-256) -- see
	// larpnet_matrix_der_ecdsa_to_raw()'s own doc comment for why openssl's
	// DER output can't be used directly.
	$rawSignature = larpnet_matrix_der_ecdsa_to_raw($derSignature, 32);
	if ($rawSignature === null) {
		DI::logger()->warning('larpnet_matrix: failed to convert APNs signature DER to raw R||S');
		return null;
	}

	return $signingInput . '.' . $b64($rawSignature);
}

/**
 * ext-openssl's ECDSA signatures are always DER-encoded (a SEQUENCE of two
 * INTEGERs, R and S) -- there is no PHP option to get raw output directly.
 * JWS ES256 (what APNs, and every other ES256-verifying JWT consumer,
 * expects) instead requires the raw fixed-width concatenation R||S, each
 * padded/truncated to $size bytes. A DER-encoded signature is rejected
 * outright by any spec-compliant verifier, so this conversion isn't
 * optional -- it's the one non-obvious step every hand-rolled ES256 JWT
 * implementation needs and the one most likely to be silently skipped.
 *
 * Returns null on anything that doesn't parse as the expected DER shape
 * (defensive -- openssl_sign() should never actually produce something
 * else for an EC key, but a malformed/wrong-type key loaded via
 * openssl_pkey_get_private() could).
 */
function larpnet_matrix_der_ecdsa_to_raw(string $der, int $size): ?string
{
	$offset = 0;
	if (($der[$offset] ?? '') !== "\x30") {
		return null;
	}
	$offset++;

	$seqLen = ord($der[$offset] ?? "\x00");
	$offset++;
	// A length byte with the high bit set means "the low 7 bits are the
	// COUNT of following length bytes", not the length itself -- we don't
	// need the actual sequence length (readInt() below re-derives each
	// component's own length independently), just to step past however
	// many bytes encode it.
	if ($seqLen & 0x80) {
		$offset += $seqLen & 0x7F;
	}

	$readInt = function (string $der, int &$offset): ?string {
		if (($der[$offset] ?? '') !== "\x02") {
			return null;
		}
		$offset++;
		$len = ord($der[$offset] ?? "\x00");
		$offset++;
		$bytes = substr($der, $offset, $len);
		$offset += $len;

		// DER pads a leading 0x00 onto an integer whenever its first real
		// byte's high bit is set, purely so it isn't misread as a negative
		// number in two's-complement -- R/S are never actually negative,
		// so this pad byte carries no value and must be dropped before
		// re-padding to a fixed width below.
		if (strlen($bytes) > 1 && $bytes[0] === "\x00" && (ord($bytes[1]) & 0x80)) {
			$bytes = substr($bytes, 1);
		}

		return $bytes;
	};

	$r = $readInt($der, $offset);
	$s = $readInt($der, $offset);
	if ($r === null || $s === null) {
		return null;
	}

	// Left-pad with zero bytes if shorter than $size (the common case --
	// DER strips leading zero bytes from the integer itself), or take the
	// low $size bytes if somehow longer (shouldn't happen for a
	// well-formed P-256 signature, but fail safe rather than throw).
	$fit = fn (string $v): string => strlen($v) > $size ? substr($v, -$size) : str_pad($v, $size, "\x00", STR_PAD_LEFT);

	return $fit($r) . $fit($s);
}
