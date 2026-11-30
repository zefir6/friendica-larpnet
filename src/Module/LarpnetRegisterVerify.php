<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module;

use Friendica\BaseModule;
use Friendica\Core\Renderer;
use Friendica\DI;
use Friendica\Model\LarpnetRegistration as Registration;
use Friendica\Model\User;

/**
 * larpnet: email confirmation pages for the web registration (Model\LarpnetRegistration).
 *
 *   GET  /register/verify/<token>  the link from the email
 *   GET  /register/verify          "check your email", with a code field and a resend button
 *                                  for the registration started in this browser session
 *   POST /register/verify          the code or the resend button
 */
class LarpnetRegisterVerify extends BaseModule
{
	public const SESSION_KEY = 'larpnet_registration_id';

	protected function post(array $request = [])
	{
		BaseModule::checkFormSecurityTokenRedirectOnError('/register/verify', 'register_verify');

		$publicId = (string) DI::session()->get(self::SESSION_KEY, '');

		if (!empty($request['resend'])) {
			$status = Registration::resend($publicId)['status'];
			match ($status) {
				Registration::STATUS_SENT     => DI::sysmsg()->addInfo($this->t('We sent you a new email. The previous link and code no longer work.')),
				Registration::STATUS_TOO_SOON => DI::sysmsg()->addNotice($this->t('Please wait a minute before asking for another email.')),
				Registration::STATUS_TOO_MANY => DI::sysmsg()->addNotice($this->t('No more emails can be sent for this registration.')),
				default                       => DI::sysmsg()->addNotice($this->t('This registration has expired. Please register again.')),
			};
			DI::baseUrl()->redirect('register/verify');
		}

		$result = Registration::confirmByCode($publicId, (string) ($request['code'] ?? ''));
		if ($result['status'] === Registration::STATUS_INVALID) {
			DI::sysmsg()->addNotice($this->t('Wrong code. Attempts left: %d', $result['remaining'] ?? 0));
			DI::baseUrl()->redirect('register/verify');
		}

		$this->finish($result['status']);
	}

	protected function content(array $request = []): string
	{
		$token = (string) ($this->parameters['token'] ?? '');
		if ($token !== '') {
			$this->finish(Registration::confirmByToken($token)['status']);
		}

		$publicId = (string) DI::session()->get(self::SESSION_KEY, '');
		$row      = $publicId !== '' ? Registration::getByPublicId($publicId) : null;
		$pending  = $row !== null;
		$user     = $pending ? User::getById((int) $row['uid'], ['email', 'nickname']) : null;

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('larpnet_register_verify.tpl'), [
			'$title' => $this->t('Confirm your email address'),
			// Larpnet: say plainly that the account exists and what happens next -- people
			// who missed this page re-registered or tried to log in before confirming.
			'$created' => $user ? $this->t('Your account %s was created, but it is not active yet.', '<strong>' . htmlspecialchars((string) $user['nickname']) . '</strong>') : '',
			'$message' => $user
				? $this->t('We sent an email with a link and a code to %s. It usually arrives within a few minutes. Open the link, or enter the code below: your account is activated after that, and you can log in with your username or email address.', '<strong>' . htmlspecialchars((string) $user['email']) . '</strong>')
				: $this->t('Open the link from the email we sent you to confirm your address.'),
			'$pending'             => $pending,
			'$code'                => ['code', $this->t('Code from the email'), '', '', '', 'autocomplete="one-time-code" inputmode="numeric"'],
			'$submit'              => $this->t('Confirm'),
			'$resend'              => $this->t('Send the email again'),
			'$spam'                => $this->t('No email? Check your spam folder. Unconfirmed accounts are deleted after %d hours.', Registration::TTL_HOURS),
			'$form_security_token' => BaseModule::getFormSecurityToken('register_verify'),
		]);
	}

	private function finish(string $status): never
	{
		switch ($status) {
			case Registration::STATUS_CONFIRMED:
				DI::session()->remove(self::SESSION_KEY);
				DI::sysmsg()->addInfo($this->t('Your email address is confirmed and your account is active. You can log in now with your username or email address. If you don\'t know the password, use "Forgot your password?".'));
				DI::baseUrl()->redirect('login');
				// no break
			case Registration::STATUS_APPROVAL_PENDING:
				DI::session()->remove(self::SESSION_KEY);
				DI::sysmsg()->addInfo($this->t('Your email address is confirmed. Your account now waits for approval by an administrator; you will get an email when it is approved.'));
				DI::baseUrl()->redirect();
				// no break
			case Registration::STATUS_TOO_MANY:
				DI::sysmsg()->addNotice($this->t('Too many wrong codes. Ask for a new email.'));
				DI::baseUrl()->redirect('register/verify');
				// no break
			case Registration::STATUS_INVALID:
				DI::sysmsg()->addNotice($this->t('This confirmation link is not valid. It may have been replaced by a newer email, or the account is already confirmed.'));
				DI::baseUrl()->redirect('register/verify');
				// no break
			default:
				DI::session()->remove(self::SESSION_KEY);
				DI::sysmsg()->addNotice($this->t('This registration has expired. Please register again.'));
				DI::baseUrl()->redirect('register');
		}
	}
}
