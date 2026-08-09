import './bootstrap';

/**
 * Minimal, dependency-free toggle for the off-canvas sidebar on small screens.
 * No external library is used.
 */
document.addEventListener('DOMContentLoaded', () => {
    const toggle = document.getElementById('sidebarToggle');
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');

    if (!toggle || !sidebar || !overlay) {
        return;
    }

    const closeSidebar = () => {
        sidebar.classList.remove('is-open');
        overlay.classList.remove('is-open');
        toggle.setAttribute('aria-expanded', 'false');
    };

    const openSidebar = () => {
        sidebar.classList.add('is-open');
        overlay.classList.add('is-open');
        toggle.setAttribute('aria-expanded', 'true');
    };

    toggle.addEventListener('click', () => {
        if (sidebar.classList.contains('is-open')) {
            closeSidebar();
        } else {
            openSidebar();
        }
    });

    overlay.addEventListener('click', closeSidebar);
});

/**
 * Minimal, dependency-free dropdown for the header user menu (account link +
 * logout). Closes on: outside click, Esc, or picking a menu item.
 */
document.addEventListener('DOMContentLoaded', () => {
    const menu = document.getElementById('userMenu');
    const toggle = document.getElementById('userMenuToggle');
    const dropdown = document.getElementById('userMenuDropdown');

    if (!menu || !toggle || !dropdown) {
        return;
    }

    const closeMenu = () => {
        menu.classList.remove('is-open');
        toggle.setAttribute('aria-expanded', 'false');
    };

    const openMenu = () => {
        menu.classList.add('is-open');
        toggle.setAttribute('aria-expanded', 'true');
    };

    toggle.addEventListener('click', (event) => {
        event.stopPropagation();
        if (menu.classList.contains('is-open')) {
            closeMenu();
        } else {
            openMenu();
        }
    });

    document.addEventListener('click', (event) => {
        if (menu.classList.contains('is-open') && !menu.contains(event.target)) {
            closeMenu();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && menu.classList.contains('is-open')) {
            closeMenu();
            toggle.focus();
        }
    });

    dropdown.querySelectorAll('.user-menu-item').forEach((item) => {
        item.addEventListener('click', closeMenu);
    });
});

/**
 * Minimal "copy to clipboard" support for the once-only join-link URL box
 * on the admin members page. No external library is used.
 */
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-copy-target]');

    if (!button) {
        return;
    }

    const input = document.getElementById(button.getAttribute('data-copy-target'));

    if (!input || !navigator.clipboard) {
        return;
    }

    navigator.clipboard.writeText(input.value).then(() => {
        const originalLabel = button.textContent;
        button.textContent = button.dataset.copiedLabel || originalLabel;
        window.setTimeout(() => {
            button.textContent = originalLabel;
        }, 1500);
    });
});

/**
 * My Account page: the "current password" field is never shown twice.
 * The profile card (name/email) has no visible password field at all —
 * only a hidden one. If the email is actually being changed, submitting
 * the form pops a small modal asking for the current password once; the
 * value is copied into the hidden field and the form is resubmitted. If
 * only the name changed (email unchanged), the form submits immediately
 * with no password prompt at all.
 */
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('accountProfileForm');
    const emailInput = document.getElementById('accountEmailInput');
    const hiddenPassword = document.getElementById('accountProfileCurrentPassword');
    const overlay = document.getElementById('emailConfirmOverlay');
    const passwordInput = document.getElementById('emailConfirmPasswordInput');
    const cancelButton = document.getElementById('emailConfirmCancel');
    const confirmButton = document.getElementById('emailConfirmSubmit');

    if (!form || !emailInput || !hiddenPassword || !overlay || !passwordInput || !cancelButton || !confirmButton) {
        return;
    }

    const originalEmail = form.dataset.originalEmail;

    const closeModal = () => {
        overlay.hidden = true;
    };

    const openModal = () => {
        passwordInput.value = '';
        overlay.hidden = false;
        passwordInput.focus();
    };

    form.addEventListener('submit', (event) => {
        const emailChanged = emailInput.value !== originalEmail;

        if (emailChanged && !hiddenPassword.value) {
            event.preventDefault();
            openModal();
        }
    });

    cancelButton.addEventListener('click', closeModal);

    confirmButton.addEventListener('click', () => {
        hiddenPassword.value = passwordInput.value;
        overlay.hidden = true;
        form.requestSubmit();
    });

    overlay.addEventListener('click', (event) => {
        if (event.target === overlay) {
            closeModal();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !overlay.hidden) {
            closeModal();
        }
    });
});
