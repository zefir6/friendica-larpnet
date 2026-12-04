<?php

/**
 * Late joiners: copying room-key history between users' key backups, and
 * giving key backup to users who have never opened chat. See CLAUDE.md
 * "Late joiners: server-side key handover".
 *
 * Everything here runs from larpnet_matrix_cron() as the users' server-side
 * device (larpnet_matrix_server_request()). It only touches account data,
 * cross-signing keys and the room-key backup (/room_keys), never Olm/Megolm
 * sessions of a device: the server never becomes a crypto device.
 *
 * Crypto, all per the Matrix spec (v1.12):
 *  - Secret storage m.secret_storage.v1.aes-hmac-sha2: HKDF-SHA256 (32 zero
 *    bytes salt, info = secret name) -> AES-256-CTR key | HMAC-SHA256 key.
 *    The SSSS key comes from the escrowed passphrase via PBKDF2-SHA512.
 *  - Key backup m.megolm_backup.v1.curve25519-aes-sha2: X25519 with an
 *    ephemeral key, HKDF-SHA256 (zero salt, empty info, 80 bytes) -> AES-256
 *    key | HMAC key | IV, AES-256-CBC/PKCS7, MAC = first 8 bytes of
 *    HMAC-SHA256 over the EMPTY string (libolm's bug, kept by every SDK).
 *  - Cross-signing: ed25519 over canonical JSON.
 */

use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\User;
use Friendica\Util\DateTimeFormat;

const LARPNET_MATRIX_BACKUP_ALGORITHM = 'm.megolm_backup.v1.curve25519-aes-sha2';
const LARPNET_MATRIX_SSSS_ALGORITHM   = 'm.secret_storage.v1.aes-hmac-sha2';
/** Same as matrix-js-sdk's createRecoveryKeyFromPassphrase(). */
const LARPNET_MATRIX_PBKDF2_ITERATIONS = 500000;
/** Upper bound of HTTP-heavy work per cron tick, see larpnet_matrix_keyshare_cron(). */
const LARPNET_MATRIX_KEYSHARE_TIME_BUDGET = 120;
/** A keyless device idle this long is a leftover, not a client mid-setup. */
const LARPNET_MATRIX_STALE_DEVICE_SECONDS = 3600;

// ---------------------------------------------------------------- encoding

function larpnet_matrix_b64(string $bin): string
{
	return rtrim(base64_encode($bin), '=');
}

/** Accepts padded or unpadded, standard or url-safe. */
function larpnet_matrix_b64d(?string $s): ?string
{
	if ($s === null || $s === '') {
		return null;
	}
	$s = strtr($s, '-_', '+/');
	$s .= str_repeat('=', (4 - strlen($s) % 4) % 4);
	$bin = base64_decode($s, true);
	return $bin === false ? null : $bin;
}

