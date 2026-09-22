/* «База знаний»: чат поверх JSON API. Без сборки, vanilla JS. */
'use strict';

const STATUS_LABEL = { queued: 'в очереди', parsing: 'разбор', embedding: 'индексация', ready: 'готов', failed: 'ошибка' };
const STATUS_CLASS = { queued: 'is-queued', parsing: 'is-progress', embedding: 'is-progress', ready: 'is-ready', failed: 'is-failed' };
const IN_PROGRESS = ['queued', 'parsing', 'embedding'];

const state = { collections: [], cur: null, docs: [], readyDocs: [], busy: false, docsTimer: null };
let sessionId = ensureSession();

const $ = s => document.querySelector(s);
const scroll = $('#scroll'), messages = $('#messages'), input = $('#question');
const sendBtn = $('#sendBtn'), counter = $('#counter');

/* ===== Утилиты ===== */

function ensureSession() {
  let id = sessionStorage.getItem('kb.session');
  if (!id) { id = crypto.randomUUID(); sessionStorage.setItem('kb.session', id); }
  return id;
}

function plural(n, one, few, many) {
  const m10 = n % 10, m100 = n % 100;
  const word = m10 === 1 && m100 !== 11 ? one : (m10 >= 2 && m10 <= 4 && (m100 < 12 || m100 > 14) ? few : many);
  return `${n} ${word}`;
}

function esc(s) {
  return String(s).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
}

async function api(path, options = {}) {
  const response = await fetch(`/api${path}`, {
    headers: {
      Accept: 'application/json',
      'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
      ...(options.body && !(options.body instanceof FormData) ? { 'Content-Type': 'application/json' } : {}),
    },
    ...options,
  });
  let payload = null;
  try { payload = await response.json(); } catch { /* пустое тело */ }
  if (!response.ok) {
    throw new Error(payload?.message || payload?.errors?.file?.[0] || `Ошибка запроса (${response.status})`);
  }
  return payload?.data ?? payload;
}

function addMsg(html) {
  const div = document.createElement('div');
  div.innerHTML = html;
  const node = div.firstElementChild;
  messages.appendChild(node);
  scroll.scrollTop = scroll.scrollHeight;
  return node;
}

/* ===== Сайдбар и шапка ===== */

function renderSidebar() {
  $('#collList').innerHTML = state.collections.map(c => `
    <button class="side-btn ${state.cur && c.id === state.cur.id ? 'is-active' : ''}" data-coll="${esc(c.slug)}">
      <span class="coll-ico">${esc(c.name.charAt(0).toUpperCase())}</span>
      <span class="coll-name">${esc(c.name)}</span>
      <span class="side-count">${c.documents_count}</span>
    </button>`).join('');
}

function renderHead() {
  const c = state.cur;
  if (!c) return;
  $('#crumbColl').textContent = c.name;
  $('#pageMark').textContent = c.name.charAt(0).toUpperCase();
  $('#pageTitle').textContent = c.name;
  $('#pageMeta').textContent = `${plural(c.documents_count, 'документ', 'документа', 'документов')} · ${c.ready_documents_count} ${c.ready_documents_count === 1 ? 'готов' : 'готовы'} к поиску`;
  $('#pageDesc').textContent = c.description || 'Задайте вопрос — ассистент найдёт ответ в документах базы и покажет источник каждого вывода.';
  input.placeholder = `Спросите по базе «${c.name}»…`;
}

/* ===== Документы ===== */

async function loadDocs() {
  if (!state.cur) return;
  clearTimeout(state.docsTimer);
  let docs;
  try { docs = await api(`/collections/${state.cur.slug}/documents`); }
  catch { return; }
  renderDocs(docs);
  if (docs.some(d => IN_PROGRESS.includes(d.status))) {
    state.docsTimer = setTimeout(loadDocs, 4000);
  }
}

/**
 * Документ из последнего загруженного списка панели (для имени при удалении).
 */
function docsById(id) {
  return state.docs.find(d => String(d.id) === String(id));
}

