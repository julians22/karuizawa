const dashboard = document.getElementById('crew-incoming');

document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-shipment-copy]');
    if (!button) return;
    const message = document.querySelector('[data-shipment-copy-message]');
    try {
        if (!navigator.clipboard) throw new Error('Clipboard unavailable');
        await navigator.clipboard.writeText(button.dataset.shipmentCopy);
        message.textContent = 'ID copied.';
        message.className = 'alert alert-success';
    } catch (error) {
        console.error(error);
        message.textContent = 'Copy failed. Select the ID and copy it manually.';
        message.className = 'alert alert-danger';
    }
});

if (dashboard) {
    const count = dashboard.querySelector('[data-crew-count]');
    const message = dashboard.querySelector('[data-crew-message]');

    const showMessage = (text, isError = false) => {
        message.textContent = text;
        message.className = `alert ${isError ? 'alert-danger' : 'alert-success'}`;
    };

    const refreshCount = async () => {
        try {
            const response = await fetch(dashboard.dataset.countUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' }
            });
            if (!response.ok) throw new Error(`Pending count request failed (${response.status}).`);
            count.textContent = (await response.json()).count;
        } catch (error) {
            console.error(error);
            count.textContent = 'Unavailable';
        }
    };

    window.addEventListener('crew-orders-changed', (event) => {
        showMessage(event.detail.message);
        refreshCount();
    });
    window.addEventListener('crew-orders-error', (event) => {
        showMessage(event.detail.message, true);
        refreshCount();
    });
    document.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-crew-copy]');
        if (!button) return;
        try {
            if (!navigator.clipboard) throw new Error('Clipboard unavailable');
            await navigator.clipboard.writeText(button.dataset.crewCopy);
            showMessage('ID copied.');
        } catch (error) {
            console.error(error);
            showMessage('Copy failed. Select the ID and copy it manually.', true);
        }
    });

    refreshCount();
    setInterval(() => {
        if (document.hidden || document.querySelector('[data-crew-process][disabled]')) return;
        refreshCount();
        window.Livewire?.dispatch('refresh-crew-orders');
    }, 30000);
}
