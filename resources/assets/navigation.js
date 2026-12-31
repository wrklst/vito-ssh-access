/* SSH Access for VitoDeploy — runs on Vito's own pages.
 *
 * It adds an entry "SSH Access" to Vito's main navigation, with the number of grants that need a look, and an entry
 * "SSH Access" to the menu of every server, next to Vito's own "SSH Keys". Both open the plugin's page inside
 * Vito's layout, in place of the page's content: the first for all servers, the second for the accounts of that
 * server. Vito's header and navigation stay where they are. The page itself runs in a frame of its own address,
 * so neither side's styles or scripts can disturb the other.
 *
 * From Vito 4.4 on, Vito shows both entries itself (data-native): they lead to the plugin's own page, and this
 * script only adds the icon and the number and opens the page inside the layout instead. If the script fails, the
 * entries still work.
 *
 * Up to Vito 4.3 there is no place for plugins in the navigation. The entries are then put in place after each
 * render and borrow the markup of Vito's own entries to look native. If Vito's markup changes and the navigation is
 * not found, nothing happens: the page stays reachable at its own address and from the Features of every server. */
(() => {
  'use strict';

  const me = document.currentScript;
  if (!me || window.__sshAccess) return;
  window.__sshAccess = true;

  const OVERVIEW = me.dataset.overview;
  const SUMMARY = me.dataset.summary;
  const PAGE = me.dataset.page;
  const NATIVE = me.hasAttribute('data-native');
  const PARAM = 'ssh-access';
  // The overviews of the WordPress and the Docker plugin open the same way. Only one of them can be shown.
  const SIBLINGS = ['wordpress-overview', 'docker-overview'];
  const SIBLING_ITEMS = '[data-wordpress-overview-item], [data-docker-overview-item]';
  const ITEM = 'data-ssh-access-item';
  const HOST = 'ssh-access-host';
  const OPEN = 'ssh-access-open';
  const ALL = 'all';
  let summary = null; // {grants, failed} once known
  let summaryAt = 0;
  let scheduled = false;

  // A key, drawn for this plugin in the manner of Vito's outlined icons.
  const ICON =
    '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="7.5" cy="15.5" r="4.5"/><path d="M10.7 12.3 20 3"/><path d="m16 7 3 3"/><path d="m13.5 9.5 2 2"/></svg>';

  const STYLE = `
html.${OPEN} main[data-slot="sidebar-inset"] > :not(header):not(#${HOST}) { display: none !important; }
#${HOST} { display: flex; flex: 1 1 auto; min-height: 0; }
#${HOST} > iframe { flex: 1 1 auto; width: 100%; height: calc(100svh - 3rem); border: 0; background: transparent; }
[${ITEM}] a { position: relative; }
[${ITEM}] svg { width: 1rem !important; height: 1rem !important; flex: none; }
[${ITEM}="main"] [data-label] { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
[${ITEM}="main"] [data-count] { position: absolute; top: 1px; right: 1px; min-width: 14px; height: 14px; padding: 0 3px; border-radius: 999px;
  background: #dc2626; color: #fff; font: 600 9px/14px ui-sans-serif, system-ui, sans-serif; text-align: center; pointer-events: none; }
[${ITEM}] [data-count]:empty { display: none; }`;

  /** What is open: "all", the ID of a server, or null. */
  function opened() {
    const value = new URLSearchParams(location.search).get(PARAM);
    if (value === null) return null;
    return /^\d+$/.test(value) ? value : ALL;
  }

  /** The server whose pages Vito shows right now, from the address. */
  function currentServer() {
    const match = location.pathname.match(/^\/servers\/(\d+)(\/|$)/);
    return match ? match[1] : null;
  }

  function path(link) {
    return new URL(link.href, location.href).pathname.replace(/\/+$/, '');
  }

  /**
   * The entry Vito shows for the plugin (from 4.4 on): the plugin's own page, for one server with "?server=".
   * value: "all" for the main navigation, the ID of a server for its menu.
   */
  function nativeEntry(value) {
    for (const link of document.querySelectorAll('ul[data-slot="sidebar-menu"] a[href]')) {
      const url = new URL(link.href, location.href);
      if (url.pathname.replace(/\/+$/, '') === PAGE && (url.searchParams.get('server') || ALL) === value) {
        return link.closest('li');
      }
    }
    return null;
  }

  /** The entry of Vito's navigation whose address is the wanted one; ours goes right after it (up to 4.3). */
  function entry(wanted) {
    for (const link of document.querySelectorAll('ul[data-slot="sidebar-menu"] a[data-slot="sidebar-menu-button"]')) {
      if (path(link) === wanted && !link.closest(`[${ITEM}]`) && !link.closest(SIBLING_ITEMS)) {
        return link.closest('li');
      }
    }
    return null;
  }

  function withParam(value) {
    const url = new URL(location.href);
    value === null ? url.searchParams.delete(PARAM) : url.searchParams.set(PARAM, value);
    if (value !== null) SIBLINGS.forEach((other) => url.searchParams.delete(other));
    return url.pathname + url.search + url.hash;
  }

  function onClick(event) {
    if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return;
    event.preventDefault();
    event.stopPropagation();
    open(event.currentTarget.dataset.opens);
  }

  /** Vito's own entry, with the plugin's icon, the number and the click that opens the page in place (from 4.4 on). */
  function nativeItem(kind, value) {
    const item = nativeEntry(value);
    const link = item && item.querySelector('a');
    if (!link) return null;
    if (item.getAttribute(ITEM) !== kind) item.setAttribute(ITEM, kind);
    // Vito offers plugins only Lucide icons; the entry gets the plugin's own in place of the stand-in.
    if (!link.querySelector('svg[data-ssh-access-icon]')) {
      const stand = link.querySelector('svg');
      const icon = ICON.replace('<svg ', '<svg data-ssh-access-icon ');
      if (stand) stand.outerHTML = icon;
      else link.insertAdjacentHTML('afterbegin', icon);
    }
    if (kind === 'main' && !link.querySelector('[data-count]')) link.insertAdjacentHTML('beforeend', '<span data-count></span>');
    // React may put a new element in its place; that one gets the click, too.
    if (!link.__sshAccess) {
      link.__sshAccess = true;
      link.addEventListener('click', onClick);
    }
    return item;
  }

  /** Up to Vito 4.3: a copy of one of Vito's entries, made into ours and put right after it. */
  function createItem(kind, after) {
    const item = after.cloneNode(true);
    item.setAttribute(ITEM, kind);
    item.hidden = false;
    const link = item.querySelector('a');
    if (!link) return null;
    link.removeAttribute('data-state');
    link.title = kind === 'main' ? 'SSH Access' : 'Who can log in to this server';
    link.setAttribute('aria-label', kind === 'main' ? 'SSH Access' : 'SSH access to this server');
    // In the main navigation only the icon takes up room, as in Vito's own entries; the menu of a server has labels.
    link.innerHTML = kind === 'main' ? `${ICON}<span data-label>SSH Access</span><span data-count></span>` : `${ICON}<span>SSH Access</span>`;
    link.addEventListener('click', onClick);
    after.after(item);
    return item;
  }

  /**
   * Find or make an entry and keep it up to date.
   * kind: "main" for the navigation of Vito, "server" for the menu of a server. value: what the entry opens.
   * after: up to Vito 4.3, the entry of Vito's that ours follows.
   */
  function addEntry(kind, after, value) {
    let item;

    if (NATIVE) {
      item = nativeItem(kind, value);
    } else if (after && after.parentElement) {
      item = after.parentElement.querySelector(`[${ITEM}="${kind}"]`) || createItem(kind, after);
    }
    if (!item || !item.parentElement) return;

    const list = item.parentElement;
    // Only real changes are written: this runs after every change to the page, and writing would be one.
    const link = item.querySelector('a');
    if (!link) return;
    const active = String(opened() === value);
    if (link.dataset.opens !== value) link.dataset.opens = value;
    // Vito's own entry keeps its address: it is where the link leads when this script is not there.
    if (!NATIVE && link.getAttribute('href') !== withParam(value)) link.setAttribute('href', withParam(value));
    if (link.dataset.active !== active) link.dataset.active = active;

    const count = item.querySelector('[data-count]');
    const number = summary && summary.failed > 0 ? String(summary.failed) : '';
    if (count && count.textContent !== number) count.textContent = number;

    // While the overview is open, the entry of the page underneath is not the active one.
    if (opened() === value) {
      for (const other of list.querySelectorAll('a[data-active="true"]')) {
        if (other !== link) {
          other.dataset.active = 'false';
          other.dataset.sshAccessWasActive = '';
        }
      }
    } else {
      for (const other of list.querySelectorAll('a[data-ssh-access-was-active]')) {
        other.dataset.active = 'true';
        delete other.dataset.sshAccessWasActive;
      }
    }
  }

  function addEntries() {
    addEntry('main', NATIVE ? null : entry('/sites'), ALL);

    const server = currentServer();
    // Next to Vito's own page for the keys of the server.
    if (server) addEntry('server', NATIVE ? null : entry(`/servers/${server}/ssh-keys`) || entry(`/servers/${server}/services`), server);
  }

  function open(value) {
    if (opened() !== value) history.pushState(history.state, '', withParam(value));
    render();
  }

  /** Show or remove the frame, depending on the address. */
  function render() {
    const main = document.querySelector('main[data-slot="sidebar-inset"]');
    let host = document.getElementById(HOST);
    const value = opened();

    if (value !== null && main) {
      const src = OVERVIEW + (value === ALL ? '' : `&server=${value}`);
      if (host && host.dataset.src !== src) {
        host.remove();
        host = null;
      }
      if (!host) {
        host = document.createElement('div');
        host.id = HOST;
        host.dataset.src = src;
        const frame = document.createElement('iframe');
        frame.title = 'SSH Access';
        frame.src = src;
        host.append(frame);
        const header = main.querySelector(':scope > header');
        header ? header.after(host) : main.prepend(host);
      }
      document.documentElement.classList.add(OPEN);
    } else {
      if (host) host.remove();
      document.documentElement.classList.remove(OPEN);
    }

    addEntries();
  }

  async function loadSummary() {
    if (Date.now() - summaryAt < 60000) return;
    summaryAt = Date.now();
    try {
      const response = await fetch(SUMMARY, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
      if (!response.ok || !(response.headers.get('content-type') || '').includes('json')) return;
      summary = await response.json();
      addEntries();
    } catch {
      // Not signed in, or offline: the entry simply has no number.
    }
  }

  function schedule() {
    if (scheduled) return;
    scheduled = true;
    requestAnimationFrame(() => {
      scheduled = false;
      try {
        render();
        if (NATIVE ? nativeEntry(ALL) : entry('/sites')) loadSummary();
      } catch {
        // Vito's markup is not what this script expects. It stays out of the way.
      }
    });
  }

  const style = document.createElement('style');
  style.textContent = STYLE;
  document.head.append(style);

  window.addEventListener('message', (event) => {
    if (event.origin !== location.origin) return;
    // The frame reports when something was asked for or finished, so the number in the navigation follows.
    if (event.data === 'ssh-access:changed') {
      summaryAt = 0;
      loadSummary();
    }
    // "All servers" inside the frame of one server.
    if (event.data === 'ssh-access:all' && opened() !== null) open(ALL);
  });
  // The other overviews are opened by a click on their entry, which keeps the rest of the address. Ours leaves first.
  document.addEventListener(
    'click',
    (event) => {
      const target = event.target instanceof Element ? event.target.closest(SIBLING_ITEMS) : null;
      if (target && opened() !== null) history.replaceState(history.state, '', withParam(null));
    },
    true,
  );
  window.addEventListener('popstate', schedule);
  new MutationObserver(schedule).observe(document.documentElement, { childList: true, subtree: true });
  document.readyState === 'loading' ? document.addEventListener('DOMContentLoaded', schedule) : schedule();
})();
