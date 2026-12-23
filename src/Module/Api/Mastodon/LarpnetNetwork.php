<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Api\Mastodon;

use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Module\BaseApi;

/**
 * larpnet: the apps' home tab ("Strona główna") with the filters of the web's /network page.
 *
 * GET /api/v1/larpnet/network?view=<view>&circle=<id>&max_id=&min_id=&since_id=&limit=
 *
 * view, as the web tabs (`Content\Conversation\Factory\Network`):
 *   activity   Latest activity, threads ordered by their newest comment (the web default)
 *   received   Latest posts, ordered by when they arrived here
 *   created    Latest creation, ordered by when they were written
 *   personal   Posts that mention or involve you
 *   bookmarked Your bookmarked (starred) posts
 * circle: only threads from the contacts of that circle (`/api/v1/lists` ids), as the web's
 * Circles widget.
 *
 * Same query as `Module\Conversation\Network::getItems()` (the `network-thread(-circle)-view`
 * views, threads only). The cursors are status ids (uri-id), as in every other timeline, so the
 * apps page the same way everywhere: the server looks up the order date of that thread.
 */
class LarpnetNetwork extends BaseApi
{
	private const VIEWS = [
		'activity'   => 'commented',
		'received'   => 'received',
		'created'    => 'created',
		'personal'   => 'commented',
		'bookmarked' => 'commented',
	];

	protected function rawContent(array $request = []): never
	{
		$this->checkAllowedScope(self::SCOPE_READ);
		$uid = self::getCurrentUserID();

		$request = $this->getRequest([
			'view'     => 'activity',
			'circle'   => 0,
			'max_id'   => 0,
			'since_id' => 0,
			'min_id'   => 0,
			'limit'    => 20,
		], $request);

		$view  = isset(self::VIEWS[$request['view']]) ? $request['view'] : 'activity';
		$order = self::VIEWS[$view];
		$limit = min(max((int) $request['limit'], 1), 40);

		$condition = ['uid' => $uid];
		if ($view === 'personal') {
			$condition['mention'] = true;
		} elseif ($view === 'bookmarked') {
			$condition['starred'] = true;
		}

		$circle = (int) $request['circle'];
		if ($circle) {
			if (!DBA::exists('group', ['id' => $circle, 'uid' => $uid, 'deleted' => false])) {
				$this->logAndJsonError(404, $this->errorFactory->RecordNotFound());
			}
			$condition = DBA::mergeConditions($condition, ["`contact-id` IN (SELECT `contact-id` FROM `group_member` WHERE `gid` = ?)", $circle]);
		}

		$ascending = false;
		foreach (['max_id' => '<', 'since_id' => '>', 'min_id' => '>'] as $key => $operator) {
			$cursor = (int) $request[$key];
			if (!$cursor) {
				continue;
			}
			$thread = DBA::selectFirst('post-thread-user', [$order], ['uid' => $uid, 'uri-id' => $cursor]);
			if (!DBA::isResult($thread)) {
				// A thread that is gone (deleted, hidden): fall back to its id, which follows creation.
				$condition = DBA::mergeConditions($condition, ["`uri-id` $operator ?", $cursor]);
			} else {
				$condition = DBA::mergeConditions($condition, ["(`$order` $operator ? OR (`$order` = ? AND `uri-id` $operator ?))", $thread[$order], $thread[$order], $cursor]);
			}
			if ($key === 'min_id' && empty($request['max_id'])) {
				$ascending = true;
			}
		}

		$params = [
			'order' => $ascending ? [$order, 'uri-id'] : [$order => true, 'uri-id' => true],
			'limit' => $limit,
		];

		$items    = DBA::select($circle ? 'network-thread-circle-view' : 'network-thread-view', ['uri-id'], $condition, $params);
		$statuses = [];
		$seen     = [];
		$ids      = [];
		while ($item = DBA::fetch($items)) {
			if (isset($seen[$item['uri-id']])) {
				continue;
			}
			$seen[$item['uri-id']] = true;
			try {
				$statuses[] = DI::mstdnStatus()->createFromUriId($item['uri-id'], $uid);
				$ids[]      = (int) $item['uri-id'];
			} catch (\Throwable $th) {
				$this->logger->info('Post not fetchable', ['uri-id' => $item['uri-id'], 'uid' => $uid, 'error' => $th]);
			}
		}
		DBA::close($items);

		if ($ascending) {
			$statuses = array_reverse($statuses);
			$ids      = array_reverse($ids);
		}

		// Not by the smallest/largest id like the other timelines: here the order is by date, so
		// the next page starts after the last thread shown and the previous one before the first.
		if ($ids) {
			$query   = ['view' => $view, 'limit' => $limit] + ($circle ? ['circle' => $circle] : []);
			$command = $this->baseUrl . '/' . $this->args->getCommand();
			$next    = $command . '?' . http_build_query($query + ['max_id' => end($ids)]);
			$prev    = $command . '?' . http_build_query($query + ['min_id' => reset($ids)]);
			$this->response->setHeader('<' . $next . '>; rel="next", <' . $prev . '>; rel="prev"', 'Link');
		}

		$this->earlyJsonExit($statuses);
	}
}
