<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module;

use Friendica\BaseModule;
use Friendica\Core\L10n;
use Friendica\Core\Renderer;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\LarpnetRegistration;
use Friendica\Model\LarpnetRegistrationRisk;
use Friendica\Model\LarpnetSso as Sso;
use Friendica\Model\User;
use Friendica\Network\HTTPException;
use Friendica\Util\Network;
use Friendica\Util\Strings;

/**
 * larpnet: "Sign in with Google / Apple" (see Model\LarpnetSso).
 *
 *   GET  /sso/{provider}[?return_path=...][&link=1]  start: to the provider
 *   GET  /sso/{provider}/callback                    back from Google (and Apple, via the resume below)
 *   POST /sso/{provider}/callback                    back from Apple (form_post)
 *   GET  /sso/signup, POST /sso/signup               new account: pick the username
 *
 * Who signs in:
 *   1. the account linked to that Google/Apple account;
 *   2. else the one account whose confirmed email is the provider's verified email -- it gets linked;
 *   3. else a new account (/sso/signup), with the same policy, domain list and risk score as the
 *      registration form, without the confirmation email.
 * Started with link=1 by a logged-in user (Settings > Google and Apple), it only links.
 */
class LarpnetSso extends BaseModule
{
	private const SESSION_FLOW   = 'larpnet_sso_flow';
	private const SESSION_SIGNUP = 'larpnet_sso_signup';
	private const RESUME_PREFIX  = 'larpnet_sso_resume:';

	protected function rawContent(array $request = [])
	{
		$provider = (string) ($this->parameters['provider'] ?? '');
		$action   = (string) ($this->parameters['action'] ?? '');

		if ($provider === 'signup') {
			return;
		}
		if (!Sso::isEnabled($provider)) {
			throw new HTTPException\NotFoundException();
		}

		if ($action === 'callback') {
			$this->callback($provider, $request);
		}

		$this->start($provider, $request);
	}

	protected function post(array $request = [])
	{
		$provider = (string) ($this->parameters['provider'] ?? '');

		if ($provider === 'signup') {
			$this->signup($request);
		}

		// Apple's form_post comes cross-site, so the session cookie (SameSite=Lax) is missing
		// here. Park what Apple sent and continue in a GET that has the session. Not with a 302:
		// Safari treats a redirect at the end of a cross-site POST as cross-site too and still
		// leaves the session cookie out -- the sign-in then failed ("state mismatch"), and a
		// leftover remember-me cookie made it look like Apple had logged you into your own
		// account. A navigation started by our own page is same-site, so a tiny page does it.
		if ($provider === Sso::APPLE && ($this->parameters['action'] ?? '') === 'callback') {
			$key = Strings::getRandomHex(32);
			DI::cache()->set(self::RESUME_PREFIX . $key, [
				'code'  => (string) ($request['code'] ?? ''),
				'state' => (string) ($request['state'] ?? ''),
				'error' => (string) ($request['error'] ?? ''),
				'user'  => (string) ($request['user'] ?? ''),
			], 300);
			// This request came without the session cookie, so PHP started a new, empty session
			// and queued its cookie: sent, it would replace the person's real session in the
			// browser, and the sign-in started there is gone ("state mismatch" again). Send none.
			header_remove('Set-Cookie');
			$this->earlyHttpExit(self::bouncePage(DI::baseUrl() . '/sso/apple/callback?resume=' . $key));
		}

		throw new HTTPException\MethodNotAllowedException();
	}

