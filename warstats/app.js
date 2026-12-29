// Small extras. Every page works without this file, except for the light and dark switch.
'use strict';
(function () {
    var root = document.documentElement;

    // Light and dark. The cookie lets the server draw each page in the chosen theme. The copy in
    // localStorage corrects a page that the cookie did not reach, or one that was drawn before a change.
    var toggle = document.querySelector('[data-theme-toggle]');
    var meta = document.querySelector('meta[name="theme-color"]');
    var show = function (theme) {
        root.dataset.theme = theme;
        if (meta) {
            meta.content = theme === 'light' ? '#f4f6f9' : '#0f1420';
        }
        if (toggle) {
            toggle.textContent = theme === 'light' ? 'Switch to dark mode' : 'Switch to light mode';
        }
    };
    var saveCookie = function (theme) {
        // Remove copies saved for one folder only: the server would read those before the site-wide one.
        var parts = location.pathname.split('/');
        for (var i = 2; i < parts.length; i++) {
            var folder = parts.slice(0, i).join('/');
            document.cookie = 'theme=; Max-Age=0; Path=' + folder;
            document.cookie = 'theme=; Max-Age=0; Path=' + folder + '/';
        }
        document.cookie = 'theme=' + theme + '; Max-Age=31536000; Path=/; SameSite=Lax'
            + (location.protocol === 'https:' ? '; Secure' : '');
    };
    var sync = function () {
        var theme = null;
        try {
            theme = localStorage.getItem('theme');
        } catch (e) { /* storage is blocked: the cookie still works */ }
        if ((theme === 'light' || theme === 'dark') && theme !== root.dataset.theme) {
            saveCookie(theme);
            show(theme);
        }
    };
    show(root.dataset.theme);
    sync();
    window.addEventListener('pageshow', sync);   // a page brought back by the Back button
    window.addEventListener('storage', sync);    // a change made in another browser tab
    if (toggle) {
        toggle.hidden = false;
        toggle.addEventListener('click', function () {
            var next = root.dataset.theme === 'light' ? 'dark' : 'light';
            try {
                localStorage.setItem('theme', next);
            } catch (e) { /* storage is blocked: the cookie still works */ }
            saveCookie(next);
            show(next);
        });
    }

    // Filters apply as soon as they change.
    document.querySelectorAll('[data-autosubmit]').forEach(function (field) {
        field.addEventListener('change', function () {
            field.form.submit();
        });
    });

    // The menu closes on a tap outside it or on Escape.
    var menu = document.querySelector('details.menu');
    if (menu) {
        document.addEventListener('click', function (event) {
            if (menu.open && !menu.contains(event.target)) {
                menu.open = false;
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && menu.open) {
                menu.open = false;
                menu.querySelector('summary').focus();
            }
        });
    }

    // Show that a form is being sent, and stop it from being sent twice.
    var forms = document.querySelectorAll('form[method="post"]');
    forms.forEach(function (form) {
        form.addEventListener('submit', function (event) {
            if (form.dataset.busy) {
                event.preventDefault();
                return;
            }
            form.dataset.busy = '1';
            var button = event.submitter;
            if (button) {
                button.dataset.label = button.textContent;
                button.textContent = 'Please wait…';
                button.setAttribute('aria-busy', 'true');
            }
        });
    });
    // Coming back with the Back button must not leave a button stuck.
    window.addEventListener('pageshow', function () {
        forms.forEach(function (form) {
            delete form.dataset.busy;
            form.querySelectorAll('[aria-busy]').forEach(function (button) {
                button.textContent = button.dataset.label;
                button.removeAttribute('aria-busy');
            });
        });
    });
})();
