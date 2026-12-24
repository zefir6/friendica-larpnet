<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Model;

use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Strings;

/**
 * larpnet: sign-in with Google and Apple (OpenID Connect, authorization code flow).
 *
 * Only the web does the provider dance (`Module\LarpnetSso`); the native apps sign in through
 * the web login page in a Custom Tab / ASWebAuthenticationSession, so they get it for free.
 *
 * Settings (`bin/console config larpnet <key> <value>`), a provider is off until all are set:
 *   google_client_id, google_client_secret
 *   apple_client_id (the Services ID), apple_team_id, apple_key_id, apple_private_key (the .p8, PEM)
 *
 * The id_token comes straight from the provider's token endpoint over TLS, authenticated with
 * our client secret, so its signature isn't checked again (OpenID Connect Core 3.1.3.7);
 * issuer, audience, expiry and nonce are.
 */
class LarpnetSso
{
	public const GOOGLE = 'google';
	public const APPLE  = 'apple';

	private const PROVIDERS = [
		self::GOOGLE => [
			'name'      => 'Google',
			'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
			'token'     => 'https://oauth2.googleapis.com/token',
			'issuers'   => ['https://accounts.google.com', 'accounts.google.com'],
			'keys'      => ['google_client_id', 'google_client_secret'],
		],
		self::APPLE => [
			'name'      => 'Apple',
			'authorize' => 'https://appleid.apple.com/auth/authorize',
			'token'     => 'https://appleid.apple.com/auth/token',
			'issuers'   => ['https://appleid.apple.com'],
			'keys'      => ['apple_client_id', 'apple_team_id', 'apple_key_id', 'apple_private_key'],
		],
	];

	public static function isProvider(string $provider): bool
	{
		return isset(self::PROVIDERS[$provider]);
	}

	public static function name(string $provider): string
	{
		return self::PROVIDERS[$provider]['name'] ?? $provider;
	}

	/**
	 * The admin's checkbox for a provider (Admin > Site, `larpnet.<provider>_enabled`), on unless
	 * turned off. Its keys stay saved while it is off.
	 */
	public static function isSwitchedOn(string $provider): bool
	{
		return (string) DI::config()->get('larpnet', $provider . '_enabled', '1') !== '0';
	}

	/** @return string[] the labels of the admin fields a provider still lacks */
	public static function missingFields(string $provider): array
	{
		$labels = [
			'google_client_id'     => DI::l10n()->t('Client ID'),
			'google_client_secret' => DI::l10n()->t('Client secret'),
			'apple_client_id'      => DI::l10n()->t('Services ID'),
			'apple_team_id'        => DI::l10n()->t('Team ID'),
			'apple_key_id'         => DI::l10n()->t('Key ID'),
			'apple_private_key'    => DI::l10n()->t('Private key (.p8)'),
		];
		$missing = [];
		foreach (self::PROVIDERS[$provider]['keys'] ?? [] as $key) {
			if (self::config($key) === '') {
				$missing[] = $labels[$key];
			}
		}
		return $missing;
	}

	public static function isConfigured(string $provider): bool
	{
		if (!self::isProvider($provider)) {
			return false;
		}
		foreach (self::PROVIDERS[$provider]['keys'] as $key) {
			if (trim((string) DI::config()->get('larpnet', $key)) === '') {
				return false;
			}
		}
		return true;
	}

	/** Shown and usable: switched on and fully configured. */
	public static function isEnabled(string $provider): bool
	{
		return self::isSwitchedOn($provider) && self::isConfigured($provider);
	}

	/** @return string[] the configured providers, Google first */
	public static function enabledProviders(): array
	{
		return array_values(array_filter(array_keys(self::PROVIDERS), self::isEnabled(...)));
	}

	/**
	 * The buttons under the login and registration forms (larpnet `login.tpl`, `register.tpl`).
	 *
	 * @return array<array{provider: string, name: string, url: string, label: string}>
	 */
	public static function buttons(string $returnPath, bool $signup = false): array
	{
		$buttons = [];
		foreach (self::enabledProviders() as $provider) {
			$buttons[] = [
				'provider' => $provider,
				'name'     => self::name($provider),
				'url'      => 'sso/' . $provider . ($returnPath !== '' ? '?' . http_build_query(['return_path' => $returnPath]) : ''),
				'label'    => $signup
					? DI::l10n()->t('Sign up with %s', self::name($provider))
					: DI::l10n()->t('Sign in with %s', self::name($provider)),
			];
		}
		return $buttons;
	}

