{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: first-login page, src/Module/LarpnetWelcome.php *}}
<div class="generic-page-wrapper" id="larpnet-welcome">
	<h2>{{$title}}</h2>
	<p>{{$intro}}</p>
	<p>{{$login nofilter}}</p>
	<form action="welcome" method="post">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		{{include file="field_input.tpl" field=$username}}
		<button type="submit" class="btn btn-primary">{{$submit}}</button>
		<a href="{{$next}}" class="btn btn-link">{{$skip}}</a>
	</form>
</div>
