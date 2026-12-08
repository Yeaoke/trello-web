const root = document.querySelector('#app');
const dialog = document.querySelector('#dialog');
const status = document.querySelector('#status');
const labels = { design: 'Дизайн', product: 'Продукт', engineering: 'Разработка', research: 'Исследование', operations: 'Процессы' };
const priorities = ['Без приоритета', 'Низкий', 'Средний', 'Высокий'];
const themes = { violet: 'Лаванда', ocean: 'Океан', moss: 'Шалфей', coral: 'Коралл' };
const roles = { owner: 'Владелец', editor: 'Редактор', viewer: 'Наблюдатель' };
const actions = {
    board_created: 'Создана доска', board_updated: 'Обновлена доска',
    column_created: 'Создана колонка', column_update: 'Переименована колонка', column_move: 'Перемещена колонка',
    column_delete: 'Удалена колонка', card_created: 'Создана карточка', card_update: 'Изменена карточка',
    card_move: 'Перемещена карточка', card_archived: 'Карточка в архиве', card_restored: 'Карточка восстановлена',
    card_delete: 'Удалена карточка', member_saved: 'Обновлён доступ', member_removed: 'Отозван доступ',
    comment: 'Добавлен комментарий', check_create: 'Добавлен пункт', check_toggle: 'Изменён пункт', check_delete: 'Удалён пункт',
};
const state = {
    csrf: '', user: null, boards: [], detail: null, query: '', label: '', mine: false,
    register: false, dragging: null, route: 0, pending: false, openCard: null,
};
const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => ({
    '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
}[c]));
const same = (a, b) => Number(a) === Number(b);
const initial = (name) => esc(String(name ?? '?').trim().slice(0, 2).toUpperCase());
const boardId = () => state.detail?.board.board_id;
const canEdit = () => Boolean(state.detail && state.detail.board.role !== 'viewer');
const dateLabel = (iso) => new Date(iso + 'T12:00:00').toLocaleDateString('ru', { day: 'numeric', month: 'short' });
const timestamp = (value) => new Date(value.replace(' ', 'T')).toLocaleString('ru', { dateStyle: 'medium', timeStyle: 'short' });
const localDate = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);

async function api(path, body) {
    const options = body === undefined ? {} : {
        method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf },
        body: JSON.stringify(body),
    };
    const response = await fetch('/api/' + path, options);
    const result = await response.json().catch(() => ({}));
    if (!response.ok) throw Object.assign(new Error(result.error || 'Сервис временно недоступен.'), { status: response.status });
    return result;
}

let messageTimer;
function notify(message, error = false) {
    clearTimeout(messageTimer);
    status.classList.toggle('error', error);
    status.textContent = message;
    messageTimer = setTimeout(() => { status.textContent = ''; }, 4300);
}

function authView() {
    const signup = state.register;
    root.innerHTML = `
      <main class="auth">
        <section class="auth-art"><a class="brand" href="/"> <span class="logo">S</span> Sortix</a>
          <div class="art-center"><h1>Порядок<br>в проектах.</h1><p>Доски, задачи и команда в одном месте.</p>
          <div class="art-board" aria-hidden="true">${['В планах','В работе','Готово'].map((title, index) =>
            `<div><b>${title}</b><i class="art-tag tone-${index}"></i><span></span><i></i><span></span></div>`).join('')}</div></div>
        </section>
        <section class="auth-side"><div class="auth-box">
          <h2>${signup ? 'Создайте аккаунт' : 'Войдите в Sortix'}</h2>
          <p class="muted">${signup ? 'После регистрации можно создать свою первую доску.' : 'Откройте свои рабочие доски.'}</p>
          <form data-form="auth" class="stack">
            ${signup ? '<label>Имя<input name="name" required maxlength="80" autocomplete="name"></label>' : ''}
            <label>Email<input type="email" name="email" required maxlength="255" autocomplete="email"></label>
            <label>Пароль<input type="password" name="password" required ${signup ? 'minlength="10"' : ''} maxlength="72" autocomplete="${signup ? 'new-password' : 'current-password'}"></label>
            <p class="form-error" aria-live="polite"></p>
            <button type="submit" class="primary">${signup ? 'Зарегистрироваться' : 'Войти'}</button>
          </form>
          <button type="button" class="text-button" data-action="toggle-auth">${signup ? 'Уже есть аккаунт? Войти' : 'Впервые в Sortix? Зарегистрироваться'}</button>
        </div></section>
      </main>`;
}

