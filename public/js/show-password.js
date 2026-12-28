// Puts a "Show" button on every password box on the page.
(function () {
    var script = document.currentScript || document.querySelector('script[src*="show-password.js"]');
    var show = (script && script.getAttribute('data-show')) || 'Show';
    var hide = (script && script.getAttribute('data-hide')) || 'Hide';

    document.querySelectorAll('input[type="password"]:not([data-show-button])').forEach(function (input) {
        input.setAttribute('data-show-button', '1');

        var button = document.createElement('button');
        button.type = 'button';
        button.textContent = show;
        button.setAttribute('aria-pressed', 'false');
        // The main till is scanned and typed into: keep Tab going to the next box.
        button.tabIndex = -1;

        var group = input.parentElement.classList.contains('input-group') ? input.parentElement : null;
        if (group && group.querySelector('.input-group-addon')) {
            button.className = 'btn btn-default btn-sm';
            var holder = document.createElement('span');
            holder.className = 'input-group-btn';
            holder.appendChild(button);
            group.appendChild(holder);
        } else if (group) {
            button.className = 'btn btn-outline-secondary';
            group.appendChild(button);
        } else {
            button.className = 'btn btn-link show-password';
            input.parentElement.classList.add('has-show-password');
            input.parentElement.appendChild(button);
        }

        function set(visible) {
            input.type = visible ? 'text' : 'password';
            button.textContent = visible ? hide : show;
            button.setAttribute('aria-pressed', visible ? 'true' : 'false');
        }
        button.addEventListener('click', function () {
            set(input.type === 'password');
            input.focus();
        });
        // Sent as a password again, so the browser does not remember it as text.
        if (input.form) {
            input.form.addEventListener('submit', function () { set(false); });
        }
    });
})();
