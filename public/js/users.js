/* «База знаний», страница пользователей (админ): учётные записи, роли,
   пароли, удаление. Без сборки, vanilla JS поверх JSON API. */
'use strict';

const state = { users: [] };

const $ = s => document.querySelector(s);
const me = () => Number(document.body.dataset.me || 0);

function esc(s) {
  return String(s).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
}

function fmtDate(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  return d.toLocaleDateString('ru-RU', { day: '2-digit', month: '2-digit', year: '2-digit' });
}

function roleOptions(role) {
  return ['user', 'curator', 'admin']
    .map(r => `<option value="${r}" ${r === role ? 'selected' : ''}>${r}</option>`)
    .join('');
}

async function api(path, options = {}) {
  const response = await fetch(`/api${path}`, {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
      ...(options.body ? { 'Content-Type': 'application/json' } : {}),
    },
    ...options,
  });
  let payload = null;
  try { payload = await response.json(); } catch { /* пустое тело */ }
  if (!response.ok) {
    const errors = payload?.errors || {};
    const first = Object.values(errors).flat()[0];
    throw new Error(first || payload?.message || `Ошибка запроса (${response.status})`);
  }
  return payload?.data ?? payload;
}

/* ===== Список ===== */

async function loadUsers() {
  try { state.users = await api('/users'); }
  catch { state.users = []; }
  render();
}

/**
 * Таблица: строка на пользователя + скрытая строка смены пароля.
 * У себя роль — текстом (менять нельзя), без кнопки удаления.
 */
function render() {
  const tbody = $('#userRows');
  if (!state.users.length) {
    tbody.innerHTML = '<tr><td colspan="6"><div class="cards-empty">Пользователей нет — создайте первого кнопкой «+ Новый пользователь».</div></td></tr>';
    return;
  }
  tbody.innerHTML = state.users.flatMap(u => {
    const isMe = u.id === me();
    return [`
    <tr class="user-row" data-user="${u.id}">
      <td class="user-name-cell"></td>
      <td class="user-email"></td>
      <td class="user-role-cell">${isMe
        ? '<span class="user-role-self"></span>'
        : `<select class="user-role" data-role="${u.id}" aria-label="Роль пользователя ${esc(u.name)}">${roleOptions(u.role)}</select>`}</td>
      <td class="user-meta"></td>
      <td class="user-date">${fmtDate(u.created_at)}</td>
      <td class="user-actions">
        <button class="btn-ghost" type="button" data-pass="${u.id}">Сменить пароль</button>
        ${isMe ? '' : `<button class="btn-danger" type="button" data-del="${u.id}">Удалить</button>`}
      </td>
    </tr>
    <tr class="user-pass-row" data-user="${u.id}" hidden>
      <td colspan="6">
        <form class="user-pass">
          <input type="password" minlength="8" required placeholder="Новый пароль (мин. 8 символов)" autocomplete="new-password">
          <button class="btn" type="submit">Сменить</button>
          <button class="btn-ghost" type="button" data-pass-cancel>Отмена</button>
        </form>
      </td>
    </tr>`];
  }).join('');

  state.users.forEach(u => {
    const row = tbody.querySelector(`tr.user-row[data-user="${u.id}"]`);
    const nameCell = row.querySelector('.user-name-cell');
    const name = document.createElement('span');
    name.textContent = u.name;
    nameCell.append(name);
    if (u.id === me()) {
      const badge = document.createElement('span');
      badge.className = 'badge is-on';
      badge.textContent = 'Это вы';
      nameCell.append(badge);
    }
    row.querySelector('.user-email').textContent = u.email;
    row.querySelector('.user-meta').textContent =
      `${u.messages_count} ${plural(u.messages_count, 'сообщение', 'сообщения', 'сообщений')} · ` +
      `${u.feedback_count} ${plural(u.feedback_count, 'отзыв', 'отзыва', 'отзывов')}`;
    const self = row.querySelector('.user-role-self');
    if (self) self.textContent = u.role;
  });
}

/**
 * Русская плюрализация для мелких подписей.
 */
function plural(n, one, few, many) {
  const mod10 = n % 10;
  const mod100 = n % 100;
  if (mod10 === 1 && mod100 !== 11) return one;
  if (mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14)) return few;
  return many;
}

/* ===== Действия ===== */

/**
 * Смена роли: подтверждение перед отправкой, откат селекта при отмене/ошибке.
 */
async function changeRole(id, role) {
  const u = state.users.find(x => String(x.id) === String(id));
  if (!u) return;
  const select = document.querySelector(`[data-role="${id}"]`);
  if (!confirm(`Сменить роль «${u.name}»:\n${u.role} → ${role}?`)) {
    select.value = u.role;
    return;
  }
  try {
    await api(`/users/${id}`, { method: 'PATCH', body: JSON.stringify({ role }) });
  } catch (e) {
    alert(e.message);
    await loadUsers();
    return;
  }
  await loadUsers();
}

async function savePassword(form, id) {
  const input = form.querySelector('input');
  try {
    await api(`/users/${id}/password`, { method: 'PATCH', body: JSON.stringify({ password: input.value }) });
    form.closest('tr').hidden = true;
    input.value = '';
    alert('Пароль обновлён.');
  } catch (e) {
    alert(e.message);
  }
}

async function deleteUser(id) {
  const u = state.users.find(x => String(x.id) === String(id));
  if (!u) return;
  if (!confirm(`Удалить пользователя «${u.name}» (${u.email})?\n\n` +
    `Безвозвратно удалятся его отзывы: ${u.feedback_count}. ` +
    `Диалоги (${u.messages_count}) останутся без автора.`)) return;
  try { await api(`/users/${id}`, { method: 'DELETE' }); }
  catch (e) { alert(e.message); return; }
  await loadUsers();
}

async function saveForm() {
  const body = JSON.stringify({
    name: $('#userName').value.trim(),
    email: $('#userEmail').value.trim(),
    password: $('#userPassword').value,
    role: $('#userRole').value,
  });
  try {
    await api('/users', { method: 'POST', body });
    $('#userForm').hidden = true;
    $('#userForm').reset();
    await loadUsers();
  } catch (e) {
    alert(`Не удалось создать: ${e.message}`);
  }
}

/* ===== События ===== */

document.addEventListener('click', e => {
  if (e.target.closest('#userNew')) {
    $('#userForm').hidden = false;
    $('#userForm').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    $('#userName').focus();
    return;
  }
  if (e.target.closest('#userSave')) { saveForm(); return; }
  if (e.target.closest('#userCancel')) { $('#userForm').hidden = true; return; }
  const passBtn = e.target.closest('[data-pass]');
  if (passBtn) {
    const row = document.querySelector(`tr.user-pass-row[data-user="${passBtn.dataset.pass}"]`);
    row.hidden = false;
    row.querySelector('input').focus();
    return;
  }
  if (e.target.closest('[data-pass-cancel]')) {
    const row = e.target.closest('.user-pass-row');
    row.hidden = true;
    row.querySelector('input').value = '';
    return;
  }
  const del = e.target.closest('[data-del]');
  if (del) { deleteUser(del.dataset.del); return; }
});

document.addEventListener('change', e => {
  const role = e.target.closest('[data-role]');
  if (role) { changeRole(role.dataset.role, role.value); }
});

document.addEventListener('submit', e => {
  const form = e.target.closest('.user-pass');
  if (!form) return;
  e.preventDefault();
  savePassword(form, form.closest('tr').dataset.user);
});

$('#userForm').addEventListener('submit', e => { e.preventDefault(); saveForm(); });

/* ===== Старт ===== */

loadUsers();
