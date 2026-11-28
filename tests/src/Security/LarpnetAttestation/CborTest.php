<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Security\LarpnetAttestation;

use Friendica\Security\LarpnetAttestation\Cbor;
use PHPUnit\Framework\TestCase;

class CborTest extends TestCase
{
	/**
	 * Vectors from RFC 8949 appendix A.
	 */
	public function testRfcVectors(): void
	{
		self::assertSame(0, Cbor::decode(hex2bin('00')));
		self::assertSame(23, Cbor::decode(hex2bin('17')));
		self::assertSame(24, Cbor::decode(hex2bin('1818')));
		self::assertSame(1000, Cbor::decode(hex2bin('1903e8')));
		self::assertSame(1000000, Cbor::decode(hex2bin('1a000f4240')));
		self::assertSame(-1000, Cbor::decode(hex2bin('3903e7')));
		self::assertSame("\x01\x02\x03\x04", Cbor::decode(hex2bin('4401020304')));
		self::assertSame('IETF', Cbor::decode(hex2bin('6449455446')));
		self::assertSame([1, [2, 3], [4, 5]], Cbor::decode(hex2bin('8301820203820405')));
		self::assertSame(['a' => 1, 'b' => [2, 3]], Cbor::decode(hex2bin('a26161016162820203')));
		self::assertFalse(Cbor::decode(hex2bin('f4')));
		self::assertTrue(Cbor::decode(hex2bin('f5')));
		self::assertNull(Cbor::decode(hex2bin('f6')));
	}

	public function testTruncatedInputFails(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		Cbor::decode(hex2bin('4501020304'));
	}

	public function testTrailingBytesFail(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		Cbor::decode(hex2bin('0000'));
	}

	public function testIndefiniteLengthIsRejected(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		Cbor::decode(hex2bin('5f42010243030405ff'));
	}

	public function testHugeLengthFails(): void
	{
		$this->expectException(\UnexpectedValueException::class);
		Cbor::decode(hex2bin('5bffffffffffffffff'));
	}
}