	protected function content(array $request = []): string
	{
		// Only /sso/signup gets here (rawContent() redirects for everything else).
		$signup = DI::session()->get(self::SESSION_SIGNUP);
		if (!is_array($signup)) {
			DI::baseUrl()->redirect('login');
		}

		$nickname = (string) (DI::session()->get(self::SESSION_SIGNUP . '_nickname') ?: Sso::suggestNickname($signup['email'], $signup['name']));

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('larpnet_sso_signup.tpl'), [
			'$title'    => $this->t('Create your Larpnet account'),
			'$intro'    => $this->t('You signed in with %s as %s. Choose your username on Larpnet to finish.', Sso::name($signup['provider']), '<strong>' . htmlspecialchars($signup['email']) . '</strong>'),
			'$nickname' => ['nickname', $this->t('Username'), $nickname, $this->t('Your login and the address of your profile: %s/profile/<em>username</em>. Lower-case letters, digits and _.', DI::baseUrl()), '', 'autofocus autocomplete="username"'],
			'$note'     => Register::getPolicy() === Register::APPROVE
				? ['permonlybox', $this->t('Note for the admin'), '', $this->t('Leave a message for the admin. Who are you, why do you want to join?')]
				: null,
			'$submit'   => $this->t('Create account'),
			'$cancel'   => $this->t('Cancel'),
			'$terms'    => $this->t('By creating an account you accept the <a href="%s">terms of service</a>.', 'tos'),
			'$form_security_token' => self::getFormSecurityToken('larpnet_sso_signup'),
		]);
	}

	private function start(string $provider, array $request): never
	{
		$link = !empty($request['link']);
		if ($link && !DI::userSession()->getLocalUserId()) {
			DI::baseUrl()->redirect('login');
		}

		$flow = [
			'provider'    => $provider,
			'state'       => Sso::randomToken(),
			'nonce'       => Sso::randomToken(),
			'verifier'    => Sso::randomToken() . Sso::randomToken(),
			'return_path' => self::safeReturnPath((string) ($request['return_path'] ?? '')),
			'link_uid'    => $link ? (int) DI::userSession()->getLocalUserId() : 0,
		];
		DI::session()->set(self::SESSION_FLOW, $flow);

		\Friendica\Core\System::externalRedirect(Sso::authorizeUrl($provider, $flow['state'], $flow['nonce'], $flow['verifier']));
	}

	private function callback(string $provider, array $request): never
	{
		$appleUser = '';
		if (!empty($request['resume'])) {
			$parked = DI::cache()->get(self::RESUME_PREFIX . $request['resume']);
			DI::cache()->delete(self::RESUME_PREFIX . $request['resume']);
			if (!is_array($parked)) {
				$this->fail('');
			}
			$request   = $parked + $request;
			$appleUser = (string) $parked['user'];
		}

		$flow = DI::session()->get(self::SESSION_FLOW);
		DI::session()->remove(self::SESSION_FLOW);

		if (!is_array($flow) || $flow['provider'] !== $provider || !hash_equals((string) $flow['state'], (string) ($request['state'] ?? ''))) {
			$this->fail('', 'state mismatch');
		}
		$returnPath = (string) $flow['return_path'];

		if (!empty($request['error']) || empty($request['code'])) {
			// Cancelled at Google/Apple: back to where they were, quietly.
			DI::baseUrl()->redirect($flow['link_uid'] ? 'settings/sso' : 'login' . ($returnPath !== '' ? '?' . http_build_query(['return_path' => $returnPath]) : ''));
		}

		try {
			$identity = Sso::exchange($provider, (string) $request['code'], (string) $flow['nonce'], (string) $flow['verifier']);
		} catch (\Throwable $e) {
			$this->fail($returnPath, $e->getMessage());
		}

		if ($identity['name'] === '' && $appleUser !== '') {
			// Apple sends the name only the first time, outside the token.
			$user              = json_decode($appleUser, true);
			$identity['name']  = trim(($user['name']['firstName'] ?? '') . ' ' . ($user['name']['lastName'] ?? ''));
		}

		$uid = Sso::findUid($provider, $identity['subject']);

		// Connecting from the settings.
		if ($flow['link_uid']) {
			if ($uid && $uid !== (int) $flow['link_uid']) {
				DI::sysmsg()->addNotice($this->t('This %s account is already connected to another Larpnet account.', Sso::name($provider)));
			} elseif ((int) DI::userSession()->getLocalUserId() === (int) $flow['link_uid']) {
				Sso::link((int) $flow['link_uid'], $provider, $identity['subject'], $identity['email']);
				DI::sysmsg()->addInfo($this->t('%s account connected. You can now sign in with it.', Sso::name($provider)));
			}
			DI::baseUrl()->redirect('settings/sso');
		}

		if ($uid) {
			Sso::touch($provider, $identity['subject'], $identity['email']);
			$this->login($uid, $returnPath);
		}

		if (!$identity['email_verified'] || $identity['email'] === '') {
			DI::sysmsg()->addNotice($this->t('%s did not confirm an email address for this account. Please sign in with your Larpnet password or register with the form.', Sso::name($provider)));
			DI::baseUrl()->redirect('login');
		}

		$uid = Sso::uidForEmail($identity['email']);
		if ($uid) {
			Sso::link($uid, $provider, $identity['subject'], $identity['email']);
			DI::logger()->info('larpnet sso: linked by email', ['uid' => $uid, 'provider' => $provider]);
			$this->login($uid, $returnPath);
		}

		// An account with this address that isn't confirmed or active yet, or several: no guessing.
		if (DBA::exists('user', ["`email` = ? AND NOT `account_removed` AND " . Sso::PERSON_CONDITION, $identity['email']])) {
			DI::sysmsg()->addNotice($this->t('There is already a Larpnet account with the address %s. Sign in with its password (or use "Forgot your password?"), then connect %s in Settings.', $identity['email'], Sso::name($provider)));
			DI::baseUrl()->redirect('login');
		}

		if (Register::getPolicy() === Register::CLOSED) {
			DI::sysmsg()->addNotice($this->t('There is no Larpnet account for this %s account, and registration is closed.', Sso::name($provider)));
			DI::baseUrl()->redirect('login');
		}

		DI::session()->set(self::SESSION_SIGNUP, [
			'provider'    => $provider,
			'subject'     => $identity['subject'],
			'email'       => $identity['email'],
			'name'        => $identity['name'],
			'return_path' => $returnPath,
		]);
		DI::session()->remove(self::SESSION_SIGNUP . '_nickname');
		DI::baseUrl()->redirect('sso/signup');
	}

	private function signup(array $request): never
	{
		self::checkFormSecurityTokenRedirectOnError('sso/signup', 'larpnet_sso_signup');

		$signup = DI::session()->get(self::SESSION_SIGNUP);
		if (!is_array($signup) || !Sso::isEnabled((string) $signup['provider'])) {
			DI::session()->remove(self::SESSION_SIGNUP);
			DI::baseUrl()->redirect('login');
		}
		if (!empty($request['cancel'])) {
			DI::session()->remove(self::SESSION_SIGNUP);
			DI::baseUrl()->redirect('login');
		}

		$policy = Register::getPolicy();
		if ($policy === Register::CLOSED) {
			throw new HTTPException\ForbiddenException();
		}

		$nickname = strtolower(trim((string) ($request['nickname'] ?? '')));
		$note     = trim((string) ($request['permonlybox'] ?? ''));
		$ip       = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
		DI::session()->set(self::SESSION_SIGNUP . '_nickname', $nickname);

		if ($note === '' && $policy === Register::APPROVE) {
			DI::sysmsg()->addNotice($this->t('You have to leave a request note for the admin.'));
			DI::baseUrl()->redirect('sso/signup');
		}

		$domainStatus = Network::getEmailDomainStatus($signup['email']);
		if ($domainStatus === Network::EMAIL_DOMAIN_REJECTED) {
			DI::sysmsg()->addNotice($this->t('Your email domain is not among those allowed on this site.'));
			DI::baseUrl()->redirect('login');
		}

		$risk = LarpnetRegistrationRisk::assess([
			'username' => $nickname,
			'nickname' => $nickname,
			'email'    => $signup['email'],
			'note'     => $note,
			'ip'       => $ip,
			'country'  => LarpnetRegistrationRisk::requestCountry(),
			'extra'    => [[0, 'Signed up with ' . Sso::name($signup['provider']) . ' (address verified by ' . Sso::name($signup['provider']) . ')']],
		]);

		if ($risk->reject) {
			LarpnetRegistration::recordAttempt($ip);
			DI::logger()->notice('larpnet sso signup: refused by the automatic check', ['nickname' => $nickname, 'signals' => $risk->signals]);
			DI::sysmsg()->addNotice($this->t('Your registration can not be processed.') . ' ' . $this->t('Please try again in a moment.'));
			DI::baseUrl()->redirect('sso/signup');
		}

		$needsApproval = $policy === Register::APPROVE || $domainStatus === Network::EMAIL_DOMAIN_APPROVAL || $risk->needsApproval;
		if ($needsApproval && !User::getAdminEmailList()) {
			DI::sysmsg()->addNotice($this->t('Your registration can not be processed.'));
			DI::baseUrl()->redirect('login');
		}

		try {
			$result = LarpnetRegistration::createFromSso(
				[
					'username' => $nickname,
					'nickname' => $nickname,
					'email'    => $signup['email'],
					// The display name is asked on /welcome, as after the registration form.
				],
				$needsApproval,
				trim($note . "\n\n" . $risk->summary()),
				L10n::detectSiteLanguage(DI::config(), $_SERVER, $_GET),
			);
		} catch (\Exception $e) {
			DI::sysmsg()->addNotice($e->getMessage());
			DI::baseUrl()->redirect('sso/signup');
		}

		LarpnetRegistration::recordAttempt($ip);
		DI::session()->remove(self::SESSION_SIGNUP);
		DI::session()->remove(self::SESSION_SIGNUP . '_nickname');

		$uid = (int) $result['uid'];
		Sso::link($uid, $signup['provider'], $signup['subject'], $signup['email']);
		DI::logger()->info('larpnet sso signup: created', ['uid' => $uid, 'provider' => $signup['provider'], 'status' => $result['status'], 'score' => $risk->score]);

		if ($result['status'] !== LarpnetRegistration::STATUS_CONFIRMED) {
			DI::sysmsg()->addInfo($this->t('Your account was created and is waiting for approval by an administrator. You will get an email when it is approved; then sign in with %s.', Sso::name($signup['provider'])));
			DI::baseUrl()->redirect('login');
		}

		$this->login($uid, (string) $signup['return_path']);
	}

	private function login(int $uid, string $returnPath): never
	{
		$user = DBA::selectFirst('user', [], ['uid' => $uid]);
		if (!DBA::isResult($user) || $user['account_removed'] || $user['account_expired']) {
			DI::sysmsg()->addNotice($this->t('Login failed.'));
			DI::baseUrl()->redirect('login');
		}

		if ($user['blocked'] || !$user['verified']) {
			$pending = LarpnetRegistration::pendingAccount($user['nickname']);
			DI::sysmsg()->addNotice($pending && $pending['state'] === LarpnetRegistration::ACCOUNT_AWAITING_APPROVAL
				? $this->t('This account is waiting for approval by an administrator. You will get an email when it is approved.')
				: $this->t('Login failed because your account is blocked.'));
			DI::baseUrl()->redirect('login');
		}

		DI::logger()->info('larpnet sso: login', ['uid' => $uid]);

		// As Authentication::withPassword() with "remember me": the apps' browser sessions and
		// people who never type a password both want to stay signed in.
		DI::session()->set('remember', true);
		DI::session()->set('return_path', $returnPath);
		// Google / Apple already authenticated the person (with their own second factor where
		// they set one up), so Larpnet's two-factor step counts as done for this session:
		// Authentication::redirectForTwoFactorAuthentication() skips /2fa when '2fa' is set.
		DI::session()->set('2fa', 'sso');
		DI::auth()->setForUser($user, true, true);
		DI::baseUrl()->redirect($returnPath);
	}

	private function fail(string $returnPath, string $reason = ''): never
	{
		if ($reason !== '') {
			DI::logger()->warning('larpnet sso: failed', ['reason' => $reason]);
		}
		DI::sysmsg()->addNotice($this->t('Signing in did not work. Please try again.'));
		DI::baseUrl()->redirect('login' . ($returnPath !== '' ? '?' . http_build_query(['return_path' => $returnPath]) : ''));
	}

	/** A page that moves on to $url by itself (meta refresh, works without JavaScript), with a link as a fallback. */
	public static function bouncePage(string $url): string
	{
		$href = htmlspecialchars($url, ENT_QUOTES);
		// The logo from the same site as $url (a site in a subfolder serves its theme there too).
		$base = preg_replace('~/sso/.*$~', '', $url);
		$logo = htmlspecialchars($base . '/view/theme/larpnet/img/larpnet-192.png', ENT_QUOTES);

		// Shown for a moment between Apple and Larpnet: the site's own background, logo and a
		// spinner, light or dark like the OS, instead of a bare white page with a link.
		return '<!DOCTYPE html><html lang="pl"><head><meta charset="utf-8">'
			. '<meta name="robots" content="noindex">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="color-scheme" content="light dark">'
			. '<meta http-equiv="refresh" content="0;url=' . $href . '">'
			. '<title>Larpnet</title><style>'
			. 'html,body{height:100%;margin:0}'
			. 'body{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:18px;'
			. 'background:#ededed;color:#555;font:15px/1.4 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif}'
			. 'img{width:64px;height:64px;border-radius:16px}'
			. '.s{width:22px;height:22px;border:3px solid rgba(142,58,140,.25);border-top-color:#8e3a8c;border-radius:50%;animation:r .8s linear infinite}'
			. '@keyframes r{to{transform:rotate(360deg)}}'
			. 'a{color:#8e3a8c;visibility:hidden;animation:v 0s 3s forwards}@keyframes v{to{visibility:visible}}'
			. '@media (prefers-color-scheme:dark){body{background:#000;color:#bbb}a{color:#c57fc3}}'
			. '</style></head><body>'
			. '<img src="' . $logo . '" alt="Larpnet"><div class="s" role="status" aria-label="Logowanie"></div>'
			. '<a href="' . $href . '">Kontynuuj</a>'
			. '</body></html>';
	}

	/** Only paths on this site. */
	public static function safeReturnPath(string $path): string
	{
		$path = ltrim(trim($path), '/');
		// The login page's own address (a plain /login) is no place to come back to.
		if ($path === 'login' || str_starts_with($path, 'login?') || str_starts_with($path, 'sso/')) {
			return '';
		}
		if ($path === '' || str_contains($path, '://') || parse_url($path, PHP_URL_SCHEME) !== null || str_starts_with($path, '\\') || preg_match('/[\r\n]/', $path)) {
			return '';
		}
		return $path;
	}
}
