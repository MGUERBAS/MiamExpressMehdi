<!-- slider_son.php -->

<div id="volume-widget">
  <button id="volume-button">🔊</button>
  <input type="range" id="volume-slider" min="0" max="1" step="0.01" value="1">
</div>
<link rel="stylesheet" href="slider_son.css">
<script>
window.fhGetSfxVolumeFactor = function () {
    try {
        if (localStorage.getItem('foodhub_muted') === 'true') return 0;
        const saved = localStorage.getItem('foodhub_volume');
        return saved !== null ? parseFloat(saved) : 1;
    } catch (e) {
        return 1;
    }
};
document.addEventListener("DOMContentLoaded", () => {
    const audio = document.getElementById("player", 'audio');
    const slider = document.getElementById("volume-slider");
    const btn = document.getElementById("volume-button");

    if(!audio || !slider || !btn) return;

    // Clé de stockage (constantes)
    const VOLUME_KEY = 'foodhub_volume';
    const MUTE_KEY = 'foodhub_muted';

    // Fonction pour sauvegarder le volume
    function saveVolume(volume) {
        try {
            localStorage.setItem(VOLUME_KEY, volume.toString());
        } catch(e) {
            console.warn('Impossible de sauvegarder le volume:', e);
        }
    }

    // Fonction pour sauvegarder l'état mute
    function saveMuteState(isMuted) {
        try {
            localStorage.setItem(MUTE_KEY, isMuted.toString());
        } catch(e) {
            console.warn('Impossible de sauvegarder l\'état mute:', e);
        }
    }

    // Fonction pour charger le volume
    function loadVolume() {
        try {
            const savedVolume = localStorage.getItem(VOLUME_KEY);
            const savedMuted = localStorage.getItem(MUTE_KEY);
            
            // Restaurer le volume
            if (savedVolume !== null) {
                const volume = parseFloat(savedVolume);
                audio.volume = volume;
                slider.value = volume;
            } else {
                // Volume par défaut
                audio.volume = 1;
                slider.value = 1;
            }

            // Restaurer l'état mute
            if (savedMuted === 'true') {
                btn.dataset.lastVol = audio.volume.toString();
                audio.volume = 0;
                slider.value = 0;
                btn.textContent = "🔇";
            } else {
                btn.textContent = audio.volume > 0 ? "🔊" : "🔇";
            }
        } catch(e) {
            console.warn('Impossible de charger le volume:', e);
            // Valeur par défaut en cas d'erreur
            audio.volume = 1;
            slider.value = 1;
        }
    }

    // Charger le volume au démarrage
    loadVolume();

    // Sauvegarder quand le slider change
    slider.addEventListener("input", () => {
        const volume = parseFloat(slider.value);
        audio.volume = volume;
        btn.textContent = volume > 0 ? "🔊" : "🔇";
        
        // Sauvegarder le nouveau volume
        saveVolume(volume);
        
        // Si on remonte le volume, on n'est plus mute
        if (volume > 0) {
            saveMuteState(false);
        }
    });

    // Bouton mute/unmute
    btn.addEventListener("click", () => {
        if(audio.volume > 0){
            // Mute
            btn.dataset.lastVol = audio.volume.toString();
            audio.volume = 0;
            slider.value = 0;
            btn.textContent = "🔇";
            saveMuteState(true);
        } else {
            // Unmute
            let restore = parseFloat(btn.dataset.lastVol || localStorage.getItem(VOLUME_KEY) || 1);
            audio.volume = restore;
            slider.value = restore;
            btn.textContent = "🔊";
            saveVolume(restore);
            saveMuteState(false);
        }
    });

    // Sauvegarder avant de quitter la page
    window.addEventListener('beforeunload', () => {
        saveVolume(audio.volume);
        saveMuteState(audio.volume === 0);
    });
});

window.addEventListener('pageshow', function(event) {
    if (event.persisted) {
        const player = document.getElementById('player');
        if (player) {
            player.play().catch(() => {});
        }
    }
});
</script>


<?php
    // Inclure le widget notifs forum (sauf pages exclues)
    $page_courante = basename($_SERVER['PHP_SELF'] ?? '');
    $pages_sans_notifs = ['vendor_edit_restaurant.php', 'media_player.php', 'login.php'];
    if (!in_array($page_courante, $pages_sans_notifs) && isset($_SESSION['user_id'])) {
        include 'widget_notifs_forum.php';
    }
?>