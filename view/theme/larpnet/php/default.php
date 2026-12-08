<?php
/**
 * Copyright (C) 2010-2024, the Friendica project
 * SPDX-FileCopyrightText: 2010-2024 the Friendica project
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * The default site template
 */

?>
<!DOCTYPE html>
<?php

use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\Profile;

require_once 'view/theme/larpnet/theme.php';
require_once 'view/theme/larpnet/php/larpnet_boot.php';
require_once 'view/theme/larpnet/php/scheme.php';

//	$minimal = is_modal();
$minimal ??= false;

$basepath            = DI::baseUrl()->getPath() ? "/" . DI::baseUrl()->getPath() . "/" : "/";
$larpnet             = "view/theme/larpnet";
$view_mode_class     = (DI::mode()->isMobile() || DI::mode()->isMobile()) ? 'mobile-view' : 'desktop-view';
$is_singleuser       = DI::config()->get('system', 'singleuser');
$is_singleuser_class = $is_singleuser ? "is-singleuser" : "is-not-singleuser";
?>
<html lang="<?php echo DI::l10n()->getCurrentLang(); ?>">
	<head>
		<title><?php if (!empty($page['title'])) {
			echo $page['title'];
		} ?></title>
		<meta request="<?php echo htmlspecialchars($_REQUEST['pagename'] ?? '') ?>">
		<script  type="text/javascript">var baseurl = "<?php echo (string) DI::baseUrl(); ?>";</script>
		<script type="text/javascript">var larpnet = "<?php echo 'view/theme/larpnet'; ?>";</script>
<?php
		// Because we use minimal for modals the header and the included js stuff should be only loaded
		// if the page is an standard page (so we don't have it twice for modals)
		//
		/// @todo Think about to move js stuff in the footer
		if (!$minimal && !empty($page['htmlhead'])) {
			echo $page['htmlhead'];
		}

// Add the theme color meta
// It makes mobile Chrome UI match Larpnet's top bar color.
$uid           = Profile::getThemeUid($a);
$scheme        = larpnet_scheme_get_current_for_user($uid);
$scheme_accent = DI::pConfig()->get($uid, 'larpnet', 'scheme_accent')
		?: DI::config()->get('larpnet', 'scheme_accent') ?: LARPNET_SCHEME_ACCENT_PURPLE;
$default_nav_bg = DI::pConfig()->get($uid, 'larpnet', 'nav_bg', DI::config()->get('larpnet', 'nav_bg', '#708fa0'));

if ($scheme === LARPNET_AUTO_SCHEME) {
	echo '<meta name="theme-color" media="(prefers-color-scheme: light)" content="' . (larpnet_scheme_nav_bg('light', $scheme_accent) ?? $default_nav_bg) . '" />';
	echo '<meta name="theme-color" media="(prefers-color-scheme: dark)" content="' . (larpnet_scheme_nav_bg('dark', $scheme_accent) ?? $default_nav_bg) . '" />';
} else {
	echo '<meta name="theme-color" content="' . (larpnet_scheme_nav_bg($scheme, $scheme_accent) ?? $default_nav_bg) . '" />';
}
?>
	</head>

	<body id="top" class="mod-<?php echo $page['module'] . " " . $is_singleuser_class . " " . $view_mode_class;?>">
<?php
	if (!empty($page['nav']) && !$minimal) {
		echo str_replace(
			"~config.sitename~",
			DI::config()->get('config', 'sitename'),
			str_replace(
				"~system.banner~",
				DI::config()->get('system', 'banner'),
				$page['nav'],
			),
		);
	};

