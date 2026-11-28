<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Security\LarpnetAttestation;

/**
 * larpnet: verifies an Apple App Attest attestation (DCAppAttestService.attestKey), proving the
 * request comes from our genuine iOS app on a genuine Apple device.
 *
 * Follows Apple's "Validating apps that connect to your server", steps 1-9:
 * https://developer.apple.com/documentation/devicecheck/validating-apps-that-connect-to-your-server
 *
 * The app attests a fresh key per registration with clientDataHash = SHA256(challenge), where
 * the challenge is a single-use server value (Challenge). Assertions (later requests signed with
 * the same key) are not used: registration is a one-shot request.
 */
final readonly class AppAttest
{
	/** Apple App Attestation Root CA, https://www.apple.com/certificateauthority/Apple_App_Attestation_Root_CA.pem
	 *  (SHA-256 fingerprint 1C:B9:82:3B:A2:8B:A6:AD:2D:33:A0:06:94:1D:E2:AE:4F:51:3E:F1:D4:E8:31:B9:F7:E0:FA:7B:62:42:C9:32). */
	public const APPLE_ROOT_CA = <<<'PEM'
-----BEGIN CERTIFICATE-----
MIICITCCAaegAwIBAgIQC/O+DvHN0uD7jG5yH2IXmDAKBggqhkjOPQQDAzBSMSYw
JAYDVQQDDB1BcHBsZSBBcHAgQXR0ZXN0YXRpb24gUm9vdCBDQTETMBEGA1UECgwK
QXBwbGUgSW5jLjETMBEGA1UECAwKQ2FsaWZvcm5pYTAeFw0yMDAzMTgxODMyNTNa
Fw00NTAzMTUwMDAwMDBaMFIxJjAkBgNVBAMMHUFwcGxlIEFwcCBBdHRlc3RhdGlv
biBSb290IENBMRMwEQYDVQQKDApBcHBsZSBJbmMuMRMwEQYDVQQIDApDYWxpZm9y
bmlhMHYwEAYHKoZIzj0CAQYFK4EEACIDYgAERTHhmLW07ATaFQIEVwTtT4dyctdh
NbJhFs/Ii2FdCgAHGbpphY3+d8qjuDngIN3WVhQUBHAoMeQ/cLiP1sOUtgjqK9au
Yen1mMEvRq9Sk3Jm5X8U62H+xTD3FE9TgS41o0IwQDAPBgNVHRMBAf8EBTADAQH/
MB0GA1UdDgQWBBSskRBTM72+aEH/pwyp5frq5eWKoTAOBgNVHQ8BAf8EBAMCAQYw
CgYIKoZIzj0EAwMDaAAwZQIwQgFGnByvsiVbpTKwSga0kP0e8EeDS4+sQmTvb7vn
53O5+FRXgeLhpJ06ysC5PrOyAjEAp5U4xDgEgllF7En3VcE3iexZZtKeYnpqtijV
oyFraWVIyd/dganmrduC1bmTBGwD
-----END CERTIFICATE-----
PEM;

	/** Team ID + bundle ID, as in LarpnetAppLinks::IOS_APP_ID. */
	public const APP_ID = 'ZR99PJ76A8.pl.larpnet.ios';

	public const AAGUID_PRODUCTION  = "appattest\0\0\0\0\0\0\0";
	public const AAGUID_DEVELOPMENT = 'appattestdevelop';

	/** OID 1.2.840.113635.100.8.2, DER-encoded, holding the nonce. */
	private const NONCE_OID = "\x06\x09\x2A\x86\x48\x86\xF7\x63\x64\x08\x02";

	/**
	 * @param string[] $appIds
	 */
	public function __construct(
		private string $rootPem = self::APPLE_ROOT_CA,
		private array $appIds = [self::APP_ID],
		private bool $allowDevelopment = true,
		private ?int $now = null,
	) {}

	/**
	 * @param string $attestation Raw attestation object (CBOR)
	 * @param string $keyId       Raw key identifier (32 bytes, SHA-256 of the public key)
	 * @param string $challenge   The server challenge the app hashed into clientDataHash
	 *
	 * @return array{ok: bool, reason: string, environment?: string}
	 */
	public function verify(string $attestation, string $keyId, string $challenge): array
	{
		try {
			$object = Cbor::decode($attestation);
		} catch (\UnexpectedValueException $e) {
			return self::fail('malformed attestation: ' . $e->getMessage());
		}

		if (!is_array($object) || ($object['fmt'] ?? '') !== 'apple-appattest'
			|| !is_array($object['attStmt']['x5c'] ?? null) || count($object['attStmt']['x5c']) < 2
			|| !is_string($object['authData'] ?? null)) {
			return self::fail('not an App Attest object');
		}

		// 1. The certificate chain leads to Apple's App Attest root.
		$certs = [];
		foreach (array_slice($object['attStmt']['x5c'], 0, 2) as $der) {
			$cert = is_string($der) ? openssl_x509_read(self::derToPem($der)) : false;
			if ($cert === false) {
				return self::fail('unreadable certificate');
			}
			$certs[] = $cert;
		}
		[$credCert, $intermediate] = $certs;
		$root                      = openssl_x509_read($this->rootPem);
		if ($root === false) {
			return self::fail('root certificate missing');
		}
		if (openssl_x509_verify($credCert, $intermediate) !== 1 || openssl_x509_verify($intermediate, $root) !== 1) {
			return self::fail('certificate chain not from Apple');
		}
		$now = $this->now ?? time();
		foreach ([$credCert, $intermediate] as $cert) {
			$info = openssl_x509_parse($cert);
			if (!$info || $now < $info['validFrom_time_t'] || $now > $info['validTo_time_t']) {
				return self::fail('certificate outside its validity period');
			}
		}

		// 2-4. nonce = SHA256(authData || SHA256(challenge)) is in the credential certificate.
		$authData  = $object['authData'];
		$nonce     = hash('sha256', $authData . hash('sha256', $challenge, true), true);
		$certNonce = self::extractNonce($object['attStmt']['x5c'][0]);
		if ($certNonce === null || !hash_equals($nonce, $certNonce)) {
			return self::fail('nonce mismatch (wrong or reused challenge)');
		}

		// 5. The key id is the SHA-256 of the credential's public key.
		$details = openssl_pkey_get_details(openssl_pkey_get_public($credCert));
		if (empty($details['ec']['x']) || empty($details['ec']['y'])) {
			return self::fail('credential key is not an EC key');
		}
		$point = "\x04" . str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT);
		if (!hash_equals(hash('sha256', $point, true), $keyId)) {
			return self::fail('key id does not match the certificate');
		}

		// 6-9. authenticator data: our App ID, counter 0, App Attest AAGUID, credential id = key id.
		if (strlen($authData) < 55) {
			return self::fail('authenticator data too short');
		}
		$rpIdHash   = substr($authData, 0, 32);
		$matchesApp = false;
		foreach ($this->appIds as $appId) {
			if (hash_equals(hash('sha256', $appId, true), $rpIdHash)) {
				$matchesApp = true;
			}
		}
		if (!$matchesApp) {
			return self::fail('attested app is not Larpnet');
		}

		$counter = unpack('N', substr($authData, 33, 4))[1];
		if ($counter !== 0) {
			return self::fail('counter is not zero');
		}

		$aaguid = substr($authData, 37, 16);
		if ($aaguid === self::AAGUID_PRODUCTION) {
			$environment = 'production';
		} elseif ($aaguid === self::AAGUID_DEVELOPMENT && $this->allowDevelopment) {
			$environment = 'development';
		} else {
			return self::fail('unexpected App Attest environment');
		}

		$credIdLength = unpack('n', substr($authData, 53, 2))[1];
		if (substr($authData, 55, $credIdLength) !== $keyId) {
			return self::fail('credential id does not match the key id');
		}

		return ['ok' => true, 'reason' => '', 'environment' => $environment];
	}

	/**
	 * Reads the 32-byte nonce from the credential certificate's 1.2.840.113635.100.8.2
	 * extension: OCTET STRING { SEQUENCE { [1] { OCTET STRING nonce } } }.
	 */
	public static function extractNonce(string $certDer): ?string
	{
		$at = strpos($certDer, self::NONCE_OID);
		if ($at === false) {
			return null;
		}
		$pos = $at + strlen(self::NONCE_OID);

		try {
			[$tag, $value] = self::readTlv($certDer, $pos);
			if ($tag === 0x01) { // "critical" flag
				[$tag, $value] = self::readTlv($certDer, $pos);
			}
			if ($tag !== 0x04) {
				return null;
			}
			$inner       = 0;
			[$tag, $seq] = self::readTlv($value, $inner);
			if ($tag !== 0x30) {
				return null;
			}
			$inner          = 0;
			[$tag, $tagged] = self::readTlv($seq, $inner);
			if ($tag !== 0xA1) {
				return null;
			}
			$inner         = 0;
			[$tag, $nonce] = self::readTlv($tagged, $inner);
		} catch (\UnexpectedValueException) {
			return null;
		}

		return ($tag === 0x04 && strlen($nonce) === 32) ? $nonce : null;
	}

	/**
	 * @return array{0: int, 1: string} tag, value
	 */
	private static function readTlv(string $der, int &$pos): array
	{
		if ($pos + 2 > strlen($der)) {
			throw new \UnexpectedValueException('DER: truncated');
		}
		$tag = ord($der[$pos++]);
		$len = ord($der[$pos++]);
		if ($len & 0x80) {
			$bytes = $len & 0x7f;
			if ($bytes < 1 || $bytes > 3 || $pos + $bytes > strlen($der)) {
				throw new \UnexpectedValueException('DER: bad length');
			}
			$len = 0;
			for ($i = 0; $i < $bytes; $i++) {
				$len = ($len << 8) | ord($der[$pos++]);
			}
		}
		if ($pos + $len > strlen($der)) {
			throw new \UnexpectedValueException('DER: truncated value');
		}
		$value = substr($der, $pos, $len);
		$pos += $len;
		return [$tag, $value];
	}

	private static function derToPem(string $der): string
	{
		return "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n";
	}

	private static function fail(string $reason): array
	{
		return ['ok' => false, 'reason' => $reason];
	}
}
