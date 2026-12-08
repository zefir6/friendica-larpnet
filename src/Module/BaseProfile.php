<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module;

use Friendica\BaseModule;
use Friendica\Content\Feature;
use Friendica\Content\Nav;
use Friendica\Core\Renderer;
use Friendica\DI;
use Friendica\Event\ArrayFilterEvent;
use Friendica\Model\User;

class BaseProfile extends BaseModule
{
	/**
	 * Returns the HTML for the profile pages tabs
	 *
	 * @param string $current
	 * @param bool   $is_owner
	 * @param string $nickname
	 * @return string
	 * @throws \Friendica\Network\HTTPException\InternalServerErrorException
	 */
	public static function getTabsHTML(string $current, bool $is_owner, string $nickname, bool $hide_friends)
	{
		$baseProfileUrl = DI::baseUrl() . '/profile/' . $nickname;

		// larpnet: on your own pages, media, calendar and contacts are separate
		// top-bar entries, not parts of your profile. A visitor still finds all
		// of somebody's pages in these tabs.
		if ($is_owner && in_array($current, ['photos', 'media', 'files'])) {
			return self::getOwnMediaTabsHTML($current, $baseProfileUrl);
		}
		if ($is_owner && in_array($current, ['calendar', 'contacts'])) {
			Nav::setSelected($current);
			return '';
		}

		$tabs = [
			[
				'label'     => DI::l10n()->t('Profile'),
				'url'       => $baseProfileUrl . '/profile',
				'sel'       => $current == 'profile' ? 'active' : '',
				'title'     => DI::l10n()->t('Profile Details'),
				'id'        => 'profile-tab',
				'accesskey' => 'r',
			],
			[
				'label'     => DI::l10n()->t('Posts'),
				'url'       => $baseProfileUrl . '/conversations',
				'sel'       => $current == 'status' ? 'active' : '',
				'title'     => DI::l10n()->t('All posts'),
				'id'        => 'status-tab',
				'accesskey' => 'm',
			],
		];

		if ($is_owner) {
			// larpnet: a shortcut to the first of the media pages
			$tabs[] = self::getMediaTabs($current, $baseProfileUrl)[0];
		} else {
			array_push($tabs, ...self::getMediaTabs($current, $baseProfileUrl));

			$owner = User::getByNickname($nickname, ['uid']);
			if (DI::userSession()->isAuthenticated() || $owner && Feature::isEnabled($owner['uid'], Feature::PUBLIC_CALENDAR)) {
				$tabs[] = [
					'label'     => DI::l10n()->t('Calendar'),
					'url'       => DI::baseUrl() . '/calendar/show/' . $nickname,
					'sel'       => $current == 'calendar' ? 'active' : '',
					'title'     => DI::l10n()->t('Calendar'),
					'id'        => 'calendar-tab',
					'accesskey' => 'c',
				];
			}
		}

		if ($is_owner) {
			// 'group' => 'owner' (larpnet): lets common_tabs.tpl set these
			// visually apart from the public tabs next to them -- a visitor
			// never gets these tabs at all (this whole block is already
			// gated on $is_owner), this is purely about how the owner's own
			// tab bar reads ("these are just for you" vs "everyone sees
			// these").
			$tabs[] = [
				'label'     => DI::l10n()->t('Personal notes'),
				'url'       => DI::baseUrl() . '/notes',
				'sel'       => $current == 'notes' ? 'active' : '',
				'title'     => DI::l10n()->t('Only you can see these'),
				'id'        => 'notes-tab',
				'accesskey' => 't',
				'group'     => 'owner',
			];
			$tabs[] = [
				'label'     => DI::l10n()->t('Scheduled posts'),
				'url'       => $baseProfileUrl . '/schedule',
				'sel'       => $current == 'schedule' ? 'active' : '',
				'title'     => DI::l10n()->t('Posts that are scheduled for publishing'),
				'id'        => 'schedule-tab',
				'accesskey' => 'o',
				'group'     => 'owner',
			];
		}

		if (!$is_owner && !$hide_friends) {
			$tabs[] = [
				'label'     => DI::l10n()->t('Contacts'),
				'url'       => $baseProfileUrl . '/contacts',
				'sel'       => $current == 'contacts' ? 'active' : '',
				'title'     => DI::l10n()->t('Contacts'),
				'id'        => 'viewcontacts-tab',
				'accesskey' => 'k',
			];
		}

		if (DI::session()->get('new_member') && $is_owner) {
			$tabs[] = [
				'label' => DI::l10n()->t('Tips for New Members'),
				'url'   => DI::baseUrl() . '/newmember',
				'sel'   => false,
				'title' => DI::l10n()->t('Tips for New Members'),
				'id'    => 'newmember-tab',
			];
		}

		$hook_data = ['is_owner' => $is_owner, 'nickname' => $nickname, 'tab' => $current, 'tabs' => $tabs];

		$eventDispatcher = DI::eventDispatcher();

		$hook_data = $eventDispatcher->dispatch(
			new ArrayFilterEvent(ArrayFilterEvent::PROFILE_TABS, $hook_data),
		)->getArray();

		$tpl = Renderer::getMarkupTemplate('common_tabs.tpl');

		return Renderer::replaceMacros($tpl, ['$tabs' => $hook_data['tabs'], '$more' => DI::l10n()->t('More')]);
	}

	private static function getMediaTabs(string $current, string $baseProfileUrl): array
	{
		return [
			[
				'label'     => DI::l10n()->t('Photos'),
				'url'       => $baseProfileUrl . '/photos',
				'sel'       => $current == 'photos' ? 'active' : '',
				'title'     => DI::l10n()->t('Photo Albums'),
				'id'        => 'photo-tab',
				'accesskey' => 'h',
			],
			[
				'label'     => DI::l10n()->t('Media posts'),
				'url'       => $baseProfileUrl . '/media',
				'sel'       => $current == 'media' ? 'active' : '',
				'title'     => DI::l10n()->t('Posts containing media'),
				'id'        => 'media-tab',
				'accesskey' => 'd',
			],
		];
	}

	/** larpnet: the tabs behind the top bar's media entry */
	private static function getOwnMediaTabsHTML(string $current, string $baseProfileUrl): string
	{
		Nav::setSelected('larpnet_media');

		$tabs   = self::getMediaTabs($current, $baseProfileUrl);
		$tabs[] = [
			'label' => DI::l10n()->t('Files'),
			'url'   => DI::baseUrl() . '/settings/attachments',
			'sel'   => $current == 'files' ? 'active' : '',
			'title' => DI::l10n()->t('My uploaded files'),
			'id'    => 'files-tab',
		];

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('common_tabs.tpl'), ['$tabs' => $tabs, '$more' => DI::l10n()->t('More')]);
	}
}
