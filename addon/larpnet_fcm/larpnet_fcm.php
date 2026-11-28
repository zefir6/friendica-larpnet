<?php
/**
 * Name: LARPnet FCM Push
 * Description: Firebase Cloud Messaging push notifications for the native LARPnet
 *   Android app, running alongside the ntfy-based Web Push integration. Stores one
 *   FCM registration token per device (an OAuth2-authenticated app registers/
 *   unregisters its token at POST /larpnet_fcm) and pushes to all of a user's
 *   devices whenever a notification or direct message is created.
 * Version: 1.0
 * Author: larpnet admin
 */

use Friendica\Core\Cache\Enum\Duration;
use Friendica\Core\Hook;
use Friendica\Core\Worker;
use Friendica\Content\Text\BBCode;
use Friendica\Content\Text\Plaintext;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\Post;
use Friendica\Module\BaseApi;
use Friendica\Network\HTTPException\NotFoundException;
use Friendica\Util\DateTimeFormat;

function larpnet_fcm_install()
{
	Hook::register('dbstructure_definition',  __FILE__, 'larpnet_fcm_dbstructure_definition');
	Hook::register('push_notification',       __FILE__, 'larpnet_fcm_push_notification');
	Hook::register('push_notification_mail',  __FILE__, 'larpnet_fcm_push_notification_mail');
	DI::logger()->info('installed addon larpnet_fcm');
}

function larpnet_fcm_module() {}

/**
 * Declares the fcm-token table. Picked up next time an admin visits /admin
 * (Module\Admin\Summary triggers a schema diff on every dashboard view) or via
 * `bin/console dbstructure update` — no core dbstructure.config.php patch needed.
 */
function larpnet_fcm_dbstructure_definition(array &$data)
{
	$data['fcm-token'] = [
		'comment' => 'FCM registration tokens for native Android push, one row per device/app-install',
		'fields'  => [
			'id'             => ['type' => 'int unsigned', 'not null' => '1', 'extra' => 'auto_increment', 'primary' => '1', 'comment' => ''],
			'uid'            => ['type' => 'mediumint unsigned', 'not null' => '1', 'foreign' => ['user' => 'uid'], 'comment' => 'Owner User id'],
			'application-id' => ['type' => 'int unsigned', 'foreign' => ['application' => 'id'], 'comment' => 'OAuth application that registered this token'],
			'token'          => ['type' => 'varchar(512)', 'not null' => '1', 'comment' => 'FCM registration token'],
			'updated'        => ['type' => 'datetime', 'not null' => '1', 'default' => DBA::NULL_DATETIME, 'comment' => 'Last (re-)registration time. Note: DBA::replace() on the token-unique key is a delete+reinsert, so this is not a first-registration timestamp'],
		],
		'indexes' => [
			'PRIMARY'         => ['id'],
			'token'           => ['UNIQUE', 'token(190)'],
			'uid'             => ['uid'],
			// Must stay declared: 'application-id' has a 'foreign' key above, and
			// MySQL/MariaDB refuses to drop an index still backing a foreign key
			// constraint (error 1553). Omitting this entry makes dbstructure's
			// differ queue a DROP INDEX for it on every future schema diff while
			// the FK constraint keeps blocking that very statement.
			'application-id' => ['application-id'],
		],
	];
}

/**
 * Fired unconditionally from Subscription::pushByNotification(), mirroring the
 * always-on NtfyPush dispatch right above it in that method.
 */
function larpnet_fcm_push_notification(array &$data)
{
	$uid = (int) ($data['uid'] ?? 0);
	$nid = (int) ($data['nid'] ?? 0);
	if (empty($uid) || empty($nid)) {
		return;
	}

	if (!DBA::exists('fcm-token', ['uid' => $uid])) {
		return;
	}

	try {
		$notification = DI::notification()->selectOneById($nid);
	} catch (NotFoundException $e) {
		return;
	}

	$actor = [];
	if ($notification->actorId) {
		$actor = Contact::getById($notification->actorId);
	}

	$body = '';
	if ($notification->targetUriId) {
		$post = Post::selectFirst([], ['uri-id' => $notification->targetUriId, 'uid' => [0, $uid]]);
		if (!empty($post['body'])) {
			$body = BBCode::toPlaintext($post['body'], false);
			$body = Plaintext::shorten($body, 160, $uid);
		}
	}

	$message = DI::notificationFactory()->getMessageFromNotification($notification);
	$title   = $message['plain'] ?? '';

	Worker::add(
		Worker::PRIORITY_HIGH,
		'FcmPush',
		$uid,
		$title ?: DI::l10n()->t('Notification'),
		$body ?: $title,
		(string) DI::baseUrl() . '/notification',
		$actor['thumb'] ?? null,
		// The target's uri-id = Mastodon API status id: the app opens that
		// post/comment on tap (same as larpnet_apns for iOS).
		$notification->targetUriId ? (string) $notification->targetUriId : ''
	);
}