// Full-width profile banner (profile pages only, toggleable via theme admin settings)
$profileBannerHtml = '';
if (!$minimal && DI::config()->get('larpnet', 'profile_banner', 1) && DI::args()->get(0) === 'profile') {
	$profileNick      = DI::args()->get(1);
	$profileBannerUrl = '';
	$isOwnProfile     = false;
	$showBanner       = true;

	if ($profileNick) {
		$profileUser = DBA::selectFirst('user', ['uid'], ['nickname' => $profileNick]);
		if (DBA::isResult($profileUser)) {
			$profileUid = $profileUser['uid'];
			// Respect the profile owner's own banner preference
			if (!DI::pConfig()->get($profileUid, 'larpnet', 'profile_banner', 1)) {
				$showBanner = false;
			} else {
				if (DBA::exists('photo', ['uid' => $profileUid, 'photo-type' => 11])) {
					$selfContact = Contact::selectFirst(['id'], ['uid' => $profileUid, 'self' => true]);
					if ($selfContact) {
						$profileBannerUrl = '/photo/header/' . $selfContact['id'];
					}
				}
				$isOwnProfile = (DI::userSession()->getLocalUserId() == $profileUid);
			}
		} else {
			$remoteContact = Contact::selectFirst(['id', 'header'], ['nick' => $profileNick, 'uid' => 0]);
			if (DBA::isResult($remoteContact) && !empty($remoteContact['header'])) {
				$scheme = parse_url((string) $remoteContact['header'], PHP_URL_SCHEME);
				if (in_array($scheme, ['http', 'https'], true)) {
					$profileBannerUrl = $remoteContact['header'];
				}
			}
		}
	}

	if ($showBanner) {
		$bannerStyle = $profileBannerUrl
			? ' style="background-image: url(\'' . htmlspecialchars((string) $profileBannerUrl) . '\')"'
			: '';
		if ($isOwnProfile && !$profileBannerUrl) {
			// First-time, no banner set yet -- an inviting prompt instead of
			// a bare edit icon on blank space. A Facebook migrant expects a
			// cover photo to already be there; an empty one reads as broken
			// unless we explain why and offer the one click to fix it.
			// The pill makes it read as a button (tester feedback 2026-12: grey
			// text on grey read as a broken picture), and the link opens the
			// banner form itself, not the list of collapsed addon panels.
			$editBtn = '<a href="/settings/addons/larpnet_banner" id="change-profile-banner" class="prompt" target="_top"><span class="larpnet-banner-pill"><i class="ri ri-image-add-line" aria-hidden="true"></i> Dodaj zdjęcie w tle</span></a>';
		} elseif ($isOwnProfile) {
			$editBtn = '<a href="/settings/addons/larpnet_banner" id="change-profile-banner" target="_top" title="Zmień zdjęcie w tle" aria-label="Zmień zdjęcie w tle"><i class="ri ri-image-edit-line" aria-hidden="true"></i></a>';
		} else {
			$editBtn = '';
		}
		$profileBannerHtml = '<div id="profile-page-banner"' . $bannerStyle . '>' . $editBtn . '</div>';
	}
}
echo $profileBannerHtml;

// special minimal style for modal dialogs
if ($minimal) {
	?>
		<!-- <?php echo __FILE__ ?> -->
		<section class="minimal">
			<?php if (!empty($page['content'])) {
				echo $page['content'];
			} ?>
			<div id="page-footer"></div>
		</section>
<?php
} else {
	// the style for all other pages
	?>
		<main>
			<div class="container">
				<div class="row">
<?php
					// larpnet_matrix's own full-screen chat page (?full=1,
					// see addon/larpnet_matrix/CLAUDE.md) has no use for the
					// contacts/suggestions aside -- same no-aside, full-width
					// treatment as the homepage/lostpass below, so the chat
					// isn't squeezed into the narrow col-lg-7 reading column.
					// trim(): nginx's rewrite sets pagename to the full
					// request path INCLUDING its leading slash (e.g.
					// "/larpnet_matrix", not "larpnet_matrix") -- see
					// src/App/Arguments.php's own "maybe a nginx problem"
					// comment and matching trim('/\\') call. A bare
					// in_array() against "larpnet_matrix" never matched
					// because of this (confirmed live: still col-lg-7 after
					// deploying, not just a watchtower delay).
					$larpnet_matrix_pagename = trim((string) ($_REQUEST['pagename'] ?? ''), '/\\');
	if ((empty($larpnet_matrix_pagename) || !in_array($larpnet_matrix_pagename, ['lostpass', 'larpnet_matrix'], true)) && ($_SERVER['REQUEST_URI'] != $basepath)) {
		echo '
					<aside class="col-lg-3 col-md-3 offcanvas-sm offcanvas-xs">';

		if (!empty($page['aside'])) {
			echo $page['aside'];
		}

		if (!empty($page['right_aside'])) {
			echo $page['right_aside'];
		}

		echo '
					</aside>

					<div class="col-lg-7 col-md-7 col-sm-12 col-xs-12" id="content" tabindex="0">
						<section class="sectiontop ';
		echo $page['section'] ?? '';
		echo '-content-wrapper">';
		if (!empty($page['content'])) {
			echo $page['content'];
		}
		echo '
							<div id="pause"></div> <!-- The pause/resume Ajax indicator -->
						</section>
					</div>
						';
	} else {
		echo '
					<section class="col-lg-12 col-md-12 col-sm-12 col-xs-12" id="content" style="margin-top:50px;">';
		if (!empty($page['content'])) {
			echo $page['content'];
		}
		echo '
					</section>
					';
	}
	?>
				</div><!--row-->
			</div><!-- container -->

			<div id="back-to-top" title="<?php echo DI::l10n()->t('Back to top')?>"><i class="ri ri-arrow-up-line" aria-hidden="true"></i></div>
		</main>

		<footer>
			<?php echo $page['footer'] ?? ''; ?>
		</footer>
<?php } ?> <!-- End of condition if $minimal else the rest -->
	</body>
