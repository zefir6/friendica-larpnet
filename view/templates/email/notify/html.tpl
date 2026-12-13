{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: notification email body, inside email/html.tpl's card *}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
	<tr>
		<td style="font-size:18px; line-height:1.4; font-weight:600; color:#222222; padding-bottom:20px;">
			{{$preamble nofilter}}
		</td>
	</tr>
{{if $content_allowed}}
	<tr>
		<td style="background:#f7f7f7; border-left:4px solid #a54bad; border-radius:8px; padding:16px;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
			{{if $source_photo}}
				<tr>
					<td width="48" valign="middle" style="width:48px; padding:0 12px 12px 0;">
						<a href="{{$source_link}}"><img src="{{$source_photo}}" width="48" height="48" alt="" style="display:block; border:0; width:48px; height:48px; border-radius:50%;"></a>
					</td>
					<td valign="middle" style="padding-bottom:12px; font-weight:600;">
						<a href="{{$source_link}}" style="color:#222222; text-decoration:none;">{{$source_name}}</a>
					</td>
				</tr>
			{{/if}}
			{{if $title}}
				<tr>
					<td colspan="2" style="font-weight:700; padding-bottom:6px;">{{$title}}</td>
				</tr>
			{{/if}}
				<tr>
					<td colspan="2" style="color:#333333; word-break:break-word;">{{$htmlversion nofilter}}</td>
				</tr>
			</table>
		</td>
	</tr>
{{/if}}
{{if $action_url}}
	<tr>
		<td style="padding-top:24px;">
			<table role="presentation" cellpadding="0" cellspacing="0" border="0">
				<tr>
					<td align="center" bgcolor="#833c89" style="background:#833c89; border-radius:24px;">
						<a href="{{$action_url}}" target="_blank" style="display:inline-block; padding:12px 28px; font-size:16px; font-weight:600; color:#ffffff; text-decoration:none; border-radius:24px;">{{$action_label}}</a>
					</td>
				</tr>
			</table>
		</td>
	</tr>
{{/if}}
{{if $hsitelink}}
	<tr>
		<td style="padding-top:20px; font-size:14px; color:#777777;">
			{{$hsitelink nofilter}}
		</td>
	</tr>
{{/if}}
	<tr>
		<td style="padding-top:20px; font-size:14px; color:#777777;">
			{{$site_admin}}
		</td>
	</tr>
</table>
