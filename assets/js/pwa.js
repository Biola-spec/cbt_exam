(function () {
  const config = window.FAMA_PWA || {};
  const base = config.baseUrl || './';
  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => navigator.serviceWorker.register(base + 'service-worker.js', { scope: base }).catch(() => {}));
  }

  const installButton = document.getElementById('pwa-install-button');
  let installPrompt = null;
  window.addEventListener('beforeinstallprompt', event => {
    event.preventDefault();
    installPrompt = event;
    if (installButton) installButton.hidden = false;
  });
  window.addEventListener('appinstalled', () => {
    installPrompt = null;
    if (installButton) installButton.hidden = true;
  });
  if (installButton) {
    installButton.addEventListener('click', async () => {
      if (!installPrompt) {
        alert('To install, open your browser menu and choose Install app, Add to Home Screen, or Add to Dock.');
        return;
      }
      installPrompt.prompt();
      await installPrompt.userChoice;
      installPrompt = null;
      installButton.hidden = true;
    });
    if (window.matchMedia('(display-mode: standalone)').matches || navigator.standalone) installButton.hidden = true;
  }
})();