function shell() {
    const board = state.detail?.board;
    root.innerHTML = `
      <header class="topbar">
        <button type="button" class="icon mobile-nav" data-action="nav" aria-label="Открыть список досок">☰</button>
        <a class="brand" href="#home"><span class="logo">S</span> Sortix</a>
        <div class="top-actions"><button type="button" class="primary" data-action="new-board">＋ Доска</button>
        <span class="avatar" title="${esc(state.user.name)}">${initial(state.user.name)}</span>
        <button type="button" class="quiet" data-action="logout">Выйти</button></div>
      </header>
      <div class="layout"><aside class="sidebar" aria-label="Доски">
        <a href="#home" class="side-link ${!board ? 'active' : ''}">⌂ <span>Все доски</span></a>
        ${sideGroup('Избранное', state.boards.filter((item) => item.starred))}
        ${sideGroup('Доски', state.boards)}
      </aside>
      <main class="main">
        ${board ? boardHeader(board) : workspace()}
        ${board ? '<div class="lanes" id="lanes"></div>' : ''}
      </main></div>`;
    if (board) renderLanes();
}

function sideGroup(title, boards) {
    if (!boards.length) return '';
    return `<h2 class="side-title">${title}</h2>${boards.map((board) => `
      <a class="side-link ${same(boardId(), board.board_id) ? 'active' : ''}" href="#board/${board.board_id}">
        <i class="board-dot theme-${esc(board.theme)}"></i><span>${esc(board.title)}</span>
      </a>`).join('')}`;
}

function workspace() {
    return `<section class="workspace"><p class="crumb">Рабочее пространство</p><h1>Доски</h1>
      <p class="muted">Управляйте задачами и отслеживайте работу команды.</p>
      <div class="board-grid">${state.boards.map((board) => `
        <a href="#board/${board.board_id}" class="board-tile theme-${esc(board.theme)}">
          <div class="tile-accent"><span>${board.starred ? '★' : '▥'}</span></div>
          <div class="tile-body"><strong>${esc(board.title)}</strong><small>${roles[board.role ?? (same(board.owner_user_id, state.user.user_id) ? 'owner' : 'viewer')]}</small></div>
        </a>`).join('')}
        <button type="button" class="board-new" data-action="new-board"><b>＋</b> Создать доску</button>
        ${state.boards.length ? '' : '<button type="button" class="board-new" data-action="example"><b>▥</b> Открыть пример</button>'}
      </div></section>`;
}

function boardHeader(board) {
    const data = state.detail;
    const active = data.cards.filter((card) => !card.is_archived);
    const done = active.filter((card) => card.is_completed).length;
    return `<section class="board-header theme-${esc(board.theme)}">
      <div class="board-info"><div><p class="crumb">Рабочее пространство / Доска</p>
        <div class="board-name"><h1>${esc(board.title)}</h1>
        <button type="button" class="icon star ${board.starred ? 'starred' : ''}" data-action="star" aria-label="Избранное" aria-pressed="${board.starred}">${board.starred ? '★' : '☆'}</button></div>
        <p class="muted board-description">${esc(board.description || 'Управление задачами команды')}</p></div>
        <div class="board-actions"><button type="button" class="quiet" data-action="members">Команда <span>${data.members.length}</span></button>
          <button type="button" class="quiet" data-action="activity">История</button>
          <button type="button" class="quiet" data-action="archive">Архив</button>
          ${board.role === 'owner' ? '<button type="button" class="quiet" data-action="settings">Настройки</button>' : ''}</div>
      </div>
      <div class="toolbar">
        <label class="search"><span aria-hidden="true">⌕</span><input id="filter-query" aria-label="Поиск по карточкам" type="search" placeholder="Поиск по карточкам" value="${esc(state.query)}"></label>
        <select id="filter-label" aria-label="Фильтр по меткам"><option value="">Все метки</option>${options(labels, state.label)}</select>
        <button type="button" class="quiet mine" data-action="mine" aria-pressed="${state.mine}">Мои задачи</button>
        <span class="board-progress">${done} / ${active.length} готово</span>
      </div>
    </section>`;
}

