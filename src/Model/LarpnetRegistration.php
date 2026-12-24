<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Model;

use Friendica\Core\Search;
use Friendica\Core\Worker;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Security\OAuth;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Proxy;
use Friendica\Util\Strings;

/**
 * larpnet: email confirmation for new accounts, shared by the web form (Module\Register) and
 * the native apps (Module\Api\Mastodon\LarpnetAccountRegister).
 *
 * A new account is created by User::create() as verified=0, blocked=1, so it can't log in and
 * is hidden everywhere (the moderation lists only show verified or `register`-queued users).
 * The person gets an email with a link and a 6-digit code (the code is for the phone apps, so
 * nobody has to leave the app). Confirming either:
 *  - activates the account (verified=1, blocked=0), or
 *  - when the policy or the risk score (LarpnetRegistrationRisk) asked for it, puts it in the
 *    normal admin approval queue (`register` table), so admins only ever see confirmed addresses.
 * Unconfirmed accounts are deleted after TTL_HOURS like a denied approval (User::deny()): no
 * `userd` row, so the nickname becomes free again.
 */
final class LarpnetRegistration
{
	public const TTL_HOURS        = 48;
	public const MAX_ATTEMPTS     = 5;
	public const MAX_SENDS        = 4;
	public const RESEND_SECONDS   = 60;
	public const CLAIM_DAYS       = 30;
	private const IP_HISTORY_DAYS = 7;

	public const STATUS_CONFIRMED        = 'confirmed';
	public const STATUS_APPROVAL_PENDING = 'approval_pending';
	public const STATUS_INVALID          = 'invalid';
	public const STATUS_EXPIRED          = 'expired';
	public const STATUS_TOO_MANY         = 'too_many_attempts';
	public const STATUS_SENT             = 'sent';
	public const STATUS_TOO_SOON         = 'too_soon';

	/**
	 * Creates the (unconfirmed) account and sends the confirmation email.
	 *
	 * @param array    $data          User::create() input (username, nickname, email, password1, confirm, ...)
	 * @param bool     $needsApproval Queue for admin approval once the address is confirmed
	 * @param string   $note          Note for the admin (the person's own plus the automatic check's findings)
	 * @param int|null $applicationId OAuth application that registered (native apps), to hand it a token on confirmation
	 *
	 * @return array{user: array, public_id: string}
	 * @throws \Exception User::create()'s validation errors (user-facing messages)
	 */
	public static function createPending(array $data, bool $needsApproval, string $note, string $language, ?int $applicationId = null): array
	{
		self::purgeExpired();

		$data['verified'] = 0;
		$data['blocked']  = 1;
		$data['language'] = $language;

		$result = User::create($data);
		$user   = $result['user'];

		$publicId = Strings::getRandomHex(32);
		$token    = Strings::getRandomHex(64);
		$code     = self::newCode();

		DBA::insert('larpnet-registration', [
			'uid'            => $user['uid'],
			'public-id'      => $publicId,
			'token-hash'     => hash('sha256', $token),
			'code-hash'      => self::codeHash($publicId, $code),
			'attempts'       => 0,
			'sends'          => 1,
			'last-sent'      => DateTimeFormat::utcNow(),
			'created'        => DateTimeFormat::utcNow(),
			'expires'        => DateTimeFormat::utc('now + ' . self::TTL_HOURS . ' hours'),
			'needs-approval' => $needsApproval,
			'note'           => $note,
			'language'       => $language,
			'application-id' => $applicationId,
		]);

		self::sendEmail($user, $token, $code, $language);

		return ['user' => $user, 'public_id' => $publicId];
	}

