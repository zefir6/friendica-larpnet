<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Security\LarpnetAttestation;

use Friendica\Security\LarpnetAttestation\AppAttest;
use PHPUnit\Framework\TestCase;

/**
 * Builds attestation objects shaped like Apple's, signed by a throwaway CA standing in for
 * Apple's App Attest root, and checks AppAttest accepts the good one and catches each defect.
 */
class AppAttestTest extends TestCase
{
	private const APP_ID    = 'TEAMID1234.pl.larpnet.ios';
	private const CHALLENGE = 'Q2hhbGxlbmdlQ2hhbGxlbmdlQ2hhbGxlbmdlQ2hhbGw';

	private string $configFile;

	protected function setUp(): void
	{
		$this->configFile = tempnam(sys_get_temp_dir(), 'appattest') . '.cnf';
	}

	protected function tearDown(): void
	{
		@unlink($this->configFile);
	}

	public function testValidAttestation(): void
	{
		$case   = $this->build();
		$result = $this->verifier($case)->verify($case['attestation'], $case['keyId'], self::CHALLENGE);
		self::assertTrue($result['ok'], $result['reason']);
		self::assertSame('production', $result['environment']);
	}

	public function testDevelopmentEnvironment(): void
	{
		$case = $this->build(['aaguid' => AppAttest::AAGUID_DEVELOPMENT]);
		self::assertSame('development', $this->verifier($case)->verify($case['attestation'], $case['keyId'], self::CHALLENGE)['environment']);

		$strict = new AppAttest($case['rootPem'], [self::APP_ID], false, $case['now']);
		self::assertFalse($strict->verify($case['attestation'], $case['keyId'], self::CHALLENGE)['ok']);
	}

	public function testWrongChallenge(): void
	{
		$case   = $this->build();
		$result = $this->verifier($case)->verify($case['attestation'], $case['keyId'], 'another-challenge');
		self::assertFalse($result['ok']);
		self::assertStringContainsString('nonce', $result['reason']);
	}

	public function testOtherApp(): void
	{
		$case   = $this->build(['appId' => 'OTHERTEAM.com.example.app']);
		$result = $this->verifier($case)->verify($case['attestation'], $case['keyId'], self::CHALLENGE);
		self::assertFalse($result['ok']);
		self::assertStringContainsString('not Larpnet', $result['reason']);
	}

	public function testNonZeroCounter(): void
	{
		$case = $this->build(['counter' => 1]);
		self::assertFalse($this->verifier($case)->verify($case['attestation'], $case['keyId'], self::CHALLENGE)['ok']);
	}

	public function testWrongKeyId(): void
	{
		$case = $this->build();
		self::assertFalse($this->verifier($case)->verify($case['attestation'], random_bytes(32), self::CHALLENGE)['ok']);
	}

	public function testUntrustedRoot(): void
	{
		$case   = $this->build();
		$other  = $this->build();
		$result = (new AppAttest($other['rootPem'], [self::APP_ID], true, $case['now']))->verify($case['attestation'], $case['keyId'], self::CHALLENGE);
		self::assertFalse($result['ok']);
		self::assertStringContainsString('chain', $result['reason']);
	}

	public function testExpiredCertificate(): void
	{
		$case = $this->build();
		$late = new AppAttest($case['rootPem'], [self::APP_ID], true, $case['now'] + 400 * 86400);
		self::assertFalse($late->verify($case['attestation'], $case['keyId'], self::CHALLENGE)['ok']);
	}

	public function testGarbage(): void
	{
		$case = $this->build();
		self::assertFalse($this->verifier($case)->verify('not cbor', $case['keyId'], self::CHALLENGE)['ok']);
		self::assertFalse($this->verifier($case)->verify(self::cbor(['fmt' => 'packed']), $case['keyId'], self::CHALLENGE)['ok']);
	}

	public function testRealAppleRootParses(): void
	{
		self::assertNotFalse(openssl_x509_read(AppAttest::APPLE_ROOT_CA));
		$fingerprint = strtoupper(openssl_x509_fingerprint(AppAttest::APPLE_ROOT_CA, 'sha256'));
		self::assertSame('1CB9823BA28BA6AD2D33A006941DE2AE4F513EF1D4E831B9F7E0FA7B6242C932', $fingerprint);
	}

	private function verifier(array $case): AppAttest
	{
		return new AppAttest($case['rootPem'], [self::APP_ID], true, $case['now']);
	}

	/**
	 * @return array{attestation: string, keyId: string, rootPem: string, now: int}
	 */
	private function build(array $options = []): array
	{
		$options += ['appId' => self::APP_ID, 'counter' => 0, 'aaguid' => AppAttest::AAGUID_PRODUCTION];

		$leafKey  = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$details  = openssl_pkey_get_details($leafKey);
		$point    = "\x04" . str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT);
		$keyId    = hash('sha256', $point, true);
		$authData = hash('sha256', (string) $options['appId'], true) . "\x40" . pack('N', $options['counter'])
			. $options['aaguid'] . pack('n', 32) . $keyId;
		$nonce = hash('sha256', $authData . hash('sha256', self::CHALLENGE, true), true);

		$extension = '30:24:A1:22:04:20:' . implode(':', str_split(strtoupper(bin2hex($nonce)), 2));
		file_put_contents($this->configFile, "[ req ]\ndistinguished_name = dn\n[ dn ]\n[ ca ]\nbasicConstraints = critical,CA:TRUE\nkeyUsage = critical,keyCertSign\n[ leaf ]\n1.2.840.113635.100.8.2 = DER:" . $extension . "\n");
		$config = fn (string $section): array => ['config' => $this->configFile, 'digest_alg' => 'sha256', 'x509_extensions' => $section];

		$rootKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
		$root    = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test Root'], $rootKey, $config('ca')), null, $rootKey, 365, $config('ca'), 1);

		$intKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'secp384r1']);
		$int    = openssl_csr_sign(openssl_csr_new(['commonName' => 'Test Intermediate'], $intKey, $config('ca')), $root, $rootKey, 365, $config('ca'), 2);

		$leaf = openssl_csr_sign(openssl_csr_new(['commonName' => bin2hex($keyId)], $leafKey, $config('leaf')), $int, $intKey, 30, $config('leaf'), 3);

		openssl_x509_export($root, $rootPem);
		$attestation = self::cbor([
			'fmt'      => 'apple-appattest',
			'attStmt'  => ['x5c' => [self::der($leaf), self::der($int)], 'receipt' => ''],
			'authData' => $authData,
		]);

		return ['attestation' => $attestation, 'keyId' => $keyId, 'rootPem' => $rootPem, 'now' => time()];
	}

	private static function der(\OpenSSLCertificate $cert): string
	{
		openssl_x509_export($cert, $pem);
		return base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', (string) $pem));
	}

	/** Just enough CBOR encoding for the test objects: maps with text keys, arrays, byte strings. */
	private static function cbor(mixed $value): string
	{
		$head = function (int $major, int $length): string {
			if ($length < 24) {
				return chr($major << 5 | $length);
			}
			if ($length < 256) {
				return chr($major << 5 | 24) . chr($length);
			}
			return chr($major << 5 | 25) . pack('n', $length);
		};

		if (is_array($value) && array_is_list($value)) {
			return $head(4, count($value)) . implode('', array_map(self::cbor(...), $value));
		}
		if (is_array($value)) {
			$out = $head(5, count($value));
			foreach ($value as $k => $v) {
				$out .= $head(3, strlen((string) $k)) . $k . self::cbor($v);
			}
			return $out;
		}
		return $head(2, strlen((string) $value)) . $value;
	}
}
