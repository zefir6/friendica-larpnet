{{* Larpnet: the short "new group" / "new page" form, see Register::larpnetLinkedAccountForm(). *}}
<div class="generic-page-wrapper">
	{{foreach $notices as $notice}}
		<div class="alert alert-warning" role="alert">{{$notice}}</div>
	{{/foreach}}

	<form action="register" method="post" id="register-linked-form">
		<input type="hidden" name="form_security_token" value="{{$form_security_token}}">
		<input type="hidden" name="larpnet_linked" value="1">

		<h3 class="heading">{{$title}}</h3>
		<p class="help-block">{{$intro}}</p>

		{{include file="field_input.tpl" field=$name}}
		{{include file="field_input.tpl" field=$nickname}}

		<fieldset id="register-linked-kind" class="form-group">
			<legend>{{$kind_label}}</legend>
			{{foreach $kinds as $kind}}
				<div class="radio">
					<label>
						<input type="radio" name="register_type" value="{{$kind.0}}" {{if $kind.3}}checked{{/if}}>
						<strong>{{$kind.1}}</strong> &ndash; {{$kind.2}}
					</label>
				</div>
			{{/foreach}}
		</fieldset>

		<div class="pull-right">
			<button type="submit" class="btn btn-primary">{{$submit}}</button>
		</div>
		<div class="clear"></div>
	</form>
</div>
