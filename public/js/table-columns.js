(() => {
    function initialise() {
        document.querySelectorAll('[data-resizable-table]').forEach(table => {
            if (table.dataset.columnsReady) return;
            table.dataset.columnsReady = 'true';
            const name = table.dataset.resizableTable;
            const columns = [...table.querySelectorAll('col[data-column]')];
            const headers = [...table.querySelectorAll('thead tr:first-child th')];
            if (!columns.length || columns.length !== headers.length) return;
            const styles = getComputedStyle(table);
            const maximum = parseFloat(styles.getPropertyValue('--width-list-column-max'));
            const step = parseFloat(styles.getPropertyValue('--space-4'));
            const defaults = columns.map(column => column.getBoundingClientRect().width);
            const minimums = columns.map(column => parseFloat(getComputedStyle(column).getPropertyValue('--column-min')));
            if (![maximum, step, ...defaults, ...minimums].every(value => Number.isFinite(value) && value > 0)) return;
            const storageKey = `indecs.table-widths.${name}.v1`;
            const widths = [...defaults];
            try {
                const saved = JSON.parse(localStorage.getItem(storageKey));
                columns.forEach((column, i) => {
                    const value = saved?.[column.dataset.column];
                    if (typeof value === 'number' && Number.isFinite(value) && value >= minimums[i] && value <= maximum) widths[i] = value;
                });
            } catch (_) { /* Preferences are optional when storage is unavailable. */ }
            const handles = headers.map((header, i) => {
                const handle = document.createElement('button');
                handle.type = 'button';
                handle.className = 'table-column-resize';
                handle.setAttribute('role', 'separator');
                handle.setAttribute('aria-orientation', 'vertical');
                handle.setAttribute('aria-label', `Ubah lebar lajur ${header.textContent.trim()}`);
                handle.setAttribute('aria-valuemin', minimums[i]);
                handle.setAttribute('aria-valuemax', maximum);
                handle.title = 'Seret atau gunakan anak panah kiri/kanan. Dwiklik atau Home untuk lebar asal.';
                header.append(handle);
                return handle;
            });
            function render() {
                columns.forEach((column, i) => {
                    column.style.width = `${widths[i]}px`;
                    handles[i].setAttribute('aria-valuenow', Math.round(widths[i]));
                    handles[i].setAttribute('aria-valuetext', `${Math.round(widths[i])} piksel`);
                });
                table.style.width = `${widths.reduce((sum, value) => sum + value, 0)}px`;
            }
            function save() {
                try { localStorage.setItem(storageKey, JSON.stringify(Object.fromEntries(columns.map((column, i) => [column.dataset.column, widths[i]])))); }
                catch (_) { /* Keep resizing usable without persistent storage. */ }
            }
            function resize(i, value) {
                widths[i] = Math.min(maximum, Math.max(minimums[i], value));
                render();
            }
            handles.forEach((handle, i) => {
                let drag = null;
                handle.addEventListener('pointerdown', event => {
                    if (event.button !== 0 || drag) return;
                    event.preventDefault();
                    handle.focus();
                    drag = { id: event.pointerId, x: event.clientX, width: widths[i] };
                    handle.setPointerCapture(event.pointerId);
                    table.classList.add('is-resizing');
                });
                handle.addEventListener('pointermove', event => {
                    if (drag?.id === event.pointerId) resize(i, drag.width + event.clientX - drag.x);
                });
                function finish(event, cancelled) {
                    if (!drag || drag.id !== event.pointerId) return;
                    const previous = drag;
                    drag = null;
                    if (cancelled) resize(i, previous.width);
                    else save();
                    table.classList.remove('is-resizing');
                    if (handle.hasPointerCapture(previous.id)) handle.releasePointerCapture(previous.id);
                }
                handle.addEventListener('pointerup', event => finish(event, false));
                handle.addEventListener('pointercancel', event => finish(event, true));
                handle.addEventListener('lostpointercapture', event => finish(event, true));
                handle.addEventListener('keydown', event => {
                    if (!['ArrowLeft', 'ArrowRight', 'Home'].includes(event.key) || drag) return;
                    event.preventDefault();
                    resize(i, event.key === 'Home' ? defaults[i] : widths[i] + (event.key === 'ArrowRight' ? step : -step));
                    save();
                });
                handle.addEventListener('dblclick', () => { resize(i, defaults[i]); save(); });
            });
            document.querySelectorAll('[data-table-width-reset]').forEach(button => {
                if (button.dataset.tableWidthReset !== name) return;
                button.addEventListener('click', () => {
                    widths.splice(0, widths.length, ...defaults);
                    render();
                    try { localStorage.removeItem(storageKey); } catch (_) { /* Optional storage. */ }
                });
            });
            document.querySelectorAll('[data-table-controls]').forEach(control => {
                if (control.dataset.tableControls === name) control.hidden = false;
            });
            render();
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initialise);
    else initialise();
})();
