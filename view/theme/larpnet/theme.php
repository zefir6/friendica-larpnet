<?php

/**
 * Copyright (C) 2010-2024, the Friendica project
 * SPDX-FileCopyrightText: 2010-2024 the Friendica project
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Name: Larpnet
 * Description: Responsywny motyw dla społeczności Larpnet z obsługą Web Push, powiadomień przeglądarkowych i PWA. Wymaga serwera ntfy.
 * Version: 2.0
 * Author: larpnet admin <https://larpnet.pl>
 */

use Friendica\App\Mode;
use Friendica\AppHelper;
use Friendica\Content\Text\Plaintext;
use Friendica\Core\Hook;
use Friendica\Core\Protocol;
use Friendica\Core\Renderer;
use Friendica\Core\Theme;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\Item;
use Friendica\Model\LarpnetPush;
use Friendica\Model\Profile;
use Friendica\Module\WellKnown\LarpnetAppLinks;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Strings;

// ---------------------------------------------------------------------------
// BRAND CONFIGURATION — edit these values for your own deployment
// (colors, top-nav labels; see README.md's "Deploying your own instance")

const LARPNET_SCHEME_ACCENT_BLUE   = '#1e87c2';
const LARPNET_SCHEME_ACCENT_RED    = '#b50404';
const LARPNET_SCHEME_ACCENT_PURPLE = '#a54bad';
const LARPNET_SCHEME_ACCENT_GREEN  = '#218f39';
const LARPNET_SCHEME_ACCENT_PINK   = '#d900a9';

// 'auto' follows the device's light/dark setting (prefers-color-scheme): the
// page loads the light stylesheet plus the dark one behind a media query, see
// larpnet_scheme_auto_head().
const LARPNET_AUTO_SCHEME    = 'auto';
const LARPNET_DEFAULT_SCHEME = LARPNET_AUTO_SCHEME;
const LARPNET_CUSTOM_SCHEME  = '---';

// Top-nav labels, applied in larpnet_nav_labels() below via DI::l10n()->t().
// view/lang/pl/strings.php translates these same English literals by exact
// string match — keep the two in sync if you change a value here. (These
// constants are referenced, not inlined, at each t() call site below; that
// already doesn't matter for Friendica's normal xgettext extraction, since
// view/lang/pl/strings.php is a hand-maintained core-file patch here, not
// generated from this theme's own .pot — see CLAUDE.md.)
const LARPNET_NAV_LABEL_NETWORK   = 'Contacts posts';
const LARPNET_NAV_LABEL_HOME      = 'Your posts';
const LARPNET_NAV_LABEL_COMMUNITY = 'Larpnet';
const LARPNET_NAV_LABEL_DIRECTORY = 'People';
const LARPNET_NAV_LABEL_GLOBAL    = 'Global';

// ---------------------------------------------------------------------------

function larpnet_init(AppHelper $appHelper): void
{
	global $larpnet;
	$larpnet = 'view/theme/larpnet';

	$appHelper->setThemeInfoValue('extends', 'frio');

	Renderer::setActiveTemplateEngine('smarty3');

	// Registered here (not just in larpnet_install()) so it
	// self-heals on every request instead of requiring the theme to be
	// re-installed via the admin UI after a deploy - Hook::register() is a
	// no-op if the hook row already exists.
	Hook::register('nav_info', 'view/theme/larpnet/theme.php', 'larpnet_nav_labels');

	if (DI::mode()->isMobile() || DI::mode()->isMobile()) {
		DI::page()['htmlhead'] .= <<< EOT
			<script type="text/javascript">
				var is_mobile = 1;
			</script>
EOT;
	}
}

