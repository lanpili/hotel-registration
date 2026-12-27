(() => {
    const dialog = document.getElementById('imagePreview');
    if (!dialog) return;
    const image = document.getElementById('previewImage');
    const caption = document.getElementById('previewCaption');
    document.querySelectorAll('[data-preview]').forEach(button => {
        button.addEventListener('click', () => {
            image.src = button.dataset.preview;
            image.alt = button.dataset.name;
            caption.textContent = button.dataset.name;
            dialog.showModal();
        });
    });
    dialog.addEventListener('click', event => {
        if (event.target !== dialog) return;
        const bounds = dialog.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right || event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
    });
    dialog.addEventListener('close', () => image.removeAttribute('src'));
})();
// Tab-local opaque scope, no guest details or search terms in storage.
(() => {
    const marker = document.querySelector('#desk-position');
    if (!marker) return;
    const key = 'desk:' + marker.dataset.key;
    function remember(event) {
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey) return;
        const record = event.target.closest('article.record');
        if (!record || (event.type === 'click' && !event.target.closest('a[href*="view=edit"]'))) return;
        const expanded = [...document.querySelectorAll('article.record details')].flatMap((d,i) => d.open ? [i] : []);
        try { sessionStorage.setItem(key, JSON.stringify({id:record.id,y:scrollY,at:Date.now(),expanded})); } catch {}
    }
    document.addEventListener('click', remember);
    document.addEventListener('submit', remember);
    window.addEventListener('pageshow', () => {
        try {
            const pos = JSON.parse(sessionStorage.getItem(key));
            sessionStorage.removeItem(key);
            if (!pos || Date.now()-pos.at>1800000 || (location.hash && location.hash !== '#'+pos.id)) return;
            if(document.getElementById(pos.id)) document.querySelectorAll('article.record details').forEach((d,i)=>d.open=pos.expanded.includes(i));
            requestAnimationFrame(()=>scrollTo({top:pos.y,behavior:'instant'}));
        } catch {}
    });
})();
