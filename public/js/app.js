/**
 * SkillBridge Campus - Progressive Enhancement UI Helpers
 */

document.addEventListener('DOMContentLoaded', function () {
    // 1. Mobile navigation toggle
    var navToggle = document.getElementById('nav-toggle');
    var primaryNav = document.getElementById('primary-nav');

    if (navToggle && primaryNav) {
        navToggle.addEventListener('click', function () {
            var isOpen = primaryNav.classList.toggle('is-open');
            navToggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });
    }

    // 2. Dismissible alert banners
    var closeButtons = document.querySelectorAll('.alert-close');
    closeButtons.forEach(function (btn) {
        btn.addEventListener('click', function () {
            var alertBox = btn.closest('.alert');
            if (alertBox) {
                alertBox.remove();
            }
        });
    });

    // 3. Confirmation prompts for sensitive actions (uses data-confirm attribute)
    var confirmables = document.querySelectorAll('[data-confirm]');
    confirmables.forEach(function (el) {
        var eventName = el.tagName === 'FORM' ? 'submit' : 'click';
        el.addEventListener(eventName, function (event) {
            var message = el.getAttribute('data-confirm') || 'Are you sure you want to proceed?';
            if (!window.confirm(message)) {
                event.preventDefault();
            }
        });
    });

    // 4. Request type toggle helper (Open Learning vs Skill Exchange)
    var requestTypeInputs = document.querySelectorAll('input[name="request_type"]');
    var offeredGroup = document.getElementById('offered-listing-group');
    var offeredSelect = document.getElementById('offered_listing_id');

    if (requestTypeInputs.length > 0 && offeredGroup) {
        var syncOfferedVisibility = function () {
            var selected = document.querySelector('input[name="request_type"]:checked');
            var isExchange = selected && selected.value === 'Skill Exchange';
            offeredGroup.style.display = isExchange ? 'block' : 'none';
            if (offeredSelect) {
                offeredSelect.required = Boolean(isExchange);
            }
        };

        requestTypeInputs.forEach(function (input) {
            input.addEventListener('change', syncOfferedVisibility);
        });
        syncOfferedVisibility();
    }
});
