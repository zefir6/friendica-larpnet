<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Api\Mastodon;

use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\LarpnetLinkedAccount;
use Friendica\Model\User;
use Friendica\Module\BaseApi;

/**
 * larpnet: groups and pages in the native apps (Model\LarpnetLinkedAccount).
 *
 *   GET  /api/v1/larpnet/linked_accounts              -> [entry, ...]
 *   POST /api/v1/larpnet/linked_accounts              -> entry         {display_name, username, type}
 *   POST /api/v1/larpnet/linked_accounts/{uid}/token  -> {access_token, token_type, scope, created_at, account_id}
 *
 * entry = {uid, username, display_name, type, account_id, url, avatar}; type is one of group,
 * group-restricted, group-private, page, newspage; account_id is the Mastodon account id, for
 * the app's profile screen. The token is for the calling app, so the app can act as the group
 * or page (posting, its profile, accepting members) and switch back with its own token.
 * A group's or page's token lists nothing and gets no tokens.
 *
 * Errors are {"error": "<code>", "error_description": "<message for the person>"}.
 */
class LarpnetLinkedAccounts extends BaseApi
{
	protected function rawContent(array $request = [])
	{
		$this->checkAllowedScope(self::SCOPE_READ);
		$uid = self::getCurrentUserID();

		$this->earlyJsonExit(array_map(fn (array $user) => $this->entry($user), LarpnetLinkedAccount::forUser($uid)));
	}

	protected function post(array $request = [])
	{
		$this->checkAllowedScope(self::SCOPE_WRITE);
		$uid = self::getCurrentUserID();

		if (!empty($this->parameters['uid'])) {
			$application = self::getCurrentApplication();
			$token       = LarpnetLinkedAccount::tokenFor($uid, (int) $this->parameters['uid'], (int) ($application['id'] ?? 0));
			if (!$token) {
				$this->error(404, 'not_found', $this->t('Not found'));
			}
			$this->earlyJsonExit([
				'access_token' => $token['access_token'],
				'token_type'   => 'Bearer',
				'scope'        => $token['scopes'],
				'created_at'   => strtotime((string) $token['created_at']),
				'account_id'   => (string) Contact::getPublicIdByUserId((int) $this->parameters['uid']),
			]);
		}

		$request = $this->getRequest([
			'display_name' => '',
			'username'     => '',
			'type'         => '',
		], $request);

		if (DI::config()->get('system', 'block_extended_register')) {
			$this->error(403, 'forbidden', $this->t('Permission denied.'));
		}

		try {
			$user = LarpnetLinkedAccount::create($uid, (string) $request['display_name'], (string) $request['username'], (string) $request['type']);
		} catch (\Exception $e) {
			$this->error(422, 'invalid', $e->getMessage());
		}

		$this->earlyJsonExit($this->entry($user));
	}

	private function entry(array $user): array
	{
		$owner = User::getOwnerDataById((int) $user['uid']) ?: [];

		return [
			'uid'          => (string) $user['uid'],
			'username'     => $user['nickname'],
			'display_name' => $user['username'],
			'type'         => LarpnetLinkedAccount::typeOf($user),
			'account_id'   => (string) Contact::getPublicIdByUserId((int) $user['uid']),
			'url'          => $owner['url']    ?? '',
			'avatar'       => $owner['avatar'] ?? ($owner['photo'] ?? ''),
		];
	}

	private function error(int $status, string $code, string $message): never
	{
		$this->earlyJsonError($status, ['error' => $code, 'error_description' => $message]);
	}
}
