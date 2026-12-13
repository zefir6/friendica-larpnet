{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: system email body (registration, password reset, ...), inside email/html.tpl's card *}}
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
	<tr>
		<td style="padding-bottom:16px;">
			{{$preamble nofilter}}
		</td>
	</tr>
{{if $action_url}}
	<tr>
		<td style="padding:8px 0 24px;">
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
{{if $htmlversion}}
	<tr>
		<td style="word-break:break-word;">
			{{$htmlversion nofilter}}
		</td>
	</tr>
{{/if}}
	<tr>
		<td style="padding-top:24px; font-size:14px; color:#777777;">
			{{$site_admin}}
		</td>
	</tr>
</table>
