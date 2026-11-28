<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Model;

use Friendica\Model\LarpnetRegistrationRisk;
use PHPUnit\Framework\TestCase;

class LarpnetRegistrationRiskTest extends TestCase
{
	private const CLEAN = [
		'username'    => 'Jan Kowalski',
		'nickname'    => 'jankowalski',
		'email'       => 'jan@example.pl',
		'note'        => 'Gram w LARPy od lat',
		'country'     => 'PL',
		'elapsed'     => 45,
		'ip_attempts' => 0,
	];

	public function testCleanRegistrationPasses(): void
	{
		$risk = LarpnetRegistrationRisk::score(self::CLEAN, []);
		self::assertSame(0, $risk->score);
		self::assertFalse($risk->needsApproval);
		self::assertFalse($risk->reject);
	}

	public function testForeignCountryGoesToApproval(): void
	{
		$risk = LarpnetRegistrationRisk::score(['country' => 'US'] + self::CLEAN, []);
		self::assertSame(3, $risk->score);
		self::assertTrue($risk->needsApproval);
		self::assertFalse($risk->reject);
		self::assertStringContainsString('country: US', $risk->summary());
	}

	public function testHomeCountriesAreConfigurable(): void
	{
		$risk = LarpnetRegistrationRisk::score(['country' => 'de'] + self::CLEAN, ['home_countries' => 'PL, DE']);
		self::assertSame(0, $risk->score);
	}

	public function testUnknownCountryIsNeutral(): void
	{
		self::assertSame(0, LarpnetRegistrationRisk::score(['country' => ''] + self::CLEAN, [])->score);
		self::assertSame(0, LarpnetRegistrationRisk::score(['country' => 'XX'] + self::CLEAN, [])->score);
	}

	public function testTorGoesToApproval(): void
	{
		$risk = LarpnetRegistrationRisk::score(['country' => 'T1'] + self::CLEAN, []);
		self::assertSame(6, $risk->score);
		self::assertTrue($risk->needsApproval);
	}

	public function testTooFastFormIsRejected(): void
	{
		$risk = LarpnetRegistrationRisk::score(['elapsed' => 1] + self::CLEAN, []);
		self::assertTrue($risk->reject);
	}

	public function testFastFormAddsPoints(): void
	{
		$risk = LarpnetRegistrationRisk::score(['elapsed' => 6] + self::CLEAN, []);
		self::assertSame(2, $risk->score);
		self::assertFalse($risk->reject);
	}

	public function testAppsHaveNoTiming(): void
	{
		$input = self::CLEAN;
		unset($input['elapsed']);
		self::assertSame(0, LarpnetRegistrationRisk::score($input, [])->score);
	}

	public function testIpVelocity(): void
	{
		self::assertSame(2, LarpnetRegistrationRisk::score(['ip_attempts' => 1] + self::CLEAN, [])->score);
		self::assertSame(6, LarpnetRegistrationRisk::score(['ip_attempts' => 4] + self::CLEAN, [])->score);
		self::assertTrue(LarpnetRegistrationRisk::score(['ip_attempts' => 5] + self::CLEAN, [])->reject);
	}

	public function testLinks(): void
	{
		$risk = LarpnetRegistrationRisk::score(['username' => 'Cheap Pills www.example.com'] + self::CLEAN, []);
		self::assertSame(4, $risk->score);

		$risk = LarpnetRegistrationRisk::score(['note' => 'visit https://spam.example'] + self::CLEAN, []);
		self::assertSame(3, $risk->score);
	}

	public function testNamePatterns(): void
	{
		self::assertSame(2, LarpnetRegistrationRisk::score(['username' => '12345 678'] + self::CLEAN, [])->score);
		self::assertSame(1, LarpnetRegistrationRisk::score(['nickname' => 'john84731'] + self::CLEAN, [])->score);
		self::assertSame(1, LarpnetRegistrationRisk::score(['email' => 'a8b7c6d5e4@example.pl'] + self::CLEAN, [])->score);
		// Polish letters count as letters
		self::assertSame(0, LarpnetRegistrationRisk::score(['username' => 'Łucja Żółć'] + self::CLEAN, [])->score);
	}

	public function testExtraSignals(): void
	{
		$risk = LarpnetRegistrationRisk::score(['extra' => [[2, 'Android device fails integrity checks'], [0, 'app check passed']]] + self::CLEAN, []);
		self::assertSame(2, $risk->score);
		self::assertContains('app check passed', $risk->signals);
	}

	public function testRejectScore(): void
	{
		$risk = LarpnetRegistrationRisk::score(['country' => 'T1', 'username' => 'www.spam.com'] + self::CLEAN, []);
		self::assertSame(10, $risk->score);
		self::assertTrue($risk->reject);
	}
}
