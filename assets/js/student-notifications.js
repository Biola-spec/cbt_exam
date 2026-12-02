(function () {
  const config = window.FAMA_PWA || {};
  const root = document.getElementById('student-notification-root');
  if (!root || !config.loggedInStudent) return;
  const base = config.baseUrl || './';
  const feedUrl = base + 'api/notifications/feed.php';
  const subscribeUrl = base + 'api/notifications/subscribe.php';
  const unsubscribeUrl = base + 'api/notifications/unsubscribe.php';
  const list = document.getElementById('student-notification-list');
  const badge = document.getElementById('student-notification-count');
  const status = document.getElementById('student-notification-status');
  const enable = document.getElementById('student-notification-enable');
  const soundButton = document.getElementById('student-notification-sound');
  let csrf = '';
  let firstLoad = true;
  let audioContext = null;
  const soundKey = 'fama-cbt-notification-sound';
  let soundOn = localStorage.getItem(soundKey) === 'on';
  soundButton.textContent = 'Sound: ' + (soundOn ? 'on' : 'off');
  soundButton.setAttribute('aria-pressed', String(soundOn));

  function escapeHtml(value) {
    return String(value || '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  }
  function playTone() {
    if (!soundOn) return;
    try {
      audioContext = audioContext || new (window.AudioContext || window.webkitAudioContext)();
      if (audioContext.state === 'suspended') audioContext.resume();
      const oscillator = audioContext.createOscillator();
      const gain = audioContext.createGain();
      oscillator.type = 'sine'; oscillator.frequency.value = 880;
      gain.gain.setValueAtTime(0.0001, audioContext.currentTime);
      gain.gain.exponentialRampToValueAtTime(0.13, audioContext.currentTime + 0.02);
      gain.gain.exponentialRampToValueAtTime(0.0001, audioContext.currentTime + 0.34);
      oscillator.connect(gain); gain.connect(audioContext.destination);
      oscillator.start(); oscillator.stop(audioContext.currentTime + 0.35);
    } catch (_) { /* Audio may be disabled by browser policy. */ }
  }
  async function send(action, id) {
    return fetch(feedUrl, { method: 'POST', credentials: 'same-origin', headers: {'Content-Type':'application/json','X-CSRF-Token':csrf}, body: JSON.stringify({action, id}) });
  }
  function render(items) {
    if (!items.length) { list.innerHTML = '<p class="text-muted small mb-0">No notifications yet.</p>'; return; }
    list.innerHTML = items.map(item => `<a href="${base + escapeHtml(item.action_url)}" class="student-notification-item${item.read_at ? '' : ' is-unread'}" data-notification-id="${Number(item.id)}"><strong>${escapeHtml(item.title)}</strong><span>${escapeHtml(item.body)}</span><small>${escapeHtml(item.created_at)}</small></a>`).join('');
  }
  async function refresh() {
    if (document.hidden) return;
    try {
      const response = await fetch(feedUrl, {credentials:'same-origin', cache:'no-store'});
      if (!response.ok) {
        if (response.status === 503) status.textContent = 'Notification storage is not installed yet. Ask the administrator to finish the server setup.';
        return;
      }
      const data = await response.json();
      csrf = data.csrf || csrf;
      render(data.items || []);
      const count = Number(data.unread_count || 0);
      badge.textContent = count > 99 ? '99+' : String(count);
      badge.hidden = count < 1;
      const latest = Number(data.latest_id || 0);
      const previous = Number(localStorage.getItem('fama-cbt-last-notification') || 0);
      if (!firstLoad && latest > previous && previous > 0) playTone();
      if (latest > previous) localStorage.setItem('fama-cbt-last-notification', String(latest));
      firstLoad = false;
    } catch (_) { /* Keep the rest of the portal usable if the network is down. */ }
  }
  list.addEventListener('click', async event => {
    const item = event.target.closest('[data-notification-id]');
    if (!item) return;
    if (!item.classList.contains('is-unread') || !csrf) return;
    event.preventDefault();
    try { await send('read', Number(item.dataset.notificationId)); } catch (_) {}
    window.location.href = item.href;
  });
  document.getElementById('student-notification-read-all').addEventListener('click', async () => {
    if (!csrf) return;
    try { await send('read_all'); await refresh(); } catch (_) {}
  });
  soundButton.addEventListener('click', () => {
    soundOn = !soundOn;
    localStorage.setItem(soundKey, soundOn ? 'on' : 'off');
    soundButton.textContent = 'Sound: ' + (soundOn ? 'on' : 'off');
    soundButton.setAttribute('aria-pressed', String(soundOn));
    if (soundOn) playTone();
  });
  async function enablePush() {
    if (!('Notification' in window) || !('PushManager' in window) || !('serviceWorker' in navigator)) {
      status.textContent = 'This browser supports in-site alerts, but not background push notifications.';
      return;
    }
    if (!window.isSecureContext) {
      status.textContent = 'Background alerts require the secure HTTPS website.';
      return;
    }
    if (!config.pushPublicKey) {
      status.textContent = 'Background alerts are not configured on the server yet. In-site alerts remain available.';
      return;
    }
    try {
      const permission = await Notification.requestPermission();
      if (permission !== 'granted') { status.textContent = 'Browser notification permission was not granted.'; return; }
      const registration = await navigator.serviceWorker.ready;
      let subscription = await registration.pushManager.getSubscription();
      if (!subscription) subscription = await registration.pushManager.subscribe({userVisibleOnly:true, applicationServerKey:decodeKey(config.pushPublicKey)});
      const response = await fetch(subscribeUrl, {method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(subscription.toJSON())});
      if (!response.ok) throw new Error('Subscription could not be saved.');
      status.textContent = 'Background alerts are enabled for this browser.';
      enable.textContent = 'Alerts enabled';
    } catch (_) { status.textContent = 'Could not enable background alerts. Check the browser permission and try again.'; }
  }
  function decodeKey(value) {
    const padding = '='.repeat((4 - value.length % 4) % 4);
    const raw = atob((value + padding).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from(raw, character => character.charCodeAt(0));
  }
  enable.addEventListener('click', enablePush);
  if ('serviceWorker' in navigator) navigator.serviceWorker.addEventListener('message', event => {
    if (event.data?.type === 'FAMA_PUSH_NOTIFICATION') { playTone(); refresh(); }
  });
  refresh();
  window.setInterval(refresh, 30000);
})();
