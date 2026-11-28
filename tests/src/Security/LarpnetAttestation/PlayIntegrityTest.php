<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Security\LarpnetAttestation;

use Friendica\Security\LarpnetAttestation\PlayIntegrity;
use PHPUnit\Framework\TestCase;

class PlayIntegrityTest extends TestCase
{
	private const CHALLENGE = 'Q2hhbGxlbmdlQ2hhbGxlbmdlQ2hhbGxlbmdlQ2hhbGw';
	private const NOW       = 1_800_000_000_000;
	private const OUR_CERT  = 'X1vHX2jWrSOn0fEoB7udr_nWYNGW3HFegjddatz1Ms4';

	public function testPlayBuildOnGenuineDevice(): void
	{
		$result = $this->verify($this->payload());
		self::assertTrue($result['ok'], $result['reason']);
		self::assertSame(0, $result['points']);
	}

	public function testGithubBuildSignedByUs(): void
	{
		$payload                                            = $this->payload();
		$payload['appIntegrity']['appRecognitionVerdict']   = 'UNRECOGNIZED_VERSION';
		$payload['appIntegrity']['certificateSha256Digest'] = [self::OUR_CERT];
		$result                                             = $this->verify($payload);
		self::assertTrue($result['ok'], $result['reason']);
	}

	public function testRepackagedBuildFails(): void
	{
		$payload                                            = $this->payload();
		$payload['appIntegrity']['appRecognitionVerdict']   = 'UNRECOGNIZED_VERSION';
		$payload['appIntegrity']['certificateSha256Digest'] = ['c29tZW9uZSBlbHNl'];
		self::assertFalse($this->verify($payload)['ok']);
	}

	public function testUnevaluatedAppFails(): void
	{
		$payload                                          = $this->payload();
		$payload['appIntegrity']['appRecognitionVerdict'] = 'UNEVALUATED';
		self::assertFalse($this->verify($payload)['ok']);
	}

	public function testDeviceVerdicts(): void
	{
		$payload                                                = $this->payload();
		$payload['deviceIntegrity']['deviceRecognitionVerdict'] = ['MEETS_BASIC_INTEGRITY'];
		self::assertSame(2, $this->verify($payload)['points']);

		$payload['deviceIntegrity']['deviceRecognitionVerdict'] = ['MEETS_VIRTUAL_INTEGRITY'];
		self::assertSame(3, $this->verify($payload)['points']);

		$payload['deviceIntegrity']['deviceRecognitionVerdict'] = [];
		self::assertFalse($this->verify($payload)['ok']);
	}

	public function testNonceMustMatch(): void
	{
		$payload                            = $this->payload();
		$payload['requestDetails']['nonce'] = 'something-else';
		self::assertFalse($this->verify($payload)['ok']);
	}

	public function testOtherPackageFails(): void
	{
		$payload                                         = $this->payload();
		$payload['requestDetails']['requestPackageName'] = 'com.example.fake';
		self::assertFalse($this->verify($payload)['ok']);
	}

	public function testOldTokenFails(): void
	{
		$payload                                      = $this->payload();
		$payload['requestDetails']['timestampMillis'] = (string) (self::NOW - 3_600_000);
		self::assertFalse($this->verify($payload)['ok']);
	}

	public function testUndecodableTokenFails(): void
	{
		$verifier = new PlayIntegrity(fn (): null => null, [self::OUR_CERT], self::NOW);
		self::assertFalse($verifier->verify('token', self::CHALLENGE)['ok']);
		self::assertFalse($verifier->verify('', self::CHALLENGE)['ok']);
	}

	public function testOurCertDigestFormat(): void
	{
		// The ANDROID_RELEASE_CERT fingerprint in LarpnetAppLinks, base64url as Google reports it
		$fp = '5F:5B:C7:5F:68:D6:AD:23:A7:D1:F1:28:07:BB:9D:AF:F9:D6:60:D1:96:DC:71:5E:82:37:5D:6A:DC:F5:32:CE';
		self::assertSame(self::OUR_CERT, rtrim(strtr(base64_encode(hex2bin(str_replace(':', '', $fp))), '+/', '-_'), '='));
	}

	private function verify(array $payload): array
	{
		return (new PlayIntegrity(fn (string $token): ?array => $token === 'token' ? $payload : null, [self::OUR_CERT], self::NOW))
			->verify('token', self::CHALLENGE);
	}

	private function payload(): array
	{
		return [
			'requestDetails' => [
				'requestPackageName' => 'pl.larpnet.android',
				'nonce'              => self::CHALLENGE,
				'timestampMillis'    => (string) (self::NOW - 5000),
			],
			'appIntegrity' => [
				'appRecognitionVerdict'   => 'PLAY_RECOGNIZED',
				'packageName'             => 'pl.larpnet.android',
				'certificateSha256Digest' => ['play-signing-key'],
				'versionCode'             => '42',
			],
			'deviceIntegrity' => [
				'deviceRecognitionVerdict' => ['MEETS_DEVICE_INTEGRITY'],
			],
			'accountDetails' => [
				'appLicensingVerdict' => 'LICENSED',
			],
		];
	}
}
