{{*
  * Copyright (C) 2010-2024, the Friendica project
  * SPDX-FileCopyrightText: 2010-2024 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* This content will be added to the html page <head> *}}

<meta http-equiv="Content-Type" content="text/html;charset=utf-8" />
<base href="{{$baseurl}}/" />
<meta name="generator" content="{{$generator}}" />
<meta name="viewport" content="initial-scale=1.0">

{{* All needed css files - Note: css must be inserted before js files *}}
<link rel="stylesheet" href="view/global.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}" type="text/css" media="all" />
<link rel="stylesheet" href="view/asset/jquery-colorbox/example5/colorbox.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet" href="view/asset/jgrowl/jquery.jgrowl.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/asset/jquery-datetimepicker/build/jquery.datetimepicker.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/asset/perfect-scrollbar/dist/css/perfect-scrollbar.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />

<link rel="stylesheet"
	href="view/theme/larpnet/frameworks/bootstrap/css/bootstrap.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/theme/larpnet/frameworks/bootstrap/css/bootstrap-theme.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet" href="view/asset/remixicon/fonts/remixicon.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/theme/larpnet/frameworks/jasny/css/jasny-bootstrap.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/theme/larpnet/frameworks/bootstrap-select/css/bootstrap-select.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/theme/larpnet/frameworks/ekko-lightbox/ekko-lightbox.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/theme/larpnet/frameworks/awesome-bootstrap-checkbox/awesome-bootstrap-checkbox.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/theme/larpnet/frameworks/justifiedGallery/justifiedGallery.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/theme/larpnet/frameworks/bootstrap-colorpicker/css/bootstrap-colorpicker.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet"
	href="view/theme/larpnet/frameworks/bootstrap-toggle/css/bootstrap-toggle.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet" href="view/theme/larpnet/font/open_sans/open-sans.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />
<link rel="stylesheet" href="view/js/fancybox/jquery.fancybox.min.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />

{{* own css files *}}
<link rel="stylesheet" href="view/theme/larpnet/css/hovercard.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}" type="text/css"
	media="screen" />
<link rel="stylesheet" href="view/theme/larpnet/css/font-awesome.custom.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"
	type="text/css" media="screen" />

{{foreach $stylesheets as $stylesheetUrl => $media}}
	<link rel="stylesheet" href="{{$stylesheetUrl}}" type="text/css" media="{{$media}}" />
{{/foreach}}

<link rel="icon" href="{{$shortcut_icon}}" />
<link rel="apple-touch-icon" href="{{$touch_icon}}" />

<meta name="apple-mobile-web-app-capable" content="yes" />
<link rel="manifest" href="{{$baseurl}}/friendica.webmanifest">

<script type="text/javascript">
	// @license magnet:?xt=urn:btih:d3d9a9a6595521f9666a5e94cc830dab83b65699&dn=expat.txt Expat
	// Prevents links to switch to Safari in a home screen app - see https://gist.github.com/irae/1042167
	(function(a,b,c){if(c in b&&b[c]){var d,e=a.location,f=/^(a|html)$/i;a.addEventListener("click",function(a){d=a.target;while(!f.test(d.nodeName))d=d.parentNode;"href"in d&&(chref=d.href).replace("{{$baseurl}}/", "").replace(e.href,"").indexOf("#")&&(!/^[a-z\+\.\-]+:/i.test(chref)||chref.indexOf(e.protocol+"//"+e.host)===0)&&(a.preventDefault(),e.href=d.href)},!1)}})(document,window.navigator,"standalone");
		// |license-end
	</script>

	<link rel="search" href="{{$baseurl}}/opensearch" type="application/opensearchdescription+xml"
		title="Search in Friendica" />


	{{* The js files we use *}}
	<!--[if IE]>