function options(values, selected) {
    return Object.entries(values).map(([id, name]) =>
        `<option value="${esc(id)}" ${String(id) === String(selected) ? 'selected' : ''}>${esc(name)}</option>`).join('');
}

function labelChip(label) {
    return Object.hasOwn(labels, label) ? `<span class="chip label-${esc(label)}">${labels[label]}</span>` : '';
}

function renderLanes() {
    const lanes = document.querySelector('#lanes');
    const data = state.detail;
    const query = state.query.trim().toLocaleLowerCase('ru');
    const matches = data.cards.filter((card) => !card.is_archived &&
        (!state.mine || same(card.assignee_user_id, state.user.user_id)) &&
        (!state.label || card.label === state.label) &&
        (!query || [card.title, card.content].some((value) => String(value ?? '').toLocaleLowerCase('ru').includes(query))));
    lanes.innerHTML = data.columns.map((column, index) => {
        const cards = matches.filter((card) => same(card.column_id, column.column_id));
        return `<section class="lane" data-column="${column.column_id}" aria-label="${esc(column.title)}">
          <header class="lane-head"><i class="lane-mark mark-${index % 4}"></i><h2>${esc(column.title)}</h2><span class="count">${cards.length}</span>
            ${canEdit() ? `<button type="button" class="icon lane-options" data-action="column-settings" data-id="${column.column_id}" aria-label="Настройки колонки">···</button>` : ''}</header>
          <div class="lane-body">${cards.map(cardTile).join('') || '<p class="empty-lane">Здесь пока нет карточек</p>'}</div>
          ${canEdit() ? `<button type="button" class="add-card" data-action="new-card" data-id="${column.column_id}">＋ Карточка</button>` : ''}
        </section>`;
    }).join('') + (canEdit() ? '<button type="button" class="new-lane" data-action="new-column">＋ Колонка</button>' : '');
}

function cardTile(card) {
    const assignee = state.detail.members.find((member) => same(member.user_id, card.assignee_user_id));
    const checked = card.checklist.filter((item) => item.done).length;
    return `<button type="button" class="task ${card.is_completed ? 'completed' : ''}" data-action="card" data-id="${card.card_id}" draggable="${canEdit()}">
      ${labelChip(card.label)}<strong>${esc(card.title)}</strong>
      ${card.content ? `<span class="task-description">${esc(card.content)}</span>` : ''}
      <span class="task-meta">
        ${card.is_completed ? '<span class="checked">✓</span>' : ''}
        ${card.due_date ? `<span class="due ${!card.is_completed && card.due_date < localDate() ? 'late' : ''}">◷ ${dateLabel(card.due_date)}</span>` : ''}
        ${card.checklist.length ? `<span>☑ ${checked}/${card.checklist.length}</span>` : ''}
        ${card.priority ? `<span class="priority p${card.priority}">${priorities[card.priority]}</span>` : ''}
        ${assignee ? `<span class="avatar mini" title="${esc(assignee.name)}">${initial(assignee.name)}</span>` : ''}
      </span>
    </button>`;
}

function modal(title, content, wide = false) {
    dialog.classList.toggle('wide', wide);
    dialog.innerHTML = `<header class="dialog-head"><h2 id="dialog-title">${esc(title)}</h2><button type="button" class="icon" data-action="close" aria-label="Закрыть">×</button></header>${content}`;
    if (!dialog.open) dialog.showModal();
}

function form(name, body, submit = 'Сохранить', id = '') {
    return `<form class="stack" data-form="${name}" data-id="${esc(id)}">${body}
      <p class="form-error" aria-live="polite"></p>
      <button type="submit" class="primary">${submit}</button></form>`;
}

function titleField(title = '') {
    return `<label>Название<input name="title" value="${esc(title)}" maxlength="120" required autofocus></label>`;
}

