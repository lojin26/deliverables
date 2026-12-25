// Progressive enhancement only. Every workflow in the application also completes with
// JavaScript disabled (NFR-10); nothing here is required for correctness.
document.addEventListener('DOMContentLoaded', function () {
  // Show the private-clue field only for Found reports.
  var typeRadios = document.querySelectorAll('input[name="report_type"]');
  var clueWrap = document.getElementById('clue-wrap');
  function sync() {
    if (!clueWrap) return;
    var checked = document.querySelector('input[name="report_type"]:checked');
    clueWrap.style.display = (checked && checked.value === 'Found') ? '' : 'none';
  }
  typeRadios.forEach(function (r) { r.addEventListener('change', sync); });
  sync();

  // Auto-scroll the chat to the latest message.
  var log = document.querySelector('.chat-log');
  if (log) log.scrollTop = log.scrollHeight;

  // Confirmation prompts, bound here rather than written as an inline onsubmit="…"
  // attribute: the application's own Content-Security-Policy (script-src 'self') blocks
  // inline handlers, so the inline version never ran and the form submitted silently.
  document.querySelectorAll('form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (ev) {
      if (!window.confirm(form.getAttribute('data-confirm'))) {
        ev.preventDefault();
      }
    });
  });

  // The same, on a BUTTON. A form with several buttons needs a different question per
  // button — "make this person an officer" is not "remove their access" — so the
  // attribute has to live on the control that was pressed, not on the form.
  document.querySelectorAll('button[data-confirm]').forEach(function (btn) {
    btn.addEventListener('click', function (ev) {
      if (!window.confirm(btn.getAttribute('data-confirm'))) {
        ev.preventDefault();
      }
    });
  });

  // ---- image preview before sending -------------------------------------
  // The file is shown from the browser's own copy; nothing is uploaded until the form is
  // submitted, so a person can look at what they picked, change it, or take it back
  // without the server ever seeing it.
  document.querySelectorAll('.clf-image-input').forEach(function (input) {
    var form = input.closest('form');
    if (!form) return;
    var wrap = form.querySelector('.clf-image-preview');
    if (!wrap) return;
    var img = wrap.querySelector('.clf-preview-img');
    var clear = wrap.querySelector('.clf-image-clear');
    var url = null;

    function release() {
      if (url) { URL.revokeObjectURL(url); url = null; }
    }
    input.addEventListener('change', function () {
      release();
      var file = input.files && input.files[0];
      if (!file) { wrap.classList.add('d-none'); return; }
      url = URL.createObjectURL(file);
      img.src = url;
      wrap.classList.remove('d-none');
    });
    if (clear) {
      clear.addEventListener('click', function () {
        release();
        input.value = '';
        img.removeAttribute('src');
        wrap.classList.add('d-none');
        input.focus();
      });
    }
  });

  // ---- one submission per click -----------------------------------------
  // A response takes a moment to store and upload. Without this, an impatient second
  // click sends the whole form again; the database's unique index catches the duplicate,
  // but the person sees an error for something they did not do wrong. The button is
  // disabled only AFTER the browser has started submitting, so a form that fails its own
  // validation can still be corrected and sent.
  document.querySelectorAll('form.clf-once').forEach(function (form) {
    form.addEventListener('submit', function () {
      var btn = form.querySelector('button[type="submit"], button:not([type])');
      if (!btn || btn.disabled) return;
      window.setTimeout(function () {
        btn.disabled = true;
        var busy = btn.getAttribute('data-busy');
        if (busy) { btn.textContent = busy; }
      }, 0);
    });
  });

  // Live character counter for any input that declares one.
  // The unit word is supplied by the page through data-counter-unit so it is translated
  // with the rest of the interface; hard-coding "characters" here put one English word on
  // an otherwise fully Arabic page.
  document.querySelectorAll('[data-counter-for]').forEach(function (out) {
    var field = document.getElementById(out.getAttribute('data-counter-for'));
    if (!field) return;
    var max = field.getAttribute('maxlength');
    var unit = out.getAttribute('data-counter-unit') || '';
    function render() {
      out.textContent = field.value.length + (max ? ' / ' + max : '') + (unit ? ' ' + unit : '');
    }
    field.addEventListener('input', render);
    render();
  });

  // ------------------------------------------------------------------ password reveal
  //
  // The button is in the HTML, not created here. Creating it in script would hide it from
  // anybody without JavaScript; leaving it in the markup means the worst case is a button
  // that does nothing, with the field still safely a password field.
  //
  // aria-pressed carries the state and the accessible name is swapped with it, because a
  // screen-reader user needs to know BOTH what the button will do and what it just did.
  document.querySelectorAll('.meu-reveal[data-reveal]').forEach(function (btn) {
    var field = document.getElementById(btn.getAttribute('data-reveal'));
    if (!field) return;
    var show = btn.getAttribute('data-label-show') || '';
    var hide = btn.getAttribute('data-label-hide') || '';
    var use = btn.querySelector('use');
    btn.addEventListener('click', function () {
      var reveal = field.type === 'password';
      field.type = reveal ? 'text' : 'password';
      btn.setAttribute('aria-pressed', reveal ? 'true' : 'false');
      btn.setAttribute('aria-label', reveal ? hide : show);
      if (use) {
        // Swap only the fragment, keeping whatever path the server wrote.
        var href = use.getAttribute('href') || '';
        use.setAttribute('href', href.replace(/#.*$/, reveal ? '#eye-off' : '#eye'));
      }
      // Returning focus to the field would move the caret; the person is mid-typing.
      field.focus({ preventScroll: true });
    });
  });

  // -------------------------------------------------------- university email, mirrored
  //
  // This MIRRORS the server rule to save a round trip. It is never the check: the form
  // carries novalidate, the server runs MeuEmail on every submission, and a browser with
  // JavaScript switched off submits normally and gets the same message back from the
  // server. Keeping the two in step is why the message text comes from a data attribute
  // written by PHP from the same translation key, rather than being repeated here.
  document.querySelectorAll('input[data-meu-email]').forEach(function (field) {
    var help = document.getElementById(field.id + '-help');
    var msg = field.getAttribute('data-meu-email-error') || '';
    var helpText = help ? help.textContent : '';
    // Mirror of MeuEmail::isHostname() + the suffix rule. Deliberately the same shape as
    // the PHP so the two read alike when one of them has to change.
    function looksValid(raw) {
      if (/[\u0000-\u001F\u007F-\u009F]/.test(raw)) return false;
      var v = raw.replace(/^ +| +$/g, '');
      if (v === '' || (v.match(/@/g) || []).length !== 1) return false;
      if (/[\s,;]/.test(v)) return false;
      var at = v.indexOf('@');
      var local = v.slice(0, at), domain = v.slice(at + 1).toLowerCase();
      if (!local || !domain || domain.length > 253) return false;
      if (!/^[\x21-\x7E]+$/.test(domain)) return false;
      if (domain.indexOf('.') === -1) return false;
      var labels = domain.split('.');
      for (var i = 0; i < labels.length; i++) {
        if (!/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/.test(labels[i]) || labels[i].length > 63) return false;
      }
      return domain === 'meu.edu.jo' || /\.meu\.edu\.jo$/.test(domain);
    }
    function check() {
      // An empty field is "not yet filled in", not "wrong". Required-ness is the browser's
      // and the server's job; flagging an untouched field is just noise.
      var ok = field.value.trim() === '' || looksValid(field.value);
      field.setAttribute('aria-invalid', ok ? 'false' : 'true');
      if (help) {
        help.textContent = ok ? helpText : msg;
        help.classList.toggle('meu-error', !ok);
        help.classList.toggle('meu-help', ok);
      }
    }
    field.addEventListener('blur', check);
    field.addEventListener('input', function () {
      // While typing, only clear an existing error — do not raise a new one at the first
      // keystroke, which would flag "p" as an invalid address.
      if (field.getAttribute('aria-invalid') === 'true') check();
    });
  });
});
