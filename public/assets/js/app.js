const closestElement = (target, selector) => target instanceof Element ? target.closest(selector) : null;

(() => {
  'use strict';

  const contentSelector = '.content';
  let navigating = false;
  let navController = null;

  const sameOrigin = url => url.origin === window.location.origin;
  const isHtmlNavigation = anchor => {
    if (!anchor || anchor.target || anchor.hasAttribute('download') || anchor.dataset.noAsync !== undefined) return false;
    const href = anchor.getAttribute('href');
    if (!href || href.startsWith('#') || href.startsWith('mailto:') || href.startsWith('tel:') || href.startsWith('javascript:')) return false;
    const url = new URL(anchor.href, window.location.href);
    if (!sameOrigin(url)) return false;
    const file = url.pathname.split('/').pop() || 'index.php';
    // These endpoints either stream files, terminate the session, or intentionally
    // redirect to/from an external payment provider. They must use normal browser
    // navigation rather than the async fetch/page-swap layer.
    if (['download.php', 'preview.php', 'media.php', 'logout.php', 'checkout.php', 'paypal-resume.php', 'paypal-return.php', 'paypal-cancel.php', 'paypal-webhook.php'].includes(file)) return false;
    return true;
  };

  const setLoading = loading => {
    document.documentElement.classList.toggle('async-loading', loading);
    const content = document.querySelector(contentSelector);
    if (content) content.setAttribute('aria-busy', loading ? 'true' : 'false');
  };

  const syncMenuActiveState = (incomingMenu, currentMenu) => {
    if (!incomingMenu || !currentMenu) return;
    const incomingLinks = new Map([...incomingMenu.querySelectorAll('a[href]')].map(link => [link.getAttribute('href'), link]));
    currentMenu.querySelectorAll('a[href]').forEach(link => {
      const incomingLink = incomingLinks.get(link.getAttribute('href'));
      if (incomingLink) link.classList.toggle('active', incomingLink.classList.contains('active'));
    });
  };

  const syncAuthShell = doc => {
    const incomingTop = doc.querySelector('.top-actions');
    const currentTop = document.querySelector('.top-actions');
    if (incomingTop && currentTop) currentTop.innerHTML = incomingTop.innerHTML;

    const incomingNav = doc.querySelector('.side-nav');
    const currentNav = document.querySelector('.side-nav');
    if (incomingNav && currentNav && incomingNav.dataset.shellState !== currentNav.dataset.shellState) {
      currentNav.innerHTML = incomingNav.innerHTML;
      currentNav.dataset.shellState = incomingNav.dataset.shellState || '';
    }
    syncMenuActiveState(incomingNav, currentNav);
  };

  const applyDocument = (html, url, push = true) => {
    const parser = new DOMParser();
    const doc = parser.parseFromString(html, 'text/html');
    const incoming = doc.querySelector(contentSelector);
    const current = document.querySelector(contentSelector);
    if (!incoming || !current) {
      window.location.href = url;
      return;
    }

    const incomingAdmin = incoming.querySelector('.admin-shell');
    const currentAdmin = current.querySelector('.admin-shell');
    if (incomingAdmin && currentAdmin) {
      const incomingWorkspace = incomingAdmin.querySelector('.admin-workspace');
      const currentWorkspace = currentAdmin.querySelector('.admin-workspace');
      if (!incomingWorkspace || !currentWorkspace) {
        window.location.href = url;
        return;
      }
      currentWorkspace.replaceChildren(...incomingWorkspace.childNodes);
      for (const attribute of incomingAdmin.attributes) {
        if (attribute.name !== 'class') currentAdmin.setAttribute(attribute.name, attribute.value);
      }
      for (const attribute of [...currentAdmin.attributes]) {
        if (attribute.name !== 'class' && !incomingAdmin.hasAttribute(attribute.name)) currentAdmin.removeAttribute(attribute.name);
      }
      syncMenuActiveState(incomingAdmin.querySelector('.admin-menu-nav'), currentAdmin.querySelector('.admin-menu-nav'));
    } else if (!incomingAdmin && !currentAdmin) {
      current.replaceChildren(...incoming.childNodes);
    } else {
      window.location.href = url;
      return;
    }
    document.title = doc.title || document.title;
    syncAuthShell(doc);
    if (push) history.pushState({ app: true }, '', url);
    window.scrollTo({ top: 0, behavior: 'instant' });
    document.dispatchEvent(new CustomEvent('app:navigated', { detail: { url } }));
  };

  const navigate = async (url, options = {}) => {
    if (navigating && navController) navController.abort();
    navController = new AbortController();
    navigating = true;
    setLoading(true);

    try {
      const response = await fetch(url, {
        method: options.method || 'GET',
        body: options.body || null,
        credentials: 'same-origin',
        headers: {
          'X-App-Async': '1',
          'X-Requested-With': 'fetch',
          ...(options.headers || {})
        },
        redirect: 'follow',
        signal: navController.signal
      });

      const contentType = response.headers.get('content-type') || '';
      if (!response.ok || !contentType.includes('text/html')) {
        if (response.redirected) window.location.href = response.url;
        else window.location.href = url;
        return;
      }

      const html = await response.text();
      applyDocument(html, response.url || url, options.push !== false);
    } catch (error) {
      if (error.name !== 'AbortError') {
        console.warn('Application async navigation fallback:', error);
        window.location.href = url;
      }
    } finally {
      navigating = false;
      setLoading(false);
    }
  };

  document.addEventListener('click', async event => {
    const link = closestElement(event.target, 'a.download-action[data-item]');
    if (!link || event.defaultPrevented) return;
    event.preventDefault();
    if (link.dataset.busy === '1') return;
    link.dataset.busy = '1';
    const original = link.textContent;
    link.textContent = 'Preparing…';
    try {
      const endpoint = new URL('download.php', window.location.href);
      endpoint.searchParams.set('item', link.dataset.item);
      endpoint.searchParams.set('ajax', '1');
      const response = await fetch(endpoint, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
      const data = await response.json();
      if (!response.ok || !data.ok) throw new Error(data.error || 'Download unavailable.');
      const row = link.closest('.account-item-row');
      const counter = row?.querySelector('[data-download-value]');
      if (counter) counter.textContent = `${data.used} / ${data.limit}`;
      if (data.used >= data.limit) { link.textContent = 'Limit reached'; link.classList.add('disabled'); link.removeAttribute('href'); }
      else link.textContent = original;
      const dl = document.createElement('a'); dl.href = data.download_url; dl.download = ''; dl.style.display = 'none'; document.body.appendChild(dl); dl.click(); dl.remove();
    } catch (error) {
      console.warn('Application download error:', error); link.textContent = original; alert(error.message || 'Download could not be prepared.');
    } finally { link.dataset.busy = '0'; }
  });

  document.addEventListener('click', event => {
    if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const anchor = closestElement(event.target, 'a');
    if (!isHtmlNavigation(anchor)) return;
    event.preventDefault();
    navigate(anchor.href);
  });

  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.classList.contains('quick-add-form')) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    const button = form.querySelector('.quick-add-button');
    if (!button || button.dataset.busy === '1') return;
    button.dataset.busy = '1';
    button.dataset.originalLabel = button.getAttribute('aria-label') || 'Add to cart';
    const original = button.textContent;
    button.textContent = '…';
    button.disabled = true;
    try {
      const response = await fetch(form.action || window.location.href, {
        method: 'POST',
        body: new FormData(form),
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' }
      });
      const data = await response.json();
      if (!response.ok || !data.ok) throw new Error(data.error || 'Could not add this track to your cart.');
      document.querySelectorAll('.cart-link .pill, .mobile-cart-link .pill').forEach(pill => {
        pill.textContent = String(data.cart_count ?? '');
      });
      button.textContent = '✓';
      button.classList.add('is-added');
      button.setAttribute('aria-label', 'Added to cart');
      button.title = 'Added to cart';
      window.setTimeout(() => {
        button.textContent = original;
        button.classList.remove('is-added');
        button.setAttribute('aria-label', button.dataset.originalLabel || 'Add to cart');
        button.title = 'Add to cart';
      }, 1400);
    } catch (error) {
      console.warn('Application quick add error:', error);
      button.textContent = original;
      alert(error.message || 'Could not add this track to your cart.');
    } finally {
      button.disabled = false;
      button.dataset.busy = '0';
    }
  });
  document.addEventListener('submit', async event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.classList.contains('favourite-form')) return;
    event.preventDefault();
    event.stopImmediatePropagation();
    const button = form.querySelector('.favourite-toggle');
    if (!button || button.dataset.busy === '1') return;
    button.dataset.busy = '1';
    button.disabled = true;
    try {
      const response = await fetch(form.action || window.location.href, { method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'fetch' } });
      const data = await response.json();
      if (!response.ok || !data.ok) throw new Error(data.error || 'Could not update your favourites.');
      const saved = Boolean(data.favourite);
      button.textContent = saved ? (form.classList.contains('track-favourite-form') ? '♥ Saved' : '♥') : (form.classList.contains('track-favourite-form') ? '♡ Save to favourites' : '♡');
      button.classList.toggle('is-favourite', saved);
      button.setAttribute('aria-label', saved ? 'Remove from favourites' : 'Save to favourites');
      button.title = saved ? 'Remove from favourites' : 'Save to favourites';
      if (!saved && window.location.pathname.endsWith('/favourites.php')) {
        const card = button.closest('[data-favourite-track-id]');
        if (card) card.remove();
      }
    } catch (error) {
      console.warn('Application favourites error:', error);
      alert(error.message || 'Could not update your favourites.');
    } finally {
      button.disabled = false;
      button.dataset.busy = '0';
    }
  });
  document.addEventListener('submit', event => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || form.dataset.noAsync !== undefined) return;
    if (form.querySelector('input[type="file"]')) return; // keep very large uploads as native POSTs

    const method = (form.method || 'GET').toUpperCase();
    const actionAttr = form.getAttribute('action');
    let url = new URL(actionAttr && actionAttr.trim() !== '' ? actionAttr : window.location.href, window.location.href);
    const data = new FormData(form);

    event.preventDefault();
    if (method === 'GET') {
      url.search = new URLSearchParams(data).toString();
      navigate(url.href);
    } else {
      navigate(url.href, { method, body: data });
    }
  });


  // Application styled confirmation for customer pending-order cancellation.
  let pendingCancelForm = null;
  document.addEventListener('click', event => {
    const open = closestElement(event.target, '[data-cancel-order-open]');
    const modal = document.querySelector('[data-cancel-order-modal]');
    if (open && modal) {
      event.preventDefault();
      pendingCancelForm = open.closest('form[data-cancel-order-form]');
      const number = modal.querySelector('[data-cancel-order-number]');
      if (number) number.textContent = `#${open.dataset.orderId || ''}`;
      if (typeof modal.showModal === 'function') modal.showModal();
      else modal.setAttribute('open', '');
      return;
    }

    if (closestElement(event.target, '[data-cancel-order-close]') && modal) {
      event.preventDefault();
      if (typeof modal.close === 'function') modal.close();
      else modal.removeAttribute('open');
      pendingCancelForm = null;
      return;
    }

    if (closestElement(event.target, '[data-cancel-order-confirm]') && modal) {
      event.preventDefault();
      const form = pendingCancelForm;
      pendingCancelForm = null;
      if (typeof modal.close === 'function') modal.close();
      else modal.removeAttribute('open');
      if (form) form.submit();
    }
  });

  document.addEventListener('click', event => {
    const modal = closestElement(event.target, '[data-cancel-order-modal]');
    if (modal && event.target === modal) {
      if (typeof modal.close === 'function') modal.close();
      else modal.removeAttribute('open');
      pendingCancelForm = null;
    }
  });

  window.addEventListener('popstate', () => navigate(window.location.href, { push: false }));
  // Application styled confirmation for admin preview/master changes.
  let pendingAudioActionForm = null;
  document.addEventListener('click', event => {
    const open = closestElement(event.target, '[data-audio-action-open]');
    const modal = document.querySelector('[data-audio-action-modal]');
    if (open && modal) {
      event.preventDefault();
      pendingAudioActionForm = open.closest('form[data-audio-action-form]');
      const title = modal.querySelector('[data-audio-action-title]');
      const message = modal.querySelector('[data-audio-action-message]');
      if (title) title.textContent = open.dataset.audioActionTitle || 'Confirm audio action';
      if (message) message.textContent = open.dataset.audioActionMessage || 'Please confirm this audio file change.';
      if (typeof modal.showModal === 'function') modal.showModal();
      else modal.setAttribute('open', '');
      return;
    }
    if (closestElement(event.target, '[data-audio-action-close]') && modal) {
      event.preventDefault();
      if (typeof modal.close === 'function') modal.close(); else modal.removeAttribute('open');
      pendingAudioActionForm = null;
      return;
    }
    if (closestElement(event.target, '[data-audio-action-confirm]') && modal) {
      event.preventDefault();
      const form = pendingAudioActionForm;
      pendingAudioActionForm = null;
      if (typeof modal.close === 'function') modal.close(); else modal.removeAttribute('open');
      if (form) {
        if (typeof form.requestSubmit === 'function') form.requestSubmit();
        else form.submit();
      }
    }
  });
  document.addEventListener('click', event => {
    const modal = closestElement(event.target, '#audio-action-modal');
    if (modal && event.target === modal) {
      if (typeof modal.close === 'function') modal.close(); else modal.removeAttribute('open');
      pendingAudioActionForm = null;
    }
  });
})();


