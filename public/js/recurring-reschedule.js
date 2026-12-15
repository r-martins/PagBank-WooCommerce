/**
 * PB-1126: toggle date forms for advance / postpone on my-account subscription view.
 */
(function () {
    function ready(fn) {
        if (document.readyState !== 'loading') {
            fn();
        } else {
            document.addEventListener('DOMContentLoaded', fn);
        }
    }

    ready(function () {
        document.querySelectorAll('[data-rm-pagbank-reschedule-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                var targetId = btn.getAttribute('data-rm-pagbank-reschedule-toggle');
                var panel = targetId ? document.getElementById(targetId) : null;
                if (!panel) {
                    return;
                }
                document.querySelectorAll('.rm-pagbank-reschedule-panel').forEach(function (p) {
                    if (p !== panel) {
                        p.hidden = true;
                    }
                });
                panel.hidden = !panel.hidden;
                if (!panel.hidden) {
                    var input = panel.querySelector('input[type="date"]');
                    if (input) {
                        input.focus();
                    }
                }
            });
        });

        document.querySelectorAll('.rm-pagbank-reschedule-form').forEach(function (form) {
            form.querySelectorAll('[data-rm-pagbank-reschedule-date]').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var ymd = btn.getAttribute('data-rm-pagbank-reschedule-date');
                    var input = form.querySelector('input[name="reschedule_date"]');
                    if (!ymd || !input) {
                        return;
                    }
                    var min = input.getAttribute('min');
                    var max = input.getAttribute('max');
                    if ((min && ymd < min) || (max && ymd > max)) {
                        return;
                    }
                    input.value = ymd;
                    input.dispatchEvent(new Event('change', { bubbles: true }));
                    form.querySelectorAll('.rm-pagbank-reschedule-quick-btn').forEach(function (b) {
                        b.classList.toggle(
                            'is-selected',
                            b.getAttribute('data-rm-pagbank-reschedule-date') === ymd
                        );
                    });
                });
            });

            form.addEventListener('submit', function (e) {
                var input = form.querySelector('input[name="reschedule_date"]');
                if (!input || !input.value) {
                    e.preventDefault();
                    window.alert(form.getAttribute('data-msg-required') || 'Selecione uma data.');
                    return;
                }
                var min = input.getAttribute('min');
                var max = input.getAttribute('max');
                if (min && input.value < min) {
                    e.preventDefault();
                    window.alert(form.getAttribute('data-msg-range') || 'Data fora do intervalo permitido.');
                    return;
                }
                if (max && input.value > max) {
                    e.preventDefault();
                    window.alert(form.getAttribute('data-msg-range') || 'Data fora do intervalo permitido.');
                    return;
                }
                var today = form.getAttribute('data-today');
                if (today && input.value <= today) {
                    var warn = form.getAttribute('data-msg-immediate');
                    if (warn && !window.confirm(warn)) {
                        e.preventDefault();
                    }
                }
            });
        });
    });
})();
