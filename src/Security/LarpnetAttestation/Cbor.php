<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Security\LarpnetAttestation;

/**
 * larpnet: minimal CBOR (RFC 8949) decoder -- just what an App Attest attestation object
 * uses: unsigned/negative ints, byte and text strings, arrays, maps, simple values. No
 * indefinite lengths, tags or floats (Apple never sends them; they raise an error).
 * Byte strings come back as PHP strings, like text strings.
 */
final class Cbor
{
	private const MAX_DEPTH = 16;

	private int $pos = 0;

	private function __construct(private readonly string $data) {}

	/**
	 * @throws \UnexpectedValueException on malformed or unsupported input
	 */
	public static function decode(string $data): mixed
	{
		$decoder = new self($data);
		$value   = $decoder->item(0);
		if ($decoder->pos !== strlen($data)) {
			throw new \UnexpectedValueException('CBOR: trailing bytes');
		}
		return $value;
	}

	private function item(int $depth): mixed
	{
		if ($depth > self::MAX_DEPTH) {
			throw new \UnexpectedValueException('CBOR: nested too deep');
		}

		$initial = ord($this->take(1));
		$major   = $initial >> 5;
		$info    = $initial & 0x1f;

		if ($major === 7) {
			return match ($info) {
				20      => false,
				21      => true,
				22, 23  => null,
				default => throw new \UnexpectedValueException('CBOR: unsupported simple value ' . $info),
			};
		}

		$length = $this->length($info);

		switch ($major) {
			case 0:
				return $length;
			case 1:
				return -1 - $length;
			case 2:
			case 3:
				return $this->take($length);
			case 4:
				$list = [];
				for ($i = 0; $i < $length; $i++) {
					$list[] = $this->item($depth + 1);
				}
				return $list;
			case 5:
				$map = [];
				for ($i = 0; $i < $length; $i++) {
					$key = $this->item($depth + 1);
					if (!is_string($key) && !is_int($key)) {
						throw new \UnexpectedValueException('CBOR: unsupported map key');
					}
					$map[$key] = $this->item($depth + 1);
				}
				return $map;
			default:
				throw new \UnexpectedValueException('CBOR: unsupported major type ' . $major);
		}
	}

	private function length(int $info): int
	{
		if ($info < 24) {
			return $info;
		}

		$bytes = match ($info) {
			24      => 1,
			25      => 2,
			26      => 4,
			27      => 8,
			default => throw new \UnexpectedValueException('CBOR: unsupported length encoding'),
		};

		$raw = $this->take($bytes);
		if ($bytes === 8 && ord($raw[0]) & 0x80) {
			throw new \UnexpectedValueException('CBOR: value out of range');
		}
		$value = 0;
		foreach (str_split($raw) as $byte) {
			$value = ($value << 8) | ord($byte);
		}
		return $value;
	}

	private function take(int $length): string
	{
		if ($length < 0 || $this->pos + $length > strlen($this->data)) {
			throw new \UnexpectedValueException('CBOR: truncated input');
		}
		$chunk = substr($this->data, $this->pos, $length);
		$this->pos += $length;
		return $chunk;
	}
}
