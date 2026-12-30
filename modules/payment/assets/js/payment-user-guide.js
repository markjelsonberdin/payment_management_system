(function () {
    'use strict';

    if (window.__pmsUserGuideInit) {
        return;
    }
    window.__pmsUserGuideInit = true;

    function initDrawer() {
        var drawer = document.getElementById('pmsUserGuideDrawer');
        var backdrop = document.getElementById('pmsUserGuideBackdrop');
        if (!drawer || !backdrop) {
            return;
        }

        var lastTrigger = null;
        var closeTimer = null;

        function setExpanded(trigger, expanded) {
            if (trigger) {
                trigger.setAttribute('aria-expanded', expanded ? 'true' : 'false');
            }
        }

        function openDrawer(trigger) {
            if (closeTimer) {
                window.clearTimeout(closeTimer);
                closeTimer = null;
            }
            lastTrigger = trigger || null;
            setExpanded(lastTrigger, true);
            backdrop.hidden = false;
            drawer.hidden = false;
            document.body.style.overflow = 'hidden';

            window.requestAnimationFrame(function () {
                backdrop.classList.add('is-open');
                drawer.classList.add('is-open');
                var closeBtn = drawer.querySelector('[data-pms-guide-close]');
                if (closeBtn) {
                    closeBtn.focus();
                }
            });
        }

        function closeDrawer() {
            backdrop.classList.remove('is-open');
            drawer.classList.remove('is-open');
            document.body.style.overflow = '';
            setExpanded(lastTrigger, false);

            closeTimer = window.setTimeout(function () {
                backdrop.hidden = true;
                drawer.hidden = true;
                if (lastTrigger && typeof lastTrigger.focus === 'function') {
                    lastTrigger.focus();
                }
            }, 220);
        }

        document.addEventListener('click', function (ev) {
            var openBtn = ev.target.closest('[data-pms-guide-open]');
            if (openBtn) {
                ev.preventDefault();
                openDrawer(openBtn);
                return;
            }
            var closeBtn = ev.target.closest('[data-pms-guide-close]');
            if (closeBtn) {
                ev.preventDefault();
                closeDrawer();
            }
        });

        backdrop.addEventListener('click', closeDrawer);

        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape' && !drawer.hidden) {
                ev.preventDefault();
                closeDrawer();
            }
        });

        // Drawer tabs ('This Page' vs. 'Portal Workflow')
        var tabButtons = drawer.querySelectorAll('[data-pms-guide-tab]');
        var tabPanels = drawer.querySelectorAll('[data-pms-guide-panel]');
        tabButtons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var target = btn.getAttribute('data-pms-guide-tab');
                tabButtons.forEach(function (b) {
                    var active = b === btn;
                    b.classList.toggle('is-active', active);
                    b.setAttribute('aria-selected', active ? 'true' : 'false');
                });
                tabPanels.forEach(function (panel) {
                    panel.hidden = panel.getAttribute('data-pms-guide-panel') !== target;
                });
            });
        });
    }

    function initFullManual() {
        var manualRoot = document.getElementById('pmsFullUserManual');
        if (!manualRoot) {
            return;
        }

        var searchInput = document.getElementById('pmsManualSearchInput');
        var clearBtn = document.getElementById('pmsManualSearchClear');
        var countLabel = document.getElementById('pmsManualSearchCount');
        var emptyState = document.getElementById('pmsManualEmptyState');
        var printBtn = document.getElementById('pmsManualPrintBtn');
        var cards = Array.prototype.slice.call(manualRoot.querySelectorAll('[data-manual-section]'));
        var tocLinks = Array.prototype.slice.call(manualRoot.querySelectorAll('[data-toc-section]'));

        function applySearch() {
            if (!searchInput) {
                return;
            }
            var q = (searchInput.value || '').trim().toLowerCase();
            var visibleCount = 0;

            cards.forEach(function (card) {
                var hay = (card.getAttribute('data-search-text') || card.textContent || '').toLowerCase();
                var match = q === '' || hay.indexOf(q) !== -1;
                card.hidden = !match;
                if (match) {
                    visibleCount++;
                }
            });

            if (clearBtn) {
                clearBtn.hidden = q === '';
            }
            if (countLabel) {
                countLabel.textContent = q === ''
                    ? (cards.length + ' sections')
                    : (visibleCount + ' of ' + cards.length + ' matching sections');
            }
            if (emptyState) {
                emptyState.hidden = visibleCount > 0;
            }
        }

        if (searchInput) {
            searchInput.addEventListener('input', applySearch);
            applySearch();
        }

        if (clearBtn && searchInput) {
            clearBtn.addEventListener('click', function () {
                searchInput.value = '';
                applySearch();
                searchInput.focus();
            });
        }

        if (printBtn) {
            printBtn.addEventListener('click', function () {
                if (searchInput && searchInput.value.trim() !== '') {
                    searchInput.value = '';
                    applySearch();
                }
                window.print();
            });
        }

        // Active TOC click highlight
        tocLinks.forEach(function (link) {
            link.addEventListener('click', function () {
                var sec = link.getAttribute('data-toc-section');
                tocLinks.forEach(function (l) {
                    l.classList.toggle('is-active', l === link);
                });
                cards.forEach(function (c) {
                    c.classList.toggle('is-highlighted', c.getAttribute('data-manual-section') === sec);
                });
            });
        });

        // Deep-link section auto-scroll
        var initialSection = manualRoot.getAttribute('data-initial-section');
        if (initialSection) {
            var targetCard = manualRoot.querySelector('[data-manual-section="' + initialSection.replace(/"/g, '') + '"]');
            if (targetCard) {
                targetCard.classList.add('is-highlighted');
                tocLinks.forEach(function (l) {
                    l.classList.toggle('is-active', l.getAttribute('data-toc-section') === initialSection);
                });
                window.requestAnimationFrame(function () {
                    targetCard.scrollIntoView({ behavior: 'smooth', block: 'start' });
                });
            }
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initDrawer();
            initFullManual();
        });
    } else {
        initDrawer();
        initFullManual();
    }
})();
