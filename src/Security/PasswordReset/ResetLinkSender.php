<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Friendica\Security\PasswordReset;

use Friendica\App\BaseURL;
use Friendica\Core\Config\Capability\IManageConfigValues;
use Friendica\Core\L10n;
use Friendica\Model\User;
use Friendica\Security\Throttle\AttemptLimiter;
use Friendica\Security\Throttle\ValueObject\Limit;
use Friendica\Util\Emailer;
use Friendica\Util\Strings;
use Psr\Log\LoggerInterface;

/**
 * Mails a password reset link to an account.
 */
final readonly class ResetLinkSender
{
	/** Minimum time between two reset mails to an account in seconds */
	public const ACCOUNT_REQUEST_INTERVAL = 900;

	public function __construct(
		private AttemptLimiter $limiter,
		private IManageConfigValues $config,
		private BaseURL $baseUrl,
		private L10n $l10n,
		private Emailer $emailer,
		private LoggerInterface $logger,
	) {}

	/**
	 * Sends the link unless the account doesn't exist or got one recently.
	 *
	 * @param string $login Email address or nickname
	 */
	public function send(string $login): void
	{
		$user = User::getForPasswordReset($login);
		if ($user === null) {
			return;
		}

		$accountLimit = new Limit('lostpass-account', 0, 0, self::ACCOUNT_REQUEST_INTERVAL);
		if (!$this->limiter->tryRequest($accountLimit, 'uid:' . $user['uid'])) {
			return;
		}

		$token = Strings::getRandomHex(32);
		if (!User::setPasswordResetToken($user['uid'], hash('sha256', $token))) {
			$this->logger->warning('Password reset token could not be stored', ['uid' => $user['uid']]);
			return;
		}

		$l10n     = $user['language'] ? $this->l10n->withLang($user['language']) : $this->l10n;
		$sitename = $this->config->get('config', 'sitename');

		// larpnet: a short text; the link is the email's button (view/templates/email/system/html.tpl)
		$link     = $this->baseUrl . '/lostpass/' . $token;
		$preamble = $l10n->t('Hello %1$s, we received a request to reset the password of your account at %2$s.', $user['username'], $sitename);
		$body     = $l10n->t('Your username: %s', '[b]' . $user['nickname'] . '[/b]') . "\n\n"
			. $l10n->t('The link is valid for one hour. If you did not ask for this, ignore this email: your password stays as it is.') . "\n\n"
			. $l10n->t('If the button does not work, open this link:') . "\n" . $link;

		// A failure must not change the response, as it would reveal the account
		try {
			$email = $this->emailer->newSystemMail()
				->withMessage($l10n->t('Password reset requested at %s', $sitename), $preamble, $body)
				->withAction($link, $l10n->t('Choose a new password'))
				->forUser($user)
				->withRecipient($user['email'])
				->build();

			$this->emailer->send($email);
		} catch (\Exception $e) {
			$this->logger->warning('Password reset mail could not be sent', ['uid' => $user['uid'], 'exception' => $e]);
		}
	}
}
