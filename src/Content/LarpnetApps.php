<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Content;

/**
 * Store links of the native Larpnet apps. Here rather than in the theme's
 * theme.php because module templates (login.tpl) are rendered before the theme
 * file is loaded; theme.php's LARPNET_* constants point here.
 */
final class LarpnetApps
{
	public const APP_STORE_ID = '6809194485';
	public const IOS_URL      = 'https://apps.apple.com/pl/app/larpnet/id6809194485';
	// Not public on Google Play yet: the testing opt-in, same link as info.larpnet.pl.
	public const ANDROID_URL = 'https://play.google.com/apps/testing/pl.larpnet.android';

	/**
	 * @return array{android: string, ios: string} for templates
	 */
	public static function links(): array
	{
		return ['android' => self::ANDROID_URL, 'ios' => self::IOS_URL];
	}
}