function renderDocs(docs) {
  state.docs = docs;
  const total = docs.length;
  const ready = docs.filter(d => d.status === 'ready').length;
  $('#docPanelCount').textContent = total ? `· ${ready} / ${total}` : '';
  const list = $('#docList');
  if (!total) {
    list.innerHTML = '<div class="doc-empty">Пока нет документов — загрузите первый файл, ассистент начнёт отвечать после индексации.</div>';
    state.readyDocs = [];
    maybeRefreshEmpty();
    return;
  }
  list.innerHTML = docs.map(d => `
    <div class="doc-item">
      <span class="doc-name" ${d.status === 'failed' && d.error ? `title="${esc(d.error)}"` : ''}>${esc(d.original_name)}</span>
      <span class="doc-chunks">${d.status === 'ready' ? plural(d.chunks_count, 'фрагмент', 'фрагмента', 'фрагментов') : `v${d.version}`}</span>
      <span class="doc-status ${STATUS_CLASS[d.status] || ''}">${STATUS_LABEL[d.status] || d.status}</span>
      <button class="doc-repl" type="button" data-replace="${d.id}" title="Заменить файл новой версией">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 2v6h-6M3 12a9 9 0 0 1 15-6.7L21 8M3 22v-6h6M21 12a9 9 0 0 1-15 6.7L3 16"/></svg>
      </button>
      <button class="doc-del" type="button" data-del="${d.id}" title="Удалить документ и его фрагменты">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6M10 11v6M14 11v6"/></svg>
      </button>
    </div>`).join('');
  state.readyDocs = docs.filter(d => d.status === 'ready');
  maybeRefreshEmpty();
}

async function uploadFiles(fileList) {
  if (!fileList.length) return;
  const msg = $('#docMsg');
  msg.hidden = false;
  msg.className = 'doc-msg';
  msg.textContent = fileList.length === 1 ? 'Загружаем файл…' : `Загружаем ${fileList.length} файла(ов)…`;
  const errors = [];
  for (const file of fileList) {
    const body = new FormData();
    body.append('file', file);
    try { await api(`/collections/${state.cur.slug}/documents`, { method: 'POST', body }); }
    catch (e) { errors.push(`${file.name}: ${e.message}`); }
  }
  if (errors.length) {
    msg.className = 'doc-msg is-error';
    msg.textContent = errors.join(' · ');
  } else {
    msg.className = 'doc-msg is-ok';
    msg.textContent = fileList.length === 1 ? 'Документ загружен, обработка в очереди.' : 'Документы загружены, обработка в очереди.';
  }
  await refreshCollections();
  await loadDocs();
}

async function deleteDocument(id, name) {
  if (!confirm(`Удалить документ «${name}»? Его фрагменты уйдут из поиска, старые диалоги останутся с источниками.`)) return;
  try {
    await api(`/collections/${state.cur.slug}/documents/${id}`, { method: 'DELETE' });
    $('#docMsg').hidden = true;
  } catch (e) {
    const msg = $('#docMsg');
    msg.hidden = false;
    msg.className = 'doc-msg is-error';
    msg.textContent = e.message;
  }
  await refreshCollections();
  await loadDocs();
}

/**
 * Замена файла документа: тот же документ, новая версия (кнопка ↻ в карточке).
 */
async function replaceDocument(id, file) {
  const msg = $('#docMsg');
  msg.hidden = false;
  msg.className = 'doc-msg';
  msg.textContent = `Заменяем «${file.name}»…`;
  const body = new FormData();
  body.append('file', file);
  try {
    await api(`/collections/${state.cur.slug}/documents/${id}/replace`, { method: 'POST', body });
    msg.className = 'doc-msg is-ok';
    msg.textContent = 'Файл заменён, переиндексация в очереди.';
  } catch (e) {
    msg.className = 'doc-msg is-error';
    msg.textContent = e.message;
  }
  await refreshCollections();
  await loadDocs();
}

async function refreshCollections() {
  try { state.collections = await api('/collections'); }
  catch { return; }
  state.cur = state.collections.find(c => state.cur && c.id === state.cur.id) || state.cur;
  renderSidebar();
  renderHead();
}

/* ===== История и пустое состояние ===== */

/**
 * Список диалогов базы для сайдбара (активный подсвечен).
 */
