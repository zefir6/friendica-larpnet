{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: new account after signing in with Google / Apple, src/Module/LarpnetSso.php *}}
<div class="generic-page-wrapper" id="larpnet-sso-signup">
	<h2>{{$title}}</h2>
	<p>{{$intro nofilter}}</p>
	<form action="sso/signup" method="post">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		{{include file="field_input.tpl" field=$nickname}}
		{{if $note}}{{include file="field_textarea.tpl" field=$note}}{{/if}}
		<p class="help-block">{{$terms nofilter}}</p>
		<button type="submit" class="btn btn-primary">{{$submit}}</button>
		<button type="submit" name="cancel" value="1" class="btn btn-default" formnovalidate>{{$cancel}}</button>
	</form>
</div>
