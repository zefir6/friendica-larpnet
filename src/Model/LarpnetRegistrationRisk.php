<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Model;

use Friendica\DI;

/**
 * larpnet: automatic check of a new registration (web form and native apps alike).
 *
 * Adds up points from simple signals and decides:
 *  - below `registration_approval_score`: the account is activated once the email is confirmed;
 *  - from there up: it goes to the admin approval queue (after email confirmation), with the
 *    findings in the note so the moderator sees why;
 *  - from `registration_reject_score` up, or on a hard rule (too fast, too many from one IP):
 *    refused outright.
 *
 * Settings (bin/console config larpnet <key> <value>):
 *  registration_approval_score   default 3
 *  registration_reject_score     default 10
 *  registration_home_countries   default "PL" (comma separated; Cloudflare's CF-IPCountry)
 *  registration_min_seconds      default 3   (web form: faster than this is a bot)
 *  registration_ip_daily_limit   default 5   (registrations per IP or IPv6 /64 per 24 h)
 *
 * score() is pure (all inputs passed in) so it is unit tested; assess() gathers the inputs.
 */
final readonly class LarpnetRegistrationRisk
{
	public const DEFAULTS = [
		'approval_score' => 3,
		'reject_score'   => 10,
		'home_countries' => 'PL',
		'min_seconds'    => 3,
		'ip_daily_limit' => 5,
	];

	/**
	 * @param string[] $signals Human-readable findings ("country: DE (+3)")
	 */
	public function __construct(
		public int $score,
		public array $signals,
		public bool $reject,
		public bool $needsApproval,
	) {}

	/**
	 * @param array $input  username, nickname, email, note, ip, country (CF-IPCountry or ''),
	 *                      elapsed (seconds the web form was open, null for the apps),
	 *                      extra (list of [points, signal] from elsewhere, e.g. the app check or captcha)
	 */
	public static function assess(array $input): self
	{
		$settings = [];
		foreach (self::DEFAULTS as $key => $default) {
			$settings[$key] = DI::config()->get('larpnet', 'registration_' . $key, $default);
		}

		$ip                   = (string) ($input['ip'] ?? '');
		$input['ip_attempts'] = $ip !== '' ? LarpnetRegistration::recentAttempts($ip) : 0;

		return self::score($input, $settings);
	}

	public static function score(array $input, array $settings): self
	{
		$settings += self::DEFAULTS;
		$points  = 0;
		$signals = [];
		$reject  = false;

		$add = function (int $p, string $signal) use (&$points, &$signals): void {
			$points += $p;
			$signals[] = $signal . ' (+' . $p . ')';
		};

		// Country, from Cloudflare. "T1" is Tor; "XX" unknown.
		$country = strtoupper(trim((string) ($input['country'] ?? '')));
		$home    = array_filter(array_map(fn ($c): string => strtoupper(trim($c)), explode(',', (string) $settings['home_countries'])));
		if ($country === 'T1') {
			$add(6, 'Tor network');
		} elseif ($country !== '' && $country !== 'XX' && $home && !in_array($country, $home, true)) {
			$add(3, 'country: ' . $country);
		}

		// How long the web form was open.
		if (isset($input['elapsed'])) {
			$elapsed = (int) $input['elapsed'];
			if ($elapsed < (int) $settings['min_seconds']) {
				$reject    = true;
				$signals[] = 'form sent ' . $elapsed . ' s after opening (reject)';
			} elseif ($elapsed < 10) {
				$add(2, 'form sent ' . $elapsed . ' s after opening');
			}
		}

		// Earlier registrations from the same address today.
		$attempts = (int) ($input['ip_attempts'] ?? 0);
		if ($attempts >= (int) $settings['ip_daily_limit']) {
			$reject    = true;
			$signals[] = $attempts . ' registrations from this IP today (reject)';
		} elseif ($attempts > 0) {
			$add(min(6, 2 * $attempts), $attempts . ' other registration(s) from this IP today');
		}

		// Links where nobody puts links.
		$linkPattern = '~(https?://|www\.|\b[a-z0-9-]+\.(com|net|org|ru|cn|xyz|top|info|biz|io|shop|online|site)\b)~i';
		if (preg_match($linkPattern, (string) ($input['username'] ?? ''))) {
			$add(4, 'link in the display name');
		}
		if (preg_match($linkPattern, (string) ($input['note'] ?? ''))) {
			$add(3, 'link in the note');
		}

		$username = (string) ($input['username'] ?? '');
		if ($username !== '' && !preg_match('/\p{L}/u', $username)) {
			$add(2, 'display name has no letters');
		}

		if (preg_match('/\d{4,}$/', (string) ($input['nickname'] ?? ''))) {
			$add(1, 'username ends in 4+ digits');
		}

		$local = strstr((string) ($input['email'] ?? ''), '@', true) ?: '';
		if (preg_match_all('/\d/', $local) >= 5) {
			$add(1, 'email address with many digits');
		}

		foreach ($input['extra'] ?? [] as [$p, $signal]) {
			if ($p > 0) {
				$add((int) $p, (string) $signal);
			} else {
				$signals[] = (string) $signal;
			}
		}

		if ($points >= (int) $settings['reject_score']) {
			$reject = true;
		}

		return new self($points, $signals, $reject, $points >= (int) $settings['approval_score']);
	}

	/**
	 * The client's country as Cloudflare sees it ('' without Cloudflare in front).
	 */
	public static function requestCountry(): string
	{
		return (string) ($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '');
	}

	/**
	 * Text appended to the note the admin sees in the approval queue.
	 */
	public function summary(): string
	{
		return 'Automatic check: score ' . $this->score . ($this->signals ? ' -- ' . implode('; ', $this->signals) : '');
	}
}
