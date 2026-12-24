<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Settings;

use Friendica\BaseModule;
use Friendica\Core\Renderer;
use Friendica\DI;
use Friendica\Model\LarpnetLinkedAccount;
use Friendica\Model\LarpnetSso as Sso;
use Friendica\Module\BaseSettings;
use Friendica\Util\DateTimeFormat;

/**
 * larpnet: Settings > Google and Apple -- connect / disconnect the accounts to sign in with
 * (Module\LarpnetSso). Personal accounts only: groups and pages are reached through their owner.
 */
class LarpnetSso extends BaseSettings
{
	protected function post(array $request = [])
	{
		$uid = (int) $this->session->getLocalUserId();
		if (!$uid) {
			return;
		}

		BaseModule::checkFormSecurityTokenRedirectOnError('settings/sso', 'larpnet_sso_settings');

		$provider = (string) ($request['disconnect'] ?? '');
		if (Sso::isProvider($provider) && !$this->session->getSubManagedUserId()) {
			Sso::unlink($uid, $provider);
			DI::sysmsg()->addInfo($this->t('%s account disconnected.', Sso::name($provider)));
		}

		$this->baseUrl->redirect('settings/sso');
	}

	protected function content(array $request = []): string
	{
		parent::content();

		$uid    = (int) $this->session->getLocalUserId();
		$linked = Sso::forUser($uid);

		$providers = [];
		foreach ([Sso::GOOGLE, Sso::APPLE] as $provider) {
			if (!Sso::isEnabled($provider) && !isset($linked[$provider])) {
				continue;
			}
			$providers[] = [
				'provider' => $provider,
				'name'     => Sso::name($provider),
				'email'    => $linked[$provider]['email'] ?? '',
				'status'   => isset($linked[$provider])
					? $this->t('Connected: %s (since %s)', $linked[$provider]['email'], DateTimeFormat::local($linked[$provider]['created'], 'Y-m-d'))
					: '',
				'linked'   => isset($linked[$provider]),
				'enabled'  => Sso::isEnabled($provider),
				'connect'  => $this->t('Connect %s', Sso::name($provider)),
			];
		}

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('settings/larpnet_sso.tpl'), [
			'$title'      => $this->t('Google and Apple'),
			'$intro'      => $this->t('Sign in to Larpnet, also in the phone apps, with your Google or Apple account instead of the password. Your Larpnet password keeps working.'),
			'$providers'  => $providers,
			'$allowed'    => !LarpnetLinkedAccount::isGroupOrPage($uid) && !$this->session->getSubManagedUserId(),
			'$notallowed' => $this->t('Groups and pages are reached through the account of their owner.'),
			'$none'       => \Friendica\Model\LarpnetSso::isSwitchedOn()
				? $this->t('Sign-in with Google or Apple is not set up on this server.')
				: $this->t('Sign-in with Google or Apple is switched off on this server.'),
			'$disconnect' => $this->t('Disconnect'),
			'$form_security_token' => self::getFormSecurityToken('larpnet_sso_settings'),
		]);
	}
}
