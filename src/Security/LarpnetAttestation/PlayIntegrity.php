<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Security\LarpnetAttestation;

use Friendica\Core\Cache\Enum\Duration;
use Friendica\DI;
use Friendica\Module\WellKnown\LarpnetAppLinks;

/**
 * larpnet: verifies a Google Play Integrity token (classic request, nonce = our challenge),
 * proving the request comes from our genuine Android app.
 *
 * Google decrypts the token for us (decodeIntegrityToken), authenticated with a service account
 * of the Google Cloud project linked to the app in Play Console (App integrity -> Integrity API).
 * It uses `larpnet.play_integrity_service_account_json` if set, otherwise the FCM service account
 * (`larpnet_notifications.fcm_service_account_json`), which works once its Firebase project is
 * that linked project and the Play Integrity API is enabled in it.
 *
 * Verdicts:
 *  - app: PLAY_RECOGNIZED, or UNRECOGNIZED_VERSION signed with one of our certificates (the
 *    GitHub-release builds testers install are not from Play, but are signed by us).
 *  - device: MEETS_DEVICE_INTEGRITY passes cleanly; MEETS_BASIC_INTEGRITY (rooted, custom ROM)
 *    or MEETS_VIRTUAL_INTEGRITY (emulator) pass with risk points; nothing at all fails.
 */
final class PlayIntegrity
{
	public const PACKAGE = 'pl.larpnet.android';

	private const MAX_AGE_SECONDS = 600;

	/** @var callable(string): ?array */
	private $decoder;

	/**
	 * @param callable(string): ?array|null $decoder Token -> tokenPayloadExternal (tests pass a fake)
	 * @param string[]|null                 $certDigests base64url SHA-256 digests of our signing certificates
	 */
	public function __construct(
		?callable $decoder = null,
		private readonly ?array $certDigests = null,
		private readonly ?int $nowMillis = null,
	) {
		$this->decoder = $decoder ?? self::decodeWithGoogle(...);
	}

	/**
	 * @return array{ok: bool, reason: string, points?: int, signals?: string[]}
	 */
	public function verify(string $token, string $challenge): array
	{
		if ($token === '' || strlen($token) > 16384) {
			return self::fail('missing token');
		}

		$payload = ($this->decoder)($token);
		if (!is_array($payload)) {
			return self::fail('token could not be decoded');
		}

		$request = $payload['requestDetails'] ?? [];
		if (($request['requestPackageName'] ?? '') !== self::PACKAGE) {
			return self::fail('token is for another app');
		}
		if (!hash_equals($challenge, (string) ($request['nonce'] ?? ''))) {
			return self::fail('nonce mismatch (wrong or reused challenge)');
		}
		$now = $this->nowMillis ?? (int) (microtime(true) * 1000);
		if (abs($now - (int) ($request['timestampMillis'] ?? 0)) > self::MAX_AGE_SECONDS * 1000) {
			return self::fail('token too old');
		}

		$app     = $payload['appIntegrity']      ?? [];
		$verdict = $app['appRecognitionVerdict'] ?? 'UNEVALUATED';
		if (($app['packageName'] ?? '') !== self::PACKAGE) {
			return self::fail('app integrity is for another package');
		}
		$signals = [];
		$points  = 0;
		if ($verdict === 'UNRECOGNIZED_VERSION') {
			$ours = $this->certDigests ?? self::ourCertDigests();
			if (!array_intersect((array) ($app['certificateSha256Digest'] ?? []), $ours)) {
				return self::fail('app not signed by Larpnet');
			}
			$signals[] = 'Android app from outside Google Play, signed by Larpnet';
		} elseif ($verdict !== 'PLAY_RECOGNIZED') {
			return self::fail('app not recognised (' . $verdict . ')');
		}

		$device = (array) ($payload['deviceIntegrity']['deviceRecognitionVerdict'] ?? []);
		if (in_array('MEETS_DEVICE_INTEGRITY', $device, true) || in_array('MEETS_STRONG_INTEGRITY', $device, true)) {
			// clean
		} elseif (in_array('MEETS_BASIC_INTEGRITY', $device, true)) {
			$points += 2;
			$signals[] = 'Android device fails integrity checks (rooted or custom ROM)';
		} elseif (in_array('MEETS_VIRTUAL_INTEGRITY', $device, true)) {
			$points += 3;
			$signals[] = 'Android emulator';
		} else {
			return self::fail('device not trusted');
		}

		return ['ok' => true, 'reason' => '', 'points' => $points, 'signals' => $signals];
	}

