<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Model;

use Friendica\Core\L10n;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Security\OAuth;
use Friendica\Util\Strings;

/**
 * larpnet: groups and pages run from a person's account ("linked accounts": Friendica's
 * additional accounts, `user.parent-uid`). They have no password of their own and are used by
 * switching to them -- /delegation on the web, a token from tokenFor() in the apps.
 * Used by Module\Register (web form) and Module\Api\Mastodon\LarpnetLinkedAccounts.
 */
final class LarpnetLinkedAccount
{
	/** register type => [page-flags, account-type] */
	public const TYPES = [
		User::PUBGROUP => [User::PAGE_FLAGS_COMMUNITY, User::ACCOUNT_TYPE_COMMUNITY],
		User::RESGROUP => [User::PAGE_FLAGS_COMM_MAN, User::ACCOUNT_TYPE_COMMUNITY],
		User::PRIGROUP => [User::PAGE_FLAGS_PRVGROUP, User::ACCOUNT_TYPE_COMMUNITY],
		User::ORGPAGE  => [User::PAGE_FLAGS_NORMAL, User::ACCOUNT_TYPE_ORGANISATION],
		User::NEWSPAGE => [User::PAGE_FLAGS_NORMAL, User::ACCOUNT_TYPE_NEWS],
	];

	public static function isGroupType(string $type): bool
	{
		return in_array($type, [User::PUBGROUP, User::RESGROUP, User::PRIGROUP], true);
	}

	/**
	 * Creates a group or page for $parentUid. Returns the new user row.
	 *
	 * @throws \Exception with a message for the person (bad name, taken address, ...)
	 */
	public static function create(int $parentUid, string $name, string $nickname, string $type): array
	{
		if (!isset(self::TYPES[$type])) {
			throw new \Exception(DI::l10n()->t('Please choose a type.'));
		}
		[$pageFlags, $accountType] = self::TYPES[$type];

		$parent = DBA::selectFirst('user', ['email', 'parent-uid', 'language'], ['uid' => $parentUid, 'account_removed' => false]);
		if (!DBA::isResult($parent) || !empty($parent['parent-uid'])) {
			throw new \Exception(DI::l10n()->t('Only parent users can create additional accounts.'));
		}

		$password = Strings::getRandomHex(32);
		$result   = User::create([
			'username'       => trim($name),
			'nickname'       => strtolower(trim($nickname)),
			'email'          => $parent['email'],
			'password1'      => $password,
			'confirm'        => $password,
			'verified'       => true,
			'blocked'        => false,
			'ignore_invites' => true,
			'larpnet_linked' => true,
			'language'       => $parent['language'] ?: L10n::detectLanguage($_SERVER, $_GET, DI::config()->get('system', 'language')),
		]);

		DBA::update(
			'user',
			['parent-uid' => $parentUid, 'account-type' => $accountType, 'page-flags' => $pageFlags],
			['uid'        => $result['user']['uid']],
		);

		return User::getById($result['user']['uid']) ?: $result['user'];
	}

	/**
	 * The groups and pages $uid can act as: its own linked accounts, and accounts others gave
	 * it to manage (`manage` table). Never the other way round: a group's or page's token gets
	 * nothing here, so it can't reach a person's account.
	 *
	 * @return array[] user rows (uid, nickname, username, account-type, page-flags)
	 */
	public static function forUser(int $uid): array
	{
		$user = DBA::selectFirst('user', ['parent-uid'], ['uid' => $uid, 'account_removed' => false]);
		if (!DBA::isResult($user) || !empty($user['parent-uid'])) {
			return [];
		}

		$fields   = ['uid', 'nickname', 'username', 'account-type', 'page-flags'];
		$active   = ['verified' => true, 'blocked' => false, 'account_removed' => false, 'account_expired' => false];
		$accounts = DBA::selectToArray('user', $fields, ['parent-uid' => $uid] + $active, ['order' => ['username']]);

		$managed = DBA::selectToArray('manage', ['mid'], ['uid' => $uid]);
		$ids     = array_diff(array_column($managed, 'mid'), array_column($accounts, 'uid'), [$uid]);
		if ($ids) {
			$accounts = array_merge($accounts, DBA::selectToArray('user', $fields, ['uid' => array_values($ids)] + $active, ['order' => ['username']]));
		}

		return $accounts;
	}

	public static function canActAs(int $uid, int $targetUid): bool
	{
		return in_array($targetUid, array_column(self::forUser($uid), 'uid'), true);
	}

	/**
	 * A token for $targetUid in the app $applicationId, so the app can act as the group or page.
	 */
	public static function tokenFor(int $uid, int $targetUid, int $applicationId): ?array
	{
		if (!self::canActAs($uid, $targetUid)) {
			return null;
		}
		$application = DBA::selectFirst('application', [], ['id' => $applicationId]);
		if (!DBA::isResult($application)) {
			return null;
		}

		return OAuth::createTokenForUser($application, $targetUid, (string) $application['scopes']) ?: null;
	}

	/** The register type (User::PUBGROUP, ...) a user row stands for, or '' for a person. */
	public static function typeOf(array $user): string
	{
		foreach (self::TYPES as $type => [$pageFlags, $accountType]) {
			if ((int) $user['account-type'] === $accountType && ($accountType !== User::ACCOUNT_TYPE_COMMUNITY || (int) $user['page-flags'] === $pageFlags)) {
				return $type;
			}
		}

		return '';
	}
}
