(function () {
  const config = window.FAMA_PWA || {};
  const baseUrl = new URL(config.baseUrl || './', window.location.href);
  const installButton = document.getElementById('pwa-install-button');
  const userAgent = window.navigator.userAgent || '';
  const isAppleMobile = /iPhone|iPad|iPod/i.test(userAgent)
    || (userAgent.includes('Macintosh') && window.navigator.maxTouchPoints > 1);
  const isInstalled = window.navigator.standalone === true
    || window.matchMedia('(display-mode: standalone)').matches
    || window.matchMedia('(display-mode: fullscreen)').matches;
  let installPrompt = null;

  if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
      navigator.serviceWorker.register(new URL('service-worker.js', baseUrl).href, { scope: baseUrl.pathname })
        .catch(error => console.warn('FAMA app shell could not be registered.', error));
    });
  }

  function showInstallHelp() {
    let dialog = document.getElementById('pwa-install-help');
    if (!dialog) {
      const style = document.createElement('style');
      style.textContent = '.pwa-help-backdrop{position:fixed;inset:0;z-index:2000;display:grid;place-items:center;padding:1rem;background:rgba(12,24,42,.58)}.pwa-help-card{width:min(100%,430px);padding:1.4rem;border-radius:16px;background:#fff;color:#203047;box-shadow:0 20px 70px rgba(0,0,0,.25)}.pwa-help-card h2{margin:0 0 .65rem;font-size:1.2rem}.pwa-help-card p{margin:0 0 1rem;line-height:1.55}.pwa-help-card .pwa-help-note{padding:.75rem;border-radius:10px;background:#f0f5ff;color:#344d70;font-size:.9rem}.pwa-help-card button{min-width:100px}';
      document.head.appendChild(style);
      dialog = document.createElement('div');
      dialog.id = 'pwa-install-help';
      dialog.className = 'pwa-help-backdrop';
      dialog.setAttribute('role', 'presentation');
      dialog.innerHTML = '<section class="pwa-help-card" role="dialog" aria-modal="true" aria-labelledby="pwa-help-title"><h2 id="pwa-help-title">Add FAMAIIS to your phone</h2><p class="pwa-help-instructions"></p><p class="pwa-help-note" hidden></p><div class="text-end"><button type="button" class="btn btn-primary pwa-help-close">Got it</button></div></section>';
      dialog.addEventListener('click', event => {
        if (event.target === dialog || event.target.closest('.pwa-help-close')) dialog.remove();
      });
      document.body.appendChild(dialog);
    }

    const instructions = dialog.querySelector('.pwa-help-instructions');
    instructions.textContent = isAppleMobile
      ? 'In Safari, tap the Share button, choose “Add to Home Screen”, then tap “Add”. If you opened this page in another iPhone browser, open it in Safari first.'
      : 'Open your browser menu and choose “Install app”, “Install”, or “Add to Home Screen”. The wording depends on your browser.';

    const note = dialog.querySelector('.pwa-help-note');
    const needsHostedAddress = !window.isSecureContext
      || /^(localhost|127(?:\.\d{1,3}){3}|\[::1\])$/i.test(window.location.hostname);
    note.hidden = !needsHostedAddress;
    if (needsHostedAddress) {
      note.textContent = 'For installation on a phone, open the school site using its HTTPS address. “localhost” only refers to the device you are using.';
    }
    dialog.querySelector('.pwa-help-close').focus();
  }

  if (installButton) {
    installButton.hidden = isInstalled;
    installButton.textContent = isAppleMobile ? 'Add to Home Screen' : 'Install app';
    installButton.addEventListener('click', async () => {
      if (!installPrompt) {
        showInstallHelp();
        return;
      }

      installPrompt.prompt();
      await installPrompt.userChoice;
      installPrompt = null;
    });
  }

  window.addEventListener('beforeinstallprompt', event => {
    event.preventDefault();
    installPrompt = event;
    if (installButton && !isInstalled) installButton.hidden = false;
  });

  window.addEventListener('appinstalled', () => {
    installPrompt = null;
    if (installButton) installButton.hidden = true;
  });
})();