function boardModal(mode) {
    const existing = mode === 'settings' ? state.detail.board : {};
    const example = mode === 'example';
    modal(mode === 'settings' ? 'Настройки доски' : 'Новая доска', form(mode === 'settings' ? 'board-update' : 'board-create', `
      ${titleField(existing.title ?? (example ? 'Командный план' : ''))}
      <label>Описание<textarea name="description" rows="3" maxlength="2000">${esc(existing.description ?? (example ? 'Задачи команды на текущую итерацию' : ''))}</textarea></label>
      <label>Цвет<select name="theme">${options(themes, existing.theme ?? 'violet')}</select></label>
      ${mode === 'settings' ? '<label class="inline"><input name="is_public" type="checkbox" ' +
        (existing.is_public ? 'checked' : '') + '> Все зарегистрированные пользователи могут просматривать эту доску</label>'
        : '<label class="inline"><input name="example" type="checkbox" ' + (example ? 'checked' : '') + '> Добавить пример задач</label>'}
    `, mode === 'settings' ? 'Сохранить' : 'Создать') + (mode === 'settings'
        ? '<div class="dialog-actions"><button type="button" class="danger quiet" data-action="board-delete">Удалить доску</button></div>' : ''));
}

function columnModal(id) {
    const column = state.detail.columns.find((item) => same(item.column_id, id));
    modal('Настройки колонки', form('column-update', titleField(column.title), 'Сохранить', id) + `
      <div class="dialog-actions">
        <button type="button" class="quiet" data-action="column-left" data-id="${id}">← Влево</button>
        <button type="button" class="quiet" data-action="column-right" data-id="${id}">Вправо →</button>
        <button type="button" class="danger quiet" data-action="column-delete" data-id="${id}">Удалить колонку</button>
      </div>`);
}

function memberModal() {
    const members = state.detail.members;
    const owner = state.detail.board.role === 'owner';
    modal('Команда доски', '<ul class="feed">' + members.map((member) => `
      <li><span class="avatar mini">${initial(member.name)}</span><div><b>${esc(member.name)}</b><small>${roles[member.role]}</small></div>
        ${owner && member.role !== 'owner' ? `<button type="button" class="quiet danger" data-action="member-remove" data-id="${member.user_id}">Убрать</button>` : ''}
      </li>`).join('') + '</ul>' + (owner ? form('member-save', `
        <label>Email зарегистрированного пользователя<input type="email" name="email" required maxlength="255"></label>
        <label>Роль<select name="role">${options({ editor: roles.editor, viewer: roles.viewer }, 'editor')}</select></label>
      `, 'Сохранить доступ') : ''));
}

function archiveModal() {
    const archived = state.detail.cards.filter((card) => card.is_archived);
    modal('Архив', archived.length ? '<ul class="feed">' + archived.map((card) =>
        `<li><button type="button" class="text-button" data-action="card" data-id="${card.card_id}">${esc(card.title)}</button></li>`).join('') + '</ul>'
        : '<p class="muted">Архив пока пуст.</p>');
}

function activityModal() {
    modal('История доски', '<ul class="feed">' + state.detail.activity.map((item) =>
        `<li><span class="avatar mini">${initial(item.name)}</span><div><b>${esc(actions[item.action] ?? item.action)} · ${esc(item.subject)}</b>
        <small>${esc(item.name ?? 'Удалённый пользователь')} · ${esc(timestamp(item.created_at))}</small></div></li>`).join('') + '</ul>');
}

function checklist(card) {
    return '<ul class="check-list">' + card.checklist.map((item) => `
      <li><label class="inline"><input type="checkbox" data-check="${item.id}" ${item.done ? 'checked' : ''} ${canEdit() ? '' : 'disabled'}>
        <span>${esc(item.title)}</span></label>
        ${canEdit() ? `<button type="button" class="icon danger" data-action="check-delete" data-id="${item.id}" aria-label="Удалить пункт">×</button>` : ''}
      </li>`).join('') + '</ul>';
}