<script type="text/javascript" src="https://html5shiv.googlecode.com/svn/trunk/html5.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
<![endif]-->
	<script type="text/javascript" src="view/js/modernizr.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/asset/jquery/dist/jquery.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}">
	</script>
	<script type="text/javascript" src="view/js/jquery.textinputs.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript"
		src="view/asset/jquery-textcomplete/dist/jquery.textcomplete.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/js/autocomplete.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript"
		src="view/asset/jquery-colorbox/jquery.colorbox-min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/asset/jgrowl/jquery.jgrowl.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}">
	</script>
	<script type="text/javascript"
		src="view/asset/jquery-datetimepicker/build/jquery.datetimepicker.full.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}">
	</script>
	<script type="text/javascript"
		src="view/asset/perfect-scrollbar/dist/js/perfect-scrollbar.jquery.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}">
	</script>
	<script type="text/javascript"
		src="view/asset/imagesloaded/imagesloaded.pkgd.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/asset/base64/base64.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/asset/dompurify/dist/purify.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}">
	</script>
	<script type="text/javascript">
		const updateContent = {{$update_content}};
		const localUser = {{if $local_user}}{{$local_user}}{{else}}false{{/if}};
		var actionToken = "{{$action_token}}";
	</script>
	<script type="text/javascript">
		// view/js/main.js (registerModuleLifecycle) reads this global unconditionally -- without
		// it defined, main.js throws a ReferenceError partway through its top-level execution,
		// which aborts everything textually after that point in the file, including `var Dialog`.
		// That silently broke every Dialog-dependent feature (the jot composer's file browser and
		// more).
		var spaEnabled = {{$spa_mode}};
	</script>
	{{* main.js (preview_post et al.) calls showPosting()/showProcessing()/hideLoading(), defined
		here -- also missing from this fork until now, which broke the composer's Preview tab. *}}
	<script type="text/javascript" src="view/js/loading-indicator.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/js/main.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	{{* Deliberately not backporting frio's SPA-mode (unpoly) block ({{if $spa_mode}}...{{/if}}
		loading unpoly.js/spa-unpoly-nav.js): $spa_mode is per-user pconfig, off by default, and
		this theme's nav.js has its own AJAX-driven navigation untested against unpoly. The two
		scripts above degrade gracefully when spaEnabled is falsy and $spaLoadingTexts is unset. *}}
	<script>
	// Loading indicator translations with delay messages
	window.spaLoadingTexts = {
		fetching: "{{$loading.fetching nofilter}}",
		receiving: "{{$loading.receiving nofilter}}",
		processing: "{{$loading.processing nofilter}}",
		posting: "{{$loading.posting nofilter}}",
		delay_messages: {{$loading.delay_messages_json nofilter}}
	};

	// SPA error translations
	window.spaErrorTexts = {
		timeout: "{{$spaErrors.timeout nofilter}}",
		timeout_message: "{{$spaErrors.timeout_message nofilter}}",
		delay_title: "{{$spaErrors.delay_title nofilter}}"
	};
	</script>
	<link rel="stylesheet" href="view/loading-indicator.css?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}" type="text/css" media="all" />

	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/bootstrap/js/bootstrap.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/jasny/js/jasny-bootstrap.custom.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/bootstrap-select/js/bootstrap-select.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}">
	</script>
	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/ekko-lightbox/ekko-lightbox.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/justifiedGallery/jquery.justifiedGallery.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}">
	</script>
	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/bootstrap-colorpicker/js/bootstrap-colorpicker.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}">
	</script>
	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/flexMenu/flexmenu.custom.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/jquery-scrollspy/jquery-scrollspy.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}">
	</script>
	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/autosize/autosize.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript"
		src="view/theme/larpnet/frameworks/sticky-kit/jquery.sticky-kit.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>

	{{* own js files *}}
	<script type="text/javascript" src="view/theme/larpnet/js/theme.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}.1"></script>
	<script type="text/javascript" src="view/theme/larpnet/js/nav-ajax.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/theme/larpnet/js/modal.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	{{if ! $block_public}}
		<script type="text/javascript" src="view/theme/larpnet/js/hovercard.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	{{/if}}
	<script type="text/javascript" src="view/theme/larpnet/js/textedit.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="vendor/enyo/dropzone/dist/min/dropzone.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/theme/larpnet/js/dropzone-factory.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript"> const dzFactory = new DzFactory({{$max_imagesize}});</script>
	<script type="text/javascript" src="view/js/fancybox/jquery.fancybox.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/js/fancybox/fancybox.config.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script type="text/javascript" src="view/js/vanillaEmojiPicker/vanillaEmojiPicker.min.js?v={{$VERSION}}-{{$smarty.const.LARPNET_BUILD}}"></script>
	<script>
	window.onload = function(){
		new EmojiPicker({
			trigger: [
				{
					selector: '.emojis',
					insertInto: ['#comment-edit-text-0', '.profile-jot-text-full', '.comment-edit-text-full']
				}
			],
			closeButton: true
		});
	};
	</script>

	{{* Include the strings which are needed for some js functions (e.g. translation)
They are loaded into the html <head> so that js functions can use them *}}
	{{include file="js_strings.tpl"}}
