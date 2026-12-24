/* Live chat: shows the conversation, checks for new messages every few seconds and sends
   text, one picture (with an optional caption) or a voice note. Nothing from the server is
   ever inserted as HTML: text goes in with textContent, files only through our own chat URLs. */
(() => {
    const root = document.querySelector('[data-chat]');
    if (!root) return;

    const $ = (sel) => root.querySelector(sel);
    const list = $('[data-feed-list]');
    const empty = $('[data-empty]');
    const form = $('[data-compose]');
    const box = form.querySelector('textarea');
    const sendButton = $('[data-send-button]');
    const micButton = $('[data-mic]');
    const picker = $('[data-image-pick]');
    const attach = $('[data-attach-preview]');
    const attachImg = $('[data-attach-img]');
    const recorderBar = $('[data-recorder]');
    const recTime = $('[data-rec-time]');
    const error = $('[data-chat-error]');
    const viewer = $('[data-viewer]');
    const viewerImg = $('[data-viewer-img]');
    const icons = $('[data-chat-icons]');
    const token = document.querySelector('meta[name="csrf-token"]')?.content || '';

    const MAX_IMAGE = 10 * 1024 * 1024;
    const MAX_SECONDS = 120;
    let last = 0;
    let timer = null;
    let busy = false;
    let picked = null;      // picture waiting to be sent
    let playing = null;     // the voice note that is playing now

    const icon = (name) => icons.content.querySelector(`[data-i="${name}"] svg`).cloneNode(true);
    const clock = (s) => { s = Math.max(0, Math.round(s || 0)); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); };
    const showError = (msg) => { error.textContent = msg; error.hidden = !msg; };
    const scrollDown = () => { list.scrollTop = list.scrollHeight; };
    const sameOrigin = (url) => { try { return new URL(url, location.href).origin === location.origin; } catch (e) { return false; } };

    /* ---------- Showing messages ---------- */

    const voicePlayer = (m) => {
        const wrap = document.createElement('div');
        wrap.className = 'chat-voice';
        const play = document.createElement('button');
        play.type = 'button';
        play.className = 'chat-play';
        play.setAttribute('aria-label', 'Play voice message');
        play.append(icon('play'));
        const bar = document.createElement('span');
        bar.className = 'chat-voice-bar';
        const fill = document.createElement('span');
        bar.append(fill);
        const time = document.createElement('small');
        time.textContent = clock(m.duration);
        wrap.append(play, bar, time);

        let audio = null;
        const total = () => (audio && Number.isFinite(audio.duration) && audio.duration > 0 ? audio.duration : (m.duration || 1));
        const setIcon = (name, label) => { play.replaceChildren(icon(name)); play.setAttribute('aria-label', label); };

        play.addEventListener('click', () => {
            if (!audio) {
                audio = new Audio(m.file);
                audio.preload = 'auto';
                audio.addEventListener('play', () => setIcon('pause', 'Pause voice message'));
                audio.addEventListener('pause', () => setIcon('play', 'Play voice message'));
                audio.addEventListener('timeupdate', () => {
                    fill.style.width = Math.min(100, (audio.currentTime / total()) * 100) + '%';
                    time.textContent = clock(audio.currentTime);
                });
                audio.addEventListener('ended', () => { fill.style.width = '0%'; time.textContent = clock(m.duration); });
                audio.addEventListener('error', () => showError('This voice message could not be played.'));
            }
            if (audio.paused) {
                if (playing && playing !== audio) playing.pause();
                playing = audio;
                audio.play().catch(() => showError('Tap again to play.'));
            } else {
                audio.pause();
            }
        });
        bar.addEventListener('click', (e) => {
            if (!audio || !Number.isFinite(audio.duration)) return;
            const rect = bar.getBoundingClientRect();
            audio.currentTime = ((e.clientX - rect.left) / rect.width) * audio.duration;
        });

        return wrap;
    };

    const bubble = (m) => {
        if (list.querySelector(`[data-id="${Number(m.id)}"]`)) return;
        const item = document.createElement('div');
        item.className = 'chat-msg ' + (m.mine ? 'is-mine' : 'is-theirs');
        item.dataset.id = Number(m.id);
        const file = m.file && sameOrigin(m.file) ? m.file : null;

        if (m.kind === 'image' && file) {
            item.classList.add('has-image');
            const open = document.createElement('button');
            open.type = 'button';
            open.className = 'chat-photo';
            open.setAttribute('aria-label', 'Open picture');
            const img = document.createElement('img');
            img.src = file;
            img.alt = 'Picture';
            img.loading = 'lazy';
            img.draggable = false;
            if (m.w && m.h) { img.width = m.w; img.height = m.h; }
            open.append(img);
            open.addEventListener('click', () => { viewerImg.src = file; viewer.showModal(); });
            item.append(open);
        } else if (m.kind === 'voice' && file) {
            item.classList.add('has-voice');
            item.append(voicePlayer({ ...m, file }));
        }

        if (m.body) {
            const text = document.createElement('p');
            text.textContent = m.body; // text only, never HTML
            item.append(text);
        }
        const meta = document.createElement('small');
        meta.textContent = (m.by ? m.by + ' · ' : '') + m.time;
        item.append(meta);
        list.append(item);
        last = Math.max(last, Number(m.id));
        if (empty) empty.hidden = true;
    };

    try { JSON.parse(document.getElementById('chat-initial').textContent).forEach(bubble); } catch (e) { /* empty */ }
    scrollDown();

    viewer.addEventListener('click', (e) => {
        if (e.target === viewer || e.target.closest('[data-viewer-close]')) viewer.close();
    });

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

    /* ---------- Sending ---------- */

    const send = async (data) => {
        if (busy) return false;
        busy = true;
        root.classList.add('is-sending');
        showError('');
        try {
            const res = await fetch(root.dataset.send, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token },
                body: data,
            });
            const json = await res.json().catch(() => ({}));
            if (!res.ok) {
                const first = json.errors ? Object.values(json.errors)[0]?.[0] : null;
                throw new Error(first || json.message || (res.status === 413 ? 'This file is too big.' : 'Could not send. Try again.'));
            }
            bubble(json.message);
            scrollDown();
            return true;
        } catch (err) {
            showError(res429(err.message));
            return false;
        } finally {
            busy = false;
            root.classList.remove('is-sending');
        }
    };
    const res429 = (msg) => (/too many attempts/i.test(msg) ? 'Too many messages. Wait a minute.' : msg);

    // Text box: grows with the text; Send shows when there is something to send, the mic otherwise
    const refresh = () => {
        const ready = box.value.trim() !== '' || picked !== null;
        sendButton.hidden = !ready;
        micButton.hidden = ready;
    };
    const grow = () => {
        box.style.height = 'auto';
        const full = box.scrollHeight + 2; // + top and bottom border
        box.style.height = Math.min(full, 140) + 'px';
        box.style.overflowY = full > 140 ? 'auto' : 'hidden';
    };
    box.addEventListener('input', () => { grow(); refresh(); });
    box.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !e.shiftKey && window.matchMedia('(hover: hover)').matches) {
            e.preventDefault();
            form.requestSubmit();
        }
    });

    // Pictures are made smaller on the phone first (faster, and fits any server upload limit).
    // The server still checks and redraws every picture itself.
    const shrink = async (file) => {
        try {
            const bitmap = await createImageBitmap(file);
            const scale = Math.min(1, 1600 / Math.max(bitmap.width, bitmap.height));
            const canvas = document.createElement('canvas');
            canvas.width = Math.max(1, Math.round(bitmap.width * scale));
            canvas.height = Math.max(1, Math.round(bitmap.height * scale));
            const ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
            const blob = await new Promise((done) => canvas.toBlob(done, 'image/jpeg', 0.86));
            return blob ? new File([blob], 'photo.jpg', { type: 'image/jpeg' }) : file;
        } catch (e) {
            return file;
        }
    };
    const clearPicture = () => {
        picked = null;
        picker.value = '';
        if (attachImg.src) URL.revokeObjectURL(attachImg.src);
        attachImg.removeAttribute('src');
        attach.hidden = true;
        refresh();
    };
    picker.addEventListener('change', async () => {
        const file = picker.files[0];
        if (!file) return;
        if (!/^image\/(jpeg|png|webp|gif)$/.test(file.type)) { showError('Only pictures can be sent (JPG, PNG or WEBP).'); picker.value = ''; return; }
        if (file.size > MAX_IMAGE * 3) { showError('This picture is too big.'); picker.value = ''; return; }
        showError('');
        picked = await shrink(file);
        if (picked.size > MAX_IMAGE) { showError('This picture is too big.'); clearPicture(); return; }
        attachImg.src = URL.createObjectURL(picked);
        attach.hidden = false;
        refresh();
        box.focus();
    });
    $('[data-attach-clear]').addEventListener('click', clearPicture);

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const body = box.value.trim();
        if (!body && !picked) return;
        const data = new FormData();
        data.append('body', body);
        if (picked) data.append('image', picked, 'photo.jpg');
        if (await send(data)) {
            box.value = '';
            grow();
            clearPicture();
        }
    });

    /* ---------- Voice notes ---------- */

    let recorder = null;
    let stream = null;
    let chunks = [];
    let startedAt = 0;
    let tick = null;
    let sendWhenStopped = false;

    const audioType = () => ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4']
        .find((t) => window.MediaRecorder && MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(t)) || '';
    const extFor = (type) => (type.includes('ogg') ? 'ogg' : type.includes('mp4') ? 'm4a' : 'webm');

    const stopUi = () => {
        clearInterval(tick);
        recorderBar.hidden = true;
        form.hidden = false;
        if (stream) stream.getTracks().forEach((t) => t.stop());
        stream = null;
    };

    micButton.addEventListener('click', async () => {
        showError('');
        if (!navigator.mediaDevices?.getUserMedia || !window.MediaRecorder) {
            showError('Voice notes do not work in this browser. Please update it, or type your message.');
            return;
        }
        try {
            stream = await navigator.mediaDevices.getUserMedia({ audio: { echoCancellation: true, noiseSuppression: true } });
        } catch (e) {
            showError('Allow the microphone for this site to send voice notes.');
            return;
        }
        const type = audioType();
        chunks = [];
        recorder = new MediaRecorder(stream, type ? { mimeType: type, audioBitsPerSecond: 32000 } : { audioBitsPerSecond: 32000 });
        recorder.addEventListener('dataavailable', (e) => { if (e.data && e.data.size) chunks.push(e.data); });
        recorder.addEventListener('stop', async () => {
            const seconds = Math.round((Date.now() - startedAt) / 1000);
            const mime = recorder.mimeType || type || 'audio/webm';
            stopUi();
            if (!sendWhenStopped) return;
            const blob = new Blob(chunks, { type: mime });
            if (seconds < 1 || blob.size < 500) { showError('Too short. Hold on a little longer.'); return; }
            const data = new FormData();
            data.append('voice', blob, 'voice.' + extFor(mime));
            data.append('duration', String(Math.min(seconds, MAX_SECONDS)));
            await send(data);
        });

        startedAt = Date.now();
        recorder.start(1000);
        form.hidden = true;
        recorderBar.hidden = false;
        recTime.textContent = '0:00';
        tick = setInterval(() => {
            const s = (Date.now() - startedAt) / 1000;
            recTime.textContent = clock(s);
            if (s >= MAX_SECONDS) { sendWhenStopped = true; recorder.stop(); }
        }, 250);
    });

    $('[data-rec-cancel]').addEventListener('click', () => { sendWhenStopped = false; if (recorder?.state === 'recording') recorder.stop(); else stopUi(); });
    $('[data-rec-send]').addEventListener('click', () => { sendWhenStopped = true; if (recorder?.state === 'recording') recorder.stop(); });

    refresh();
})();
