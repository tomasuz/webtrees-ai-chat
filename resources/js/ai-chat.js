/**
 * webtrees AI chat - browser side.
 *
 * The conversation is kept in sessionStorage (per browser tab) and the whole
 * recent history is sent with each question.  The server returns the answer
 * as text (kept for the history) and as HTML rendered by webtrees' own
 * Markdown renderer, which escapes any HTML and turns @I123@ into links.
 */
(function () {
  'use strict';

  const root = document.getElementById('ai-chat');
  if (!root) {
    return;
  }

  const log = root.querySelector('.ai-chat-log');
  const form = root.querySelector('.ai-chat-form');
  const textarea = form.querySelector('textarea');
  const sendButton = form.querySelector('button[type=submit]');
  const clearButton = root.querySelector('.ai-chat-clear');
  const storageKey = root.dataset.storageKey;
  const csrfMeta = document.querySelector('meta[name=csrf]');
  const csrf = csrfMeta ? csrfMeta.content : '';
  const MAX_STORED = 40;

  // Identifies the conversation in the server log; a new one for "New conversation".
  function newConversationId () {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return window.crypto.randomUUID();
    }
    return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
      const r = Math.random() * 16 | 0;
      return (c === 'x' ? r : (r & 0x3 | 0x8)).toString(16);
    });
  }

  let conversationId = sessionStorage.getItem(storageKey + '-id') || newConversationId();
  sessionStorage.setItem(storageKey + '-id', conversationId);

  let history = [];
  try {
    history = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
    if (!Array.isArray(history)) {
      history = [];
    }
  } catch (e) {
    history = [];
  }

  function save () {
    try {
      sessionStorage.setItem(storageKey, JSON.stringify(history.slice(-MAX_STORED)));
    } catch (e) {
      // Storage full or disabled - the chat still works for this page.
    }
  }

  function addMessage (role, content, isHtml) {
    const div = document.createElement('div');
    div.className = 'ai-chat-msg ai-chat-' + role;
    if (isHtml) {
      div.innerHTML = content;
    } else {
      div.textContent = content;
    }
    log.appendChild(div);
    div.scrollIntoView({ block: 'nearest' });
    return div;
  }

  // Tool calls, shown to administrators only (the server sends them only to them).
  function traceElement (trace) {
    const details = document.createElement('details');
    details.className = 'ai-chat-trace';
    const summary = document.createElement('summary');
    summary.textContent = root.dataset.toolsLabel + ' (' + trace.length + ')';
    details.appendChild(summary);
    trace.forEach(function (t) {
      const pre = document.createElement('pre');
      pre.textContent = t.tool + ' ' + JSON.stringify(t.arguments) + '\n→ ' + t.result;
      details.appendChild(pre);
    });
    return details;
  }

  history.forEach(function (m) {
    if (m.role === 'user') {
      addMessage('user', m.content, false);
    } else {
      addMessage('assistant', m.html || m.content, Boolean(m.html));
    }
  });

  async function ask (question) {
    addMessage('user', question, false);
    const pending = addMessage('assistant', root.dataset.thinking, false);
    pending.classList.add('ai-chat-pending');
    sendButton.disabled = true;

    const messages = history
      .map(function (m) { return { role: m.role, content: m.content }; })
      .concat([{ role: 'user', content: question }]);

    const body = new URLSearchParams();
    body.set('_csrf', csrf);
    body.set('messages', JSON.stringify(messages));
    body.set('focus', root.dataset.focus || '');
    body.set('conversation', conversationId);

    try {
      const response = await fetch(root.dataset.askUrl, {
        method: 'POST',
        body: body,
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
      });

      let data;
      try {
        data = await response.json();
      } catch (e) {
        data = { error: response.status + ' ' + response.statusText };
      }

      if (!response.ok || data.error) {
        throw new Error(data.error || (response.status + ' ' + response.statusText));
      }

      pending.classList.remove('ai-chat-pending');
      pending.innerHTML = data.html;
      if (Array.isArray(data.trace) && data.trace.length > 0) {
        pending.appendChild(traceElement(data.trace));
      }
      history.push({ role: 'user', content: question });
      history.push({ role: 'assistant', content: data.text, html: data.html });
      save();
    } catch (e) {
      pending.classList.remove('ai-chat-pending');
      pending.classList.add('ai-chat-error');
      pending.textContent = root.dataset.error + ': ' + e.message;
    } finally {
      sendButton.disabled = false;
      textarea.focus();
    }
  }

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    const question = textarea.value.trim();
    if (question === '' || sendButton.disabled) {
      return;
    }
    textarea.value = '';
    ask(question);
  });

  // Enter sends, Shift+Enter makes a new line.
  textarea.addEventListener('keydown', function (event) {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
      event.preventDefault();
      form.requestSubmit();
    }
  });

  clearButton.addEventListener('click', function () {
    history = [];
    sessionStorage.removeItem(storageKey);
    conversationId = newConversationId();
    sessionStorage.setItem(storageKey + '-id', conversationId);
    log.replaceChildren();
    textarea.focus();
  });
})();
