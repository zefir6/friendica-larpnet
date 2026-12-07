/* The Larpnet apps on phones (config: window.LarpnetAppBanner, set by
 * theme.php's larpnet_app_banner_head()).
 *
 * Full-screen prompt: on a page the apps have a screen for (cfg.appPage,
 * LarpnetAppLinks::isAppPage()) when the app is known to be on this phone,
 * the page is covered by "Open in the app", with "Continue in the browser"
 * for this tab. A browser never lets a page open an app without a tap, and
 * iOS never tells a page whether an app is installed, so "known" means:
 * - Chrome on Android says so (getInstalledRelatedApps, needs
 *   related_applications in the web manifest and the app's
 *   asset_statements);
 * - an earlier "Open" here really left for the app (the page went hidden);
 * - the app itself opened a page here: the apps add ?larpnet_app=<ios|android>
 *   to pages they open in the browser. That tab never gets the prompt (the
 *   app sent the person here on purpose), and the marker is removed from the
 *   address bar.
 * Remembered per browser in localStorage (INSTALLED_KEY) and forgotten when
 * "Open" finds nothing to open.
 *
 * Otherwise the small "get the app" bar, as before:
 * - iPhone/iPad in Safari: nothing here -- Safari shows its own Smart App
 *   Banner from the apple-itunes-app meta tag ("Open" once installed, which
 *   opens this page in the app via app-argument).
 * - iPhone/iPad in another browser: a dismissible bar whose "Open" tries
 *   larpnet://open?url=<this page> and goes to the App Store when nothing
 *   took it.
 * - Android: the same bar. Its link is an intent:// URL for the app's
 *   larpnet://open, which Android opens in the app when installed and
 *   otherwise sends to browser_fallback_url (the Google Play opt-in).
 *
 * Dismissing the bar hides it for DISMISS_DAYS in this browser. While shown,
 * the chat bubble moves up above it (body.lnc-app-banner-shown, see
 * css/app-banner.css).
 */