async function loadSessions() {
  if (!state.cur) return;
  let list = [];
  try { list = await api(`/collections/${state.cur.slug}/sessions`); }
  catch { return; }
  $('#dialogList').innerHTML = list.map(s => `
    <button class="side-btn side-dialog ${s.session_id === sessionId ? 'is-active' : ''}" data-dialog="${s.session_id}" title="${esc(s.title || 'Диалог')}">
      <span class="dlg-name">${esc(s.title || 'Без названия')}</span>
      <span class="side-count">${s.messages_count}</span>
      <span class="dlg-del" data-dialog-del="${s.session_id}" data-title="${esc(s.title || 'Без названия')}" title="Удалить диалог" role="button">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6M10 11v6M14 11v6"/></svg>
      </span>
    </button>`).join('');
}

/**
 * Удалить диалог: реплики сессии уходят из истории; если удалили текущий —
 * начинаем новый чистый диалог.
 */
async function deleteDialog(id, title) {
  if (!confirm(`Удалить диалог «${title}»? Его вопросы и ответы исчезнут навсегда.`)) return;
  try { await api(`/collections/${state.cur.slug}/sessions/${id}`, { method: 'DELETE' }); }
  catch (e) { alert(e.message); return; }
  if (id === sessionId) {
    sessionId = crypto.randomUUID();
    sessionStorage.setItem('kb.session', sessionId);
    renderEmpty();
  }
  loadSessions();
}

async function loadHistory() {
  let history = [];
  try { history = await api(`/collections/${state.cur.slug}/messages?session_id=${encodeURIComponent(sessionId)}`); }
  catch { /* без истории продолжаем с чистого экрана */ }
  if (history.length) { renderHistory(history); } else { renderEmpty(); }
}

function renderHistory(history) {
  for (const m of history) {
    if (!m.answer) continue; // ошибки LLM в истории не показываем
    addMsg(`
      <div class="msg">
        <div class="msg-who"><div class="avatar">Я</div><span>Вы</span></div>
        <div class="msg-q"></div>
      </div>`).querySelector('.msg-q').textContent = m.question;
    renderAnswer(m);
  }
}

function maybeRefreshEmpty() {
  if (!messages.querySelector('.msg') && messages.querySelector('.empty')) renderEmpty();
}

function renderEmpty() {
  const suggests = state.readyDocs.slice(0, 3).map(d => {
    const name = d.original_name.replace(/\.(pdf|docx|md|txt|html|htm)$/i, '');
    return { q: `Что говорится в документе «${name}» про главные правила?` };
  });
  messages.innerHTML = `
    <div class="empty">
      <h2>Что уточнить?</h2>
      <p>${suggests.length ? 'Начните с типового вопроса по документу базы или напишите свой.' : 'Напишите вопрос — ассистент ответит по документам этой базы.'}</p>
      <div class="suggest">
        ${suggests.map(s => `
          <button class="suggest-btn" data-prompt="${esc(s.q)}">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18h6M10 22h4M12 2a7 7 0 0 0-4 12.7V17h8v-2.3A7 7 0 0 0 12 2z"/></svg>
            <span class="q">${esc(s.q)}</span>
          </button>`).join('')}
      </div>
    </div>`;
}

/* ===== Чат ===== */

async function ask(text) {
  if (state.busy || !text.trim() || !state.cur) return;
  state.busy = true; sendBtn.disabled = true;
  messages.querySelector('.empty')?.remove();

  addMsg(`
    <div class="msg">
      <div class="msg-who"><div class="avatar">Я</div><span>Вы</span></div>
      <div class="msg-q"></div>
    </div>`).querySelector('.msg-q').textContent = text.trim();

  input.value = ''; updateCounter(); input.focus();

  const skl = addMsg(`
    <div class="msg">
      <div class="msg-who"><div class="avatar">Б</div><span>Ассистент</span></div>
      <div class="skl">
        <div class="skl-line"></div><div class="skl-line"></div><div class="skl-line"></div>
        <div class="skl-note">Ищу в ${state.cur.documents_count} ${plural(state.cur.documents_count, 'документе', 'документах', 'документах')}…</div>
      </div>
    </div>`);

  try {
    const answer = await api(`/collections/${state.cur.slug}/ask`, {
      method: 'POST',
      body: JSON.stringify({ question: text.trim(), session_id: sessionId }),
    });
    skl.remove();
    renderAnswer(answer);
  } catch (e) {
    skl.remove();
    renderError(text.trim(), e.message);
  } finally {
    state.busy = false;
    sendBtn.disabled = !input.value.trim();
    loadSessions();
  }
}

