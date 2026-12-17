'use strict';
(() => {
  const dialog = document.getElementById('studio-route-dialog');
  const open = document.getElementById('studio-search-open');
  const input = document.getElementById('studio-route-query');
  const empty = document.getElementById('studio-route-empty');
  if (!dialog || !open || !input || !empty || !dialog.showModal) return;
  const links = Array.from(dialog.querySelectorAll('a.studio-route-result'));
  function filter() {
    const term = input.value.trim().toLocaleLowerCase('ru');
    let found = 0;
    for (const link of links) {
      const match = link.textContent.toLocaleLowerCase('ru').includes(term);
      link.hidden = !match;
      if (match) found++;
    }
    empty.hidden = found !== 0;
  }
  function show() {
    if (dialog.open) { input.focus(); return; }
    if (document.querySelector('dialog[open]')) return;
    input.value = '';
    filter();
    dialog.showModal();
    input.focus();
  }
  open.addEventListener('click', show);
  input.addEventListener('input', filter);
  input.addEventListener('keydown', event => {
    if (event.key === 'Enter') {
      const result = links.find(link => !link.hidden);
      if (result) { event.preventDefault(); result.click(); }
    }
    if (event.key === 'ArrowDown') {
      const result = links.find(link => !link.hidden);
      if (result) { event.preventDefault(); result.focus(); }
    }
  });
  dialog.addEventListener('close', () => open.focus());
  document.addEventListener('keydown', event => {
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
      event.preventDefault();
      show();
    }
  });
})();
