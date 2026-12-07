// Progressive enhancement for file-folder category tabs on /library.
// Keeps standard <a href> navigation as the no-JavaScript and deep-link baseline.
document.querySelectorAll('[data-library-folder]').forEach(folder => {
    const tablist = folder.querySelector('[data-library-tabs]');
    const content = folder.querySelector('[data-library-content]');
    const emptyState = folder.querySelector('[data-library-empty]');
    const categoryInput = document.querySelector('[data-library-category-input]');
    if (!tablist || !content) return;

    const tabs = [...tablist.querySelectorAll('[data-library-tab]')];
    const groups = [...folder.querySelectorAll('[data-library-group]')];
    if (tabs.length === 0) return;

    const motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
    const isReducedMotion = () => motionQuery.matches || document.documentElement.dataset.motion === 'reduced';

    let contentAnimation = null;

    const finishAnimation = () => {
        contentAnimation?.cancel();
        contentAnimation = null;
    };

    const selectTab = (targetTab, pushUrl = true, focusTab = false) => {
        const previousIndex = tabs.findIndex(tab => tab.getAttribute('aria-current') === 'page');
        const nextIndex = tabs.indexOf(targetTab);
        if (nextIndex === -1) return;

        const selectedCategory = targetTab.dataset.libraryTab || '';

        tabs.forEach(tab => {
            if (tab === targetTab) {
                tab.setAttribute('aria-current', 'page');
            } else {
                tab.removeAttribute('aria-current');
            }
        });

        if (categoryInput) {
            categoryInput.value = selectedCategory;
        }

        if (pushUrl && targetTab.href) {
            window.history.replaceState(null, '', targetTab.href);
        }

        let visibleGroups = 0;
        groups.forEach(group => {
            const matches = selectedCategory === '' || group.dataset.libraryGroup === selectedCategory;
            group.hidden = !matches;
            const heading = group.querySelector('[data-library-group-heading]');
            if (heading) {
                heading.hidden = selectedCategory !== '';
            }
            if (matches) {
                visibleGroups++;
            }
        });

        // Reset first visible group separator margin cleanly via class
        let seenFirstVisible = false;
        groups.forEach(group => {
            if (group.hidden) {
                group.classList.remove('is-first-visible');
                return;
            }
            group.classList.toggle('is-first-visible', !seenFirstVisible);
            seenFirstVisible = true;
        });

        if (emptyState) {
            emptyState.hidden = visibleGroups > 0;
        }

        targetTab.scrollIntoView({ block: 'nearest', inline: 'nearest', behavior: isReducedMotion() ? 'auto' : 'smooth' });
        if (focusTab) {
            targetTab.focus();
        }

        finishAnimation();
        if (previousIndex === nextIndex || isReducedMotion() || document.hidden || typeof content.animate !== 'function') {
            return;
        }

        const styles = getComputedStyle(document.documentElement);
        const timing = styles.getPropertyValue('--duration-normal').trim();
        const duration = parseFloat(timing) * (timing.endsWith('ms') ? 1 : 1000);
        const shift = styles.getPropertyValue('--space-3').trim() || '12px';
        const lift = styles.getPropertyValue('--space-1').trim() || '4px';
        if (!duration) return;

        const direction = previousIndex === -1 || nextIndex > previousIndex ? 1 : -1;
        const offsetX = direction > 0 ? shift : `-${shift}`;

        const anim = content.animate(
            [
                { opacity: 0, transform: `translate3d(${offsetX}, ${lift}, 0)` },
                { opacity: 1, transform: 'translate3d(0, 0, 0)' },
            ],
            {
                duration,
                easing: styles.getPropertyValue('--ease-standard').trim() || 'ease-out',
            },
        );
        contentAnimation = anim;
        anim.onfinish = () => {
            if (contentAnimation === anim) contentAnimation = null;
        };
    };

    // Mark initial first visible group
    let firstInit = false;
    groups.forEach(group => {
        if (!group.hidden && !firstInit) {
            group.classList.add('is-first-visible');
            firstInit = true;
        }
    });

    tabs.forEach((tab, index) => {
        tab.addEventListener('click', event => {
            if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            event.preventDefault();
            selectTab(tab, true, false);
        });

        tab.addEventListener('keydown', event => {
            let nextIdx = null;
            if (event.key === 'ArrowRight') nextIdx = (index + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') nextIdx = (index - 1 + tabs.length) % tabs.length;
            else if (event.key === 'Home') nextIdx = 0;
            else if (event.key === 'End') nextIdx = tabs.length - 1;
            if (nextIdx !== null) {
                event.preventDefault();
                selectTab(tabs[nextIdx], true, true);
            }
        });
    });

    motionQuery.addEventListener('change', () => { if (isReducedMotion()) finishAnimation(); });
    new MutationObserver(() => { if (isReducedMotion()) finishAnimation(); })
        .observe(document.documentElement, { attributes: true, attributeFilter: ['data-motion'] });
    document.addEventListener('visibilitychange', () => { if (document.hidden) finishAnimation(); });
});