function renderAnswer(m) {
  const sources = (m.sources || []).map(s => `
    <span class="src-chip" title="${esc(s.label)}">
      <span class="dot"></span>${esc(s.label)} · <span class="score">${Math.round((s.score || 0) * 100)}%</span>
    </span>`).join('');

  const fb = m.id ? `
    <div class="fb" data-msg="${m.id}">
      <div class="fb-row">
        <span class="fb-label">Ответ полезен?</span>
        <button class="fb-btn" type="button" data-vote="1" title="Полезно">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 10v12"/><path d="M15 5.88 14 10h5.83a2 2 0 0 1 1.92 2.56l-2.33 8A2 2 0 0 1 17.5 22H4a2 2 0 0 1-2-2v-8a2 2 0 0 1 2-2h2.76a2 2 0 0 0 1.79-1.11L12 2a3.13 3.13 0 0 1 3 3.88Z"/></svg>
        </button>
        <button class="fb-btn" type="button" data-vote="-1" title="Неточно или неполно">
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 14V2"/><path d="M9 18.12 10 14H4.17a2 2 0 0 1-1.92-2.56l2.33-8A2 2 0 0 1 6.5 2H20a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2h-2.76a2 2 0 0 0-1.79 1.11L12 22a3.13 3.13 0 0 1-3-3.88Z"/></svg>
        </button>
        <span class="fb-note" aria-live="polite"></span>
      </div>
      <div class="fb-form">
        <textarea class="fb-comment" rows="2" maxlength="2000" placeholder="Что именно не так? (необязательно)"></textarea>
        <button class="fb-send" type="button" data-fb-send>Отправить</button>
      </div>
    </div>` : '';

  const el = addMsg(`
    <div class="msg">
      <div class="msg-who">
        <div class="avatar">Б</div><span>Ассистент</span>
        ${m.is_verified ? '<span class="verified-badge">✓ Проверенный ответ</span>' : ''}
      </div>
      <div class="msg-a ${m.is_verified ? 'verified' : 'plain'}${m.low_confidence ? ' is-low' : ''}"></div>
      ${sources ? `<div class="sources"><div class="sources-label">Источники</div>${sources}</div>` : ''}
      ${fb}
    </div>`);

  const body = el.querySelector('.msg-a');
  if (m.is_verified) { body.innerHTML = m.answer; } // HTML куратора, доверенный контент
  else { body.textContent = m.answer; }
}

/* ===== Фидбек на ответы ===== */

/**
 * Клик по 👍 уходит сразу; 👎 сначала разворачивает комментарий.
 */
function onVote(btn) {
  const bar = btn.closest('.fb');
  if (!bar || bar.classList.contains('is-done') || bar.classList.contains('is-open')) return;
  if (btn.dataset.vote === '1') {
    sendFeedback(bar, 1, null, btn);
    return;
  }
  bar.classList.add('is-open');
  bar.querySelector('.fb-comment').focus();
}

/**
 * Отправить отзыв на ответ: 👍/👎 с необязательным комментарием.
 * После успеха подсвечивается только выбранная кнопка.
 */
async function sendFeedback(bar, vote, comment, pickedBtn) {
  const note = bar.querySelector('.fb-note');
  note.textContent = 'Отправляем…';
  try {
    await api(`/collections/${state.cur.slug}/messages/${bar.dataset.msg}/feedback`, {
      method: 'POST',
      body: JSON.stringify({ vote, comment: comment || undefined }),
    });
    (pickedBtn || bar.querySelector(`[data-vote="${vote}"]`)).classList.add('is-picked');
    bar.classList.add('is-done');
    bar.classList.remove('is-open');
    note.textContent = vote === 1 ? 'Спасибо за отзыв!' : 'Отправлено куратору — спасибо!';
  } catch (e) {
    note.textContent = e.message;
  }
}

