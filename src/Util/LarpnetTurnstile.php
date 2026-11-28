<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Util;

use Friendica\DI;

/**
 * larpnet: Cloudflare Turnstile on the web registration form.
 *
 * Off until both keys are set:
 *   bin/console config larpnet turnstile_site_key <site key>
 *   bin/console config larpnet turnstile_secret_key <secret key>
 *
 * The native apps never see it: they prove themselves with Play Integrity / App Attest instead
 * (Security\LarpnetAttestation).
 */
final class LarpnetTurnstile
{
	public const RESULT_PASSED      = 'passed';
	public const RESULT_FAILED      = 'failed';
	public const RESULT_UNAVAILABLE = 'unavailable';

	private const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

	public static function siteKey(): string
	{
		return trim((string) DI::config()->get('larpnet', 'turnstile_site_key', ''));
	}

	public static function isEnabled(): bool
	{
		return self::siteKey() !== '' && self::secretKey() !== '';
	}

	/**
	 * RESULT_UNAVAILABLE when Cloudflare could not be asked: the caller then sends the
	 * registration to approval instead of refusing everyone while siteverify is down.
	 */
	public static function verify(string $response, string $ip): string
	{
		if ($response === '' || strlen($response) > 2048) {
			return self::RESULT_FAILED;
		}

		try {
			$result = DI::httpClient()->post(self::VERIFY_URL, [
				'secret'   => self::secretKey(),
				'response' => $response,
				'remoteip' => $ip,
			]);
		} catch (\Throwable $e) {
			DI::logger()->warning('larpnet turnstile: siteverify request failed', ['exception' => $e->getMessage()]);
			return self::RESULT_UNAVAILABLE;
		}

		if (!$result->isSuccess()) {
			DI::logger()->warning('larpnet turnstile: siteverify HTTP error', ['code' => $result->getReturnCode()]);
			return self::RESULT_UNAVAILABLE;
		}

		$data = json_decode($result->getBodyString(), true);
		if (!is_array($data)) {
			return self::RESULT_UNAVAILABLE;
		}

		if (empty($data['success'])) {
			DI::logger()->notice('larpnet turnstile: rejected', ['errors' => $data['error-codes'] ?? []]);
			return self::RESULT_FAILED;
		}

		if (($data['action'] ?? 'register') !== 'register') {
			DI::logger()->notice('larpnet turnstile: wrong action', ['action' => $data['action'] ?? '']);
			return self::RESULT_FAILED;
		}

		return self::RESULT_PASSED;
	}

	private static function secretKey(): string
	{
		return trim((string) DI::config()->get('larpnet', 'turnstile_secret_key', ''));
	}
}
