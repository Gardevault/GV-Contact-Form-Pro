/*
 * GV Forms — booking calendar (wp-admin).
 * Blocking or freeing a time saves at once, without reloading the page.
 * Without JavaScript the same buttons post the form and the page reloads.
 */
(() => {
  const root = document.querySelector('.gv-cal');
  if (!root) return;
  const msg = root.querySelector('.gv-cal-msg');
  const count = root.querySelector('.gv-cal-nblock');

  const showError = (text) => {
    if (!msg) return;
    msg.querySelector('p').textContent = text || root.dataset.error;
    msg.hidden = false;
  };

  // Closing a day that has bookings asks first.
  root.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (e) => {
      if (!window.confirm(form.dataset.confirm)) e.preventDefault();
    });
  });

  root.addEventListener('submit', async (e) => {
    const form = e.target.closest('.gv-cal-toggle');
    if (!form) return;
    e.preventDefault();
    const btn = form.querySelector('button');
    if (!btn || btn.getAttribute('aria-busy') === 'true') return;
    btn.setAttribute('aria-busy', 'true');
    if (msg) msg.hidden = true;
    try {
      const res = await fetch(root.dataset.ajax, { method: 'POST', body: new FormData(form), credentials: 'same-origin' });
      const js = await res.json().catch(() => null);
      if (!js || !js.success) throw new Error(js && typeof js.data === 'string' ? js.data : '');
      const blocked = !!js.data.blocked;
      btn.classList.toggle('is-blocked', blocked);
      btn.classList.toggle('is-free', !blocked);
      btn.setAttribute('aria-pressed', blocked ? 'true' : 'false');
      btn.querySelector('.gv-cal-state').textContent = blocked ? root.dataset.blocked : (btn.dataset.free || root.dataset.free);
      if (count) count.textContent = String(Math.max(0, (parseInt(count.textContent, 10) || 0) + (blocked ? 1 : -1)));
    } catch (err) {
      showError(err && err.message);
    } finally {
      btn.removeAttribute('aria-busy');
    }
  });
})();
