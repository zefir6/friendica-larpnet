{{*
  * Copyright (C) 2010-2024, the Friendica project
  * SPDX-FileCopyrightText: 2010-2024 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
<div class="generic-page-wrapper">

	{{* Display system messages *}}
	{{if $notices}}
		{{foreach $notices as $notice}}
			<div class="alert alert-warning" role="alert">{{$notice}}</div>
		{{/foreach}}
	{{/if}}

	<form action="register" method="post" id="register-form">

		<input type="hidden" name="photo" value="{{$photo}}" />
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">

		<h3 class="heading">{{$regtitle}}</h3>

		{{if $larpnet_sso && !$additional}}
		<div id="register-sso">
			{{include file="larpnet_sso_buttons.tpl"}}
			<p class="larpnet-sso-or"><span>{{$larpnet_sso_or}}</span></p>
		</div>
		{{/if}}

		{{if $registertext != ""}}<div class="error-message">{{$registertext nofilter}}</div>{{/if}}

		{{if $explicit_content}} <p id="register-explicit-content">{{$explicit_content_note}}</p> {{/if}}

		{{if $oidlabel}}
		<div id="register-openid-wrapper" class="form-group">
			<label for="register-openid" id="label-register-openid">{{$oidlabel}}</label>
			<input type="text" maxlength="60" name="openid_url" class="openid form-control" id="register-openid" value="{{$openid}}">
			<span class="help-block" id="openid_url_tip">{{$fillwith}}&nbsp;{{$fillext}}</span>
		</div>
		<div id="register-openid-end"></div>
		{{/if}}

		{{if $invitations}}
		<div id="register-invite-wrapper" class="form-group">
			<label for="register-invite" id="label-register-invite">{{$invite_label}}</label>
			<input type="text" maxlength="60" name="invite_id" id="register-invite" class="form-control" value="{{$invite_id}}">
			<span class="help-block" id="invite_id_tip">{{$invite_desc nofilter}}</span>
		</div>
		<div id="register-name-end"></div>
		{{/if}}

		{{if $additional}}
		<div id="register-name-wrapper" class="form-group">
			<label for="register-name" id="label-register-name">{{$namelabel}}</label>
			<input type="text" maxlength="60" name="username" id="register-name" class="form-control" value="{{$username}}" required autofocus>
		</div>
		<div id="register-name-end"></div>
		{{else}}
			{{* larpnet: only what an account needs. The display name is asked at the first login
			  (/welcome, src/Module/LarpnetWelcome.php); until then it is the username. *}}
			<div id="register-email-wrapper" class="form-group">
				<label for="register-email" id="label-register-email">{{$addrlabel}} <span class="required" title="{{$requiredlabel}}">*</span></label>
				<input type="email" maxlength="60" name="field1" id="register-email" class="form-control" value="{{$email}}" required autofocus autocomplete="email" aria-describedby="register-email-tip">
				<span class="help-block" id="register-email-tip">{{$addrdesc}}</span>
			</div>
			<div id="register-email-end"></div>
		{{/if}}

		<div id="register-nickname-wrapper" class="form-group">
			<label for="register-nickname" id="label-register-nickname">{{$nicklabel}} <span class="required" title="{{$requiredlabel}}">*</span></label>
			{{* autocomplete="username": the password manager saves this as the login *}}
			<input type="text" maxlength="60" size="32" name="nickname" id="register-nickname" class="form-control" value="{{$nickname}}" required autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" aria-describedby="nickname_tip">
			<span class="help-block" id="nickname_tip">{{$nickdesc nofilter}}</span>
		</div>
		<div id="register-nickname-end"></div>

		{{if $ask_password}}
		{{include file="field_password.tpl" field=$password1}}
		{{include file="field_password.tpl" field=$password2}}
		{{/if}}

		{{if $additional}}
			{{include file="field_password.tpl" field=$parent_password}}
		{{/if}}

		{{* Bot trap. autocomplete="off" + tabindex: Safari's autofill fills hidden fields named
		  "email", which used to refuse real people with "You have entered too much information". *}}
		<input type="text" id="tarpit" name="email" style="display: none;" placeholder="Don't enter anything here" autocomplete="off" tabindex="-1" aria-hidden="true"/>

		{{if $permonly}}
		{{include file="field_textarea.tpl" field=$permonlybox}}
		{{/if}}

		{{$publish nofilter}}

		{{if $showtoslink}}
		<p><a href="{{$baseurl}}/tos">{{$tostext}}</a></p>
		{{/if}}
		{{if $showprivstatement}}
		<h4>{{$privstatement.0}}</h4>
		{{for $i=1 to 3}}
		<p>{{$privstatement[$i] nofilter}}</p>
		{{/for}}
		{{/if}}

		{{if $turnstile_sitekey}}
		{{* larpnet: Cloudflare Turnstile, checked in Register::larpnetRegister() *}}
		<div class="cf-turnstile" data-sitekey="{{$turnstile_sitekey}}" data-action="register" style="margin: 1em 0;"></div>
		<script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
		{{/if}}

		<div id="register-submit-wrapper" class="pull-right">
			<button type="submit" name="submit" id="register-submit-button" class="btn btn-primary" value="{{$regbutt}}">{{$regbutt}}</button>
		</div>
		<div id="register-submit-end" class="clear"></div>

		{{if !$additional && $appsurl}}
			<div id="register-apps">
				<h4><i class="fa fa-mobile" aria-hidden="true"></i> {{$appsh}}</h4>
				<p>
					<a href="{{$larpnet_apps.android}}" class="btn btn-default" target="_blank" rel="noopener">
						<i class="ri ri-google-play-line" aria-hidden="true"></i> Android
					</a>
					<a href="{{$larpnet_apps.ios}}" class="btn btn-default" target="_blank" rel="noopener">
						<i class="ri ri-apple-line" aria-hidden="true"></i> iPhone
					</a>
				</p>
				<p><a href="{{$appsurl}}" target="_blank" rel="noopener">{{$appshome}}</a></p>
			</div>
		{{/if}}

		{{if !$additional}}
			<h3>{{$importh}}</h3>
			<div id ="import-profile">
				<a href="user/import">{{$importt}}</a>
			</div>
		{{/if}}
	</form>
</div>