function larpnet_install(): void
{
	Hook::register('prepare_body_final', 'view/theme/larpnet/theme.php', 'larpnet_item_photo_links');
	Hook::register('item_photo_menu', 'view/theme/larpnet/theme.php', 'larpnet_item_photo_menu');
	Hook::register('contact_photo_menu', 'view/theme/larpnet/theme.php', 'larpnet_contact_photo_menu');
	Hook::register('nav_info', 'view/theme/larpnet/theme.php', 'larpnet_remote_nav');
	Hook::register('nav_info', 'view/theme/larpnet/theme.php', 'larpnet_nav_labels');
	Hook::register('display_item', 'view/theme/larpnet/theme.php', 'larpnet_display_item');
	Hook::register('head', 'view/theme/larpnet/theme.php', 'larpnet_head');

	DI::logger()->info('installed theme larpnet');
}

/**
 * Custom short labels for the top nav bar, translated via core l10n
 * (view/lang/<code>/strings.php). Runs for every request, for every user
 * state - only fills in a new array slot (index 4) on top of whatever
 * Nav::getInfo() already set, so it never disturbs the existing url/label/
 * tooltip fields other code relies on.
 *
 * @param array $nav_info The nav info array: nav, banner, userinfo, sitelocation
 */
function larpnet_nav_labels(array &$nav_info): void
{
	if (!empty($nav_info['nav']['network'])) {
		$nav_info['nav']['network'][4] = DI::l10n()->t(LARPNET_NAV_LABEL_NETWORK);
	}
	if (!empty($nav_info['nav']['home'])) {
		$nav_info['nav']['home'][4] = DI::l10n()->t(LARPNET_NAV_LABEL_HOME);
	}
	if (!empty($nav_info['nav']['community'])) {
		$nav_info['nav']['community'][4] = DI::l10n()->t(LARPNET_NAV_LABEL_COMMUNITY);
		// The community page shows no Local/Global tabs in this theme (see
		// Module\Conversation\Community): "Larpnet" is the local stream and the
		// global one gets its own top-bar entry -- only where the page allows it.
		$style = (int) DI::config()->get('system', 'community_page_style');
		if (DI::userSession()->isAuthenticated() || in_array($style, [\Friendica\Module\Conversation\Community::LOCAL_AND_GLOBAL, \Friendica\Module\Conversation\Community::GLOBAL], true)) {
			$nav_info['nav']['global_community'] = [
				'community/global', DI::l10n()->t('Global Community'), '',
				DI::l10n()->t('Posts from users of the whole federated network'), DI::l10n()->t(LARPNET_NAV_LABEL_GLOBAL),
			];
		}
	}
	if (!empty($nav_info['nav']['directory'])) {
		$nav_info['nav']['directory'][4] = DI::l10n()->t(LARPNET_NAV_LABEL_DIRECTORY);
	}
	// Your photos, posts with media and files (tabs: Module\BaseProfile).
	if (DI::userSession()->getLocalUserId()) {
		$nav_info['nav']['larpnet_media'] = ['profile/' . DI::userSession()->getLocalUserNickname() . '/photos', DI::l10n()->t('My media')];
	}
	// Your profile with your posts, right under your name in the user menu.
	if (DI::userSession()->getLocalUserId()) {
		$nav_info['nav']['larpnet_profile'] = [
			'profile/' . DI::userSession()->getLocalUserNickname(), DI::l10n()->t('My profile'), '',
			DI::l10n()->t('Your profile and your posts'),
		];
	}
	// Posts you hid, with "Show again" (src/Module/LarpnetHiddenPosts.php).
	if (DI::userSession()->getLocalUserId() && isset($nav_info['nav']['usermenu'])) {
		$nav_info['nav']['usermenu'][] = ['hidden-posts', DI::l10n()->t('Hidden posts'), '', DI::l10n()->t('Posts you removed from your stream'), 'ri-eye-off-line'];
	}
	// Groups and pages (src/Module/Settings/Delegation.php). While acting as a group or page,
	// its co-admins are one click away in the user menu. A person without groups or pages gets
	// "Groups and pages" instead of upstream's "Add Account".
	$uid = (int) DI::userSession()->getLocalUserId();
	if ($uid && isset($nav_info['nav']['usermenu']) && \Friendica\Model\LarpnetLinkedAccount::isGroupOrPage($uid)) {
		$nav_info['nav']['usermenu'][] = ['settings/delegation', DI::l10n()->t('Co-admins'), '', DI::l10n()->t('Who else can run this group or page'), 'ri-team-line'];
	}
	if (($nav_info['nav']['delegation'][0] ?? '') === 'settings/delegation') {
		$nav_info['nav']['delegation'][1] = DI::l10n()->t('Groups and pages');
	}
	// The help overlay's buttons (php/help.php).
	if (DI::userSession()->getLocalUserId()) {
		$nav_info['nav']['larpnet_help'] = DI::l10n()->t('What is what on this page');
	}
	// Store links in the user menu (nav.tpl's "Aplikacje").
	$nav_info['nav']['larpnet_apps'] = \Friendica\Content\LarpnetApps::links();
}

