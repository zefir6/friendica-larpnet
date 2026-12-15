<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Module;

use Friendica\App\Arguments;
use Friendica\App\BaseURL;
use Friendica\Core\Config\Capability\IManageConfigValues;
use Friendica\Core\L10n;
use Friendica\Core\Session\Capability\IHandleSessions;
use Friendica\Module\Response;
use Friendica\Module\ToggleMobile;
use Friendica\Network\HTTPException\BadRequestException;
use Friendica\Test\FixtureTestCase;
use Friendica\Util\Profiler;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;

class ToggleMobileTest extends FixtureTestCase
{
	public static function dataInvalidAddress(): array
	{
		return [
			'no host name'  => ['http://:8080/profile/somebody'],
			'other site'    => ['https://example.com/network'],
			'relative path' => ['network'],
		];
	}

	#[DataProvider('dataInvalidAddress')]
	public function testInvalidAddressIsRejected(string $address): void
	{
		$config = \Mockery::mock(IManageConfigValues::class);
		$config->shouldReceive('get')->with('system', 'url')->andReturn('https://friendica.local');

		$session = \Mockery::mock(IHandleSessions::class);
		$session->shouldNotReceive('set');

		$module = new ToggleMobile(
			$session,
			\Mockery::mock(L10n::class),
			new BaseURL($config, new NullLogger()),
			new Arguments(),
			new NullLogger(),
			\Mockery::mock(Profiler::class),
			new Response(),
			[],
		);

		$this->expectException(BadRequestException::class);

		(new \ReflectionMethod($module, 'rawContent'))->invoke($module, ['off' => '1', 'address' => $address]);
	}
}