function currentCard(id = state.openCard) {
    return state.detail?.cards.find((card) => same(card.card_id, id));
}

async function loadComments(id) {
    const idOfBoard = boardId();
    const comments = await api(`boards/${idOfBoard}/cards/${id}/comments`);
    if (!dialog.open || !same(id, state.openCard) || !same(idOfBoard, boardId())) return;
    document.querySelector('#comments').innerHTML = comments.comments.length
        ? '<ul class="feed">' + comments.comments.map((item) =>
            `<li><div><b>${esc(item.name ?? 'Удалённый пользователь')}</b><small>${esc(timestamp(item.created_at))}</small><p>${esc(item.body)}</p></div></li>`).join('') + '</ul>'
        : '<p class="muted small">Комментариев пока нет.</p>';
}

function cardModal(id) {
    const card = currentCard(id);
    if (!card) return;
    state.openCard = id;
    const disabled = canEdit() ? '' : 'disabled';
    const columnOptions = Object.fromEntries(state.detail.columns.map((item) => [item.column_id, item.title]));
    const users = Object.fromEntries(state.detail.members.map((item) => [item.user_id, item.name]));
    modal(card.is_archived ? 'Карточка в архиве' : 'Карточка', `
      <div class="card-dialog-grid"><div>
        <form class="stack" data-form="card-update" data-id="${id}">
          <label>Название<input name="title" value="${esc(card.title)}" maxlength="180" required ${disabled}></label>
          <label>Описание<textarea name="content" rows="4" maxlength="10000" ${disabled}>${esc(card.content)}</textarea></label>
          <div class="field-grid">
            <label>Метка<select name="label" ${disabled}><option value="">Без метки</option>${options(labels, card.label)}</select></label>
            <label>Приоритет<select name="priority" ${disabled}>${options(priorities, card.priority)}</select></label>
            <label>Срок<input type="date" name="due_date" value="${esc(card.due_date)}" ${disabled}></label>
            <label>Исполнитель<select name="assignee_user_id" ${disabled}><option value="">Не назначен</option>${options(users, card.assignee_user_id)}</select></label>
          </div>
          <label class="inline"><input type="checkbox" name="is_completed" ${card.is_completed ? 'checked' : ''} ${disabled}> Выполнена</label>
          ${canEdit() ? '<p class="form-error" aria-live="polite"></p><button class="primary" type="submit">Сохранить карточку</button>' : ''}
        </form>
        ${canEdit() ? `<div class="move-form">${form('card-move', `<label>Переместить в колонку<select name="column_id">${options(columnOptions, card.column_id)}</select></label>`, 'Переместить', id)}</div>
          <div class="dialog-actions"><button type="button" class="quiet" data-action="${card.is_archived ? 'restore-card' : 'archive-card'}">${card.is_archived ? 'Восстановить' : 'Архивировать'}</button>
          ${card.is_archived ? '<button type="button" class="quiet danger" data-action="delete-card">Удалить</button>' : ''}</div>` : ''}
      </div><div>
        <h3>Чек-лист</h3><div id="checklist">${checklist(card)}</div>
        ${canEdit() ? form('check-create', '<label>Новый пункт<input name="title" required maxlength="255"></label>', 'Добавить пункт', id) : ''}
        <h3 class="comments-title">Комментарии</h3><div id="comments" aria-live="polite"><p class="muted small">Загрузка…</p></div>
        ${canEdit() ? form('comment', '<label>Ваш комментарий<textarea name="body" rows="2" required maxlength="4000"></textarea></label>', 'Отправить', id) : ''}
      </div></div>`, true);
    loadComments(id).catch((error) => notify(error.message, true));
}

async function refreshBoard() {
    const id = boardId();
    const data = await api('boards/' + id);
    if (same(boardId(), id)) {
        const previous = document.querySelector('#lanes')?.scrollLeft ?? 0;
        state.detail = data;
        shell();
        document.querySelector('#lanes').scrollLeft = previous;
    }
}