	/**
	 * Our signing certificates (LarpnetAppLinks' list) as Play Integrity reports them:
	 * base64url of the SHA-256 digest, no padding.
	 *
	 * @return string[]
	 */
	public static function ourCertDigests(): array
	{
		return array_map(
			fn (string $fp): string => rtrim(strtr(base64_encode(hex2bin(str_replace(':', '', $fp))), '+/', '-_'), '='),
			LarpnetAppLinks::androidFingerprints(),
		);
	}

	private static function decodeWithGoogle(string $token): ?array
	{
		$account = self::serviceAccount();
		if (!$account) {
			DI::logger()->warning('larpnet play integrity: no service account configured');
			return null;
		}
		$accessToken = self::accessToken($account);
		if (!$accessToken) {
			return null;
		}

		$response = DI::httpClient()->post(
			'https://playintegrity.googleapis.com/v1/' . self::PACKAGE . ':decodeIntegrityToken',
			json_encode(['integrity_token' => $token]),
			['Authorization' => ['Bearer ' . $accessToken], 'Content-Type' => ['application/json']],
		);
		if (!$response->isSuccess()) {
			DI::logger()->warning('larpnet play integrity: decode failed', ['code' => $response->getReturnCode(), 'body' => substr($response->getBodyString(), 0, 500)]);
			return null;
		}

		$data = json_decode($response->getBodyString(), true);
		return is_array($data['tokenPayloadExternal'] ?? null) ? $data['tokenPayloadExternal'] : null;
	}

	private static function serviceAccount(): ?array
	{
		$json = DI::config()->get('larpnet', 'play_integrity_service_account_json')
			?: DI::config()->get('larpnet_notifications', 'fcm_service_account_json');
		$account = is_string($json) ? json_decode($json, true) : null;
		return (is_array($account) && !empty($account['client_email']) && !empty($account['private_key'])) ? $account : null;
	}

	/**
	 * OAuth2 token for the service account (signed-JWT grant), cached 55 minutes -- same
	 * scheme as addon/larpnet_fcm's larpnet_fcm_get_access_token(), different scope.
	 */
	private static function accessToken(array $account): ?string
	{
		$cacheKey = 'larpnet_play_integrity:access_token:' . $account['client_email'];
		$cached   = DI::cache()->get($cacheKey);
		if (is_string($cached) && $cached !== '') {
			return $cached;
		}

		$b64   = fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
		$now   = time();
		$input = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode([
			'iss'   => $account['client_email'],
			'scope' => 'https://www.googleapis.com/auth/playintegrity',
			'aud'   => 'https://oauth2.googleapis.com/token',
			'iat'   => $now,
			'exp'   => $now + 3600,
		]));
		$signature = '';
		if (!openssl_sign($input, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
			DI::logger()->warning('larpnet play integrity: could not sign the auth JWT');
			return null;
		}

		$response = DI::httpClient()->post('https://oauth2.googleapis.com/token', [
			'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
			'assertion'  => $input . '.' . $b64($signature),
		]);
		if (!$response->isSuccess()) {
			DI::logger()->warning('larpnet play integrity: OAuth2 token exchange failed', ['code' => $response->getReturnCode()]);
			return null;
		}

		$token = json_decode($response->getBodyString(), true)['access_token'] ?? null;
		if (is_string($token) && $token !== '') {
			DI::cache()->set($cacheKey, $token, Duration::HOUR - 5 * Duration::MINUTE);
			return $token;
		}
		return null;
	}

	private static function fail(string $reason): array
	{
		return ['ok' => false, 'reason' => $reason];
	}
}
