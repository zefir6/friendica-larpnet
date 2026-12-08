{{*
  * Copyright (C) 2010-2024, the Friendica project
  * SPDX-FileCopyrightText: 2010-2024 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* we have modified the navmenu (look at function larpnet_remote_nav() ) to have remote links. *}}
{{if $userinfo}}
	<header>
		{{* {{$langselector}} *}}

		<div id="site-location" aria-hidden="true">{{$sitelocation}}</div>
		<div id="banner" class="hidden-sm hidden-xs">
			<a href="{{if $nav.community}}{{$nav.community.0}}{{else}}{{$baseurl}}{{/if}}" aria-hidden="true">
				<div id="logo-img" aria-label="{{$home}}"></div>
			</a>
		</div>
	</header>
	<nav id="topbar-first" class="topbar" role="menubar">
		<div class="container">
			<div class="col-lg-12 col-md-12 col-sm-12 col-xs-12 no-padding">
				<!-- div for navbar width-->
				<!-- Brand and toggle get grouped for better mobile display -->
				<div class="topbar-nav">

					{{* Buttons for the mobile view *}}
					{{* Mobile user menu dropdown button *}}
					<button type="button" class="navbar-toggle offcanvas-right-toggle pull-right"
						aria-controls="offcanvasUsermenu" aria-haspopup="true">
						<span class="sr-only">Toggle navigation</span>
						<i class="ri ri-more-2-line ri-fw ri-lg" aria-hidden="true"></i>
					</button>
					<button type="button" class="navbar-toggle collapsed pull-right" data-toggle="collapse"
						data-target="#search-mobile" aria-expanded="false" aria-controls="search-mobile">
						<span class="sr-only">Toggle Search</span>
						<i class="ri ri-search-line ri-fw ri-lg" aria-hidden="true"></i>
					</button>
					{{* Mobile left menu dropdown button *}}
					<button type="button" id="mobile-left-menu" class="navbar-toggle collapsed pull-left visible-sm visible-xs"
						data-toggle="offcanvas" data-target="aside" aria-haspopup="true">
						<span class="sr-only">Toggle navigation</span>
						<i class="ri ri-menu-line ri-fw ri-lg" aria-hidden="true"></i>
					</button>

					{{* Left section of the NavBar with navigation shortcuts/icons *}}
					<ul class="nav navbar-left">
						<li class="sr-only">
							<button class="sr-only" onclick="document.getElementById('content').scrollIntoView(); document.getElementById('content').focus();">{{$skip}}</button>
						</li>
						<li class="sr-only">
							<a class="sr-only" href="{{$baseurl}}">{{$home}}</a>
						</li>
						{{if $nav.community}}
							<li class="nav-segment">
								<a accesskey="c" class="nav-menu {{$sel.community}}" href="{{$nav.community.0}}"
									data-toggle="tooltip" data-viewport="#topbar-first" aria-label="{{$nav.community.3}}" title="{{$nav.community.3}}"><span class="nav-icon"><i
										class="ri ri-lg ri-team-line ri-fw" aria-hidden="true"></i></span><span class="nav-menu-label hidden-xs hidden-sm hidden-md">{{$nav.community.4}}</span></a>
							</li>
						{{/if}}

						{{if $nav.channel}}
							<li class="nav-segment">
								<a accesskey="l" class="nav-menu {{$sel.channel}}" href="{{$nav.channel.0}}"
									data-toggle="tooltip" data-viewport="#topbar-first" aria-label="{{$nav.channel.3}}" title="{{$nav.channel.3}}"><span class="nav-icon"><i
										class="ri ri-lg ri-newspaper-line ri-fw" aria-hidden="true"></i></span></a>
							</li>
						{{/if}}

						{{if $nav.home}}
							<li class="nav-segment">
								<a accesskey="p" class="nav-menu {{$sel.home}}" href="{{$nav.home.0}}" data-toggle="tooltip" data-viewport="#topbar-first"
									aria-label="{{$nav.home.3}}" title="{{$nav.home.3}}"><span class="nav-icon"><i class="ri ri-lg ri-user-3-line ri-fw"
										aria-hidden="true"></i><span id="home-update"
										class="nav-home-badge badge nav-notification"></span></span><span class="nav-menu-label hidden-xs hidden-sm hidden-md">{{$nav.home.4}}</span></a>
							</li>
						{{/if}}

						{{if $nav.network}}
							<li class="nav-segment">
								<a accesskey="n" class="nav-menu {{$sel.network}}" href="{{$nav.network.0}}"
									data-toggle="tooltip" data-viewport="#topbar-first" aria-label="{{$nav.network.3}}" title="{{$nav.network.3}}"><span class="nav-icon"><i
										class="ri ri-lg ri-home-5-line ri-fw" aria-hidden="true"></i><span id="net-update"
										class="nav-network-badge badge nav-notification"></span></span><span class="nav-menu-label hidden-xs hidden-sm hidden-md">{{$nav.network.4}}</span></a>
							</li>
						{{/if}}

						{{if $nav.directory}}
							<li class="nav-segment hidden-xs">
								<a accesskey="d" id="nav-directory-link" href="{{$nav.directory.0}}" data-toggle="tooltip" data-viewport="#topbar-first"
									aria-label="{{$nav.directory.1}}" title="{{$nav.directory.1}}"
									class="nav-menu {{$sel.directory}} {{$nav.directory.2}}"><span class="nav-icon"><i
										class="ri ri-node-tree ri-lg ri-fw"></i></span><span class="nav-menu-label hidden-xs hidden-sm hidden-md">{{$nav.directory.4}}</span></a>
							</li>
						{{/if}}

						{{* larpnet: calendar, media, contacts and global are icons that grow their label on hover or
						keyboard focus (.nav-expand in style.css). With all labels always on, the row was
						too wide for the bar and its last entry wrapped out of sight. *}}
						{{if $nav.calendar}}
							<li class="nav-segment hidden-xs">
								<a accesskey="e" id="nav-calendar-link" href="{{$nav.calendar.0}}"
									aria-label="{{$nav.calendar.1}}" class="nav-menu nav-expand {{$sel.calendar}}"><span class="nav-icon"><i
										class="ri ri-lg ri-calendar-2-line ri-fw" aria-hidden="true"></i></span><span class="nav-menu-label">{{$nav.calendar.1}}</span></a>
							</li>
						{{/if}}

						{{if $nav.larpnet_media}}
							<li class="nav-segment hidden-xs">
								<a id="nav-media-link" href="{{$nav.larpnet_media.0}}"
									aria-label="{{$nav.larpnet_media.1}}" class="nav-menu nav-expand {{$sel.larpnet_media}}"><span class="nav-icon"><i
										class="ri ri-lg ri-image-line ri-fw" aria-hidden="true"></i></span><span class="nav-menu-label">{{$nav.larpnet_media.1}}</span></a>
							</li>
						{{/if}}

						{{* larpnet: classic Messages (legacy DMs) only in the user menus below, not in the bar -- chat is the messaging surface *}}

						{{if $nav.contacts}}
							<li class="nav-segment hidden-xs">
								<a accesskey="k" id="nav-contacts-link" href="{{$nav.contacts.0}}"
									aria-label="{{$nav.contacts.1}}"
									class="nav-menu nav-expand {{$sel.contacts}} {{$nav.contacts.2}}"><span class="nav-icon"><i
										class="ri ri-contacts-line ri-lg ri-fw" aria-hidden="true"></i></span><span class="nav-menu-label">{{$nav.contacts.1}}</span></a>
							</li>
						{{/if}}

						{{* larpnet: the global stream, its own entry instead of a tab on the Larpnet page (theme.php) *}}
						{{if $nav.global_community}}
							<li class="nav-segment">
								<a accesskey="g" id="nav-global-link" class="nav-menu nav-expand {{$sel.global_community}}" href="{{$nav.global_community.0}}"
									aria-label="{{$nav.global_community.1}}"><span class="nav-icon"><i
										class="ri ri-lg ri-global-line ri-fw" aria-hidden="true"></i></span><span class="nav-menu-label">{{$nav.global_community.4}}</span></a>
							</li>
						{{/if}}

					</ul>
				</div>

				{{* This is the right part of the NavBar. It includes the search, notifications and the user menu *}}
				<div class="topbar-actions pull-right">
					<ul class="nav">

						{{* The search box *}}
						{{if $nav.search}}
							<li id="search-box" class="hidden-xs">
								<form class="navbar-form" role="search" method="get" action="{{$nav.search.0}}">
									<div class="form-group form-group-search">
										<input accesskey="s" id="nav-search-input-field" class="form-control form-search"
											type="search" name="q" placeholder="{{$search_placeholder}}">
										<button class="btn btn-primary btn-md form-button-search" type="submit">
											<i class="ri ri-search-line" aria-hidden="true"></i>
											<span class="sr-only">{{$nav.search.1}}</span>
										</button>
									</div>
								</form>
							</li>
						{{/if}}

						{{* larpnet: help overlay (js/help-overlay.js); on phones it is in the right-hand menu *}}
						{{if $nav.larpnet_help}}
							<li id="nav-help-overlay" class="nav-segment hidden-xs">
								<button id="nav-help-overlay-btn" class="btn-link" type="button" data-larpnet-help
									aria-haspopup="dialog" aria-label="{{$nav.larpnet_help}}" title="{{$nav.larpnet_help}}"
									data-toggle="tooltip" data-viewport="#topbar-first">
									<span class="nav-icon"><i class="ri ri-question-line ri-lg" aria-hidden="true"></i></span></button>
							</li>
						{{/if}}

						{{* The notifications dropdown - kept in topbar-actions (a flex item that
						never shrinks) rather than the icon row, so it can never be pushed off
						the visible bar the way a wrapping icon row can *}}
						{{if $nav.notifications}}
							<li id="nav-notification" class="nav-segment dropdown">
								<button id="nav-notifications-menu-btn" class="btn-link dropdown-toggle" data-toggle="dropdown"
									type="button" aria-haspopup="true" aria-expanded="false"
									aria-controls="nav-notifications-menu">
									<span class="nav-icon"><span id="notification-update" class="nav-notification-badge badge nav-notification"></span>
									<i class="ri ri-notification-line ri-lg" aria-label="{{$nav.notifications.1}}"></i></span></button>
								{{* The notifications dropdown menu. There are two parts of menu. The second is at the bottom of this file. It is loaded via js. Look at nav-notifications-template *}}
								<ul id="nav-notifications-menu" class="dropdown-menu menu-popup" role="menu"
									aria-labelledby="nav-notifications-menu-btn">
									{{* the following list entry must have the id "nav-notifications-mark-all". Without it this isn't visible. ....strange behavior :-/ *}}
									<li id="nav-notifications-mark-all" class="dropdown-header">
										<div class="arrow"></div>
										<header id="notifications-header">
											<p id="notifications-title">{{$nav.notifications.1}}</p>
											<header id="notifications-subheader">
												<a href="{{$nav.notifications.all.0}}">{{$nav.notifications.all.1}}</a>
												<button role="menuitem" type="button" id="notifications-mark-as-read" class="btn-link"
													onclick="notificationMarkAll();" data-toggle="tooltip">{{$nav.notifications.mark.1}}
												</button>
											</header>
										</header>

									</li>

						<li id="nav-notifications-loading" class="loading" style="font-weight: bold; color: #555; padding-left: 10px;">
								<i class="ri ri-loader-4-line ri-spin" aria-hidden="true" style="vertical-align: middle;"></i> {{$loadingnotifications}}
							</li>
							<li id="nav-notifications-empty" class="empty" style="display: none;">
								<p role="menuitem" class="text-muted text-center"><i>{{$emptynotifications}}</i></p>
							</li>
								</ul>
							</li>
						{{/if}}

						{{* The user dropdown menu *}}
						{{if $userinfo}}
							<li id="nav-user-linkmenu" class="dropdown account nav-menu hidden-xs">
								<button accesskey="u" id="main-menu" class="btn-link dropdown-toggle nav-avatar"
									data-toggle="dropdown" type="button" aria-haspopup="true" aria-expanded="false"
									aria-controls="nav-user-menu">
									<div aria-hidden="true" class="user-title pull-left hidden-xs hidden-sm hidden-md">
										<strong>{{$userinfo.name}}</strong><br>
										{{if $nav.remote}}<span class="truncate">{{$nav.remote}}</span>{{/if}}
									</div>

									<img id="avatar" src="{{$userinfo.icon}}" alt="{{$userinfo.name}}">
									<span class="caret"></span>
								</button>

								{{* The list of available usermenu links *}}
								<ul id="nav-user-menu" class="dropdown-menu pull-right menu-popup" role="menu"
									aria-labelledby="main-menu">
									{{if $nav.remote}}
										{{if $nav.sitename}}
											<li id="nav-sitename" role="menuitem">{{$nav.sitename}}</li>
											<li class="divider"><hr></li>
										{{/if}}
									{{/if}}
									{{if $nav.larpnet_profile}}
										<li>
											<a role="menuitem" id="nav-menu-profile-link" href="{{$nav.larpnet_profile.0}}" title="{{$nav.larpnet_profile.3}}">
												<i class="ri ri-user-3-line ri-fw" aria-hidden="true"></i>
												{{$nav.larpnet_profile.1}}
											</a>
										</li>
										<li class="divider"><hr></li>
									{{/if}}
									{{if $nav.usermenu}}
										<li class="dropdown-header">Skróty</li>
									{{/if}}
									{{foreach $nav.usermenu as $usermenu}}
										<li>
											<a role="menuitem" class="{{$usermenu.2}}" href="{{$usermenu.0}}"
												title="{{$usermenu.3}}">
												<i class="ri {{$usermenu.4}}"></i>
												{{$usermenu.1}}
											</a>
										</li>
									{{/foreach}}
									<li class="divider"><hr></li>
									{{if $nav.notifications || $nav.messages}}
										<li class="dropdown-header">Wiadomości</li>
									{{/if}}
									{{if $nav.notifications}}
										<li>
											<a role="menuitem" href="{{$nav.notifications.all.0}}" title="{{$nav.notifications.1}}">
												<i class="ri ri-notification-line ri-fw" aria-hidden="true"></i>
												{{$nav.notifications.1}}
											</a>
										</li>
									{{/if}}
									{{if $nav.messages}}
										<li>
											<a role="menuitem"
												class="nav-commlink nav-legacy-link {{$nav.messages.2}} {{$sel.messages}}"
												href="{{$nav.messages.0}}" title="{{$nav.messages.3}}">
												<i class="ri ri-mail-line ri-fw" aria-hidden="true"></i>
												{{$nav.messages.1}} <span id="mail-update-li"
													class="nav-mail-badge badge nav-notification"></span>
												<span class="badge nav-legacy-badge">klasyczne</span>
											</a>
										</li>
									{{/if}}
									<li class="divider"><hr></li>
									<li class="dropdown-header">Kontakty</li>
									{{if $nav.contacts}}
										<li>
											<a role="menuitem" id="nav-menu-contacts-link"
												class="nav-link {{$nav.contacts.2}}" href="{{$nav.contacts.0}}"
												title="{{$nav.contacts.3}}">
												<i class="ri ri-contacts-line ri-fw" aria-hidden="true"></i>
												{{$nav.contacts.1}}
											</a>
										</li>
									{{/if}}
									{{if $nav.delegation}}
										<li>
											<a role="menuitem" id="nav-delegation-link"
												class="nav-commlink {{$nav.delegation.2}} {{$sel.delegation}}"
												href="{{$nav.delegation.0}}" title="{{$nav.delegation.3}}">
												<i class="ri ri-flag-line ri-fw" aria-hidden="true"></i> {{$nav.delegation.1}}
											</a>
										</li>
									{{/if}}
									<li>
										<a role="menuitem" id="nav-directory-link" class="nav-link {{$nav.directory.2}}"
											href="{{$nav.directory.0}}" title="{{$nav.directory.3}}">
											<i class="ri ri-node-tree ri-fw" aria-hidden="true"></i>{{$nav.directory.1}}
										</a>
									</li>
									<li class="divider"><hr></li>
									{{* Store links: src/Content/LarpnetApps.php. *}}
									{{if $nav.larpnet_apps}}
									<li class="dropdown-header">Aplikacje</li>
									<li>
										<a role="menuitem" id="nav-android-app-link" class="nav-link"
											href="{{$nav.larpnet_apps.android}}" target="_blank" rel="noopener">
											<i class="ri ri-google-play-line ri-fw" aria-hidden="true"></i> Larpnet na Androida
										</a>
									</li>
									<li>
										<a role="menuitem" id="nav-ios-app-link" class="nav-link"
											href="{{$nav.larpnet_apps.ios}}" target="_blank" rel="noopener">
											<i class="ri ri-apple-line ri-fw" aria-hidden="true"></i> Larpnet na iPhone'a
										</a>
									</li>
									{{/if}}
									{{if $nav.apps}}
										<li>
											<a role="menuitem" id="nav-apps-link" class="nav-link {{$nav.apps.2}}"
												href="{{$nav.apps.0}}" title="{{$nav.apps.3}}">
												<i class="ri ri-puzzle-line ri-fw" aria-hidden="true"></i> {{$nav.apps.1}}
											</a>
										</li>
									{{/if}}
									<li class="divider"><hr></li>
									{{if $nav.help || $nav.settings}}
										<li class="dropdown-header">Ustawienia</li>
									{{/if}}
									{{if $nav.help}}
										<li>
											<a role="menuitem" id="nav-help-link" class="nav-link {{$nav.help.2}}"
												href="{{$nav.help.0}}" title="{{$nav.help.3}}">
												<i class="ri ri-question-mark ri-fw" aria-hidden="true"></i> {{$nav.help.1}}
											</a>
										</li>
									{{/if}}
									{{if $nav.settings}}
										<li>
											<a role="menuitem" id="nav-settings-link" class="nav-link {{$nav.settings.2}}"
												href="{{$nav.settings.0}}" title="{{$nav.settings.3}}">
												<i class="ri ri-settings-3-line ri-fw" aria-hidden="true"></i> {{$nav.settings.1}}
											</a>
										</li>
									{{/if}}
									{{if $nav.admin || $nav.moderation}}
										<li class="dropdown-header">Administracja</li>
									{{/if}}
									{{if $nav.admin}}
										<li>
											<a accesskey="a" role="menuitem" id="nav-admin-link"
												class="nav-link {{$nav.admin.2}}" href="{{$nav.admin.0}}"
												title="{{$nav.admin.3}}"><i class="ri ri-medal-2-fill ri-fw" aria-hidden="true"></i>
												{{$nav.admin.1}}
											</a>
										</li>
									{{/if}}
									{{if $nav.moderation}}
										<li>
											<a accesskey="m" role="menuitem" id="nav-moderation-link"
												class="nav-link {{$nav.moderation.2}}" href="{{$nav.moderation.0}}"
												title="{{$nav.moderation.3}}"><i class="ri ri-shield-user-line ri-fw" aria-hidden="true"></i>
												{{$nav.moderation.1}}
											</a>
										</li>
									{{/if}}
									<li class="divider"><hr></li>
									<li class="dropdown-header">Informacje</li>
									<li>
										<a role="menuitem" id="nav-about-link" class="nav-link {{$nav.about.2}}"
											href="{{$nav.about.0}}" title="{{$nav.about.3}}">
											<i class="ri ri-information-line ri-fw" aria-hidden="true"></i> {{$nav.about.1}}
										</a>
									</li>
									{{if $nav.tos}}
										<li>
											<a role="menuitem" id="nav-tos-link" class="nav-link {{$nav.tos.2}}"
												href="{{$nav.tos.0}}" title="{{$nav.tos.3}}"><i class="ri ri-file-text-line"
													aria-hidden="true"></i> {{$nav.tos.1}}
											</a>
										</li>
									{{/if}}
									<li class="divider"><hr></li>
									{{if $nav.logout}}
										<li>
											<a role="menuitem" id="nav-logout-link"
												class="nav-link {{$nav.logout.2}}" href="{{$nav.logout.0}}"
												title="{{$nav.logout.3}}"><i class="ri ri-logout-box-line ri-fw" aria-hidden="true"></i>
												{{$nav.logout.1}}
											</a>
										</li>
									{{else}}
										<li>
											<a role="menuitem" id="nav-login-link"
												class="nav-login-link {{$nav.login.2}}" href="{{$nav.login.0}}"
												title="{{$nav.login.3}}"><i class="ri ri-shut-down-line ri-fw" aria-hidden="true"></i>
												{{$nav.login.1}}
											</a>
										</li>
									{{/if}}
								</ul>
							</li>{{* End of userinfo dropdown menu *}}
						{{/if}}

						<!-- Language selector, I do not find it relevant, activate if necessary.
						<li>{{$langselector}}</li>
						-->
					</ul>
				</div>{{* End of right navbar *}}

				{{* The usermenu dropdown for the mobile view. Offcanvas on the right side of the screen.
					It is called via the buttons. Have a look at the top of this file *}}
				<div class="offcanvas-right-overlay visible-xs-block"></div>
				<div id="offcanvasUsermenu" class="offcanvas-right visible-xs-block">
					<div class="nav-container">
						<ul role="menu" class="list-group">
							{{if $nav.remote}}
								{{if $nav.sitename}}
									<li role="menuitem" class="nav-sitename list-group-item">{{$nav.sitename}}</li>
								{{/if}}
							{{/if}}
							<li class="list-group-item">
								<img src="{{$userinfo.icon}}" alt="{{$userinfo.name}}"
									style="max-width:15px; max-height:15px; min-width:15px; min-height:15px; width:15px; height:15px;">&nbsp;
								{{$userinfo.name}}{{if $nav.remote}} ({{$nav.remote}}){{/if}}
							</li>
							{{if $nav.larpnet_profile}}
								<li class="list-group-item">
									<a role="menuitem" href="{{$nav.larpnet_profile.0}}" title="{{$nav.larpnet_profile.3}}">
										<i class="ri ri-user-3-line" aria-hidden="true"></i>&nbsp;
										{{$nav.larpnet_profile.1}}
									</a>
								</li>
							{{/if}}
							{{if $nav.usermenu}}
								<li class="dropdown-header">Skróty</li>
							{{/if}}
							{{foreach $nav.usermenu as $usermenu}}
								<li class="list-group-item">
									<a role="menuitem" class="{{$usermenu.2}}"
										href="{{$usermenu.0}}" title="{{$usermenu.3}}">
										<i class="ri {{$usermenu.4}}"></i>&nbsp;
										{{$usermenu.1}}
									</a>
								</li>
							{{/foreach}}
							{{if $nav.notifications || $nav.contacts || $nav.messages || $nav.delegation}}
								<li class="divider"><hr></li>
								<li class="dropdown-header">Wiadomości i kontakty</li>
							{{/if}}
							{{if $nav.notifications}}
								<li class="list-group-item">
									<a role="menuitem"
										href="{{$nav.notifications.all.0}}" title="{{$nav.notifications.1}}"><i
											class="ri ri-notification-line ri-fw" aria-hidden="true"></i> {{$nav.notifications.1}}
									</a>
								</li>
							{{/if}}
							{{if $nav.contacts}}
								<li class="list-group-item">
									<a role="menuitem"
										class="nav-link {{$nav.contacts.2}}" href="{{$nav.contacts.0}}"
										title="{{$nav.contacts.3}}"><i class="ri ri-contacts-line ri-fw" aria-hidden="true"></i>
										{{$nav.contacts.1}}
									</a>
								</li>
							{{/if}}
							{{if $nav.messages}}
								<li class="list-group-item">
									<a role="menuitem"
										class="nav-link nav-legacy-link {{$nav.messages.2}} {{$sel.messages}}" href="{{$nav.messages.0}}"
										title="{{$nav.messages.3}}"><i class="ri ri-mail-line ri-fw" aria-hidden="true"></i>
										{{$nav.messages.1}}
										<span class="badge nav-legacy-badge">klasyczne</span>
									</a>
								</li>
							{{/if}}
							{{if $nav.delegation}}
								<li class="list-group-item">
									<a role="menuitem"
										class="nav-commlink {{$nav.delegation.2}} {{$sel.delegation}}"
										href="{{$nav.delegation.0}}" title="{{$nav.delegation.3}}"><i class="ri ri-flag-line ri-fw"
											aria-hidden="true"></i> {{$nav.delegation.1}}
									</a>
								</li>
							{{/if}}
							{{if $nav.settings || $nav.admin || $nav.logout}}
								<li class="divider"><hr></li>
								<li class="dropdown-header">Ustawienia</li>
							{{/if}}
							{{if $nav.settings}}
								<li class="list-group-item">
									<a role="menuitem" class="nav-link {{$nav.settings.2}}" href="{{$nav.settings.0}}"
										title="{{$nav.settings.3}}"><i class="ri ri-settings-3-line ri-fw" aria-hidden="true"></i>
										{{$nav.settings.1}}
									</a>
								</li>
							{{/if}}
							{{if $nav.admin}}
								<li class="list-group-item">
									<a role="menuitem"
										class="nav-link {{$nav.admin.2}}" href="{{$nav.admin.0}}" title="{{$nav.admin.3}}"><i
											class="ri ri-medal-2-fill ri-fw" aria-hidden="true"></i>
										{{$nav.admin.1}}
									</a>
								</li>
							{{/if}}
							{{if $nav.moderation}}
								<li class="list-group-item">
									<a role="menuitem"
										class="nav-link {{$nav.moderation.2}}" href="{{$nav.moderation.0}}" title="{{$nav.moderation.3}}"><i
											class="ri ri-shield-user-line ri-fw" aria-hidden="true"></i>
										{{$nav.moderation.1}}
									</a>
								</li>
							{{/if}}
							<li class="divider"><hr></li>
						<li class="dropdown-header">Informacje</li>
						{{if $nav.larpnet_help}}
							<li class="list-group-item">
								<button type="button" role="menuitem" class="btn-link nav-link" data-larpnet-help>
									<i class="ri ri-question-line ri-fw" aria-hidden="true"></i> {{$nav.larpnet_help}}
								</button>
							</li>
						{{/if}}
						<li class="list-group-item">
							<a role="menuitem" class="nav-link {{$nav.about.2}}"
								href="{{$nav.about.0}}" title="{{$nav.about.3}}">
								<i class="ri ri-information-line ri-fw" aria-hidden="true"></i> {{$nav.about.1}}
							</a>
						</li>
							<li class="divider"><hr></li>
							{{if $nav.logout}}
								<li class="list-group-item">
									<a role="menuitem"
										class="nav-link {{$nav.logout.2}}" href="{{$nav.logout.0}}" title="{{$nav.logout.3}}"><i
											class="ri ri-logout-box-line ri-fw" aria-hidden="true"></i>
										{{$nav.logout.1}}
									</a>
								</li>
							{{else}}
								<li class="list-group-item">
									<a role="menuitem"
										class="nav-login-link {{$nav.login.2}}" href="{{$nav.login.0}}"
										title="{{$nav.login.3}}"><i class="ri ri-shut-down-line ri-fw" aria-hidden="true"></i>
										{{$nav.login.1}}
									</a>
								</li>
							{{/if}}
						</ul>
					</div>
				</div>
				<!--/.sidebar-offcanvas-->
			</div><!-- end of div for navbar width-->
		</div><!-- /.container -->
	</nav><!-- /.navbar -->
{{else}}
	{{* The navbar for users which are not logged in *}}
	<nav class="navbar navbar-fixed-top">
		<div class="container">
		<div class="navbar-header pull-left">
			<button type="button" class="navbar-toggle collapsed pull-left visible-sm visible-xs"
					data-toggle="offcanvas" data-target="aside" aria-haspopup="true">
				<span class="sr-only">Toggle navigation</span>
				<i class="ri ri-more-2-line ri-fw ri-lg" aria-hidden="true"></i>
			</button>
			<a class="navbar-brand" href="{{$baseurl}}">
				<div id="navbrand-container">
					<div id="logo-img"></div>
					<div id="navbar-brand-text"> Larpnet</div>
				</div>
			</a>
		</div>
			<div class="pull-right">
				<ul class="nav navbar-nav navbar-right">
					<li>
						<a href="login?mode=none" id="nav-login">
							<i class="ri ri-login-box-line ri-fw" aria-hidden="true"></i>
							{{$nav.login.3}}
						</a>
					</li>
					<li>
						<a href="{{$nav.about.0}}" id="nav-about" data-toggle="tooltip" aria-label="{{$nav.about.3}}"
							title="{{$nav.about.3}}">
							<i class="ri ri-information-line ri-fw" aria-hidden="true"></i>
						</a>
					</li>
				</ul>
			</div>
		</div>
	</nav>
{{/if}}

{{* provide a a search input for mobile view, which expands by pressing the search icon *}}
<div id="search-mobile" class="hidden-lg hidden-md hidden-sm collapse row well">
	<div class="col-xs-12">
		<form class="navbar-form" role="search" method="get" action="{{$nav.search.0}}">
			<div class="form-group form-group-search">
				<input id="nav-search-input-field-mobile" class="form-control form-search" type="search" name="q"
					placeholder="{{$search_placeholder}}">
				<button class="btn btn-primary btn-sm form-button-search" type="submit">
					<i class="ri ri-search-line ri-fw ri-lg" aria-hidden="true"></i>
					<span class="sr-only">{{$nav.search.1}}</span>
				</button>
			</div>
		</form>
	</div>
</div>

{{* The second navbar which contains nav points of the actual page - (nav points are actual handled by this theme through js *}}
<div id="topbar-second" class="topbar">
	<div class="container">
		<div class="col-lg-3 col-md-3 hidden-sm hidden-xs" id="nav-short-info"></div>
		<div class="col-lg-7 col-md-7 col-sm-11 col-xs-10" id="tabmenu"></div>
		<div class="col-lg-2 col-md-2 col-sm-1 col-xs-2" id="navbar-button"></div>
	</div>
</div>