(function () {
  'use strict';
  var cfg = window.LarpnetAppBanner;
  if (!cfg || document.getElementById('lnc-app-banner') || document.getElementById('lnc-app-prompt')) {
    return;
  }

  var DISMISS_KEY = 'lnc_app_banner_dismissed';
  var DISMISS_DAYS = 30;
  var INSTALLED_KEY = 'lnc_app_installed';
  var STAY_KEY = 'lnc_app_stay_in_browser';

  var ua = navigator.userAgent || '';
  var isAndroid = /Android/i.test(ua);
  // iPadOS reports itself as a Mac; touch points give it away.
  var isIos = /iPhone|iPad|iPod/i.test(ua)
    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  var isIosSafari = isIos && /Safari/i.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS|GSA\//i.test(ua);
  var platformName = isAndroid ? 'android' : (isIos ? 'ios' : null);
  if (!platformName) {
    return;
  }
  var platform = isAndroid ? cfg.android : cfg.ios;

  function storageGet(storage, key) {
    try {
      return window[storage].getItem(key);
    } catch (e) {
      return null;
    }
  }

  function storageSet(storage, key, value) {
    try {
      if (value === null) {
        window[storage].removeItem(key);
      } else {
        window[storage].setItem(key, value);
      }
    } catch (e) {
      // Storage blocked: it just isn't remembered.
    }
  }

  function rememberInstalled(yes) {
    storageSet('localStorage', INSTALLED_KEY, yes ? platformName : null);
  }

  // Opened by the app: the app is here, and this tab stays in the browser.
  var marker = cfg.marker || 'larpnet_app';
  if (window.URLSearchParams && window.history && history.replaceState) {
    var params = new URLSearchParams(location.search);
    if (params.has(marker)) {
      if (params.get(marker) === platformName) {
        rememberInstalled(true);
      }
      storageSet('sessionStorage', STAY_KEY, '1');
      params.delete(marker);
      var rest = params.toString();
      history.replaceState(history.state, '', location.pathname + (rest ? '?' + rest : '') + location.hash);
    }
  }

  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) {
      node.className = cls;
    }
    if (text) {
      node.textContent = text;
    }
    return node;
  }

  var here = location.href.split('#')[0];
  var openUrl = (cfg.scheme || 'larpnet') + '://open?url=' + encodeURIComponent(here);

  function androidIntentUrl() {
    return 'intent://open?url=' + encodeURIComponent(here)
      + '#Intent;scheme=' + (cfg.scheme || 'larpnet')
      + ';package=' + cfg.android.package
      + ';S.browser_fallback_url=' + encodeURIComponent(cfg.android.url)
      + ';end';
  }

  // Hands the page to the app and reports whether the page went away
  // (the app opened) within a moment.
  function tryOpen(url, done) {
    var left = false;
    function onHide() {
      if (document.hidden) {
        left = true;
      }
    }
    document.addEventListener('visibilitychange', onHide);
    window.addEventListener('pagehide', onHide);
    location.href = url;
    setTimeout(function () {
      document.removeEventListener('visibilitychange', onHide);
      window.removeEventListener('pagehide', onHide);
      done(left || document.hidden);
    }, 1500);
  }

  function showPrompt() {
    var p = cfg.prompt || {};
    var overlay = el('div');
    overlay.id = 'lnc-app-prompt';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-labelledby', 'lnc-app-prompt-title');

    var box = el('div', 'lnc-app-prompt-box');
    var icon = el('img', 'lnc-app-prompt-icon');
    icon.src = cfg.icon;
    icon.alt = '';
    var title = el('h2', null, p.title || cfg.title);
    title.id = 'lnc-app-prompt-title';
    var text = el('p', null, p.text);

    var open = el('a', 'lnc-app-prompt-open', p.button || platform.openButton);
    var stay = el('button', 'lnc-app-prompt-stay', p.continue);
    stay.type = 'button';

    function close() {
      overlay.remove();
      document.documentElement.classList.remove('lnc-app-prompt-shown');
    }

    // Coming back to this tab after the app opened: stay in the browser.
    function openedApp() {
      storageSet('sessionStorage', STAY_KEY, '1');
      close();
    }

    if (isAndroid) {
      // Same tab: Android takes intent:// out of the browser.
      open.href = androidIntentUrl();
      open.addEventListener('click', function () {
        setTimeout(openedApp, 1000);
      });
    } else {
      open.href = openUrl;
      open.addEventListener('click', function (event) {
        event.preventDefault();
        tryOpen(openUrl, function (opened) {
          if (opened) {
            openedApp();
          } else {
            // Nothing took it: the app is gone. Back to the small bar.
            rememberInstalled(false);
            close();
            if (!isIosSafari) {
              showBanner(false);
            }
          }
        });
      });
    }

    stay.addEventListener('click', function () {
      storageSet('sessionStorage', STAY_KEY, '1');
      close();
    });

    box.appendChild(icon);
    box.appendChild(title);
    if (p.text) {
      box.appendChild(text);
    }
    box.appendChild(open);
    box.appendChild(stay);
    overlay.appendChild(box);
    document.body.appendChild(overlay);
    document.documentElement.classList.add('lnc-app-prompt-shown');
    open.focus();
  }

  function bannerDismissed() {
    var dismissed = parseInt(storageGet('localStorage', DISMISS_KEY) || '0', 10);
    return dismissed && Date.now() - dismissed < DISMISS_DAYS * 86400000;
  }

  function showBanner(installed) {
    // Safari has its own banner; see the top of this file.
    if (isIosSafari || !platform || !platform.url || bannerDismissed()) {
      return;
    }

    var bar = el('div');
    bar.id = 'lnc-app-banner';
    bar.setAttribute('role', 'region');
    bar.setAttribute('aria-label', cfg.title);

    var icon = el('img', 'lnc-app-banner-icon');
    icon.src = cfg.icon;
    icon.alt = '';

    var text = el('div', 'lnc-app-banner-text');
    text.appendChild(el('strong', null, cfg.title));
    text.appendChild(el('span', null, installed ? platform.openText : platform.text));

    var link = el('a', 'lnc-app-banner-get', installed ? platform.openButton : platform.button);
    if (isAndroid) {
      // Same tab: Android takes intent:// out of the browser either way.
      link.href = androidIntentUrl();
    } else {
      // iOS outside Safari: hand the page to the app; if nothing took it,
      // go to the App Store. If the app took it, remember that it's here.
      link.href = platform.url;
      link.target = '_blank';
      link.rel = 'noopener';
      link.addEventListener('click', function (event) {
        event.preventDefault();
        tryOpen(openUrl, function (opened) {
          rememberInstalled(opened);
          if (!opened) {
            hide();
            location.href = platform.url;
          }
        });
      });
    }

    var close = el('button', 'lnc-app-banner-close');
    close.type = 'button';
    close.setAttribute('aria-label', cfg.close);
    close.innerHTML = '&times;';

    function hide() {
      storageSet('localStorage', DISMISS_KEY, String(Date.now()));
      bar.remove();
      document.body.classList.remove('lnc-app-banner-shown');
    }
    close.addEventListener('click', hide);
    // Going to the store counts as an answer too. Opening the app doesn't:
    // the bar should still offer it on the next page.
    if (!installed && isAndroid) {
      link.addEventListener('click', function () {
        setTimeout(hide, 2000);
      });
    }

    bar.appendChild(icon);
    bar.appendChild(text);
    bar.appendChild(link);
    bar.appendChild(close);
    document.body.appendChild(bar);
    document.body.classList.add('lnc-app-banner-shown');
    document.body.style.setProperty('--lnc-app-banner-h', bar.offsetHeight + 'px');
  }

  function decide(installed) {
    if (installed && cfg.appPage && storageGet('sessionStorage', STAY_KEY) !== '1') {
      showPrompt();
    } else {
      showBanner(installed);
    }
  }

  function start() {
    var remembered = storageGet('localStorage', INSTALLED_KEY) === platformName;
    if (isAndroid && navigator.getInstalledRelatedApps) {
      // Chrome knows, uninstalls included: it overrides what was remembered.
      navigator.getInstalledRelatedApps().then(function (apps) {
        var installed = apps.some(function (app) {
          return app.id === cfg.android.package;
        });
        rememberInstalled(installed);
        decide(installed);
      }, function () {
        decide(remembered);
      });
    } else {
      decide(remembered);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();
