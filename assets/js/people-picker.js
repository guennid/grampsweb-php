/*
 * Personen-Autocomplete fuer Eingabefelder mit data-people-picker.
 * Laedt Vorschlaege per AJAX von people_search.php (statt einer Datalist
 * mit allen 37k+ Personen im HTML). Ausgewaehlt wird die Gramps-ID, die
 * serverseitig von crud_resolve_ref()/family_pick_person() aufgeloest wird.
 */
(function () {
    'use strict';

    var ENDPOINT = 'people_search.php';
    var DEBOUNCE = 220;

    var box = null;
    var activeInput = null;
    var items = [];
    var idx = -1;
    var timer = null;
    var reqSeq = 0;

    function ensureBox() {
        if (box) {
            return box;
        }
        box = document.createElement('div');
        box.className = 'people-picker-menu';
        box.setAttribute('role', 'listbox');
        box.hidden = true;
        box.addEventListener('mousedown', function (ev) {
            var opt = ev.target && ev.target.closest ? ev.target.closest('.people-picker-option') : null;
            if (!opt) {
                return;
            }
            ev.preventDefault();
            choose(parseInt(opt.getAttribute('data-index'), 10));
        });
        document.body.appendChild(box);
        return box;
    }

    function position(input) {
        var r = input.getBoundingClientRect();
        box.style.left = (r.left + window.pageXOffset) + 'px';
        box.style.top = (r.bottom + window.pageYOffset + 2) + 'px';
        box.style.width = Math.max(r.width, 280) + 'px';
    }

    function close() {
        if (box) {
            box.hidden = true;
            box.innerHTML = '';
        }
        activeInput = null;
        items = [];
        idx = -1;
    }

    function render(input) {
        ensureBox();
        box.innerHTML = '';
        if (!items.length) {
            close();
            return;
        }
        items.forEach(function (it, i) {
            var opt = document.createElement('div');
            opt.className = 'people-picker-option' + (i === idx ? ' active' : '');
            opt.setAttribute('role', 'option');
            opt.setAttribute('data-index', String(i));
            opt.setAttribute('aria-selected', i === idx ? 'true' : 'false');

            var idEl = document.createElement('span');
            idEl.className = 'pp-id';
            idEl.textContent = it.gramps_id;
            var nameEl = document.createElement('span');
            nameEl.className = 'pp-name';
            nameEl.textContent = it.name;
            opt.appendChild(idEl);
            opt.appendChild(nameEl);
            box.appendChild(opt);
        });
        position(input);
        box.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    function choose(i) {
        if (!activeInput || i < 0 || i >= items.length) {
            return;
        }
        var input = activeInput;
        var it = items[i];
        input.value = it.gramps_id;
        input.title = it.gramps_id + ' \u00b7 ' + it.name;
        input.setAttribute('data-picked', '1');
        input.setAttribute('aria-expanded', 'false');
        close();
    }

    function load(input, q) {
        var seq = ++reqSeq;
        fetch(ENDPOINT + '?q=' + encodeURIComponent(q), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        }).then(function (res) {
            return res.ok ? res.json() : { results: [] };
        }).then(function (data) {
            if (seq !== reqSeq || input !== activeInput) {
                return;
            }
            items = Array.isArray(data.results) ? data.results : [];
            idx = -1;
            render(input);
        }).catch(function () {
            if (seq === reqSeq && input === activeInput) {
                close();
            }
        });
    }

    function schedule(input) {
        activeInput = input;
        input.setAttribute('aria-expanded', 'false');
        var q = input.value.trim();
        if (timer) {
            clearTimeout(timer);
        }
        if (q.length < 2) {
            close();
            activeInput = input;
            return;
        }
        timer = setTimeout(function () {
            if (activeInput === input) {
                load(input, q);
            }
        }, DEBOUNCE);
    }

    function move(delta) {
        if (!items.length || !activeInput) {
            return;
        }
        idx = (idx + delta + items.length) % items.length;
        render(activeInput);
    }

    function init() {
        var inputs = document.querySelectorAll('input[data-people-picker]');
        Array.prototype.forEach.call(inputs, function (input) {
            input.setAttribute('autocomplete', 'off');
            input.setAttribute('role', 'combobox');
            input.setAttribute('aria-autocomplete', 'list');
            input.setAttribute('aria-expanded', 'false');

            input.addEventListener('input', function () {
                input.removeAttribute('data-picked');
                input.removeAttribute('title');
                schedule(input);
            });
            input.addEventListener('focus', function () {
                if (input.value.trim().length >= 2 && !input.getAttribute('data-picked')) {
                    schedule(input);
                }
            });
            input.addEventListener('keydown', function (ev) {
                if (ev.key === 'ArrowDown') {
                    if (activeInput !== input || !items.length) {
                        schedule(input);
                    } else {
                        move(1);
                    }
                    ev.preventDefault();
                } else if (ev.key === 'ArrowUp') {
                    if (activeInput === input && items.length) {
                        move(-1);
                        ev.preventDefault();
                    }
                } else if (ev.key === 'Enter') {
                    if (activeInput === input && items.length && idx >= 0) {
                        choose(idx);
                        ev.preventDefault();
                    }
                } else if (ev.key === 'Escape') {
                    if (activeInput === input) {
                        close();
                    }
                } else if (ev.key === 'Tab') {
                    if (activeInput === input) {
                        close();
                    }
                }
            });
            input.addEventListener('blur', function () {
                if (activeInput === input) {
                    close();
                }
            });
        });

        window.addEventListener('resize', function () {
            if (activeInput && box && !box.hidden) {
                position(activeInput);
            }
        });
        window.addEventListener('scroll', function () {
            if (activeInput && box && !box.hidden) {
                position(activeInput);
            }
        }, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
