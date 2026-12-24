<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Model;

use Friendica\Model\LarpnetSso;
use Friendica\Module\LarpnetSso as SsoModule;
use PHPUnit\Framework\TestCase;

class LarpnetSsoTest extends TestCase
{
	/** The raw r||s signature (Apple's client secret JWT) must verify after turning it back into DER. */
	public function testDerToRawSignatureRoundTrip(): void
	{
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		$pub = openssl_pkey_get_details($key)['key'];

		for ($i = 0; $i < 20; $i++) {
			$data = 'payload ' . $i;
			$this->assertTrue(openssl_sign($data, $der, $key, OPENSSL_ALGO_SHA256));

			$raw = LarpnetSso::derToRawSignature($der);
			$this->assertSame(64, strlen($raw));
			$this->assertSame(1, openssl_verify($data, self::rawToDer($raw), $pub, OPENSSL_ALGO_SHA256));
		}
	}

	/** Apple's .p8 pasted in the admin form, however the browser/editor mangled it. */
	public function testNormalizePrivateKey(): void
	{
		$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		openssl_pkey_export($key, $pem);
		$this->assertStringContainsString('BEGIN PRIVATE KEY', $pem);

		$body  = trim(preg_replace('/-----[^-]+-----/', '', $pem));
		$lines = explode("\n", $body);

		$pastes = [
			'as is'          => $pem,
			'no begin/end'   => $body,
			'one line'       => implode('', $lines),
			'CRLF'           => str_replace("\n", "\r\n", $pem),
			'CR only'        => str_replace("\n", "\r", $pem),
			'indented'       => "  " . str_replace("\n", "\n\t ", $pem),
			'literal \\n'   => str_replace("\n", '\n', $pem),
			'nbsp + zwsp'    => "\u{00A0}" . str_replace("\n", "\u{200B}\n", $pem) . "\u{00A0}",
		];

		foreach ($pastes as $name => $paste) {
			$clean = LarpnetSso::normalizePrivateKey($paste);
			$this->assertNotNull($clean, $name);
			$this->assertSame(openssl_pkey_get_details($key)['key'], openssl_pkey_get_details(openssl_pkey_get_private($clean))['key'], $name);
		}

		$this->assertNull(LarpnetSso::normalizePrivateKey('-----BEGIN PRIVATE KEY-----'));
	}

	public function testDecodeIdToken(): void
	{
		$payload = rtrim(strtr(base64_encode(json_encode(['sub' => '123', 'email' => 'a@b.pl', 'email_verified' => 'true'])), '+/', '-_'), '=');
		$claims  = LarpnetSso::decodeIdToken('eyJhbGciOiJSUzI1NiJ9.' . $payload . '.sig');
		$this->assertSame('123', $claims['sub']);
		$this->assertSame('true', $claims['email_verified']);
	}

	public function testDecodeIdTokenMalformed(): void
	{
		$this->expectException(\RuntimeException::class);
		LarpnetSso::decodeIdToken('nope');
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('returnPaths')]
	public function testSafeReturnPath(string $in, string $out): void
	{
		$this->assertSame($out, SsoModule::safeReturnPath($in));
	}

	public static function returnPaths(): array
	{
		return [
			'oauth'          => ['oauth/authorize?client_id=x&redirect_uri=pl.larpnet%3A%2F%2Foauth', 'oauth/authorize?client_id=x&redirect_uri=pl.larpnet%3A%2F%2Foauth'],
			'leading slash'  => ['/network', 'network'],
			'protocol rel'   => ['//evil.example/x', 'evil.example/x'],
			'absolute'       => ['https://evil.example/', ''],
			'javascript'     => ['javascript:alert(1)', ''],
			'backslash'      => ['\\evil.example', ''],
			'newline'        => ["network\r\nLocation: x", ''],
			'empty'          => ['', ''],
			'login page'     => ['login', ''],
			'sso loop'       => ['sso/google', ''],
		];
	}

	private static function rawToDer(string $raw): string
	{
		$int = function (string $b): string {
			$b = ltrim($b, "\x00");
			if ($b === '' || (ord($b[0]) & 0x80)) {
				$b = "\x00" . $b;
			}
			return "\x02" . chr(strlen($b)) . $b;
		};
		$seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
		return "\x30" . chr(strlen($seq)) . $seq;
	}

	public function testBouncePageEscapesUrlAndRefreshes(): void
	{
		$html = \Friendica\Module\LarpnetSso::bouncePage('https://example.org/sso/apple/callback?resume=a"b&c=1');
		self::assertStringContainsString('http-equiv="refresh" content="0;url=https://example.org/sso/apple/callback?resume=a&quot;b&amp;c=1"', $html);
		self::assertStringNotContainsString('a"b', $html);
		self::assertStringContainsString('src="https://example.org/view/theme/larpnet/img/larpnet-192.png"', $html);
	}
}
