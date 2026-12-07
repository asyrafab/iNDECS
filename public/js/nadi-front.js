(() => {
    'use strict';

    const front = document.querySelector('[data-nadi-front]');
    if (!front) return;

    const video = front.querySelector('[data-nadi-video]');
    const veil = front.querySelector('[data-nadi-veil]');
    const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
    const root = document.documentElement;
    const syncPlayback = () => {
        if (motion.matches || root.dataset.motion === 'reduced') video.pause();
        else if (video.paused) video.play().catch(() => {});
    };
    motion.addEventListener('change', syncPlayback);
    new MutationObserver(syncPlayback).observe(root, { attributes: true, attributeFilter: ['data-motion'] });
    syncPlayback();

    const dialog = front.querySelector('[data-nadi-login]');
    if (typeof dialog.showModal !== 'function') return;

    let veilRaf = 0;
    const updateVeilCutout = () => {
        if (!veil) return;
        const rect = dialog.getBoundingClientRect();
        if (rect.width <= 0 || rect.height <= 0) return;
        const vw = window.innerWidth;
        const vh = window.innerHeight;
        const inset = 0.5;
        const x = rect.left + inset;
        const y = rect.top + inset;
        const w = Math.max(0, rect.width - inset * 2);
        const h = Math.max(0, rect.height - inset * 2);
        const r = Math.min(19.5, w / 2, h / 2);
        veil.style.clipPath = `path("M 0 0 H ${vw} V ${vh} H 0 Z M ${x + r} ${y} A ${r} ${r} 0 0 0 ${x} ${y + r} V ${y + h - r} A ${r} ${r} 0 0 0 ${x + r} ${y + h} H ${x + w - r} A ${r} ${r} 0 0 0 ${x + w} ${y + h - r} V ${y + r} A ${r} ${r} 0 0 0 ${x + w - r} ${y} H ${x + r} Z")`;
    };
    const trackVeilFor = durationMs => {
        cancelAnimationFrame(veilRaf);
        const end = performance.now() + durationMs;
        const step = now => {
            updateVeilCutout();
            if (now < end) veilRaf = requestAnimationFrame(step);
        };
        veilRaf = requestAnimationFrame(step);
    };

    const openLink = front.querySelector('[data-nadi-login-open]');
    const closeLink = dialog.querySelector('[data-nadi-login-close]');
    const plainClick = event => event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey;

    front.querySelector('[data-nadi-login-launch]').addEventListener('submit', event => {
        event.preventDefault();
        if (!dialog.open) dialog.showModal();
        updateVeilCutout();
        trackVeilFor(340);
    });
    closeLink.addEventListener('click', event => {
        if (!plainClick(event)) return;
        event.preventDefault();
        trackVeilFor(240);
        dialog.close();
    });
    dialog.addEventListener('click', event => {
        const rect = dialog.getBoundingClientRect();
        if (
            event.clientX < rect.left ||
            event.clientX > rect.right ||
            event.clientY < rect.top ||
            event.clientY > rect.bottom
        ) {
            trackVeilFor(240);
            dialog.close();
        }
    });
    window.addEventListener('resize', () => {
        if (dialog.open) updateVeilCutout();
    });
    dialog.addEventListener('close', () => {
        trackVeilFor(240);
        if (front.hasAttribute('data-login-page')) window.location.replace(closeLink.href);
        else openLink.focus();
    });

    if (dialog.open) {
        dialog.removeAttribute('open');
        dialog.showModal();
        updateVeilCutout();
        trackVeilFor(340);
    }
})();
