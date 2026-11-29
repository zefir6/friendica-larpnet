<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module;

use Friendica\App\Arguments;
use Friendica\App\BaseURL;
use Friendica\BaseModule;
use Friendica\Content\Text\BBCode;
use Friendica\Core\Config\Capability\IManageConfigValues;
use Friendica\Core\L10n;
use Friendica\Core\Renderer;
use Friendica\Core\Session\Capability\IHandleUserSessions;
use Friendica\Core\Worker;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Event\ArrayFilterEvent;
use Friendica\Model;
use Friendica\Model\User;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\LarpnetTurnstile;
use Friendica\Util\Network;
use Friendica\Util\Profiler;
use Friendica\Util\Strings;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

/**
 * @author Hypolite Petovan <hypolite@mrpetovan.com>
 */
class Register extends BaseModule
{
	public const CLOSED  = 0;
	public const APPROVE = 1;
	public const OPEN    = 2;

	/** @var Tos */
	protected $tos;

	public function __construct(
		private readonly IHandleUserSessions $session,
		private readonly EventDispatcherInterface $eventDispatcher,
		L10n $l10n,
		BaseURL $baseUrl,
		Arguments $args,
		LoggerInterface $logger,
		Profiler $profiler,
		Response $response,
		IManageConfigValues $config,
		array $server,
		array $parameters = [],
	) {
		parent::__construct($l10n, $baseUrl, $args, $logger, $profiler, $response, $server, $parameters);

		$this->tos = new Tos($l10n, $baseUrl, $args, $logger, $profiler, $response, $config, $server, $parameters);
	}