/**
 * Fired unconditionally from Mail::insert(), mirroring NtfyPushMail's dispatch.
 */
function larpnet_fcm_push_notification_mail(array &$data)
{
	$uid    = (int) ($data['uid'] ?? 0);
	$mailId = (int) ($data['mail_id'] ?? 0);
	if (empty($uid) || empty($mailId)) {
		return;
	}

	if (!DBA::exists('fcm-token', ['uid' => $uid])) {
		return;
	}

	$mail = DBA::selectFirst('mail', ['from-name', 'body', 'contact-id'], ['id' => $mailId, 'uid' => $uid]);
	if (!DBA::isResult($mail)) {
		return;
	}

	$body = BBCode::toPlaintext($mail['body'], false);
	$body = Plaintext::shorten($body, 160, $uid);

	$icon = null;
	if (!empty($mail['contact-id'])) {
		$contact = Contact::getById($mail['contact-id']);
		$icon    = $contact['thumb'] ?? null;
	}

	Worker::add(
		Worker::PRIORITY_HIGH,
		'FcmPush',
		$uid,
		DI::l10n()->t('New message from %s', $mail['from-name']),
		$body,
		(string) DI::baseUrl() . '/message/' . $mailId,
		$icon
	);
}

/**
 * POST /larpnet_fcm — registers or unregisters an FCM device token for the
 * OAuth-authenticated current user. Requires the `push` OAuth scope, same as
 * core's /api/v1/push/subscription.
 *
 * Body, either application/x-www-form-urlencoded or application/json:
 *   token       (required) the FCM registration token
 *   unregister  (optional) any truthy value deletes the token instead of storing it
 */
function larpnet_fcm_post()
{
	header('Content-Type: application/json');

	$application = BaseApi::getCurrentApplication();
	if (empty($application) || empty($application['push'])) {
		http_response_code(403);
		echo json_encode(['error' => 'insufficient_scope']);
		exit;
	}

	$uid = BaseApi::getCurrentUserID();
	if (empty($uid)) {
		http_response_code(401);
		echo json_encode(['error' => 'unauthorized']);
		exit;
	}

	// LegacyModule::runModuleFunction() calls this with no arguments, so $_POST is
	// the only thing populated by PHP itself — and only for form-encoded/multipart
	// bodies. Fall back to parsing a raw JSON body for clients (e.g. most Android
	// HTTP clients) that default to application/json.
	$params = $_POST;
	if (empty($params)) {
		$decoded = json_decode(file_get_contents('php://input'), true);
		if (is_array($decoded)) {
			$params = $decoded;
		}
	}

	$token = trim($params['token'] ?? '');
	if ($token === '') {
		http_response_code(422);
		echo json_encode(['error' => 'missing token']);
		exit;
	}

	if (!empty($params['unregister'])) {
		DBA::delete('fcm-token', ['uid' => $uid, 'token' => $token]);
		echo json_encode(['unregistered' => true]);
		exit;
	}

	DBA::replace('fcm-token', [
		'uid'            => $uid,
		'application-id' => $application['id'] ?? null,
		'token'          => $token,
		'updated'        => DateTimeFormat::utcNow(),
	]);

	echo json_encode(['registered' => true]);
	exit;
}

/**
 * Sends a data+notification message to each token via FCM's HTTP v1 API
 * (one request per token — v1 has no multicast endpoint), authenticated with
 * a hand-rolled Google OAuth2 service-account exchange (RS256-signed JWT via
 * openssl_sign(), no SDK dependency).
 *
 * @return string[] tokens FCM reported as unregistered/invalid — caller should delete these rows
 */