/** Matrix canonical JSON: sorted keys, no whitespace, UTF-8 unescaped. */
function larpnet_matrix_canonical_json($value): string
{
	$sort = function ($v) use (&$sort) {
		if ($v instanceof \stdClass) {
			$v = (array) $v;
			if (!$v) {
				return new \stdClass();
			}
		}
		if (is_array($v)) {
			if (array_is_list($v) && $v) {
				return array_map($sort, $v);
			}
			if (!$v) {
				return $v;
			}
			ksort($v, SORT_STRING);
			return (object) array_map($sort, $v);
		}
		return $v;
	};
	return json_encode($sort($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/** Detached ed25519 signature of $object (minus signatures/unsigned), unpadded base64. */
function larpnet_matrix_sign_json(array $object, string $ed25519Seed): string
{
	unset($object['signatures'], $object['unsigned']);
	$keypair = sodium_crypto_sign_seed_keypair($ed25519Seed);
	return larpnet_matrix_b64(sodium_crypto_sign_detached(larpnet_matrix_canonical_json($object), sodium_crypto_sign_secretkey($keypair)));
}

// ---------------------------------------------------------- secret storage

/** SSSS key from a passphrase + the key description's pbkdf2 parameters. */
function larpnet_matrix_ssss_key_from_passphrase(string $passphrase, string $salt, int $iterations, int $bits = 256): string
{
	return hash_pbkdf2('sha512', $passphrase, $salt, $iterations, intdiv($bits, 8), true);
}

/** @return array{iv: string, ciphertext: string, mac: string} */
function larpnet_matrix_ssss_encrypt(string $plaintext, string $key, string $name): array
{
	$keys = hash_hkdf('sha256', $key, 64, $name, str_repeat("\0", 32));
	$iv   = random_bytes(16);
	$iv[8] = chr(ord($iv[8]) & 0x7f); // spec: clear bit 63 so the CTR counter can't wrap
	$ciphertext = openssl_encrypt($plaintext, 'aes-256-ctr', substr($keys, 0, 32), OPENSSL_RAW_DATA, $iv);
	return [
		'iv'         => larpnet_matrix_b64($iv),
		'ciphertext' => larpnet_matrix_b64($ciphertext),
		'mac'        => larpnet_matrix_b64(hash_hmac('sha256', $ciphertext, substr($keys, 32), true)),
	];
}

function larpnet_matrix_ssss_decrypt(array $encrypted, string $key, string $name): ?string
{
	$iv         = larpnet_matrix_b64d($encrypted['iv'] ?? null);
	$ciphertext = larpnet_matrix_b64d($encrypted['ciphertext'] ?? null);
	$mac        = larpnet_matrix_b64d($encrypted['mac'] ?? null);
	if ($iv === null || $ciphertext === null || $mac === null || strlen($iv) !== 16) {
		return null;
	}
	$keys = hash_hkdf('sha256', $key, 64, $name, str_repeat("\0", 32));
	if (!hash_equals(hash_hmac('sha256', $ciphertext, substr($keys, 32), true), $mac)) {
		return null;
	}
	$plain = openssl_decrypt($ciphertext, 'aes-256-ctr', substr($keys, 0, 32), OPENSSL_RAW_DATA, $iv);
	return $plain === false ? null : $plain;
}

/** The key description's iv/mac "key check": 32 zero bytes encrypted under the name "". */
function larpnet_matrix_ssss_key_matches(array $description, string $key): bool
{
	if (empty($description['iv']) || empty($description['mac'])) {
		return true; // nothing to check against (allowed by the spec)
	}
	$keys       = hash_hkdf('sha256', $key, 64, '', str_repeat("\0", 32));
	$ciphertext = openssl_encrypt(str_repeat("\0", 32), 'aes-256-ctr', substr($keys, 0, 32), OPENSSL_RAW_DATA, larpnet_matrix_b64d($description['iv']) ?? '');
	$mac        = hash_hmac('sha256', $ciphertext, substr($keys, 32), true);
	return hash_equals($mac, larpnet_matrix_b64d($description['mac']) ?? '');
}

// -------------------------------------------------------------- key backup

/**
 * Decrypts one backed-up session's session_data with the backup private key.
 * Returns the plaintext session object (algorithm, sender_key, session_key, ...)
 * or null.
 */
function larpnet_matrix_backup_decrypt(array $sessionData, string $backupPrivateKey): ?array
{
	$ephemeral  = larpnet_matrix_b64d($sessionData['ephemeral'] ?? null);
	$ciphertext = larpnet_matrix_b64d($sessionData['ciphertext'] ?? null);
	$mac        = larpnet_matrix_b64d($sessionData['mac'] ?? null);
	if ($ephemeral === null || $ciphertext === null || $mac === null || strlen($ephemeral) !== 32) {
		return null;
	}
	$shared = sodium_crypto_scalarmult($backupPrivateKey, $ephemeral);
	$keys   = hash_hkdf('sha256', $shared, 80, '', str_repeat("\0", 32));
	if (!hash_equals(substr(hash_hmac('sha256', '', substr($keys, 32, 32), true), 0, 8), $mac)) {
		return null;
	}
	$plain = openssl_decrypt($ciphertext, 'aes-256-cbc', substr($keys, 0, 32), OPENSSL_RAW_DATA, substr($keys, 64, 16));
	$data  = $plain === false ? null : json_decode($plain, true);
	return is_array($data) ? $data : null;
}

function larpnet_matrix_backup_encrypt(array $session, string $backupPublicKey): array
{
	$ephemeralPrivate = random_bytes(32);
	$ephemeralPublic  = sodium_crypto_scalarmult_base($ephemeralPrivate);
	$shared = sodium_crypto_scalarmult($ephemeralPrivate, $backupPublicKey);
	$keys   = hash_hkdf('sha256', $shared, 80, '', str_repeat("\0", 32));
	$ciphertext = openssl_encrypt(json_encode($session, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'aes-256-cbc', substr($keys, 0, 32), OPENSSL_RAW_DATA, substr($keys, 64, 16));
	return [
		'ephemeral'  => larpnet_matrix_b64($ephemeralPublic),
		'ciphertext' => larpnet_matrix_b64($ciphertext),
		'mac'        => larpnet_matrix_b64(substr(hash_hmac('sha256', '', substr($keys, 32, 32), true), 0, 8)),
	];
}

// ------------------------------------------------------------- user state

function larpnet_matrix_user_path(string $userId): string
{
	return '/user/' . rawurlencode($userId);
}

/** Current backup version {version, public_key (raw), etag, count} or null (none / error). */
function larpnet_matrix_backup_info(int $uid, array $settings): ?array
{
	$res = larpnet_matrix_server_request($uid, $settings, 'GET', '/room_keys/version');
	if (!$res || !$res['ok'] || ($res['body']['algorithm'] ?? '') !== LARPNET_MATRIX_BACKUP_ALGORITHM) {
		return null;
	}
	$public = larpnet_matrix_b64d($res['body']['auth_data']['public_key'] ?? null);
	if ($public === null || strlen($public) !== 32) {
		return null;
	}
	return [
		'version'    => (string) $res['body']['version'],
		'public_key' => $public,
		'etag'       => (string) ($res['body']['etag'] ?? ''),
		'count'      => (int) ($res['body']['count'] ?? 0),
	];
}

/**
 * The backup private key of a standard-mode user, unlocked with the escrowed
 * passphrase -- or null (private mode, legacy recovery key, mismatch...).
 * Checked against the live backup version's public key, so a key from an
 * older backup is never used to "decrypt" a newer one.
 */
function larpnet_matrix_backup_private_key(int $uid, array $settings, string $userId, array $backup): ?string
{
	$escrow = larpnet_matrix_escrow_get($uid);
	if ($escrow['mode'] !== LARPNET_MATRIX_MODE_STANDARD || $escrow['state'] !== LARPNET_MATRIX_STATE_ACTIVE || !$escrow['passphrase']) {
		return null;
	}
	$path = larpnet_matrix_user_path($userId) . '/account_data/';
	$default = larpnet_matrix_server_request($uid, $settings, 'GET', $path . 'm.secret_storage.default_key');
	$keyId   = $default && $default['ok'] ? ($default['body']['key'] ?? null) : null;
	if (!$keyId) {
		return null;
	}
	$desc = larpnet_matrix_server_request($uid, $settings, 'GET', $path . rawurlencode('m.secret_storage.key.' . $keyId));
	$desc = $desc && $desc['ok'] ? $desc['body'] : null;
	$pbkdf = $desc['passphrase'] ?? null;
	if (($desc['algorithm'] ?? '') !== LARPNET_MATRIX_SSSS_ALGORITHM || ($pbkdf['algorithm'] ?? '') !== 'm.pbkdf2' || empty($pbkdf['salt']) || empty($pbkdf['iterations'])) {
		return null;
	}
	$ssssKey = larpnet_matrix_ssss_key_from_passphrase($escrow['passphrase'], $pbkdf['salt'], (int) $pbkdf['iterations'], (int) ($pbkdf['bits'] ?? 256));
	if (!larpnet_matrix_ssss_key_matches($desc, $ssssKey)) {
		return null;
	}
	$secret = larpnet_matrix_server_request($uid, $settings, 'GET', $path . 'm.megolm_backup.v1');
	$encrypted = $secret && $secret['ok'] ? ($secret['body']['encrypted'][$keyId] ?? null) : null;
	$private = is_array($encrypted) ? larpnet_matrix_b64d(larpnet_matrix_ssss_decrypt($encrypted, $ssssKey, 'm.megolm_backup.v1')) : null;
	if ($private === null || strlen($private) !== 32 || !hash_equals(sodium_crypto_scalarmult_base($private), $backup['public_key'])) {
		return null;
	}
	return $private;
}

/**
 * True when no device but LARPNET_SERVER can be running a client of its own:
 * every other device has never uploaded E2EE device keys and was last seen
 * more than LARPNET_MATRIX_STALE_DEVICE_SECONDS ago (or never). Such leftovers
 * (old logins that never got as far as crypto, ~28 accounts on prod in
 * 2026-12) used to block the bootstrap forever. A client that logged in just
 * now has a recent last_seen_ts or already has keys, so it still counts. (In
 * the few seconds before its first authenticated request it has neither; if
 * we bootstrap then, the cross-signing upload is the lock and the loser just
 * restores, see the bootstrap's own comment.)
 *
 * @param array    $devices  /devices entries (device_id, last_seen_ts)
 * @param string[] $withKeys device ids that have device keys (/keys/query)
 */
function larpnet_matrix_only_stale_devices(array $devices, array $withKeys, int $now): bool
{
	foreach ($devices as $device) {
		$id = (string)($device['device_id'] ?? '');
		if ($id === LARPNET_MATRIX_SERVER_DEVICE_ID) {
			continue;
		}
		if (in_array($id, $withKeys, true)) {
			return false;
		}
		$lastSeen = isset($device['last_seen_ts']) ? intdiv((int)$device['last_seen_ts'], 1000) : 0;
		if ($lastSeen > $now - LARPNET_MATRIX_STALE_DEVICE_SECONDS) {
			return false;
		}
	}
	return true;
}

/**
 * Gives a standard-mode user who has never opened chat the same setup a
 * client's setUpRecovery(passphrase) would: cross-signing keys, secret
 * storage keyed by the escrowed passphrase, and a key backup signed by the
 * master key -- so other members' room keys can be put into their backup
 * before they ever have a device, and their first client just *restores*
 * (escrow state 'active' + device 'needs_restore' in ensureEncryption()).
 *
 * Only when the account has no device but LARPNET_SERVER (keyless, long-idle
 * leftovers aside, see larpnet_matrix_only_stale_devices()) and no secret
 * storage / cross-signing at all: a client in the middle of its own first
 * setup must never race this (a second device_signing upload needs UIA these
 * accounts can't do, see CLAUDE.md). Returns the new backup info or null.
 */
function larpnet_matrix_bootstrap_backup(int $uid, array $settings, string $userId): ?array
{
	$escrow = larpnet_matrix_escrow_get($uid);
	if ($escrow['mode'] !== LARPNET_MATRIX_MODE_STANDARD || $escrow['state'] !== LARPNET_MATRIX_STATE_PENDING || !$escrow['passphrase']) {
		return null;
	}

	$query = larpnet_matrix_server_request($uid, $settings, 'POST', '/keys/query', ['device_keys' => [$userId => []]]);
	if (!$query || !$query['ok'] || !empty($query['body']['master_keys'][$userId])) {
		return null;
	}
	$devices = larpnet_matrix_server_request($uid, $settings, 'GET', '/devices');
	if (!$devices || !$devices['ok']) {
		return null;
	}
	$withKeys = array_keys($query['body']['device_keys'][$userId] ?? []);
	if (!larpnet_matrix_only_stale_devices($devices['body']['devices'] ?? [], $withKeys, time())) {
		return null; // a real client exists: it does its own setup
	}
	$path = larpnet_matrix_user_path($userId) . '/account_data/';
	$default = larpnet_matrix_server_request($uid, $settings, 'GET', $path . 'm.secret_storage.default_key');
	if (!$default || $default['code'] !== 404) {
		return null;
	}
	if (larpnet_matrix_backup_info($uid, $settings)) {
		return null;
	}

	// Cross-signing: three ed25519 keys, stored in SSSS as their 32-byte seeds.
	$seeds = ['master' => random_bytes(32), 'self_signing' => random_bytes(32), 'user_signing' => random_bytes(32)];
	$pub   = array_map(fn ($seed) => larpnet_matrix_b64(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))), $seeds);
	$masterKeyId = 'ed25519:' . $pub['master'];
	$keyObject = fn (string $usage) => ['user_id' => $userId, 'usage' => [$usage], 'keys' => ['ed25519:' . $pub[$usage] => $pub[$usage]]];
	$master = $keyObject('master');
	$self   = $keyObject('self_signing');
	$self['signatures'] = [$userId => [$masterKeyId => larpnet_matrix_sign_json($self, $seeds['master'])]];
	$user   = $keyObject('user_signing');
	$user['signatures'] = [$userId => [$masterKeyId => larpnet_matrix_sign_json($user, $seeds['master'])]];

	// Secret storage keyed by the escrowed passphrase.
	$salt    = bin2hex(random_bytes(16));
	$ssssKey = larpnet_matrix_ssss_key_from_passphrase($escrow['passphrase'], $salt, LARPNET_MATRIX_PBKDF2_ITERATIONS);
	$keyId   = bin2hex(random_bytes(16));
	$check   = larpnet_matrix_ssss_encrypt(str_repeat("\0", 32), $ssssKey, '');
	$description = [
		'algorithm'  => LARPNET_MATRIX_SSSS_ALGORITHM,
		'name'       => 'Larpnet',
		'passphrase' => ['algorithm' => 'm.pbkdf2', 'salt' => $salt, 'iterations' => LARPNET_MATRIX_PBKDF2_ITERATIONS, 'bits' => 256],
		'iv'         => $check['iv'],
		'mac'        => $check['mac'],
	];

	// Key backup, auth_data signed by the master key so clients trust it.
	$backupPrivate = random_bytes(32);
	$authData = ['public_key' => larpnet_matrix_b64(sodium_crypto_scalarmult_base($backupPrivate))];
	$authData['signatures'] = [$userId => [$masterKeyId => larpnet_matrix_sign_json($authData, $seeds['master'])]];

	// Everything slow (PBKDF2) is done above, so the window between this upload
	// and default_key below is a few HTTP calls. The upload is also the lock: if
	// an app logged in meanwhile and its SDK (Android: autoEnableCrossSigning)
	// uploaded cross-signing first, ours is refused (UIA) and nothing is written.
	$upload = larpnet_matrix_server_request($uid, $settings, 'POST', '/keys/device_signing/upload', [
		'master_key' => $master, 'self_signing_key' => $self, 'user_signing_key' => $user,
	]);
	if (!$upload || !$upload['ok']) {
		DI::logger()->warning('larpnet_matrix: keyshare bootstrap: cross-signing upload failed', ['uid' => $uid, 'code' => $upload['code'] ?? null]);
		return null;
	}

	$secrets = [
		'm.cross_signing.master'       => larpnet_matrix_b64($seeds['master']),
		'm.cross_signing.self_signing' => larpnet_matrix_b64($seeds['self_signing']),
		'm.cross_signing.user_signing' => larpnet_matrix_b64($seeds['user_signing']),
		'm.megolm_backup.v1'           => larpnet_matrix_b64($backupPrivate),
	];
	// Backup before secret storage: a client that sees default_key finds a backup too.
	$version = larpnet_matrix_server_request($uid, $settings, 'POST', '/room_keys/version', [
		'algorithm' => LARPNET_MATRIX_BACKUP_ALGORITHM,
		'auth_data' => $authData,
	]);
	if (!$version || !$version['ok']) {
		DI::logger()->warning('larpnet_matrix: keyshare bootstrap: backup version failed', ['uid' => $uid]);
		return null;
	}

	$writes = [['m.secret_storage.key.' . $keyId, $description]];
	foreach ($secrets as $name => $value) {
		$writes[] = [$name, ['encrypted' => [$keyId => larpnet_matrix_ssss_encrypt($value, $ssssKey, $name)]]];
	}
	// default_key last: until it exists, clients still see "no secret storage".
	$writes[] = ['m.secret_storage.default_key', ['key' => $keyId]];
	foreach ($writes as [$type, $content]) {
		$res = larpnet_matrix_server_request($uid, $settings, 'PUT', $path . rawurlencode($type), $content);
		if (!$res || !$res['ok']) {
			DI::logger()->warning('larpnet_matrix: keyshare bootstrap: account data write failed', ['uid' => $uid, 'type' => $type]);
			return null;
		}
	}

	larpnet_matrix_escrow_confirm($uid);
	DI::logger()->notice('larpnet_matrix: keyshare: set up key backup for a user who never opened chat', ['uid' => $uid]);
	return larpnet_matrix_backup_info($uid, $settings);
}

// ------------------------------------------------------ cross-signing repair

/**
 * Gives a standard-mode account that has secret storage and a key backup but
 * no cross-signing the cross-signing it should have had. The iOS/Android apps'
 * recovery setup (matrix-rust-sdk) created secret storage + backup without
 * ever bootstrapping cross-signing (tracker issue #3, 2026-12-04), so those
 * users' devices showed as unverified and FluffyChat failed on unlock.
 *
 * Mirrors the manual repair done on prod for huncwocik, ideczka and narien:
 * open the EXISTING secret storage with the escrowed passphrase, publish new
 * master/self-signing/user-signing keys (first upload, no UIA), store their
 * seeds in that same secret storage, sign the user's devices with the
 * self-signing key and the backup with the master key. Never creates a new
 * secret storage key or backup, never overwrites an m.cross_signing.* secret,
 * and stops if a master key appears in between (the upload is the lock: a
 * second one needs UIA these accounts can't do).
 *
 * @return string 'ok' (has cross-signing), 'repaired', 'skip' (not repairable
 *                by us: private mode, no secret storage, foreign key...) or
 *                'retry' (transient error)
 */
function larpnet_matrix_repair_cross_signing(int $uid, array $settings, string $userId): string
{
	$escrow = larpnet_matrix_escrow_get($uid);
	$query  = larpnet_matrix_server_request($uid, $settings, 'POST', '/keys/query', ['device_keys' => [$userId => []]]);
	if (!$query || !$query['ok']) {
		return 'retry';
	}
	if (!empty($query['body']['master_keys'][$userId])) {
		return 'ok';
	}
	if ($escrow['mode'] !== LARPNET_MATRIX_MODE_STANDARD || $escrow['state'] !== LARPNET_MATRIX_STATE_ACTIVE || !$escrow['passphrase']) {
		return 'skip';
	}

	// The existing secret storage, opened with the escrowed passphrase.
	$path    = larpnet_matrix_user_path($userId) . '/account_data/';
	$default = larpnet_matrix_server_request($uid, $settings, 'GET', $path . 'm.secret_storage.default_key');
	if (!$default) {
		return 'retry';
	}
	$keyId = $default['ok'] ? ($default['body']['key'] ?? null) : null;
	if (!$keyId) {
		return $default['code'] === 404 ? 'skip' : 'retry'; // no secret storage: the bootstrap's case, not ours
	}
	$desc = larpnet_matrix_server_request($uid, $settings, 'GET', $path . rawurlencode('m.secret_storage.key.' . $keyId));
	if (!$desc || !$desc['ok']) {
		return $desc && $desc['code'] === 404 ? 'skip' : 'retry';
	}
	$pbkdf = $desc['body']['passphrase'] ?? null;
	if (($desc['body']['algorithm'] ?? '') !== LARPNET_MATRIX_SSSS_ALGORITHM || ($pbkdf['algorithm'] ?? '') !== 'm.pbkdf2' || empty($pbkdf['salt']) || empty($pbkdf['iterations'])) {
		return 'skip'; // a key the user chose (or a recovery key): not ours to open
	}
	$ssssKey = larpnet_matrix_ssss_key_from_passphrase($escrow['passphrase'], $pbkdf['salt'], (int) $pbkdf['iterations'], (int) ($pbkdf['bits'] ?? 256));
	if (empty($desc['body']['iv']) || empty($desc['body']['mac']) || !larpnet_matrix_ssss_key_matches($desc['body'], $ssssKey)) {
		return 'skip'; // only write into a secret storage we can prove is ours
	}

	// Never overwrite: any existing m.cross_signing.* secret means someone else owns this.
	$names = ['master', 'self_signing', 'user_signing'];
	foreach ($names as $name) {
		$secret = larpnet_matrix_server_request($uid, $settings, 'GET', $path . 'm.cross_signing.' . $name);
		if (!$secret || ($secret['code'] !== 404 && !$secret['ok'])) {
			return 'retry';
		}
		if ($secret['ok']) {
			return 'skip';
		}
	}

	$seeds = ['master' => random_bytes(32), 'self_signing' => random_bytes(32), 'user_signing' => random_bytes(32)];
	$pub   = array_map(fn (string $seed): string => larpnet_matrix_b64(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed))), $seeds);
	$masterKeyId = 'ed25519:' . $pub['master'];
	$keyObject = fn (string $usage): array => ['user_id' => $userId, 'usage' => [$usage], 'keys' => ['ed25519:' . $pub[$usage] => $pub[$usage]]];
	$master = $keyObject('master');
	$self   = $keyObject('self_signing');
	$self['signatures'] = [$userId => [$masterKeyId => larpnet_matrix_sign_json($self, $seeds['master'])]];
	$user   = $keyObject('user_signing');
	$user['signatures'] = [$userId => [$masterKeyId => larpnet_matrix_sign_json($user, $seeds['master'])]];

	$upload = larpnet_matrix_server_request($uid, $settings, 'POST', '/keys/device_signing/upload', [
		'master_key' => $master, 'self_signing_key' => $self, 'user_signing_key' => $user,
	]);
	if (!$upload || !$upload['ok']) {
		// 401 = UIA: a master key appeared meanwhile (a client got there first). Leave it.
		DI::logger()->warning('larpnet_matrix: cross-signing repair: upload refused', ['uid' => $uid, 'code' => $upload['code'] ?? null]);
		return 'skip';
	}

	foreach ($names as $name) {
		$type = 'm.cross_signing.' . $name;
		$res  = larpnet_matrix_server_request($uid, $settings, 'PUT', $path . $type, [
			'encrypted' => [$keyId => larpnet_matrix_ssss_encrypt(larpnet_matrix_b64($seeds[$name]), $ssssKey, $type)],
		]);
		if (!$res || !$res['ok']) {
			// Keys are published but a secret is missing: clients can't import it. Loud, not retried
			// automatically (a second upload would need UIA) -- fix by hand, see CLAUDE.md.
			DI::logger()->error('larpnet_matrix: cross-signing repair: secret write failed after upload', ['uid' => $uid, 'type' => $type]);
			return 'skip';
		}
	}

	// Sign the user's devices with the self-signing key, so they show as verified.
	$selfKeyId = 'ed25519:' . $pub['self_signing'];
	$signed = [];
	foreach ($query['body']['device_keys'][$userId] ?? [] as $deviceId => $deviceKeys) {
		if ($deviceId === LARPNET_MATRIX_SERVER_DEVICE_ID || !is_array($deviceKeys)) {
			continue;
		}
		unset($deviceKeys['unsigned']);
		$deviceKeys['signatures'] = [$userId => [$selfKeyId => larpnet_matrix_sign_json($deviceKeys, $seeds['self_signing'])]];
		$signed[$deviceId] = $deviceKeys;
	}
	if ($signed) {
		$res = larpnet_matrix_server_request($uid, $settings, 'POST', '/keys/signatures/upload', [$userId => $signed]);
		if (!$res || !$res['ok'] || !empty($res['body']['failures'])) {
			DI::logger()->warning('larpnet_matrix: cross-signing repair: device signatures failed', ['uid' => $uid, 'code' => $res['code'] ?? null]);
		}
	}

	// And the backup, so clients trust it through the master key too.
	$backup = larpnet_matrix_server_request($uid, $settings, 'GET', '/room_keys/version');
	if ($backup && $backup['ok'] && ($backup['body']['algorithm'] ?? '') === LARPNET_MATRIX_BACKUP_ALGORITHM && is_array($backup['body']['auth_data'] ?? null)) {
		$authData = $backup['body']['auth_data'];
		$authData['signatures'][$userId][$masterKeyId] = larpnet_matrix_sign_json($authData, $seeds['master']);
		$version = (string) $backup['body']['version'];
		$res = larpnet_matrix_server_request($uid, $settings, 'PUT', '/room_keys/version/' . rawurlencode($version), [
			'algorithm' => LARPNET_MATRIX_BACKUP_ALGORITHM, 'auth_data' => $authData, 'version' => $version,
		]);
		if (!$res || !$res['ok']) {
			DI::logger()->warning('larpnet_matrix: cross-signing repair: backup signature failed', ['uid' => $uid, 'code' => $res['code'] ?? null]);
		}
	}

	DI::logger()->notice('larpnet_matrix: cross-signing repair: set up cross-signing', ['uid' => $uid, 'devices' => count($signed)]);
	return 'repaired';
}

