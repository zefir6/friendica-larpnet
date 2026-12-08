{{*
  * larpnet: the apps' "allow this app" step as one clear dialog card
  * (tester feedback 2026-12: a page with a small "Yes" didn't read as the
  * one decision that unlocks the app). Same form as view/templates/oauth_authorize.tpl.
  *}}
<div class="larpnet-oauth-card panel panel-default">
	<div class="panel-body text-center">
		<img class="larpnet-oauth-icon" src="view/theme/larpnet/img/larpnet-192.png" alt="">
		<h2>{{$title}}</h2>
		{{if $app.name}}<p class="larpnet-oauth-app"><strong>{{$app.name}}</strong></p>{{/if}}
		<p>{{$authorize}}</p>
		<form method="POST">
			<button class="btn btn-primary btn-lg btn-block" type="submit" name="oauth_yes" value="{{$yes}}">{{$yes}}</button>
		</form>
	</div>
</div>