	public static function redirectUri(string $provider): string
	{
		return DI::baseUrl() . '/sso/' . $provider . '/callback';
	}

	/**
	 * Where to send the browser. $verifier: PKCE, Google only.
	 */
	public static function authorizeUrl(string $provider, string $state, string $nonce, string $verifier): string
	{
		$params = [
			'client_id'     => self::config($provider . '_client_id'),
			'redirect_uri'  => self::redirectUri($provider),
			'response_type' => 'code',
			'state'         => $state,
			'nonce'         => $nonce,
		];

		if ($provider === self::GOOGLE) {
			$params += [
				'scope'                 => 'openid email profile',
				'code_challenge'        => self::base64url(hash('sha256', $verifier, true)),
				'code_challenge_method' => 'S256',
				'prompt'                => 'select_account',
			];
		} else {
			// Apple only returns name and email with form_post, and the name only the first time.
			$params += [
				'scope'         => 'name email',
				'response_mode' => 'form_post',
			];
		}

		return self::PROVIDERS[$provider]['authorize'] . '?' . http_build_query($params);
	}

	/**
	 * Trades the code for the identity.
	 *
	 * @return array{subject: string, email: string, email_verified: bool, name: string}
	 * @throws \RuntimeException on any failure (logged; the message is not for users)
	 */
	public static function exchange(string $provider, string $code, string $nonce, string $verifier): array
	{
		$params = [
			'grant_type'    => 'authorization_code',
			'code'          => $code,
			'redirect_uri'  => self::redirectUri($provider),
			'client_id'     => self::config($provider . '_client_id'),
			'client_secret' => $provider === self::APPLE ? self::appleClientSecret() : self::config('google_client_secret'),
		];
		if ($provider === self::GOOGLE) {
			$params['code_verifier'] = $verifier;
		}

		[$code, $body] = self::postForm(self::PROVIDERS[$provider]['token'], $params);
		$data          = json_decode($body, true);
		if ($code < 200 || $code >= 300 || !is_array($data) || empty($data['id_token'])) {
			throw new \RuntimeException('token endpoint answered ' . $code . ': ' . substr($body, 0, 300));
		}

		$claims = self::decodeIdToken((string) $data['id_token']);

		if (!in_array($claims['iss'] ?? '', self::PROVIDERS[$provider]['issuers'], true)) {
			throw new \RuntimeException('wrong issuer: ' . ($claims['iss'] ?? ''));
		}
		$aud = (array) ($claims['aud'] ?? []);
		if (!in_array(self::config($provider . '_client_id'), $aud, true)) {
			throw new \RuntimeException('wrong audience');
		}
		if ((int) ($claims['exp'] ?? 0) < time() - 60) {
			throw new \RuntimeException('expired id_token');
		}
		if (!hash_equals($nonce, (string) ($claims['nonce'] ?? ''))) {
			throw new \RuntimeException('nonce mismatch');
		}
		if (empty($claims['sub'])) {
			throw new \RuntimeException('no subject');
		}

		$verified = $claims['email_verified'] ?? false;

		return [
			'subject' => (string) $claims['sub'],
			'email'   => strtolower(trim((string) ($claims['email'] ?? ''))),
			// Apple sends "true" as a string
			'email_verified' => $verified === true || $verified === 'true',
			'name'           => trim((string) ($claims['name'] ?? '')),
		];
	}

	/** @return array the id_token's claims */
	public static function decodeIdToken(string $jwt): array
	{
		$parts = explode('.', $jwt);
		if (count($parts) !== 3) {
			throw new \RuntimeException('malformed id_token');
		}
		$claims = json_decode(self::base64urlDecode($parts[1]), true);
		if (!is_array($claims)) {
			throw new \RuntimeException('malformed id_token payload');
		}
		return $claims;
	}

	/**
	 * Apple's client secret: an ES256 JWT signed with the Sign in with Apple key, valid 5 minutes.
	 */
	public static function appleClientSecret(): string
	{
		$header  = ['alg' => 'ES256', 'kid' => self::config('apple_key_id')];
		$payload = [
			'iss' => self::config('apple_team_id'),
			'iat' => time(),
			'exp' => time() + 300,
			'aud' => 'https://appleid.apple.com',
			'sub' => self::config('apple_client_id'),
		];

		$input = self::base64url(json_encode($header)) . '.' . self::base64url(json_encode($payload));

		// The .p8 may be stored on one line with literal \n (bin/console config).
		$key = openssl_pkey_get_private(str_replace('\n', "\n", self::config('apple_private_key')));
		if ($key === false || !openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256)) {
			throw new \RuntimeException('cannot sign with apple_private_key');
		}

