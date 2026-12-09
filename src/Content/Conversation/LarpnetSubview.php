<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Content\Conversation;

use Friendica\Content\Conversation\Entity\UserDefinedChannel;
use Friendica\Content\Post\Entity\PostMedia;
use Friendica\Database\DBA;
use Friendica\Model\Contact;

/**
 * larpnet: subviews of the Larpnet tab (community/local).
 *
 * - '' (default): posts started on Larpnet, as before.
 * - 'all': also the threads where a Larpnet user replied to a post from outside Larpnet.
 * - a channel id: one of the viewer's own channels (/settings/channels), applied to the
 *   posts started on Larpnet.
 *
 * Friendica's own channel queries run on `post-engagement`, which only keeps recent public
 * posts, so they can't filter the Larpnet feed (old posts, "Only Larpnet" posts). The channel
 * settings are turned into conditions on `uri-id` here instead, for the community query.
 */
class LarpnetSubview
{
	public const ALL = 'all';

	/**
	 * Media type bits of a channel (1 image, 2 video, 4 audio) to `post-media` types
	 */
	private const MEDIA_TYPES = [
		1 => [PostMedia::TYPE_IMAGE],
		2 => [PostMedia::TYPE_VIDEO, PostMedia::TYPE_HLS],
		4 => [PostMedia::TYPE_AUDIO],
	];

	/**
	 * Condition on `uri-id` (the thread's starting post) for the given channel.
	 * Languages and the size limits of a channel are not used.
	 *
	 * @param UserDefinedChannel $channel
	 * @param int                $uid     Viewer
	 * @return array
	 */
	public static function getCondition(UserDefinedChannel $channel, int $uid): array
	{
		$condition = [];

		$circle = (int) $channel->circle;
		if ($circle === UserDefinedChannel::CIRCLE_FOLLOWING) {
			$condition = ["`uri-id` IN (SELECT `uri-id` FROM `post` WHERE `author-id` IN (SELECT `pid` FROM `account-user-view` WHERE `uid` = ? AND `rel` IN (?, ?)))", $uid, Contact::SHARING, Contact::FRIEND];
		} elseif ($circle === UserDefinedChannel::CIRCLE_FOLLOWERS) {
			$condition = ["`uri-id` IN (SELECT `uri-id` FROM `post` WHERE `author-id` IN (SELECT `pid` FROM `account-user-view` WHERE `uid` = ? AND `rel` IN (?, ?)))", $uid, Contact::FOLLOWER, Contact::FRIEND];
		} elseif ($circle > 0) {
			$condition = ["`uri-id` IN (SELECT `uri-id` FROM `post` WHERE `author-id` IN (SELECT `pid` FROM `group_member` INNER JOIN `account-user-view` ON `group_member`.`contact-id` = `account-user-view`.`id` WHERE `gid` = ? AND `account-user-view`.`uid` = ?))", $circle, $uid];
		}

		$includeTags = self::splitTags($channel->includeTags);
		if ($includeTags) {
			$condition = DBA::mergeConditions($condition, array_merge(["`uri-id` IN (SELECT `uri-id` FROM `post-tag` INNER JOIN `tag` ON `tag`.`id` = `post-tag`.`tid` WHERE `post-tag`.`type` = 1 AND `name` IN (" . self::placeholders($includeTags) . "))"], $includeTags));
		}

		$excludeTags = self::splitTags($channel->excludeTags);
		if ($excludeTags) {
			$condition = DBA::mergeConditions($condition, array_merge(["NOT `uri-id` IN (SELECT `uri-id` FROM `post-tag` INNER JOIN `tag` ON `tag`.`id` = `post-tag`.`tid` WHERE `post-tag`.`type` = 1 AND `name` IN (" . self::placeholders($excludeTags) . "))"], $excludeTags));
		}

		$mediaTypes = [];
		foreach (self::MEDIA_TYPES as $bit => $types) {
			if ((int) $channel->mediaType & $bit) {
				$mediaTypes = array_merge($mediaTypes, $types);
			}
		}
		if ($mediaTypes) {
			$condition = DBA::mergeConditions($condition, array_merge(["`uri-id` IN (SELECT `uri-id` FROM `post-media` WHERE `type` IN (" . self::placeholders($mediaTypes) . "))"], $mediaTypes));
		}

		foreach (self::splitWords((string) $channel->fullTextSearch) as [$word, $exclude]) {
			$like      = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
			$condition = DBA::mergeConditions($condition, ["`uri-id` " . ($exclude ? 'NOT ' : '') . "IN (SELECT `uri-id` FROM `post-content` WHERE `title` LIKE ? OR `body` LIKE ?)", $like, $like]);
		}

		return $condition;
	}

	/**
	 * Words of a channel's search text: [word, excluded]. Every word must be in the post, a word
	 * starting with "-" must not be. Quotes keep a phrase together; the other full-text search
	 * operators are dropped. "tag:x" is searched as "#x".
	 *
	 * @param string $search
	 * @return array<int, array{0: string, 1: bool}>
	 */
	public static function splitWords(string $search): array
	{
		$words = [];
		preg_match_all('/(-?)"([^"]+)"|(\S+)/u', $search, $matches, PREG_SET_ORDER);
		foreach ($matches as $match) {
			if (!empty($match[3])) {
				$exclude = str_starts_with($match[3], '-');
				$word    = trim($match[3], '+-~<>()*"');
				if (str_starts_with(mb_strtolower($word), 'tag:')) {
					$word = '#' . mb_substr($word, 4);
				}
			} else {
				$exclude = $match[1] === '-';
				$word    = trim($match[2]);
			}
			if (in_array(mb_strtolower($word), ['', '#', 'and', 'or', 'not'])) {
				continue;
			}
			$words[] = [$word, $exclude];
		}
		return $words;
	}

	private static function splitTags(?string $tags): array
	{
		return array_values(array_filter(array_map(fn ($tag): string => trim($tag, " \t#"), explode(',', mb_strtolower((string) $tags)))));
	}

	private static function placeholders(array $values): string
	{
		return implode(', ', array_fill(0, count($values), '?'));
	}
}