/**
 * Runs larpnet_matrix_repair_cross_signing() for standard-mode users with an
 * active escrow, at most once a day per user until it answers 'ok' (then never
 * again -- cross-signing doesn't go away). Key `lnm_xs_<uid>` = 'ok' or the
 * time of the last attempt.
 */
function larpnet_matrix_repair_cross_signing_cron(array $settings, int $started): array
{
	$stats = ['checked' => 0, 'repaired' => 0];
	$rows = DBA::select('larpnet-matrix-escrow', ['uid'], ['mode' => LARPNET_MATRIX_MODE_STANDARD, 'state' => LARPNET_MATRIX_STATE_ACTIVE]);
	while ($row = DBA::fetch($rows)) {
		if (time() - $started > LARPNET_MATRIX_KEYSHARE_TIME_BUDGET) {
			break;
		}
		$uid    = (int) $row['uid'];
		$marker = DI::keyValue()->get('lnm_xs_' . $uid);
		if ($marker === 'ok' || ($marker && time() - (int) $marker < 86400)) {
			continue;
		}
		$identity = larpnet_matrix_identity($uid, $settings);
		if (!$identity) {
			continue;
		}
		try {
			$result = larpnet_matrix_repair_cross_signing($uid, $settings, $identity['user_id']);
		} catch (\Throwable $e) {
			DI::logger()->warning('larpnet_matrix: cross-signing repair failed', ['uid' => $uid, 'exception' => $e]);
			$result = 'skip';
		}
		$stats['checked']++;
		if ($result === 'repaired') {
			$stats['repaired']++;
		}
		if ($result !== 'retry') {
			DI::keyValue()->set('lnm_xs_' . $uid, in_array($result, ['ok', 'repaired'], true) ? 'ok' : (string) time());
		}
	}
	DBA::close($rows);
	return $stats;
}

