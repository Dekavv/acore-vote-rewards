(function () {
    'use strict';

    var root = document.querySelector('.avr');
    if (!root) {
        return;
    }
    var loadedAt = 0;
    var ticking = 0;
    var checking = 0;
    var checksLeft = 0;

    function clock(seconds) {
        var h = Math.floor(seconds / 3600);
        var m = Math.floor(seconds % 3600 / 60);
        var s = seconds % 60;
        return h + ':' + String(m).padStart(2, '0') + ':' + String(s).padStart(2, '0');
    }

    // Count down the waiting times without asking the server
    function tick() {
        var passed = Math.floor((Date.now() - loadedAt) / 1000);
        var over = false;
        root.querySelectorAll('.avr-state').forEach(function (el) {
            var total = Number(el.dataset.wait);
            if (total) {
                over = over || total <= passed;
                el.textContent = el.dataset.text.replace('%s', clock(Math.max(0, total - passed)));
            }
        });
        if (over) {
            window.clearInterval(ticking);
            refresh(false);
        }
    }

    // Fetch this same page and swap only our part, so the theme and the language stay as they are
    function refresh(announce) {
        return window.fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (response) { return response.text(); })
            .then(function (html) {
                var fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('.avr');
                if (!fresh) {
                    return;
                }
                var help = root.querySelector('.avr-help');
                var helpOpen = help && help.open;
                root.replaceWith(fresh);
                root = fresh;
                if (helpOpen) {
                    root.querySelector('.avr-help').open = true;
                }
                start();
                if (announce && root.dataset.news) {
                    var toast = root.querySelector('.avr-toast');
                    toast.hidden = false;
                    window.setTimeout(function () { toast.textContent = root.dataset.news; }, 50);
                }
            });
    }

    // After pressing "Vote", ask now and then whether the toplist has confirmed it
    function check() {
        if (document.hidden) {
            return;
        }
        checksLeft -= 1;
        if (checksLeft < 0) {
            window.clearInterval(checking);
            return;
        }
        window.fetch(root.dataset.status, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (response) { return response.ok ? response.text() : root.dataset.last; })
            .then(function (last) {
                return last !== root.dataset.last ? refresh(true) : null;
            })
            .catch(function () { /* Try again on the next turn */ });
    }

    function start() {
        loadedAt = Date.now();
        window.clearInterval(ticking);
        if (root.querySelector('.avr-state:not([data-wait="0"])')) {
            tick();
            ticking = window.setInterval(tick, 1000);
        }
        root.querySelectorAll('.avr-site form').forEach(function (form) {
            form.addEventListener('submit', function () {
                var card = form.closest('.avr-site');
                var state = card.querySelector('.avr-state');
                card.classList.add('avr-site--waiting');
                state.textContent = state.dataset.waiting;
                window.clearInterval(checking);
                checksLeft = 90; // Fifteen minutes: toplists retry a failed call after five and ten
                checking = window.setInterval(check, 10000);
            });
        });
    }

    document.addEventListener('visibilitychange', function () {
        if (checksLeft > 0) {
            check();
        }
    });
    start();
}());