// Application v1.13.4 mobile navigation
document.addEventListener('click',function(e){const toggle=closestElement(e.target, '.mobile-menu-toggle');const sidebar=document.querySelector('.sidebar');if(toggle&&sidebar){const open=sidebar.classList.toggle('mobile-menu-open');toggle.setAttribute('aria-expanded',open?'true':'false');const icon=toggle.querySelector('.mobile-menu-icon');if(icon)icon.textContent=open?'✕':'☰';return}if(closestElement(e.target, '.mobile-nav-panel a')&&sidebar){sidebar.classList.remove('mobile-menu-open');const b=sidebar.querySelector('.mobile-menu-toggle');if(b){b.setAttribute('aria-expanded','false');const i=b.querySelector('.mobile-menu-icon');if(i)i.textContent='☰'}}});
window.addEventListener('resize',function(){if(innerWidth>820){const s=document.querySelector('.sidebar');if(s)s.classList.remove('mobile-menu-open')}});


// Application v1.13.6 — lock the page behind the full-height mobile menu.
document.addEventListener('click', function (event) {
    if (closestElement(event.target, '.mobile-menu-toggle')) {
        requestAnimationFrame(function () {
            const sidebar = document.querySelector('.sidebar');
            document.body.classList.toggle('mobile-nav-lock', !!(sidebar && sidebar.classList.contains('mobile-menu-open')));
        });
    }
    if (closestElement(event.target, '.mobile-nav-panel a')) {
        document.body.classList.remove('mobile-nav-lock');
    }
});

