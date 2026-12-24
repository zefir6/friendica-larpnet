<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Api\Mastodon;

use Friendica\Model\LarpnetSso as Sso;
use Friendica\Module\BaseApi;

/**
 * larpnet: GET /api/v1/larpnet/sso -- which "Sign in with ..." buttons the web login page shows
 * (Model\LarpnetSso: configured and turned on in Admin > Site). Public, no token: the apps ask
 * before login, to show their "log in with your Google / Apple account" hint only for these.
 *
 *   {"providers": ["google", "apple"]}
 */
class LarpnetSso extends BaseApi
{
	protected function rawContent(array $request = []): never
	{
		$this->earlyJsonExit(['providers' => Sso::enabledProviders()]);
	}
}
