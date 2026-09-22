/* «База знаний», страница «ИИ-подключение» (admin): черновики LLM и
   эмбеддера, живая проверка реальным запросом, сохранение; смена эмбеддера
   запускает переиндексацию с прогрессом. Vanilla JS, без сборки. */
'use strict';

const $ = s => document.querySelector(s);

function esc(s) {
  return String(s).replace(/[&<>"']/g, ch => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]));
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

/* ===== Черновики форм ===== */

function draft(prefix) {
  const body = {
    driver: $(`#${prefix}Driver`).value,
    model: $(`#${prefix}Model`).value.trim(),
  };
  const key = $(`#${prefix}Key`).value.trim();
  const url = $(`#${prefix}Url`).value.trim();
  if (key) body.api_key = key;
  if (url) body.base_url = url;
  return body;
}

function showResult(id, ok, html) {
  const box = $(id);
  box.hidden = false;
  box.className = `ai-result ${ok ? 'is-ok' : 'is-err'}`;
  box.innerHTML = html;
}

async function probe(kind) {
  const prefix = kind === 'llm' ? 'llm' : 'emb';
  const body = draft(prefix);
  if (!body.model) { alert('Укажите модель.'); $(`#${prefix}Model`).focus(); return; }
  showResult(`#${prefix}Result`, false, 'Проверяем…');
  try {
    const r = await api(`/ai/test-${kind}`, { method: 'POST', body: JSON.stringify(body) });
    showResult(`#${prefix}Result`, true,
      `✓ Работает: ${esc(r.model)} · ${r.latency_ms} мс` +
      (kind === 'llm' ? ` · токенов: ${r.tokens_total}` : ` · размерность: ${r.dimension}`));
  } catch (e) {
    showResult(`#${prefix}Result`, false, `✕ ${esc(e.message)}`);
  }
}

/* ===== Сохранение ===== */

let chunksCount = 0;

async function saveLlm() {
  const body = draft('llm');
  if (!body.model) { alert('Укажите модель.'); return; }
  try {
    await api('/ai/llm', { method: 'PUT', body: JSON.stringify(body) });
    showResult('#llmResult', true, '✓ Сохранено — чат уже использует новый провайдер.');
    $('#llmKey').value = '';
  } catch (e) {
    showResult('#llmResult', false, `✕ ${esc(e.message)}`);
  }
}

async function saveEmbedding() {
  const body = draft('emb');
  if (!body.model) { alert('Укажите модель.'); return; }
  if (!confirm(`Сменить модель эмбеддингов и переиндексировать базу?\n\nОбъём работ: ${chunksCount} фрагмент(ов) пересчитается новой моделью. До завершения чат отвечает по старому индексу; загрузка документов приостановлена. Продолжаем?`)) return;
  const btn = $('#embSave');
  btn.disabled = true;
  try {
    await api('/ai/embedding', { method: 'PUT', body: JSON.stringify(body) });
    $('#embKey').value = '';
    showResult('#embResult', true, '✓ Сохранено (модель не изменилась — переиндексация не требуется).');
  } catch (e) {
    showResult('#embResult', false, `✕ ${esc(e.message)}`);
  } finally {
    btn.disabled = false;
    renderReindex(await status());
  }
}

/* ===== Переиндексация ===== */

let pollTimer = null;

async function status() {
  try { return await api('/ai/reindex'); }
  catch { return { status: 'idle' }; }
}

async function renderReindex(state) {
  const box = $('#reindexBox');
  const bar = $('#reindexBar');
  const note = $('#reindexNote');
  const running = state.status === 'running';
  $('#embSave').disabled = running;

  if (state.status === 'idle') { box.hidden = true; stopPoll(); return; }

  box.hidden = false;
  const total = state.total || 0;
  const done = state.done || 0;
  if (running) {
    bar.style.width = `${total ? Math.round((done / total) * 100) : 0}%`;
    note.textContent = `${done} / ${total} фрагментов — чат отвечает по старому индексу`;
    startPoll();
  } else if (state.status === 'done') {
    bar.style.width = '100%';
    bar.classList.add('is-done');
    note.textContent = `Готово: ${done} фрагментов пересчитаны, активна новая модель.`;
    stopPoll();
  } else if (state.status === 'failed') {
    bar.classList.add('is-failed');
    note.textContent = `Сбой: ${state.message || 'неизвестная ошибка'}. База осталась на прежней модели.`;
    stopPoll();
  }
}

function startPoll() {
  if (pollTimer) return;
  pollTimer = setInterval(async () => {
    const state = await status();
    await renderReindex(state);
    if (state.status !== 'running') stopPoll();
  }, 3000);
}

function stopPoll() {
  clearInterval(pollTimer);
  pollTimer = null;
}

/* ===== Инициализация ===== */

function applyDriver(prefix) {
  const isCompat = $(`#${prefix}Driver`).value === 'openai-compatible';
  $(`#${prefix}Url`).closest('.ai-url-field').style.display = isCompat ? '' : 'none';
}

async function init() {
  const data = await api('/ai/settings');
  chunksCount = data.chunks_count || 0;
  $('#llmDriver').value = data.llm.driver || 'gigachat';
  $('#llmModel').value = data.llm.model || '';
  $('#llmUrl').value = data.llm.base_url || '';
  $('#llmKey').placeholder = data.llm.has_api_key ? 'Сохранён — оставьте пустым, чтобы не менять' : 'Вставьте API-ключ';
  $('#embDriver').value = data.embedding.driver || 'gigachat';
  $('#embModel').value = data.embedding.model || '';
  $('#embUrl').value = data.embedding.base_url || '';
  $('#embKey').placeholder = data.embedding.has_api_key ? 'Сохранён — оставьте пустым, чтобы не менять' : 'Вставьте API-ключ';

  applyDriver('llm');
  applyDriver('emb');
  await renderReindex(data.reindex || { status: 'idle' });
}

document.addEventListener('click', e => {
  if (e.target.closest('#llmTest')) { probe('llm'); return; }
  if (e.target.closest('#llmSave')) { saveLlm(); return; }
  if (e.target.closest('#embTest')) { probe('embedding'); return; }
  if (e.target.closest('#embSave')) { saveEmbedding(); return; }
});

$('#llmDriver').addEventListener('change', () => applyDriver('llm'));
$('#embDriver').addEventListener('change', () => applyDriver('emb'));

init().catch(() => showResult('#llmResult', false, 'Не удалось загрузить настройки.'));
