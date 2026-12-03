<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Model;

use Friendica\Content\Feature;
use Friendica\Content\Text\BBCode;
use Friendica\Content\Text\HTML;
use Friendica\Core\Protocol;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Util\Network;
use Friendica\Util\Temporal;

/**
 * larpnet: what the web profile shows ("Profil" tab, "Kontakty" tab), for the native apps.
 *
 * The details mirror Module\Profile\Profile: the same fields, in the same order, and the custom
 * profile fields the viewer may see. The contact lists mirror Module\Profile\Contacts: hidden
 * when the person chose "hide my contacts", otherwise their own contact list with the same
 * filters (not the federated contact-relation table, which ignores that setting).
 */
class LarpnetProfileDetails
{
	/**
	 * The local user behind a public contact id, or 0 for a remote account.
	 */
	public static function ownerUid(int $publicContactId): int
	{
		$contact = Contact::getById($publicContactId, ['url', 'uid']);
		if (empty($contact) || $contact['uid'] != 0 || !Contact::isLocal($contact['url'])) {
			return 0;
		}

		return User::getIdForContactId($publicContactId);
	}

	/**
	 * Whether $viewerUid may see $ownerUid's followers/following (web: the "Kontakty" tab).
	 */
	public static function contactsVisible(int $ownerUid, int $viewerUid): bool
	{
		if ($ownerUid === $viewerUid) {
			return true;
		}

		$profile = Profile::getByUID($ownerUid);

		return empty($profile['hide-friends']);
	}

	/**
	 * The condition for $ownerUid's contacts, as on the web contacts tab.
	 *
	 * @param array $rel Contact::FOLLOWER/FRIEND for followers, SHARING/FRIEND for following
	 */
	public static function contactCondition(int $ownerUid, array $rel): array
	{
		return self::notFailed([
			'uid'     => $ownerUid,
			'rel'     => $rel,
			'blocked' => false,
			'pending' => false,
			'hidden'  => false,
			'archive' => false,
			'self'    => false,
			'network' => [Protocol::ACTIVITYPUB, Protocol::DFRN, Protocol::DIASPORA],
		]);
	}

	/**
	 * Adds "not failed" to a contact condition, counting NULL as not failed (as
	 * upstream's circle queries do): `'failed' => false` is SQL `failed = 0`, which
	 * drops every contact whose `failed` was never written.
	 */
	public static function notFailed(array $condition): array
	{
		return DBA::mergeConditions($condition, ['(`failed` IS NULL OR NOT `failed`)']);
	}

	/**
	 * The profile details of a public contact for $viewerUid.
	 *
	 * @return array{name: string, value: string}[] value is HTML
	 */
	public static function fields(int $publicContactId, int $viewerUid): array
	{
		$ownerUid = self::ownerUid($publicContactId);

		return $ownerUid ? self::localFields($ownerUid, $viewerUid) : self::remoteFields($publicContactId);
	}