function larpnet_fcm_send_to_tokens(array $tokens, string $title, string $body, string $click, ?string $icon = null, string $statusId = ''): array
{
	$dead = [];
	foreach ($tokens as $token) {
		$result = larpnet_fcm_send_message([
			'token'        => $token,
			'notification' => [
				'title' => $title,
				'body'  => $body,
			],
			'data' => array_filter([
				'type'  => 'social',
				'click' => $click,
				'icon'  => $icon,
				// Android opens this post/comment on tap.
				'status_id' => $statusId,
			]),
		]);

		if ($result['ok'] || $result['status'] === 'not_configured') {
			continue;
		}

		DI::logger()->info('larpnet_fcm: send failed', [
			'code'   => $result['code'],
			'status' => $result['status'],
		]);

		if (in_array($result['status'], ['NOT_FOUND', 'UNREGISTERED', 'INVALID_ARGUMENT'], true)) {
			$dead[] = $token;
		}
	}

	return $dead;
}

/**
 * Sends a data-only message (no 'notification' block) to a single FCM
 * token -- used by larpnet_matrix's push gateway (see that addon's
 * larpnet_matrix_push_notify()), where the payload must never carry
 * plaintext message content the way larpnet_fcm_send_to_tokens()'s
 * notification block does for classic Friendica notifications. The
 * receiving app wakes up and decrypts the referenced Matrix event itself.
 * All $data values are cast to strings -- FCM's data-message payload only
 * accepts string values, unlike the 'notification' block.
 *
 * @return bool true if FCM reported the token itself as dead
 *   (NOT_FOUND/UNREGISTERED) -- the caller reports these
 *   back to Synapse as "rejected" so it prunes the pusher. False covers
 *   both success and a transient failure -- a transient failure must NOT
 *   be reported as rejected, Synapse retries those on its own.
 */
function larpnet_fcm_send_data_message(string $token, array $data, string $priority = 'high'): bool
{
	$result = larpnet_fcm_send_message([
		'token' => $token,
		'data'  => array_map('strval', $data),
		// High priority (the default) so FCM/the device doesn't defer a
		// chat message -- a data-only message defaults to normal
		// priority otherwise, which can sit for minutes on a dozed
		// device. Count updates ('chat_counts') pass 'normal': not
		// urgent, and Android limits how many high-priority messages
		// an app may receive that don't show a notification.
		'android' => ['priority' => $priority],
	]);

	if ($result['ok']) {
		return false;
	}

	if ($result['status'] === 'not_configured') {
		larpnet_fcm_push_log('fcm_not_configured', ['missing' => 'fcm_service_account_json']);
		return false;
	}

	larpnet_fcm_push_log('fcm_failed', [
		'code'    => $result['code'],
		'status'  => $result['status'],
		'message' => $result['message'],
	]);

	// Not INVALID_ARGUMENT: FCM also returns that for a payload it doesn't
	// accept, and treating it as a dead token made Synapse delete a working
	// pusher. UNREGISTERED/NOT_FOUND are the token-is-gone answers.
	return in_array($result['status'], ['NOT_FOUND', 'UNREGISTERED'], true);
}

/**
 * Sends one FCM v1 message, trying each configured Firebase project in turn.
 *
 * Normally that's just `larpnet_notifications.fcm_service_account_json`.
 * While moving to another Firebase project, also set
 * `larpnet_notifications.fcm_legacy_service_account_json`: a token issued
 * under the other project gets SENDER_ID_MISMATCH, and is then sent again
 * through the legacy account, so phones still on the old app build keep
 * getting pushes until they update. Any other answer (success or error)
 * is final, so the second project costs a request only for those tokens.
 *
 * @return array{ok: bool, status: string, code: int, message: string}
 *   status: FCM's error.status ('' on success), or 'not_configured' /
 *   'no_access_token' when nothing could be sent
 */
function larpnet_fcm_send_message(array $message): array
{
	$accounts = larpnet_fcm_get_service_accounts();
	if (!$accounts) {
		return ['ok' => false, 'status' => 'not_configured', 'code' => 0, 'message' => ''];
	}

	$result = ['ok' => false, 'status' => 'no_access_token', 'code' => 0, 'message' => ''];
	foreach ($accounts as $account) {
		$accessToken = larpnet_fcm_get_access_token($account);
		if (empty($accessToken)) {
			continue;
		}

		$response = DI::httpClient()->post(
			'https://fcm.googleapis.com/v1/projects/' . $account['project_id'] . '/messages:send',
			json_encode(['message' => $message]),
			['Authorization' => 'Bearer ' . $accessToken, 'Content-Type' => 'application/json'],
		);
		if ($response->isSuccess()) {
			return ['ok' => true, 'status' => '', 'code' => $response->getReturnCode(), 'message' => ''];
		}

		$error  = json_decode($response->getBodyString(), true)['error'] ?? [];
		$result = [
			'ok'      => false,
			'status'  => (string) ($error['status'] ?? ''),
			'code'    => $response->getReturnCode(),
			'message' => (string) ($error['message'] ?? ''),
		];
		if (!larpnet_fcm_is_sender_mismatch($error)) {
			return $result;
		}
		DI::logger()->debug('larpnet_fcm: token belongs to another Firebase project, trying the next one', ['project' => $account['project_id']]);
	}

	return $result;
}

