// KEJ-001: fingerprint the visitor's file in the browser and send only the SHA-256 to MBSP.
(() => {
    const section = document.querySelector('[data-hash-check]');
    if (!section) return;
    const input = section.querySelector('[data-hash-input]');
    const output = section.querySelector('[data-hash-result]');
    const token = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const messages = {
        signed: 'Sepadan — fail ini ialah salinan rasmi yang ditandatangani.',
        unsigned: 'Sepadan dengan salinan sebelum ditandatangani. Minta salinan bertandatangan daripada pemohon.',
        listed: 'Sepadan — fail ini sama dengan fail yang disenaraikan dalam surat.',
        none: 'Tidak sepadan — fail ini bukan salinan rasmi.',
    };
    input?.addEventListener('change', async () => {
        const file = input.files?.[0];
        if (!file) return;
        if (!window.crypto?.subtle) {
            output.textContent = 'Pelayar ini tidak dapat mengira cap jari fail.';
            return;
        }
        output.textContent = 'Menyemak…';
        try {
            const digest = await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
            const hex = Array.from(new Uint8Array(digest), (b) => b.toString(16).padStart(2, '0')).join('');
            const response = await fetch(section.dataset.endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
                body: JSON.stringify({ sha256: hex }),
            });
            if (response.status === 429) {
                output.textContent = 'Terlalu banyak semakan. Cuba semula sebentar lagi.';
                return;
            }
            const data = await response.json();
            output.textContent = messages[data.result] ?? messages.none;
        } catch (error) {
            output.textContent = 'Semakan tidak dapat dibuat. Cuba semula.';
        }
    });
})();
