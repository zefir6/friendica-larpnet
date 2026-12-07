<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Module\WellKnown;

use Friendica\Module\WellKnown\LarpnetAppLinks;
use PHPUnit\Framework\TestCase;

class LarpnetAppLinksTest extends TestCase
{
	public static function dataAppPages(): array
	{
		return [
			'front page'         => ['', [], true],
			'front page slash'   => ['/', [], true],
			'network'            => ['network', [], true],
			'larpnet stream'     => ['community', [], true],
			'global stream'      => ['community/global', [], true],
			'channel'            => ['channel/whatshot', [], true],
			'notifications'      => ['notifications', [], true],
			'post'               => ['display/abc-123', [], true],
			'profile'            => ['profile/someone', [], true],
			'profile subpage'    => ['profile/someone/photos', [], true],
			'item'               => ['item/42', [], true],
			'object'             => ['objects/abc', [], true],
			'chat'               => ['larpnet_matrix', [], true],
			'hashtag'            => ['search', ['tag' => 'larp'], true],
			'plain search'       => ['search', ['q' => 'larp'], false],
			'empty tag'          => ['search', ['tag' => ' '], false],
			'chat assets'        => ['larpnet_matrix/assets/app.js', [], false],
			'chat push gateway'  => ['larpnet_matrix/push', [], false],
			'notification page'  => ['notifications/intros', [], false],
			'login'              => ['login', [], false],
			'oauth'              => ['oauth/authorize', [], false],
			'register'           => ['register', [], false],
			'register verify'    => ['register/verify/abc', [], false],
			'password reset'     => ['lostpass', [], false],
			'settings'           => ['settings/account', [], false],
			'welcome'            => ['welcome', [], false],
			'calendar'           => ['calendar', [], false],
			'admin'              => ['admin', [], false],
			'display alone'      => ['display', [], false],
			'networks lookalike' => ['networks', [], false],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataAppPages')]
	public function testIsAppPage(string $path, array $query, bool $expected): void
	{
		self::assertSame($expected, LarpnetAppLinks::isAppPage($path, $query));
	}
}