	/**
	 * Creates an account registered from a native app, without email confirmation: the app's
	 * platform proof (Play Integrity / App Attest) stands in for it. The account is active at
	 * once, or -- when $needsApproval -- goes straight to the admin approval queue.
	 *
	 * When it goes to approval, the result carries a `claim`: a one-time secret the app keeps and
	 * trades for its access token through claim() once an admin approved the account, so the
	 * person never has to log in through the browser.
	 *
	 * @return array{user: array, status: string, uid: int, application-id: int|null, claim?: string}
	 * @throws \Exception User::create()'s validation errors (user-facing messages)
	 */
	public static function createFromApp(array $data, bool $needsApproval, string $note, string $language, int $applicationId): array
	{
		self::purgeExpired();

		$data['verified'] = 0;
		$data['blocked']  = 1;
		$data['language'] = $language;

		$user = User::create($data)['user'];

		$result = ['user' => $user] + self::complete([
			'uid'            => $user['uid'],
			'needs-approval' => $needsApproval,
			'note'           => $note,
			'language'       => $language,
			'application-id' => $applicationId,
		], false);

		if ($result['status'] === self::STATUS_APPROVAL_PENDING) {
			$claim = Strings::getRandomHex(64);
			DI::pConfig()->set($user['uid'], 'larpnet', 'registration_claim', hash('sha256', $claim));
			DI::pConfig()->set($user['uid'], 'larpnet', 'registration_claim_app', (string) $applicationId);
			DI::pConfig()->set($user['uid'], 'larpnet', 'registration_claim_created', (string) time());
			$result['claim'] = $claim;
		}

		return $result;
	}

	/**
	 * Creates an account signed up with Google or Apple (LarpnetSso): the provider already
	 * verified the address, so there is no confirmation email. Active at once, or in the admin
	 * approval queue when $needsApproval.
	 *
	 * @return array{user: array, status: string, uid: int}
	 * @throws \Exception User::create()'s validation errors (user-facing messages)
	 */
	public static function createFromSso(array $data, bool $needsApproval, string $note, string $language): array
	{
		self::purgeExpired();

		$data['verified'] = 0;
		$data['blocked']  = 1;
		$data['language'] = $language;

		$user = User::create($data)['user'];

		return ['user' => $user] + self::complete([
			'uid'            => $user['uid'],
			'needs-approval' => $needsApproval,
			'note'           => $note,
			'language'       => $language,
			'application-id' => null,
		], true);
	}

	/**
	 * Trades the claim from createFromApp() for the app's access token once the account is
	 * approved. Only the app that registered can use it (it also holds that app's client
	 * secret), only once, and for CLAIM_DAYS.
	 *
	 * @return array{status: string, token?: array}
	 *   confirmed (with token), approval_pending, or expired (unknown, used, denied, too old)
	 */
	public static function claim(string $claim, int $applicationId): array
	{
		if (!preg_match('/^[0-9a-f]{64}$/', $claim)) {
			return ['status' => self::STATUS_EXPIRED];
		}

		$row = DBA::selectFirst('pconfig', ['uid'], ['cat' => 'larpnet', 'k' => 'registration_claim', 'v' => hash('sha256', $claim)]);
		if (!DBA::isResult($row)) {
			return ['status' => self::STATUS_EXPIRED];
		}

		$uid     = (int) $row['uid'];
		$user    = DBA::selectFirst('user', ['verified', 'blocked', 'account_removed', 'account_expired'], ['uid' => $uid]);
		$app     = (int) DI::pConfig()->get($uid, 'larpnet', 'registration_claim_app');
		$created = (int) DI::pConfig()->get($uid, 'larpnet', 'registration_claim_created');
		if (!DBA::isResult($user) || $user['account_removed'] || $user['account_expired']
			|| $app !== $applicationId || $created < time() - self::CLAIM_DAYS * 86400) {
			self::dropClaim($uid);
			return ['status' => self::STATUS_EXPIRED];
		}

		if ($user['blocked'] || !$user['verified']) {
			return ['status' => self::STATUS_APPROVAL_PENDING];
		}

		self::dropClaim($uid);
		$token = self::tokenForApplication($applicationId, $uid);
		return $token ? ['status' => self::STATUS_CONFIRMED, 'token' => $token] : ['status' => self::STATUS_EXPIRED];
	}

	private static function dropClaim(int $uid): void
	{
		foreach (['registration_claim', 'registration_claim_app', 'registration_claim_created'] as $key) {
			DI::pConfig()->delete($uid, 'larpnet', $key);
		}
	}

	/**
	 * Confirms by the emailed link.
	 *
	 * @return array{status: string, uid?: int}
	 */
	public static function confirmByToken(string $token): array
	{
		self::purgeExpired();
		if (!preg_match('/^[0-9a-f]{64}$/', $token)) {
			return ['status' => self::STATUS_INVALID];
		}

		$row = DBA::selectFirst('larpnet-registration', [], ['token-hash' => hash('sha256', $token)]);
		if (!DBA::isResult($row)) {
			return ['status' => self::STATUS_INVALID];
		}

		return self::complete($row);
	}

