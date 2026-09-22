/* «База знаний», страница куратора: триаж проблемных ответов и управление
   проверенными ответами. Без сборки, vanilla JS поверх того же JSON API. */
'use strict';

const state = { collections: [], cur: null, triage: [], corrections: [] };

const $ = s => document.querySelector(s);

function esc(s) {
  return String(s).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
}

function fmtDate(iso) {
  if (!iso) return '';
  const d = new Date(iso);
  return d.toLocaleDateString('ru-RU', { day: '2-digit', month: '2-digit' }) +
    ' ' + d.toLocaleTimeString('ru-RU', { hour: '2-digit', minute: '2-digit' });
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

/* ===== Выбор базы ===== */

async function loadCollections() {
  try { state.collections = await api('/collections'); }
  catch { state.collections = []; }
  const select = $('#collectionSelect');
  select.innerHTML = state.collections.map(c =>
    `<option value="${esc(c.slug)}">${esc(c.name)}</option>`).join('');
  const fromHash = state.collections.find(c => c.slug === decodeURIComponent(location.hash.slice(1)));
  state.cur = fromHash || state.collections[0] || null;
  if (state.cur) select.value = state.cur.slug;
  select.disabled = !state.cur;
}

$('#collectionSelect').addEventListener('change', e => {
  state.cur = state.collections.find(c => c.slug === e.target.value) || null;
  if (state.cur) location.hash = state.cur.slug;
  refresh();
});

/* ===== Триаж ===== */

async function loadTriage() {
  if (!state.cur) return;
  let items = [];
  try { items = await api(`/collections/${state.cur.slug}/triage`); }
  catch { /* покажем пустую очередь */ }
  state.triage = items;
  $('#triageCount').textContent = items.length || '';
  const list = $('#triageList');
  if (!items.length) {
    list.innerHTML = '<div class="cards-empty">Очередь пуста — 👎 и ответы с низкой релевантностью появятся здесь автоматически.</div>';
    return;
  }
  list.innerHTML = items.map(t => `
    <article class="card triage-card">
      <div class="card-badges">
        ${t.vote === -1
          ? '<span class="badge is-down">👎 Неточно</span>'
          : '<span class="badge is-auto">⚑ Авто-флаг: низкая релевантность</span>'}
        <span class="card-date">${fmtDate(t.created_at)}</span>
      </div>
      ${t.comment ? `<div class="triage-comment">«<span></span>»</div>` : ''}
      <div class="triage-q"></div>
      <div class="triage-a ${t.message.is_verified ? 'verified' : ''}"></div>
      ${(t.message.sources || []).length ? `
        <div class="sources"><div class="sources-label">Источники</div>
          ${t.message.sources.map(s => `
            <span class="src-chip" title="${esc(s.label)}">
              <span class="dot"></span>${esc(s.label)} · <span class="score">${Math.round((s.score || 0) * 100)}%</span>
            </span>`).join('')}
        </div>` : ''}
      <div class="card-actions">
        <button class="btn" type="button" data-to-correction="${t.id}">В проверенные ответы</button>
        <button class="btn-ghost" type="button" data-dismiss="${t.id}">Отклонить</button>
      </div>
    </article>`).join('');

  // тексты — только textContent (ответы LLM не доверенные)
  items.forEach((t, i) => {
    const card = list.children[i];
    if (t.comment) card.querySelector('.triage-comment span').textContent = t.comment;
    card.querySelector('.triage-q').textContent = t.message.question;
    const answer = card.querySelector('.triage-a');
    if (t.message.is_verified) { answer.innerHTML = t.message.answer; } // HTML куратора
    else if (t.message.answer) { answer.textContent = t.message.answer; }
    else { answer.textContent = '— ассистент не нашёл релевантных фрагментов —'; answer.classList.add('is-empty'); }
  });
}

/* ===== Проверенные ответы ===== */

async function loadCorrections() {
  if (!state.cur) return;
  let items = [];
  try { items = await api(`/collections/${state.cur.slug}/corrections`); }
  catch { /* пусто */ }
  state.corrections = items;
  $('#corrCount').textContent = items.length || '';
  const list = $('#corrList');
  if (!items.length) {
    list.innerHTML = '<div class="cards-empty">Проверенных ответов ещё нет — создайте первый из триажа или кнопкой «+ Новый».</div>';
    return;
  }
  list.innerHTML = items.map(c => `
    <article class="card corr-card ${c.is_active ? '' : 'is-off'}">
      <div class="card-badges">
        <span class="badge ${c.is_active ? 'is-on' : 'is-off-badge'}">${c.is_active ? '✓ Активен' : 'Выключен'}</span>
        <span class="card-date">${fmtDate(c.created_at)}</span>
      </div>
      <div class="corr-q"></div>
      ${c.aliases && c.aliases.length ? `<div class="corr-aliases">${c.aliases.map(a => `<span class="alias-chip">${esc(a)}</span>`).join('')}</div>` : ''}
      <div class="triage-a verified"></div>
      <div class="card-actions">
        <label class="switch" title="Включить/выключить отдачу">
          <input type="checkbox" data-toggle="${c.id}" ${c.is_active ? 'checked' : ''}>
          <span>Активен</span>
        </label>
        <button class="btn-ghost" type="button" data-edit="${c.id}">Изменить</button>
        <button class="btn-danger" type="button" data-del="${c.id}">Удалить</button>
      </div>
    </article>`).join('');

  items.forEach((c, i) => {
    const card = list.children[i];
    card.querySelector('.corr-q').textContent = c.question;
    card.querySelector('.triage-a').innerHTML = c.answer_html; // HTML куратора, доверенный
  });
}

/* ===== Форма проверенного ответа ===== */

const editor = $('#corrAnswer');

/**
 * Кнопки форматирования: полужирный, курсив, списки, снятие формата.
 * execCommand устарел в спеке, но поддерживается всеми браузерами — для
 * внутреннего инструмента куратора этого достаточно (v1 без библиотек).
 */
document.querySelector('.wys-toolbar').addEventListener('mousedown', e => {
  const btn = e.target.closest('[data-cmd]');
  if (!btn) return;
  e.preventDefault(); // не уводить фокус из редактора
  document.execCommand(btn.dataset.cmd, false, null);
});

/**
 * Вставка из буфера — только чистый текст: без стилей и мусора Word/браузера.
 */
editor.addEventListener('paste', e => {
  e.preventDefault();
  const text = (e.clipboardData || window.clipboardData).getData('text/plain');
  document.execCommand('insertText', false, text);
});

/**
 * Текст ответа: пустой редактор (только <br>/&nbsp;) считается пустым.
 */
function answerHtml() {
  const html = editor.innerHTML
    .replace(/<br\s*\/?>(\s*<br\s*\/?>)+/g, '<br>')
    .replace(/&nbsp;/g, ' ')
    .trim();
  return editor.textContent.trim() === '' ? '' : html;
}

/**
 * Заполнить редактор ответа.
 */
function setAnswer(html) {
  editor.innerHTML = html || '';
}

function openForm({ correction = null, feedbackId = null, question = '', answer = '' } = {}) {
  $('#corrFormTitle').textContent = correction ? 'Правка проверенного ответа' : 'Новый проверенный ответ';
  $('#corrId').value = correction ? correction.id : '';
  $('#corrFeedback').value = feedbackId || '';
  $('#corrQuestion').value = question || (correction ? correction.question : '');
  setAnswer(answer || (correction ? correction.answer_html : ''));
  $('#corrAliases').value = correction && correction.aliases ? correction.aliases.join(', ') : '';
  $('#corrActive').checked = correction ? correction.is_active : true;
  $('#corrForm').hidden = false;
  $('#corrForm').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  $('#corrQuestion').focus();
}

async function saveForm() {
  if (!state.cur) return;
  const id = $('#corrId').value;
  const answer = answerHtml();
  if (!answer) { alert('Укажите текст ответа.'); editor.focus(); return; }
  const body = JSON.stringify({
    question: $('#corrQuestion').value.trim(),
    answer_html: answer,
    aliases: $('#corrAliases').value.split(',').map(s => s.trim()).filter(Boolean),
    is_active: $('#corrActive').checked,
    ...(id ? {} : { feedback_id: $('#corrFeedback').value || undefined }),
  });
  try {
    await api(`/collections/${state.cur.slug}/corrections${id ? `/${id}` : ''}`, { method: id ? 'PATCH' : 'POST', body });
    $('#corrForm').hidden = true;
    await Promise.all([loadCorrections(), loadTriage()]);
  } catch (e) {
    alert(`Не удалось сохранить: ${e.message}`);
  }
}

/* ===== Базы знаний ===== */

/**
 * Список баз: те же данные, что в дропдауне (обновляет и его).
 * Тексты — textContent: название и описание вводит пользователь, но
 * единообразие с остальными карточками важнее.
 */
async function loadBases() {
  await loadCollections();
  $('#basesCount').textContent = state.collections.length || '';
  const list = $('#baseList');
  if (!state.collections.length) {
    list.innerHTML = '<div class="cards-empty">Баз пока нет — создайте первую кнопкой «+ Новая база».</div>';
    return;
  }
  list.innerHTML = state.collections.map(b => `
    <article class="card base-card">
      <div class="card-badges">
        <span class="badge is-on">${b.documents_count} док.</span>
        <span class="card-date">${esc(b.slug)}</span>
      </div>
      <div class="corr-q"></div>
      <div class="base-desc"></div>
      <div class="card-actions">
        <button class="btn-ghost" type="button" data-base-edit="${b.id}">Изменить</button>
        <button class="btn-danger" type="button" data-base-del="${b.id}">Удалить</button>
      </div>
    </article>`).join('');

  state.collections.forEach((b, i) => {
    const card = list.children[i];
    card.querySelector('.corr-q').textContent = b.name;
    card.querySelector('.base-desc').textContent = b.description || '';
  });
}

function openBaseForm(base = null) {
  $('#baseFormTitle').textContent = base ? 'Правка базы знаний' : 'Новая база знаний';
  $('#baseId').value = base ? base.id : '';
  $('#baseName').value = base ? base.name : '';
  $('#baseDescription').value = base ? (base.description || '') : '';
  $('#basePrompt').value = base ? (base.system_prompt || '') : '';
  $('#baseForm').hidden = false;
  $('#baseForm').scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  $('#baseName').focus();
}

async function saveBaseForm() {
  const id = $('#baseId').value;
  const name = $('#baseName').value.trim();
  if (!name) { alert('Укажите название базы.'); $('#baseName').focus(); return; }
  const body = JSON.stringify({
    name,
    description: $('#baseDescription').value.trim() || null,
    system_prompt: $('#basePrompt').value.trim() || null,
  });
  try {
    await api(`/collections${id ? `/${id}` : ''}`, { method: id ? 'PATCH' : 'POST', body });
    $('#baseForm').hidden = true;
    await loadBases();
    if (state.cur) location.hash = state.cur.slug;
  } catch (e) {
    alert(`Не удалось сохранить: ${e.message}`);
  }
}

async function deleteBase(base) {
  if (!confirm(`Удалить базу «${base.name}»?\n\nУйдут: ${base.documents_count} документов со всеми фрагментами и проверенные ответы этой базы. Диалоги сохранятся без привязки. Действие необратимо.`)) return;
  try { await api(`/collections/${base.id}`, { method: 'DELETE' }); }
  catch (e) { alert(e.message); return; }
  await loadBases();
  if (state.cur) location.hash = state.cur.slug;
}

/* ===== Действия ===== */

async function dismiss(id) {
  if (!confirm('Отклонить этот item? Он исчезнет из очереди триажа.')) return;
  try { await api(`/feedback/${id}/dismiss`, { method: 'PATCH' }); }
  catch (e) { alert(e.message); return; }
  await loadTriage();
}

async function toggleActive(id, checked) {
  try { await api(`/collections/${state.cur.slug}/corrections/${id}`, { method: 'PATCH', body: JSON.stringify({ is_active: checked }) }); }
  catch (e) { alert(e.message); await loadCorrections(); return; }
  await loadCorrections();
}

async function deleteCorrection(id) {
  if (!confirm('Удалить проверенный ответ? Совпадающие вопросы снова пойдут векторному поиску.')) return;
  try { await api(`/collections/${state.cur.slug}/corrections/${id}`, { method: 'DELETE' }); }
  catch (e) { alert(e.message); return; }
  await loadCorrections();
}

function correctionFromTriage(t) {
  openForm({
    feedbackId: t.id,
    question: t.message.question,
    answer: t.message.answer && !t.message.low_confidence ? plainToHtml(t.message.answer) : '',
  });
}

/**
 * Ответ LLM — простой текст: превращаем абзацы в <p> как стартовую заготовку.
 */
function plainToHtml(text) {
  return text.split(/\n{2,}/).map(p => `<p>${esc(p).replace(/\n/g, '<br>')}</p>`).join('');
}

/* ===== Вкладки и события ===== */

document.querySelector('.tabs').addEventListener('click', e => {
  const tab = e.target.closest('[data-tab]');
  if (!tab) return;
  document.querySelectorAll('.tab').forEach(t => t.classList.toggle('is-active', t === tab));
  $('#triagePane').hidden = tab.dataset.tab !== 'triage';
  $('#correctionsPane').hidden = tab.dataset.tab !== 'corrections';
  $('#basesPane').hidden = tab.dataset.tab !== 'bases';
  if (tab.dataset.tab !== 'corrections') $('#corrForm').hidden = true;
  if (tab.dataset.tab !== 'bases') $('#baseForm').hidden = true;
  if (tab.dataset.tab === 'bases') loadBases();
});

document.addEventListener('click', e => {
  const baseEdit = e.target.closest('[data-base-edit]');
  if (baseEdit) {
    const base = state.collections.find(b => String(b.id) === baseEdit.dataset.baseEdit);
    if (base) openBaseForm(base);
    return;
  }
  const baseDel = e.target.closest('[data-base-del]');
  if (baseDel) {
    const base = state.collections.find(b => String(b.id) === baseDel.dataset.baseDel);
    if (base) deleteBase(base);
    return;
  }
  const toCorr = e.target.closest('[data-to-correction]');
  if (toCorr) {
    const item = state.triage.find(t => String(t.id) === toCorr.dataset.toCorrection);
    if (item) correctionFromTriage(item);
    return;
  }
  const dis = e.target.closest('[data-dismiss]');
  if (dis) { dismiss(dis.dataset.dismiss); return; }
  const edit = e.target.closest('[data-edit]');
  if (edit) {
    const corr = state.corrections.find(c => String(c.id) === edit.dataset.edit);
    if (corr) openForm({ correction: corr });
    return;
  }
  const del = e.target.closest('[data-del]');
  if (del) { deleteCorrection(del.dataset.del); return; }
  if (e.target.closest('#corrNew')) { openForm(); return; }
  if (e.target.closest('#corrSave')) { saveForm(); return; }
  if (e.target.closest('#corrCancel')) { $('#corrForm').hidden = true; return; }
  if (e.target.closest('#baseNew')) { openBaseForm(); return; }
  if (e.target.closest('#baseSave')) { saveBaseForm(); return; }
  if (e.target.closest('#baseCancel')) { $('#baseForm').hidden = true; return; }
});

document.addEventListener('change', e => {
  const toggle = e.target.closest('[data-toggle]');
  if (toggle) { toggleActive(toggle.dataset.toggle, toggle.checked); }
});

$('#corrForm').addEventListener('submit', e => { e.preventDefault(); saveForm(); });
$('#baseForm').addEventListener('submit', e => { e.preventDefault(); saveBaseForm(); });

/* ===== Старт ===== */

async function refresh() {
  $('#corrForm').hidden = true;
  await Promise.all([loadTriage(), loadCorrections()]);
}

(async () => {
  await loadCollections();
  if (state.cur) location.hash = state.cur.slug;
  await refresh();
})();
