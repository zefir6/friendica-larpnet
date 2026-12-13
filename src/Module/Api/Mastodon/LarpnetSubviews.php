<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Api\Mastodon;

use Friendica\DI;
use Friendica\Module\BaseApi;

/**
 * larpnet: the user's own subviews of the Larpnet tab for the apps -- their channels
 * (/settings/channels). The apps add "Larpnet" and "Wszystko" themselves and pass the id
 * as `larpnet_subview` to /api/v1/timelines/public?local=true (see LarpnetSubview).
 */
class LarpnetSubviews extends BaseApi
{
	protected function rawContent(array $request = []): never
	{
		$this->checkAllowedScope(self::SCOPE_READ);
		$uid = self::getCurrentUserID();

		$channels = [];
		foreach (DI::userDefinedChannel()->selectByUid($uid) as $channel) {
			$channels[] = [
				'id'          => (string) $channel->code,
				'title'       => (string) $channel->label,
				'description' => (string) $channel->description,
			];
		}

		$this->earlyJsonExit([
			'channels'   => $channels,
			'manage_url' => $this->baseUrl . '/settings/channels',
		]);
	}
}
