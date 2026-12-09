import '../css/staff-release-footer.css';

// Only footer buttons have copy behavior, and each restores its own label after feedback.
document.querySelectorAll('[data-release-footer] button[data-release-copy]').forEach(button => {
    const status = button.closest('[data-release-footer]').querySelector('[data-release-copy-status]');
    const originalLabel = [...button.childNodes].map(node => node.cloneNode(true));
    let resetLabel;

    button.addEventListener('click', async () => {
        status.textContent = '';
        try {
            await navigator.clipboard.writeText(button.dataset.releaseCopy);
            clearTimeout(resetLabel);
            button.textContent = status.textContent = 'Copied to clipboard';
            resetLabel = setTimeout(() => {
                button.replaceChildren(...originalLabel.map(node => node.cloneNode(true)));
            }, 2000);
        } catch {
            status.textContent = 'Unable to copy to clipboard. Please try again.';
        }
    });
});