	/**
	 * Confirms by the emailed code. After MAX_ATTEMPTS wrong codes the code stops working
	 * (a resend issues a new one), so the 10^6 code space can't be walked.
	 *
	 * @return array{status: string, uid?: int, remaining?: int, application-id?: int|null}
	 */
	public static function confirmByCode(string $publicId, string $code): array
	{
		self::purgeExpired();
		$row = self::getByPublicId($publicId);
		if (!$row) {
			return ['status' => self::STATUS_EXPIRED];
		}

		if ($row['attempts'] >= self::MAX_ATTEMPTS) {
			return ['status' => self::STATUS_TOO_MANY];
		}

		$code = preg_replace('/\D/', '', $code);
		if (!hash_equals($row['code-hash'], self::codeHash($publicId, $code))) {
			DBA::update('larpnet-registration', ['attempts' => $row['attempts'] + 1], ['uid' => $row['uid']]);
			$remaining = self::MAX_ATTEMPTS - $row['attempts'] - 1;
			return ['status' => $remaining > 0 ? self::STATUS_INVALID : self::STATUS_TOO_MANY, 'remaining' => $remaining];
		}

		return self::complete($row);
	}

	/**
	 * Sends a new email with a new link and code (the old ones stop working).
	 *
	 * @return array{status: string}
	 */
	public static function resend(string $publicId): array
	{
		self::purgeExpired();
		$row = self::getByPublicId($publicId);
		if (!$row) {
			return ['status' => self::STATUS_EXPIRED];
		}

		if ($row['sends'] >= self::MAX_SENDS) {
			return ['status' => self::STATUS_TOO_MANY];
		}

		if (strtotime($row['last-sent'] . ' UTC') > time() - self::RESEND_SECONDS) {
			return ['status' => self::STATUS_TOO_SOON];
		}

		$user = User::getById($row['uid']);
		if (!$user) {
			return ['status' => self::STATUS_EXPIRED];
		}

		$token = Strings::getRandomHex(64);
		$code  = self::newCode();
		DBA::update('larpnet-registration', [
			'token-hash' => hash('sha256', $token),
			'code-hash'  => self::codeHash($publicId, $code),
			'attempts'   => 0,
			'sends'      => $row['sends'] + 1,
			'last-sent'  => DateTimeFormat::utcNow(),
		], ['uid' => $row['uid']]);

		self::sendEmail($user, $token, $code, $row['language']);

		return ['status' => self::STATUS_SENT];
	}

	/** An account still waiting for its email confirmation. */
	public const ACCOUNT_UNCONFIRMED = 'unconfirmed';
	/** Confirmed, waiting for an admin (a `register` approval entry). */
	public const ACCOUNT_AWAITING_APPROVAL = 'awaiting_approval';

	/**
	 * Why a login or password reset for $login (email or username) can't go ahead, when the
	 * account exists but isn't active yet: ACCOUNT_UNCONFIRMED, ACCOUNT_AWAITING_APPROVAL, or
	 * null (no such account, or nothing larpnet-specific to say). Lets the login and password
	 * reset pages explain the state instead of a bare "Login failed" / "No valid account found".
	 *
	 * @return array{state: string, uid: int}|null
	 */
	public static function pendingAccount(string $login): ?array
	{
		$login = trim($login);
		if ($login === '') {
			return null;
		}
		self::purgeExpired();
		$user = DBA::selectFirst('user', ['uid'], [
			"(`email` = ? OR `nickname` = ?) AND NOT `verified` AND NOT `account_removed` AND NOT `account_expired`",
			$login, $login,
		]);
		if (!DBA::isResult($user)) {
			return null;
		}
		$uid = (int) $user['uid'];
		if (DBA::exists('larpnet-registration', ['uid' => $uid])) {
			return ['state' => self::ACCOUNT_UNCONFIRMED, 'uid' => $uid];
		}
		if (DBA::exists('register', ['uid' => $uid])) {
			return ['state' => self::ACCOUNT_AWAITING_APPROVAL, 'uid' => $uid];
		}
		return null;
	}