/**
 * FCM v1 answers a token from another Firebase project with
 * 403 PERMISSION_DENIED and errorCode SENDER_ID_MISMATCH in the details.
 */
function larpnet_fcm_is_sender_mismatch(array $error): bool
{
	foreach ((array) ($error['details'] ?? []) as $detail) {
		if (($detail['errorCode'] ?? '') === 'SENDER_ID_MISMATCH') {
			return true;
		}
	}
	return stripos((string) ($error['message'] ?? ''), 'SenderId mismatch') !== false;
}

/**
 * Data messages are only sent by larpnet_matrix's push gateway, which
 * defines larpnet_matrix_push_log() (the separate push log file); the
 * fallback only matters if that ever changes.
 */
function larpnet_fcm_push_log(string $event, array $context = []): void
{
	if (function_exists('larpnet_matrix_push_log')) {
		larpnet_matrix_push_log($event, $context);
	} else {
		DI::logger()->warning('larpnet_fcm: ' . $event, $context);
	}
}

function larpnet_fcm_get_service_account(): ?array
{
	return larpnet_fcm_get_service_accounts()[0] ?? null;
}

/**
 * The main service account, then the legacy one if set (see
 * larpnet_fcm_send_message()). Invalid entries are skipped with a warning.
 *
 * @return array[]
 */
function larpnet_fcm_get_service_accounts(): array
{
	$accounts = [];
	foreach (['fcm_service_account_json', 'fcm_legacy_service_account_json'] as $key) {
		$json = DI::config()->get('larpnet_notifications', $key);
		if (empty($json)) {
			continue;
		}

		$account = json_decode($json, true);
		if (empty($account['client_email']) || empty($account['private_key']) || empty($account['project_id'])) {
			DI::logger()->warning('larpnet_fcm: ' . $key . ' is missing required fields');
			continue;
		}
		$accounts[] = $account;
	}

	return $accounts;
}

function larpnet_fcm_get_access_token(array $account): ?string
{
	// Cached: minting one costs a signed JWT plus a round trip to Google, and
	// used to happen on every single send. The Matrix push gateway answers
	// Synapse only after FCM does, so that slowed every chat push and made
	// Synapse retry (duplicate notifications). Google's tokens last an hour;
	// keep them 55 minutes. Keyed by client_email so a rotated service
	// account never reuses the old account's token.
	$cacheKey = 'larpnet_fcm:access_token:' . $account['client_email'];
	$cached   = DI::cache()->get($cacheKey);
	if (is_string($cached) && $cached !== '') {
		return $cached;
	}

	$now    = time();
	$header = ['alg' => 'RS256', 'typ' => 'JWT'];
	$claims = [
		'iss'   => $account['client_email'],
		'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
		'aud'   => 'https://oauth2.googleapis.com/token',
		'iat'   => $now,
		'exp'   => $now + 3600,
	];

	$signingInput = larpnet_fcm_base64url(json_encode($header)) . '.' . larpnet_fcm_base64url(json_encode($claims));

	$signature = '';
	if (!openssl_sign($signingInput, $signature, $account['private_key'], OPENSSL_ALGO_SHA256)) {
		DI::logger()->warning('larpnet_fcm: failed to RS256-sign the auth JWT');
		return null;
	}

	$jwt = $signingInput . '.' . larpnet_fcm_base64url($signature);

	$response = DI::httpClient()->post('https://oauth2.googleapis.com/token', [
		'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
		'assertion'  => $jwt,
	]);

	if (!$response->isSuccess()) {
		DI::logger()->warning('larpnet_fcm: OAuth2 token exchange failed', ['code' => $response->getReturnCode()]);
		return null;
	}

	$data  = json_decode($response->getBodyString(), true);
	$token = $data['access_token'] ?? null;
	if (is_string($token) && $token !== '') {
		DI::cache()->set($cacheKey, $token, Duration::HOUR - 5 * Duration::MINUTE);
	}
	return $token;
}

function larpnet_fcm_base64url(string $data): string
{
	return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}
