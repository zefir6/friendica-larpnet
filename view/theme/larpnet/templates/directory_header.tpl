{{*
  * Copyright (C) 2010-2024, the Friendica project
  * SPDX-FileCopyrightText: 2010-2024 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}

<div class="generic-page-wrapper">
	{{if $gdirpath}}
	<ul class="list-unstyled pull-right">
		<li><div id="global-directory-link"><a href="{{$gdirpath}}">{{$globaldir}}</a></div></li>
	</ul>
	{{/if}}

	{{include file="section_title.tpl"}}

	{{if $mycontacts}}
	{{* larpnet: link to your own contacts (src/Module/Directory.php) *}}
	<p id="directory-my-contacts">
		<a href="contact" class="btn btn-default"><i class="fa fa-users" aria-hidden="true"></i> {{$mycontacts}}</a>
		<span class="help-block" style="display: inline; margin-left: .5em;">{{$mycontactsdesc}}</span>
	</p>
	{{/if}}

	{{* The search input field to search for contacts *}}
	<div id="directory-search-wrapper">
		<form id="directory-search-form" class="navbar-form" role="search" action="{{$search_mod}}" method="get">
			<div class="row">
				<div class="col-md-2"></div>
				<div class="col-md-8 ">
					<div class="form-group form-group-search">
						<input type="text" name="search" id="directory-search" class="search-input form-control form-search" onfocus="this.select();" value="{{$search}}" placeholder="{{$desc}}"/>
						<button class="btn btn-default btn-sm form-button-search" type="submit" id="directory-search-submit">{{$submit}}</button>
					</div>
				</div>
				<div class="col-md-2"></div>
			</div>
		</form>
	</div>

	<hr>

	<div id="directory-search-end" class="clear"></div>

	{{* format each contact with the contact/entry.tpl *}}
	<ul id="viewcontact_wrapper" class="viewcontact_wrapper media-list">
	{{foreach $contacts as $contact}}
		<li>{{include file="contact/entry.tpl"}}</li>
	{{/foreach}}
	</ul>

	<div class="directory-end"></div>

	{{$paginate nofilter}}
</div>