// Page sharing: use the native share sheet where available and copy-link fallback elsewhere.
document.addEventListener('DOMContentLoaded', function () {
  const title = document.title;
  const url = window.location.href;
  const shareText = title.replace(/\s*[|·—-]\s*[^|·—-]+$/, '').trim();
  const addShareControls = function (anchor, label) {
    if (!anchor || document.querySelector('[data-page-share-ui]')) return;
    const wrapper = document.createElement('div');
    wrapper.className = 'page-share';
    wrapper.dataset.pageShareUi = '1';
    wrapper.setAttribute('aria-label', 'Share this page');
    wrapper.innerHTML = '<span class="page-share-label">' + label + '</span>' +
      '<button type="button" data-share-page data-share-url="' + encodeURIComponent(url) + '" data-share-title="' + encodeURIComponent(title) + '" data-share-text="' + encodeURIComponent(shareText) + '">↗ Share</button>' +
      '<a href="https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(url) + '" target="_blank" rel="noopener noreferrer">Facebook</a>' +
      '<a href="https://twitter.com/intent/tweet?url=' + encodeURIComponent(url) + '&text=' + encodeURIComponent(shareText) + '" target="_blank" rel="noopener noreferrer">X</a>' +
      '<span class="page-share-status" data-share-status aria-live="polite"></span>';
    anchor.insertAdjacentElement('afterend', wrapper);
  };
  addShareControls(document.querySelector('.track-assurance-row'), 'Share track');
  if (!document.querySelector('[data-page-share-ui]')) addShareControls(document.querySelector('.artist-socials'), 'Share artist');
});

