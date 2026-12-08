const releaseButton = document.querySelector('[data-copy-release]');
const releaseStatus = document.querySelector('[data-copy-release-status]');

releaseButton?.addEventListener('click', async () => {
    try {
        await navigator.clipboard.writeText(releaseButton.dataset.copyRelease);
        releaseStatus.textContent = 'Copied to clipboard';
    } catch {
        releaseStatus.textContent = 'Could not copy version details';
    }
});
