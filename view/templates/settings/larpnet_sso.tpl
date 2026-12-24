{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: Settings > Google and Apple, src/Module/Settings/LarpnetSso.php *}}
<div class="generic-page-wrapper" id="larpnet-sso-settings">
	<h2 class="settings-heading">{{$title}}</h2>
	<p>{{$intro}}</p>
	{{if !$allowed}}
	<p class="help-block">{{$notallowed}}</p>
	{{elseif !$providers}}
	<p class="help-block">{{$none}}</p>
	{{else}}
	<form action="settings/sso" method="post">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		<ul class="list-unstyled larpnet-sso-list">
		{{foreach $providers as $p}}
			<li class="larpnet-sso-item">
				<strong><i class="ri ri-{{$p.provider}}-fill" aria-hidden="true"></i> {{$p.name}}</strong>
				{{if $p.linked}}
					<span class="text-muted">{{$p.status}}</span>
					<button type="submit" name="disconnect" value="{{$p.provider}}" class="btn btn-default btn-sm">{{$disconnect}}</button>
				{{elseif $p.enabled}}
					<a href="sso/{{$p.provider}}?link=1" class="btn btn-primary btn-sm">{{$p.connect}}</a>
				{{/if}}
			</li>
		{{/foreach}}
		</ul>
	</form>
	{{/if}}
</div>
