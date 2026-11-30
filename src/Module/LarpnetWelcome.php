<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module;

use Friendica\BaseModule;
use Friendica\Core\Renderer;
use Friendica\DI;
use Friendica\Model\User;
use Friendica\Network\HTTPException;

/**
 * larpnet: the first stop after a new account's first login (Security\Authentication sends
 * it here instead of straight to the profile photo upload). The signup form only asks for
 * email, username and password, so the display name is set here: it starts out equal to
 * the username. Saving (or skipping) goes on to the profile photo upload, which itself can
 * be skipped.
 */
class LarpnetWelcome extends BaseModule
{
	private const NEXT = 'settings/profile/photo/new';

	protected function post(array $request = [])
	{
		$uid = DI::userSession()->getLocalUserId();
		if (!$uid) {
			throw new HTTPException\ForbiddenException();
		}
		BaseModule::checkFormSecurityTokenRedirectOnError('/welcome', 'larpnet_welcome');

		$name = trim(strip_tags((string) ($request['username'] ?? '')));
		if ($name === '') {
			DI::sysmsg()->addNotice($this->t('Display Name is required.'));
			DI::baseUrl()->redirect('welcome');
		}
		if (mb_strlen($name) > 255) {
			$name = mb_substr($name, 0, 255);
		}

		User::update(['username' => $name], $uid);
		DI::baseUrl()->redirect(self::NEXT);
	}

	protected function content(array $request = []): string
	{
		$uid = DI::userSession()->getLocalUserId();
		if (!$uid) {
			DI::baseUrl()->redirect('login');
		}
		$user = User::getById($uid, ['username', 'nickname']);

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('larpnet_welcome.tpl'), [
			'$title'               => $this->t('Welcome to Larpnet!'),
			'$intro'               => $this->t('Your account is ready. One more thing: how should others see you?'),
			'$login'               => $this->t('You log in with your username %s (or your email address).', '<strong>' . htmlspecialchars((string) $user['nickname']) . '</strong>'),
			'$username'            => ['username', $this->t('Display name'), (string) $user['username'], $this->t('Your name or nickname, shown next to your posts. You can change it later in your profile settings.'), $this->t('Required'), 'autofocus maxlength="255" autocomplete="name"'],
			'$submit'              => $this->t('Next'),
			'$skip'                => $this->t('Skip'),
			'$next'                => self::NEXT,
			'$form_security_token' => BaseModule::getFormSecurityToken('larpnet_welcome'),
		]);
	}
}
