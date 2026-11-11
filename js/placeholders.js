(function () {
  'use strict';

  var DEFAULTS = {
    enabled: false,
    suppressed: false,
    category: 'C0004',
    heading: 'Content blocked by cookie preferences',
    message: 'Update your cookie preferences to view this embedded content.',
    buttonLabel: 'Manage cookie preferences'
  };

  function settings() {
    var configured = (
      window.drupalSettings &&
      window.drupalSettings.pennOnetrust &&
      window.drupalSettings.pennOnetrust.placeholders
    ) || {};
    return Object.assign({}, DEFAULTS, configured);
  }

  function escapeHtml(value) {
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function activeGroups(eventGroups) {
    if (Array.isArray(eventGroups)) {
      return eventGroups;
    }
    return String(window.OnetrustActiveGroups || window.OptanonActiveGroups || '')
      .split(',')
      .filter(Boolean);
  }

  function hasConsent(category, eventGroups) {
    return activeGroups(eventGroups).indexOf(category) !== -1;
  }

  function categoryFromElement(element) {
    var category = element.getAttribute('data-onetrust-category');
    if (category) {
      return category;
    }
    var match = String(element.className || '').match(/\boptanon-category-(C\d{4})\b/i);
    return match ? match[1].toUpperCase() : settings().category;
  }

  function isUtilityIframe(iframe) {
    var width = iframe.getAttribute('width');
    var height = iframe.getAttribute('height');
    var style = String(iframe.getAttribute('style') || '').toLowerCase();

    return iframe.hidden ||
      iframe.getAttribute('aria-hidden') === 'true' ||
      (width === '0' && height === '0') ||
      style.indexOf('display:none') !== -1 ||
      style.indexOf('display: none') !== -1 ||
      style.indexOf('visibility:hidden') !== -1 ||
      style.indexOf('visibility: hidden') !== -1;
  }

  function isBlockedIframe(iframe) {
    return iframe.matches('iframe[data-src][class*="optanon-category-"]') &&
      !iframe.closest('[data-penn-onetrust-placeholder="true"]') &&
      !iframe.hasAttribute('data-penn-onetrust-released') &&
      !isUtilityIframe(iframe);
  }

  // The iframe a placeholder gates, whether it is inside the placeholder or
  // has been released next to it. Not looked up by data-src: when consent is
  // given, OneTrust unblocks the iframe itself (sets src, removes data-src),
  // often before this script runs.
  function placeholderIframe(wrapper) {
    return wrapper.pennOnetrustIframe || wrapper.querySelector('iframe');
  }

  // The gated URL, remembered on the placeholder the first time it is seen
  // because OneTrust removes data-src when it unblocks the iframe.
  function gatedSrc(wrapper, iframe) {
    var src = iframe.getAttribute('data-src');
    if (src) {
      wrapper.setAttribute('data-penn-onetrust-src', src);
      return src;
    }
    return wrapper.getAttribute('data-penn-onetrust-src') || iframe.getAttribute('src') || '';
  }

  // On consent, move the iframe out of the placeholder to where the original
  // markup had it, so theme CSS that sizes embeds (direct-child selectors,
  // percentage heights in aspect-ratio containers) applies exactly as it
  // would without the placeholder. Moving an iframe reloads it, so this
  // happens before src is set.
  function releaseIframe(wrapper, iframe) {
    if (iframe.parentNode !== wrapper) {
      return;
    }
    wrapper.pennOnetrustIframe = iframe;
    iframe.setAttribute('data-penn-onetrust-released', 'true');
    wrapper.parentNode.insertBefore(iframe, wrapper);
    wrapper.hidden = true;
  }

  // On withdrawn consent, put the iframe back inside the placeholder.
  function restoreIframe(wrapper, iframe) {
    if (iframe.parentNode === wrapper) {
      return;
    }
    wrapper.appendChild(iframe);
    iframe.removeAttribute('data-penn-onetrust-released');
    wrapper.hidden = false;
  }

  function buildMessage(config) {
    var message = document.createElement('div');
    message.className = 'penn-onetrust-placeholder__message';
    message.setAttribute('role', 'status');
    message.innerHTML = ''
      + '<p class="penn-onetrust-placeholder__heading">' + escapeHtml(config.heading) + '</p>'
      + '<p class="penn-onetrust-placeholder__text">' + escapeHtml(config.message) + '</p>'
      + '<button type="button" class="penn-onetrust-placeholder__button" data-penn-onetrust-preferences>'
      + escapeHtml(config.buttonLabel)
      + '</button>';
    return message;
  }

  function decorateBlockedIframes() {
    var config = settings();
    if (!config.enabled || config.suppressed) {
      return;
    }

    document.querySelectorAll('iframe[data-src][class*="optanon-category-"]').forEach(function (iframe) {
      if (!isBlockedIframe(iframe)) {
        return;
      }

      var wrapper = document.createElement('div');
      wrapper.className = 'penn-onetrust-placeholder';
      wrapper.setAttribute('data-penn-onetrust-placeholder', 'true');
      wrapper.setAttribute('data-penn-onetrust-runtime', 'true');
      wrapper.setAttribute('data-onetrust-category', categoryFromElement(iframe));

      iframe.parentNode.insertBefore(wrapper, iframe);
      wrapper.appendChild(buildMessage(config));
      wrapper.appendChild(iframe);
    });
  }

  function updatePlaceholders(eventGroups) {
    decorateBlockedIframes();

    document.querySelectorAll('[data-penn-onetrust-placeholder="true"]').forEach(function (wrapper) {
      var category = wrapper.getAttribute('data-onetrust-category') || 'C0004';
      // When the banner is suppressed (non-production host), OneTrust never
      // loads and can never grant consent: load everything so the site under
      // test behaves as fully consented.
      var consented = settings().suppressed || hasConsent(category, eventGroups);
      var message = wrapper.querySelector('.penn-onetrust-placeholder__message');
      var iframe = placeholderIframe(wrapper);

      wrapper.classList.toggle('is-consented', consented);
      if (message) {
        message.hidden = consented;
      }
      if (!iframe || !wrapper.parentNode) {
        return;
      }
      var src = gatedSrc(wrapper, iframe);
      if (consented) {
        releaseIframe(wrapper, iframe);
        if (src && iframe.getAttribute('src') !== src) {
          iframe.setAttribute('src', src);
        }
      }
      else {
        iframe.removeAttribute('src');
        // Put data-src back so OneTrust can unblock it again later.
        if (src && !iframe.hasAttribute('data-src')) {
          iframe.setAttribute('data-src', src);
        }
        restoreIframe(wrapper, iframe);
      }
    });
  }

  function openPreferences() {
    if (window.OneTrust && typeof window.OneTrust.ToggleInfoDisplay === 'function') {
      window.OneTrust.ToggleInfoDisplay();
      return;
    }
    if (window.Optanon && typeof window.Optanon.ToggleInfoDisplay === 'function') {
      window.Optanon.ToggleInfoDisplay();
    }
  }

  document.addEventListener('click', function (event) {
    if (event.target.closest('[data-penn-onetrust-preferences]')) {
      event.preventDefault();
      openPreferences();
    }
  });

  window.addEventListener('OneTrustGroupsUpdated', function (event) {
    updatePlaceholders(event.detail);
  });
  window.addEventListener('OTConsentApplied', function () {
    updatePlaceholders();
  });

  if (window.MutationObserver) {
    new MutationObserver(function () {
      updatePlaceholders();
    }).observe(document.documentElement, {
      childList: true,
      subtree: true
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      updatePlaceholders();
    });
  }
  else {
    updatePlaceholders();
  }
})();
