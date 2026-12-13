<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Api\Mastodon\Timelines;

use Friendica\App\Arguments;
use Friendica\App\BaseURL;
use Friendica\AppHelper;
use Friendica\Core\Config\Capability\IManageConfigValues;
use Friendica\Core\L10n;
use Friendica\Core\Protocol;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Item;
use Friendica\Model\Post;
use Friendica\Module\Api\ApiResponse;
use Friendica\Module\BaseApi;
use Friendica\Module\Conversation\Community;
use Friendica\Network\HTTPException;
use Friendica\Object\Api\Mastodon\TimelineOrderByTypes;
use Friendica\Util\Profiler;
use Psr\Log\LoggerInterface;
use Friendica\Content\Post\Entity\PostMedia;
use Friendica\Content\Conversation\LarpnetSubview;

/**
 * @see https://docs.joinmastodon.org/methods/timelines/
 */
class PublicTimeline extends BaseApi
{
	public function __construct(private readonly IManageConfigValues $config, \Friendica\Factory\Api\Mastodon\Error $errorFactory, AppHelper $appHelper, L10n $l10n, BaseURL $baseUrl, Arguments $args, LoggerInterface $logger, Profiler $profiler, ApiResponse $response, array $server, array $parameters = [])
	{
		parent::__construct($errorFactory, $appHelper, $l10n, $baseUrl, $args, $logger, $profiler, $response, $server, $parameters);
	}
	/**
	 * @throws HTTPException\InternalServerErrorException
	 */
	protected function rawContent(array $request = [])
	{
		$request = $this->getRequest([
			'max_id'          => null,  // Return results older than id
			'since_id'        => null,  // Return results newer than id
			'min_id'          => null,  // Return results immediately newer than id
			'limit'           => 20,    // Maximum number of results to return. Defaults to 20.
			'local'           => false, // Show only local statuses? Defaults to false.
			'remote'          => false, // Show only remote statuses? Defaults to false.
			'only_media'      => false, // Show only statuses with media attached? Defaults to false.
			'with_muted'      => false, // Pleroma extension: return activities by muted (not by blocked!) users.
			'exclude_replies' => true,  // Don't show comments
			'friendica_order' => TimelineOrderByTypes::ID, // Sort order options (defaults to ID)
			'larpnet_subview' => '',    // larpnet: subview of the local timeline, see LarpnetSubview
		], $request);

		if ($this->config->get('system', 'community_page_style') == Community::DISABLED) {
			$this->earlyJsonExit([]);
		}

		if ($this->authRequired($request)) {
			$this->checkAllowedScope(BaseApi::SCOPE_READ);
		}

		$uid = self::getCurrentUserID();

		$condition = [
			'gravity' => [Item::GRAVITY_PARENT, Item::GRAVITY_COMMENT],
			'network' => Protocol::FEDERATED, 'author-blocked' => false, 'author-hidden' => false,
		];

		// larpnet: "all" subview of the Larpnet tab -- also threads from outside Larpnet that a
		// Larpnet user replied to. Its own query, the timeline views only hold the origin posts.
		if ($request['local'] && $request['larpnet_subview'] === LarpnetSubview::ALL) {
			$this->larpnetAllThreads($request, $uid);
		}

		$condition = $this->addPagingConditions($request, $condition);
		$params    = $this->buildOrderAndLimitParams($request);

		if ($request['local']) {
			// larpnet: SERVER_ONLY ("Larpnet only") posts are visible to everyone on this
			// server (see Item::SERVER_ONLY), so the local/community timeline includes them
			// alongside PUBLIC ones -- unlike the federated public timeline below, which must
			// never expose SERVER_ONLY posts off-instance.
			$condition = DBA::mergeConditions($condition, ['private' => [Item::PUBLIC, Item::SERVER_ONLY], 'origin' => true]);
		} else {
			$condition = DBA::mergeConditions($condition, ['private' => Item::PUBLIC, 'uid' => 0]);
		}

		// larpnet: one of the user's channels as a subview of the local timeline
		$subview = (string) $request['larpnet_subview'];
		if ($request['local'] && $uid && ctype_digit($subview) && DI::userDefinedChannel()->existsById((int) $subview, $uid)) {
			$condition = DBA::mergeConditions($condition, LarpnetSubview::getCondition(DI::userDefinedChannel()->selectById((int) $subview, $uid), $uid));
		}

		if ($request['remote']) {
			if ($request['exclude_replies']) {
				$condition = DBA::mergeConditions($condition, ["NOT `uri-id` IN (SELECT `uri-id` FROM `post-user` WHERE `origin` AND `post-user`.`uri-id` = `post-timeline-thread-view`.`uri-id`)"]);
			} else {
				$condition = DBA::mergeConditions($condition, ["NOT `uri-id` IN (SELECT `uri-id` FROM `post-user` WHERE `origin` AND `post-user`.`uri-id` = `post-timeline-view`.`uri-id`)"]);
			}
		}

		if ($request['only_media']) {
			$condition = DBA::mergeConditions($condition, [
				"`uri-id` IN (SELECT `uri-id` FROM `post-media` WHERE `type` IN (?, ?, ?))",
				PostMedia::TYPE_AUDIO, PostMedia::TYPE_IMAGE, PostMedia::TYPE_VIDEO, PostMedia::TYPE_HLS,
			]);
		}

		if ($request['exclude_replies']) {
			$condition = DBA::mergeConditions($condition, ['gravity' => Item::GRAVITY_PARENT]);
		}

		if ($request['local']) {
			$items = Post::selectLocalTimelineForUser($uid, ['uri-id'], $condition, $params);
		} elseif ($request['exclude_replies']) {
			$items = Post::selectTimelineThreadForUser($uid, ['uri-id'], $condition, $params);
		} else {
			$items = Post::selectTimelineForUser($uid, ['uri-id'], $condition, $params);
		}

		$statuses = [];
		while ($item = Post::fetch($items)) {
			try {
				$status = DI::mstdnStatus()->createFromUriId($item['uri-id'], $uid);
				$this->updateBoundaries($status, $item, $request['friendica_order']);
				$statuses[] = $status;
			} catch (\Throwable $th) {
				$this->logger->info('Post not fetchable', ['uri-id' => $item['uri-id'], 'uid' => $uid, 'error' => $th]);
			}
		}

		DBA::close($items);

		if (!empty($request['min_id'])) {
			$statuses = array_reverse($statuses);
		}

		$this->setPaginationLinkHeader($request['friendica_order'] != TimelineOrderByTypes::ID);
		$this->earlyJsonExit($statuses);
	}

