<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Settings;

use Friendica\App;
use Friendica\BaseModule;
use Friendica\Core\L10n;
use Friendica\Core\Renderer;
use Friendica\Core\Session\Capability\IHandleUserSessions;
use Friendica\Database\Database;
use Friendica\Model\LarpnetLinkedAccount;
use Friendica\Model\User;
use Friendica\Module\BaseSettings;
use Friendica\Module\Response;
use Friendica\Navigation\SystemMessages;
use Friendica\Network\HTTPException;
use Friendica\Util\Profiler;
use Friendica\Util\Proxy;
use Psr\Log\LoggerInterface;

/**
 * Account delegation settings module
 *
 * Larpnet: reworked around groups and pages (src/Model/LarpnetLinkedAccount.php).
 * - Logged in as a person: their groups and pages, each with "Co-admins" (switches to it and
 *   comes back here) and links to create a new one.
 * - Logged in as a group or page: its owner and co-admins (`manage` rows), with names and
 *   Add / Remove buttons. Changes are POST with a form token (upstream used plain GET links);
 *   a co-admin (sub-managed session) only sees the list.
 * - The "parent user" form is offered only to a person's account that has no groups or pages,
 *   and never in a co-admin's session: upstream let a co-admin "revoke" the parent without a
 *   password, cutting a passwordless group or page off from its owner.
 */
class Delegation extends BaseSettings
{
	public function __construct(private readonly Database $db, private readonly SystemMessages $systemMessages, IHandleUserSessions $session, App\Page $page, L10n $l10n, App\BaseURL $baseUrl, App\Arguments $args, LoggerInterface $logger, Profiler $profiler, Response $response, array $server, array $parameters = [])
	{
		parent::__construct($session, $page, $l10n, $baseUrl, $args, $logger, $profiler, $response, $server, $parameters);
	}

	protected function post(array $request = [])
	{
		if (!$this->session->isAuthenticated()) {
			return;
		}

		BaseModule::checkFormSecurityTokenRedirectOnError('settings/delegation', 'delegate');

		$uid = (int) $this->session->getLocalUserId();

		if (isset($request['coadmin_add']) || isset($request['coadmin_remove'])) {
			if ($this->session->getSubManagedUserId()) {
				$this->systemMessages->addNotice($this->t('Only the owner can change the co-admins.'));
			} elseif (!empty($request['coadmin_add'])) {
				if (LarpnetLinkedAccount::addCoAdmin($uid, (int) $request['coadmin_add'])) {
					$this->systemMessages->addInfo($this->t('Co-admin added.'));
				} else {
					$this->systemMessages->addNotice($this->t('This person can\'t be added.'));
				}
			} elseif (!empty($request['coadmin_remove'])) {
				LarpnetLinkedAccount::removeCoAdmin($uid, (int) $request['coadmin_remove']);
				$this->systemMessages->addInfo($this->t('Co-admin removed.'));
			}

			$this->baseUrl->redirect('settings/delegation');
		}

		if (!$this->canChooseParent($uid)) {
			throw new HTTPException\ForbiddenException($this->t('Permission denied.'));
		}

		$parent_uid      = $request['parent_user']     ?? null;
		$parent_password = $request['parent_password'] ?? '';

		if ($parent_uid) {
			try {
				// An integer value will trigger the direct user query on uid in User::getAuthenticationInfo
				$parent_uid = (int) $parent_uid;
				User::getIdFromPasswordAuthentication($parent_uid, $parent_password);
				$this->systemMessages->addInfo($this->t('Delegation successfully granted.'));
			} catch (\Exception) {
				$this->systemMessages->addNotice($this->t('Parent user not found, unavailable or password doesn\'t match.'));
				return;
			}
		} else {
			$this->systemMessages->addInfo($this->t('Delegation successfully revoked.'));
		}

		$this->db->update('user', ['parent-uid' => $parent_uid], ['uid' => $uid]);
	}

	/**
	 * Upstream's "parent user" form: only for a person's account without groups or pages of
	 * its own, and never for a co-admin.
	 */
	private function canChooseParent(int $uid): bool
	{
		if ($this->session->getSubManagedUserId()) {
			return false;
		}
		$user = User::getById($uid, ['parent-uid', 'account-type']);

		return $this->db->isResult($user)
			&& empty($user['parent-uid'])
			&& (int) $user['account-type'] === User::ACCOUNT_TYPE_PERSON
			&& !$this->db->exists('user', ['parent-uid' => $uid]);
	}

