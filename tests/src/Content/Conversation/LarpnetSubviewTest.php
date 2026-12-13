<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Content\Conversation;

use Friendica\Content\Conversation\LarpnetSubview;
use PHPUnit\Framework\TestCase;

class LarpnetSubviewTest extends TestCase
{
	public static function dataWords(): array
	{
		return [
			'plain words'       => ['larp kostium', [['larp', false], ['kostium', false]]],
			'excluded word'     => ['larp -bitewniak', [['larp', false], ['bitewniak', true]]],
			'phrase'            => ['"miasto bez echa" -"bez sensu"', [['miasto bez echa', false], ['bez sensu', true]]],
			'operators dropped' => ['+(larp) OR ~fun*', [['larp', false], ['fun', false]]],
			'tag'               => ['tag:larpart', [['#larpart', false]]],
			'empty'             => ['   ', []],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('dataWords')]
	public function testSplitWords(string $search, array $expected): void
	{
		self::assertSame($expected, LarpnetSubview::splitWords($search));
	}
}
