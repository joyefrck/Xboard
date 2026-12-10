(function (root, factory) {
  var api = factory();

  if (typeof module === 'object' && module.exports) {
    module.exports = api;
  }

  if (!root || !root.document) return;

  function start() {
    api.mount(root);
  }

  if (root.document.body) {
    start();
  } else {
    root.document.addEventListener('DOMContentLoaded', start, { once: true });
  }
})(typeof window !== 'undefined' ? window : null, function () {
  'use strict';

  var PAGE_ROUTES = Object.freeze({
    '/plan': 'plan',
    '/invite': 'invite',
    '/knowledge': 'knowledge',
    '/order': 'order',
    '/profile': 'profile',
    '/wallet/recharge': 'recharge',
    '/ticket': 'ticket',
    '/node': 'node',
    '/traffic': 'traffic'
  });

  var USER_SHELL_ROUTES = Object.freeze({
    '/dashboard': true,
    '/plan': true,
    '/invite': true,
    '/knowledge': true,
    '/order': true,
    '/profile': true,
    '/wallet/recharge': true,
    '/ticket': true,
    '/node': true,
    '/traffic': true
  });

  var mountedWindows = typeof WeakMap === 'function' ? new WeakMap() : null;

  function normalizeRoute(hash) {
    var route = String(hash || '').trim().replace(/^#/, '');
    var queryIndex = route.indexOf('?');
    if (queryIndex !== -1) route = route.slice(0, queryIndex);
    if (!route) return '/';
    if (route.charAt(0) !== '/') route = '/' + route;
    route = route.replace(/\/{2,}/g, '/').replace(/\/$/, '');
    return route || '/';
  }

  function resolvePageKey(hash) {
    var route = normalizeRoute(hash);
    if (route.indexOf('/plan/') === 0) return 'checkout';
    if (route.indexOf('/order/') === 0) return 'order-detail';
    return PAGE_ROUTES[route] || '';
  }

  function isUserShellRoute(hash) {
    var route = normalizeRoute(hash);
    return Boolean(
      USER_SHELL_ROUTES[route]
      || route.indexOf('/plan/') === 0
      || route.indexOf('/order/') === 0
    );
  }

  function applyRouteMarkers(targetWindow) {
    var body = targetWindow && targetWindow.document && targetWindow.document.body;
    if (!body) return;

    var hash = targetWindow.location && targetWindow.location.hash;
    var pageKey = resolvePageKey(hash);

    if (pageKey) {
      body.setAttribute('data-er-page', pageKey);
    } else {
      body.removeAttribute('data-er-page');
    }

    if (isUserShellRoute(hash)) {
      body.setAttribute('data-er-user-shell', 'true');
    } else {
      body.removeAttribute('data-er-user-shell');
    }
  }

  function normalizeInviteCopyLabels(targetWindow) {
    var targetDocument = targetWindow && targetWindow.document;
    var hash = targetWindow && targetWindow.location && targetWindow.location.hash;
    if (resolvePageKey(hash) !== 'invite' || !targetDocument || typeof targetDocument.querySelectorAll !== 'function') {
      return;
    }

    var buttons = targetDocument.querySelectorAll('button');
    Array.prototype.forEach.call(buttons, function (button) {
      if (String(button.textContent || '').trim() !== '复制链接') return;
      var content = typeof button.querySelector === 'function' && button.querySelector('.n-button__content');
      (content || button).textContent = '复制';
      if (typeof button.setAttribute === 'function') button.setAttribute('aria-label', '复制邀请码');
    });
  }

  function normalizeTrafficPage(targetWindow) {
    var doc = targetWindow && targetWindow.document;
    if (resolvePageKey(targetWindow.location && targetWindow.location.hash) !== 'traffic'
      || !doc || typeof doc.querySelector !== 'function') return;
    var content = doc.querySelector('section.cus-scroll-y .n-card__content');
    if (!content) return;
    if (!content.querySelector('.er-usage-heading')) {
      var heading = doc.createElement('header');
      heading.className = 'er-usage-heading';
      heading.innerHTML = '<div><h1>用量查询</h1><p>查看本月已统计的流量使用明细</p></div><span>本月明细</span>';
      content.insertBefore(heading, content.firstChild);
    }
    var note = content.querySelector('.n-alert-body__content');
    var text = '仅展示本月已统计的记录。实际上行、实际下行为原始用量，总计为按节点倍率计算的计费用量。';
    if (note && note.textContent !== text) note.textContent = text;
  }

  function syncRoutePresentation(targetWindow) {
    applyRouteMarkers(targetWindow);
    normalizeInviteCopyLabels(targetWindow);
    normalizeTrafficPage(targetWindow);
    addUsdtKnowledgeLinks(targetWindow);
  }

  var USDT_KNOWLEDGE_TITLE = '新人如何购买 USDT';
  var USDT_KNOWLEDGE_ID = '10';

  function extractPaymentMethodName(label) {
    var text = '';
    Array.prototype.forEach.call(label.childNodes || [], function (node) {
      if (node.nodeType === 3) {
        text += node.nodeValue || '';
      } else if (
        node.nodeType === 1 &&
        !node.classList.contains('er-usdt-knowledge-link') &&
        !node.classList.contains('er-payment-discount-badge') &&
        !node.classList.contains('er-payment-fee-badge') &&
        !node.hasAttribute('data-er-payment-badge')
      ) {
        text += node.textContent || '';
      }
    });
    return text.trim();
  }

  function addUsdtKnowledgeLinks(targetWindow) {
    var doc = targetWindow && targetWindow.document;
    var page = resolvePageKey(targetWindow.location && targetWindow.location.hash);
    if (page !== 'order-detail' || !doc || !doc.querySelectorAll) return;
    var labels = doc.querySelectorAll('section.cus-scroll-y div.whitespace-nowrap');
    Array.prototype.forEach.call(labels, function (label) {
      if (label.querySelector('.er-usdt-knowledge-link') || !/^USDT(?:支付)?$/i.test(extractPaymentMethodName(label))) return;
      var link = doc.createElement('a');
      link.className = 'er-usdt-knowledge-link';
      link.textContent = USDT_KNOWLEDGE_TITLE;
      link.href = '/app#/knowledge?id=' + USDT_KNOWLEDGE_ID;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      link.setAttribute('aria-label', USDT_KNOWLEDGE_TITLE + '（新标签页打开）');
      link.addEventListener('click', function (event) { event.stopPropagation(); });
      label.classList.add('er-usdt-knowledge-label');
      label.appendChild(link);
    });
  }

  function createKnowledgeDeepLink(targetWindow) {
    var openedHash = '';
    return function () {
      var hash = targetWindow.location.hash;
      if (resolvePageKey(hash) !== 'knowledge') { openedHash = ''; return; }
      if (hash === openedHash) return;
      var query = new targetWindow.URLSearchParams(hash.split('?')[1] || '');
      if (query.get('id') !== USDT_KNOWLEDGE_ID) return;
      var doc = targetWindow.document;
      if (!doc.querySelectorAll) return;
      var entries = doc.querySelectorAll('section.cus-scroll-y .n-list-item');
      Array.prototype.some.call(entries, function (entry) {
        var title = entry.querySelector('.font-semibold');
        if (!title || title.textContent.trim() !== USDT_KNOWLEDGE_TITLE) return false;
        openedHash = hash;
        entry.click();
        return true;
      });
    };
  }

  function createPurchaseNotice(targetWindow) {
    var doc = targetWindow.document;
    var previousRoute = '';
    var acknowledged = false;
    var dialog = null;

    function close() {
      if (!dialog) return;
      var current = dialog;
      dialog = null;
      current.close();
      current.remove();
      doc.body.removeAttribute('data-er-purchase-notice');
    }

    function returnToStore() {
      acknowledged = false;
      close();
      targetWindow.location.hash = '#/plan';
      sync();
    }

    function sync() {
      var route = normalizeRoute(targetWindow.location.hash);
      if (route === previousRoute) return;
      var previousPage = resolvePageKey(previousRoute);
      var page = resolvePageKey(route);
      previousRoute = route;
      close();

      // Funding the account opens directly, including its next payment screen.
      if (page === 'recharge') {
        acknowledged = true;
        return;
      }
      if (page !== 'checkout' && page !== 'order-detail') {
        acknowledged = false;
        return;
      }
      // Creating an order after acknowledging its checkout is one purchase flow.
      if (acknowledged && (previousPage === 'checkout' || previousPage === 'recharge') && page === 'order-detail') return;
      acknowledged = false;

      dialog = doc.createElement('dialog');
      dialog.className = 'er-purchase-notice';
      dialog.setAttribute('aria-labelledby', 'er-purchase-notice-title');
      dialog.setAttribute('aria-describedby', 'er-purchase-notice-description');
      dialog.innerHTML = '<div class="er-purchase-notice__eyebrow">购买前请阅读</div>'
        + '<h2 id="er-purchase-notice-title">服务支持与反馈须知</h2>'
        + '<div id="er-purchase-notice-description" class="er-purchase-notice__content">'
        + '<p>如您在购买、支付或节点使用过程中遇到问题，请通过<strong>站内工单</strong>或<strong>官方 Telegram 群</strong>联系我们，客服会及时跟进处理。</p>'
        + '<p>为便于核实和解决问题，请统一通过上述官方渠道反馈，勿通过其他渠道发起投诉或施压。</p>'
        + '<p class="er-purchase-notice__policy">违反此约定的行为一经核实，我们将<strong>停止提供服务并停用相关账号</strong>。感谢您的理解与配合。</p>'
        + '</div><div class="er-purchase-notice__actions">'
        + '<button type="button" data-er-notice-back>返回商店</button>'
        + '<button type="button" class="er-purchase-notice__continue" data-er-notice-continue>我已了解，继续</button>'
        + '</div>';
      dialog.querySelector('[data-er-notice-back]').addEventListener('click', returnToStore);
      dialog.querySelector('[data-er-notice-continue]').addEventListener('click', function () {
        acknowledged = true;
        close();
      });
      dialog.addEventListener('cancel', function (event) {
        event.preventDefault();
        returnToStore();
      });
      doc.body.appendChild(dialog);
      doc.body.setAttribute('data-er-purchase-notice', 'open');
      // A modal dialog uses the browser top layer and makes the background inert.
      dialog.showModal();
    }

    return { sync: sync, destroy: close };
  }

  function mount(targetWindow) {
    if (!targetWindow || !targetWindow.document || !targetWindow.document.body) {
      return function () {};
    }

    if (mountedWindows && mountedWindows.has(targetWindow)) {
      return mountedWindows.get(targetWindow);
    }

    var active = true;
    var purchaseNotice = createPurchaseNotice(targetWindow);
    var openKnowledgeDeepLink = createKnowledgeDeepLink(targetWindow);
    var update = function () {
      if (!active) return;
      syncRoutePresentation(targetWindow);
      purchaseNotice.sync();
      openKnowledgeDeepLink();
    };

    var observer = null;

    targetWindow.addEventListener('hashchange', update);
    targetWindow.addEventListener('popstate', update);
    if (typeof targetWindow.MutationObserver === 'function') {
      observer = new targetWindow.MutationObserver(update);
      observer.observe(targetWindow.document.documentElement || targetWindow.document.body, {
        childList: true,
        subtree: true
      });
    }
    update();

    var unmount = function () {
      if (!active) return;
      active = false;
      targetWindow.removeEventListener('hashchange', update);
      targetWindow.removeEventListener('popstate', update);
      if (observer) observer.disconnect();
      purchaseNotice.destroy();
      targetWindow.document.body.removeAttribute('data-er-page');
      targetWindow.document.body.removeAttribute('data-er-user-shell');
      if (mountedWindows) mountedWindows.delete(targetWindow);
    };

    if (mountedWindows) mountedWindows.set(targetWindow, unmount);
    return unmount;
  }

  return {
    PAGE_ROUTES: PAGE_ROUTES,
    normalizeRoute: normalizeRoute,
    resolvePageKey: resolvePageKey,
    isUserShellRoute: isUserShellRoute,
    applyRouteMarkers: applyRouteMarkers,
    normalizeInviteCopyLabels: normalizeInviteCopyLabels,
    normalizeTrafficPage: normalizeTrafficPage,
    addUsdtKnowledgeLinks: addUsdtKnowledgeLinks,
    createKnowledgeDeepLink: createKnowledgeDeepLink,
    syncRoutePresentation: syncRoutePresentation,
    createPurchaseNotice: createPurchaseNotice,
    mount: mount
  };
});