	/**
	 * Module GET method to display any content
	 *
	 * Extend this method if the module is supposed to return any display
	 * through a GET request. It can be an HTML page through templating or a
	 * XML feed or a JSON output.
	 *
	 * @return string
	 */
	protected function content(array $request = []): string
	{
		// logged in users can register others (people/pages/groups)
		// even with closed registrations, unless specifically prohibited by site policy.
		// 'block_extended_register' blocks all registrations, period.
		$block = DI::config()->get('system', 'block_extended_register');

		if (DI::userSession()->getLocalUserId() && $block) {
			DI::sysmsg()->addNotice(DI::l10n()->t('Permission denied.'));
			return '';
		}

		if (DI::userSession()->getLocalUserId()) {
			$user = DBA::selectFirst('user', ['parent-uid'], ['uid' => DI::userSession()->getLocalUserId()]);
			if (!empty($user['parent-uid'])) {
				DI::sysmsg()->addNotice(DI::l10n()->t('Only parent users can create additional accounts.'));
				return '';
			}
		}

		if (!DI::userSession()->getLocalUserId() && self::getPolicy() === self::CLOSED) {
			$tpl = Renderer::getMarkupTemplate('register_closed.tpl');
			return Renderer::replaceMacros($tpl, [
				'$title'       => DI::l10n()->t('Registration Closed'),
				'$message'     => DI::l10n()->t('Registration is currently closed on this node.'),
				'$explanation' => DI::l10n()->t('The administrators have decided to limit new registrations. This could be temporary or permanent.'),
				'$find_server' => BBCode::convertForUriId(User::getSystemUriId(), DI::l10n()->t('You can find other open Friendica servers at %s where you can register.', '[url=https://dir.friendica.social/servers]dir.friendica.social/servers[/url]')),
			]);
		}

		$max_dailies = intval(DI::config()->get('system', 'max_daily_registrations'));
		if ($max_dailies) {
			$count = DBA::count('user', ['`register_date` > UTC_TIMESTAMP - INTERVAL 1 day']);
			if ($count >= $max_dailies) {
				$this->logger->notice('max daily registrations exceeded.');
				DI::sysmsg()->addNotice(DI::l10n()->t('This site has exceeded the number of allowed daily account registrations. Please try again tomorrow.'));
				return '';
			}
		}

		// Larpnet: a logged-in person creating a group or page gets a short form of its own
		// instead of the signup form (which also lost upstream's account-type field).
		if (DI::userSession()->getLocalUserId() && isset(self::LARPNET_LINKED_TYPES[$_GET['type'] ?? ''])) {
			return $this->larpnetLinkedAccountForm($_GET['type']);
		}

		$username   = $_REQUEST['username']   ?? '';
		$email      = $_REQUEST['email']      ?? '';
		$openid_url = $_REQUEST['openid_url'] ?? '';
		$nickname   = $_REQUEST['nickname']   ?? '';
		$photo      = $_REQUEST['photo']      ?? '';
		$invite_id  = $_REQUEST['invite_id']  ?? '';

		$which_types = $_GET['type'] ?? '';

		if (DI::userSession()->getLocalUserId() || DI::config()->get('system', 'no_openid')) {
			$fillwith = '';
			$fillext  = '';
			$oidlabel = '';
		} else {
			$fillwith = DI::l10n()->t('You may (optionally) fill in this form via OpenID by supplying your OpenID and clicking "Register".');
			$fillext  = DI::l10n()->t('If you are not familiar with OpenID, please leave that field blank and fill in the rest of the items.');
			$oidlabel = DI::l10n()->t('Your OpenID (optional): ');
		}

		if (DI::config()->get('system', 'publish_all')) {
			$profile_publish = '<input type="hidden" name="profile_publish_reg" value="1" />';
		} else {
			$publish_tpl     = Renderer::getMarkupTemplate('profile/publish.tpl');
			$profile_publish = Renderer::replaceMacros($publish_tpl, [
				'$instance'     => 'reg',
				'$pubdesc'      => DI::l10n()->t('Include your profile in member directory?'),
				'$yes_selected' => '',
				'$no_selected'  => ' checked="checked"',
				'$str_yes'      => DI::l10n()->t('Yes'),
				'$str_no'       => DI::l10n()->t('No'),
			]);
		}

		$regbutton_label = DI::l10n()->t('Create Account');

		/* ACCOUNT TYPE SELECT */
		$acct_list = [	// value => label
			User::PERSONAL => DI::l10n()->t('Personal (standard account)'),
			User::SOAPBOX  => DI::l10n()->t('Soap-Box (auto-approve Follow requests)'),
			User::LOVEALL  => DI::l10n()->t('Love-All (auto-approve Friend requests)'),
			User::ORGPAGE  => DI::l10n()->t('Organization Page'),
			User::NEWSPAGE => DI::l10n()->t('News Page'),
			User::PUBGROUP => DI::l10n()->t('Public Group'),
			User::RESGROUP => DI::l10n()->t('Restricted Group'),
			User::PRIGROUP => DI::l10n()->t('Private Group'),
		];
		$selected = '';
		/* get any URL params */
		$which_types = $_GET['type'] ?? '';
		/* tailor options based on type param */
		if (!empty($which_types)) {
			if ($which_types == User::PUBGROUP || $which_types == User::RESGROUP || $which_types == User::PRIGROUP) {
				$acct_list = [
					User::PUBGROUP => DI::l10n()->t('Public Group'),
					User::RESGROUP => DI::l10n()->t('Restricted Group'),
					User::PRIGROUP => DI::l10n()->t('Private Group'),
				];
				$regbutton_label = DI::l10n()->t('Create Group');
			}
			if ($which_types == User::ORGPAGE || $which_types == User::NEWSPAGE) {
				$acct_list = [
					User::ORGPAGE  => DI::l10n()->t('Organization Page'),
					User::NEWSPAGE => DI::l10n()->t('News Page'),
				];
				$regbutton_label = DI::l10n()->t('Create Page');
			}
			if ($which_types == User::PERSONAL || $which_types == User::SOAPBOX || $which_types == User::LOVEALL) {
				$acct_list = [
					User::PERSONAL => DI::l10n()->t('Personal (standard account)'),
					User::SOAPBOX  => DI::l10n()->t('Personal Soap-Box (auto-approve Follow requests)'),
					User::LOVEALL  => DI::l10n()->t('Personal Love-All (auto-approve Friend requests)'),
				];
			}
			/* select the option (if it is not valid it just won't select anything) */
			$selected = $which_types;
		}
		/* build Select array */
		$acct_type = [
			'register_type', // id
			DI::l10n()->t('Account type:'), //label
			$selected,
			DI::l10n()->t('You can change the account type later.') . ' <a href="' . DI::baseUrl() . '/help/user/accounts-groups-pages" target="_blank">' . DI::l10n()->t('(Account type help)') . '</a>',
			$acct_list,
		];

		// Larpnet: always ask (upstream only asks on a fresh install and emails a generated
		// password otherwise); the email now carries a confirmation link instead.
		$ask_password = true;

		// Retrieve system messages to display on the registration page
		$notices = DI::sysmsg()->flushNotices();

		$tpl = Renderer::getMarkupTemplate('register.tpl');

		$hook_data = [
			'template' => $tpl,
		];

		$hook_data = $this->eventDispatcher->dispatch(
			new ArrayFilterEvent(ArrayFilterEvent::ACCOUNT_REGISTER_FORM, $hook_data),
		)->getArray();

		$tpl = $hook_data['template'] ?? $tpl;

		// Larpnet: with open registration, addresses outside the allowed email domains can
		// still need approval (see post()), so offer the note to the admin as optional.
		$domainApproval = self::getPolicy() === self::OPEN && Network::isEmailDomainApprovalActive();
		$permonlybox    = $domainApproval
			? ['permonlybox', DI::l10n()->t('Note for the admin'), '', DI::l10n()->t('An admin approves registrations from email domains outside the approved list. Tell them why you want to join.'), '']
			: ['permonlybox', DI::l10n()->t('Note for the admin'), '', DI::l10n()->t('Leave a message for the admin, why you want to join this node'), DI::l10n()->t('Required')];

		$o = Renderer::replaceMacros($tpl, [
			'$notices'               => $notices,
			'$invitations'           => DI::config()->get('system', 'invitation_only'),
			'$permonly'              => self::getPolicy() === self::APPROVE || $domainApproval,
			'$permonlybox'           => $permonlybox,
			'$invite_desc'           => DI::l10n()->t('Membership on this site is by invitation only.'),
			'$invite_label'          => DI::l10n()->t('Your invitation code: '),
			'$invite_id'             => $invite_id,
			'$regtitle'              => DI::l10n()->t('Create an account'),
			'$registertext'          => BBCode::convertForUriId(User::getSystemUriId(), DI::config()->get('config', 'register_text', '')),
			'$fillwith'              => $fillwith,
			'$fillext'               => $fillext,
			'$oidlabel'              => $oidlabel,
			'$openid'                => $openid_url,
			'$namelabel'             => DI::l10n()->t('Your Display Name (as you would like it to be displayed on this system):'),
			'$addrlabel'             => DI::l10n()->t('Your Email Address (initial information will be sent there, so this must be a valid address):'),
			'$addrlabel2'            => DI::l10n()->t('Please repeat your e-mail address:'),
			'$ask_password'          => $ask_password,
			'$password1'             => ['password1', DI::l10n()->t('New Password:'), '', '', DI::l10n()->t('Required'), 'autocomplete="new-password"'],
			'$password2'             => ['confirm', DI::l10n()->t('Confirm:'), '', '', DI::l10n()->t('Required'), 'autocomplete="new-password"'],
			'$nickdesc'              => DI::l10n()->t('Usernames must begin with a text character. Your handle on this site will then be "<strong>username@%s</strong>".', DI::baseUrl()->getHost()),
			'$nicklabel'             => DI::l10n()->t('Choose a username: '),
			'$photo'                 => $photo,
			'$publish'               => $profile_publish,
			'$regbutt'               => $regbutton_label,
			'$username'              => $username,
			'$email'                 => $email,
			'$nickname'              => $nickname,
			'$sitename'              => DI::baseUrl()->getHost(),
			// Larpnet: points new users at the phone apps (info.larpnet.pl's
			// "Na twoim smartfonie" section, with the store badges).
			'$appsh'                 => DI::l10n()->t('Larpnet on your phone'),
			'$appst'                 => DI::l10n()->t('Apps for iPhone and Android, and how to add Larpnet to your home screen:'),
			'$appsurl'               => 'https://info.larpnet.pl/#smartfon',
			'$turnstile_sitekey'     => LarpnetTurnstile::isEnabled() && !DI::userSession()->getLocalUserId() ? LarpnetTurnstile::siteKey() : '',
			'$importh'               => DI::l10n()->t('Import'),
			'$importt'               => DI::l10n()->t('Import your profile to this friendica instance'),
			'$showtoslink'           => DI::config()->get('system', 'tosdisplay'),
			'$tostext'               => DI::l10n()->t('Terms of Service'),
			'$showprivstatement'     => DI::config()->get('system', 'tosprivstatement'),
			'$privstatement'         => $this->tos->privacy_complete,
			'$form_security_token'   => BaseModule::getFormSecurityToken('register'),
			'$explicit_content'      => DI::config()->get('system', 'explicit_content', false),
			'$explicit_content_note' => DI::l10n()->t('Note: This node explicitly contains adult content'),
			'$additional'            => !empty(DI::userSession()->getLocalUserId()),
			'$parent_password'       => ['parent_password', DI::l10n()->t('Parent Password:'), '', DI::l10n()->t('Please enter the password of the parent account to legitimize your request.')],
			'$acct_type'             => $acct_type,

		]);

		return $o;
	}

