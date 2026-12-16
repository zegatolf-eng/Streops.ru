'use strict';
(() => {
  if (window !== window.top || !document.getElementById('music-player')) return;
  let panel;
  function openPanel(url) {
    if (panel && !panel.closed) {
      try {
        if (panel.location.origin === location.origin && panel.location.pathname.startsWith('/panel')) {
          if (panel.location.href !== url.href) panel.location.assign(url.href);
          panel.focus();
          return true;
        }
      } catch { /* A window that has left the dashboard belongs to the user. */ }
    }
    panel = window.open(url.href, '_blank',
      'popup,width='+Math.min(screen.availWidth,1440)+',height='+Math.min(screen.availHeight,960));
    if (panel) return true;
    const feedback = document.getElementById('song-feedback');
    if (feedback) {
      const link = document.createElement('a');
      link.href = url.href;
      link.dataset.leaveMusic = '1';
      link.textContent = 'Перейти и остановить музыку';
      feedback.replaceChildren('Разрешите открытие окон для Streops, чтобы оставить музыку включённой. ',link);
      feedback.scrollIntoView({block:'nearest'});
    }
    return false;
  }
  document.addEventListener('click',event=>{
    if (event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.altKey || event.shiftKey) return;
    const deck = document.getElementById('music-player');
    if (!deck || deck.dataset.route !== 'browser') return;
    if (event.target.closest('[data-pop-player]')) {
      openPanel(new URL('/panel',location.origin));
      return;
    }
    const link = event.target.closest('a[href]');
    if (!link || link.dataset.leaveMusic || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
    const url = new URL(link.href);
    if (url.origin !== location.origin || !/^\/(?:panel(?:\/[a-z-]+)?\/?|(?:docs|legal)(?:\/.*)?)?$/.test(url.pathname) || /^\/panel\/music\/?$/.test(url.pathname)) return;
    if (!deck.querySelector('.deck-state[data-state="playing"],[data-player="imgPause"].is-playing')) return;
    event.preventDefault();
    openPanel(url);
  });
})();
