{{*
  * larpnet: the "allow this app" step of signing in to an app, as a page with
  * one obvious button (tester feedback 2026-12: first a small "Yes" in a page,
  * then a "Yes" under a legal-sounding question, were both missed on phones).
  * The site's bars are hidden here (style.css, body.mod-oauth). Same form as
  * view/templates/oauth_authorize.tpl; texts from src/Module/OAuth/Acknowledge.php.
  *}}
<div class="larpnet-oauth-card">
	<img class="larpnet-oauth-icon" src="view/theme/larpnet/img/larpnet-192.png" alt="Larpnet">
	<h1>{{$larpnet.title}}</h1>
	<dl class="larpnet-oauth-who">
		{{if $app.name}}<div><dt>{{$larpnet.app}}</dt><dd>{{$app.name}}</dd></div>{{/if}}
		{{if $account}}<div><dt>{{$larpnet.account}}</dt><dd>{{$account}}</dd></div>{{/if}}
	</dl>
	<form method="POST">
		<button class="larpnet-oauth-allow" type="submit" name="oauth_yes" value="{{$yes}}">
			<i class="ri ri-check-line" aria-hidden="true"></i> {{$larpnet.button}}
		</button>
	</form>
	<p class="larpnet-oauth-after">{{$larpnet.after}}</p>
	<p class="larpnet-oauth-note">{{$larpnet.access}} {{$larpnet.unknown}}</p>
</div>
