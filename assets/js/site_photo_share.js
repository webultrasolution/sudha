/**
 * Share selected site photos on WhatsApp.
 *
 * A browser can put only ONE picture on the clipboard, so "copy all" joins the photos into one sheet
 * (6 per sheet) that is pasted with a single Ctrl+V. Photos can also be copied one by one, sent as separate
 * files through the device's share menu, or downloaded.
 * Each photo gets a caption strip: city, site name, size, and the rate only when the user ticks it.
 *
 * sitePhotoShare([{ photoUrl, code, city, name, location, width, height, rate }, ...])
 * Needs SweetAlert2 and Font Awesome on the page.
 */
(function () {
    const PER_SHEET = 6;
    const MAX_W = 1400;          // photos are scaled down to this: sharp on WhatsApp, light to copy
    const FONT = 'Arial, Helvetica, sans-serif';
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const toBlob = (canvas, type, q) => new Promise((ok, no) => canvas.toBlob(b => b ? ok(b) : no(new Error('Could not create the picture.')), type, q));

    function newCanvas(w, h) {
        const c = document.createElement('canvas');
        c.width = Math.round(w);
        c.height = Math.round(h);
        return c;
    }

    // Photo → scaled-down canvas (the originals can be 20 MB)
    function loadPhoto(url) {
        return new Promise((ok, no) => {
            const img = new Image();
            img.onload = () => {
                const k = Math.min(1, MAX_W / img.naturalWidth);
                const c = newCanvas(img.naturalWidth * k, img.naturalHeight * k);
                c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
                ok(c);
            };
            img.onerror = () => no(new Error('Photo not found'));
            img.src = url;
        });
    }

    function fitText(ctx, text, maxW) {
        if (ctx.measureText(text).width <= maxW) return text;
        while (text.length > 1 && ctx.measureText(text + '…').width > maxW) text = text.slice(0, -1);
        return text.trim() + '…';
    }

    function drawCaption(ctx, s, x, y, w, h, showRate) {
        ctx.fillStyle = '#0b1220';
        ctx.fillRect(x, y, w, h);
        ctx.fillStyle = '#0d9488';
        ctx.fillRect(x, y, w, Math.max(3, h * 0.035));
        const pad = w * 0.035, inner = w - pad * 2;
        ctx.textBaseline = 'middle';
        ctx.textAlign = 'left';

        ctx.font = `bold ${h * 0.23}px ${FONT}`;
        ctx.fillStyle = '#ffffff';
        ctx.fillText(fitText(ctx, (s.city || '').toUpperCase() || s.code || '', inner), x + pad, y + h * 0.24);

        ctx.font = `bold ${h * 0.18}px ${FONT}`;
        ctx.fillStyle = '#cbd5e1';
        ctx.fillText(fitText(ctx, s.name || s.location || '', inner), x + pad, y + h * 0.52);

        ctx.font = `bold ${h * 0.18}px ${FONT}`;
        ctx.fillStyle = '#4ade80';
        if (+s.width && +s.height) ctx.fillText(`Size: ${+s.width}' x ${+s.height}'`, x + pad, y + h * 0.79);
        if (showRate && s.rate > 0) {
            ctx.textAlign = 'right';
            ctx.fillStyle = '#fbbf24';
            ctx.fillText('₹' + Number(s.rate).toLocaleString('en-IN'), x + w - pad, y + h * 0.79);
        }
    }

    // One photo, uncropped, with its caption below
    function makeCard(item, showRate) {
        const p = item.photo, w = Math.max(900, p.width), ph = p.height * (w / p.width), capH = w * 0.17;
        const c = newCanvas(w, ph + capH), ctx = c.getContext('2d');
        ctx.drawImage(p, 0, 0, w, ph);
        drawCaption(ctx, item.site, 0, Math.round(ph), w, c.height - Math.round(ph), showRate);
        return c;
    }

    // Up to PER_SHEET photos on one picture; photos are never cropped (the hoarding must stay visible)
    function makeSheet(items, showRate) {
        if (items.length === 1) return makeCard(items[0], showRate);
        const cols = 2, rows = Math.ceil(items.length / cols), gap = 20, cellW = 900, photoH = 620, capH = 150;
        const c = newCanvas(cols * cellW + (cols + 1) * gap, rows * (photoH + capH) + (rows + 1) * gap), ctx = c.getContext('2d');
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, c.width, c.height);
        items.forEach((item, i) => {
            const row = Math.floor(i / cols);
            const alone = i === items.length - 1 && items.length % cols === 1;     // odd last photo sits in the middle
            const x = alone ? (c.width - cellW) / 2 : gap + (i % cols) * (cellW + gap);
            const y = gap + row * (photoH + capH + gap);
            const p = item.photo, k = Math.min(cellW / p.width, photoH / p.height), w = p.width * k, h = p.height * k;
            ctx.fillStyle = '#1e293b';
            ctx.fillRect(x, y, cellW, photoH);
            ctx.drawImage(p, x + (cellW - w) / 2, y + (photoH - h) / 2, w, h);
            drawCaption(ctx, item.site, x, y + photoH, cellW, capH, showRate);
        });
        return c;
    }

    const safeName = s => String(s || '').replace(/[^A-Za-z0-9]+/g, '_').replace(/^_+|_+$/g, '');

    function saveBlob(blob, name) {
        const a = document.createElement('a');
        a.href = URL.createObjectURL(blob);
        a.download = name;
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(() => URL.revokeObjectURL(a.href), 60000);
    }

    window.sitePhotoShare = async function (sites) {
        const withPhoto = sites.filter(s => s.photoUrl);
        const noPhoto = sites.filter(s => !s.photoUrl).map(s => s.code || s.name);
        if (!withPhoto.length) {
            Swal.fire('No photo', sites.length ? 'The selected sites have no photo.' : 'Please select at least one site first.', 'info');
            return;
        }

        let closed = false;
        const loading = Swal.fire({
            title: 'Preparing photos...', html: `<b id="sps_done">0</b> / ${withPhoto.length}`,
            showConfirmButton: false, showCancelButton: true, allowOutsideClick: false, didOpen: () => Swal.showLoading()
        });
        loading.then(r => { if (r.dismiss === Swal.DismissReason.cancel || r.dismiss === Swal.DismissReason.esc) closed = true; });

        const items = [];
        for (const site of withPhoto) {                       // one at a time: big originals would fill the memory together
            try { items.push({ site, photo: await loadPhoto(site.photoUrl) }); }
            catch (e) { noPhoto.push(site.code || site.name); }
            if (closed) return;
            const done = document.getElementById('sps_done');
            if (done) done.textContent = items.length;
        }
        if (!items.length) { Swal.fire('Error', 'The photos could not be opened.', 'error'); return; }

        const sheets = [];
        for (let i = 0; i < items.length; i += PER_SHEET) sheets.push(items.slice(i, i + PER_SHEET));
        const sheetLabel = i => sheets.length === 1
            ? (items.length === 1 ? 'Copy photo' : `Copy all ${items.length} photos together`)
            : `Copy photos ${i * PER_SHEET + 1} - ${i * PER_SHEET + sheets[i].length}`;

        const btn = (color) => `style="border:none; border-radius:8px; padding:0.6rem 0.9rem; font-weight:700; font-size:0.85rem; cursor:pointer; color:#fff; background:${color};"`;
        const smallBtn = 'style="border:1px solid #cbd5e1; border-radius:6px; padding:0.35rem 0.7rem; font-weight:700; font-size:0.75rem; cursor:pointer; background:#fff; color:#0f766e; white-space:nowrap;"';

        Swal.fire({
            title: 'Share photos on WhatsApp',
            width: 620,
            showConfirmButton: false,
            showCloseButton: true,
            html: `
                <div style="text-align:left; font-size:0.85rem; color:#334155;">
                    <label style="display:flex; align-items:center; gap:8px; margin-bottom:12px; font-weight:600; cursor:pointer;">
                        <input type="checkbox" id="sps_rate" style="width:16px; height:16px; accent-color:#0d9488;"> Show the offer rate on the photos
                    </label>
                    <div style="background:#ecfdf5; border:1px solid #a7f3d0; border-radius:10px; padding:12px; margin-bottom:12px;">
                        <div style="display:flex; gap:8px; flex-wrap:wrap;">
                            ${sheets.map((_, i) => `<button type="button" data-sheet="${i}" ${btn('#16a34a')}><i class="fas fa-copy"></i> ${sheetLabel(i)}</button>`).join('')}
                        </div>
                        <div style="margin-top:8px; font-size:0.78rem; color:#065f46;">Then open the WhatsApp chat and press <b>Ctrl + V</b>.</div>
                    </div>
                    <div id="sps_msg" role="status" style="display:none; border-radius:8px; padding:9px 12px; margin-bottom:12px; font-weight:600;"></div>
                    <div style="max-height:260px; overflow-y:auto; border:1px solid #e2e8f0; border-radius:10px;">
                        ${items.map((it, i) => `
                            <div style="display:flex; align-items:center; gap:10px; padding:8px 10px; ${i ? 'border-top:1px solid #f1f5f9;' : ''}">
                                <span data-thumb="${i}" style="width:74px; height:50px; flex-shrink:0; border-radius:6px; overflow:hidden; background:#1e293b; display:flex; align-items:center; justify-content:center;"></span>
                                <div style="flex:1; min-width:0;">
                                    <div style="font-weight:700; color:#0f172a; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">${esc(it.site.name || it.site.location)}</div>
                                    <div style="font-size:0.74rem; color:#64748b;">${esc([it.site.code, it.site.city].filter(Boolean).join(' · '))}</div>
                                </div>
                                <button type="button" data-one="${i}" ${smallBtn}><i class="fas fa-copy"></i> Copy</button>
                            </div>`).join('')}
                    </div>
                    ${noPhoto.length ? `<div style="margin-top:10px; font-size:0.78rem; color:#b45309;"><i class="fas fa-exclamation-triangle"></i> No photo for: ${esc(noPhoto.join(', '))}</div>` : ''}
                    <div style="display:flex; gap:8px; flex-wrap:wrap; margin-top:14px;">
                        <button type="button" id="sps_wa" ${btn('#25D366')}><i class="fab fa-whatsapp"></i> Open WhatsApp Web</button>
                        <button type="button" id="sps_share" ${btn('#0d9488')} disabled><i class="fas fa-share-alt"></i> Send separately</button>
                        <button type="button" id="sps_down" ${btn('#475569')}><i class="fas fa-download"></i> Download</button>
                    </div>
                </div>`,
            didOpen: (popup) => {
                const $ = sel => popup.querySelector(sel);
                const showRate = () => $('#sps_rate').checked;
                const say = (text, ok = true) => {
                    const m = $('#sps_msg');
                    m.textContent = text;
                    m.style.display = 'block';
                    m.style.background = ok ? '#dcfce7' : '#fef2f2';
                    m.style.color = ok ? '#166534' : '#b91c1c';
                };

                items.forEach((it, i) => {
                    const t = newCanvas(148, 148 * it.photo.height / it.photo.width);
                    t.getContext('2d').drawImage(it.photo, 0, 0, t.width, t.height);
                    t.style.cssText = 'max-width:100%; max-height:100%;';
                    $(`[data-thumb="${i}"]`).appendChild(t);
                });

                const fileName = (it, i) => `${String(i + 1).padStart(2, '0')}_${safeName(it.site.code)}_${safeName(it.site.city)}.jpg`;
                // Ready beforehand: the share menu opens only right after a click, so it cannot wait for the files
                let files = null, build = 0;
                async function buildFiles() {
                    const my = ++build, rate = showRate(), out = [];
                    files = null;
                    $('#sps_share').disabled = $('#sps_down').disabled = true;
                    for (let i = 0; i < items.length; i++) {
                        const blob = await toBlob(makeCard(items[i], rate), 'image/jpeg', 0.9);
                        if (my !== build) return;                                   // the rate tick changed meanwhile
                        out.push(new File([blob], fileName(items[i], i), { type: 'image/jpeg' }));
                    }
                    files = out;
                    const canShare = !!(navigator.share && navigator.canShare && navigator.canShare({ files }));
                    $('#sps_share').style.display = canShare ? '' : 'none';
                    $('#sps_share').disabled = $('#sps_down').disabled = false;
                }
                const buildSafe = () => buildFiles().catch(e => say(e.message, false));
                buildSafe();
                $('#sps_rate').addEventListener('change', buildSafe);

                async function copy(makeCanvas, what) {
                    try {
                        if (!navigator.clipboard || !navigator.clipboard.write || !window.ClipboardItem) throw new Error('no clipboard');
                        await navigator.clipboard.write([new ClipboardItem({ 'image/png': toBlob(makeCanvas(), 'image/png') })]);
                        say(`✓ ${what} copied. Press Ctrl + V in the WhatsApp chat.`);
                    } catch (e) {
                        say('This browser did not allow copying. Use Download and drag the photo into the chat.', false);
                    }
                }
                popup.querySelectorAll('[data-sheet]').forEach(b => b.addEventListener('click', () => {
                    const s = sheets[+b.dataset.sheet];
                    copy(() => makeSheet(s, showRate()), s.length === 1 ? 'Photo' : `${s.length} photos`);
                }));
                popup.querySelectorAll('[data-one]').forEach(b => b.addEventListener('click', () => {
                    const it = items[+b.dataset.one];
                    copy(() => makeCard(it, showRate()), it.site.name || it.site.code || 'Photo');
                }));
                $('#sps_wa').addEventListener('click', () => window.open('https://web.whatsapp.com', '_blank', 'noopener'));
                $('#sps_down').addEventListener('click', () => {
                    files.forEach((f, i) => setTimeout(() => saveBlob(f, f.name), i * 350));
                    say(`✓ ${files.length} photo${files.length > 1 ? 's' : ''} downloading. Drag them into the WhatsApp chat.`);
                });
                $('#sps_share').addEventListener('click', async () => {
                    try { await navigator.share({ files }); }
                    catch (e) { if (e.name !== 'AbortError') say('Sharing did not open on this device. Use Copy or Download.', false); }
                });
            }
        });
    };
})();