	/**
	 * larpnet: the "all" subview -- every public or "Only Larpnet" thread with a post or a reply
	 * written on Larpnet, paged by the thread's id like the local timeline.
	 */
	private function larpnetAllThreads(array $request, int $uid): never
	{
		$where = [
			"`post-user`.`origin` AND NOT `post-user`.`deleted` AND `post-user`.`private` IN (?, ?) AND `post-user`.`gravity` IN (?, ?)
			AND EXISTS(SELECT `uri-id` FROM `post` WHERE `post`.`uri-id` = `post-user`.`parent-uri-id` AND NOT `post`.`deleted` AND `post`.`private` IN (?, ?))",
			Item::PUBLIC, Item::SERVER_ONLY, Item::GRAVITY_PARENT, Item::GRAVITY_COMMENT, Item::PUBLIC, Item::SERVER_ONLY,
		];

		if ($uid) {
			$where = DBA::mergeConditions($where, ["NOT `post-user`.`parent-uri-id` IN (SELECT `uri-id` FROM `post-user` WHERE `uid` = ? AND `hidden`)", $uid]);
		}

		foreach (['max_id' => '<', 'since_id' => '>', 'min_id' => '>'] as $key => $operator) {
			if (!empty($request[$key])) {
				$where = DBA::mergeConditions($where, ["`post-user`.`parent-uri-id` $operator ?", (int) $request[$key]]);
			}
		}

		$sql = "SELECT DISTINCT `post-user`.`parent-uri-id` AS `uri-id`
			FROM `post-user` INNER JOIN `post-origin` ON `post-origin`.`id` = `post-user`.`id`
			WHERE " . array_shift($where) . "
			ORDER BY `uri-id` " . (!empty($request['min_id']) ? 'ASC' : 'DESC') . "
			LIMIT ?";

		$items    = DBA::p($sql, ...array_merge($where, [min(max((int) $request['limit'], 1), 40)]));
		$statuses = [];
		while ($item = DBA::fetch($items)) {
			try {
				$status = DI::mstdnStatus()->createFromUriId($item['uri-id'], $uid);
				$this->updateBoundaries($status, $item, TimelineOrderByTypes::ID);
				$statuses[] = $status;
			} catch (\Throwable $th) {
				$this->logger->info('Post not fetchable', ['uri-id' => $item['uri-id'], 'uid' => $uid, 'error' => $th]);
			}
		}
		DBA::close($items);

		if (!empty($request['min_id'])) {
			$statuses = array_reverse($statuses);
		}

		$this->setPaginationLinkHeader(false);
		$this->earlyJsonExit($statuses);
	}

	private function authRequired(array $request): bool
	{
		if ($this->config->get('system', 'block_public') || $this->config->get('system', 'community_page_style') == Community::DISABLED_VISITOR) {
			return true;
		}

		if ($request['local'] && $this->config->get('system', 'community_page_style') == Community::GLOBAL) {
			return true;
		}

		if ($request['remote'] && $this->config->get('system', 'community_page_style') == Community::LOCAL) {
			return true;
		}

		return false;
	}
}