document.addEventListener('click', async function (event) {
  const trigger = closestElement(event.target, '[data-share-page]');
  if (!trigger) return;
  event.preventDefault();
  const decode = value => { try { return decodeURIComponent(value); } catch (_) { return value; } };
  const url = decode(trigger.dataset.shareUrl || window.location.href);
  const title = decode(trigger.dataset.shareTitle || document.title);
  const text = decode(trigger.dataset.shareText || title);
  const status = trigger.parentElement?.querySelector('[data-share-status]');
  try {
    if (navigator.share) {
      await navigator.share({title, text, url});
    } else if (navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(url);
      if (status) {
        status.textContent = 'Link copied';
        window.setTimeout(() => { status.textContent = ''; }, 2200);
      }
    } else {
      window.prompt('Copy this link', url);
    }
  } catch (error) {
    if (error?.name !== 'AbortError' && status) status.textContent = 'Unable to share';
  }
});
window.addEventListener('resize', function () {
    if (window.innerWidth > 820) document.body.classList.remove('mobile-nav-lock');
});

// Application mobile flyout toggles
document.addEventListener('click',function(e){if(window.innerWidth>820)return;const top=closestElement(e.target, '.mobile-nav-panel .nav-flyout > .nav');if(!top)return;e.preventDefault();e.stopImmediatePropagation();const flyout=top.parentElement;const open=flyout.classList.toggle('is-open');top.setAttribute('aria-expanded',open?'true':'false')},true);

