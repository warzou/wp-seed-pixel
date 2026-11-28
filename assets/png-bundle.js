(function ($) {
    'use strict';
    $('#pixel-bundle-select').on('click', function () {
        var picker = wp.media({ title: 'Média PNG cible', multiple: false, library: { type: 'image/png' } });
        picker.on('select', function () {
            var media = picker.state().get('selection').first().toJSON();
            $('#pixel-bundle-media-id').val(media.id);
            $('#pixel-bundle-media-label').text(media.title + ' · ' + media.id);
        });
        picker.open();
    });
    var form = document.getElementById('pixel-bundle-install');
    if (!form) { return; }
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        var operation = event.submitter ? event.submitter.value : 'progress';
        var status = document.getElementById('pixel-bundle-status');
        var button = event.submitter;
        if (button) { button.disabled = true; }
        try {
            for (var count = 0; count < 80; count++) {
                var body = new FormData(form);
                body.set('operation', operation);
                status.textContent = operation === 'restore' ? 'Restauration en cours…' : 'Vérification et installation en cours…';
                var response = await fetch(form.action, { method: 'POST', body: body, credentials: 'same-origin' });
                var result = await response.json();
                if (!result.success) { throw new Error(result.data.message || result.data.code || 'Opération refusée'); }
                var state = result.data.state;
                if (state === 'applied' || state === 'restored') { window.location.reload(); return; }
                if (!['imported', 'preparing', 'awaiting_confirmation', 'admitting', 'approved'].includes(state)) {
                    throw new Error(result.data.error || 'L’opération nécessite une vérification.');
                }
                operation = 'progress';
            }
            throw new Error('Préparation conservée. Rechargez pour reprendre explicitement.');
        } catch (error) {
            status.textContent = error.message;
            if (button) { button.disabled = false; }
        }
    });
}(jQuery));
