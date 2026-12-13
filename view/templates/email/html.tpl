{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: Larpnet look (black header with the LN logo, white card, purple accents).
  * Tables and inline styles: many mail apps ignore <style> blocks, so the one below only
  * styles what the post body itself brings (links, images, quotes). *}}
<!DOCTYPE html>
<html lang="{{$lang}}">
<head>
	<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="color-scheme" content="light">
	<meta name="supported-color-schemes" content="light">
	<title>{{$title}}</title>
	<style>
		a { color: #833c89; }
		img { max-width: 100%; height: auto; }
		blockquote { margin: 8px 0; padding-left: 12px; border-left: 3px solid #dadada; color: #555555; }
	</style>
</head>
<body style="margin:0; padding:0; background:#ededed; -webkit-text-size-adjust:100%;">
	<div style="display:none; max-height:0; overflow:hidden; mso-hide:all; font-size:1px; line-height:1px; color:#ededed;">{{$preheader}}</div>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#ededed;">
		<tr>
			<td align="center" style="padding:24px 12px;">
				<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:600px; border-collapse:separate;">
					<tr>
						<td style="background:#000000; border-radius:12px 12px 0 0; padding:16px 24px;">
							<a href="{{$siteurl}}" style="text-decoration:none; color:#ffffff;">
								<img src="{{$banner}}" width="40" height="40" alt="" style="display:inline-block; vertical-align:middle; border:0; width:40px; height:40px; border-radius:50%;">
								<span style="display:inline-block; vertical-align:middle; margin-left:12px; font-family:-apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:22px; font-weight:700; letter-spacing:0.5px; color:#ffffff;">{{$sitename}}</span>
							</a>
						</td>
					</tr>
					<tr>
						<td style="background:#833c89; height:4px; line-height:4px; font-size:4px;">&nbsp;</td>
					</tr>
					<tr>
						<td style="background:#ffffff; border-radius:0 0 12px 12px; padding:28px 24px; font-family:-apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:16px; line-height:1.5; color:#222222;">
							{{$htmlversion nofilter}}
						</td>
					</tr>
					<tr>
						<td align="center" style="padding:20px 24px 8px; font-family:-apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-size:13px; line-height:1.5; color:#777777;">
							{{$footer}}
							{{if $settings_url}}<br><a href="{{$settings_url}}" style="color:#833c89;">{{$settings_label}}</a>{{/if}}
							<br><a href="{{$siteurl}}" style="color:#777777;">{{$sitehost}}</a>
						</td>
					</tr>
				</table>
			</td>
		</tr>
	</table>
</body>
</html>
