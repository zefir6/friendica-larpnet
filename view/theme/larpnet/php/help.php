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
 *
 * Polish texts: the "help overlay" block at the end of view/lang/pl/strings.php.
 */
function larpnet_help_groups(): array
{
	$l10n = DI::l10n();

	return [
		[
			'title' => $l10n->t('Top bar'),
			'items' => [
				['#mobile-left-menu', $l10n->t('Side menu'), $l10n->t('Opens the side column with filters and other tools of this page.')],
				['#topbar-first a.nav-menu[href="community"]', $l10n->t('Larpnet'), $l10n->t('Public posts by people who have an account on Larpnet.')],
				['#topbar-first a.nav-menu[href^="channel"]', $l10n->t('Channels'), $l10n->t('Posts picked by topic, language or popularity.')],
				['#topbar-first a.nav-menu[href="network"]', $l10n->t('Contacts posts'), $l10n->t('Your home page: posts by the people, groups and pages you follow. The number shows how many are new.')],
				['#topbar-first .navbar-left #nav-directory-link', $l10n->t('People'), $l10n->t('The list of people, groups and pages on Larpnet. Find someone here and follow them.')],
				['#nav-calendar-link', $l10n->t('Calendar'), $l10n->t('Larps and other events: yours and those shared by your contacts.')],
				['#nav-contacts-link', $l10n->t('Contacts'), $l10n->t('Everyone you follow and everyone who follows you. Manage them and put them in circles here.')],
				['#nav-global-link', $l10n->t('Global Community'), $l10n->t('Public posts from the whole network: Larpnet and other servers connected to it, such as Mastodon.')],
				['#search-box, #topbar-first [data-target="#search-mobile"]', $l10n->t('Search'), $l10n->t('Finds posts, people (@name), groups (!group) and topics (#tag).')],
				['#nav-notifications-menu-btn', $l10n->t('Notifications'), $l10n->t('Comments, likes, mentions and follow requests. The number shows how many you have not read.')],
				['#nav-help-overlay-btn', $l10n->t('Help'), $l10n->t('Opens and closes these descriptions. Works on every page.')],
				['#main-menu, .offcanvas-right-toggle', $l10n->t('Your menu'), $l10n->t('Your profile, photos, groups and pages, settings and signing out.')],
			],
		],
		[
			'title' => $l10n->t('This page'),
			'items' => [
				['#network-commented-tab', $l10n->t('Latest Activity'), $l10n->t('Posts with the newest comments come first.')],
				['#network-received-tab, #network-received-tab-xs', $l10n->t('Latest Posts'), $l10n->t('Posts that reached Larpnet most recently come first.')],
				['#network-created-tab', $l10n->t('Latest Creation'), $l10n->t('Posts in the order they were written, newest first.')],
				['#network-mention-tab', $l10n->t('Personal'), $l10n->t('Only conversations that mention you or that you take part in.')],
				['#network-star-tab', $l10n->t('Bookmarked'), $l10n->t('Only posts you bookmarked.')],
				['body:not(.mod-network) #tabmenu ul.tabs', $l10n->t('Tabs'), $l10n->t('Switch between the parts of this page.')],
				['#tabmenu .dropdown-toggle', $l10n->t('More tabs'), $l10n->t('The tabs that did not fit on the screen.')],
				['a#jotOpen', $l10n->t('New post'), $l10n->t('Write a post. You choose who can see it: everyone, only Larpnet or only the people you pick.')],
				['#mention-link', $l10n->t('Write to this profile'), $l10n->t('Starts a post that mentions this person or group.')],
				['#new-event-link', $l10n->t('New event'), $l10n->t('Adds an event to your calendar. You can share it with others.')],
				['#fc-header', $l10n->t('Calendar view'), $l10n->t('Move between dates and switch between month, week, day and list.')],
				['#contacts-search-form', $l10n->t('Search your contacts'), $l10n->t('Finds someone among the people you already have in your contacts.')],
				['#contact-list', $l10n->t('Contact list'), $l10n->t('Click a name to open the contact. The picture opens a menu with more actions.')],
			],
		],
		[
			'title' => $l10n->t('Side column'),
			'items' => [
				['aside .vcard', $l10n->t('Profile card'), $l10n->t('Who this is, with buttons to follow or write to them when it is someone else.')],
				['aside .widget-contacts, aside #contact-block', $l10n->t('Profile contacts'), $l10n->t('People connected with this profile.')],
				['#category-sidebar', $l10n->t('Categories'), $l10n->t('Shows only the posts this profile filed under a category.')],
				['#circle-sidebar', $l10n->t('Circles'), $l10n->t('Your own sets of contacts, such as friends or a larp crew. Click one to see only them; the pencil edits circles.')],
				['#group-sidebar', $l10n->t('Groups'), $l10n->t('Groups you belong to. Click one to read its posts; the plus creates a new group.')],
				['#pages-sidebar', $l10n->t('Pages'), $l10n->t('Pages you follow, such as larps and organisers. The plus creates a new page.')],
				['#datebrowse-sidebar', $l10n->t('Archives'), $l10n->t('Older posts by year and month.')],
				['#accounttype-sidebar', $l10n->t('Account Types'), $l10n->t('Shows only people, only organisations, only news or only groups.')],
				['#channel-sidebar', $l10n->t('Channels'), $l10n->t('Posts picked by topic, language or popularity.')],
				['#file-sidebar', $l10n->t('Saved Folders'), $l10n->t('Posts you saved to your own folders.')],
				['#community-no-sharer-sidebar', $l10n->t('Own Contacts'), $l10n->t('Includes or hides posts by people you already follow.')],
				['#saved-search-list', $l10n->t('Saved Searches'), $l10n->t('Searches you saved, one click away.')],
				['#peoplefind-sidebar', $l10n->t('Find People'), $l10n->t('Search for people by name or interest, or browse suggestions.')],
				['#follow-sidebar', $l10n->t('Add New Contact'), $l10n->t('Follow someone from any connected server: paste their address, for example name@example.com.')],
				['#rel-sidebar', $l10n->t('Relationships'), $l10n->t('Shows only people you follow, only your followers or only those where it is mutual.')],
				['#sidebar-calendar', $l10n->t('Calendars'), $l10n->t('Choose whose events the calendar shows.')],
				['#sidebar-calendar-feed', $l10n->t('Calendar subscription'), $l10n->t('A link that shows your Larpnet events in the calendar on your phone or computer.')],
				['aside .settings-widget', $l10n->t('Settings sections'), $l10n->t('Account, profile, look, notifications and other settings.')],
			],
		],
		[
			'title' => $l10n->t('A post'),
			// Selectors below are looked up inside one post, the first one on
			// screen that has action buttons.
			'within' => '.wall-item-container',
			'items'  => [
				['.contact-photo-wrapper, .wall-item-photo-wrapper, .contact-photo', $l10n->t('Author'), $l10n->t('The picture and name lead to the author\'s profile.')],
				['[id^="comment-"].button-comments', $l10n->t('Comment'), $l10n->t('Write a comment under the post.')],
				['[id^="announce-"]', $l10n->t('Share on'), $l10n->t('Passes the post on to your followers as it is.')],
				['[id^="shareMenuOptions-"]', $l10n->t('Share on'), $l10n->t('Pass the post on to your followers or quote it in your own.')],
				['[id^="share-"]', $l10n->t('Quote'), $l10n->t('A new post of yours with this one quoted inside.')],
				['[id^="like-"]', $l10n->t('Like'), $l10n->t('Tells the author you like it. Click again to take it back.')],
				['[id^="dislike-"]', $l10n->t('Dislike'), $l10n->t('Tells the author you do not like it. Click again to take it back.')],
				['[id^="attendyes-"]', $l10n->t('Going'), $l10n->t('Event reply: you will be there.')],
				['[id^="attendno-"]', $l10n->t('Not going'), $l10n->t('Event reply: you will not be there.')],
				['[id^="attendmaybe-"]', $l10n->t('Maybe'), $l10n->t('Event reply: you are not sure yet.')],
				['[id^="dropdownMenuOptions-"]', $l10n->t('More'), $l10n->t('Bookmark, save to a folder, hide, report and other actions for this post.')],
				['.item-select, .checkbox:has(.item-select)', $l10n->t('Select'), $l10n->t('Tick several posts to delete them together.')],
			],
		],
		[
			'title' => $l10n->t('Corner of the screen'),
			'items' => [
				['#larpnet-chat-bubble', $l10n->t('Chat'), $l10n->t('Private conversations, one to one or in a group. The number shows unread conversations.')],
				['#back-to-top', $l10n->t('Back to top'), $l10n->t('Scrolls to the beginning of the page.')],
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
		'intro'  => $l10n->t('Numbers on the page match the list. Point at or click either one to see its counterpart.'),
		'close'  => $l10n->t('Close'),
		'groups' => larpnet_help_groups(),
	], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ";</script>\n";

	DI::page()->registerStylesheet(larpnet_theme_asset('css/help-overlay.css'));
	DI::page()->registerFooterScript(larpnet_theme_asset('js/help-overlay.js'));
}