		return $input . '.' . self::base64url(self::derToRawSignature($der));
	}

	/** An ECDSA DER signature (SEQUENCE of two INTEGERs) as JWS wants it: r and s, 32 bytes each. */
	public static function derToRawSignature(string $der): string
	{
		$offset = 2;
		if (ord($der[1]) & 0x80) {
			$offset += ord($der[1]) & 0x7f;
		}

		$raw = '';
		for ($i = 0; $i < 2; $i++) {
			if (ord($der[$offset]) !== 0x02) {
				throw new \RuntimeException('bad DER signature');
			}
			$length  = ord($der[$offset + 1]);
			$integer = substr($der, $offset + 2, $length);
			$offset += 2 + $length;
			$raw .= str_pad(ltrim($integer, "\x00"), 32, "\x00", STR_PAD_LEFT);
		}

		return $raw;
	}

	public static function randomToken(): string
	{
		return Strings::getRandomHex(32);
	}

	// -- Linked identities -------------------------------------------------------

	/** A person's own account, not a group/page (those have `parent-uid`; a person's is NULL, or 0 in older rows). */
	public const PERSON_CONDITION = '(`parent-uid` IS NULL OR `parent-uid` = 0)';

	public static function findUid(string $provider, string $subject): ?int
	{
		$row = DBA::selectFirst('larpnet-sso-identity', ['uid'], ['provider' => $provider, 'subject' => $subject]);
		return DBA::isResult($row) ? (int) $row['uid'] : null;
	}

	public static function link(int $uid, string $provider, string $subject, string $email): void
	{
		DBA::delete('larpnet-sso-identity', ['uid' => $uid, 'provider' => $provider]);
		DBA::insert('larpnet-sso-identity', [
			'uid'        => $uid,
			'provider'   => $provider,
			'subject'    => $subject,
			'email'      => $email,
			'created'    => DateTimeFormat::utcNow(),
			'last-login' => DateTimeFormat::utcNow(),
		]);
	}

	public static function touch(string $provider, string $subject, string $email): void
	{
		$fields = ['last-login' => DateTimeFormat::utcNow()];
		if ($email !== '') {
			$fields['email'] = $email;
		}
		DBA::update('larpnet-sso-identity', $fields, ['provider' => $provider, 'subject' => $subject]);
	}

	public static function unlink(int $uid, string $provider): void
	{
		DBA::delete('larpnet-sso-identity', ['uid' => $uid, 'provider' => $provider]);
	}

	/** @return array<string, array{email: string, created: string}> the user's linked providers */
	public static function forUser(int $uid): array
	{
		$linked = [];
		foreach (DBA::selectToArray('larpnet-sso-identity', ['provider', 'email', 'created'], ['uid' => $uid]) as $row) {
			$linked[$row['provider']] = ['email' => (string) $row['email'], 'created' => (string) $row['created']];
		}
		return $linked;
	}

	/**
	 * The one person account with this confirmed address, if there is exactly one. Groups and
	 * pages (`parent-uid`) share their owner's address and are never matched.
	 */
	public static function uidForEmail(string $email): ?int
	{
		if ($email === '') {
			return null;
		}
		$users = DBA::selectToArray('user', ['uid'], [
			"`email` = ? AND `verified` AND NOT `account_removed` AND NOT `account_expired` AND " . self::PERSON_CONDITION,
			$email,
		]);
		return count($users) === 1 ? (int) $users[0]['uid'] : null;
	}

	/** A nickname suggestion from the address or name: lower-case letters, digits and _ only. */
	public static function suggestNickname(string $email, string $name): string
	{
		$base = $email !== '' ? strstr($email, '@', true) : $name;
		$base = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) $base) ?: '');
		$base = trim((string) preg_replace('/[^a-z0-9_]+/', '', $base), '_');
		if (strlen($base) < 3) {
			$base = 'larp' . $base;
		}
		$base = substr($base, 0, 24);

		$nickname = $base;
		for ($i = 2; $i < 100 && (DBA::exists('user', ['nickname' => $nickname]) || DBA::exists('userd', ['username' => $nickname])); $i++) {
			$nickname = $base . $i;
		}
		return $nickname;
	}

	// -- Admin > Site > "Sign in with Google and Apple" (larpnet admin/site.tpl) -------

	/** Plain settings, shown and edited as they are. */
	private const ADMIN_PLAIN = ['google_client_id', 'apple_client_id', 'apple_team_id', 'apple_key_id'];

	/**
	 * The form fields (field_input / field_password / field_textarea / field_checkbox arrays).
	 */
	public static function adminFields(): array
	{
		$l10n  = DI::l10n();
		$saved = fn (string $key): string => self::config($key) !== ''
			? $l10n->t('Saved. Leave empty to keep it, enter a new one to replace it.')
			: $l10n->t('Not set.');
		$state = fn (string $provider): string => match (true) {
			!self::isSwitchedOn($provider) => $l10n->t('Off.'),
			!self::isConfigured($provider) => $l10n->t('Off: missing %s.', implode(', ', self::missingFields($provider))),
			default                        => $l10n->t('On: the button is shown on the login and registration pages.'),
		};

		return [
			'$larpnet_sso_title' => $l10n->t('Sign in with Google and Apple'),
			'$larpnet_sso_intro' => $l10n->t('People can sign in and sign up on the website and in the phone apps with their Google or Apple account. Turned off, the button disappears and nobody can sign in with that provider (people use their Larpnet password); its keys stay saved, and connected accounts work again when you turn it back on.'),

			'$larpnet_sso_google'       => 'Google',
			'$larpnet_sso_google_state' => $state(self::GOOGLE),
			'$larpnet_sso_google_help'  => $l10n->t('Google Cloud Console > APIs & Services > Credentials > OAuth client ID, type "Web application". Authorized redirect URI: %s', self::redirectUri(self::GOOGLE)),
			'$google_enabled'           => ['larpnet_sso_google_enabled', $l10n->t('Enable sign-in with Google'), self::isSwitchedOn(self::GOOGLE), ''],
			'$google_client_id'         => ['larpnet_sso_google_client_id', $l10n->t('Client ID'), self::config('google_client_id'), ''],
			'$google_client_secret'     => ['larpnet_sso_google_client_secret', $l10n->t('Client secret'), '', $saved('google_client_secret'), '', 'autocomplete="new-password"'],

			'$larpnet_sso_apple'       => 'Apple',
			'$larpnet_sso_apple_state' => $state(self::APPLE),
			'$larpnet_sso_apple_help'  => $l10n->t('Apple Developer > Certificates, Identifiers & Profiles: a Services ID with Sign in with Apple, domain %s and return URL %s; and a key with Sign in with Apple (the .p8 file).', DI::baseUrl()->getHost(), self::redirectUri(self::APPLE)),
			'$apple_enabled'           => ['larpnet_sso_apple_enabled', $l10n->t('Enable sign-in with Apple'), self::isSwitchedOn(self::APPLE), ''],
			'$apple_client_id'         => ['larpnet_sso_apple_client_id', $l10n->t('Services ID'), self::config('apple_client_id'), $l10n->t('e.g. pl.larpnet.web')],
			'$apple_team_id'           => ['larpnet_sso_apple_team_id', $l10n->t('Team ID'), self::config('apple_team_id'), ''],
			'$apple_key_id'            => ['larpnet_sso_apple_key_id', $l10n->t('Key ID'), self::config('apple_key_id'), ''],
			'$apple_private_key'       => ['larpnet_sso_apple_private_key', $l10n->t('Private key (.p8)'), '', $saved('apple_private_key') . ' ' . $l10n->t('Paste the whole file, from -----BEGIN PRIVATE KEY----- to -----END PRIVATE KEY-----.')],
		];
	}

	/**
	 * Saves the admin form. Only runs when the form had the section (larpnet theme).
	 *
	 * @return string[] user-facing problems; nothing is saved for a field that has one
	 */
	public static function saveAdminSettings(array $post): array
	{
		if (empty($post['larpnet_sso_form'])) {
			return [];
		}

		$l10n   = DI::l10n();
		$errors = [];

		foreach (self::ADMIN_PLAIN as $key) {
			$value = trim((string) ($post['larpnet_sso_' . $key] ?? ''));
			if ($value === '') {
				DI::config()->delete('larpnet', $key);
			} else {
				DI::config()->set('larpnet', $key, $value);
			}
		}

		// Secrets are never sent back to the browser: an empty field keeps the saved value.
		$secret = trim((string) ($post['larpnet_sso_google_client_secret'] ?? ''));
		if ($secret !== '') {
			DI::config()->set('larpnet', 'google_client_secret', $secret);
		}

		$pasted = trim((string) ($post['larpnet_sso_apple_private_key'] ?? ''));
		if ($pasted !== '') {
			$pem = self::normalizePrivateKey($pasted);
			if ($pem === null) {
				$errors[] = $l10n->t('The Apple private key is not a valid .p8 key. It was not saved.');
			} else {
				DI::config()->set('larpnet', 'apple_private_key', $pem);
			}
		}

		foreach ([self::GOOGLE, self::APPLE] as $provider) {
			$on = !empty($post['larpnet_sso_' . $provider . '_enabled']);
			DI::config()->set('larpnet', $provider . '_enabled', $on ? '1' : '0');
			if ($on && ($missing = self::missingFields($provider))) {
				$errors[] = $l10n->t('%s stays off until these are filled in: %s.', self::name($provider), implode(', ', $missing));
			}
		}

		return $errors;
	}

	/**
	 * A clean PEM of an EC private key (Apple's .p8) from whatever was pasted: with or without the
	 * BEGIN/END lines, with extra spaces, tabs, Windows/Mac line ends, literal "\n" or invisible
	 * characters. Null if it is no EC private key.
	 */
	public static function normalizePrivateKey(string $pasted): ?string
	{
		$body = str_replace('\n', "\n", $pasted);
		$body = (string) preg_replace('/-----(BEGIN|END)[^-]*-----/', '', $body);
		$body = (string) preg_replace('~[^A-Za-z0-9+/=]~', '', $body);
		if ($body === '' || base64_decode($body, true) === false) {
			return null;
		}

		$pem     = "-----BEGIN PRIVATE KEY-----\n" . chunk_split($body, 64, "\n") . "-----END PRIVATE KEY-----\n";
		$key     = openssl_pkey_get_private($pem);
		$details = $key ? openssl_pkey_get_details($key) : false;
		if (!$details || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC) {
			$reasons = [];
			while ($error = openssl_error_string()) {
				$reasons[] = $error;
			}
			DI::logger()->notice('larpnet sso: Apple private key not accepted', ['length' => strlen($body), 'openssl' => $reasons]);
			return null;
		}

		return $pem;
	}

	/**
	 * POSTs a form to the provider's token endpoint.
	 *
	 * test.larpnet.pl has no internet access (it runs on a copy of prod's data, so nothing may leave
	 * it under the larpnet.pl identity). There `larpnet.sso_proxy` names an allowlist proxy that
	 * only lets Google's and Apple's token endpoints through (larpnet-config `sso-proxy`), used for
	 * this one call only -- Friendica's own HTTP client stays without any route out. Never set it
	 * on prod.
	 *
	 * @return array{0: int, 1: string} HTTP status (0: no connection) and body
	 */
	private static function postForm(string $url, array $params): array
	{
		$proxy = self::config('sso_proxy');
		if ($proxy === '') {
			$response = DI::httpClient()->post($url, $params, ['Accept' => 'application/json']);
			return [(int) $response->getReturnCode(), $response->getBodyString()];
		}

		$curl = curl_init($url);
		curl_setopt_array($curl, [
			CURLOPT_POST            => true,
			CURLOPT_POSTFIELDS      => http_build_query($params),
			CURLOPT_HTTPHEADER      => ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
			CURLOPT_RETURNTRANSFER  => true,
			CURLOPT_PROXY           => $proxy,
			CURLOPT_HTTPPROXYTUNNEL => true,
			CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
			CURLOPT_CONNECTTIMEOUT  => 10,
			CURLOPT_TIMEOUT         => 20,
		]);
		$body = curl_exec($curl);
		$code = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
		if ($body === false) {
			DI::logger()->warning('larpnet sso: request through sso_proxy failed', ['error' => curl_error($curl)]);
		}

		return [$code, is_string($body) ? $body : ''];
	}

	private static function config(string $key): string
	{
		return trim((string) DI::config()->get('larpnet', $key));
	}

	private static function base64url(string $data): string
	{
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}

	private static function base64urlDecode(string $data): string
	{
		return (string) base64_decode(strtr($data, '-_', '+/') . str_repeat('=', (4 - strlen($data) % 4) % 4));
	}
}
