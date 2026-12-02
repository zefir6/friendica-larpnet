{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: the page after following the password reset link (src/Module/LostPass.php) *}}
<div class="generic-page-wrapper" id="larpnet-pwdreset">
	<h2><i class="fa fa-check-circle" aria-hidden="true" style="color: #3c9a3c;"></i> {{$title}}</h2>
	<p>{{$intro}}</p>
	<div class="input-group" style="max-width: 360px; margin: 1em 0;">
		<input type="text" readonly class="form-control" id="larpnet-new-password" value="{{$newpass}}" style="font-family: monospace; font-size: 1.2em;" onfocus="this.select();">
		<span class="input-group-btn">
			<button class="btn btn-default" type="button" id="larpnet-copy-password" data-copied="{{$copied}}">{{$copy}}</button>
		</span>
	</div>
	<p><a href="{{$loginurl}}" class="btn btn-primary btn-lg">{{$loginbtn}}</a></p>
	<p class="help-block">{{$changetip}}</p>
</div>
<script>
	document.getElementById('larpnet-copy-password').addEventListener('click', function () {
		var field = document.getElementById('larpnet-new-password');
		var button = this;
		field.select();
		(navigator.clipboard ? navigator.clipboard.writeText(field.value) : Promise.resolve(document.execCommand('copy')))
			.then(function () { button.textContent = button.dataset.copied; });
	});
</script>
