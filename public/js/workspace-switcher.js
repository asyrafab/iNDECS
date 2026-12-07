// Keep the native disclosure as the no-JavaScript and keyboard fallback.
document.querySelectorAll('.workspace-switcher').forEach(disclosure => {
    const summary = disclosure.querySelector('summary');
    const panel = disclosure.querySelector('.workspace-switcher-panel');
    if (!summary || !panel || typeof panel.animate !== 'function') return;
    const preference = matchMedia('(prefers-reduced-motion: reduce)');
    const reduced = () => preference.matches || document.documentElement.dataset.motion === 'reduced';
    let desired = disclosure.open;
    let animation = null;
    const finish = () => {
        disclosure.open = desired;
        disclosure.dataset.expanded = String(desired);
        animation?.cancel();
        animation = null;
        delete disclosure.dataset.animating;
        panel.inert = false;
    };
    disclosure.dataset.expanded = String(desired);
    summary.addEventListener('click', event => {
        event.preventDefault();
        desired = !desired;
        const tokens = getComputedStyle(document.documentElement);
        const timing = tokens.getPropertyValue('--duration-normal').trim();
        const duration = parseFloat(timing) * (timing.endsWith('ms') ? 1 : 1000);
        if (reduced() || document.hidden || !duration) { finish(); return; }
        disclosure.dataset.expanded = String(desired);
        panel.inert = !desired;
        if (animation) {
            animation.reverse();
            return;
        }

        // Keep the header and the sidebar's flex sizing out of the animation.
        disclosure.open = true;
        disclosure.dataset.animating = '';
        const expanded = { height: `${panel.getBoundingClientRect().height}px` };
        const collapsed = { height: '0px' };
        const transition = panel.animate(desired ? [collapsed, expanded] : [expanded, collapsed], {
            duration, easing: tokens.getPropertyValue('--ease-standard').trim(), fill: 'both',
        });
        animation = transition;
        transition.onfinish = () => {
            if (animation === transition && transition.playState === 'finished') finish();
        };
    });
    disclosure.addEventListener('toggle', () => {
        if (!animation) {
            desired = disclosure.open;
            disclosure.dataset.expanded = String(desired);
        }
    });
    preference.addEventListener('change', () => { if (reduced()) finish(); });
    new MutationObserver(() => { if (reduced()) finish(); })
        .observe(document.documentElement, { attributes: true, attributeFilter: ['data-motion'] });
    document.addEventListener('visibilitychange', () => { if (document.hidden) finish(); });
});