// ------------------------------------------------------------- handover

/** Local uid for a mxid on our server, or null. */
function larpnet_matrix_uid_for_user_id(string $userId, array $settings): ?int
{
	$suffix = ':' . $settings['server'];
	if ($userId === '' || $userId[0] !== '@' || !str_ends_with($userId, $suffix)) {
		return null;
	}
	$localpart = substr($userId, 1, -strlen($suffix));
	$user = User::getByNickname($localpart, ['uid', 'nickname', 'account_removed', 'blocked']);
	if (!$user || $user['account_removed'] || $user['blocked'] || larpnet_matrix_localpart($user['nickname']) !== $localpart) {
		return null;
	}
	return (int) $user['uid'];
}

/**
 * One cron pass. For every room some standard-mode ("donor") user has keys
 * for in their backup:
 *  - skip unless history_visibility is shared/world_readable (members are
 *    allowed the whole history then) -- invited/joined rooms keep their
 *    per-event visibility, which we can't check from here;
 *  - for every local member who is joined or invited (not left/banned),
 *    put the donor sessions missing from that member's backup into it,
 *    re-encrypted to their backup public key. Invitees too: their client
 *    asks the backup the moment it can't decrypt something, and the keys
 *    need to be there by then.
 * Members without any backup who never opened chat get one first
 * (larpnet_matrix_bootstrap_backup()).
 *
 * Needs only each member's backup PUBLIC key, so own-passphrase (private)
 * members are served too; they just can't be donors. Work is skipped per
 * room while its fingerprint (donor session ids + members + their backup
 * versions) is unchanged, and per donor while their backup etag is.
 */
