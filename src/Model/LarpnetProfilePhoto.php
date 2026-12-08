<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Model;

use Friendica\DI;

/**
 * larpnet: keeps the "Profile Photos" album to the pictures people chose
 * (tester feedback 2026-12): after a crop, the uncropped upload it was cut
 * from is removed. Module\Settings\Profile\Photo\Crop calls this.
 */
class LarpnetProfilePhoto
{
	/**
	 * @param array  $baseImage The photo row the crop was made from
	 * @param string $uncropped Its resource id, '' when nothing was cut out of it
	 */
	public static function removeUncropped(array $baseImage, string $uncropped, int $uid): void
	{
		if ($uncropped === '' || $baseImage['photo-type'] != Photo::USER_AVATAR || $baseImage['album'] != DI::l10n()->t(Photo::PROFILE_PHOTOS)) {
			return;
		}
		// Never the current profile picture.
		Photo::delete(['resource-id' => $uncropped, 'uid' => $uid, 'profile' => false]);
	}
}