async function route() {
    if (!state.user) { authView(); return; }
    const token = ++state.route;
    if (dialog.open) dialog.close();
    const id = Number(location.hash.match(/^#board\/([1-9]\d*)$/)?.[1] ?? 0);
    if (!same(boardId(), id)) Object.assign(state, { query: '', label: '', mine: false });
    try {
        const [inventory, detail] = await Promise.all([api('boards'), id ? api('boards/' + id) : Promise.resolve(null)]);
        if (token !== state.route) return;
        Object.assign(state, { boards: inventory.boards, detail });
        shell();
    } catch (error) {
        if (token !== state.route) return;
        if (error.status === 401) {
            state.user = null;
            authView();
        } else if (id && error.status === 404) {
            notify(error.message, true);
            location.hash = 'home';
        } else {
            root.innerHTML = '<div class="page-status"><button class="quiet" data-action="retry">Повторить загрузку</button></div>';
            notify(error.message, true);
        }
    }
}

async function change(action, data = {}) {
    return api(`boards/${boardId()}/${action}`, data);
}

async function switchSession(result) {
    Object.assign(state, { user: result.user, csrf: result.csrf, detail: null, boards: [], register: false });
    if (location.hash !== '#home') {
        history.replaceState(null, '', '#home');
    }
    await route();
}

async function run(operation, onError = (error) => notify(error.message, true)) {
    if (state.pending) return;
    state.pending = true;
    try { await operation(); } catch (error) { onError(error); }
    finally { state.pending = false; }
}

const handlers = {
    retry: () => start(),
    'toggle-auth': () => { state.register = !state.register; authView(); },
    nav: () => document.querySelector('.sidebar').classList.toggle('shown'),
    close: () => dialog.close(),
    logout: async () => switchSession(await api('logout', {})),
    'new-board': () => boardModal('new'),
    example: () => boardModal('example'),
    settings: () => boardModal('settings'),
    members: memberModal,
    archive: archiveModal,
    activity: activityModal,
    mine: (button) => { state.mine = !state.mine; button.setAttribute('aria-pressed', state.mine); renderLanes(); },
    star: async () => {
        const result = await change('star');
        state.detail.board.starred = result.starred;
        state.boards.find((item) => same(item.board_id, boardId())).starred = result.starred;
        shell();
    },
    'new-column': () => modal('Новая колонка', form('column-create', titleField(), 'Добавить')),
    'column-settings': (_, id) => columnModal(id),
    'column-left': async (_, id) => { await change('column-move', { column_id: id, direction: 'left' }); await refreshBoard(); dialog.close(); },
    'column-right': async (_, id) => { await change('column-move', { column_id: id, direction: 'right' }); await refreshBoard(); dialog.close(); },
    'column-delete': async (_, id) => {
        if (!confirm('Удалить эту колонку?')) return;
        await change('column-delete', { column_id: id }); await refreshBoard(); dialog.close();
    },
    'new-card': (_, id) => modal('Новая карточка', form('card-create', titleField(), 'Добавить', id)),
    card: (_, id) => cardModal(id),
    'board-delete': async () => {
        if (!confirm('Удалить доску и все её карточки?')) return;
        await change('board-delete'); dialog.close(); location.hash = 'home';
    },
    'member-remove': async (_, id) => {
        await change('member-remove', { user_id: id }); await refreshBoard(); memberModal();
    },
    'archive-card': async () => { await change('card-archive', { card_id: state.openCard, archived: true }); await refreshBoard(); dialog.close(); },
    'restore-card': async () => { await change('card-archive', { card_id: state.openCard, archived: false }); await refreshBoard(); archiveModal(); },
    'delete-card': async () => {
        if (!confirm('Удалить карточку навсегда?')) return;
        await change('card-delete', { card_id: state.openCard }); await refreshBoard(); archiveModal();
    },
    'check-delete': async (_, id) => {
        await change('check-delete', { card_id: state.openCard, item_id: id });
        await refreshBoard();
        document.querySelector('#checklist').innerHTML = checklist(currentCard());
    },
};

document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button || !handlers[button.dataset.action]) return;
    if (button.dataset.action === 'close') { dialog.close(); return; }
    run(() => handlers[button.dataset.action](button, Number(button.dataset.id)));
});

