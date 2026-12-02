{{* Larpnet: groups and pages (as a person) or co-admins (as a group or page), see src/Module/Settings/Delegation.php. *}}
<div id="delegation" class="generic-page-wrapper larpnet-coadmins">
	<h2>{{$l10n.header}}</h2>

{{if $is_page}}
	<p class="help-block">{{$l10n.page_intro}}</p>
	{{if $is_coadmin}}<div class="alert alert-info" role="status">{{$l10n.coadmin_readonly}}</div>{{/if}}

	<form action="settings/delegation" method="post">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		<ul class="media-list" id="coadmin-list">
		{{if $owner}}
			<li class="media">
				<div class="media-left"><img class="media-object img-circle" src="{{$owner.thumb}}" alt="" width="40" height="40"></div>
				<div class="media-body">
					<a href="profile/{{$owner.nickname}}"><strong>{{$owner.username}}</strong></a> <small class="text-muted">@{{$owner.nickname}}</small>
					<span class="label label-default">{{$l10n.owner}}</span><br>
					<small class="text-muted">{{$l10n.owner_desc}}</small>
				</div>
			</li>
		{{/if}}
		{{foreach $delegates as $delegate}}
			<li class="media">
				<div class="media-left"><img class="media-object img-circle" src="{{$delegate.thumb}}" alt="" width="40" height="40"></div>
				<div class="media-body">
					<a href="profile/{{$delegate.nickname}}"><strong>{{$delegate.username}}</strong></a> <small class="text-muted">@{{$delegate.nickname}}</small>
				</div>
				{{if !$is_coadmin}}
				<div class="media-right">
					<button type="submit" class="btn btn-default btn-sm" name="coadmin_remove" value="{{$delegate.uid}}">{{$l10n.remove}}</button>
				</div>
				{{/if}}
			</li>
		{{foreachelse}}
			<li class="media text-muted">{{$l10n.no_coadmins}}</li>
		{{/foreach}}
		</ul>
	</form>

	{{if !$is_coadmin}}
	<h3>{{$l10n.add_header}}</h3>
	<p class="help-block">{{$l10n.add_desc}}</p>
	{{if $potentials}}
		<input type="search" class="form-control" id="coadmin-search" placeholder="{{$l10n.search}}" aria-label="{{$l10n.search}}" autocomplete="off"
			oninput="var q=this.value.toLowerCase();document.querySelectorAll('#coadmin-candidates > li').forEach(function(li){li.style.display=li.dataset.name.indexOf(q)>=0?'':'none';});">
		<form action="settings/delegation" method="post">
			<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
			<ul class="media-list" id="coadmin-candidates" style="margin-top: 1em;">
			{{foreach $potentials as $potential}}
				<li class="media" data-name="{{$potential.username|lower|escape}} {{$potential.nickname|lower|escape}}">
					<div class="media-left"><img class="media-object img-circle" src="{{$potential.thumb}}" alt="" width="40" height="40"></div>
					<div class="media-body">
						<strong>{{$potential.username}}</strong> <small class="text-muted">@{{$potential.nickname}}</small>
					</div>
					<div class="media-right">
						<button type="submit" class="btn btn-primary btn-sm" name="coadmin_add" value="{{$potential.uid}}">{{$l10n.add}}</button>
					</div>
				</li>
			{{/foreach}}
			</ul>
		</form>
	{{else}}
		<p class="text-muted">{{$l10n.no_candidates}}</p>
	{{/if}}
	{{/if}}

{{else}}
	<p class="help-block">{{$l10n.accounts_intro}}</p>
	{{if $accounts}}
	<ul class="media-list" id="linked-account-list">
		{{foreach $accounts as $account}}
		<li class="media">
			<div class="media-left"><img class="media-object img-circle" src="{{$account.thumb}}" alt="" width="40" height="40"></div>
			<div class="media-body">
				<strong>{{$account.username}}</strong> <small class="text-muted">@{{$account.nickname}}</small><br>
				<small class="text-muted">{{$account.kind}}{{if !$account.own}} · {{$l10n.coadmin_badge}}{{/if}}</small>
			</div>
			<div class="media-right" style="white-space: nowrap;">
				<form action="delegation" method="post" style="display: inline;">
					<input type="hidden" name="identity" value="{{$account.uid}}">
					<button type="submit" class="btn btn-default btn-sm">{{$l10n.switch}}</button>
					<button type="submit" class="btn btn-primary btn-sm" name="next" value="settings/delegation"><i class="ri ri-team-line" aria-hidden="true"></i> {{$l10n.coadmins_button}}</button>
				</form>
			</div>
		</li>
		{{/foreach}}
	</ul>
	{{else}}
	<p class="text-muted">{{$l10n.no_accounts}}</p>
	{{/if}}
	<p>
		<a class="btn btn-default" href="register?type=group"><i class="ri ri-group-line" aria-hidden="true"></i> {{$l10n.new_group}}</a>
		<a class="btn btn-default" href="register?type=page"><i class="ri ri-flag-line" aria-hidden="true"></i> {{$l10n.new_page}}</a>
	</p>

	{{if $parent_user}}
	<details style="margin-top: 2em;">
		<summary>{{$l10n.advanced}}</summary>
		<p class="help-block">{{$l10n.parent_desc}}</p>
		<form action="settings/delegation" method="post">
			<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
			{{include file="field_select.tpl" field=$parent_user}}
			{{include file="field_password.tpl" field=$parent_password}}
			<div class="submit">
				<button type="submit" class="btn btn-primary" name="delegate" value="{{$l10n.submit}}">{{$l10n.submit}}</button>
			</div>
		</form>
	</details>
	{{/if}}

	{{if $delegates}}
	{{* Someone was given access to this personal account (upstream feature): keep a way to take it back. *}}
	<h3>{{$l10n.delegates_header}}</h3>
	<p class="help-block">{{$l10n.desc}}</p>
	<form action="settings/delegation" method="post">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		<ul class="media-list">
		{{foreach $delegates as $delegate}}
			<li class="media">
				<div class="media-left"><img class="media-object img-circle" src="{{$delegate.thumb}}" alt="" width="40" height="40"></div>
				<div class="media-body"><strong>{{$delegate.username}}</strong> <small class="text-muted">@{{$delegate.nickname}}</small></div>
				{{if !$is_coadmin}}<div class="media-right"><button type="submit" class="btn btn-default btn-sm" name="coadmin_remove" value="{{$delegate.uid}}">{{$l10n.remove}}</button></div>{{/if}}
			</li>
		{{/foreach}}
		</ul>
	</form>
	{{/if}}
{{/if}}
</div>
