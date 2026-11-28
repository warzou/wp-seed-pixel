/* global wpSeedPixelMedia */
document.addEventListener('change', event => {
    if (event.target.matches('.pixel-approved-png-approval')) {
        const button = event.target.closest('.pixel-approved-png-consent').querySelector('button[data-operation="approved_png_start"]');
        button.disabled = !event.target.checked || button.dataset.available !== '1';
        return;
    }
    if (event.target.matches('.pixel-png-approval')) {
        event.target.closest('.pixel-png-consent').querySelector('button').disabled = !event.target.checked;
        return;
    }
    if (!event.target.matches('.pixel-delete-approval')) return;
    event.target.closest('.pixel-delete-confirmation').querySelector('button').disabled = !event.target.checked;
});
document.addEventListener('click', async event => {
    const button = event.target.closest('.pixel-regenerate');
    if (!button || button.disabled || button.dataset.pixelBusy === '1') return;
    const panel = button.closest('.pixel-media-panel');
    const status = button.parentElement.querySelector('.pixel-media-status');
    const wasFocused = document.activeElement === button;
    const request = async (operation, values = {}) => {
        const body = new URLSearchParams({action: 'wp_seed_pixel', nonce: wpSeedPixelMedia.nonce, operation, ...values});
        const response = await fetch(wpSeedPixelMedia.url, {method: 'POST', credentials: 'same-origin', body});
        const result = await response.json();
        if (!result.success) throw new Error(result.data?.message || wpSeedPixelMedia.failed);
        return result.data;
    };
    button.dataset.pixelBusy = '1';
    button.setAttribute('aria-disabled', 'true');
    status.textContent = wpSeedPixelMedia.processing;
    try {
        const operation = button.dataset.operation || 'image_start';
        const approval = operation === 'image_purge' && button.closest('details').querySelector('.pixel-delete-approval').checked
            || operation === 'png_metadata_start' && button.closest('details').querySelector('.pixel-png-approval').checked
            || operation === 'approved_png_start' && button.closest('details').querySelector('.pixel-approved-png-approval').checked;
        let state = await request(operation, {attachment_id: button.dataset.id, generation: button.dataset.generation || '', source_sha256: button.dataset.sourceSha256 || '', confirmed: approval ? '1' : '0'});
        if (operation === 'approved_png_preflight') {
            const output = button.closest('details').querySelector('.pixel-authorization-draft');
            output.value = JSON.stringify(state.authorization, null, 2);
            output.hidden = false;
            status.textContent = 'Précontrôle en lecture seule. Autorisation serveur distincte requise.';
            return;
        }
        if (operation === 'png_metadata_start' || operation === 'approved_png_start') {
            for (let step = 0; state.status === 'running' && step < 12; step++) {
                state = await request(operation === 'approved_png_start' ? 'approved_png_step' : 'png_metadata_step', {attachment_id: button.dataset.id, job_id: String(state.id)});
            }
            if (state.status !== 'completed') throw new Error(`${wpSeedPixelMedia.failed} (${state.error_code || state.status})`);
            state = await request('image_panel', {attachment_id: button.dataset.id});
        }
        if (operation === 'image_start') {
            while (state.status !== 'complete') {
                state = await request(state.phase === 'ready' ? 'native_start' : 'native_step', {job_id: String(state.id)});
                if (state.status === 'paused' && state.phase !== 'ready') throw new Error(wpSeedPixelMedia.failed);
            }
            state = await request('image_panel', {attachment_id: button.dataset.id});
        }
        if (panel && state.panel) {
            const holder = document.createElement('div');
            holder.innerHTML = state.panel;
            const next = holder.firstElementChild;
            panel.replaceWith(next);
            if (wasFocused) (next.querySelector('button:not(:disabled)') || next).focus();
        } else {
            const data = await request('image_panel', {attachment_id: button.dataset.id});
            const holder = document.createElement('div'); holder.innerHTML = data.panel;
            const label = holder.querySelector('.pixel-state') || holder.querySelector('.pixel-media-current');
            status.textContent = label?.textContent || '';
            button.hidden = true;
            const row = button.closest('tr');
            const cell = row?.querySelector('.column-wp_seed_pixel .pixel-state');
            if (cell) cell.textContent = label?.textContent || '';
        }
    } catch (error) { status.textContent = error.message; }
    finally {
        delete button.dataset.pixelBusy;
        button.removeAttribute('aria-disabled');
        if (wasFocused && button.isConnected) button.focus();
    }
});
