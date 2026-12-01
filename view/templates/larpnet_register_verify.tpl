{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: email confirmation page, src/Module/LarpnetRegisterVerify.php *}}
<div class="generic-page-wrapper" id="larpnet-register-verify">
	<h2>{{$title}}</h2>
	{{if $created}}<div class="alert alert-info" role="status">{{$created nofilter}}</div>{{/if}}
	<p>{{$message nofilter}}</p>
	{{if $pending}}
	<form action="register/verify" method="post">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		{{include file="field_input.tpl" field=$code}}
		<button type="submit" class="btn btn-primary">{{$submit}}</button>
	</form>
	<form action="register/verify" method="post" style="margin-top: 1.5em;">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		<input type="hidden" name="resend" value="1">
		<button type="submit" class="btn btn-default">{{$resend}}</button>
	</form>
	{{/if}}
	<p class="help-block" style="margin-top: 1.5em;">{{$spam}}</p>
</div>