function renderError(text, message) {
  const el = addMsg(`
    <div class="msg">
      <div class="msg-who"><div class="avatar" style="background:#dd5b00">!</div><span>Ассистент</span></div>
      <div class="msg-e">
        <p></p>
        <button class="retry-btn" type="button">Повторить</button>
      </div>
    </div>`);
  el.querySelector('p').textContent = `Не удалось получить ответ: ${message}`;
  el.querySelector('.retry-btn').addEventListener('click', () => {
    el.closest('.msg').remove();
    ask(text);
  });
}

/* ===== Ввод ===== */

function updateCounter() {
  const len = input.value.length;
  counter.textContent = `${len} / 2000`;
  counter.classList.toggle('warn', len > 1800);
}
input.addEventListener('input', () => {
  updateCounter();
  input.style.height = 'auto';
  input.style.height = Math.min(input.scrollHeight, 160) + 'px';
  if (!state.busy) sendBtn.disabled = !input.value.trim();
});
input.addEventListener('keydown', e => {
  if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask(input.value); }
});
sendBtn.addEventListener('click', () => ask(input.value));

/* ===== Навигация ===== */

function select(c) {
  state.cur = c;
  if (c) location.hash = c.slug;
  renderSidebar();
  renderHead();
  messages.innerHTML = '';
  state.readyDocs = [];
  $('#docMsg').hidden = true;
  loadHistory();
  loadDocs();
  loadSessions();
}

document.addEventListener('click', e => {
  const voteBtn = e.target.closest('[data-vote]');
  if (voteBtn) { onVote(voteBtn); return; }
  const fbSend = e.target.closest('[data-fb-send]');
  if (fbSend) {
    const bar = fbSend.closest('.fb');
    sendFeedback(bar, -1, bar.querySelector('.fb-comment').value.trim());
    return;
  }
  const dlgDel = e.target.closest('[data-dialog-del]');
  if (dlgDel) {
    deleteDialog(dlgDel.dataset.dialogDel, dlgDel.dataset.title);
    return;
  }
  const dlg = e.target.closest('[data-dialog]');
  if (dlg) {
    if (dlg.dataset.dialog !== sessionId) {
      sessionId = dlg.dataset.dialog;
      sessionStorage.setItem('kb.session', sessionId);
      messages.innerHTML = '';
      loadHistory();
      loadSessions();
      scroll.scrollTop = 0;
    }
    return;
  }
  const del = e.target.closest('[data-del]');
  if (del) {
    const item = docsById(del.dataset.del);
    deleteDocument(del.dataset.del, item ? item.original_name : 'документ');
    return;
  }
  const repl = e.target.closest('[data-replace]');
  if (repl) {
    const input = $('#docReplace');
    input.dataset.docId = repl.dataset.replace;
    input.value = '';
    input.click();
    return;
  }
  const collBtn = e.target.closest('[data-coll]');
  if (collBtn) {
    const c = state.collections.find(x => x.slug === collBtn.dataset.coll);
    if (c && (!state.cur || c.id !== state.cur.id)) { select(c); scroll.scrollTop = 0; }
    return;
  }
  const pr = e.target.closest('[data-prompt]');
  if (pr) { ask(pr.dataset.prompt); return; }
  if (e.target.closest('#newDialog')) {
    sessionId = crypto.randomUUID();
    sessionStorage.setItem('kb.session', sessionId);
    renderEmpty();
    loadSessions();
    scroll.scrollTop = 0;
  }
});

$('#docFile').addEventListener('change', e => {
  uploadFiles([...e.target.files]);
  e.target.value = '';
});

$('#docReplace').addEventListener('change', e => {
  const [file] = e.target.files;
  const docId = e.target.dataset.docId;
  if (file && docId && state.cur) replaceDocument(docId, file);
  e.target.value = '';
});

/* ===== Старт ===== */

(async () => {
  try { state.collections = await api('/collections'); }
  catch { state.collections = []; }
  $('#collList').innerHTML = state.collections.length
    ? ''
    : '<div class="side-loading">Баз ещё нет — создайте первую через сиды или CLI.</div>';
  const fromHash = state.collections.find(c => c.slug === decodeURIComponent(location.hash.slice(1)));
  if (fromHash || state.collections.length) select(fromHash || state.collections[0]);
  input.focus();
})();