	protected function content(array $request = []): string
	{
		parent::content();

		if (!$this->session->isAuthenticated()) {
			throw new HTTPException\ForbiddenException($this->t('Permission denied.'));
		}

		// Old upstream GET links (settings/delegation/add/<uid>) no longer change anything.
		if (!empty($this->parameters['action'])) {
			$this->baseUrl->redirect('settings/delegation');
		}

		$uid       = (int) $this->session->getLocalUserId();
		$user      = User::getById($uid, ['uid', 'username', 'nickname', 'parent-uid', 'email', 'account-type']);
		$isPage    = (int) ($user['account-type'] ?? 0) !== User::ACCOUNT_TYPE_PERSON;
		$isCoAdmin = (bool) $this->session->getSubManagedUserId();

		$withAvatar = function (array $rows): array {
			foreach ($rows as &$row) {
				$row['thumb'] = User::getAvatarUrl($row, Proxy::SIZE_THUMB);
			}
			return $rows;
		};

		$owner = null;
		if ($isPage && !empty($user['parent-uid'])) {
			$owner = User::getById((int) $user['parent-uid'], ['uid', 'username', 'nickname']) ?: null;
			if ($owner) {
				$owner = $withAvatar([$owner])[0];
			}
		}

		$coAdmins   = $withAvatar(LarpnetLinkedAccount::coAdmins($uid));
		$candidates = ($isPage && !$isCoAdmin) ? $withAvatar(LarpnetLinkedAccount::coAdminCandidates($uid)) : [];

		// A person's own groups and pages, and the ones they co-admin.
		$accounts = [];
		if (!$isPage && empty($user['parent-uid'])) {
			foreach (LarpnetLinkedAccount::forUser($uid) as $account) {
				$account['thumb'] = User::getAvatarUrl($account, Proxy::SIZE_THUMB);
				$account['own']   = !$this->db->exists('manage', ['uid' => $uid, 'mid' => $account['uid']]);
				$account['kind']  = (int) $account['account-type'] === User::ACCOUNT_TYPE_COMMUNITY ? $this->t('Group') : $this->t('Page');
				$accounts[]       = $account;
			}
		}

		$parent_user     = null;
		$parent_password = null;
		if ($this->canChooseParent($uid)) {
			$parents      = [0 => $this->t('No parent user')];
			$parent_users = $this->db->selectToArray('user', ['uid', 'username', 'nickname'], ['email' => $user['email'], 'verified' => true, 'blocked' => false, 'parent-uid' => null]);
			foreach ($parent_users as $parent) {
				if ($parent['uid'] != $uid) {
					$parents[$parent['uid']] = sprintf('%s (%s)', $parent['username'], $parent['nickname']);
				}
			}

			$parent_user     = ['parent_user', $this->t('Parent User'), $user['parent-uid'], '', $parents];
			$parent_password = ['parent_password', $this->t('Parent Password:'), '', $this->t('Please enter the password of the parent account to legitimize your request.')];
		}

		$isGroup = (int) ($user['account-type'] ?? 0) === User::ACCOUNT_TYPE_COMMUNITY;

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('settings/delegation.tpl'), [
			'$l10n' => [
				// Upstream strings, still used by base templates (frio, vier)
				'account_header'   => $this->t('Additional Accounts'),
				'account_desc'     => $this->t('Register additional accounts that are automatically connected to your existing account so you can manage them from this account.'),
				'add_account'      => $this->t('Register an additional account'),
				'parent_header'    => $this->t('Parent User'),
				'parent_desc'      => $this->t('Parent users have total control about this account, including the account settings. Please double check whom you give this access.'),
				'submit'           => $this->t('Save Settings'),
				'header'           => $isPage ? $this->t('Co-admins') : $this->t('Groups and pages'),
				'delegates_header' => $this->t('Co-admins'),
				'desc'             => $this->t('Delegates are able to manage all aspects of this account/page except for basic account settings. Please do not delegate your personal account to anybody that you do not trust completely.'),
				'head_delegates'   => $this->t('Existing Page Delegates'),
				'head_potentials'  => $this->t('Potential Delegates'),
				'none'             => $this->t('No entries.'),
				// Larpnet
				'page_intro' => $isGroup
					? $this->t('Co-admins run this group with you: they switch to it from their own account, post as the group, accept members and change its profile. They can\'t change its co-admins or account settings, and can\'t delete it.')
					: $this->t('Co-admins run this page with you: they switch to it from their own account, post as the page and change its profile. They can\'t change its co-admins or account settings, and can\'t delete it.'),
				'owner'       => $this->t('Owner'),
				'owner_desc'  => $this->t('Created it and has full control.'),
				'no_coadmins' => $this->t('No co-admins yet.'),
				'remove'      => $this->t('Remove'),
				'add'         => $this->t('Add'),
				'add_header'  => $this->t('Add a co-admin'),
				'add_desc'    => $isGroup
					? $this->t('You can add Larpnet people who are members of this group. Someone missing? Ask them to join the group first.')
					: $this->t('You can add Larpnet people who follow this page. Someone missing? Ask them to follow the page first.'),
				'search'        => $this->t('Search by name'),
				'no_candidates' => $isGroup
					? $this->t('Nobody to add yet: no Larpnet people among the group\'s members.')
					: $this->t('Nobody to add yet: no Larpnet people among the page\'s followers.'),
				'coadmin_readonly' => $this->t('You are a co-admin here. Only the owner can change the co-admins.'),
				'accounts_intro'   => $this->t('Groups and pages you run. To give someone else access, open "Co-admins".'),
				'no_accounts'      => $this->t('You don\'t have any groups or pages yet.'),
				'coadmins_button'  => $this->t('Co-admins'),
				'switch'           => $this->t('Switch'),
				'coadmin_badge'    => $this->t('you are a co-admin'),
				'new_group'        => $this->t('New group'),
				'new_page'         => $this->t('New page'),
				'advanced'         => $this->t('Advanced: link to another account'),
			],

			'$form_security_token' => BaseModule::getFormSecurityToken('delegate'),
			'$parent_user'         => $parent_user,
			'$parent_password'     => $parent_password,
			'$is_child_user'       => !empty($user['parent-uid']),
			'$is_page'             => $isPage,
			'$is_coadmin'          => $isCoAdmin,
			'$owner'               => $owner,
			'$accounts'            => $accounts,
			'$delegates'           => $coAdmins,
			'$potentials'          => $candidates,
		]);
	}
}