	/**
	 * resend() for the unconfirmed account $uid, for the password reset page: the person may
	 * not have the browser session the registration started in (or never saw it).
	 *
	 * @return array{status: string}
	 */
	public static function resendForUid(int $uid): array
	{
		$row = DBA::selectFirst('larpnet-registration', ['public-id'], ['uid' => $uid]);
		return DBA::isResult($row) ? self::resend((string) $row['public-id']) : ['status' => self::STATUS_EXPIRED];
	}

	public static function getByPublicId(string $publicId): ?array
	{
		if (!preg_match('/^[0-9a-f]{32}$/', $publicId)) {
			return null;
		}
		$row = DBA::selectFirst('larpnet-registration', [], ['public-id' => $publicId]);
		return DBA::isResult($row) ? $row : null;
	}

	/**
	 * Mints the OAuth token a native app gets when its registration is confirmed straight
	 * away (no approval), so the person is logged in without a second password entry.
	 */
	public static function tokenForApplication(int $applicationId, int $uid): ?array
	{
		$application = DBA::selectFirst('application', [], ['id' => $applicationId]);
		if (!DBA::isResult($application)) {
			return null;
		}

		$token = OAuth::createTokenForUser($application, $uid, (string) $application['scopes']);
		return $token ?: null;
	}

	/**
	 * Deletes accounts whose confirmation window passed, the same way User::deny() drops a
	 * rejected approval (no `userd` row: the nickname is free again). Cheap enough to run on
	 * every registration request, so no cron job is needed.
	 */
	public static function purgeExpired(): void
	{
		$expired = DBA::select('larpnet-registration', ['uid'], ["`expires` < ?", DateTimeFormat::utcNow()]);
		while ($row = DBA::fetch($expired)) {
			$user = DBA::selectFirst('user', ['uid', 'verified'], ['uid' => $row['uid']]);
			// Never touch an account that got activated some other way (an admin, say).
			if (DBA::isResult($user) && !$user['verified']) {
				DI::logger()->info('larpnet registration: deleting unconfirmed account', ['uid' => $row['uid']]);
				Photo::delete(['uid' => $row['uid']]);
				DBA::delete('user', ['uid' => $row['uid']]);
			}
			DBA::delete('larpnet-registration', ['uid' => $row['uid']]);
		}
		DBA::close($expired);

		DBA::delete('larpnet-registration-ip', ["`created` < ?", DateTimeFormat::utc('now - ' . self::IP_HISTORY_DAYS . ' days')]);
	}

	/**
	 * IPv4 as is, IPv6 by its /64 (one household or one VPS usually gets a whole /64).
	 * Keyed HMAC, so the table holds no raw addresses.
	 */
	public static function ipHash(string $ip): string
	{
		$packed = @inet_pton($ip);
		if ($packed !== false && strlen($packed) === 16) {
			$ip = bin2hex(substr($packed, 0, 8)) . '::/64';
		}
		return hash_hmac('sha256', $ip, self::secret());
	}

	public static function recordAttempt(string $ip): void
	{
		DBA::insert('larpnet-registration-ip', ['ip-hash' => self::ipHash($ip), 'created' => DateTimeFormat::utcNow()]);
	}

	public static function recentAttempts(string $ip, int $hours = 24): int
	{
		return DBA::count('larpnet-registration-ip', ["`ip-hash` = ? AND `created` > ?", self::ipHash($ip), DateTimeFormat::utc('now - ' . $hours . ' hours')]);
	}

	/**
	 * Server-side secret for code and IP hashing, created on first use.
	 */
	public static function secret(): string
	{
		$secret = (string) DI::config()->get('larpnet', 'registration_secret', '');
		if ($secret === '') {
			$secret = bin2hex(random_bytes(32));
			DI::config()->set('larpnet', 'registration_secret', $secret);
		}
		return $secret;
	}