function larpnet_matrix_keyshare_cron(array $settings): void
{
	if (!larpnet_matrix_escrow_key()) {
		return;
	}
	$started = time();

	// Donor backups: roomId => [sessionId => [donorUid, first_message_index]].
	$rooms = [];
	$donors = [];
	$rows = DBA::select('larpnet-matrix-escrow', ['uid'], ['mode' => LARPNET_MATRIX_MODE_STANDARD, 'state' => LARPNET_MATRIX_STATE_ACTIVE]);
	while ($row = DBA::fetch($rows)) {
		$uid = (int) $row['uid'];
		$identity = larpnet_matrix_identity($uid, $settings);
		if (!$identity) {
			continue;
		}
		$backup = larpnet_matrix_backup_info($uid, $settings);
		if (!$backup || !$backup['count']) {
			continue;
		}
		$index = larpnet_matrix_keyshare_donor_index($uid, $settings, $backup);
		if ($index === null) {
			continue;
		}
		$donors[$uid] = ['user_id' => $identity['user_id'], 'backup' => $backup];
		foreach ($index as $roomId => $sessions) {
			foreach ($sessions as $sessionId => $firstIndex) {
				$best = $rooms[$roomId][$sessionId] ?? null;
				if (!$best || $firstIndex < $best[1]) {
					$rooms[$roomId][$sessionId] = [$uid, $firstIndex];
				}
			}
		}
	}
	DBA::close($rows);

	$stats = ['rooms' => 0, 'users' => 0, 'sessions' => 0, 'bootstrapped' => 0];
	$privateKeys = [];
	$backups = [];
	foreach ($rooms as $roomId => $sessions) {
		if (time() - $started > LARPNET_MATRIX_KEYSHARE_TIME_BUDGET) {
			break; // the rest next tick; fingerprints make finished rooms cheap
		}
		try {
			larpnet_matrix_keyshare_room($settings, $roomId, $sessions, $donors, $privateKeys, $backups, $stats);
		} catch (\Throwable $e) {
			// One bad room must not stop the others.
			DI::logger()->warning('larpnet_matrix: keyshare room failed', ['room' => $roomId, 'exception' => $e]);
		}
	}

	// App-made accounts without cross-signing (see larpnet_matrix_repair_cross_signing()).
	$xs = larpnet_matrix_repair_cross_signing_cron($settings, $started);
	$stats['xsign_repaired'] = $xs['repaired'];

	if ($stats['sessions'] || $stats['bootstrapped'] || $stats['xsign_repaired']) {
		DI::logger()->notice('larpnet_matrix: keyshare pass', $stats + ['seconds' => time() - $started]);
	}
}

