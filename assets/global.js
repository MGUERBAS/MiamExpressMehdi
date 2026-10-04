if ("serviceWorker" in navigator) {
    navigator.serviceWorker.register("/sw.js")
        .then(registration => {
            console.log("FoodHub Service Worker actif :", registration.scope);
        })
        .catch(error => {
            console.error("Erreur Service Worker :", error);
        });
}