document.addEventListener('input', (event) => {
    if (event.target.id === 'filter-query') {
        state.query = event.target.value;
        renderLanes();
    }
});

document.addEventListener('change', (event) => {
    const input = event.target;
    if (input.id === 'filter-label') {
        state.label = input.value;
        renderLanes();
    } else if (input.dataset.check) {
        const done = input.checked;
        run(async () => {
            await change('check-toggle', { card_id: state.openCard, item_id: Number(input.dataset.check), done });
            await refreshBoard();
        }, (error) => { input.checked = !done; notify(error.message, true); });
    }
});

document.addEventListener('submit', (event) => {
    const element = event.target;
    const action = element.dataset.form;
    if (!action) return;
    event.preventDefault();
    const data = Object.fromEntries(new FormData(element));
    for (const field of element.querySelectorAll('input[type="checkbox"]')) data[field.name] = field.checked;
    const id = Number(element.dataset.id);
    const errorField = element.querySelector('.form-error');
    run(async () => {
        if (errorField) errorField.textContent = '';
        if (action === 'auth') {
            await switchSession(await api(state.register ? 'register' : 'login', data));
            return;
        }
        if (action === 'board-create') {
            const result = await api('boards', data);
            dialog.close();
            location.hash = 'board/' + result.id;
            return;
        }
        if (action === 'card-create' || action === 'column-update') data.column_id = id;
        if (['card-update', 'card-move', 'check-create', 'comment'].includes(action)) data.card_id = id;
        if (action === 'card-update') data.assignee_user_id = data.assignee_user_id || null;
        const result = await change(action, data);
        if (action === 'board-update') {
            await route();
        } else {
            await refreshBoard();
            if (action === 'check-create' && dialog.open) {
                document.querySelector('#checklist').innerHTML = checklist(currentCard(id));
                element.reset();
            } else if (action === 'comment' && dialog.open) {
                element.reset();
                await loadComments(id);
            } else if (action === 'card-create') {
                cardModal(result.id);
            } else if (action === 'card-update') {
                notify('Карточка сохранена.');
            } else if (action === 'member-save') {
                memberModal();
            } else {
                dialog.close();
            }
        }
    }, (error) => {
        if (errorField?.isConnected) errorField.textContent = error.message;
        else notify(error.message, true);
    });
});

document.addEventListener('dragstart', (event) => {
    const card = event.target.closest('.task');
    if (!card || !canEdit()) return;
    state.dragging = Number(card.dataset.id);
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', String(state.dragging));
    card.classList.add('dragging');
});
function clearDrag() {
    state.dragging = null;
    document.querySelectorAll('.drop-target, .dragging').forEach((el) => el.classList.remove('drop-target', 'dragging'));
}
document.addEventListener('dragend', clearDrag);
document.addEventListener('dragover', (event) => {
    const lane = event.target.closest('.lane');
    if (!state.dragging || !lane) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    const target = event.target.closest('.task') ?? lane;
    document.querySelectorAll('.drop-target').forEach((el) => el.classList.remove('drop-target'));
    target.classList.add('drop-target');
});
document.addEventListener('drop', (event) => {
    const lane = event.target.closest('.lane');
    if (!state.dragging || !lane) return;
    event.preventDefault();
    const target = event.target.closest('.task');
    const cardId = state.dragging;
    clearDrag();
    if (target && same(target.dataset.id, cardId)) return;
    const before = target && event.clientY <= target.getBoundingClientRect().top + target.offsetHeight / 2
        ? target : target?.nextElementSibling;
    run(async () => {
        await change('card-move', { card_id: cardId, column_id: Number(lane.dataset.column), before_id: before?.dataset.id ?? null });
        await refreshBoard();
    });
});

dialog.addEventListener('close', () => { if (!dialog.open) state.openCard = null; });
window.addEventListener('hashchange', route);
async function start() {
    try {
        const result = await api('session');
        Object.assign(state, { csrf: result.csrf, user: result.user });
        await route();
    } catch (error) {
        root.innerHTML = '<div class="page-status"><button class="quiet" data-action="retry">Повторить загрузку</button></div>';
        notify(error.message, true);
    }
}
start();