	/**
	 * Module POST method to process submitted data
	 *
	 * Extend this method if the module is supposed to process POST requests.
	 * Doesn't display any content
	 */
	protected function post(array $request = [])
	{
		BaseModule::checkFormSecurityTokenRedirectOnError('/register', 'register');

		$eventData = $this->eventDispatcher->dispatch(
			new ArrayFilterEvent(ArrayFilterEvent::ACCOUNT_REGISTER_POST, ['post' => $_POST]),
		)->getArray();

		$post = $eventData['post'];

		// Larpnet: the short group / page form (larpnetLinkedAccountForm()).
		if (DI::userSession()->getLocalUserId() && !empty($post['larpnet_linked'])) {
			$this->larpnetCreateLinkedAccount($post);
		}

		$additional_account = false;
		$regdata            = ['type' => $post['register_type'], 'nickname' => $post['nickname'], 'username' => $post['username']];

		if (!DI::userSession()->getLocalUserId() && !empty($post['parent_password'])) {
			DI::sysmsg()->addNotice(DI::l10n()->t('Permission denied.'));
			return;
		} elseif (DI::userSession()->getLocalUserId() && !empty($post['parent_password'])) {
			try {
				Model\User::getIdFromPasswordAuthentication(DI::userSession()->getLocalUserId(), $post['parent_password']);
			} catch (\Exception) {
				DI::sysmsg()->addNotice(DI::l10n()->t("Password doesn't match."));
				DI::baseUrl()->redirect('register?' . http_build_query($regdata));
			}
			$additional_account = true;
		} elseif (DI::userSession()->getLocalUserId()) {
			DI::sysmsg()->addNotice(DI::l10n()->t('Please enter your password.'));
			DI::baseUrl()->redirect('register?' . http_build_query($regdata));
		}

		$max_dailies = intval(DI::config()->get('system', 'max_daily_registrations'));
		if ($max_dailies) {
			$count = DBA::count('user', ['`register_date` > UTC_TIMESTAMP - INTERVAL 1 day']);
			if ($count >= $max_dailies) {
				return;
			}
		}

		$policy = self::getPolicy();
		switch ($policy) {
			case self::OPEN:
				$blocked  = 0;
				$verified = 1;
				break;

			case self::APPROVE:
				$blocked  = 1;
				$verified = 0;
				break;

			case self::CLOSED:
			default:
				if (!$this->session->isSiteAdmin()) {
					DI::sysmsg()->addNotice(DI::l10n()->t('Permission denied.'));
					return;
				}
				$blocked  = 1;
				$verified = 0;
				break;
		}

		$netpublish = !empty($_POST['profile_publish_reg']);

		// Is there text in the tar pit?
		if (!empty($post['email'])) {
			$this->logger->info('Tar pit', $post);
			DI::sysmsg()->addNotice(DI::l10n()->t('You have entered too much information.'));

			DI::baseUrl()->redirect('register/');
		}

		if ($additional_account) {
			$user = DBA::selectFirst('user', ['email'], ['uid' => DI::userSession()->getLocalUserId()]);
			if (!DBA::isResult($user)) {
				DI::sysmsg()->addNotice(DI::l10n()->t('User not found.'));

				DI::baseUrl()->redirect('register');
			}

			$blocked  = 0;
			$verified = 1;

			$post['password1'] = $post['confirm'] = $post['parent_password'];
			$post['repeat']    = $post['email'] = $user['email'];
		} else {
			// Overwriting the "tar pit" field with the real one
			$post['email'] = $post['field1'];
		}

		if ($post['email'] != $post['repeat']) {
			$this->logger->info('Mail mismatch', $post);
			DI::sysmsg()->addNotice(DI::l10n()->t('Please enter the identical mail address in the second field.'));

			DI::baseUrl()->redirect('register?' . http_build_query($regdata));
		}

		//Check if nickname contains only US-ASCII and do not start with a digit
		if (!preg_match('/^[a-zA-Z][a-zA-Z0-9]*$/', (string) $post['nickname'])) {
			if (is_numeric(substr((string) $post['nickname'], 0, 1))) {
				DI::sysmsg()->addNotice(DI::l10n()->t("Username cannot start with a digit."));
			} else {
				DI::sysmsg()->addNotice(DI::l10n()->t("Usernames can only contain US-ASCII characters."));
			}

			DI::baseUrl()->redirect('register?' . http_build_query($regdata));
		}

		// Larpnet: an address outside the allowed email domains, with the approval option on
		// (Network::getEmailDomainStatus()), registers as if the policy were APPROVE.
		$domainApproval = !$additional_account && $policy === self::OPEN
			&& Network::getEmailDomainStatus((string) $post['email']) === Network::EMAIL_DOMAIN_APPROVAL;
		if ($domainApproval) {
			$policy   = self::APPROVE;
			$blocked  = 1;
			$verified = 0;
		}

		// Larpnet: new accounts (not additional ones) go through the anti-spam checks and email
		// confirmation instead of being created active (larpnetRegister() never returns). The
		// upstream OPEN/APPROVE handling that used to follow User::create() below is gone:
		// LarpnetRegistration covers both, after the email is confirmed.
		if (!$additional_account) {
			$this->larpnetRegister($post, $policy, $domainApproval, $regdata);
		}

		$post['blocked']  = $blocked;
		$post['verified'] = $verified;
		$post['language'] = L10n::detectLanguage($_SERVER, $_GET, DI::config()->get('system', 'language'));

		try {
			$result = Model\User::create($post);
		} catch (\Exception $e) {
			DI::sysmsg()->addNotice($e->getMessage());
			return;
		}

		$user = $result['user'];

		$base_url = (string) DI::baseUrl();

		if ($netpublish && $policy !== self::APPROVE) {
			$url = $base_url . '/profile/' . $user['nickname'];
			Worker::add(Worker::PRIORITY_LOW, 'Directory', $url);
		}

		// Larpnet: only additional accounts get here (see larpnetRegister() above).
		if (!empty($post['register_type'])) {
			switch ($post['register_type']) {
				case User::PERSONAL:
					$acct_type = User::ACCOUNT_TYPE_PERSON;
					$acct_flag = User::PAGE_FLAGS_NORMAL;
					break;
				case User::SOAPBOX:
					$acct_type = User::ACCOUNT_TYPE_PERSON;
					$acct_flag = User::PAGE_FLAGS_SOAPBOX;
					break;
				case User::LOVEALL:
					$acct_type = User::ACCOUNT_TYPE_PERSON;
					$acct_flag = User::PAGE_FLAGS_FREELOVE;
					break;
				case User::ORGPAGE:
					$acct_type = User::ACCOUNT_TYPE_ORGANISATION;
					$acct_flag = User::PAGE_FLAGS_NORMAL;
					break;
				case User::NEWSPAGE:
					$acct_type = User::ACCOUNT_TYPE_NEWS;
					$acct_flag = User::PAGE_FLAGS_NORMAL;
					break;
				case User::PUBGROUP:
					$acct_type = User::ACCOUNT_TYPE_COMMUNITY;
					$acct_flag = User::PAGE_FLAGS_COMMUNITY;
					break;
				case User::RESGROUP:
					$acct_type = User::ACCOUNT_TYPE_COMMUNITY;
					$acct_flag = User::PAGE_FLAGS_COMM_MAN;
					break;
				case User::PRIGROUP:
					$acct_type = User::ACCOUNT_TYPE_COMMUNITY;
					$acct_flag = User::PAGE_FLAGS_PRVGROUP;
					break;
				default:
					$acct_type = User::ACCOUNT_TYPE_PERSON;
					$acct_flag = User::PAGE_FLAGS_NORMAL;
			};
		} else {
			$acct_type = User::ACCOUNT_TYPE_PERSON;
			$acct_flag = User::PAGE_FLAGS_NORMAL;
		}

		DBA::update('user', ['parent-uid' => DI::userSession()->getLocalUserId(), 'account-type' => $acct_type, 'page-flags' => $acct_flag], ['uid' => $user['uid']]);
		DI::sysmsg()->addInfo(DI::l10n()->t('The additional account was created.'));
		DI::baseUrl()->redirect('delegation');
	}

