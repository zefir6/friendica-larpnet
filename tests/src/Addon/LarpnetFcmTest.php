<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Test\src\Addon;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../addon/larpnet_fcm/larpnet_fcm.php';

/**
 * larpnet: recognising FCM's "token from another Firebase project" answer, which
 * larpnet_fcm_send_message() retries through the legacy project during a migration.
 */
class LarpnetFcmTest extends TestCase
{
	public function testSenderMismatchFromDetails(): void
	{
		self::assertTrue(larpnet_fcm_is_sender_mismatch([
			'code'    => 403,
			'message' => 'SenderId mismatch',
			'status'  => 'PERMISSION_DENIED',
			'details' => [[
				'@type'     => 'type.googleapis.com/google.firebase.fcm.v1.FcmError',
				'errorCode' => 'SENDER_ID_MISMATCH',
			]],
		]));
	}

	public function testSenderMismatchFromMessageOnly(): void
	{
		self::assertTrue(larpnet_fcm_is_sender_mismatch(['code' => 403, 'message' => 'SenderId mismatch', 'status' => 'PERMISSION_DENIED']));
	}

	public function testOtherErrorsAreFinal(): void
	{
		self::assertFalse(larpnet_fcm_is_sender_mismatch([
			'code'    => 404,
			'message' => 'Requested entity was not found.',
			'status'  => 'NOT_FOUND',
			'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']],
		]));
		self::assertFalse(larpnet_fcm_is_sender_mismatch(['code' => 403, 'message' => 'Permission denied', 'status' => 'PERMISSION_DENIED']));
		self::assertFalse(larpnet_fcm_is_sender_mismatch([]));
	}
}
