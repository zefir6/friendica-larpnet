<?php

/*
 * Copyright (C) 2010-2024, the Friendica project
 * SPDX-FileCopyrightText: 2010-2024 the Friendica project
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * Name: Dark
 * Licence: AGPL
 * Author: Hypolite Petovan <hypolite@friendica.mrpetovan.com>
 * Overwrites: nav_bg, nav_icon_color, link_color, background_color, background_image, contentbg_transp
 * Accented: yes
 */

require_once 'view/theme/larpnet/php/PHPColors/Color.php';

$accentColor = new Color($scheme_accent);

// larpnet: as in the light scheme, surfaces are neutral and the accent is kept
// for the top bar, buttons and links. The greys only lean towards the accent's
// hue, a little cooler (purple's own looks brown this dark); upstream's darkened accent made the whole page one muddy colour.
$accentHsl = $accentColor->getHsl();
$grey      = fn (float $saturation, float $lightness): string => '#' . Color::hslToHex([
	'H' => fmod($accentHsl['H'] + 330, 360),
	'S' => $saturation,
	'L' => $lightness,
]);

$background_color = $grey(0.10, 0.07); // the page
$nav_bg           = $grey(0.08, 0.12); // cards; the top bar has its own colour:
$topbar_color     = '#' . $accentColor->darken(17);

$menu_background_hover_color = '#' . $accentColor->darken(10); // the light scheme's top bar
$link_color                  = '#' . $accentColor->lighten(22);
$nav_icon_color              = '#ffffff';
$nav_icon_hover_color        = $menu_background_hover_color;

$contentbg_transp   = 4;
$font_color         = '#e4e2e6';
$font_color_darker  = '#f1eff2';
$font_color_lighter = '#8d8892';
$background_image   = '';
