(() => {
  'use strict';
  const sidebar = document.querySelector('#sidebar');
  const menuToggle = document.querySelector('[data-menu-toggle]');
  const main = document.querySelector('.main-content');
  const narrow = matchMedia('(max-width: 850px)');
  const setMenu = (open, restore = true) => {
    if (!sidebar || !menuToggle || !main) return;
    const active = narrow.matches && open;
    const wasOpen = sidebar.classList.contains('open');
    sidebar.inert = narrow.matches && !active;
    sidebar.classList.toggle('open', active);
    document.body.classList.toggle('menu-open', active);
    menuToggle.setAttribute('aria-expanded', String(active));
    main.inert = active;
    if (active) sidebar.querySelector('.sidebar-close')?.focus();
    else if (wasOpen && restore && narrow.matches) menuToggle.focus();
  };
  menuToggle?.addEventListener('click', () => setMenu(true));
  document.querySelectorAll('[data-menu-close]').forEach((button) => button.addEventListener('click', () => setMenu(false)));
  narrow.addEventListener('change', () => setMenu(false, false));
  setMenu(false, false);

  const nav = document.querySelector('#luna-main-nav');
  const find = document.querySelector('[data-menu-find]');
  if (nav && find) {
    const search = find.querySelector('input');
    const results = find.querySelector('[data-menu-results]');
    const groups = [...nav.querySelectorAll('details')];
    const route = location.pathname;
    const links = [...nav.querySelectorAll('a[href]')];
    const current = links.filter(a => route === a.pathname || route.startsWith(a.pathname + '/'))
      .sort((a,b) => b.pathname.length - a.pathname.length)[0];
    for (const link of links) link.classList.toggle('active', link === current);
    if (current) {
      current.setAttribute('aria-current', 'location');
      if (current.closest('details')) current.closest('details').open = true;
    }
    let saved = null;
    const normalize = (value) => value.normalize('NFD').replace(/\p{Diacritic}/gu, '').toLocaleLowerCase('it');
    search.addEventListener('input', () => {
      const terms = normalize(search.value).trim().split(/\s+/).filter(Boolean);
      if (terms.length && !saved) saved = groups.map(group => group.open);
      let matches = 0;
      for (const link of links) {
        const label = normalize((link.closest('details')?.querySelector('summary')?.textContent || '') + ' ' + link.textContent);
        const match = terms.every(term => label.includes(term));
        link.hidden = !match;
        if (match) matches++;
      }
      groups.forEach((group, i) => {
        group.hidden = !!terms.length && !group.querySelector('a:not([hidden])');
        if (terms.length) group.open = !group.hidden;
        else if (saved) group.open = saved[i];
      });
      if (!terms.length) saved = null;
      results.textContent = terms.length ? (matches === 0 ? 'Nessuna funzione trovata' : `${matches} ${matches === 1 ? 'funzione' : 'funzioni'}`) : '';
    });
    search.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && search.value.trim()) {
        event.preventDefault();
        nav.querySelector('a:not([hidden])')?.focus();
      }
      if (event.key === 'Escape' && search.value) {
        event.stopPropagation();
        search.value = '';
        search.dispatchEvent(new Event('input'));
      }
    });
    find.hidden = false;
  }
  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape' || event.defaultPrevented || document.querySelector('dialog[open]')) return;
    const popup = document.querySelector('.topbar-popover[open]');
    if (popup) { popup.open = false; popup.querySelector('summary')?.focus(); }
    else if (sidebar?.classList.contains('open')) setMenu(false);
  });

  const confirmDialog = document.querySelector('[data-action-confirm]');
  if (confirmDialog?.showModal) {
    let pending = null;
    let approved = null;
    document.addEventListener('submit', (event) => {
      if (event.defaultPrevented || !(event.target instanceof HTMLFormElement)) return;
      const form = event.target;
      if (approved === form) { approved = null; return; }
      let message = form.dataset.confirm;
      const operation = form.matches('[data-bulk-confirm]') ? form.elements.operation.value : '';
      if (['activate', 'deactivate'].includes(operation)) {
        const count = document.querySelectorAll('[data-row-select]:checked').length;
        message = `Vuoi ${operation === 'activate' ? 'attivare' : 'disattivare'} ${count} record selezionati su questa pagina?`;
      }
      if (!message) return;
      event.preventDefault();
      if (confirmDialog.open) return;
      pending = {form, submitter: event.submitter};
      confirmDialog.querySelector('[data-confirm-message]').textContent = message;
      confirmDialog.returnValue = '';
      confirmDialog.showModal();
      confirmDialog.querySelector('[value="cancel"]').focus();
    }, true);
    confirmDialog.addEventListener('close', () => {
      const item = pending;
      pending = null;
      if (!item || confirmDialog.returnValue !== 'confirm') return;
      approved = item.form;
      try { item.submitter ? item.form.requestSubmit(item.submitter) : item.form.requestSubmit(); }
      finally { approved = null; }
    });
  } else {
    document.querySelectorAll('form[data-confirm]').forEach(form => form.addEventListener('submit', event => {
      if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    }, true));
  }

  const dialog = document.querySelector('[data-release-dialog]');
  if (!dialog?.showModal) return;
  const heading = dialog.querySelector('h2');
  const select = dialog.querySelector('[data-release-select]');
  const content = dialog.querySelector('[data-release-content]');
  const acknowledge = dialog.querySelector('[data-release-ack]');
  const error = dialog.querySelector('[data-release-error]');
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
  const routeBase = '/help/whats-new/';
  let releases = [], postponed = false, busy = false, fetching = false, interacted = false, previousFocus;
  const request = async (endpoint, body) => {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 4500);
    try {
      const response = await fetch(routeBase + endpoint, {
        ...(body ? {method: 'POST', body: new URLSearchParams(body), keepalive: endpoint === 'defer'} : {}),
        cache: 'no-store', redirect: 'error', signal: controller.signal,
      });
      if (!response.ok) throw new Error('Release request failed');
      return await response.json();
    } finally { clearTimeout(timer); }
  };
  const el = (tag, text, className) => {
    const value = document.createElement(tag);
    value.textContent = text;
    if (className) value.className = className;
    return value;
  };
  const render = () => {
    const release = releases.find(note => note.release_id === select.value);
    if (!release) return;
    error.hidden = true;
    const list = el('ul', '', 'luna-release-entries');
    for (const entry of release.entries) {
      const row = el('li', '');
      const category = el('span', entry.category_label, 'luna-release-category');
      category.dataset.category = entry.category;
      row.append(category, el('h3', entry.title), el('p', entry.summary));
      for (const link of entry.links) {
        const anchor = el('a', link.label);
        anchor.href = link.url;
        row.append(anchor);
      }
      list.append(row);
    }
    content.replaceChildren(list);
  };
  const setReleases = (items) => {
    const previous = select.value;
    const signature = (all) => JSON.stringify(all);
    if (signature(releases) === signature(items)) return;
    releases = items;
    select.replaceChildren(...releases.map(note => new Option(note.display_version, note.release_id)));
    if (releases.some(note => note.release_id === previous)) select.value = previous;
    render();
  };
  select.addEventListener('change', render);
  const mayOpen = () => !postponed && !interacted && !document.hidden && !document.querySelector('dialog[open], .topbar-popover[open], .sidebar.open')
    && !document.activeElement?.matches('input, textarea, select, [contenteditable=true]');
  const refresh = async () => {
    if (busy || postponed || fetching || (!dialog.open && !mayOpen())) return;
    fetching = true;
    try {
      const data = await request('pending');
      if (postponed || busy) return;
      setReleases(data.releases);
      if (dialog.open && !releases.length) dialog.close();
      else if (!dialog.open && releases.length && mayOpen()) {
        previousFocus = document.activeElement;
        dialog.showModal();
        heading.focus();
      }
    } catch { /* Optional, never block the current screen. */ }
    finally { fetching = false; }
  };
  const postpone = () => {
    postponed = true;
    dialog.close();
    void request('defer', {_token: csrf}).catch(() => {});
  };
  dialog.querySelectorAll('[data-release-later]').forEach(button => button.addEventListener('click', postpone));
  dialog.addEventListener('cancel', (event) => { event.preventDefault(); postpone(); });
  dialog.addEventListener('close', () => {
    if (previousFocus && previousFocus !== document.body && previousFocus.isConnected) previousFocus.focus({preventScroll: true});
    else document.querySelector('#main-page')?.focus({preventScroll: true});
  });
  acknowledge.addEventListener('click', async () => {
    if (busy || !select.value) return;
    const id = select.value;
    acknowledge.setAttribute('aria-disabled', 'true');
    acknowledge.textContent = 'Salvataggio…';
    error.hidden = true;
    busy = true;
    try {
      const result = await request('acknowledge', {_token: csrf, release: id});
      if (!result.saved) throw new Error('Not saved');
      if (!postponed) {
        setReleases(releases.filter(note => note.release_id !== id));
        if (!releases.length) dialog.close();
        else select.focus();
      }
    } catch {
      error.textContent = 'Non ho potuto registrare la presa visione. Riprova oppure scegli Più tardi.';
      error.hidden = false;
      if (dialog.open) error.scrollIntoView({block: 'nearest'});
    } finally {
      busy = false;
      acknowledge.removeAttribute('aria-disabled');
      acknowledge.textContent = 'Ho letto questa versione';
    }
  });
  document.addEventListener('input', event => { if (!dialog.contains(event.target)) interacted = true; });
  window.addEventListener('focus', refresh);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) void refresh(); });
  window.addEventListener('pageshow', refresh);
  void refresh();
})();
