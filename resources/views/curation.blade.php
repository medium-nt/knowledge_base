<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Куратор · База знаний</title>
<link rel="preload" href="{{ asset('css/app.css') }}" as="style">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="{{ asset('css/app.css') }}">
</head>
<body class="cur-body">
<div class="cur-app">

  <header class="cur-head">
    <a class="cur-back" href="/">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5M12 19l-7-7 7-7"/></svg>
      <span>К чату</span>
    </a>
    <div class="cur-title">
      <div class="ws-mark">Б</div>
      <div>
        <div class="cur-name">Куратор базы знаний</div>
        <div class="cur-sub">Проблемные ответы → проверенные ответы</div>
      </div>
    </div>
    <label class="cur-select">
      <span>База</span>
      <select id="collectionSelect"></select>
    </label>
    <div class="top-user">
      @role('admin')
      <a class="top-link" href="/users">Пользователи</a>
      @endrole
      <span class="top-user-name">{{ auth()->user()->name }}</span>
      <form method="post" action="{{ route('logout') }}">
        @csrf
        <button class="top-link" type="submit">Выйти</button>
      </form>
    </div>
  </header>

  <nav class="tabs" aria-label="Разделы куратора">
    <button class="tab is-active" data-tab="triage" type="button">
      Триаж <span class="tab-count" id="triageCount"></span>
    </button>
    <button class="tab" data-tab="corrections" type="button">
      Проверенные ответы <span class="tab-count" id="corrCount"></span>
    </button>
    <button class="tab" data-tab="bases" type="button">
      Базы знаний <span class="tab-count" id="basesCount"></span>
    </button>
  </nav>

  <main class="cur-main">
    <section class="pane" id="triagePane">
      <div class="pane-hint">Сюда попадают ответы с 👎 и авто-флаги низкой релевантности.
        «В проверенные» — создать эталонный ответ на этот вопрос, «Отклонить» — убрать шум из очереди.</div>
      <div id="triageList" class="cards"></div>
    </section>

    <section class="pane" id="correctionsPane" hidden>
      <div class="pane-head">
        <button class="btn" id="corrNew" type="button">+ Новый проверенный ответ</button>
      </div>
      <div class="pane-hint">Активный проверенный ответ отдаётся на семантически совпадающий вопрос
        до поиска по документам и помечается бейджем «Проверенный ответ».</div>
      <div id="corrList" class="cards"></div>
    </section>

    <section class="pane" id="basesPane" hidden>
      <div class="pane-head">
        <button class="btn" id="baseNew" type="button">+ Новая база</button>
      </div>
      <div class="pane-hint">База — изолированный набор документов и проверенных ответов.
        Документы загружаются в панели «Документы» на странице чата.
        Удаление базы убирает её документы и проверенные ответы; диалоги сохраняются.</div>
      <div id="baseList" class="cards"></div>
    </section>

    <form class="corr-form" id="corrForm" hidden>
      <h3 id="corrFormTitle">Новый проверенный ответ</h3>
      <input type="hidden" id="corrId">
      <input type="hidden" id="corrFeedback">
      <label class="field">
        <span>Канонический вопрос</span>
        <input id="corrQuestion" maxlength="2000" required placeholder="Например: Как оформить отпуск?">
      </label>
      <label class="field">
        <span>Переформулировки (через запятую)</span>
        <input id="corrAliases" placeholder="заявление на отпуск, отпускные документы">
      </label>
      <div class="field">
        <span>Ответ</span>
        <div class="wysiwyg">
          <div class="wys-toolbar" role="toolbar" aria-label="Форматирование ответа">
            <button type="button" data-cmd="bold" title="Полужирный"><b>Ж</b></button>
            <button type="button" data-cmd="italic" title="Курсив"><i>К</i></button>
            <span class="wys-sep"></span>
            <button type="button" data-cmd="insertUnorderedList" title="Маркированный список">• Список</button>
            <button type="button" data-cmd="insertOrderedList" title="Нумерованный список">1. Список</button>
            <span class="wys-sep"></span>
            <button type="button" data-cmd="removeFormat" title="Убрать форматирование">✕ Формат</button>
          </div>
          <div class="wys-area" id="corrAnswer" contenteditable="true" role="textbox"
            aria-multiline="true" aria-label="Текст ответа"
            data-placeholder="Точный ответ куратора. Переносы строк сохраняются, списки — кнопками выше."></div>
        </div>
      </div>
      <label class="check">
        <input type="checkbox" id="corrActive" checked>
        <span>Активен — отдаётся на совпадающие вопросы</span>
      </label>
      <div class="form-actions">
        <button class="btn" type="button" id="corrSave">Сохранить</button>
        <button class="btn-ghost" type="button" id="corrCancel">Отмена</button>
      </div>
      <p class="form-note">Совпадение семантическое (порог 0.92) — канонический вопрос эмбеддится при сохранении.</p>
    </form>

    <form class="corr-form" id="baseForm" hidden>
      <h3 id="baseFormTitle">Новая база знаний</h3>
      <input type="hidden" id="baseId">
      <label class="field">
        <span>Название</span>
        <input id="baseName" maxlength="200" required placeholder="Например: Регламенты компаний">
      </label>
      <label class="field">
        <span>Описание — подзаголовок в чате</span>
        <input id="baseDescription" maxlength="1000" placeholder="О чём эта база">
      </label>
      <label class="field">
        <span>Системный промпт — инструкция ассистенту (необязательно)</span>
        <textarea id="basePrompt" rows="3" maxlength="4000" placeholder="Тон, ограничения, формат ответов"></textarea>
      </label>
      <div class="form-actions">
        <button class="btn" type="button" id="baseSave">Сохранить</button>
        <button class="btn-ghost" type="button" id="baseCancel">Отмена</button>
      </div>
      <p class="form-note">Адрес базы (slug) создаётся из названия и не меняется при переименовании.</p>
    </form>
  </main>
</div>

<script src="{{ asset('js/curation.js') }}" defer></script>
</body>
</html>
