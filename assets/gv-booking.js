/*
 * GV Forms — booking slots.
 * Picking a date loads that day's free times; picking a time fills the
 * hidden `slot` field. Submitting is handled by gv-forms.js.
 */
(() => {
  const forms = document.querySelectorAll('.gv-booking-form');
  if (!forms.length) return;

  const message = (box, text) => {
    box.textContent = '';
    const p = document.createElement('p');
    p.className = 'gv-slots-msg';
    p.textContent = text;
    box.appendChild(p);
  };

  forms.forEach((form) => {
    const dateInput = form.querySelector('[name="booking_date"]');
    const slotInput = form.querySelector('[name="slot"]');
    const box = form.querySelector('.gv-slots');
    if (!dateInput || !slotInput || !box) return;
    let request = 0;

    const load = async () => {
      slotInput.value = '';
      const date = dateInput.value;
      if (!date) { message(box, box.dataset.empty); return; }
      const mine = ++request;
      message(box, box.dataset.loading);
      const fd = new FormData();
      fd.append('action', form.dataset.slotsAction);
      fd.append('date', date);
      try {
        const res = await fetch(form.dataset.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
        const js = await res.json();
        if (mine !== request) return; // A newer date was picked meanwhile.
        const slots = (js && js.success && js.data && js.data.slots) || [];
        if (!slots.length) { message(box, box.dataset.none); return; }
        box.textContent = '';
        const showLeft = (js.data.capacity || 1) > 1;
        slots.forEach((s) => {
          const label = document.createElement('label');
          label.className = 'gv-slot';
          const radio = document.createElement('input');
          radio.type = 'radio';
          radio.name = 'gv_slot_pick';
          radio.value = String(s.start);
          radio.required = true;
          radio.addEventListener('change', () => { slotInput.value = radio.value; });
          const span = document.createElement('span');
          span.textContent = s.label;
          if (showLeft) {
            const small = document.createElement('small');
            small.textContent = (box.dataset.left || '%d left').replace('%d', s.left);
            span.appendChild(small);
          }
          label.append(radio, span);
          box.appendChild(label);
        });
      } catch (_e) {
        if (mine === request) message(box, box.dataset.none);
      }
    };

    dateInput.addEventListener('change', load);
    // After a booking, refresh the day so the taken time disappears.
    form.addEventListener('gv:submitted', () => { message(box, box.dataset.empty); });
  });
})();
