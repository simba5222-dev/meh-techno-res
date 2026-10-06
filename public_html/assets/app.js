// Небольшие улучшения интерфейса

// ---------------------------------------------------------------------
// Кликабельные строки таблиц: <tr data-href="..."> открывает ссылку при
// клике в любом месте строки, а не только по узкому тексту-ссылке внутри.
// Клик по настоящей ссылке/кнопке/полю внутри строки работает как обычно.
// ---------------------------------------------------------------------
document.addEventListener('click', function (ev) {
    var row = ev.target.closest('tr[data-href]');
    if (!row) { return; }
    if (ev.target.closest('a, button, input, select, textarea, label')) { return; }
    var href = row.getAttribute('data-href');
    if (href) { window.location = href; }
});

// ---------------------------------------------------------------------
// Универсальные модальные окна на <dialog>: data-open-modal="id" открывает,
// data-close-modal (внутри диалога) закрывает, клик по подложке — тоже.
// ---------------------------------------------------------------------
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-open-modal]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var dlg = document.getElementById(btn.getAttribute('data-open-modal'));
            if (dlg && typeof dlg.showModal === 'function') { dlg.showModal(); }
        });
    });
    document.querySelectorAll('dialog.modal').forEach(function (dlg) {
        dlg.querySelectorAll('[data-close-modal]').forEach(function (btn) {
            btn.addEventListener('click', function () { dlg.close(); });
        });
        dlg.addEventListener('click', function (ev) {
            if (ev.target === dlg) { dlg.close(); }
        });
    });
});

// ---------------------------------------------------------------------
// Проверка отчёта (.review-form): клик «Принято»/«Частично» не отправляет
// форму сразу, а раскрывает выбор доли ставки за день — одно действие
// вместо двух разрозненных (решение владельца 05.10.2026). «Не принято»
// уходит сразу, доля ставки к нему не относится.
// ---------------------------------------------------------------------
document.addEventListener('click', function (ev) {
    var verdictBtn = ev.target.closest('.review-form [data-verdict]');
    if (verdictBtn) {
        var form = verdictBtn.closest('.review-form');
        var verdict = verdictBtn.getAttribute('data-verdict');
        form.querySelector('input[name="verdict"]').value = verdict;
        var rateStep = form.querySelector('.review-step-rate');
        // Доля ставки за день — одна на день. Если в этой форме её не
        // спрашивают (её уже спросили в другой форме на этой же странице),
        // отправляем сразу, как и «Не принято».
        if (verdict === 'rejected' || !rateStep) {
            form.submit();
        } else {
            form.querySelector('.review-step-main').hidden = true;
            rateStep.hidden = false;
        }
        return;
    }
    var confirmBtn = ev.target.closest('.review-form [data-rate-confirm]');
    if (confirmBtn) {
        var form2 = confirmBtn.closest('.review-form');
        form2.querySelector('input[name="rate_fraction"]').value = form2.querySelector('.rate-select').value;
        form2.submit();
        return;
    }
    var cancelBtn = ev.target.closest('.review-form [data-rate-cancel]');
    if (cancelBtn) {
        var form3 = cancelBtn.closest('.review-form');
        form3.querySelector('.review-step-rate').hidden = true;
        form3.querySelector('.review-step-main').hidden = false;
    }
});

// ---------------------------------------------------------------------
// Общее раскрытие блоков: кнопка с data-toggle="id" показывает/прячет
// элемент с этим id (скрыт атрибутом hidden).
// ---------------------------------------------------------------------
document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-toggle]');
    if (!btn) { return; }
    var target = document.getElementById(btn.getAttribute('data-toggle'));
    if (target) { target.hidden = !target.hidden; }
});

// Закрывать мобильное меню при клике на пункт навигации
document.addEventListener('DOMContentLoaded', function () {
    var nav = document.getElementById('mainNav');
    if (nav) {
        nav.querySelectorAll('a').forEach(function (link) {
            link.addEventListener('click', function () {
                nav.classList.remove('open');
            });
        });
    }
});