	/**
	 * Larpnet: the account types the short "new group / new page" form offers, by
	 * register type => [page-flags, account-type, form].
	 */
	private const LARPNET_LINKED_TYPES = [
		User::PUBGROUP => [User::PAGE_FLAGS_COMMUNITY, User::ACCOUNT_TYPE_COMMUNITY, 'group'],
		User::RESGROUP => [User::PAGE_FLAGS_COMM_MAN, User::ACCOUNT_TYPE_COMMUNITY, 'group'],
		User::PRIGROUP => [User::PAGE_FLAGS_PRVGROUP, User::ACCOUNT_TYPE_COMMUNITY, 'group'],
		User::ORGPAGE  => [User::PAGE_FLAGS_NORMAL, User::ACCOUNT_TYPE_ORGANISATION, 'page'],
		User::NEWSPAGE => [User::PAGE_FLAGS_NORMAL, User::ACCOUNT_TYPE_NEWS, 'page'],
	];

	/**
	 * Larpnet: "Nowa grupa" / "Nowa strona" -- name, address and kind only. It becomes an
	 * account linked to the logged-in person (parent-uid), used by switching to it, with no
	 * password of its own.
	 */
	private function larpnetLinkedAccountForm(string $type): string
	{
		$l10n = DI::l10n();
		$host = DI::baseUrl()->getHost();
		$form = self::LARPNET_LINKED_TYPES[$type][2];

		if ($form === 'group') {
			$texts = [
				'title'   => $l10n->t('New group'),
				'intro'   => $l10n->t('A group has its own address on Larpnet. People follow it and its posts reach every member. You manage it from your own account.'),
				'name'    => $l10n->t('Group name'),
				'example' => $l10n->t('For example: Larpy we Wrocławiu'),
				'address' => $l10n->t('Group address'),
				'kind'    => $l10n->t('Who can join'),
				'submit'  => $l10n->t('Create group'),
			];
			$kinds = [
				[User::PUBGROUP, $l10n->t('Anyone'), $l10n->t('Anyone who follows the group becomes a member and can post.')],
				[User::RESGROUP, $l10n->t('People you accept'), $l10n->t('You accept each new member. Posts are public.')],
				[User::PRIGROUP, $l10n->t('Private'), $l10n->t('You accept each new member. Only members see the posts.')],
			];
		} else {
			$texts = [
				'title'   => $l10n->t('New page'),
				'intro'   => $l10n->t('A page has its own address on Larpnet, for a larp, a team or an organisation. People follow it, and you post as the page from your own account.'),
				'name'    => $l10n->t('Page name'),
				'example' => $l10n->t('For example: Stowarzyszenie Larpowe Dragonia'),
				'address' => $l10n->t('Page address'),
				'kind'    => $l10n->t('Kind of page'),
				'submit'  => $l10n->t('Create page'),
			];
			$kinds = [
				[User::ORGPAGE, $l10n->t('Organisation page'), $l10n->t('A profile for a larp, team or organisation. People follow it and can write to it.')],
				[User::NEWSPAGE, $l10n->t('Announcements'), $l10n->t('An announcements channel. People follow it and get its posts.')],
			];
		}

		foreach ($kinds as &$kind) {
			$kind[] = $kind[0] === $type;
		}

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('register_linked.tpl'), [
			'$notices'             => DI::sysmsg()->flushNotices(),
			'$form_security_token' => BaseModule::getFormSecurityToken('register'),
			'$title'               => $texts['title'],
			'$intro'               => $texts['intro'],
			'$name'                => ['username', $texts['name'], $_GET['username'] ?? '', $texts['example'], $l10n->t('Required'), 'autofocus maxlength="60"'],
			'$nickname'            => ['nickname', $texts['address'], $_GET['nickname'] ?? '', $l10n->t('Lowercase letters, digits and _. The address will be @name@%s', $host), $l10n->t('Required'), 'maxlength="60" autocapitalize="none" pattern="[a-zA-Z0-9_]+"'],
			'$kind_label'          => $texts['kind'],
			'$kinds'               => $kinds,
			'$submit'              => $texts['submit'],
		]);
	}

	/**
	 * Larpnet: creates the group or page from larpnetLinkedAccountForm(), with the parent's
	 * email and a random password nobody needs (it's reached through account switching).
	 */
	private function larpnetCreateLinkedAccount(array $post): never
	{
		// post() has checked the form token already.
		$parentUid = (int) DI::userSession()->getLocalUserId();
		$type      = (string) ($post['register_type'] ?? '');
		if (!isset(self::LARPNET_LINKED_TYPES[$type])) {
			DI::sysmsg()->addNotice(DI::l10n()->t('Please choose a type.'));
			DI::baseUrl()->redirect('register?' . http_build_query(['type' => User::PUBGROUP, 'username' => $post['username'] ?? '', 'nickname' => $post['nickname'] ?? '']));
		}
		[$pageFlags, $accountType, $form] = self::LARPNET_LINKED_TYPES[$type];

		$nickname = strtolower(trim((string) ($post['nickname'] ?? '')));
		$retry    = 'register?' . http_build_query(['type' => $type, 'username' => $post['username'] ?? '', 'nickname' => $nickname]);

		$parent = DBA::selectFirst('user', ['email', 'parent-uid'], ['uid' => $parentUid]);
		if (!DBA::isResult($parent) || !empty($parent['parent-uid'])) {
			DI::sysmsg()->addNotice(DI::l10n()->t('Only parent users can create additional accounts.'));
			DI::baseUrl()->redirect('network');
		}

		$password = Strings::getRandomHex(32);
		try {
			$result = Model\User::create([
				'username'       => trim((string) ($post['username'] ?? '')),
				'nickname'       => $nickname,
				'email'          => $parent['email'],
				'password1'      => $password,
				'confirm'        => $password,
				'verified'       => true,
				'blocked'        => false,
				'ignore_invites' => true,
				'larpnet_linked' => true,
				'language'       => L10n::detectLanguage($_SERVER, $_GET, DI::config()->get('system', 'language')),
			]);
		} catch (\Exception $e) {
			DI::sysmsg()->addNotice($e->getMessage());
			DI::baseUrl()->redirect($retry);
		}

		DBA::update(
			'user',
			['parent-uid' => $parentUid, 'account-type' => $accountType, 'page-flags' => $pageFlags],
			['uid'        => $result['user']['uid']],
		);

		$nick = $result['user']['nickname'];
		DI::sysmsg()->addInfo($form === 'group'
			? DI::l10n()->t('The group @%s was created. Switch to it below to add a photo and a description.', $nick)
			: DI::l10n()->t('The page @%s was created. Switch to it below to add a photo and a description.', $nick));
		DI::baseUrl()->redirect('delegation');
	}

	/**
	 * Larpnet: Cloudflare Turnstile, the form-timing check and the risk score
	 * (Model\LarpnetRegistrationRisk), then an unconfirmed account and the confirmation email
	 * (Model\LarpnetRegistration). Sends the person on to /register/verify.
	 */
	private function larpnetRegister(array $post, int $policy, bool $domainApproval, array $regdata): never
	{
		$retry = 'register?' . http_build_query($regdata);
		$ip    = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

		if (empty($post['password1']) || ($post['password1'] ?? '') !== ($post['confirm'] ?? '')) {
			DI::sysmsg()->addNotice(empty($post['password1'])
				? DI::l10n()->t('Please choose a password.')
				: DI::l10n()->t('Passwords do not match. Password unchanged.'));
			DI::baseUrl()->redirect($retry);
		}

		$note = trim((string) ($_POST['permonlybox'] ?? ''));
		if ($note === '' && $policy === self::APPROVE && !$domainApproval) {
			DI::sysmsg()->addNotice(DI::l10n()->t('You have to leave a request note for the admin.'));
			DI::baseUrl()->redirect($retry);
		}

		$extra         = [];
		$forceApproval = false;
		if (LarpnetTurnstile::isEnabled()) {
			$check = LarpnetTurnstile::verify((string) ($_POST['cf-turnstile-response'] ?? ''), $ip);
			if ($check === LarpnetTurnstile::RESULT_FAILED) {
				Model\LarpnetRegistration::recordAttempt($ip);
				DI::sysmsg()->addNotice(DI::l10n()->t('The check that you are not a bot failed. Please try again.'));
				DI::baseUrl()->redirect($retry);
			}
			if ($check === LarpnetTurnstile::RESULT_UNAVAILABLE) {
				$forceApproval = true;
				$extra[]       = [0, 'Turnstile unavailable, sent to approval'];
			}
		}

		// The form's security token starts with the time the form was rendered.
		$rendered = (int) strtok((string) ($_POST['form_security_token'] ?? ''), '.');

		$risk = Model\LarpnetRegistrationRisk::assess([
			'username' => (string) ($post['username'] ?? ''),
			'nickname' => (string) ($post['nickname'] ?? ''),
			'email'    => (string) ($post['email'] ?? ''),
			'note'     => $note,
			'ip'       => $ip,
			'country'  => Model\LarpnetRegistrationRisk::requestCountry(),
			'elapsed'  => $rendered > 0 ? time() - $rendered : 0,
			'extra'    => $extra,
		]);

		if ($risk->reject) {
			Model\LarpnetRegistration::recordAttempt($ip);
			$this->logger->notice('larpnet registration: refused by the automatic check', ['nickname' => $post['nickname'] ?? '', 'signals' => $risk->signals]);
			DI::sysmsg()->addNotice(DI::l10n()->t('Your registration can not be processed.') . ' ' . DI::l10n()->t('Please try again in a moment.'));
			DI::baseUrl()->redirect($retry);
		}

		$needsApproval = $policy === self::APPROVE || $domainApproval || $risk->needsApproval || $forceApproval;
		if ($needsApproval && !User::getAdminEmailList()) {
			$this->logger->critical('Registration needs approval but no admin email address has been set in config.admin_email');
			DI::sysmsg()->addNotice(DI::l10n()->t('Your registration can not be processed.'));
			DI::baseUrl()->redirect();
		}
		if ($note === '' && $domainApproval) {
			$note = DI::l10n()->t('(No note. The email domain is outside the allowed list.)');
		}

		try {
			$result = Model\LarpnetRegistration::createPending(
				$post,
				$needsApproval,
				trim($note . "\n\n" . $risk->summary()),
				L10n::detectLanguage($_SERVER, $_GET, DI::config()->get('system', 'language')),
			);
		} catch (\Exception $e) {
			DI::sysmsg()->addNotice($e->getMessage());
			DI::baseUrl()->redirect($retry);
		}

		// Only created accounts and refusals count towards the per-IP limit, not form errors
		// (nickname taken, weak password), so a person fixing a typo isn't penalised.
		Model\LarpnetRegistration::recordAttempt($ip);
		$this->logger->info('larpnet registration: created, waiting for email confirmation', ['uid' => $result['user']['uid'], 'approval' => $needsApproval, 'score' => $risk->score]);

		$invite_id = trim((string) ($_POST['invite_id'] ?? ''));
		if (DI::config()->get('system', 'invitation_only') && $invite_id) {
			Model\Register::deleteByHash($invite_id);
			DI::pConfig()->set($result['user']['uid'], 'system', 'invites_remaining', DI::config()->get('system', 'number_invites'));
		}

		DI::session()->set(LarpnetRegisterVerify::SESSION_KEY, $result['public_id']);
		DI::baseUrl()->redirect('register/verify');
	}

	public static function getPolicy(): int
	{
		$admins = User::getAdminList(['login_date']);
		$days   = DI::config()->get('system', 'admin_inactivity_limit');
		if ($days == 0 || empty($admins)) {
			return intval(DI::config()->get('config', 'register_policy'));
		}

		$inactive_since = DateTimeFormat::utc('now - ' . $days . ' day');
		foreach ($admins as $admin) {
			if (strtotime((string) $admin['login_date']) > strtotime($inactive_since)) {
				return intval(DI::config()->get('config', 'register_policy'));
			}
		}
		return self::CLOSED;
	}
}
