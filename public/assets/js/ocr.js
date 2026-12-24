/*
 * Template from an image: "Read the words offline". Runs Tesseract (open source OCR) in this
 * browser, so no AI key is needed. The words and their boxes are sent with the form; the server
 * snaps them onto the text it found in the pixels.
 */
(() => {
    const toggle = document.querySelector('[data-ocr-toggle]');
    if (!toggle || typeof Tesseract === 'undefined') return;

    const form = toggle.form;
    const ai = form.querySelector('input[name="read_words"]');
    const out = form.querySelector('[data-ocr-result]');
    const status = form.querySelector('[data-ocr-status]');
    const fileInput = form.querySelector('[data-image-input]');
    const button = form.querySelector('button[type="submit"]');
    const base = toggle.dataset.ocrBase;
    let running = false;

    // One reader at a time
    toggle.addEventListener('change', () => { if (toggle.checked && ai) ai.checked = false; });
    if (ai) ai.addEventListener('change', () => { if (ai.checked) toggle.checked = false; });
    fileInput.addEventListener('change', () => { out.value = ''; });

    const show = (text) => { status.hidden = false; status.textContent = text; };

    /** Split a line where words are far apart (a label on the left and a value on the right are two texts). */
    const segments = (line) => {
        const words = (line.words || []).filter((w) => w.text && w.text.trim());
        const height = Math.max(1, line.bbox.y1 - line.bbox.y0);
        const groups = [];
        let current = [];
        words.forEach((word, i) => {
            if (i > 0 && word.bbox.x0 - words[i - 1].bbox.x1 > 1.6 * height) {
                groups.push(current);
                current = [];
            }
            current.push(word);
        });
        if (current.length) groups.push(current);

        return groups.map((group) => {
            const text = group.map((w) => w.text.trim()).join(' ');
            const confidence = group.reduce((sum, w) => sum + (w.confidence || 0), 0) / group.length;
            const x0 = Math.min(...group.map((w) => w.bbox.x0));
            const y0 = Math.min(...group.map((w) => w.bbox.y0));
            const x1 = Math.max(...group.map((w) => w.bbox.x1));
            const y1 = Math.max(...group.map((w) => w.bbox.y1));
            return { text, confidence, x: x0, y: y0, w: x1 - x0, h: y1 - y0 };
        }).filter((s) => s.confidence >= 45 && /[\p{L}\p{N}]/u.test(s.text) && s.w > 0 && s.h > 0);
    };

    document.addEventListener('submit', async (event) => {
        if (event.target !== form || !toggle.checked || out.value || running) return;
        const file = fileInput.files[0];
        if (!file || !form.checkValidity()) return; // let the browser explain what is missing

        event.preventDefault();
        event.stopImmediatePropagation();
        running = true;
        button.disabled = true;

        let worker = null;
        try {
            show('Loading the word reader (only slow the first time)…');

            // Draw the image as stored, without phone rotation info, like the server reads it.
            // Small images are enlarged: the reader is more exact on bigger letters.
            const bitmap = await createImageBitmap(file, { imageOrientation: 'none' });
            const zoom = Math.max(bitmap.width, bitmap.height) < 1200 ? 2 : 1;
            const canvas = document.createElement('canvas');
            canvas.width = bitmap.width * zoom;
            canvas.height = bitmap.height * zoom;
            const ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);

            worker = await Tesseract.createWorker('eng', 1, {
                workerPath: `${base}/worker.min.js`,
                corePath: `${base}/core`,
                langPath: `${base}/lang`,
                workerBlobURL: false,
                logger: (m) => {
                    if (m.status === 'recognizing text') show(`Reading the words… ${Math.round((m.progress || 0) * 100)}%`);
                },
            });
            const { data } = await worker.recognize(canvas, {}, { blocks: true });

            const items = [];
            (data.blocks || []).forEach((block) => (block.paragraphs || []).forEach((para) => (para.lines || []).forEach((line) => {
                items.push(...segments(line));
            })));

            out.value = JSON.stringify({ w: canvas.width, h: canvas.height, items: items.slice(0, 200) });
            show(items.length ? `Found ${items.length} ${items.length === 1 ? 'text' : 'texts'}. Building the template…` : 'No words found. Building the template with placeholders…');
            button.textContent = button.dataset.busyLabel || 'Working…';
            form.submit();
        } catch (err) {
            show(`Offline reading did not work (${(err && err.message) || err}). Turn it off and try again.`);
            button.disabled = false;
            running = false;
        } finally {
            if (worker) worker.terminate();
        }
    }, true);
})();
