<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Security\LarpnetAttestation;

use Friendica\Core\Cache\Enum\Duration;
use Friendica\DI;

/**
 * larpnet: "this registration comes from our genuine app" for the native-app registration API.
 *
 * Flow: the app asks for a challenge (issueChallenge), has the platform attest it (Android:
 * Play Integrity with the challenge as nonce; iOS: App Attest with SHA256(challenge) as
 * clientDataHash), and sends the result along with the registration. check() consumes the
 * challenge (single use, 10 minutes) and verifies the platform proof.
 *
 * What happens to a registration WITHOUT a valid proof is `larpnet.registration_unattested`:
 *  - "reject" (default): refused; the app points the person to the website instead;
 *  - "approve": allowed, but always into the approval queue (for testing on emulators and the
 *    iOS simulator, which can't attest).
 */
final class Attestation
{
	private const CHALLENGE_TTL = 10 * Duration::MINUTE;
	private const CACHE_PREFIX  = 'larpnet_registration_challenge:';

	public static function issueChallenge(): string
	{
		$challenge = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		DI::cache()->set(self::CACHE_PREFIX . hash('sha256', $challenge), 1, self::CHALLENGE_TTL);
		return $challenge;
	}

	/**
	 * Consumes the challenge whatever the outcome, so a proof can never be replayed.
	 */
	public static function consumeChallenge(string $challenge): bool
	{
		if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
			return false;
		}
		$key   = self::CACHE_PREFIX . hash('sha256', $challenge);
		$known = DI::cache()->get($key) !== null;
		DI::cache()->delete($key);
		return $known;
	}

	/**
	 * @param array $input platform (android|ios), challenge, and integrity_token (Android) or
	 *                     attestation + key_id (iOS, both standard base64)
	 *
	 * @return array{ok: bool, reason: string, points: int, signals: string[]}
	 */
	public static function check(array $input): array
	{
		$challenge = (string) ($input['challenge'] ?? '');
		if (!self::consumeChallenge($challenge)) {
			return ['ok' => false, 'reason' => 'unknown or expired challenge', 'points' => 0, 'signals' => []];
		}

		switch ($input['platform'] ?? '') {
			case 'android':
				$result = (new PlayIntegrity())->verify((string) ($input['integrity_token'] ?? ''), $challenge);
				break;
			case 'ios':
				$attestation = base64_decode((string) ($input['attestation'] ?? ''), true);
				$keyId       = base64_decode((string) ($input['key_id'] ?? ''), true);
				if ($attestation === false || $keyId === false || $attestation === '' || strlen($keyId) !== 32) {
					$result = ['ok' => false, 'reason' => 'missing attestation'];
					break;
				}
				$appAttest = new AppAttest(allowDevelopment: (bool) DI::config()->get('larpnet', 'registration_appattest_development', true));
				$result    = $appAttest->verify($attestation, $keyId, $challenge);
				if ($result['ok'] && ($result['environment'] ?? '') === 'development') {
					$result['signals'] = ['iOS development build'];
				}
				break;
			default:
				$result = ['ok' => false, 'reason' => 'no app proof'];
		}

		return [
			'ok'      => (bool) $result['ok'],
			'reason'  => (string) ($result['reason'] ?? ''),
			'points'  => (int) ($result['points'] ?? 0),
			'signals' => (array) ($result['signals'] ?? []),
		];
	}

	public static function unattestedPolicy(): string
	{
		return DI::config()->get('larpnet', 'registration_unattested', 'reject') === 'approve' ? 'approve' : 'reject';
	}
}
