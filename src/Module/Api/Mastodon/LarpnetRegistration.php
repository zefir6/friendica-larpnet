<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Api\Mastodon;

use Friendica\Core\L10n;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\LarpnetRegistration as Registration;
use Friendica\Model\LarpnetRegistrationRisk;
use Friendica\Module\BaseApi;
use Friendica\Module\Register;
use Friendica\Security\LarpnetAttestation\Attestation;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Network;

/**
 * larpnet: account registration from the native apps.
 *
 *   POST /api/v1/larpnet/registration/challenge  -> {challenge, expires_in}
 *   POST /api/v1/accounts                        -> {status: confirmed, access_token, ...} | {status: approval_pending, claim}
 *   POST /api/v1/larpnet/registration/claim      -> {status: confirmed, access_token, ...} | {status: approval_pending} | 410
 *   POST /api/v1/larpnet/registration/confirm    -> (older app builds: the emailed code)
 *   POST /api/v1/larpnet/registration/resend     -> (older app builds)
 *
 * No email confirmation for app registrations: the platform proof stands in for it, and the
 * account is active (with a token for the app) or in the approval queue straight away.
 *
 * Every call carries the app's OAuth client_id + client_secret (from POST /api/v1/apps), like
 * /oauth/token does. Unlike Mastodon, POST /api/v1/accounts takes no app bearer token: Friendica's
 * app-level tokens can't make POST calls (BaseApi::checkScope() requires a user). The client
 * credentials are not the protection -- anyone can register an app -- the platform proof is
 * (Attestation: Play Integrity / App Attest), plus the same risk score as the web form.
 *
 * Errors are {"error": "<code>", "error_description": "<message for the person>"}.
 */
class LarpnetRegistration extends BaseApi
{
	protected function checkScope(): void
	{
		// No user yet: authenticated by client credentials in post() instead.
	}

	protected function post(array $request = [])
	{
		$request = $this->getRequest([
			'client_id'     => '',
			'client_secret' => '',
		], $request) + $request;

		$application = DBA::selectFirst('application', ['id', 'name'], [
			'client_id'     => (string) $request['client_id'],
			'client_secret' => (string) $request['client_secret'],
		]);
		if ($request['client_id'] === '' || !DBA::isResult($application)) {
			$this->error(401, 'invalid_client', $this->t('Invalid data or unknown client'));
		}

		match ($this->parameters['action'] ?? 'register') {
			'challenge' => $this->earlyJsonExit(['challenge' => Attestation::issueChallenge(), 'expires_in' => 600]),
			'register'  => $this->register($request, (int) $application['id']),
			'confirm'   => $this->confirm($request, (int) $application['id']),
			'resend'    => $this->resend($request),
			'claim'     => $this->claim($request, (int) $application['id']),
			default     => $this->error(404, 'not_found', $this->t('Not found')),
		};
	}

	private function register(array $request, int $applicationId): never
	{
		$policy = Register::getPolicy();
		if ($policy === Register::CLOSED) {
			$this->error(403, 'registration_closed', $this->t('Registration is currently closed on this node.'));
		}
		if (DI::config()->get('system', 'invitation_only')) {
			$this->error(403, 'invitation_only', $this->t('Membership on this site is by invitation only.'));
		}
		$maxDaily = (int) DI::config()->get('system', 'max_daily_registrations');
		if ($maxDaily && DBA::count('user', ['`register_date` > ?', DateTimeFormat::utc('now - 1 day')]) >= $maxDaily) {
			$this->error(429, 'daily_limit', $this->t('This site has exceeded the number of allowed daily account registrations. Please try again tomorrow.'));
		}

		$nickname    = strtolower(trim((string) ($request['username'] ?? '')));
		$email       = trim((string) ($request['email'] ?? ''));
		$password    = (string) ($request['password'] ?? '');
		$displayName = trim((string) ($request['display_name'] ?? '')) ?: $nickname;
		$reason      = trim((string) ($request['reason'] ?? ''));
		if ($nickname === '' || $email === '' || $password === '') {
			$this->error(422, 'missing_fields', $this->t('Please enter the required information.'));
		}
		if (!in_array((string) ($request['agreement'] ?? ''), ['1', 'true'], true)) {
			$this->error(422, 'agreement_required', $this->t('You have to accept the terms of use.'));
		}

		$ip       = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
		$platform = (string) ($request['platform'] ?? '');
		$proof    = Attestation::check($request);
		$extra    = [];
		if (!$proof['ok']) {
			$this->logger->notice('larpnet registration: app proof failed', ['reason' => $proof['reason'], 'platform' => $platform]);
			if (Attestation::unattestedPolicy() === 'reject') {
				Registration::recordAttempt($ip);
				$this->error(403, 'attestation_failed', $this->t('This app could not be verified on this device. Please create your account on the website instead.'));
			}
			$extra[] = [0, 'no app proof (' . $proof['reason'] . '), sent to approval'];
		} else {
			$extra[] = [$proof['points'], 'app check passed (' . ($platform ?: '?') . ')' . ($proof['signals'] ? ': ' . implode(', ', $proof['signals']) : '')];
		}

		$risk = LarpnetRegistrationRisk::assess([
			'username' => $displayName,
			'nickname' => $nickname,
			'email'    => $email,
			'note'     => $reason,
			'ip'       => $ip,
			'country'  => LarpnetRegistrationRisk::requestCountry(),
			'elapsed'  => null,
			'extra'    => $extra,
		]);

		if ($risk->reject) {
			Registration::recordAttempt($ip);
			$this->logger->notice('larpnet registration: refused by the automatic check', ['nickname' => $nickname, 'signals' => $risk->signals]);
			$this->error(403, 'registration_refused', $this->t('Your registration can not be processed.'));
		}

		$domainApproval = $policy === Register::OPEN && Network::getEmailDomainStatus($email) === Network::EMAIL_DOMAIN_APPROVAL;
		$needsApproval  = $policy === Register::APPROVE || $domainApproval || $risk->needsApproval || !$proof['ok'];

		$note = trim($reason . "\n\n" . $risk->summary() . "\n" . 'Registered in the ' . ($platform === 'ios' ? 'iOS' : ($platform === 'android' ? 'Android' : '')) . ' app.');

		$language = L10n::detectLanguage($_SERVER, $_GET, (string) DI::config()->get('system', 'language'));

		try {
			$result = Registration::createFromApp([
				'username'            => $displayName,
				'nickname'            => $nickname,
				'email'               => $email,
				'password1'           => $password,
				'confirm'             => $password,
				'profile_publish_reg' => in_array((string) ($request['discoverable'] ?? ''), ['1', 'true'], true),
			], $needsApproval, $note, $language, $applicationId);
		} catch (\Exception $e) {
			$this->error(422, 'invalid', $e->getMessage());
		}

		// Only created accounts and refusals count towards the per-IP limit, not form errors.
		Registration::recordAttempt($ip);
		$this->logger->info('larpnet registration: created from app', ['uid' => $result['uid'], 'approval' => $needsApproval, 'score' => $risk->score]);

		// `id`/`email`/`approval_required` only keep older app builds (Android 0.37, iOS 1.56,
		// which expected an emailed code) from failing to parse the answer.
		$response = ['status' => $result['status'], 'id' => '', 'email' => $email, 'approval_required' => $needsApproval];
		if (isset($result['claim'])) {
			// Trade it for the token at /registration/claim once an admin approved the account.
			$response['claim'] = $result['claim'];
		}
		$token = $result['status'] === Registration::STATUS_CONFIRMED
			? Registration::tokenForApplication($applicationId, $result['uid'])
			: null;
		if ($token) {
			$response += [
				'access_token' => $token['access_token'],
				'token_type'   => 'Bearer',
				'scope'        => $token['scopes'],
				'created_at'   => strtotime((string) $token['created_at']),
			];
		}
		$this->earlyJsonExit($response);
	}