	/**
	 * @return array{status: string, uid?: int, application-id?: int|null}
	 */
	private static function complete(array $row, bool $emailConfirmed = true): array
	{
		$uid  = (int) $row['uid'];
		$user = User::getById($uid);
		DBA::delete('larpnet-registration', ['uid' => $uid]);
		if (!$user) {
			return ['status' => self::STATUS_EXPIRED];
		}

		$result = ['uid' => $uid, 'application-id' => $row['application-id'] ? (int) $row['application-id'] : null];

		if ($row['needs-approval']) {
			Register::createForApproval($uid, (string) $row['language'], (string) $row['note']);
			self::notifyAdmins($user, 'SYSTEM_REGISTER_REQUEST');
			self::sendPendingEmail($user, (string) $row['language'], $emailConfirmed);
			return $result + ['status' => self::STATUS_APPROVAL_PENDING];
		}

		DBA::update('user', ['verified' => true, 'blocked' => false], ['uid' => $uid]);

		$profile = DBA::selectFirst('profile', ['net-publish'], ['uid' => $uid]);
		if (DBA::isResult($profile) && $profile['net-publish'] && Search::getGlobalDirectory()) {
			Worker::add(Worker::PRIORITY_LOW, 'Directory', DI::baseUrl() . '/profile/' . $user['nickname']);
		}

		if (DI::config()->get('system', 'register_notification')) {
			self::notifyAdmins($user, 'SYSTEM_REGISTER_NEW');
		}

		return $result + ['status' => self::STATUS_CONFIRMED];
	}

	private static function newCode(): string
	{
		return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
	}

	private static function codeHash(string $publicId, string $code): string
	{
		return hash_hmac('sha256', $publicId . ':' . $code, self::secret());
	}

	private static function sendEmail(array $user, string $token, string $code, string $language): void
	{
		$l10n     = DI::l10n()->withLang($language ?: 'en');
		$sitename = (string) DI::config()->get('config', 'sitename');
		$link     = DI::baseUrl() . '/register/verify/' . $token;

		$preamble = $l10n->t('Hello %s, please confirm your email address to finish creating your account at %s.', $user['username'], $sitename);
		$body     = $l10n->t('Or, in the Larpnet app, enter this code: %s', '[b]' . substr($code, 0, 3) . ' ' . substr($code, 3) . '[/b]') . "\n\n"
			. $l10n->t('Your username: %s', '[b]' . $user['nickname'] . '[/b]') . "\n\n"
			. $l10n->t('The link and the code are valid for %d hours. If you did not create this account, ignore this message and it will be deleted.', self::TTL_HOURS) . "\n\n"
			. $l10n->t('If the button does not work, open this link:') . "\n" . $link;

		$email = DI::emailer()
			->newSystemMail()
			->withMessage($l10n->t('Confirm your email address for %s', $sitename), $preamble, $body)
			->withAction($link, $l10n->t('Confirm email address'))
			->forUser($user)
			->withRecipient($user['email'])
			->build();
		DI::emailer()->send($email);
	}

	private static function sendPendingEmail(array $user, string $language, bool $emailConfirmed): void
	{
		$l10n     = DI::l10n()->withLang($language ?: 'en');
		$sitename = (string) DI::config()->get('config', 'sitename');

		$body = $emailConfirmed
			? $l10n->t('Hello %s, thank you for confirming your email address. Your account at %s now waits for approval by an administrator. You will get an email when it is approved.', $user['username'], $sitename)
			: $l10n->t('Hello %s, thank you for registering. Your account at %s now waits for approval by an administrator. You will get an email when it is approved.', $user['username'], $sitename);

		$email = DI::emailer()
			->newSystemMail()
			->withMessage($l10n->t('Registration at %s', $sitename), $body)
			->forUser($user)
			->withRecipient($user['email'])
			->build();
		DI::emailer()->send($email);
	}

	private static function notifyAdmins(array $user, string $event): void
	{
		foreach (User::getAdminListForEmailing(['uid', 'language', 'email']) as $admin) {
			DI::notify()->createFromArray([
				'type'                      => Notification\Type::SYSTEM,
				'event'                     => $event,
				'uid'                       => $admin['uid'],
				'link'                      => DI::baseUrl() . '/moderation/users/',
				'source_name'               => $user['username'],
				'source_mail'               => $user['email'],
				'source_nick'               => $user['nickname'],
				'source_link'               => DI::baseUrl() . '/moderation/users/',
				'source_photo'              => User::getAvatarUrl($user, Proxy::SIZE_THUMB),
				'show_in_notification_page' => false,
			]);
		}
	}
}
