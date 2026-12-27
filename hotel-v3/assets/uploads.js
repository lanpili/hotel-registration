// XHR exposes actual multipart bytes, including the form envelope. A full
// meter means sent, not saved: only the signed endpoint can confirm that.
function transferRegistration(url, data) {
    const panel = document.getElementById('transfer');
    const meter = panel.querySelector('progress');
    const percent = panel.querySelector('.percent');
    meter.removeAttribute('value');
    percent.textContent = '';
    panel.hidden = false;
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.upload.onprogress = event => {
            if (!event.lengthComputable || !event.total) return;
            meter.max = event.total;
            meter.value = event.loaded;
            percent.textContent = Math.floor(100 * event.loaded / event.total) + '%';
        };
        xhr.onerror = xhr.onabort = xhr.ontimeout = () => reject(new Error('Transfer failed'));
        xhr.onload = () => {
            if (!xhr.response) return reject(new Error('Missing receipt'));
            resolve({response: {status: xhr.status, ok: xhr.status >= 200 && xhr.status < 300}, result: xhr.response});
        };
        xhr.open('POST', url);
        xhr.responseType = 'json';
        xhr.send(data);
    }).finally(() => { panel.hidden = true; });
}

window.createHotelUploads = (input, previews, status, button = null) => {
    const feedback = document.getElementById('feedback');
    const imageLimit = uploadLimits.image;
    const pdfLimit = uploadLimits.pdf;
    const items = [];
    let processing = false, disposed = false;
    function releaseUrls() {
        for (const item of items) if (item.url) URL.revokeObjectURL(item.url);
    }
    function onHide(event) { if (!event.persisted) releaseUrls(); }

    function clearSelection() {
        releaseUrls();
        items.length = 0;
        input.value = '';
        previews.replaceChildren();
    }
    const controls = {
        destroy: () => {
            disposed = true;
            window.removeEventListener('pagehide', onHide);
            clearSelection();
        },
        clear: () => {
            if (processing || disposed) return false;
            clearSelection();
            render();
            return true;
        },
        ready: () => !processing && !items.some(item => item.error),
        files: () => items.filter(item => !item.error).map(item => item.file),
        snapshot: () => items.filter(item => !item.error).map(item => ({
            blob: item.file.slice(0, item.file.size, item.file.type),
            name: item.file.name,
            type: item.file.type,
            lastModified: item.file.lastModified,
            before: item.before
        })),
        restore: async saved => {
            processing = true;
            input.disabled = true;
            if (button) button.disabled = true;
            status.textContent = copy.processing;
            render();
            try {
                for (const entry of saved) {
                    const source = entry.blob instanceof Blob ? entry.blob : entry.file;
                    const sourceType = typeof entry.type === 'string' && entry.type ? entry.type : (source?.type || '');
                    const fallbackName = sourceType === 'application/pdf' ? 'passport.pdf' :
                        sourceType === 'image/png' ? 'passport.png' :
                        sourceType === 'image/webp' ? 'passport.webp' : 'passport.jpg';
                    const fileName = typeof entry.name === 'string' && entry.name ? entry.name :
                        (typeof source?.name === 'string' && source.name ? source.name : fallbackName);
                    try {
                        if (!(source instanceof Blob)) throw new Error(copy.failed);
                        const bytes = await new Promise((resolve, reject) => {
                            const reader = new FileReader();
                            reader.onload = () => resolve(reader.result);
                            reader.onerror = () => reject(reader.error || new Error(copy.failed));
                            reader.readAsArrayBuffer(source);
                        });
                        if (disposed) return;
                        const file = new File([bytes], fileName, {
                            type: sourceType || 'application/octet-stream',
                            lastModified: Number.isFinite(entry.lastModified) ? entry.lastModified : Date.now()
                        });
                        const isImage = ['image/jpeg', 'image/png', 'image/webp'].includes(file.type);
                        const isPdf = file.type === 'application/pdf' || (!file.type && /\.pdf$/i.test(file.name));
                        const total = items.filter(item => !item.error).reduce((sum, item) => sum + item.file.size, 0);
                        if ((!isImage && !isPdf) || (isPdf && file.size > pdfLimit) || file.size > uploadLimits.total || items.length >= uploadLimits.count || total + file.size > uploadLimits.total) throw new Error(copy.failed);
                        const before = Number.isFinite(entry.before) ? entry.before : file.size;
                        items.push({ file, before, url: isImage ? URL.createObjectURL(file) : null });
                    } catch (error) {
                        if (disposed) return;
                        const placeholder = new File([], fileName, { type: sourceType || 'application/octet-stream' });
                        items.push({ file: placeholder, before: Number.isFinite(entry.before) ? entry.before : 0, url: null, error: copy.failed });
                    }
                    render();
                }
            } finally {
                processing = false;
                input.disabled = false;
                if (button) button.disabled = items.some(item => item.error);
                render();
                if (!disposed) window.dispatchEvent(new Event('hotel-uploads-updated'));
            }
        }
    };

    const size = bytes => bytes < 1024 * 1024 ? `${Math.ceil(bytes / 1024)} KB` : `${(bytes / 1024 / 1024).toFixed(2)} MB`;

    function render() {
        previews.replaceChildren();
        const valid = items.filter(item => !item.error);
        const total = valid.reduce((sum,item) => sum + item.file.size, 0);
        if (!processing) {
            status.textContent = copy.summary.replace('{count}',valid.length).replace('{size}',size(total)).replace('{maxCount}',uploadLimits.count).replace('{maxSize}',size(uploadLimits.total));
            if (items.some(item => item.error)) status.textContent += ' ' + copy.pending;
        }
        if (button) button.disabled = processing || items.some(item => item.error);
        for (const item of items) {
            const card = document.createElement('article');
            card.className = 'file-preview';
            if (item.error) {
                card.classList.add('failed-file');
            } else if (item.url) {
                const link = document.createElement('a');
                link.href = item.url;
                link.target = '_blank';
                link.rel = 'noopener';
                const image = document.createElement('img');
                image.src = item.url;
                image.alt = item.file.name;
                link.append(image);
                card.append(link);
            } else {
                const tile = document.createElement('div');
                tile.className = 'pdf-preview';
                tile.textContent = 'PDF';
                card.append(tile);
            }
            const name = document.createElement('div');
            name.className = 'preview-name';
            name.textContent = item.file.name;
            card.append(name);
            const meta = document.createElement('p');
            meta.className = 'help';
            meta.textContent = item.error || (item.before > imageLimit && item.url
                ? `${copy.compressed}: ${size(item.before)} → ${size(item.file.size)}`
                : size(item.file.size));
            card.append(meta);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'secondary';
            remove.textContent = copy.remove;
            remove.disabled = processing;
            remove.addEventListener('click', () => {
                if (item.error && !confirm(copy.confirmRemove)) return;
                if (item.url) URL.revokeObjectURL(item.url);
                items.splice(items.indexOf(item), 1);
                render();
                if (!disposed) window.dispatchEvent(new Event('hotel-uploads-updated'));
            });
            card.append(remove);
            previews.append(card);
        }
    }

    async function compress(file) {
        const url = URL.createObjectURL(file);
        const image = new Image();
        try {
            await new Promise((resolve, reject) => {
                image.onload = resolve;
                image.onerror = () => reject(new Error(copy.failed));
                image.src = url;
            });
            if (!image.naturalWidth || !image.naturalHeight) throw new Error(copy.failed);
            if (file.size <= imageLimit) return file;
            const ratio = Math.min(1, 2600 / Math.max(image.naturalWidth, image.naturalHeight));
            let width = Math.max(1, Math.round(image.naturalWidth * ratio));
            let height = Math.max(1, Math.round(image.naturalHeight * ratio));
            const canvas = document.createElement('canvas');
            for (let resize = 0; resize < 10; resize++) {
                canvas.width = width;
                canvas.height = height;
                const context = canvas.getContext('2d');
                if (!context) throw new Error(copy.failed);
                context.fillStyle = '#ffffff';
                context.fillRect(0, 0, width, height);
                context.drawImage(image, 0, 0, width, height);
                for (const quality of [0.92, 0.85, 0.75, 0.65, 0.55]) {
                    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/jpeg', quality));
                    if (blob && blob.size <= imageLimit) {
                        const name = file.name.replace(/\.[^.]+$/, '') + '.jpg';
                        return new File([blob], name, { type: 'image/jpeg', lastModified: file.lastModified });
                    }
                }
                width = Math.max(1, Math.round(width * 0.8));
                height = Math.max(1, Math.round(height * 0.8));
            }
            throw new Error(copy.failed);
        } finally {
            URL.revokeObjectURL(url);
        }
    }

    input.addEventListener('change', async () => {
        const selected = Array.from(input.files);
        if (!selected.length) return;
        processing = true;
        input.disabled = true;
        if (button) button.disabled = true;
        feedback.hidden = true;
        status.textContent = copy.processing;
        render();
        try {
            for (const file of selected) {
                try {
                    const isImage = ['image/jpeg', 'image/png', 'image/webp'].includes(file.type);
                    const isPdf = file.type === 'application/pdf' || (!file.type && /\.pdf$/i.test(file.name));
                    if (!isImage && !isPdf) throw new Error(copy.unsupported);
                    if (isPdf && file.size > pdfLimit) throw new Error(copy.file);
                    const prepared = isImage ? await compress(file) : file;
                    if (disposed) return;
                    const valid = items.filter(item => !item.error);
                    if (valid.length >= uploadLimits.count || valid.reduce((sum,item) => sum+item.file.size,0)+prepared.size>uploadLimits.total) throw new Error(copy.limit);
                    for (let i=items.length-1;i>=0;i--) if(items[i].error && items[i].file.name===file.name) items.splice(i,1);
                    items.push({ file: prepared, before: file.size, url: isImage ? URL.createObjectURL(prepared) : null });
                    render();
                } catch (error) {
                    if (disposed) return;
                    items.push({file, before:file.size, url:null, error:error.message});
                }
            }
        } finally {
            processing = false;
            input.value = '';
            input.disabled = false;
            render();
            if (!disposed) window.dispatchEvent(new Event('hotel-uploads-updated'));
            if (items.some(item=>item.error)) {
                feedback.textContent = copy.pending;
                feedback.hidden = false;
            }
        }
    });
    render();
    window.addEventListener('pagehide', onHide);
    return controls;
};
if (document.getElementById('passportFiles')) {
    window.hotelUploads = createHotelUploads(document.getElementById('passportFiles'),
        document.getElementById('filePreviews'), document.getElementById('uploadStatus'),
        document.getElementById('submitButton'));
}