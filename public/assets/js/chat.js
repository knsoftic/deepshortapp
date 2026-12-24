/* Live chat: shows the conversation, sends messages and checks for new ones every few seconds. */
(() => {
    const root = document.querySelector('[data-chat]');
    if (!root) return;

    const list = root.querySelector('[data-feed-list]');
    const empty = root.querySelector('[data-empty]');
    const form = root.querySelector('[data-compose]');
    const box = form.querySelector('textarea');
    const error = root.querySelector('[data-chat-error]');
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';
    let last = 0;
    let timer = null;
    let busy = false;

    const bubble = (m) => {
        if (list.querySelector(`[data-id="${m.id}"]`)) return;
        const item = document.createElement('div');
        item.className = 'chat-msg ' + (m.mine ? 'is-mine' : 'is-theirs');
        item.dataset.id = m.id;
        const text = document.createElement('p');
        text.textContent = m.body; // text only, never HTML
        const meta = document.createElement('small');
        meta.textContent = (m.by ? m.by + ' · ' : '') + m.time;
        item.append(text, meta);
        list.append(item);
        last = Math.max(last, m.id);
        if (empty) empty.hidden = true;
    };
    const scrollDown = () => { list.scrollTop = list.scrollHeight; };
    const showError = (msg) => { error.textContent = msg; error.hidden = !msg; };

    try { JSON.parse(document.getElementById('chat-initial').textContent).forEach(bubble); } catch (e) { /* empty */ }
    scrollDown();

    const poll = async () => {
        if (document.hidden) return;
        try {
            const res = await fetch(`${root.dataset.feed}?after=${last}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (!res.ok) return;
            const data = await res.json();
            const near = list.scrollHeight - list.scrollTop - list.clientHeight < 80;
            data.messages.forEach(bubble);
            if (data.messages.length && near) scrollDown();
        } catch (e) { /* offline: try again next time */ }
    };
    const start = () => { clearInterval(timer); timer = setInterval(poll, 5000); };
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { poll(); start(); } });
    start();

    const grow = () => { box.style.height = 'auto'; box.style.height = Math.min(box.scrollHeight, 140) + 'px'; };
    box.addEventListener('input', grow);
    box.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey && window.matchMedia('(hover: hover)').matches) {
            e.preventDefault();
            form.requestSubmit();
        }
    });

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const body = box.value.trim();
        if (!body || busy) return;
        busy = true;
        showError('');
        try {
            const res = await fetch(root.dataset.send, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token },
                body: JSON.stringify({ body }),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) throw new Error(res.status === 429 ? 'Too many messages. Wait a minute.' : (data.message || 'Could not send. Try again.'));
            bubble(data.message);
            box.value = '';
            grow();
            scrollDown();
        } catch (err) {
            showError(err.message);
        } finally {
            busy = false;
        }
    });
})();