/**
 * roomId => [sessionId => first_message_index] of a donor's backup, cached
 * by backup version + etag (the etag changes whenever keys are added).
 */
function larpnet_matrix_keyshare_donor_index(int $uid, array $settings, array $backup): ?array
{
	$cacheKey = 'lnm_ks_d_' . $uid;
	$cached = DI::keyValue()->get($cacheKey);
	$tag = $backup['version'] . '/' . $backup['etag'];
	if (is_array($cached) && ($cached['tag'] ?? null) === $tag && $backup['etag'] !== '') {
		return $cached['rooms'];
	}
	$res = larpnet_matrix_server_request($uid, $settings, 'GET', '/room_keys/keys?version=' . rawurlencode($backup['version']));
	if (!$res || !$res['ok']) {
		return null;
	}
	$index = [];
	foreach ($res['body']['rooms'] ?? [] as $roomId => $room) {
		foreach ($room['sessions'] ?? [] as $sessionId => $data) {
			$index[$roomId][$sessionId] = (int) ($data['first_message_index'] ?? 0);
		}
	}
	DI::keyValue()->set($cacheKey, ['tag' => $tag, 'rooms' => $index]);
	return $index;
}

function larpnet_matrix_keyshare_room(array $settings, string $roomId, array $sessions, array $donors, array &$privateKeys, array &$backups, array &$stats): void
{
	$anyDonor = (int) array_values($sessions)[0][0];
	$enc = rawurlencode($roomId);

	$visibility = larpnet_matrix_server_request($anyDonor, $settings, 'GET', '/rooms/' . $enc . '/state/m.room.history_visibility');
	if (!$visibility || !$visibility['ok'] || !in_array($visibility['body']['history_visibility'] ?? '', ['shared', 'world_readable'], true)) {
		return;
	}
	$members = larpnet_matrix_server_request($anyDonor, $settings, 'GET', '/rooms/' . $enc . '/members');
	if (!$members || !$members['ok']) {
		return;
	}

	$recipients = [];
	foreach ($members['body']['chunk'] ?? [] as $event) {
		$membership = $event['content']['membership'] ?? '';
		$userId = (string) ($event['state_key'] ?? '');
		if (!in_array($membership, ['join', 'invite'], true)) {
			continue;
		}
		$uid = larpnet_matrix_uid_for_user_id($userId, $settings);
		if ($uid !== null) {
			$recipients[$uid] = $userId;
		}
	}
	ksort($recipients);
	if (!$recipients) {
		return;
	}

	foreach ($recipients as $uid => $userId) {
		if (!array_key_exists($uid, $backups)) {
			$backups[$uid] = larpnet_matrix_backup_info($uid, $settings);
			// A refusal (a client exists, private mode...) is re-checked daily, not every tick.
			$noBootKey = 'lnm_ks_nb_' . $uid;
			if (!$backups[$uid] && time() - (int) DI::keyValue()->get($noBootKey) > 86400) {
				$backups[$uid] = larpnet_matrix_bootstrap_backup($uid, $settings, $userId);
				if ($backups[$uid]) {
					$stats['bootstrapped']++;
				} else {
					DI::keyValue()->set($noBootKey, time());
				}
			}
		}
	}

	$ids = array_keys($sessions);
	sort($ids);
	$fingerprint = hash('sha256', json_encode([
		$ids,
		array_map(fn ($uid) => $backups[$uid]['version'] ?? null, array_combine(array_keys($recipients), array_keys($recipients))),
	]));
	// key-value.k is varbinary(50).
	$fpKey = 'lnm_ks_r_' . substr(hash('sha256', $roomId), 0, 40);
	if (DI::keyValue()->get($fpKey) === $fingerprint) {
		return;
	}
	$stats['rooms']++;

	$complete = true;
	$donorData = [];
	foreach ($recipients as $uid => $userId) {
		$backup = $backups[$uid];
		if (!$backup) {
			continue; // no backup, and not one we may create: their own client will
		}
		$have = larpnet_matrix_server_request($uid, $settings, 'GET', '/room_keys/keys/' . $enc . '?version=' . rawurlencode($backup['version']));
		if (!$have || (!$have['ok'] && $have['code'] !== 404)) {
			$complete = false;
			continue;
		}
		$present = $have['ok'] ? ($have['body']['sessions'] ?? []) : [];

		$put = [];
		foreach ($sessions as $sessionId => [$donorUid, $firstIndex]) {
			if ($donorUid === $uid) {
				continue;
			}
			if (isset($present[$sessionId]) && (int) ($present[$sessionId]['first_message_index'] ?? PHP_INT_MAX) <= $firstIndex) {
				continue;
			}
			$plain = larpnet_matrix_keyshare_donor_session($settings, $donorUid, $donors[$donorUid], $roomId, $sessionId, $privateKeys, $donorData);
			if ($plain === null) {
				$complete = false;
				continue;
			}
			$put[$sessionId] = [
				'first_message_index' => $plain['first_message_index'],
				'forwarded_count'     => $plain['forwarded_count'] + 1,
				'is_verified'         => false,
				'session_data'        => larpnet_matrix_backup_encrypt($plain['session'], $backup['public_key']),
			];
		}
		if (!$put) {
			continue;
		}
		$res = larpnet_matrix_server_request($uid, $settings, 'PUT', '/room_keys/keys/' . $enc . '?version=' . rawurlencode($backup['version']), ['sessions' => $put]);
		if (!$res || !$res['ok']) {
			$complete = false;
			DI::logger()->warning('larpnet_matrix: keyshare PUT failed', ['uid' => $uid, 'room' => $roomId, 'code' => $res['code'] ?? null]);
			continue;
		}
		$stats['users']++;
		$stats['sessions'] += count($put);
		DI::logger()->info('larpnet_matrix: keyshare handed over room keys', ['uid' => $uid, 'room' => $roomId, 'sessions' => count($put)]);
	}

	if ($complete) {
		DI::keyValue()->set($fpKey, $fingerprint);
	}
}

