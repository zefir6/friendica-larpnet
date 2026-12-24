{{*
  * Copyright (C) 2010-2026, the Friendica project
  * SPDX-FileCopyrightText: 2010-2026 the Friendica project
  *
  * SPDX-License-Identifier: AGPL-3.0-or-later
  *}}
{{* larpnet: Google Play / App Store badges (links: src/Content/LarpnetApps.php); login.tpl, register.tpl *}}
<div class="larpnet-store-badges">
	<a href="{{$larpnet_apps.android}}" class="larpnet-store-badge" target="_blank" rel="noopener" aria-label="Pobierz z Google Play">
		<svg class="larpnet-store-logo" viewBox="0 0 24 24" aria-hidden="true">
			<path fill="#4285F4" d="M3.6 1.8 13.4 11.9 3.6 22.1c-.3-.2-.5-.6-.5-1.1V3c0-.5.2-.9.5-1.2z"/>
			<path fill="#34A853" d="M3.6 1.8 13.4 11.9l3.1-3.1L5 2c-.5-.3-1-.4-1.4-.2z"/>
			<path fill="#EA4335" d="M3.6 22.1c.4.2.9.1 1.4-.1l11.5-6.9-3.1-3.2z"/>
			<path fill="#FBBC04" d="m16.5 8.8-3.1 3.1 3.1 3.2 3.6-2.1c1-.6 1-1.5 0-2.1z"/>
		</svg>
		<span class="larpnet-store-text"><small>POBIERZ Z</small><strong>Google Play</strong></span>
	</a>
	<a href="{{$larpnet_apps.ios}}" class="larpnet-store-badge" target="_blank" rel="noopener" aria-label="Pobierz w App Store">
		<i class="ri ri-apple-fill larpnet-store-logo" aria-hidden="true"></i>
		<span class="larpnet-store-text"><small>Pobierz w</small><strong>App Store</strong></span>
	</a>
</div>