// ---------------------------------------------------------------------------
// Push notification helpers

function larpnet_get_or_create_app(): ?array
{
	$app = DBA::selectFirst('application', [], ['name' => 'larpnet_web_push']);
	if (DBA::isResult($app)) {
		return $app;
	}

	DBA::insert('application', [
		'name'          => 'larpnet_web_push',
		'redirect_uri'  => (string) DI::baseUrl(),
		'website'       => (string) DI::baseUrl(),
		'client_id'     => Strings::getRandomHex(32),
		'client_secret' => Strings::getRandomHex(32),
		'scopes'        => 'push',
		'push'          => true,
	]);

	return DBA::selectFirst('application', [], ['name' => 'larpnet_web_push']);
}

function larpnet_get_or_create_token(int $uid, int $appId): ?string
{
	$row = DBA::selectFirst('application-token', ['access_token'], [
		'application-id' => $appId,
		'uid'            => $uid,
	]);
	if (DBA::isResult($row)) {
		return $row['access_token'];
	}

	$token = Strings::getRandomHex(32);
	DBA::insert('application-token', [
		'application-id' => $appId,
		'uid'            => $uid,
		'code'           => Strings::getRandomHex(32),
		'access_token'   => $token,
		'created_at'     => DateTimeFormat::utcNow(),
		'scopes'         => 'push',
		'push'           => true,
	]);

	return $token;
}

function larpnet_get_or_create_ntfy_topic(int $uid): string
{
	return LarpnetPush::getOrCreateTopic($uid);
}

/**
 * A theme asset path with an `lv` cache-buster from the file's mtime.
 * Page::registerFooterScript()/registerStylesheet() overwrite any `v` with
 * Friendica's own version, which doesn't change between larpnet deploys,
 * and Cloudflare caches theme assets for 4 h -- so a changed script used to
 * reach browsers hours after a deploy.
 */
/*
 * Cache key for every asset the larpnet templates load with
 * "?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}". $VERSION alone is
 * Friendica's version, which doesn't change between larpnet deploys, and
 * Cloudflare caches those URLs for 4 h -- after a dependency update (e.g.
 * DOMPurify 1 -> 3 on 2026-11-27) browsers kept getting the old file. The
 * image's build-version.txt changes with every deploy: a salted hash of the
 * git sha (see the Dockerfile), so the page doesn't give the commit away
 * either. Older images had "git_sha=" there instead.
 */
if (!defined('LARPNET_BUILD')) {
	$larpnetBuild = @file_get_contents(dirname(__DIR__, 3) . '/build-version.txt');
	define(
		'LARPNET_BUILD',
		$larpnetBuild !== false && preg_match('/^(?:version|git_sha)=([0-9a-z]+)$/m', $larpnetBuild, $m) ? $m[1] : 'dev',
	);
	unset($larpnetBuild, $m);
}

function larpnet_theme_asset(string $relativePath): string
{
	$path = __DIR__ . '/' . $relativePath;
	return $path . '?lv=' . (@filemtime($path) ?: 0);
}

