/* GV Forms blocks: both render on the server with the settings from GV Forms. */
(function (blocks, element, ServerSideRender) {
  const el = element.createElement;

  const block = (name, title, icon, description, shortcode) => {
    blocks.registerBlockType(name, {
      title: title,
      description: description,
      icon: icon,
      category: 'widgets',
      supports: { html: false },
      edit() {
        return el('div', { className: 'gv-block-wrap' },
          el(ServerSideRender, { block: name }),
          el('p', { className: 'description' }, shortcode + ' also works anywhere.')
        );
      },
      save() { return null; } // Rendered by PHP.
    });
  };

  block('gardevault/contact-form', 'GV Contact Form', 'feedback',
    'The contact form built in GV Forms → Builder.', '[gv_contact_form]');
  block('gardevault/booking-form', 'GV Booking Form', 'calendar-alt',
    'Appointment booking with the hours set in GV Forms → Booking settings.', '[gv_booking_form]');
})(window.wp.blocks, window.wp.element, window.wp.serverSideRender);
