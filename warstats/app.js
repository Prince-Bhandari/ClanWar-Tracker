// Small extras. Every page works without this file, except for the light and dark switch.
'use strict';
(function () {
    var root = document.documentElement;

    // Light and dark. The choice is kept in a cookie so the server can draw the next page the same way.
    var toggle = document.querySelector('[data-theme-toggle]');
    if (toggle) {
        var label = function () {
            toggle.textContent = root.dataset.theme === 'light' ? 'Switch to dark mode' : 'Switch to light mode';
        };
        toggle.hidden = false;
        label();
        toggle.addEventListener('click', function () {
            var next = root.dataset.theme === 'light' ? 'dark' : 'light';
            root.dataset.theme = next;
            document.cookie = 'theme=' + next + '; Max-Age=31536000; Path=/; SameSite=Lax'
                + (location.protocol === 'https:' ? '; Secure' : '');
            var meta = document.querySelector('meta[name="theme-color"]');
            if (meta) {
                meta.content = next === 'light' ? '#f4f6f9' : '#0f1420';
            }
            label();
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
