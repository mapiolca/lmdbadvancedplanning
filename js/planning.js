(() => {
    'use strict';

    function activate() {
        const board = document.querySelector('#lmdb-planning');
        if (!board) return;

        const from = document.querySelector('#lmdb-from');
        const grid = document.querySelector('#lmdb-grid');
        const viewport = board.querySelector('.lmdb-scroll');
        const status = document.querySelector('#lmdb-status');
        const online = document.querySelector('#lmdb-online');
        const save = document.querySelector('#lmdb-save');
        const discard = document.querySelector('#lmdb-discard');
        const conflict = document.querySelector('#lmdb-conflict');
        const conflictMessage = document.querySelector('#lmdb-conflict-message');
        const reload = document.querySelector('#lmdb-reload');
        const dateFormat = new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', day: 'numeric', weekday: 'short' });
        const monthFormat = new Intl.DateTimeFormat('fr-FR', { timeZone: 'UTC', month: 'long', year: 'numeric' });
        const numberFormat = new Intl.NumberFormat('fr-FR', { maximumFractionDigits: 2 });
        const client = Array.from(crypto.getRandomValues(new Uint8Array(16)), value => value.toString(16).padStart(2, '0')).join('');
        const drafts = new Map();
        const conflicts = new Set();
        const invalid = new Set();
        let tasks = [];
        let members = [];
        let token = '';
        let busy = false;
        let syncing = false;
        let focusedTask = 0;
        let network = Promise.resolve();
        let presenceTimer;
        let paintedFrom;
        let hasSnapshot = false;

        function el(tag, text, classes) {
            const node = document.createElement(tag);
            if (text !== undefined) node.textContent = text;
            if (classes) node.className = classes;
            return node;
        }

        function dayAt(date, count) {
            const shifted = new Date(date + 'T00:00:00Z');
            shifted.setUTCDate(shifted.getUTCDate() + count);
            return shifted.toISOString().slice(0, 10);
        }

        function weekStart(date) {
            const weekday = new Date(date + 'T00:00:00Z').getUTCDay();
            return dayAt(date, -((weekday + 6) % 7));
        }

        function dates() {
            return Array.from({ length: 28 }, (_, i) => dayAt(from.value, i));
        }

        function fitGrid() {
            const pageTop = viewport.getBoundingClientRect().top + window.scrollY;
            const height = Math.max(220, Math.floor(window.innerHeight - pageTop - 18));
            viewport.style.setProperty('--lmdb-grid-height', height + 'px');
        }

        function weekend(date) {
            const weekday = new Date(date + 'T00:00:00Z').getUTCDay();
            return weekday === 0 || weekday === 6;
        }

        function draftFields(task) {
            return drafts.get(task.id) || {
                id: task.id, version: task.version, start: task.start, end: task.end,
                required: task.required, days: {},
            };
        }

        function planned(task, date) {
            const draft = draftFields(task);
            const override = Object.hasOwn(draft.days, date) ? draft.days[date] : task.days[date];
            if (override !== null && override !== undefined) return { value: override, manual: true };
            const start = draft.start || draft.end;
            const end = draft.end || draft.start;
            return { value: start && date >= start && date <= end && !weekend(date) ? draft.required : null, manual: false };
        }

        function showState(message) {
            if (message !== undefined) status.textContent = message;
            else if (drafts.size) status.textContent = drafts.size + (drafts.size === 1 ? ' tâche modifiée' : ' tâches modifiées');
            else if (hasSnapshot) status.textContent = '';
            const badDates = Array.from(drafts.values()).some(task => task.start && task.end && task.start > task.end);
            if (badDates) status.textContent = 'La date de fin doit être égale ou postérieure à la date de début.';
            else if (invalid.size) status.textContent = 'Les effectifs doivent être des nombres entiers positifs ou nuls.';
            save.disabled = busy || !drafts.size || !!conflicts.size || !!invalid.size || badDates;
            discard.disabled = busy || (!drafts.size && !invalid.size);
            reload.disabled = busy;
            conflict.hidden = !conflicts.size;
            const names = Array.from(conflicts, id => tasks.find(task => task.id === id)?.ref || 'tâche ' + id);
            conflictMessage.textContent = names.length
                ? 'Modifications concurrentes sur ' + names.join(', ') + '. Le rechargement annule vos modifications sur ces tâches.'
                : '';
        }

        function edit(task, prop, value, day) {
            const draft = draftFields(task);
            if (day) {
                const original = task.days[day] ?? null;
                if (value === original) delete draft.days[day];
                else draft.days[day] = value;
            } else {
                draft[prop] = value;
            }
            if (!conflicts.has(task.id) && draft.start === task.start && draft.end === task.end &&
                draft.required === task.required && !Object.keys(draft.days).length) {
                drafts.delete(task.id);
            } else {
                drafts.set(task.id, draft);
            }
            updateCells();
            showState();
            schedulePresence();
        }

        function inputFor(task, prop, label, date) {
            const input = el('input');
            const field = draftFields(task);
            const number = prop === 'required' || prop === 'day';
            const invalidKey = task.id + ':' + (date || prop);
            input.dataset.task = task.id;
            input.type = number ? 'number' : 'date';
            input.setAttribute('aria-label', label);
            if (number) {
                input.min = '0';
                input.max = '2147483647';
                input.step = '1';
            }
            if (date) {
                input.dataset.day = date;
                input.value = Object.hasOwn(field.days, date) ? field.days[date] ?? '' : task.days[date] ?? '';
            } else {
                input.value = field[prop] ?? '';
            }
            input.addEventListener('input', () => {
                const value = input.value === '' ? null : number ? input.valueAsNumber : input.value;
                if (!input.validity.valid || (number && value !== null && !Number.isInteger(value))) {
                    input.setAttribute('aria-invalid', 'true');
                    invalid.add(invalidKey);
                    showState();
                    return;
                }
                input.removeAttribute('aria-invalid');
                invalid.delete(invalidKey);
                edit(task, prop, value, date);
            });
            return input;
        }

        function cell(tag, text, colSpan, classes) {
            const node = el(tag, text, classes);
            if (colSpan) node.colSpan = colSpan;
            if (tag === 'th') node.scope = 'col';
            return node;
        }

        function header(days) {
            const head = el('thead');
            const months = el('tr', undefined, 'lmdb-heading');
            months.append(cell('th', 'Chantier / tâche', 0, 'lmdb-fixed'));
            months.append(cell('th', '', 0, 'lmdb-state'));
            for (let i = 0; i < days.length;) {
                const month = days[i].slice(0, 7);
                let end = i + 1;
                while (end < days.length && days[end].startsWith(month)) end++;
                const label = cell('th', monthFormat.format(new Date(days[i])), end - i);
                label.scope = 'colgroup';
                months.append(label);
                i = end;
            }
            const weekdays = el('tr', undefined, 'lmdb-heading');
            const fields = cell('th', undefined, 0, 'lmdb-fixed');
            const fieldLabels = el('span', undefined, 'lmdb-fields');
            fieldLabels.append(...['Début', 'Fin', 'Requis'].map(label => el('span', label)));
            fields.append(fieldLabels);
            weekdays.append(fields);
            weekdays.append(cell('th', 'Mesure', 0, 'lmdb-state'));
            days.forEach(date => {
                const classes = [weekend(date) ? 'lmdb-weekend' : '', date === board.dataset.today ? 'lmdb-today' : ''];
                const column = cell('th', dateFormat.format(new Date(date)), 0, classes.join(' '));
                column.title = date;
                weekdays.append(column);
            });
            head.append(months, weekdays);
            for (const [type, title] of [['planned', 'Effectif prévu · pers.'], ['actual', 'Temps réalisé · h']]) {
                const row = el('tr', undefined, 'lmdb-totals');
                row.append(cell('th', title, 0, 'lmdb-fixed'));
                row.append(cell('td', '', 0, 'lmdb-state'));
                days.forEach(date => {
                    const total = cell('td', '—', 0, weekend(date) ? 'lmdb-weekend' : '');
                    total.dataset.total = type;
                    total.dataset.date = date;
                    row.append(total);
                });
                head.append(row);
            }
            return head;
        }

        function replaceContent(container, ...children) {
            // Let jQuery UI dispose of open tooltips before removing their anchors.
            if (typeof jQuery !== 'undefined') jQuery(container).empty();
            container.replaceChildren(...children);
            if (typeof initAjaxTooltips === 'function' && container.querySelector('.classforajaxtooltip')) {
                initAjaxTooltips(container, board.dataset.root);
            }
        }

        function planningLink(html, label, fallback) {
            const template = document.createElement('template');
            template.innerHTML = html || '';
            const link = template.content.querySelector('a');
            if (!link) return el('span', fallback);
            if (label) link.append(label);
            if (!link.classList.contains('classforajaxtooltip')) link.title = fallback;
            return link;
        }

        function taskRows(task, days) {
            const plan = el('tr', undefined, 'lmdb-plan');
            const actual = el('tr', undefined, 'lmdb-actual');
            plan.dataset.row = task.id;
            const title = cell('th', undefined, 0, 'lmdb-fixed lmdb-task');
            title.scope = 'row';
            title.rowSpan = 2;
            const summary = el('div', undefined, 'lmdb-task-line');
            const label = task.label?.trim() || task.ref;
            const link = planningLink(task.taskHtml, label, label);
            if (task.label?.trim() && !link.classList.contains('classforajaxtooltip')) link.title = task.ref + ' · ' + label;
            summary.append(link, el('span', '', 'lmdb-editors'));
            const datesAndStaff = el('div', undefined, 'lmdb-fields');
            for (const [prop, label] of [['start', 'Début'], ['end', 'Fin'], ['required', 'Requis']]) {
                const field = el('div', undefined, 'lmdb-field');
                field.title = label;
                const value = typeof task[prop] === 'string' ? task[prop].slice(8) + '/' + task[prop].slice(5, 7) + '/' + task[prop].slice(0, 4) : task[prop];
                field.append(task.editable ? inputFor(task, prop, label + ' · ' + task.ref) : el('span', value ?? '—'));
                datesAndStaff.append(field);
            }
            title.append(summary, datesAndStaff);
            plan.append(title);
            const forecastLabel = cell('th', 'Prévu', 0, 'lmdb-state');
            const actualLabel = cell('th', 'Réalisé', 0, 'lmdb-state');
            forecastLabel.scope = 'row';
            actualLabel.scope = 'row';
            plan.append(forecastLabel);
            actual.append(actualLabel);
            for (const date of days) {
                const classes = weekend(date) ? 'lmdb-weekend' : '';
                const forecast = cell('td', undefined, 0, classes);
                forecast.dataset.plan = date;
                forecast.append(task.editable ? inputFor(task, 'day', task.ref + ' · Prévu le ' + date, date) : el('span'));
                const spent = cell('td', task.actual[date] === undefined ? '—' : numberFormat.format(task.actual[date]), 0, classes);
                spent.setAttribute('aria-label', task.ref + ' · Réalisé le ' + date + ' · ' + spent.textContent + ' h');
                if (task.agency) {
                    spent.dataset.task = task.id;
                    spent.dataset.workday = date;
                    spent.title = board.dataset.agency;
                    spent.tabIndex = 0;
                    spent.setAttribute('role', 'button');
                    spent.setAttribute('aria-label', task.label + ' · ' + new Date(date + 'T12:00:00').toLocaleDateString(document.documentElement.lang.replace('_','-') || undefined) + ' · ' + board.dataset.agency);
                }
                plan.append(forecast);
                actual.append(spent);
            }
            return [plan, actual];
        }

        const dialog = board.querySelector('#lmdb-agency');
        const hours = dialog.querySelector('#lmdb-hours');
        const minutes = dialog.querySelector('#lmdb-minutes');
        const notice = dialog.querySelector('#lmdb-agency-message');
        const saveHours = dialog.querySelector('.button-save');
        let opened = null;
        let writing = false;
        const duration = seconds => Math.floor(seconds / 3600) + ' h ' +
            String(Math.floor(seconds / 60) % 60).padStart(2, '0') +
            (seconds % 60 ? ' min ' + seconds % 60 + ' s' : '');

        function updateTime() {
            if (!opened?.state || writing) return;
            const valid = hours.validity.valid && minutes.validity.valid;
            const value = hours.valueAsNumber * 60 + minutes.valueAsNumber;
            saveHours.disabled = !valid || value * 60 === opened.state.agency;
            notice.textContent = !value && valid && opened.state.agency ? board.dataset.clear : '';
            dialog.querySelector('#lmdb-worked').textContent = valid ? duration(opened.state.employees + value * 60) : '—';
        }

        async function openTime(target) {
            if (dialog.open || busy || invalid.size) return;
            const current = { task: target.dataset.task, workday: target.dataset.workday };
            opened = current;
            dialog.querySelector('#lmdb-agency-task').textContent = target.getAttribute('aria-label');
            hours.value = minutes.value = '';
            hours.disabled = minutes.disabled = saveHours.disabled = true;
            dialog.querySelector('#lmdb-employees').textContent = dialog.querySelector('#lmdb-worked').textContent = '—';
            notice.textContent = '…';
            dialog.showModal();
            try {
                const state = await queued(() => request('agencyread', current));
                if (opened !== current) return;
                current.state = state;
                dialog.querySelector('#lmdb-employees').textContent = duration(state.employees);
                hours.disabled = minutes.disabled = false;
                hours.value = Math.floor(state.agency / 3600);
                minutes.value = Math.floor(state.agency / 60) % 60;
                updateTime();
                hours.focus();
                hours.select();
            } catch (error) {
                if (opened === current) notice.textContent = error.message;
            }
        }

        grid.addEventListener('click', event => {
            const target = event.target.closest('[data-workday]');
            if (target) void openTime(target);
        });
        grid.addEventListener('keydown', event => {
            if (event.target.dataset.workday && ['Enter', ' '].includes(event.key)) {
                event.preventDefault();
                void openTime(event.target);
            }
        });
        dialog.addEventListener('input', updateTime);
        dialog.addEventListener('close', () => { opened = null; });
        dialog.addEventListener('cancel', event => { if (writing) event.preventDefault(); });
        dialog.querySelector('.button-cancel').onclick = () => { if (!writing) dialog.close(); };
        dialog.querySelector('form').onsubmit = async event => {
            event.preventDefault();
            if (writing || saveHours.disabled || !opened?.state) return;
            const params = {task: opened.task, workday: opened.workday, revision: opened.state.revision,
                minutes: hours.valueAsNumber * 60 + minutes.valueAsNumber};
            writing = true;
            saveHours.disabled = hours.disabled = minutes.disabled = true;
            try {
                await queued(() => request('agencywrite', params));
                dialog.close();
                await sync(true);
            } catch (error) {
                notice.textContent = error.message;
                hours.disabled = minutes.disabled = false;
            } finally {
                writing = false;
            }
        };

        const folded = new Set();
        const groups = new Map();
        function fold(id, hide) {
            const group = groups.get(id);
            if (hide) folded.add(id);
            else folded.delete(id);
            group.toggle.setAttribute('aria-expanded', String(!hide));
            group.icon.className = 'fas fa-chevron-' + (hide ? 'right' : 'down');
            for (const row of group.rows) row.hidden = hide;
        }
        for (const name of ['expand', 'collapse']) {
            board.querySelector('#lmdb-' + name).addEventListener('click', event => {
                event.preventDefault();
                for (const id of groups.keys()) fold(id, name === 'collapse');
                fitGrid();
            });
        }

        const weather = JSON.parse(board.dataset.weather || 'null');
        const icons = ['', 'thermometer-half', 'sun', 'cloud-sun', 'cloud', 'smog', 'cloud-rain', 'snowflake', 'bolt'];
        const forecasts = new Map(), waiting = new Map(), visibleProjects = new Map();
        const paintedWeather = new WeakMap();
        // One Ajax response per batch includes the tooltip details. Hover never contacts the provider.
        function forecastTip(date, day, source) {
            const tip = el('div');
            const localDate = new Date(date+'T12:00:00').toLocaleDateString(document.documentElement.lang.replace('_','-') || undefined);
            tip.append(el('strong',localDate+' · '+weather[day.kind]),el('div',weather[13],'opacitymedium'));
            const table = el('table',undefined,'nobordernopadding centpercent small');
            const header = el('tr',undefined,'liste_titre');
            for (const title of ['', '°C', weather[6]+' (mm)',weather[9]+' (km/h)',weather[10]+' (km/h)']) {
                header.append(el('th',title,'right'));
            }
            table.append(header);
            for (const [hour,...values] of day.slots || []) {
                const tr = el('tr',undefined,'oddeven');
                tr.append(el('td',hour));
                for (const value of values) tr.append(el('td',value==null?'—':numberFormat.format(value),'right'));
                table.append(tr);
            }
            tip.append(table,el('small',source+' · CC BY 4.0','opacitymedium'));
            return tip.innerHTML;
        }
        let fetching = false;
        function paintWeather(row, data) {
            if (paintedWeather.get(row) === data) return;
            paintedWeather.set(row,data);
            for (const cell of row.querySelectorAll('[data-forecast]')) {
                const date = cell.dataset.forecast;
                const day = data.days?.[date];
                if (window.jQuery) window.jQuery(cell).empty();
                else cell.replaceChildren();
                cell.removeAttribute('title');
                if (!day) {
                    cell.title = data.reason === 'noLocation' ? weather[11] : weather[12];
                    continue;
                }
                const icon = el('span', undefined, 'fas fa-' + icons[day.kind]);
                icon.setAttribute('aria-hidden','true');
                const anchor = el('span',undefined,'nowrap cursorhelp');
                anchor.tabIndex = 0;
                anchor.append(icon);
                cell.append(anchor);
                const temps = day.temperatureC || [];
                const text = [date, weather[13], weather[day.kind]];
                if (temps.length) {
                    anchor.append(' ' + Math.round(Math.max(...temps)) + '°');
                    text.push(numberFormat.format(Math.min(...temps))+' – '+numberFormat.format(Math.max(...temps))+' °C');
                }
                if (day.precipitationMm) text.push(weather[6]+' '+numberFormat.format(day.precipitationMm.reduce((a,b)=>a+b,0))+' mm');
                for (const [k,i] of [['windKmh',9],['gustKmh',10]]) {
                    if (day[k]) text.push(weather[i]+' '+numberFormat.format(Math.max(...day[k]))+' km/h');
                }
                anchor.title = [...text, data.source, 'CC BY 4.0'].join(' · ');
                anchor.setAttribute('aria-label',anchor.title);
                if (typeof initTooltips === 'function') {
                    anchor.classList.add('classfortooltip');
                    anchor.title = forecastTip(date,day,data.source);
                    initTooltips(anchor);
                } else if (window.jQuery?.fn.tooltip) {
                    window.jQuery(anchor).tooltip({tooltipClass:'mytooltip',content:()=>forecastTip(date,day,data.source)});
                }
            }
        }
        async function loadWeather() {
            if (fetching || !waiting.size || busy || dialog.open || document.hidden) return;
            const batch = [...waiting.entries()].filter(([,row])=>row.isConnected).slice(0,3);
            if (!batch.length) return;
            fetching = true;
            try {
                const ids = batch.map(([,row])=>Number(row.dataset.weatherTask));
                const data = await queued(()=>request('weather',{tasks:JSON.stringify(ids)}));
                for (const [id] of batch) {
                    const value = data.weather?.[id] || {};
                    forecasts.set(id,{value,until:Date.now()+1800000});
                    const row = waiting.get(id);
                    if (row?.isConnected) paintWeather(row,value);
                }
            } catch {
                for (const [id] of batch) forecasts.set(id,{value:{},until:Date.now()+60000});
            } finally {
                for (const [id] of batch) waiting.delete(id);
                fetching = false;
                if (waiting.size) setTimeout(loadWeather,300);
            }
        }
        const observer = weather && window.IntersectionObserver ? new IntersectionObserver(entries=>{
            for (const entry of entries) {
                const row = entry.target, id = row.dataset.project;
                if (!row.isConnected) continue;
                if (!entry.isIntersecting) { waiting.delete(id); visibleProjects.delete(id); continue; }
                visibleProjects.set(id,row);
                const cached = forecasts.get(id);
                if (cached?.until > Date.now()) paintWeather(row,cached.value);
                else waiting.set(id,row);
            }
            void loadWeather();
        },{root:viewport}) : null;

        function render() {
            observer?.disconnect();
            waiting.clear();
            visibleProjects.clear();
            groups.clear();
            const days = dates();
            const body = el('tbody');
            let project = null;
            for (const task of tasks) {
                if (task.project !== project) {
                    const row = el('tr', undefined, 'lmdb-project');
                    const title = cell('th', undefined, 0, 'lmdb-fixed');
                    title.scope = 'row';
                    const toggle = el('button', undefined, 'lmdb-fold');
                    toggle.type = 'button';
                    toggle.setAttribute('aria-label', task.projectLabel);
                    const icon = el('span');
                    icon.setAttribute('aria-hidden', 'true');
                    toggle.append(icon);
                    title.append(toggle);
                    groups.set(task.project, {toggle, icon, rows: []});
                    toggle.onclick = () => {
                        fold(task.project, !folded.has(task.project));
                        fitGrid();
                    };
                    title.append(planningLink(task.projectHtml, task.projectTitle ? ' · ' + task.projectTitle : '', task.projectLabel));
                    row.append(title, cell('td', '', 0, 'lmdb-state'));
                    const today = board.dataset.today;
                    if (observer && days.some(d=>d>=today && d<dayAt(today,7))) {
                        row.dataset.project = task.project;
                        row.dataset.weatherTask = task.id;
                        for (const date of days) {
                            const forecast = cell('td','',0,'center nowrap');
                            if (date>=today && date<dayAt(today,7)) forecast.dataset.forecast=date;
                            row.append(forecast);
                        }
                        const cached = forecasts.get(row.dataset.project);
                        if (cached?.until > Date.now()) paintWeather(row,cached.value);
                        observer.observe(row);
                    } else row.append(cell('td','',days.length));
                    body.append(row);
                    project = task.project;
                }
                const rows = taskRows(task, days);
                groups.get(project).rows.push(...rows);
                body.append(...rows);
            }
            for (const id of groups.keys()) fold(id, folded.has(id));
            if (!tasks.length) {
                const row = el('tr');
                row.append(cell('td', 'Aucune tâche sur ce planning.', days.length + 2));
                body.append(row);
            }
            replaceContent(grid, header(days), body);
            paintedFrom = from.value;
            updateCells();
            showPresence();
            fitGrid();
        }

        function updateCells() {
            const totals = { planned: {}, actual: {} };
            const byId = new Map(tasks.map(task => [task.id, task]));
            for (const row of grid.querySelectorAll('[data-row]')) {
                const id = Number(row.dataset.row);
                const task = byId.get(id);
                if (!task) continue;
                row.classList.toggle('lmdb-row-conflict', conflicts.has(id));
                row.classList.toggle('lmdb-draft', drafts.has(id));
                for (const td of row.querySelectorAll('[data-plan]')) {
                    const date = td.dataset.plan;
                    const { value, manual } = planned(task, date);
                    const control = td.firstElementChild;
                    td.classList.toggle('lmdb-planned', value !== null && value > 0);
                    td.classList.toggle('lmdb-override', manual);
                    if (control.tagName === 'INPUT') control.placeholder = value === null ? '—' : String(value);
                    else control.textContent = value === null ? '—' : numberFormat.format(value);
                    if (value !== null) totals.planned[date] = (totals.planned[date] ?? 0) + value;
                    if (task.actual[date] !== undefined) totals.actual[date] = (totals.actual[date] ?? 0) + task.actual[date];
                }
            }
            for (const td of grid.querySelectorAll('[data-total]')) {
                const value = totals[td.dataset.total][td.dataset.date];
                td.textContent = value === undefined ? '—' : numberFormat.format(value);
            }
        }

        function showPresence() {
            const presence = online.cloneNode(false);
            if (!members.length) presence.append('Aucune présence signalée');
            members.forEach((person, index) => {
                if (index) presence.append(' · ');
                const member = document.createElement('span');
                // Only Dolibarr's server-rendered User::getNomUrl markup is HTML.
                if (person.userHtml) member.innerHTML = person.userHtml;
                else member.textContent = person.name;
                if (person.you) member.append(' (vous)');
                presence.append(member);
            });
            // Keep keyboard focus on profile links across unchanged polls.
            if (!online.isEqualNode(presence)) {
                replaceContent(online, ...presence.childNodes);
            }
            for (const row of grid.querySelectorAll('[data-row]')) {
                const names = members.filter(person => !person.you && person.editing.includes(Number(row.dataset.row)))
                    .map(person => person.name);
                const note = row.querySelector('.lmdb-editors');
                note.textContent = names.join(', ');
                note.title = names.length ? 'En cours d’édition par ' + note.textContent : '';
                note.setAttribute('aria-label', note.title);
            }
        }

        async function request(op, params = {}) {
            const url = new URL(board.dataset.api, window.location.href);
            url.searchParams.set('from', from.value);
            const options = { cache: 'no-store', signal: AbortSignal.timeout(12000) };
            if (op) {
                options.method = 'POST';
                options.body = new URLSearchParams({ op, token, ...params });
            }
            const response = await fetch(url, options);
            const data = await response.json().catch(() => ({}));
            if (data.token) {
                token = data.token;
                const provisionToken = board.querySelector('#lmdb-provision input[name=token]');
                if (provisionToken) provisionToken.value = token;
            }
            if (!response.ok || !response.headers.get('Content-Type')?.includes('application/json')) {
                const error = new Error(data.error || 'Connexion au planning indisponible. Réessayez.');
                error.conflicts = data.conflicts;
                throw error;
            }
            return data;
        }

        function queued(work) {
            const result = network.then(work);
            network = result.catch(() => {});
            return result;
        }

        function receive(data, period, force = false) {
            members = data.presence;
            if (period !== from.value) return;
            const first = !hasSnapshot;
            hasSnapshot = true;
            const latest = new Map(data.tasks.map(task => [task.id, task.version]));
            for (const [id, draft] of drafts) {
                if (latest.get(id) !== draft.version) conflicts.add(id);
            }
            // Presence changes alone must not replace the grid or close a weather tooltip.
            const unchanged = !force && paintedFrom === period && JSON.stringify(tasks) === JSON.stringify(data.tasks);
            if (unchanged) {
                showPresence();
                for (const [id,row] of visibleProjects) {
                    if (!(forecasts.get(id)?.until > Date.now())) waiting.set(id,row);
                }
                void loadWeather();
            } else if (force || (!document.activeElement?.dataset.workday && (document.activeElement?.tagName !== 'INPUT' || !grid.contains(document.activeElement))) && !invalid.size) {
                tasks = data.tasks;
                render();
            } else {
                showPresence();
                updateCells();
            }
            showState(first || drafts.size || status.textContent === 'Chargement de la période…' ? undefined : status.textContent);
        }

        async function sync(force = false) {
            if (syncing || busy || dialog.open) return;
            syncing = true;
            const period = from.value;
            try {
                const data = await queued(async () => {
                    if (!token) await request();
                    const editing = Array.from(new Set([...drafts.keys(), ...(focusedTask ? [focusedTask] : [])]));
                    return request('presence', { client, editing: JSON.stringify(editing) });
                });
                receive(data, period, force);
            } catch (error) {
                token = '';
                replaceContent(online, 'Présence momentanément indisponible');
                if (!hasSnapshot || force) showState(error.message);
            } finally {
                syncing = false;
                if (period !== from.value) void sync(true);
            }
        }

        function schedulePresence() {
            window.clearTimeout(presenceTimer);
            presenceTimer = window.setTimeout(sync, 450);
        }

        function selectPeriod(value) {
            if (!value || invalid.size || value < from.min || value > from.max) {
                from.value = paintedFrom || weekStart(board.dataset.today);
                return;
            }
            from.value = value;
            if (paintedFrom !== value) {
                replaceContent(grid);
                status.textContent = 'Chargement de la période…';
            }
            void sync(true);
        }

        save.addEventListener('click', async () => {
            if (save.disabled) return;
            busy = true;
            grid.inert = true;
            showState('Enregistrement…');
            try {
                const period = from.value;
                await queued(async () => {
                    await request();
                    const data = await request('save', { changes: JSON.stringify(Array.from(drafts.values())) });
                    if (!data.saved) throw new Error('L’enregistrement n’a pas été confirmé.');
                });
                drafts.clear();
                conflicts.clear();
                try {
                    const data = await queued(() => request());
                    receive(data, period, true);
                    showState('Planning enregistré.');
                } catch {
                    replaceContent(grid);
                    showState('Planning enregistré. Reconnexion à la grille en cours.');
                }
            } catch (error) {
                (error.conflicts || []).forEach(id => conflicts.add(id));
                updateCells();
                showState(error.message);
            } finally {
                grid.inert = false;
                busy = false;
                showState(status.textContent);
                schedulePresence();
            }
        });

        discard.addEventListener('click', () => {
            drafts.clear();
            conflicts.clear();
            invalid.clear();
            render();
            showState();
            void sync(true);
        });
        reload.addEventListener('click', async () => {
            if (busy) return;
            busy = true;
            const period = from.value;
            showState();
            try {
                const data = await queued(() => request());
                for (const id of conflicts) {
                    drafts.delete(id);
                    for (const key of invalid) {
                        if (key.startsWith(id + ':')) invalid.delete(key);
                    }
                }
                conflicts.clear();
                receive(data, period, true);
                showState('Tâches rechargées.');
            } catch (error) {
                showState(error.message);
            } finally {
                busy = false;
                showState(status.textContent);
                schedulePresence();
            }
        });
        grid.addEventListener('focusin', event => {
            focusedTask = Number(event.target.dataset.task || 0);
            schedulePresence();
        });
        grid.addEventListener('focusout', event => {
            focusedTask = Number(event.relatedTarget?.dataset.task || 0);
            schedulePresence();
        });
        from.addEventListener('change', () => {
            if (busy || invalid.size || !from.validity.valid) from.value = paintedFrom || weekStart(board.dataset.today);
            else selectPeriod(from.value);
        });
        board.querySelectorAll('[data-shift]').forEach(button => button.addEventListener('click', () => {
            if (!busy) selectPeriod(dayAt(from.value, Number(button.dataset.shift)));
        }));
        document.querySelector('#lmdb-today').addEventListener('click', () => {
            if (!busy) selectPeriod(weekStart(board.dataset.today));
        });
        const fullscreen = board.querySelector('#lmdb-fullscreen');
        const enterLabel = fullscreen?.title;
        function updateFullscreen() {
            const expanded = document.fullscreenElement === board || board.classList.contains('lmdb-expanded');
            fullscreen.title = expanded ? fullscreen.dataset.exit : enterLabel;
            fullscreen.setAttribute('aria-label', fullscreen.title);
            const icon = fullscreen.querySelector('.fas');
            icon.classList.toggle('fa-expand', !expanded);
            icon.classList.toggle('fa-compress', expanded);
            requestAnimationFrame(fitGrid);
        }

        function toggleWindowMode() {
            const expanded = board.classList.toggle('lmdb-expanded');
            document.documentElement.classList.toggle('lmdb-lock-scroll', expanded);
            updateFullscreen();
        }

        fullscreen?.addEventListener('click', async () => {
            if (document.fullscreenElement === board) {
                await document.exitFullscreen();
            } else if (board.classList.contains('lmdb-expanded') || !document.fullscreenEnabled) {
                toggleWindowMode();
            } else {
                try {
                    await board.requestFullscreen();
                } catch {
                    // Embedded browsers may deny native fullscreen.
                    toggleWindowMode();
                }
            }
        });
        if (fullscreen) document.addEventListener('fullscreenchange', updateFullscreen);
        document.addEventListener('keydown', event => {
            if (dialog.open || event.key !== 'Escape' || event.defaultPrevented) return;
            if (board.classList.contains('lmdb-expanded')) toggleWindowMode();
            else if (document.fullscreenElement === board) void document.exitFullscreen();
        });
        window.addEventListener('beforeunload', event => {
            if (drafts.size || invalid.size) event.preventDefault();
        });
        from.value = weekStart(board.dataset.today);
        from.min = '1000-01-01';
        from.max = '9999-12-04';
        window.addEventListener('resize', fitGrid);
        new ResizeObserver(fitGrid).observe(board);
        void sync(true);
        window.setInterval(sync, 12000);
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', activate, { once: true });
    else activate();
})();
