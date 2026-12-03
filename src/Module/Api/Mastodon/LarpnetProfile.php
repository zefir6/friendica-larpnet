<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Api\Mastodon;

use Friendica\Database\DBA;
use Friendica\Model\LarpnetProfileDetails;
use Friendica\Module\BaseApi;

/**
 * larpnet: the rest of a profile for the native apps' profile screen.
 *
 *   GET /api/v1/larpnet/accounts/{id}/profile
 *     -> {contacts_visible: bool, fields: [{name, value}, ...]}
 *
 * fields are the web profile's "Profil" tab for the calling user (value is HTML, name has no
 * trailing colon); contacts_visible is false when the person hides their contacts, as the web
 * hides the "Kontakty" tab (the followers/following endpoints then return nothing).
 */
class LarpnetProfile extends BaseApi
{
	protected function rawContent(array $request = []): never
	{
		$this->checkAllowedScope(self::SCOPE_READ);
		$uid = self::getCurrentUserID();

		$id = (int) ($this->parameters['id'] ?? 0);
		if (!$id || !DBA::exists('contact', ['id' => $id, 'uid' => 0])) {
			$this->logAndJsonError(404, $this->errorFactory->RecordNotFound());
		}

		$ownerUid = LarpnetProfileDetails::ownerUid($id);

		$this->earlyJsonExit([
			'contacts_visible' => !$ownerUid || LarpnetProfileDetails::contactsVisible($ownerUid, $uid),
			'fields'           => LarpnetProfileDetails::fields($id, $uid),
		]);
	}
}
