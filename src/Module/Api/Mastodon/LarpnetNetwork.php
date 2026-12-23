<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module\Api\Mastodon;

use Friendica\App\Arguments;
use Friendica\App\BaseURL;
use Friendica\AppHelper;
use Friendica\Content\ContactSelector;
use Friendica\Content\Feature;
use Friendica\Content\GroupManager;
use Friendica\Content\PagesManager;
use Friendica\Content\Widget;
use Friendica\Core\L10n;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Contact;
use Friendica\Model\Item;
use Friendica\Model\Post;
use Friendica\Model\User;
use Friendica\Module\Api\ApiResponse;
use Friendica\Module\BaseApi;
use Friendica\Module\Conversation\Timeline;
use Friendica\Util\DateTimeFormat;
use Friendica\Util\Profiler;
use Psr\Log\LoggerInterface;

/**
 * larpnet: the apps' home tab ("Strona główna") with the tabs and the sidebar of the web's
 * /network page.
 *
 * GET /api/v1/larpnet/network?view=<view>&filter=<filter>&max_id=&min_id=&since_id=&limit=
 *
 * view, as the web tabs (`Content\Conversation\Factory\Network`):
 *   activity   Latest activity, threads ordered by their newest comment (the web default)
 *   received   Latest posts, ordered by when they arrived here
 *   created    Latest creation, ordered by when they were written
 *   personal   Posts that mention or involve you
 *   bookmarked Your bookmarked (starred) posts
 *
 * filter, one sidebar entry, as listed by GET /api/v1/larpnet/network/filters:
 *   circle:<id>        threads from the contacts of a circle (Circles)
 *   contact:<id>       threads of one group or page, a user contact id (Groups, Pages)
 *   archive:<YYYY-MM>  threads that arrived in that month (Archives)
 *   network:<network>  threads from one protocol (Protocols)
 *   accounttype:<type> person|organisation|news|community|relay (Account Types)
 *   search:<term>      threads with a saved search's tag (#term) or words (Saved Searches)
 *   folder:<name>      posts you filed in a folder (Saved Folders)
 *   channel:<code>     a channel, system or your own (Channels); ordered by its own rules, view ignored
 * `circle=<id>` (the first app builds) is the same as `filter=circle:<id>`.
 *
 * Same query as `Module\Conversation\Network::getItems()` (the `network-thread(-circle)-view`
 * views, threads only); channels go through `Module\Conversation\Timeline`, as the Mastodon list
 * timeline does. The cursors are status ids (uri-id), as in every other timeline, so the apps
 * page the same way everywhere: the server looks up the order date of that thread.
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

	private const ACCOUNT_TYPES = [
		'person'       => 'Persons',
		'organisation' => 'Organisations',
		'news'         => 'News',
		'community'    => 'Groups',
		'relay'        => 'Relays',
	];

	public function __construct(
		private readonly Timeline $timeline,
		private readonly GroupManager $groupManager,
		private readonly PagesManager $pagesManager,
		\Friendica\Factory\Api\Mastodon\Error $errorFactory,
		AppHelper $appHelper,
		L10n $l10n,
		BaseURL $baseUrl,
		Arguments $args,
		LoggerInterface $logger,
		Profiler $profiler,
		ApiResponse $response,
		array $server,
		array $parameters = [],
	) {
		parent::__construct($errorFactory, $appHelper, $l10n, $baseUrl, $args, $logger, $profiler, $response, $server, $parameters);
	}

	protected function rawContent(array $request = []): never
	{
		$this->checkAllowedScope(self::SCOPE_READ);
		$uid = self::getCurrentUserID();

		if (($this->parameters['action'] ?? '') === 'filters') {
			$this->earlyJsonExit(['sections' => $this->sections($uid)]);
		}

		$request = $this->getRequest([
			'view'     => 'activity',
			'filter'   => '',
			'circle'   => 0,
			'max_id'   => 0,
			'since_id' => 0,
			'min_id'   => 0,
			'limit'    => 20,
		], $request);

		$view   = isset(self::VIEWS[$request['view']]) ? $request['view'] : 'activity';
		$order  = self::VIEWS[$view];
		$limit  = min(max((int) $request['limit'], 1), 40);
		$filter = (string) $request['filter'];
		if ($filter === '' && (int) $request['circle']) {
			$filter = 'circle:' . (int) $request['circle'];
		}
		[$filterType, $filterValue] = array_pad(explode(':', $filter, 2), 2, '');

		if ($filterType === 'channel') {
			$uriIds = $this->channelItems($uid, $filterValue, $limit, (int) $request['min_id'] ?: (int) $request['since_id'] ?: null, (int) $request['max_id'] ?: null);
			$this->respond($uid, $uriIds, $view, $filter, $limit, false);
		}

		$condition = ['uid' => $uid];
		if ($view === 'personal') {
			$condition['mention'] = true;
		} elseif ($view === 'bookmarked') {
			$condition['starred'] = true;
		}

		$circle    = 0;
		$condition = $this->filterCondition($uid, $filterType, $filterValue, $condition, $circle);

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

		$items  = DBA::select($circle ? 'network-thread-circle-view' : 'network-thread-view', ['uri-id'], $condition, $params);
		$uriIds = array_column(DBA::toArray($items), 'uri-id');

		$this->respond($uid, $uriIds, $view, $filter, $limit, $ascending);
	}

	/**
	 * The sidebar filters as conditions on the network thread views, as `Network::getItems()`
	 * and the web widgets' target pages apply them.
	 */
	private function filterCondition(int $uid, string $type, string $value, array $condition, int &$circle): array
	{
		switch ($type) {
			case '':
				return $condition;

			case 'circle':
				$circle = (int) $value;
				if (!DBA::exists('group', ['id' => $circle, 'uid' => $uid, 'deleted' => false])) {
					$this->notFound();
				}
				return DBA::mergeConditions($condition, ["`contact-id` IN (SELECT `contact-id` FROM `group_member` WHERE `gid` = ?)", $circle]);

			case 'contact':
				// Groups and pages: the web links to contact/<id>/conversations, the threads of that contact.
				if (!DBA::exists('contact', ['id' => (int) $value, 'uid' => $uid])) {
					$this->notFound();
				}
				return DBA::mergeConditions($condition, ['contact-id' => (int) $value]);

			case 'archive':
				if (!preg_match('/^(\d{4})-(\d{2})$/', $value, $m) || $m[2] < 1 || $m[2] > 12) {
					$this->notFound();
				}
				$start = DateTimeFormat::convert($value . '-01 00:00:00', 'UTC', $this->appHelper->getTimeZone());
				$end   = DateTimeFormat::convert(date('Y-m-d', strtotime($value . '-01 +1 month')) . ' 00:00:00', 'UTC', $this->appHelper->getTimeZone());
				return DBA::mergeConditions($condition, ["`received` >= ? AND `received` < ?", $start, $end]);

			case 'network':
				return DBA::mergeConditions($condition, ['network' => $value]);

			case 'accounttype':
				$accountType = User::getAccountTypeByString($value);
				if ($accountType === null) {
					$this->notFound();
				}
				return DBA::mergeConditions($condition, ['contact-type' => $accountType]);

			case 'search':
				$term = trim($value);
				if ($term === '') {
					$this->notFound();
				}
				if (str_starts_with($term, '#')) {
					return DBA::mergeConditions($condition, [
						"`uri-id` IN (SELECT `uri-id` FROM `tag-search-view` WHERE `name` = ?)", ltrim($term, '#'),
					]);
				}
				$like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
				return DBA::mergeConditions($condition, [
					"`uri-id` IN (SELECT `uri-id` FROM `post-content` WHERE `body` LIKE ? OR `title` LIKE ?)", $like, $like,
				]);

			case 'folder':
				return DBA::mergeConditions($condition, [
					"`uri-id` IN (SELECT `uri-id` FROM `category-view` WHERE `uid` = ? AND `type` = ? AND `name` = ?)", $uid, Post\Category::FILE, $value,
				]);
		}

		$this->notFound();
	}

	/** A channel's threads, as the Mastodon list timeline (`channel:<code>`) gets them. */
	private function channelItems(int $uid, string $code, int $limit, ?int $min, ?int $max): array
	{
		if (!in_array($code, array_column($this->channelEntries($uid, false), 'code'))) {
			$this->notFound();
		}

		return array_column($this->timeline->getChannelItemsForAPI($code, $uid, $limit, $min, $max), 'uri-id');
	}

	private function respond(int $uid, array $uriIds, string $view, string $filter, int $limit, bool $ascending): never
	{
		$statuses = [];
		$ids      = [];
		foreach (array_unique($uriIds) as $uriId) {
			try {
				$statuses[] = DI::mstdnStatus()->createFromUriId($uriId, $uid);
				$ids[]      = (int) $uriId;
			} catch (\Throwable $th) {
				$this->logger->info('Post not fetchable', ['uri-id' => $uriId, 'uid' => $uid, 'error' => $th]);
			}
		}

		if ($ascending) {
			$statuses = array_reverse($statuses);
			$ids      = array_reverse($ids);
		}

		// Not by the smallest/largest id like the other timelines: here the order is by date, so
		// the next page starts after the last thread shown and the previous one before the first.
		if ($ids) {
			$query   = ['view' => $view, 'limit' => $limit] + ($filter !== '' ? ['filter' => $filter] : []);
			$command = $this->baseUrl . '/' . $this->args->getCommand();
			$next    = $command . '?' . http_build_query($query + ['max_id' => end($ids)]);
			$prev    = $command . '?' . http_build_query($query + ['min_id' => reset($ids)]);
			$this->response->setHeader('<' . $next . '>; rel="next", <' . $prev . '>; rel="prev"', 'Link');
		}

		$this->earlyJsonExit($statuses);
	}

	/**
	 * The web /network sidebar for this user: the widgets they have enabled
	 * (Settings > Features, "Network Widgets"), in their widget order, with the web's labels.
	 * Each item's `filter` goes to `?filter=`.
	 */
	private function sections(int $uid): array
	{
		$order = json_decode((string) DI::pConfig()->get($uid, 'feature', 'widgetorder')) ?: [
			Feature::CIRCLES, Feature::GROUPS, Feature::PAGES, Feature::ARCHIVE, Feature::NETWORKS,
			Feature::ACCOUNTS, Feature::CHANNELS, Feature::SEARCHES, Feature::FOLDERS,
		];

		$sections = [];
		foreach ($order as $widget) {
			if (!Feature::isEnabled($uid, $widget)) {
				continue;
			}
			$section = match ($widget) {
				Feature::CIRCLES  => $this->section('circles', 'Circles', $this->circleItems($uid), $this->baseUrl . '/circle'),
				Feature::GROUPS   => $this->section('groups', 'Groups', $this->contactItems($this->groupManager->getList($uid, true, true, true))),
				Feature::PAGES    => $this->section('pages', 'Pages', $this->contactItems($this->pagesManager->getList($uid, true, true, true))),
				Feature::ARCHIVE  => $this->section('archive', 'Archives', $this->archiveItems($uid)),
				Feature::NETWORKS => $this->section('networks', 'Protocols', $this->networkItems($uid)),
				Feature::ACCOUNTS => $this->section('accounttypes', 'Account Types', $this->accountTypeItems()),
				Feature::CHANNELS => $this->section('channels', 'Channels', $this->channelItemsList($uid), $this->baseUrl . '/settings/channels'),
				Feature::SEARCHES => $this->section('searches', 'Saved Searches', $this->searchItems($uid)),
				Feature::FOLDERS  => $this->section('folders', 'Saved Folders', $this->folderItems($uid)),
				default           => null,
			};
			if ($section) {
				$sections[] = $section;
			}
		}

		return $sections;
	}

	private function section(string $key, string $title, array $items, ?string $manageUrl = null): ?array
	{
		if (!$items && !$manageUrl) {
			return null;
		}

		return ['key' => $key, 'title' => $this->l10n->t($title), 'items' => $items, 'manage_url' => $manageUrl];
	}

	private function item(string $filter, string $title, ?string $avatar = null): array
	{
		return ['filter' => $filter, 'title' => $title, 'avatar' => $avatar];
	}

	private function circleItems(int $uid): array
	{
		$items  = [];
		$circles = DBA::select('group', ['id', 'name'], ['uid' => $uid, 'deleted' => false, 'cid' => null], ['order' => ['name']]);
		while ($circle = DBA::fetch($circles)) {
			$items[] = $this->item('circle:' . $circle['id'], $circle['name']);
		}
		DBA::close($circles);

		return $items;
	}

	private function contactItems(array $contacts): array
	{
		$items = [];
		foreach ($contacts as $contact) {
			$items[] = $this->item('contact:' . $contact['id'], $contact['name'], Contact::getMicro($contact));
		}

		return $items;
	}

	/** Months from the first post to now, newest first, as the web's Archives widget (5 years by default). */
	private function archiveItems(int $uid): array
	{
		$first = Item::firstPostDate($uid, false);
		if (!$first) {
			return [];
		}

		$years  = (int) DI::pConfig()->get($uid, 'system', 'archive_visible_years', 5);
		$cutoff = max(substr((string) $first, 0, 7), (intval(DateTimeFormat::localNow('Y')) - $years) . '-01');
		$month  = DateTimeFormat::localNow('Y-m');

		$items = [];
		while ($month >= $cutoff) {
			$items[] = $this->item('archive:' . $month, $this->l10n->formatDateTimeByPattern($month . '-01', 'LLLL yyyy'));
			$month   = date('Y-m', strtotime($month . '-01 -1 month'));
		}

		return $items;
	}

	/** Protocols of the user's contacts; the web shows the widget only with two or more. */
	private function networkItems(int $uid): array
	{
		$networks  = Widget::unavailableNetworks();
		$query     = "`uid` = ? AND NOT `deleted` AND `network` != '' AND NOT `network` IN (" . substr(str_repeat('?, ', count($networks)), 0, -2) . ')';
		$rows      = DBA::select('contact', ['network'], array_merge([$query, $uid], $networks), ['group_by' => ['network'], 'order' => ['network']]);

		$items = [];
		while ($row = DBA::fetch($rows)) {
			$items[] = $this->item('network:' . $row['network'], ContactSelector::networkToName($row['network']));
		}
		DBA::close($rows);

		return count($items) < 2 ? [] : $items;
	}

	private function accountTypeItems(): array
	{
		$items = [];
		foreach (self::ACCOUNT_TYPES as $type => $label) {
			$items[] = $this->item('accounttype:' . $type, $this->l10n->t($label));
		}

		return $items;
	}

	/** System channels and the user's own, as the web's Channels widget, without the five tabs and the community streams (the apps have those as tabs). */
	private function channelEntries(int $uid, bool $onlyEnabled = true): array
	{
		$enabled = $onlyEnabled ? DI::pConfig()->get($uid, 'system', 'enabled_timelines', []) : [];

		$entries = [];
		foreach (DI::ChannelFactory()->getTimelines($uid) as $channel) {
			if (empty($enabled) || in_array($channel->code, $enabled)) {
				$entries[] = ['code' => (string) $channel->code, 'label' => $channel->label];
			}
		}
		foreach (DI::userDefinedChannel()->selectByUid($uid) as $channel) {
			if (empty($enabled) || in_array($channel->code, $enabled)) {
				$entries[] = ['code' => (string) $channel->code, 'label' => $channel->label];
			}
		}

		return $entries;
	}

	private function channelItemsList(int $uid): array
	{
		$items = [];
		foreach ($this->channelEntries($uid) as $entry) {
			$items[] = $this->item('channel:' . $entry['code'], $entry['label']);
		}

		return $items;
	}

	private function searchItems(int $uid): array
	{
		$items    = [];
		$searches = DBA::select('search', ['term'], ['uid' => $uid], ['order' => ['term']]);
		while ($search = DBA::fetch($searches)) {
			$items[] = $this->item('search:' . $search['term'], $search['term']);
		}
		DBA::close($searches);

		return $items;
	}

	private function folderItems(int $uid): array
	{
		$items = [];
		foreach (Post\Category::getArray($uid, Post\Category::FILE) as $folder) {
			$items[] = $this->item('folder:' . $folder, $folder);
		}

		return $items;
	}

	private function notFound(): never
	{
		$this->logAndJsonError(404, $this->errorFactory->RecordNotFound());
	}
}