/**
 * Decrypted session from a donor's backup: {session, first_message_index,
 * forwarded_count}. Fetches the donor's room once per pass and unlocks the
 * donor's backup key once per pass.
 */
function larpnet_matrix_keyshare_donor_session(array $settings, int $donorUid, array $donor, string $roomId, string $sessionId, array &$privateKeys, array &$donorData): ?array
{
	if (!array_key_exists($donorUid, $privateKeys)) {
		$privateKeys[$donorUid] = larpnet_matrix_backup_private_key($donorUid, $settings, $donor['user_id'], $donor['backup']);
	}
	if (!$privateKeys[$donorUid]) {
		return null;
	}
	$k = $donorUid . "\n" . $roomId;
	if (!array_key_exists($k, $donorData)) {
		$res = larpnet_matrix_server_request($donorUid, $settings, 'GET', '/room_keys/keys/' . rawurlencode($roomId) . '?version=' . rawurlencode($donor['backup']['version']));
		$donorData[$k] = $res && $res['ok'] ? ($res['body']['sessions'] ?? []) : [];
	}
	$entry = $donorData[$k][$sessionId] ?? null;
	$session = is_array($entry) ? larpnet_matrix_backup_decrypt($entry['session_data'] ?? [], $privateKeys[$donorUid]) : null;
	if (!$session || empty($session['session_key'])) {
		return null;
	}
	return [
		'session'             => $session,
		'first_message_index' => (int) ($entry['first_message_index'] ?? 0),
		'forwarded_count'     => (int) ($entry['forwarded_count'] ?? 0),
	];
}
