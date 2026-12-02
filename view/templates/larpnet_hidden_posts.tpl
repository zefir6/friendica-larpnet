{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: posts you hid, src/Module/LarpnetHiddenPosts.php *}}
<div class="generic-page-wrapper" id="larpnet-hidden-posts">
	<h2>{{$title}}</h2>
	<p class="help-block">{{$desc}}</p>
	{{if $posts}}
	<ul class="media-list">
		{{foreach $posts as $post}}
		<li class="media" style="margin-bottom: 1em;">
			<div class="media-left"><img class="media-object img-circle" src="{{$post.avatar}}" alt="" width="40" height="40"></div>
			<div class="media-body">
				<strong>{{$post.author}}</strong> <small class="text-muted">{{$post.date}}{{if $post.comment}} · {{$commentlabel}}{{/if}}</small>
				<p style="margin: .25em 0;">{{$post.excerpt}}</p>
				<form action="hidden-posts/{{$post.uriid}}/show" method="post" style="display: inline;">
					<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
					<button type="submit" class="btn btn-primary btn-sm">{{$show}}</button>
				</form>
				<a href="{{$post.link}}" class="btn btn-link btn-sm">{{$open}}</a>
			</div>
		</li>
		{{/foreach}}
	</ul>
	{{else}}
	<p>{{$empty}}</p>
	{{/if}}
</div>
