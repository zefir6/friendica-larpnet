<?php

/**
 * SPDX-FileCopyrightText: 2010-2026 the Friendica project
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * What the help overlay (js/help-overlay.js) says about each part of the page.
 */

use Friendica\DI;

/**
 * Groups of [CSS selector, name, description]. The overlay shows only the
 * entries whose element is visible on the current page, so one list serves
 * every page; the first visible match of a selector is the one marked.
 * Keep descriptions to a few words: they are labels floating over the page,
 * some 35 of them at once on the busiest pages.
 *
 * Polish texts: the "help overlay" block at the end of view/lang/pl/strings.php.
 */
function larpnet_help_groups(): array
{
	$l10n = DI::l10n();

	return [
		[
			// Never shortened to their names while other labels can be.
			'full'  => true,
			'items' => [
				['#mobile-left-menu', $l10n->t('Side menu'), $l10n->t('Filters and tools of this page')],
				['#topbar-first a.nav-menu[href="community"]', $l10n->t('Larpnet'), $l10n->t('Public posts by people on Larpnet')],
				['#topbar-first a.nav-menu[href^="channel"]', $l10n->t('Channels'), $l10n->t('Posts picked by topic or popularity')],
				['#topbar-first a.nav-menu[href="network"]', $l10n->t('Contacts posts'), $l10n->t('Posts by those you follow. This is your feed.')],
				['#topbar-first .navbar-left #nav-directory-link', $l10n->t('People'), $l10n->t('People, groups and pages on this server')],
				['#nav-calendar-link', $l10n->t('Calendar'), $l10n->t('Larps and other events')],
				['#nav-media-link', $l10n->t('My media'), $l10n->t('Your photos, posts with media and files')],
				['#nav-contacts-link', $l10n->t('Contacts'), $l10n->t('Those you follow and who follow you, like friends on Facebook')],
				['#nav-global-link', $l10n->t('Global Community'), $l10n->t('Public posts from other servers, by those whom people on this server follow')],
				['#search-box, #topbar-first [data-target="#search-mobile"]', $l10n->t('Search'), $l10n->t('Posts, @people, !groups and #tags')],
				['#nav-notifications-menu-btn', $l10n->t('Notifications'), $l10n->t('Comments, likes, mentions, requests')],
				['#nav-help-overlay-btn', $l10n->t('Help'), $l10n->t('Shows these labels on any page')],
				['#main-menu, .offcanvas-right-toggle', $l10n->t('Your menu'), $l10n->t('Profile, photos, settings, sign out')],
			],
		],
		[
			'items' => [
				['#network-commented-tab', $l10n->t('Latest Activity'), $l10n->t('Newest comments first')],
				['#network-received-tab, #network-received-tab-xs', $l10n->t('Latest Posts'), $l10n->t('In order of arrival on Larpnet')],
				['#network-created-tab', $l10n->t('Latest Creation'), $l10n->t('In order of writing')],
				['#network-mention-tab', $l10n->t('Personal'), $l10n->t('Conversations that involve you')],
				['#network-star-tab', $l10n->t('Bookmarked'), $l10n->t('Posts you bookmarked')],
				['body:not(.mod-network) #tabmenu ul.tabs', $l10n->t('Tabs'), $l10n->t('Parts of this page')],
				['#tabmenu .dropdown-toggle', $l10n->t('More tabs'), $l10n->t('Tabs that did not fit')],
				['a#jotOpen', $l10n->t('New post'), $l10n->t('Write something and choose who sees it')],
				['#mention-link', $l10n->t('Write to this profile'), $l10n->t('A post that mentions them')],
				['#new-event-link', $l10n->t('New event'), $l10n->t('Add it and share it with others')],
				['#fc-header', $l10n->t('Calendar view'), $l10n->t('Change the date, or month, week and day')],
				['#contacts-search-form', $l10n->t('Search your contacts'), $l10n->t('Only among your contacts')],
				['#contact-list', $l10n->t('Contact list'), $l10n->t('Click a name to open the contact')],
			],
		],
		[
			'items' => [
				['aside .vcard', $l10n->t('Profile card'), $l10n->t('Who it is; follow or write to them here')],
				['aside .widget-contacts, aside #contact-block', $l10n->t('Profile contacts'), $l10n->t('People connected with this profile')],
				['#category-sidebar', $l10n->t('Categories'), $l10n->t('Posts from one category')],
				['#circle-sidebar', $l10n->t('Circles'), $l10n->t('Your own sets of contacts')],
				['#group-sidebar', $l10n->t('Groups'), $l10n->t('Your groups; + creates a new one')],
				['#pages-sidebar', $l10n->t('Pages'), $l10n->t('Pages you follow; + creates a new one')],
				['#datebrowse-sidebar', $l10n->t('Archives'), $l10n->t('Older posts by month')],
				['#accounttype-sidebar', $l10n->t('Account Types'), $l10n->t('Only people, organisations or groups')],
				['#channel-sidebar', $l10n->t('Channels'), $l10n->t('Posts picked by topic or popularity')],
				['#file-sidebar', $l10n->t('Saved Folders'), $l10n->t('Posts you saved in folders')],
				['#community-no-sharer-sidebar', $l10n->t('Own Contacts'), $l10n->t('Show or hide those you follow')],
				['#saved-search-list', $l10n->t('Saved Searches'), $l10n->t('Searches you saved')],
				['#peoplefind-sidebar', $l10n->t('Find People'), $l10n->t('By name or interest, or from suggestions')],
				['#follow-sidebar', $l10n->t('Add New Contact'), $l10n->t('Paste an address: name@example.com')],
				['#rel-sidebar', $l10n->t('Relationships'), $l10n->t('Only followed, followers or mutual')],
				['#sidebar-calendar', $l10n->t('Export'), $l10n->t('Download the calendar as a file')],
				['#sidebar-calendar-feed', $l10n->t('Calendar subscription'), $l10n->t('These events in your phone calendar')],
				['aside .settings-widget', $l10n->t('Settings sections'), $l10n->t('Account, profile, look, notifications')],
			],
		],
		[
			// Selectors below are looked up inside one post, the first one on
			// screen that has action buttons.
			'within' => '.wall-item-container',
			'items'  => [
				['.contact-photo-wrapper, .wall-item-photo-wrapper, .contact-photo', $l10n->t('Author'), $l10n->t('Opens the author\'s profile')],
				['[id^="comment-"].button-comments', $l10n->t('Comment'), $l10n->t('Write under the post')],
				['[id^="announce-"]', $l10n->t('Share on'), $l10n->t('Pass it to your followers')],
				['[id^="shareMenuOptions-"]', $l10n->t('Share on'), $l10n->t('To your followers, or as a quote')],
				['[id^="share-"]', $l10n->t('Quote'), $l10n->t('Your post with this one inside')],
				['[id^="like-"]', $l10n->t('Like'), $l10n->t('Tell the author you like it')],
				['[id^="dislike-"]', $l10n->t('Dislike'), $l10n->t('Tell the author you do not')],
				['[id^="attendyes-"]', $l10n->t('Going'), $l10n->t('You will come to the event')],
				['[id^="attendno-"]', $l10n->t('Not going'), $l10n->t('You will not come')],
				['[id^="attendmaybe-"]', $l10n->t('Maybe'), $l10n->t('You do not know yet')],
				['[id^="dropdownMenuOptions-"]', $l10n->t('More'), $l10n->t('Bookmark, hide, report and more')],
				['.item-select, .checkbox:has(.item-select)', $l10n->t('Select'), $l10n->t('Tick posts to delete them together')],
			],
		],
		[
			'items' => [
				['#larpnet-chat-bubble', $l10n->t('Chat'), $l10n->t('Private and group conversations')],
				['#back-to-top', $l10n->t('Back to top'), $l10n->t('To the start of the page')],
			],
		],
	];
}

/** Adds the help overlay for signed-in users; the buttons are in nav.tpl. */
function larpnet_help_overlay_head(string &$b): void
{
	$l10n = DI::l10n();
	$b .= '<script>window.LarpnetHelp = ' . json_encode([
		'title'  => $l10n->t('What is what on this page'),
		'hint'   => $l10n->t('Scroll to see labels for the rest of the page'),
		'close'  => $l10n->t('Close'),
		'groups' => larpnet_help_groups(),
	], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ";</script>\n";

	DI::page()->registerStylesheet(larpnet_theme_asset('css/help-overlay.css'));
	DI::page()->registerFooterScript(larpnet_theme_asset('js/help-overlay.js'));
}