// ---------------------------------------------------------------------
// Канбан: перенос карточек мышью и пальцем + запасной выпадающий список
// ---------------------------------------------------------------------
document.addEventListener('DOMContentLoaded', function () {
    var board = document.getElementById('kanbanBoard');
    if (!board) { return; }

    var csrf = board.getAttribute('data-csrf') || '';

    function postStatus(taskId, newStatus) {
        var data = new FormData();
        data.append('task_id', taskId);
        data.append('new_status', newStatus);
        data.append('csrf_token', csrf);

        return fetch('task_status_update.php', { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Сервер вернул неожиданный ответ.' }; }); });
    }

    function applyMove(taskId, newStatus) {
        postStatus(taskId, newStatus).then(function (res) {
            if (res && res.ok) {
                window.location.reload();
            } else {
                alert((res && res.error) ? res.error : 'Не удалось изменить статус.');
                window.location.reload();
            }
        }).catch(function () {
            alert('Нет связи с сервером. Проверьте интернет и повторите.');
        });
    }

    // --- Запасной вариант: выбор статуса из списка ---
    board.querySelectorAll('.task-move-select').forEach(function (select) {
        select.addEventListener('change', function () {
            if (!select.value) { return; }
            applyMove(select.getAttribute('data-task-id'), select.value);
        });
        // клик по списку не должен открывать карточку
        select.addEventListener('click', function (ev) { ev.stopPropagation(); });
    });

    // --- Перетаскивание на pointer-событиях (работает и на тач-экранах) ---
    var dragState = null;
    var DRAG_THRESHOLD = 8;

    board.addEventListener('pointerdown', function (ev) {
        if (ev.button !== undefined && ev.button !== 0) { return; }
        if (ev.target.closest('select, option, button')) { return; }

        var card = ev.target.closest('.task-card');
        if (!card) { return; }

        dragState = {
            card: card,
            startX: ev.clientX,
            startY: ev.clientY,
            pointerId: ev.pointerId,
            active: false,
            ghost: null,
            fromStatus: card.closest('.kanban-col').getAttribute('data-status')
        };
    });

    // Слушаем движение на уровне окна: курсор при переносе уходит
    // за пределы доски, и события до неё уже не долетают.
    window.addEventListener('pointermove', function (ev) {
        if (!dragState || ev.pointerId !== dragState.pointerId) { return; }

        var dx = ev.clientX - dragState.startX;
        var dy = ev.clientY - dragState.startY;

        if (!dragState.active) {
            if (Math.sqrt(dx * dx + dy * dy) < DRAG_THRESHOLD) { return; }
            dragState.active = true;

            var rect = dragState.card.getBoundingClientRect();
            var ghost = dragState.card.cloneNode(true);
            ghost.classList.add('task-card-ghost');
            ghost.style.width = rect.width + 'px';
            document.body.appendChild(ghost);

            dragState.ghost = ghost;
            dragState.offsetX = dragState.startX - rect.left;
            dragState.offsetY = dragState.startY - rect.top;
            dragState.card.classList.add('task-card-dragging');

            try { dragState.card.setPointerCapture(ev.pointerId); } catch (e) {}
        }

        ev.preventDefault();
        dragState.ghost.style.left = (ev.clientX - dragState.offsetX) + 'px';
        dragState.ghost.style.top = (ev.clientY - dragState.offsetY) + 'px';

        board.querySelectorAll('.kanban-col-over').forEach(function (c) { c.classList.remove('kanban-col-over'); });
        var target = columnAt(ev.clientX, ev.clientY);
        if (target) { target.classList.add('kanban-col-over'); }
    }, true);

    // Если отпустили точно на колонке — берём её. Если промахнулись
    // (попали в зазор между колонками или ниже короткой колонки) —
    // ищем ближайшую по горизонтали.
    function resolveColumn(x, y) {
        var el = document.elementFromPoint(x, y);
        var direct = el ? el.closest('.kanban-col-droppable') : null;
        if (direct) { return direct; }

        var best = null;
        var bestDistance = Infinity;

        board.querySelectorAll('.kanban-col-droppable').forEach(function (col) {
            var r = col.getBoundingClientRect();
            var distance = 0;

            if (x < r.left) { distance = r.left - x; }
            else if (x > r.right) { distance = x - r.right; }

            // по вертикали допускаем промах, по горизонтали — не больше половины колонки
            if (distance > r.width / 2) { return; }

            if (distance < bestDistance) {
                bestDistance = distance;
                best = col;
            }
        });

        return best;
    }

    function columnAt(x, y) {
        if (dragState && dragState.ghost) { dragState.ghost.style.display = 'none'; }
        var col = resolveColumn(x, y);
        if (dragState && dragState.ghost) { dragState.ghost.style.display = ''; }
        return col;
    }

    function finishDrag(ev) {
        if (!dragState) { return; }

        var state = dragState;
        dragState = null;

        board.querySelectorAll('.kanban-col-over').forEach(function (c) { c.classList.remove('kanban-col-over'); });

        var movedFar = false;
        if (ev) {
            var ddx = ev.clientX - state.startX;
            var ddy = ev.clientY - state.startY;
            movedFar = Math.sqrt(ddx * ddx + ddy * ddy) >= DRAG_THRESHOLD;
        }

        if (!state.active && !movedFar) { return; }

        state.card.classList.remove('task-card-dragging');
        if (state.ghost && state.ghost.parentNode) { state.ghost.parentNode.removeChild(state.ghost); }

        // Подавляем клик, который браузер пошлёт после отпускания
        suppressClickOnce();

        var target = ev ? columnAtSimple(ev.clientX, ev.clientY) : null;
        if (!target) { return; }

        var newStatus = target.getAttribute('data-status');
        if (!newStatus || newStatus === state.fromStatus) { return; }

        applyMove(state.card.getAttribute('data-task-id'), newStatus);
    }

    function columnAtSimple(x, y) {
        return resolveColumn(x, y);
    }

    function suppressClickOnce() {
        var handler = function (ev) {
            ev.preventDefault();
            ev.stopPropagation();
            document.removeEventListener('click', handler, true);
        };
        document.addEventListener('click', handler, true);
        setTimeout(function () { document.removeEventListener('click', handler, true); }, 400);
    }

    // Завершение слушаем на уровне окна: при перетаскивании палец или курсор
    // легко уходит за пределы доски, и pointerup туда уже не долетает.
    window.addEventListener('pointerup', finishDrag, true);
    window.addEventListener('pointercancel', function () {
        if (dragState && dragState.ghost && dragState.ghost.parentNode) {
            dragState.ghost.parentNode.removeChild(dragState.ghost);
        }
        if (dragState && dragState.card) {
            dragState.card.classList.remove('task-card-dragging');
        }
        dragState = null;
    }, true);
});

// ---------------------------------------------------------------------
// Бригады (табель): перенос карточки слесаря к другому механику мышью
// или пальцем + запасной выпадающий список. Устроено по образцу канбана
// выше, но своей копией — досок тут может быть несколько (одна на
// объект) и действие другое, выносить общий код ради одного места
// не стоит.
// ---------------------------------------------------------------------
document.addEventListener('DOMContentLoaded', function () {
    var boards = document.querySelectorAll('.crew-board');
    if (!boards.length) { return; }

    function postSupervisor(board, fitterId, supervisorValue) {
        var data = new FormData();
        data.append('object_id', board.getAttribute('data-object-id'));
        data.append('fitter_id', fitterId);
        data.append('supervisor_id', supervisorValue === 'none' ? '' : supervisorValue);
        data.append('csrf_token', board.getAttribute('data-csrf') || '');

        return fetch('fitter_supervisor_update.php', { method: 'POST', body: data, credentials: 'same-origin' })
            .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Сервер вернул неожиданный ответ.' }; }); });
    }

    function applyMove(board, fitterId, supervisorValue) {
        postSupervisor(board, fitterId, supervisorValue).then(function (res) {
            if (res && res.ok) {
                window.location.reload();
            } else {
                alert((res && res.error) ? res.error : 'Не удалось сохранить.');
                window.location.reload();
            }
        }).catch(function () {
            alert('Нет связи с сервером. Проверьте интернет и повторите.');
        });
    }

    // --- Запасной вариант: выбор механика из списка ---
    boards.forEach(function (board) {
        board.querySelectorAll('.fitter-move-select').forEach(function (select) {
            select.addEventListener('change', function () {
                if (!select.value) { return; }
                applyMove(board, select.getAttribute('data-fitter-id'), select.value);
            });
            select.addEventListener('click', function (ev) { ev.stopPropagation(); });
        });
    });

    // --- Перетаскивание на pointer-событиях ---
    var crewDrag = null;
    var CREW_DRAG_THRESHOLD = 8;

    function crewColumnAt(board, x, y) {
        if (crewDrag && crewDrag.ghost) { crewDrag.ghost.style.display = 'none'; }
        var el = document.elementFromPoint(x, y);
        var direct = el ? el.closest('.kanban-col-droppable') : null;
        var result = direct && board.contains(direct) ? direct : null;

        if (!result) {
            var best = null;
            var bestDistance = Infinity;
            board.querySelectorAll('.kanban-col-droppable').forEach(function (col) {
                var r = col.getBoundingClientRect();
                var distance = 0;
                if (x < r.left) { distance = r.left - x; }
                else if (x > r.right) { distance = x - r.right; }
                if (distance > r.width / 2) { return; }
                if (distance < bestDistance) { bestDistance = distance; best = col; }
            });
            result = best;
        }

        if (crewDrag && crewDrag.ghost) { crewDrag.ghost.style.display = ''; }
        return result;
    }

    boards.forEach(function (board) {
        board.addEventListener('pointerdown', function (ev) {
            if (ev.button !== undefined && ev.button !== 0) { return; }
            if (ev.target.closest('select, option, button')) { return; }

            var card = ev.target.closest('.fitter-card');
            if (!card) { return; }

            crewDrag = {
                board: board,
                card: card,
                startX: ev.clientX,
                startY: ev.clientY,
                pointerId: ev.pointerId,
                active: false,
                ghost: null
            };
        });
    });

    window.addEventListener('pointermove', function (ev) {
        if (!crewDrag || ev.pointerId !== crewDrag.pointerId) { return; }

        var dx = ev.clientX - crewDrag.startX;
        var dy = ev.clientY - crewDrag.startY;

        if (!crewDrag.active) {
            if (Math.sqrt(dx * dx + dy * dy) < CREW_DRAG_THRESHOLD) { return; }
            crewDrag.active = true;

            var rect = crewDrag.card.getBoundingClientRect();
            var ghost = crewDrag.card.cloneNode(true);
            ghost.classList.add('task-card-ghost');
            ghost.style.width = rect.width + 'px';
            document.body.appendChild(ghost);

            crewDrag.ghost = ghost;
            crewDrag.offsetX = crewDrag.startX - rect.left;
            crewDrag.offsetY = crewDrag.startY - rect.top;
            crewDrag.card.classList.add('task-card-dragging');

            try { crewDrag.card.setPointerCapture(ev.pointerId); } catch (e) {}
        }

        ev.preventDefault();
        crewDrag.ghost.style.left = (ev.clientX - crewDrag.offsetX) + 'px';
        crewDrag.ghost.style.top = (ev.clientY - crewDrag.offsetY) + 'px';

        crewDrag.board.querySelectorAll('.kanban-col-over').forEach(function (c) { c.classList.remove('kanban-col-over'); });
        var target = crewColumnAt(crewDrag.board, ev.clientX, ev.clientY);
        if (target) { target.classList.add('kanban-col-over'); }
    }, true);

    function finishCrewDrag(ev) {
        if (!crewDrag) { return; }

        var state = crewDrag;
        crewDrag = null;

        state.board.querySelectorAll('.kanban-col-over').forEach(function (c) { c.classList.remove('kanban-col-over'); });

        var movedFar = false;
        if (ev) {
            var ddx = ev.clientX - state.startX;
            var ddy = ev.clientY - state.startY;
            movedFar = Math.sqrt(ddx * ddx + ddy * ddy) >= CREW_DRAG_THRESHOLD;
        }

        if (!state.active && !movedFar) { return; }

        state.card.classList.remove('task-card-dragging');
        if (state.ghost && state.ghost.parentNode) { state.ghost.parentNode.removeChild(state.ghost); }

        var target = ev ? crewColumnAt(state.board, ev.clientX, ev.clientY) : null;
        if (!target) { return; }

        var newSupervisor = target.getAttribute('data-supervisor-id');
        var fromSupervisor = state.card.closest('.kanban-col').getAttribute('data-supervisor-id');
        if (!newSupervisor || newSupervisor === fromSupervisor) { return; }

        applyMove(state.board, state.card.getAttribute('data-fitter-id'), newSupervisor);
    }

    window.addEventListener('pointerup', finishCrewDrag, true);
    window.addEventListener('pointercancel', function () {
        if (crewDrag && crewDrag.ghost && crewDrag.ghost.parentNode) {
            crewDrag.ghost.parentNode.removeChild(crewDrag.ghost);
        }
        if (crewDrag && crewDrag.card) {
            crewDrag.card.classList.remove('task-card-dragging');
        }
        crewDrag = null;
    }, true);
});