	private static function localFields(int $ownerUid, int $viewerUid): array
	{
		$l10n    = DI::l10n();
		$profile = Profile::getByUID($ownerUid);
		$user    = User::getById($ownerUid, ['register_date', 'timezone']);
		$self    = Contact::selectFirst(['uri-id', 'name'], ['uid' => $ownerUid, 'self' => true]);
		if (empty($profile) || empty($user) || empty($self)) {
			return [];
		}

		$uriId  = (int) $self['uri-id'];
		$fields = [];

		if (Feature::isEnabled($ownerUid, Feature::MEMBER_SINCE)) {
			$fields[] = self::field($l10n->t('Joined:'), htmlspecialchars($l10n->mediumDate($user['register_date'])));
		}

		if (!empty($profile['dob']) && $profile['dob'] > DBA::NULL_DATE) {
			$dob = intval($profile['dob'])
				? $l10n->longDate($profile['dob'] . ' 00:00 +00:00')
				: $l10n->formatDateTimeByPattern('2001-' . substr((string) $profile['dob'], 5) . ' 00:00 +00:00', $l10n->t('d MMMM'));
			$fields[] = self::field($l10n->t('Birthday:'), htmlspecialchars($dob));

			if ($age = Temporal::getAgeByTimezone($profile['dob'], $user['timezone'] ?? '')) {
				$fields[] = self::field($l10n->t('Age: '), htmlspecialchars($l10n->tt('%d year old', '%d years old', $age)));
			}
		}

		if ($profile['xmpp']) {
			$fields[] = self::field($l10n->t('XMPP:'), self::cleanInput($uriId, $profile['xmpp']));
		}

		if ($profile['matrix']) {
			$fields[] = self::field($l10n->t('Matrix:'), self::cleanInput($uriId, $profile['matrix']));
		}

		if ($profile['homepage']) {
			$fields[] = self::field($l10n->t('Homepage:'), self::link($profile['homepage']) ?: self::cleanInput($uriId, $profile['homepage']));
		}

		$location = Profile::formatLocation($profile);
		if ($location !== '') {
			$fields[] = self::field($l10n->t('Location:'), self::cleanInput($uriId, $location));
		}

		if ($profile['pub_keywords']) {
			$tags = array_map(
				fn (string $tag): string => '<a href="' . DI::baseUrl() . '/search?tag=' . urlencode($tag) . '">#' . htmlspecialchars($tag) . '</a>',
				explode(', ', (string) $profile['pub_keywords']),
			);
			$fields[] = self::field($l10n->t('Tags:'), implode(' ', $tags));
		}

		// Custom fields: everything for the owner, otherwise what the viewer's contact entry
		// in the owner's list may see (public fields when there is none).
		$profileFieldRepo = DI::profileField();
		if ($ownerUid === $viewerUid) {
			$customFields = $profileFieldRepo->selectByUserId($ownerUid);
		} else {
			$viewerContactId = 0;
			if ($viewerUid) {
				$viewerUrl       = Contact::getById(Contact::getPublicIdByUserId($viewerUid), ['url'])['url'] ?? '';
				$viewerContactId = $viewerUrl ? Contact::getIdForURL($viewerUrl, $ownerUid, false) : 0;
			}
			$customFields = $profileFieldRepo->selectByContactId($viewerContactId, $ownerUid);
		}

		foreach ($customFields as $customField) {
			$fields[] = self::field(
				$customField->label,
				self::link($customField->value) ?: BBCode::convertForUriId($uriId, $customField->value),
			);
		}

		return $fields;
	}

	/**
	 * A remote account: what its server told us (web: the contact page).
	 */
	private static function remoteFields(int $publicContactId): array
	{
		$l10n    = DI::l10n();
		$contact = Contact::getById($publicContactId, ['location', 'xmpp', 'matrix', 'keywords']);
		if (empty($contact)) {
			return [];
		}

		$fields = [];
		if (!empty($contact['location'])) {
			$fields[] = self::field($l10n->t('Location:'), htmlspecialchars((string) $contact['location']));
		}
		if (!empty($contact['xmpp'])) {
			$fields[] = self::field($l10n->t('XMPP:'), htmlspecialchars((string) $contact['xmpp']));
		}
		if (!empty($contact['matrix'])) {
			$fields[] = self::field($l10n->t('Matrix:'), htmlspecialchars((string) $contact['matrix']));
		}
		if (!empty($contact['keywords'])) {
			$fields[] = self::field($l10n->t('Tags:'), htmlspecialchars((string) $contact['keywords']));
		}

		return $fields;
	}

	private static function field(string $label, string $html): array
	{
		return ['name' => rtrim(trim($label), ':'), 'value' => $html];
	}

	private static function link(string $input): string
	{
		$input = trim($input);
		if (!Network::isValidHttpUrl($input)) {
			return '';
		}

		$url = htmlspecialchars($input);

		return '<a href="' . $url . '" rel="noopener noreferrer me">' . $url . '</a>';
	}

	private static function cleanInput(int $uriId, string $input): string
	{
		return BBCode::convertForUriId($uriId, HTML::toBBCode($input));
	}
}
