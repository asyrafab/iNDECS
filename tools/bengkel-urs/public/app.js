(() => {
  'use strict';
  const MAX_BYTES = 10 * 1024 * 1024;
  const form = document.querySelector('[data-item-form]');
  const shots = document.querySelector('[data-shots]');
  const paste = document.querySelector('[data-paste]');

  const say = (msg) => {
    let p = document.querySelector('.flash');
    if (!p) {
      p = document.createElement('p');
      document.querySelector('main').prepend(p);
    }
    p.className = 'flash flash-error';
    p.setAttribute('role', 'status');
    p.textContent = msg;
  };

  const addShot = (dataUrl) => {
    const fig = document.createElement('figure');
    fig.className = 'shot';
    fig.dataset.pending = '';
    const img = document.createElement('img');
    img.src = dataUrl;
    img.alt = 'Tangkapan skrin baharu';
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'images[]';
    input.value = dataUrl;
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'remove';
    btn.dataset.remove = '';
    btn.textContent = 'Buang';
    fig.append(img, input, btn);
    shots.append(fig);
  };

  if (form && shots) {
    let reading = 0;
    document.addEventListener('paste', (event) => {
      // Office copies text together with a bitmap: in a text field, text wins.
      const inField = event.target.closest?.('input, textarea');
      if (inField && event.clipboardData?.types.includes('text/plain')) return;
      const files = [...(event.clipboardData?.items || [])]
        .filter((i) => i.kind === 'file')
        .map((i) => i.getAsFile())
        .filter(Boolean);
      if (!files.length) return; // plain text paste goes to the focused field
      event.preventDefault();
      for (const file of files) {
        if (!['image/png', 'image/jpeg'].includes(file.type)) {
          say('Hanya gambar PNG atau JPEG boleh ditampal.');
          continue;
        }
        if (file.size > MAX_BYTES) {
          say('Gambar melebihi 10 MB.');
          continue;
        }
        const reader = new FileReader();
        reading++;
        reader.onload = () => addShot(reader.result);
        reader.onerror = () => say('Gagal membaca gambar yang ditampal.');
        reader.onloadend = () => reading--;
        reader.readAsDataURL(file);
      }
      paste?.classList.add('flash-in');
      setTimeout(() => paste?.classList.remove('flash-in'), 400);
    });

    shots.addEventListener('click', (event) => {
      if (event.target.matches('[data-remove]')) event.target.closest('figure').remove();
    });

    // Documents: every pick or drop ADDS to the list (the native input would replace it).
    const docList = form.querySelector('[data-doc-list]');
    const docInput = form.querySelector('[data-doc-input]');
    const docDrop = form.querySelector('[data-doc-drop]');
    let chosen = [];
    const sizeText = (b) => (b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB');
    const syncDocs = () => {
      const dt = new DataTransfer();
      chosen.forEach((f) => dt.items.add(f));
      docInput.files = dt.files;
      docList.querySelectorAll('[data-chosen]').forEach((li) => li.remove());
      chosen.forEach((f, i) => {
        const li = document.createElement('li');
        li.dataset.chosen = String(i);
        li.append(f.name + ' ');
        const size = document.createElement('span');
        size.className = 'muted';
        size.textContent = sizeText(f.size) + ' (belum disimpan) ';
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'link';
        btn.dataset.removeChosen = String(i);
        btn.textContent = 'Buang';
        li.append(size, btn);
        docList.append(li);
      });
    };
    const addDocs = (files) => {
      const tooBig = [];
      for (const f of files) {
        if (f.size > 50 * 1024 * 1024) tooBig.push(f.name);
        else if (!chosen.some((c) => c.name === f.name && c.size === f.size)) chosen.push(f);
      }
      if (tooBig.length) say('Melebihi 50 MB, tidak ditambah: ' + tooBig.join(', '));
      syncDocs();
    };
    if (docInput && docList) {
      docInput.addEventListener('change', () => {
        const picked = [...docInput.files].filter((f) => !chosen.includes(f));
        addDocs(picked);
      });
      docList.addEventListener('click', (event) => {
        if (event.target.matches('[data-remove-doc]')) event.target.closest('li').remove();
        if (event.target.matches('[data-remove-chosen]')) {
          chosen.splice(Number(event.target.dataset.removeChosen), 1);
          syncDocs();
        }
      });
      docDrop?.addEventListener('dragover', (event) => {
        event.preventDefault();
        docDrop.classList.add('drag-over');
      });
      docDrop?.addEventListener('dragleave', () => docDrop.classList.remove('drag-over'));
      docDrop?.addEventListener('drop', (event) => {
        event.preventDefault();
        docDrop.classList.remove('drag-over');
        addDocs([...(event.dataTransfer?.files || [])]);
      });
    }

    form.addEventListener('keydown', (event) => {
      if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) form.requestSubmit();
    });

    form.addEventListener('submit', (event) => {
      if (reading > 0) {
        // A pasted screenshot is still loading: wait for it instead of saving without it.
        event.preventDefault();
        setTimeout(() => form.requestSubmit(), 100);
        return;
      }
      form.querySelectorAll('button[type=submit]').forEach((b) => {
        b.disabled = true;
        b.textContent = 'Menyimpan…';
      });
    });

    form.querySelector('[data-autofocus]')?.focus();
  }

  document.querySelectorAll('[data-staff-lookup]').forEach((number) => {
    const registration = number.form;
    const status = registration.querySelector('[data-staff-status]');
    const hint = status.textContent;
    const fields = ['name', 'post', 'unit'].map((key) => registration.elements.namedItem(key));
    const filled = new Map();
    let timer;
    let request;
    let version = 0;
    let previous = number.value.trim();
    const cancel = () => {
      clearTimeout(timer);
      request?.abort();
      version++;
    };
    fields.forEach((field) => field.addEventListener('input', () => filled.delete(field)));
    number.addEventListener('input', () => {
      const value = number.value.trim();
      if (value === previous) return;
      previous = value;
      cancel();
      filled.forEach((text, field) => { if (field.value === text) field.value = ''; });
      filled.clear();
      status.textContent = value ? 'Mencari nama kakitangan…' : hint;
      if (!value) return;
      const current = version;
      timer = setTimeout(async () => {
        request = new AbortController();
        const before = fields.map((field) => field.value);
        const body = new URLSearchParams({
          _token: registration.elements.namedItem('_token').value,
          department: registration.elements.namedItem('department').value,
          staff_no: value,
        });
        try {
          const response = await fetch('/kakitangan', {
            method: 'POST', body, signal: request.signal,
            headers: { Accept: 'application/json' },
          });
          if (!response.ok) throw new Error('lookup');
          const result = await response.json();
          if (current !== version || number.value.trim() !== value) return;
          if (!result.profile) {
            status.textContent = 'Tiada padanan tersedia. Semak no. staf atau isi maklumat secara manual.';
            return;
          }
          fields.forEach((field, index) => {
            const text = result.profile[field.name];
            if (field.value === before[index] && !field.value && typeof text === 'string') {
              field.value = text;
              filled.set(field, text);
            }
          });
          status.textContent = result.source === 'mbsp'
            ? 'Maklumat kakitangan dikesan daripada MBSP. Semak sebelum mendaftar.'
            : result.source === 'indecs'
            ? 'Nama kakitangan dikesan daripada iNDECS. Semak dan lengkapkan jawatan serta unit sebelum mendaftar.'
            : 'Rekod bengkel ditemui. Semak nama, jawatan dan unit sebelum mendaftar.';
        } catch (error) {
          if (current === version && error.name !== 'AbortError') {
            status.textContent = 'Carian tidak tersedia. Anda masih boleh mengisi maklumat secara manual.';
          }
        }
      }, 400);
    });
    registration.addEventListener('reset', () => {
      cancel();
      filled.clear();
      previous = number.defaultValue.trim();
      status.textContent = hint;
    });
    registration.addEventListener('submit', cancel);
  });

  const dialog = document.querySelector('[data-register]');
  const select = document.querySelector('[data-attendees]');
  if (dialog && select) {
    const regForm = dialog.querySelector('[data-register-form]');
    const err = dialog.querySelector('[data-register-error]');
    document.querySelector('[data-open-register]')?.addEventListener('click', () => {
      regForm.reset();
      err.hidden = true;
      dialog.showModal();
      regForm.querySelector('input[name=staff_no]').focus();
    });
    dialog.querySelector('[data-close-register]').addEventListener('click', () => dialog.close());
    regForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      const res = await fetch(regForm.action, {
        method: 'POST',
        body: new FormData(regForm),
        headers: { Accept: 'application/json' },
      });
      const body = await res.json().catch(() => ({ error: 'Gagal mendaftar.' }));
      if (!res.ok) {
        err.textContent = body.error || 'Gagal mendaftar.';
        err.hidden = false;
        return;
      }
      let opt = [...select.options].find((o) => o.value === String(body.id));
      if (!opt) {
        opt = new Option(body.label, body.id);
        select.add(opt);
      }
      opt.textContent = body.label;
      select.value = String(body.id);
      dialog.close();
    });
  }
})();
