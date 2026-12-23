// assets/unsaved_changes.js
// Système générique de détection de modifications non sauvegardées.
// Réutilisable sur n'importe quel formulaire : détecte tout changement
// (texte, textarea, select, checkbox, fichier), y compris un retour manuel
// à la valeur d'origine (dans ce cas la barre se cache).
//
// Sauvegarde :
// - S'il y a un fichier sélectionné dans un input[type=file] du formulaire,
//   on garde une soumission classique (rechargement de page), car l'upload
//   d'image change l'affichage (aperçu, chemin, etc.).
// - Sinon, la sauvegarde se fait en AJAX (fetch) : le formulaire est envoyé
//   avec le champ caché "ajax_unsaved_save=1", le serveur répond en JSON
//   ({success, message}), et la page n'est jamais rechargée.

(function () {
    let registeredTrackers = [];

    function anyDirty() {
        return registeredTrackers.some(t => t.isDirtyNow());
    }

    window.addEventListener('beforeunload', function (e) {
        if (anyDirty()) {
            e.preventDefault();
            e.returnValue = '';
        }
    });

    function getOrCreateBar() {
        let bar = document.getElementById('unsaved-changes-bar');
        if (bar) return bar;

        bar = document.createElement('div');
        bar.id = 'unsaved-changes-bar';
        bar.className = 'unsaved-changes-bar';
        bar.innerHTML = `
            <span class="unsaved-changes-text">💾 N'oublie pas de sauvegarder tes modifications !</span>
            <div class="unsaved-changes-actions">
                <button type="button" class="unsaved-btn unsaved-btn-reset">Réinitialiser</button>
                <button type="button" class="unsaved-btn unsaved-btn-save">Enregistrer</button>
            </div>
        `;
        document.body.appendChild(bar);
        return bar;
    }

    // ── Petit toast de confirmation/erreur pour la sauvegarde AJAX ──
    function showSaveToast(text, type) {
        let toast = document.getElementById('unsaved-save-toast');
        if (!toast) {
            toast = document.createElement('div');
            toast.id = 'unsaved-save-toast';
            document.body.appendChild(toast);
        }
        toast.className = 'unsaved-save-toast ' + (type || 'success');
        toast.textContent = text;

        clearTimeout(toast._hideTimer);
        void toast.offsetWidth; // reflow pour rejouer la transition
        toast.classList.add('show');
        toast._hideTimer = setTimeout(() => {
            toast.classList.remove('show');
        }, 3000);
    }

    /**
     * options.form           : sélecteur CSS ou élément <form>
     * options.ignoreSelector : sélecteur des champs à ignorer (optionnel)
     * options.onReset        : callback après un reset (aperçus JS, etc.)
     * options.onDirtyChange  : callback à chaque changement d'état dirty/clean
     * options.onAjaxSuccess  : callback après une sauvegarde AJAX réussie (data JSON)
     */
    function initUnsavedChangesTracker(options) {
        options = options || {};
        const form = typeof options.form === 'string' ? document.querySelector(options.form) : options.form;
        if (!form) return null;

        const ignoreSelector = options.ignoreSelector || '[data-no-track]';
        const onReset = typeof options.onReset === 'function' ? options.onReset : function () {};
        const onDirtyChange = typeof options.onDirtyChange === 'function' ? options.onDirtyChange : function () {};
        const onAjaxSuccess = typeof options.onAjaxSuccess === 'function' ? options.onAjaxSuccess : function () {};

        let initialState = {};

        function fieldKey(el) {
            return el.name + (el.type === 'radio' ? ':' + el.value : '');
        }

        // form.elements inclut aussi les champs placés hors du <form> mais rattachés via form="id"
        function getFields() {
            return Array.from(form.elements).filter(el => {
                if (!el.matches('input, textarea, select')) return false;
                if (!el.name) return false;
                if (el.type === 'hidden') return false;
                if (el.type === 'submit' || el.type === 'button') return false;
                if (el.matches(ignoreSelector)) return false;
                return true;
            });
        }

        function snapshotValue(el) {
            if (el.type === 'checkbox' || el.type === 'radio') return el.checked ? '1' : '0';
            if (el.type === 'file') return '';
            return el.value;
        }

        function takeSnapshot() {
            initialState = {};
            getFields().forEach(el => {
                initialState[fieldKey(el)] = snapshotValue(el);
            });
        }

        function isDirtyNow() {
            return getFields().some(el => {
                if (el.type === 'file') {
                    return el.files && el.files.length > 0;
                }
                const key = fieldKey(el);
                if (initialState[key] === undefined) return false;
                return snapshotValue(el) !== initialState[key];
            });
        }

        // Un fichier a été sélectionné : on garde une soumission classique.
        function hasPendingFileUpload() {
            return Array.from(form.elements).filter(el => el.type === 'file')
                .some(el => el.files && el.files.length > 0);
        }

        const bar = getOrCreateBar();
        const btnReset = bar.querySelector('.unsaved-btn-reset');
        const btnSave = bar.querySelector('.unsaved-btn-save');

        function showBar() { bar.classList.add('visible'); }
        function hideBar() { bar.classList.remove('visible'); }

        function refresh() {
            const dirty = isDirtyNow();
            if (dirty) showBar(); else hideBar();
            onDirtyChange(dirty);
        }

        function resetForm() {
            getFields().forEach(el => {
                const key = fieldKey(el);
                if (initialState[key] === undefined) return;
                if (el.type === 'checkbox' || el.type === 'radio') {
                    el.checked = initialState[key] === '1';
                } else if (el.type === 'file') {
                    el.value = '';
                } else {
                    el.value = initialState[key];
                }
            });
            onReset();
            hideBar();
        }

        function submitClassic() {
            if (typeof form.requestSubmit === 'function') form.requestSubmit();
            else form.submit();
        }

        async function submitAjax() {
            const originalText = btnSave.textContent;
            btnSave.disabled = true;
            btnReset.disabled = true;
            btnSave.textContent = 'Enregistrement…';

            try {
                const fd = new FormData(form);
                fd.append('ajax_unsaved_save', '1');

                const resp = await fetch(form.getAttribute('action') || window.location.href, {
                    method: 'POST',
                    body: fd,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                });

                let data;
                try {
                    data = await resp.json();
                } catch (parseErr) {
                    throw new Error('Réponse serveur invalide.');
                }

                if (data.success) {
                    takeSnapshot();
                    hideBar();
                    showSaveToast(data.message || '✅ Modifications enregistrées.', 'success');
                    onAjaxSuccess(data);
                } else {
                    showSaveToast('❌ ' + (data.message || 'Erreur lors de l\'enregistrement.'), 'error');
                }
            } catch (err) {
                showSaveToast('❌ Erreur réseau lors de l\'enregistrement.', 'error');
            } finally {
                btnSave.disabled = false;
                btnReset.disabled = false;
                btnSave.textContent = originalText;
            }
        }

        function handleSave() {
            if (hasPendingFileUpload()) {
                submitClassic();
            } else {
                submitAjax();
            }
        }

        function bindBarActions() {
            btnReset.onclick = resetForm;
            btnSave.onclick = handleSave;
        }

        // Écoute au niveau du document pour capter aussi les champs rattachés hors du <form>
        document.addEventListener('input', (e) => { if (e.target.form === form) { bindBarActions(); refresh(); } });
        document.addEventListener('change', (e) => { if (e.target.form === form) { bindBarActions(); refresh(); } });

        takeSnapshot();

        const tracker = { isDirtyNow, resetForm, takeSnapshot, hideBar: hideBar, bindBarActions };
        registeredTrackers.push(tracker);
        return tracker;
    }

    window.initUnsavedChangesTracker = initUnsavedChangesTracker;
})();