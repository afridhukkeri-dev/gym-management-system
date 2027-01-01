document.addEventListener('DOMContentLoaded', function () {
    const yearElement = document.getElementById('current-year');
    if (yearElement) {
        yearElement.textContent = new Date().getFullYear();
    }

    const themeForm = document.querySelector('[data-theme-settings-form]');
    if (themeForm && window.GymTheme) {
        const themeOptions = themeForm.querySelectorAll('[data-theme-option]');
        const themeStatus = themeForm.querySelector('.theme-status');
        let themeRequest = 0;

        themeOptions.forEach(function (option) {
            option.addEventListener('change', function () {
                if (!option.checked) {
                    return;
                }

                const preference = option.value;
                const previousPreference = window.GymTheme.getPreference();
                const requestId = ++themeRequest;
                window.GymTheme.apply(preference);
                themeStatus.textContent = '';
                themeStatus.classList.remove('text-danger');

                themeOptions.forEach(function (themeOption) {
                    themeOption.closest('.theme-option').classList.toggle(
                        'is-active',
                        themeOption.checked
                    );
                });

                const formData = new FormData(themeForm);
                formData.set('theme_preference', preference);

                fetch(themeForm.getAttribute('action'), {
                    method: 'POST',
                    body: formData,
                    credentials: 'same-origin',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    }
                }).then(function (response) {
                    if (!response.ok) {
                        return response.json().catch(function () {
                            throw new Error('Unable to save the theme preference.');
                        }).then(function (result) {
                            throw new Error(result.error || 'Unable to save the theme preference.');
                        });
                    }
                    return response.json();
                }).then(function (result) {
                    if (!result || result.success !== true) {
                        throw new Error(result && result.error
                            ? result.error
                            : 'Unable to save the theme preference.');
                    }
                }).catch(function (error) {
                    if (requestId !== themeRequest) {
                        return;
                    }

                    window.GymTheme.apply(previousPreference);
                    const fallbackOption = themeForm.querySelector(
                        '[data-theme-option][value="' + previousPreference + '"]'
                    );
                    if (fallbackOption) {
                        fallbackOption.checked = true;
                    }
                    themeOptions.forEach(function (themeOption) {
                        themeOption.closest('.theme-option').classList.toggle(
                            'is-active',
                            themeOption.checked
                        );
                    });
                    themeStatus.textContent = error.message || 'Unable to save the theme preference.';
                    themeStatus.classList.add('text-danger');
                });
            });
        });

        themeOptions.forEach(function (option) {
            option.closest('.theme-option').classList.toggle('is-active', option.checked);
        });
    }

    const eyeIcon = '<svg aria-hidden="true" viewBox="0 0 24 24" width="1.1rem" height="1.1rem" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg>';
    const eyeSlashIcon = '<svg aria-hidden="true" viewBox="0 0 24 24" width="1.1rem" height="1.1rem" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 3 18 18"></path><path d="M10.7 6.1A10.9 10.9 0 0 1 12 6c6.5 0 10 6 10 6a18.8 18.8 0 0 1-2.1 2.8"></path><path d="M6.6 6.6C3.5 8.7 2 12 2 12s3.5 7 10 7c1.7 0 3.2-.5 4.5-1.2"></path><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"></path></svg>';

    document.querySelectorAll('input[type="password"]').forEach(function (input) {
        if (input.dataset.passwordToggleReady === 'true') {
            return;
        }

        input.dataset.passwordToggleReady = 'true';

        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-outline-secondary password-toggle';
        button.setAttribute('aria-label', 'Show password');
        button.setAttribute('aria-pressed', 'false');
        button.title = 'Show password';
        button.innerHTML = eyeIcon;

        const parent = input.parentElement;
        let inputGroup = parent;

        if (!parent.classList.contains('input-group')) {
            inputGroup = document.createElement('div');
            inputGroup.className = 'input-group password-input-group';
            parent.insertBefore(inputGroup, input);
            inputGroup.appendChild(input);
        }

        inputGroup.classList.add('password-input-group');
        inputGroup.appendChild(button);

        button.addEventListener('click', function () {
            const shouldShow = input.type === 'password';
            input.type = shouldShow ? 'text' : 'password';
            button.setAttribute('aria-label', shouldShow ? 'Hide password' : 'Show password');
            button.setAttribute('aria-pressed', shouldShow ? 'true' : 'false');
            button.title = shouldShow ? 'Hide password' : 'Show password';
            button.innerHTML = shouldShow ? eyeSlashIcon : eyeIcon;
        });
    });
});
