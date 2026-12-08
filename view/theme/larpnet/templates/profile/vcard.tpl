{{*
  * Copyright (C) 2010-2024, the Friendica project
  * SPDX-FileCopyrightText: 2010-2024 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
<div class="vcard h-card widget">

	<div id="profile-photo-wrapper">
		<a class="vcard-anchor" href="{{$picture_dest_url}}" style="position: relative;">
			<img class="photo u-photo" src="{{$profile.photo}}" alt="{{$profile.name}}" />
			{{if $change_profile_picture_text }}
				<div id="change-profile-picture">{{$change_profile_picture_text}}</div>
			{{/if}}
		</a>
	</div>

	{{* The short information which will appended to the second navbar by scrollspy *}}
	<div id="vcard-short-info-wrapper" style="display: none;">
		<div id="vcard-short-info" class="media" style="display: none">
			<div id="vcard-short-photo-wrapper" class="pull-left">
				<img class="media-object" src="{{$profile.photo}}" alt="{{$profile.name}}"></a>
			</div>

			<div id="vcard-short-desc" class="media-body">
				<h4 class="media-heading">{{$profile.name}}</h4>
				{{if $profile.addr}}<div class="vcard-short-addr">{{$profile.addr}}</div>{{/if}}
			</div>
		</div>
	</div>

	<div class="panel-body">
		<div class="profile-header">
			<h3 class="fn p-name" dir="auto">{{$profile.name}}</h3>

			{{if $profile.addr}}<div class="p-addr">{{include file="sub/punct_wrap.tpl" text=$profile.addr}}</div>
			{{/if}}

			{{if $profile.about}}<div class="title" dir="auto">{{$profile.about nofilter}}</div>{{/if}}

			{{if $account_type}}<div class="account-type">({{$account_type}})</div>{{/if}}
		</div>

		{{* Set only on your own card, and not while you view it as somebody else *}}
		{{if $change_profile_picture_text}}
			<div class="profile-edit-row">
				<a id="profile-card-edit-link" class="btn btn-default btn-sm" href="settings/profile">
					<i class="ri ri-pencil-line" aria-hidden="true"></i> {{$edit_profile}}
				</a>
			</div>
		{{/if}}

		{{* Moved up here (was at the very bottom of the card) so the friend
		    count is one of the first things seen on a profile -- Facebook
		    surfaces this prominently near the top, this card used to bury
		    it below everything else. *}}
		{{if $contact_block}}
			<nav class="widget" id="widget-contacts">
				{{$contact_block nofilter}}
			</nav>
		{{/if}}

		{{* Chat first and the only filled button: it's the action people come
		    to a profile for. The rest are secondary (btn-default). The Atom
		    feed is a small link under the buttons, not a button of its own. *}}
		{{if $follow_link || $unfollow_link || $wallmessage_link || $matrix_chat_link}}
			<div id="profile-extra-links">
				{{if $matrix_chat_link}}
					<div id="matrix-chat-link-button">
						{{* Opens the floating chat popup (js/matrix-chat-widget.js) when it's
						    available, instead of navigating away to the full chat page --
						    href is kept as a plain-navigation fallback if it isn't (JS
						    disabled, or chat not configured for this deployment). *}}
						<a id="matrix-chat-link" class="btn btn-labeled btn-primary" href="{{$matrix_chat_link}}" onclick="if (window.openMatrixChat) { event.preventDefault(); openMatrixChat('{{$profile.nickname}}'); }">
							<span><i class="ri ri-message-3-line"></i></span>
							<span>{{$matrix_chat}}</span>
						</a>
					</div>
				{{/if}}
				{{if $follow_link || $unfollow_link}}
					<div id="dfrn-request-link-button">
						{{if $unfollow_link}}
							<a id="dfrn-request-link" class="btn btn-labeled btn-default" href="{{$unfollow_link}}">
								<span><i class="ri ri-user-unfollow-line"></i></span>
								<span>{{$unfollow}}</span>
							</a>
						{{else}}
							<a id="dfrn-request-link" class="btn btn-labeled btn-default" href="{{$follow_link}}">
								<span><i class="ri ri-user-add-line"></i></span>
								<span>{{$follow}}</span>
							</a>
						{{/if}}
					</div>
				{{/if}}
				{{if $wallmessage_link}}
					<div id="wallmessage-link-button">
						<button type="button" id="wallmessage-link" class="btn btn-labeled btn-default" onclick="openWallMessage('{{$wallmessage_link}}')">
							<span><i class="ri ri-mail-line"></i></span>
							<span>{{$wallmessage}}</span>
						</button>
					</div>
				{{/if}}
				{{if $network_label}}
					<div id="showgroup-button">
						<a id="showgroup" class="btn btn-labeled btn-default" href="{{$network_url}}">
							<span><i class="ri ri-file-list-3-line"></i></span>
							<span>{{$network_label}}</span>
						</a>
					</div>
				{{/if}}
				{{if $profile.addr && !$is_owner}}
					<div id="jotOpen" class="pull-right">
						<button type="button" id="mention-link" class="action-button btn btn-labeled btn-primary" onclick="openWallMessage('{{$mention_url}}')">
							<i class="ri ri-lg ri-pencil-line"></i>
							<span>{{$mention_label}}</span>
						</button>
					</div>
				{{/if}}
				{{if $subscribe_feed_link}}
					<a id="subscribe-feed-link" class="profile-feed-link" href="{{$subscribe_feed_link}}">
						<i class="ri ri-rss-line" aria-hidden="true"></i> {{$subscribe_feed}}
					</a>
				{{/if}}
			</div>
		{{/if}}

		{{* Always shown (also logged out / on your own profile, where the
		    buttons above aren't): copies the canonical profile URL. Inline
		    handler rather than theme.js, which Cloudflare can serve stale. *}}
		{{if $profile_url}}
			<div class="profile-copy-link-row">
				<button type="button" class="profile-copy-link" data-url="{{$profile_url}}" data-done="{{$copy_link_done}}" title="{{$profile_url}}"
					onclick="var b=this,s=b.querySelector('span'),t=s.textContent;navigator.clipboard.writeText(b.dataset.url).then(function(){s.textContent=b.dataset.done;b.classList.add('is-copied');setTimeout(function(){s.textContent=t;b.classList.remove('is-copied')},1500)})">
					<i class="ri ri-link" aria-hidden="true"></i> <span>{{$copy_link}}</span>
				</button>
			</div>
		{{/if}}

		<div class="clear"></div>

		{{if $location}}
			<div class="location detail">
				<span class="location-label icon"><i class="ri ri-map-pin-line" title="{{$location}}"></i></span>
				<span class="adr">
					{{if $profile.address}}<p class="street-address p-street-address">{{$profile.address nofilter}}</p>
					{{/if}}
					{{if $profile.location}}<p class="p-location">{{$profile.location}}</p>{{/if}}
				</span>
			</div>
		{{/if}}

		{{if $profile.xmpp}}
			<div class="xmpp">
				<span class="xmpp-label icon"><i class="ri ri-chat-3-line" title="{{$xmpp}}"></i></span>
				<span class="xmpp-data"><a href="xmpp:{{$profile.xmpp}}" rel="me" target="_blank" rel="noopener noreferrer">{{include file="sub/punct_wrap.tpl" text=$profile.xmpp}}</a></span>
			</div>
		{{/if}}

		{{if $profile.matrix}}
			<div class="matrix">
				<span class="matrix-label icon"><i class="ri ri-grid-line" title="{{$matrix}}"></i></span>
				<span class="matrix-data"><a href="matrix:{{$profile.matrix}}" rel="me" target="_blank" rel="noopener noreferrer">{{include file="sub/punct_wrap.tpl" text=$profile.matrix}}</a></span>
			</div>
		{{/if}}

		{{if $profile.upubkey}}<div class="key u-key" style="display:none;">{{$profile.upubkey}}</div>{{/if}}

		{{if $contacts}}<div class="contacts" style="display:none;">{{$contacts}}</div>{{/if}}

		{{if $updated}}<div class="updated" style="display:none;">{{$updated}}</div>{{/if}}

		{{if $homepage}}
			<div class="homepage detail">
				<span class="homepage-label icon"><i class="ri ri-external-link-line" title="{{$homepage}}"></i></span>
				<span class="homepage-url u-url"><a href="{{$profile.homepage}}" rel="me" target="_blank" rel="noopener noreferrer">{{include file="sub/punct_wrap.tpl" text=$profile.homepage}}</a>{{if $profile.homepage_verified}}
					<span title="{{$homepage_verified}}">✔</span>{{/if}}</span>
			</div>
		{{/if}}

		{{if $about}}<dl class="about" style="display:none;">
				<dt class="about-label">{{$about}}</dt>
				<dd class="x-network">{{$profile.about nofilter}}</dd>
		</dl>{{/if}}

		{{include file="diaspora_vcard.tpl"}}
	</div>
</div>