	private function confirm(array $request, int $applicationId): never
	{
		$result = Registration::confirmByCode((string) ($request['id'] ?? ''), (string) ($request['code'] ?? ''));

		switch ($result['status']) {
			case Registration::STATUS_CONFIRMED:
				$token = ($result['application-id'] ?? null) === $applicationId
					? Registration::tokenForApplication($applicationId, $result['uid'])
					: null;
				if (!$token) {
					$this->earlyJsonExit(['status' => Registration::STATUS_CONFIRMED]);
				}
				$this->earlyJsonExit([
					'status'       => Registration::STATUS_CONFIRMED,
					'access_token' => $token['access_token'],
					'token_type'   => 'Bearer',
					'scope'        => $token['scopes'],
					'created_at'   => strtotime((string) $token['created_at']),
				]);
				// no break
			case Registration::STATUS_APPROVAL_PENDING:
				$this->earlyJsonExit(['status' => Registration::STATUS_APPROVAL_PENDING]);
				// no break
			case Registration::STATUS_INVALID:
				$this->earlyJsonError(422, [
					'error'             => 'invalid_code',
					'error_description' => $this->t('Wrong code. Attempts left: %d', $result['remaining'] ?? 0),
					'remaining'         => $result['remaining'] ?? 0,
				]);
				// no break
			case Registration::STATUS_TOO_MANY:
				$this->error(429, 'too_many_attempts', $this->t('Too many wrong codes. Ask for a new email.'));
				// no break
			default:
				$this->error(410, 'expired', $this->t('This registration has expired. Please register again.'));
		}
	}

	private function claim(array $request, int $applicationId): never
	{
		$result = Registration::claim((string) ($request['claim'] ?? ''), $applicationId);

		match ($result['status']) {
			Registration::STATUS_CONFIRMED => $this->earlyJsonExit([
				'status'       => Registration::STATUS_CONFIRMED,
				'access_token' => $result['token']['access_token'],
				'token_type'   => 'Bearer',
				'scope'        => $result['token']['scopes'],
				'created_at'   => strtotime((string) $result['token']['created_at']),
			]),
			Registration::STATUS_APPROVAL_PENDING => $this->earlyJsonExit(['status' => Registration::STATUS_APPROVAL_PENDING]),
			default                               => $this->error(410, 'expired', $this->t('This registration has expired. Please register again.')),
		};
	}

	private function resend(array $request): never
	{
		$result = Registration::resend((string) ($request['id'] ?? ''));

		match ($result['status']) {
			Registration::STATUS_SENT     => $this->earlyJsonExit(['status' => Registration::STATUS_SENT]),
			Registration::STATUS_TOO_SOON => $this->error(429, 'too_soon', $this->t('Please wait a minute before asking for another email.')),
			Registration::STATUS_TOO_MANY => $this->error(429, 'too_many_emails', $this->t('No more emails can be sent for this registration.')),
			default                       => $this->error(410, 'expired', $this->t('This registration has expired. Please register again.')),
		};
	}

	private function error(int $status, string $code, string $message): never
	{
		$this->earlyJsonError($status, ['error' => $code, 'error_description' => $message]);
	}
}