// Searchable collaborative artist picker. The native multiple select remains
// in the form as the submission and no-JavaScript fallback.
function initArtistPickers() {
  document.querySelectorAll('.review-preview-button').forEach(function (button) {
    const textNode = Array.from(button.childNodes).find(function (node) { return node.nodeType === Node.TEXT_NODE && node.nodeValue.trim(); });
    if (textNode) textNode.nodeValue = ' Play master track';
    button.setAttribute('aria-label', 'Play private master track');
  });
  const artistInput = document.querySelector('.artist-submit-panel input[name="artist_name"]');
  if (artistInput) {
    const artistLabel = artistInput.closest('label');
    if (artistLabel && !artistLabel.querySelector('.artist-field-tooltip')) {
      artistLabel.title = 'Enter all contributing artist(s)';
      if (artistLabel.firstChild && artistLabel.firstChild.nodeType === Node.TEXT_NODE) artistLabel.firstChild.nodeValue = 'Artist(s) ';
      const hint = document.createElement('span');
      hint.className = 'artist-field-tooltip';
      hint.textContent = 'ⓘ';
      hint.setAttribute('aria-label', 'Enter all contributing artist(s)');
      hint.title = 'Enter all contributing artist(s)';
      artistLabel.insertBefore(hint, artistInput);
    }
  }
  document.querySelectorAll('form.track-upload-form select[name="artist_id"],form.admin-edit-form select[name="artist_id"]').forEach(function (select) {
    const form = select.form;
    if (select.closest('form.admin-edit-form') && !form.querySelector('button[name="action"][value="track_update"]')) return;
    select.name = 'artist_ids[]';
    select.multiple = true;
    select.size = 4;
    select.required = true;
    if (!form || !form.matches('.admin-edit-form')) return;
    const idInput = form.querySelector('input[name="id"]');
    if (!idInput) return;
    fetch(new URL('admin-track-artists.php?id=' + encodeURIComponent(idInput.value), window.location.href), {credentials:'same-origin'})
      .then(function (response) { return response.ok ? response.json() : []; })
      .then(function (ids) {
        Array.from(select.options).forEach(function (option) { option.selected = ids.indexOf(Number(option.value)) !== -1; });
        const picker = select.closest('.artist-picker');
        if (picker) picker.querySelectorAll('input[type="checkbox"]').forEach(function (checkbox) { checkbox.checked = ids.indexOf(Number(checkbox.value)) !== -1; });
        const search=select.closest('.artist-picker')?.querySelector('.artist-picker-search');
        if(search)search.dispatchEvent(new Event('input',{bubbles:true}));
      }).catch(function () {});
  });
  document.querySelectorAll('select[data-artist-picker][multiple],select[name="artist_ids[]"][multiple]').forEach(function (select) {
    if (select.dataset.artistPickerReady) return;
    select.dataset.artistPickerReady = '1';
    Array.from(select.options).filter(option => option.value === '').forEach(option => option.remove());
    const requireArtist = select.required || select.form?.matches('.track-upload-form');
    select.required = false;
    const newArtistOption = Array.from(select.options).find(option => option.value === 'new');
    const newArtistField = newArtistOption ? select.form?.querySelector('[data-new-artist-field]') : null;
    const newArtistInput = newArtistField?.querySelector('input');
    if(newArtistInput) newArtistInput.type='hidden';
    const wrapper = document.createElement('div'); wrapper.className = 'artist-picker';
    select.parentNode.insertBefore(wrapper, select); wrapper.appendChild(select); select.classList.add('artist-picker-source'); select.style.display = 'none';
    const search = document.createElement('input'); search.type = 'search'; search.className = 'artist-picker-search'; search.placeholder = 'Search artists…'; search.autocomplete = 'off'; search.setAttribute('aria-label', 'Search artists');
    const selectedBox = document.createElement('div'); selectedBox.className = 'artist-picker-selected';
    const inputShell = document.createElement('div'); inputShell.className = 'artist-picker-input'; inputShell.append(selectedBox, search);
    const list = document.createElement('div'); list.className = 'artist-picker-list'; list.setAttribute('role', 'listbox');
    let dropdownActive = false;
    let namingArtist = false;
    const options = Array.from(select.options).map(function (option) { const item=document.createElement('button'); item.type='button'; item.className='artist-picker-option'; item.dataset.artistName=option.textContent.trim().toLocaleLowerCase(); item.textContent=option.textContent.trim(); item.addEventListener('click',function(){option.selected=true;search.value='';render();search.focus();}); list.appendChild(item); return {option:option,item:item}; });
    function render(){
      const creating=Boolean(newArtistInput&&newArtistOption.selected);
      if(creating!==namingArtist){
        namingArtist=creating;
        search.value=creating?newArtistInput.value:'';
        search.type=creating?'text':'search';
        search.placeholder=creating?'Enter new artist name…':'Search artists…';
        search.setAttribute('aria-label',creating?'New artist name':'Search artists');
        if(creating)search.maxLength=160;
        else search.removeAttribute('maxlength');
      }
      selectedBox.replaceChildren();
      Array.from(select.selectedOptions).forEach(function(option){const chip=document.createElement('span');chip.className='artist-picker-chip';chip.append(document.createTextNode(option.textContent.trim()));const remove=document.createElement('button');remove.type='button';remove.className='artist-picker-remove';remove.textContent='×';remove.title='Remove '+option.textContent.trim();remove.addEventListener('click',function(){option.selected=false;render();});chip.appendChild(remove);selectedBox.appendChild(chip);});
      const query=search.value.trim().toLocaleLowerCase();
      let visible=0;
      options.forEach(function(entry){
        const match=!creating&&dropdownActive&&!entry.option.selected&&(entry.option===newArtistOption||(query!==''&&entry.item.dataset.artistName.includes(query)));
        entry.item.hidden=!match;
        if(match)visible++;
      });
      list.hidden=visible===0;
      if(newArtistInput){
        newArtistField.hidden=true;
        newArtistField.style.display='none';
        newArtistInput.disabled=!creating;
        if(creating)newArtistInput.value=search.value;
      }
      search.setCustomValidity(creating&&!search.value.trim()?'Enter the new artist name.':requireArtist&&!select.selectedOptions.length?'Choose at least one artist.':'');
      select.dispatchEvent(new Event('change',{bubbles:true}));
    }
    search.addEventListener('focus',function(){dropdownActive=true;render();});
    search.addEventListener('input',render);
    wrapper.addEventListener('focusout',function(event){if(!wrapper.contains(event.relatedTarget)){dropdownActive=false;render();}});
    wrapper.insertBefore(inputShell,select); wrapper.insertBefore(list,select); render();
  });
}
document.addEventListener('DOMContentLoaded', initArtistPickers);
document.addEventListener('app:navigated', initArtistPickers);

document.addEventListener('click',function(e){
  const link=closestElement(e.target, '.admin-nav-submenu a,.nav-submenu a');
  if(!link)return;
  const flyout=link.closest('.admin-nav-flyout,.nav-flyout');
  if(flyout){
    flyout.classList.remove('is-open');
    flyout.classList.add('is-closed');
    const submenu=flyout.querySelector(':scope > .admin-nav-submenu,:scope > .nav-submenu');
    if(submenu){submenu.hidden=true;submenu.style.display='none';}
    const top=flyout.querySelector(':scope > .nav');
    if(top)top.setAttribute('aria-expanded','false');
    link.blur();
  }
},true);
document.addEventListener('pointerenter',function(e){
  const flyout=closestElement(e.target, '.admin-nav-flyout,.nav-flyout');
  if(flyout){
    flyout.classList.remove('is-closed');
    const submenu=flyout.querySelector(':scope > .admin-nav-submenu,:scope > .nav-submenu');
    if(submenu){submenu.hidden=false;submenu.style.display='';}
  }
},true);