function larpnet_head(string &$b): void
{
	if (DI::appHelper()->getCurrentTheme() !== 'larpnet') {
		return;
	}

	// Before the login check: the banner is mostly for visitors.
	larpnet_app_banner_head($b);

	// Visitors follow the site's scheme, which may be 'auto' too.
	larpnet_scheme_auto_head($b);

	$uid = DI::userSession()->getLocalUserId();
	if (!$uid) {
		return;
	}

	if (DI::args()->get(0) === 'settings' && DI::args()->get(1) === 'display') {
		larpnet_protocol_handler_head($b);
	}

	// "Post hidden. Undo" after "Remove locally" on someone else's post (js/textedit.js dropItem).
	$b .= "<script>window.LarpnetHidden = " . json_encode([
		'hidden' => DI::l10n()->t('Post hidden.'),
		'undo'   => DI::l10n()->t('Undo'),
		'list'   => DI::l10n()->t('Hidden posts'),
	], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ";</script>\n";

	$b .= <<<'JS'
<script>
(function() {
	function isPwa() {
		return window.matchMedia('(display-mode: standalone)').matches
			|| !!navigator.standalone;
	}

	function needsEnable() {
		if (typeof Notification === 'undefined') return false;
		// Need to request browser permission
		if (Notification.permission === 'default') return true;
		// Browser granted permission but app-level disabled:
		// getNotificationPermission() (main.js) returns 'denied' when localStorage
		// is null or 'denied', even though the browser already granted permission.
		if (Notification.permission === 'granted'
			&& typeof getNotificationPermission === 'function'
			&& getNotificationPermission() !== 'granted') return true;
		return false;
	}

	function injectEnableBtn(menu) {
		if (!needsEnable()) return;
		if (document.getElementById('nav-notification-enable')) return;
		var markAll = menu.querySelector('#nav-notifications-mark-all');
		if (!markAll) return;

		var li = document.createElement('li');
		li.id = 'nav-notification-enable';

		var btn = document.createElement('button');
		btn.id = 'nav-notification-enable-btn';
		btn.type = 'button';
		btn.className = 'btn btn-primary btn-sm';
		btn.textContent = isPwa()
			? 'Aktywuj powiadomienia z aplikacji'
			: 'Włącz powiadomienia na pulpicie';

		btn.addEventListener('click', function() {
			if (Notification.permission === 'granted') {
				// Permission already granted — just set localStorage and reload
				// so push.js can complete the ntfy subscription
				localStorage.setItem('notification-permissions', 'granted');
				li.remove();
				window.location.reload();
			} else {
				Notification.requestPermission().then(function(result) {
					if (result === 'granted') {
						localStorage.setItem('notification-permissions', 'granted');
						li.remove();
						if (window.LarpnetPush) { window.location.reload(); }
					}
				});
			}
		});

		li.appendChild(btn);
		markAll.insertAdjacentElement('afterend', li);
	}

	function setup() {
		var menu = document.getElementById('nav-notifications-menu');
		if (!menu) return;
		injectEnableBtn(menu);
		new MutationObserver(function() {
			injectEnableBtn(menu);
		}).observe(menu, { childList: true });
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', setup);
	} else {
		setup();
	}
})();
</script>
JS;

	require_once __DIR__ . '/php/help.php';
	larpnet_help_overlay_head($b);

	larpnet_matrix_chat_widget_head($b);

	$ntfyUrl      = DI::config()->get('larpnet_notifications', 'ntfy_url');
	$ntfyVapidKey = DI::config()->get('larpnet_notifications', 'ntfy_vapid_public_key');
	// Use read-only token for the browser — never expose the write token client-side
	$ntfyToken = DI::config()->get('larpnet_notifications', 'ntfy_ro_token');

	if (empty($ntfyUrl) || empty($ntfyVapidKey)) {
		return;
	}

	$topic   = larpnet_get_or_create_ntfy_topic($uid);
	$baseUrl = (string) DI::baseUrl();
	$swUrl   = $baseUrl . '/sw.js';

	$config = json_encode([
		'vapidKey'  => $ntfyVapidKey,
		'ntfyUrl'   => rtrim((string) $ntfyUrl, '/'),
		'ntfyToken' => (string) $ntfyToken,
		'ntfyTopic' => $topic,
		'swUrl'     => $swUrl,
	]);

	$b .= "<script>window.LarpnetPush = {$config};</script>\n";

	DI::page()->registerFooterScript(larpnet_theme_asset('js/push.js'));
}

// Native apps, offered to phone browsers by larpnet_app_banner_head(); the
// URLs live in src/Content/LarpnetApps.php (login.tpl needs them too).
const LARPNET_APP_STORE_ID    = \Friendica\Content\LarpnetApps::APP_STORE_ID;
const LARPNET_APP_STORE_URL   = \Friendica\Content\LarpnetApps::IOS_URL;
const LARPNET_ANDROID_APP_URL = \Friendica\Content\LarpnetApps::ANDROID_URL;

/**
 * Suggests the native apps to phone browsers: Safari on iPhone/iPad gets its
 * own Smart App Banner (apple-itunes-app meta), other iOS browsers and
 * Android get js/app-banner.js's dismissible bar.
 *
 * Never on the OAuth pages or a login that continues to them: the apps sign
 * in through exactly this site in the system browser (Custom Tabs /
 * ASWebAuthenticationSession), where suggesting the app would be absurd.
 */
/**
 * For the 'auto' scheme: after the main (light) stylesheet, load the dark one
 * for devices set to dark mode. The dark sheet is the complete stylesheet
 * rendered with the dark scheme, so where it applies it overrides every
 * scheme-dependent rule of the light one; the browser switches live when the
 * system setting changes.
 */
function larpnet_scheme_auto_head(string &$b): void
{
	require_once __DIR__ . '/php/scheme.php';

	$uid = Profile::getThemeUid(DI::appHelper());
	if (larpnet_scheme_get_current_for_user($uid) !== LARPNET_AUTO_SCHEME) {
		return;
	}

	$light = Theme::getStylesheetPath('larpnet');
	$dark  = $light . (str_contains($light, '?') ? '&' : '?') . http_build_query([
		'variant' => 'dark',
		'v'       => LARPNET_BUILD,
	]);

	$b .= '<meta name="color-scheme" content="light dark" />' . "\n";
	$b .= '<link rel="stylesheet" href="' . htmlspecialchars($dark) . '" type="text/css" media="screen and (prefers-color-scheme: dark)" />' . "\n";
}

/**
 * The top bar colour of a scheme (for <meta name="theme-color">), computed the
 * way style.php does it. Null for a scheme without its own file (custom).
 */
function larpnet_scheme_nav_bg(string $scheme, string $scheme_accent): ?string
{
	$file = __DIR__ . '/scheme/' . Strings::sanitizeFilePathItem($scheme) . '.php';
	if (!is_file($file)) {
		return null;
	}

	$nav_bg       = null;
	$topbar_color = null;
	include $file;

	return $topbar_color ?? $nav_bg;
}

function larpnet_app_banner_head(string &$b): void
{
	if (DI::args()->get(0) === 'oauth' || !empty($_REQUEST['return_authorize'])
		|| str_starts_with((string) DI::session()->get('return_path'), 'oauth')) {
		return;
	}

	// app-argument: Safari's banner shows "Open" when the app is installed,
	// and that opens this page in the app (larpnet-ios LinkRouter).
	$here = DI::baseUrl() . '/' . ltrim(DI::args()->getQueryString(), '/');
	$b .= '<meta name="apple-itunes-app" content="app-id=' . LARPNET_APP_STORE_ID
		. ', app-argument=' . htmlspecialchars($here, ENT_QUOTES) . '">' . "\n";

	$l10n = DI::l10n();
	$b .= "<script>window.LarpnetAppBanner = " . json_encode([
		'title' => $l10n->t('Larpnet app'),
		'close' => $l10n->t('Close'),
		'icon'  => 'view/theme/larpnet/img/larpnet-192.png',
		// Both apps open larpnet://open?url=<page>, so the banner can offer
		// "Open" (falls back to the store when the app isn't there).
		'scheme' => 'larpnet',
		// A page the apps have a screen for: once the app is known to be on
		// this phone, these get the full-screen "open in the app" prompt.
		'appPage' => LarpnetAppLinks::isAppPage(DI::args()->getCommand(), $_GET),
		// The apps add ?larpnet_app=<ios|android> to pages they open in the
		// browser: proof the app is installed, and no prompt in that tab.
		'marker' => 'larpnet_app',
		'prompt' => [
			'title'    => $l10n->t('Larpnet is in the app'),
			'text'     => $l10n->t('You have the Larpnet app on this phone. Open this page there.'),
			'button'   => $l10n->t('Open in the app'),
			'continue' => $l10n->t('Continue in the browser'),
		],
		'ios'    => [
			'url'    => LARPNET_APP_STORE_URL,
			'text'   => $l10n->t('Open this page in the app, or get it from the App Store'),
			'button' => $l10n->t('Open app'),
		],
		'android' => [
			'url'        => LARPNET_ANDROID_APP_URL,
			'package'    => 'pl.larpnet.android',
			'text'       => $l10n->t('Open this page in the app, or get it from Google Play'),
			'button'     => $l10n->t('Get'),
			'openText'   => $l10n->t('Open this page in the Larpnet app'),
			'openButton' => $l10n->t('Open app'),
		],
	], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ";</script>\n";

	DI::page()->registerStylesheet(larpnet_theme_asset('css/app-banner.css'));
	DI::page()->registerFooterScript(larpnet_theme_asset('js/app-banner.js'));
}

/**
 * Injects the site-wide Facebook/Google-Chat style floating chat bubble
 * (js/matrix-chat-widget.js) on every page, so chat is reachable as a popup
 * rather than only via a full-page navigation to larpnet_matrix. Reaches
 * into addon/larpnet_matrix/ via require_once to reuse its "is chat
 * actually configured" check, same pattern as src/Model/Profile.php's
 * getMatrixChatLink() and src/Worker/FcmPush.php + addon/larpnet_fcm/.
 * No-op (nothing injected) if the addon isn't available, isn't enabled in
 * Admin -> Addons, or isn't configured. The enabled-check matters on its
 * own: `larpnet_matrix_settings()` only looks at LARPNET_MATRIX_* env vars,
 * which stay set even if an admin disables the addon -- without this check
 * the bubble kept showing regardless of that toggle, since require_once-ing
 * the addon file directly bypasses Friendica's normal enabled-addon hook
 * dispatch entirely.
 */
function larpnet_matrix_chat_widget_head(string &$b): void
{
	// Never inject the corner bubble while already on the chat module itself
	// (the ?full=1 full-screen tab) -- a popup-to-open-chat affordance on top
	// of chat itself is redundant. Same DI::args()->get(0) module-name check
	// php/default.php's own profile-page branch already uses. This can only
	// ever affect the ?full=1 branch in practice: the corner-bubble's own
	// standalone document (larpnet_matrix_content()'s bare branch) calls
	// exit() inside its own content() return, which terminates the request
	// before initHead() -- and therefore this 'head' hook -- ever runs for
	// that document at all.
	if (DI::args()->get(0) === 'larpnet_matrix') {
		return;
	}
	// Nor on the apps' sign-in pages (OAuth): the page is one question for
	// someone logging in to the app, and the bubble covered it.
	if (DI::args()->get(0) === 'oauth') {
		return;
	}

	$addonFile = __DIR__ . '/../../../addon/larpnet_matrix/larpnet_matrix.php';
	if (!file_exists($addonFile)) {
		return;
	}
	if (!DI::addonHelper()->isAddonEnabled('larpnet_matrix')) {
		return;
	}
	require_once $addonFile;
	if (!function_exists('larpnet_matrix_settings') || !larpnet_matrix_settings()) {
		return;
	}

	// `user` only keys the widget's per-account warm-up marker in
	// localStorage (see matrix-chat-widget.js's maybeWarmUp()).
	$b .= "<script>window.LarpnetMatrixChat = " . json_encode([
		'chatUrl' => 'larpnet_matrix',
		'user'    => (string) DI::userSession()->getLocalUserNickname(),
	]) . ";</script>\n";

	DI::page()->registerStylesheet(larpnet_theme_asset('css/matrix-chat-widget.css'));
	DI::page()->registerFooterScript(larpnet_theme_asset('js/matrix-chat-widget.js'));
	// Chat message sound, played on a chat push (see js/chat-sound.js and sw.js).
	DI::page()->registerFooterScript(larpnet_theme_asset('js/chat-sound.js'));
}

// ---------------------------------------------------------------------------
// Content/nav hooks

function larpnet_item_photo_links(&$body_info): void
{
	$occurence = 0;
	$p         = Plaintext::getBoundariesPosition($body_info['html'], '<a', '>');
	while ($p !== false && ($occurence++ < 500)) {
		$link    = substr((string) $body_info['html'], $p['start'], $p['end'] - $p['start']);
		$matches = [];

		preg_match('/\/photos\/[\w]+\/image\/([\w]+)/', $link, $matches);
		if ($matches) {
			$newlink = str_replace($matches[0], "/photo/{$matches[1]}", $link);
			$newlink = preg_replace('#href="([^"]+)/contact/redir/(\d+)&url=([^"]+)"#', 'href="$1/contact/redir/$2&quiet=1&url=$3"', $newlink);
			$newlink = preg_replace('/\/[?&]zrl=([^&"]+)/', '', (string) $newlink);

			$body_info['html'] = str_replace($link, $newlink, $body_info['html']);
		}

		$p = Plaintext::getBoundariesPosition($body_info['html'], '<a', '>', $occurence);
	}
}

function larpnet_item_photo_menu(&$arr): void
{
	foreach ($arr['menu'] as $k => $v) {
		if (str_starts_with((string) $v, 'message/new/')) {
			$v               = 'javascript:addToModal(\'' . $v . '\'); return false;';
			$arr['menu'][$k] = $v;
		}
	}
}

function larpnet_contact_photo_menu(&$args): void
{
	$cid = $args['contact']['id'];

	$pmlink = $args['menu']['pm'][1] ?? '';

	foreach ($args['menu'] as $k => $v) {
		if ($k === 'status' || $k === 'profile' || $k === 'photos') {
			$v[2]                = (($args['contact']['network'] === 'dfrn') ? false : true);
			$args['menu'][$k][2] = $v[2];
		}
	}

	if (str_contains($pmlink, 'message/new/' . $cid)) {
		$args['menu']['pm'][3] = 'modal';
	}
}

function larpnet_remote_nav(array &$nav_info): void
{
	if (DI::mode()->has(Mode::MAINTENANCEDISABLED)) {
		$homelink = DI::userSession()->getMyUrl();
		if (!$homelink) {
			$homelink = DI::session()->get('visitor_home', '');
		}

		$fields = ['id', 'url', 'avatar', 'micro', 'name', 'nick', 'baseurl', 'updated'];
		if (DI::userSession()->isAuthenticated()) {
			$remoteUser = Contact::selectFirst($fields, ['uid' => DI::userSession()->getLocalUserId(), 'self' => true]);
		} elseif (!DI::userSession()->getLocalUserId() && DI::userSession()->getRemoteUserId()) {
			$remoteUser                = Contact::getById(DI::userSession()->getRemoteUserId(), $fields);
			$nav_info['nav']['remote'] = DI::l10n()->t('Guest');
		} elseif (DI::userSession()->getMyUrl()) {
			$remoteUser                = Contact::getByURL($homelink, null, $fields);
			$nav_info['nav']['remote'] = DI::l10n()->t('Visitor');
		} else {
			$remoteUser = null;
		}

		if (DBA::isResult($remoteUser)) {
			$nav_info['userinfo'] = [
				'icon' => Contact::getMicro($remoteUser),
				'name' => $remoteUser['name'],
			];
			$server_url = $remoteUser['baseurl'];
		}

		if (!DI::userSession()->getLocalUserId() && !empty($server_url) && !is_null($remoteUser)) {
			$nav_info['nav']['usermenu'][] = [$server_url . '/profile/' . $remoteUser['nick'], DI::l10n()->t('Status'), '', DI::l10n()->t('Your posts and conversations')];
			$nav_info['nav']['usermenu'][] = [$server_url . '/profile/' . $remoteUser['nick'] . '/profile', DI::l10n()->t('Profile'), '', DI::l10n()->t('Your profile page')];
			$nav_info['nav']['usermenu'][] = [$server_url . '/photos/' . $remoteUser['nick'], DI::l10n()->t('Photos'), '', DI::l10n()->t('Your photos')];
			$nav_info['nav']['usermenu'][] = [$server_url . '/profile/' . $remoteUser['nick'] . '/media', DI::l10n()->t('Media'), '', DI::l10n()->t('Your postings with media')];
			$nav_info['nav']['usermenu'][] = [$server_url . '/calendar/', DI::l10n()->t('Calendar'), '', DI::l10n()->t('Your calendar')];

			$nav_info['nav']['network']  = [$server_url . '/network', DI::l10n()->t('Network'), '', DI::l10n()->t('Conversations from your friends')];
			$nav_info['nav']['calendar'] = [$server_url . '/calendar', DI::l10n()->t('Calendar'), '', DI::l10n()->t('Calendar')];
			$nav_info['nav']['messages'] = [$server_url . '/message', DI::l10n()->t('Messages'), '', DI::l10n()->t('Private mail')];
			$nav_info['nav']['settings'] = [$server_url . '/settings', DI::l10n()->t('Settings'), '', DI::l10n()->t('Account settings')];
			$nav_info['nav']['contacts'] = [$server_url . '/contact', DI::l10n()->t('Contacts'), '', DI::l10n()->t('Manage/edit friends and contacts')];
			$nav_info['nav']['sitename'] = DI::config()->get('config', 'sitename');
		}
	}
}

function larpnet_display_item(&$arr): void
{
	$followThread = [];
	if (
		DI::userSession()->getLocalUserId()
		&& in_array($arr['item']['uid'], [0, DI::userSession()->getLocalUserId()])
		&& $arr['item']['gravity'] == Item::GRAVITY_PARENT
		&& !$arr['item']['self']
		&& !$arr['item']['mention']
	) {
		$followThread = [
			'menu'   => 'follow_thread',
			'title'  => DI::l10n()->t('Follow Thread'),
			'action' => 'doFollowThread(' . $arr['item']['id'] . ');',
			'href'   => '#',
		];
	}
	$arr['output']['follow_thread'] = $followThread;

	$completeThread = [];
	if (
		DI::userSession()->getLocalUserId()
		&& in_array($arr['item']['uid'], [0, DI::userSession()->getLocalUserId()])
		&& $arr['item']['network'] == Protocol::ACTIVITYPUB
		&& $arr['item']['gravity'] == Item::GRAVITY_PARENT
		&& !$arr['item']['self']
	) {
		$completeThread = [
			'menu'   => 'complete_thread',
			'title'  => DI::l10n()->t('Complete Thread'),
			'action' => 'doCompleteThread(' . $arr['item']['uri-id'] . ');',
			'href'   => '#',
		];
	}
	$arr['output']['complete_thread'] = $completeThread;
}

/**
 * Settings > Display: a button that makes this browser open web+mastodon://
 * and web+ap:// links on Larpnet (js/protocol-handler.js, Module\LarpnetOpenLink).
 */
function larpnet_protocol_handler_head(string &$b): void
{
	$l10n = DI::l10n();
	$b .= "<script>window.LarpnetProtocolHandler = " . json_encode([
		'url'         => DI::baseUrl() . '/open-link?target=%s',
		'title'       => $l10n->t('Fediverse links'),
		'description' => $l10n->t('Open web+mastodon:// links ("Follow", "Share" and "Open in your app" buttons on Mastodon and other fediverse sites) on Larpnet in this browser.'),
		'button'      => $l10n->t('Open them on Larpnet'),
		'done'        => $l10n->t('Done. Your browser may ask you to confirm.'),
		'unsupported' => $l10n->t('This browser does not support it.'),
	], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ";</script>\n";
	DI::page()->registerFooterScript(larpnet_theme_asset('js/protocol-handler.js'));
}
