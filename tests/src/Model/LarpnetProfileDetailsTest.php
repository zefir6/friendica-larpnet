<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Model;

use Friendica\Core\Protocol;
use Friendica\Model\Contact;
use Friendica\Model\LarpnetProfileDetails;
use PHPUnit\Framework\TestCase;

/**
 * Contacts whose `failed` was never written (NULL) must stay in the contact
 * lists: `'failed' => false` alone is SQL `failed = 0`, which drops them.
 */
class LarpnetProfileDetailsTest extends TestCase
{
	public function testNotFailedCountsNullAsNotFailed(): void
	{
		$condition = LarpnetProfileDetails::notFailed(['uid' => 7, 'self' => false]);

		self::assertStringContainsString('(`failed` IS NULL OR NOT `failed`)', $condition[0]);
		self::assertStringNotContainsString('`failed` = ?', $condition[0]);
		self::assertSame([7, false], array_slice($condition, 1));
	}

	public function testContactConditionHasNoStrictFailedFilter(): void
	{
		$condition = LarpnetProfileDetails::contactCondition(7, [Contact::FOLLOWER, Contact::FRIEND]);

		self::assertStringContainsString('(`failed` IS NULL OR NOT `failed`)', $condition[0]);
		self::assertStringNotContainsString('`failed` = ?', $condition[0]);
		self::assertContains(Protocol::DFRN, array_slice($condition, 1));
	}
}
