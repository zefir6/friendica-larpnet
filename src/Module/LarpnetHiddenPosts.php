<?php

// Copyright (C) 2010-2026, the Friendica project
// SPDX-FileCopyrightText: 2010-2026 the Friendica project
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Friendica\Module;

use Friendica\BaseModule;
use Friendica\Content\Text\BBCode;
use Friendica\Core\Renderer;
use Friendica\Database\DBA;
use Friendica\DI;
use Friendica\Model\Post;
use Friendica\Network\HTTPException;
use Friendica\Util\DateTimeFormat;

/**
 * larpnet: posts you hid ("Remove locally" on someone else's post), with "Show again".
 *
 *   GET  /hidden-posts                     the list (newest first), linked from the user menu
 *   POST /hidden-posts/{uriId}/show        show it again (form on the list)
 *   POST /hidden-posts/item/{id}/show      same, by item id -- the "Undo" right after hiding
 *                                          (view/theme/larpnet/js/textedit.js), answers JSON
 *
 * Hiding only sets `post-user.hidden` / `post-thread-user.hidden` for you (Item::deleteForUser
 * no longer deletes your copy of someone else's post), so showing it again just clears them.
 */
class LarpnetHiddenPosts extends BaseModule
{
	private const LIMIT = 100;

	protected function post(array $request = [])
	{
		$uid = DI::userSession()->getLocalUserId();
		if (!$uid) {
			throw new HTTPException\ForbiddenException();
		}

		$uriId = (int) ($this->parameters['uriId'] ?? 0);
		if (!empty($this->parameters['id'])) {
			$item  = Post::selectFirst(['uri-id'], ['id' => (int) $this->parameters['id']]);
			$uriId = (int) ($item['uri-id'] ?? 0);
		} else {
			BaseModule::checkFormSecurityTokenRedirectOnError('/hidden-posts', 'larpnet_hidden_posts');
		}
		if ($uriId) {
			self::show($uriId, $uid);
		}

		if (!empty($this->parameters['id'])) {
			$this->earlyJsonExit(['shown' => (bool) $uriId]);
		}
		DI::sysmsg()->addInfo($this->t('The post is shown again.'));
		DI::baseUrl()->redirect('hidden-posts');
	}

	public static function show(int $uriId, int $uid): void
	{
		Post\User::update($uriId, $uid, ['hidden' => false]);
		Post\ThreadUser::update($uriId, $uid, ['hidden' => false]);
	}

	protected function content(array $request = []): string
	{
		$uid = DI::userSession()->getLocalUserId();
		if (!$uid) {
			DI::baseUrl()->redirect('login');
		}

		$rows  = DBA::select('post-user', ['uri-id'], ['uid' => $uid, 'hidden' => true], ['order' => ['received' => true], 'limit' => self::LIMIT]);
		$posts = [];
		while ($row = DBA::fetch($rows)) {
			$post = Post::selectFirst(
				['uri-id', 'guid', 'title', 'body', 'author-name', 'author-link', 'author-avatar', 'created', 'plink', 'gravity', 'deleted'],
				['uri-id' => $row['uri-id']],
			);
			if (!$post || $post['deleted']) {
				continue;
			}
			$text    = trim(BBCode::toPlaintext($post['title'] ? $post['title'] . "\n" . $post['body'] : $post['body'], false));
			$posts[] = [
				'uriid'   => $post['uri-id'],
				'author'  => $post['author-name'],
				'avatar'  => $post['author-avatar'],
				'link'    => 'display/' . $post['guid'],
				'date'    => DateTimeFormat::local($post['created'], 'Y-m-d H:i'),
				'excerpt' => mb_strlen($text) > 200 ? mb_substr($text, 0, 200) . '…' : $text,
				'comment' => $post['gravity'] == \Friendica\Model\Item::GRAVITY_COMMENT,
			];
		}
		DBA::close($rows);

		return Renderer::replaceMacros(Renderer::getMarkupTemplate('larpnet_hidden_posts.tpl'), [
			'$title'               => $this->t('Hidden posts'),
			'$desc'                => $this->t('Posts and comments you removed from your stream ("Remove locally"). Only you don\'t see them; you can show them again.'),
			'$empty'               => $this->t('You haven\'t hidden anything.'),
			'$show'                => $this->t('Show again'),
			'$open'                => $this->t('Open post'),
			'$commentlabel'        => $this->t('Comment'),
			'$posts'               => $posts,
			'$form_security_token' => BaseModule::getFormSecurityToken('larpnet_hidden_posts'),
		]);
	}
}
