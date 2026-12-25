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
