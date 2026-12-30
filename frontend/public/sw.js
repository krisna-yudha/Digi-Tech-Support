/* Service Worker WORKHUB - Web Push Alert AUX (Mobile & Desktop) */

self.addEventListener('install', (event) => {
  event.waitUntil(self.skipWaiting());
});

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim());
});

self.addEventListener('push', (event) => {
  let payload = {};
  if (event.data) {
    try {
      payload = event.data.json();
    } catch {
      payload = {
        title: 'WORKHUB AUX Alert',
        body: event.data.text() || 'Periksa sisa waktu AUX Anda.',
      };
    }
  }

  const title = payload.title || 'WORKHUB AUX Alert';
  const type = payload.type || 'aux-info';
  const vibrate = type === 'aux-overtime'
    ? [260, 120, 260, 120, 320]
    : [200, 100, 200];

  const options = {
    body: payload.body || 'Periksa sisa waktu istirahat AUX Anda.',
    icon: '/favicon.png',
    badge: '/favicon.png',
    tag: payload.tag || 'workhub-aux-alert',
    renotify: Boolean(payload.renotify ?? true),
    requireInteraction: Boolean(payload.requireInteraction ?? (type !== 'aux-start')),
    vibrate,
    data: {
      url: payload.url || '/agent-dashboard?aux=open',
      type,
    },
    actions: [
      { action: 'open', title: 'Buka Stopwatch AUX' },
    ],
  };

  event.waitUntil((async () => {
    await self.registration.showNotification(title, options);
    const windowClients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    windowClients.forEach((client) => {
      client.postMessage({ type: 'AUX_PUSH_RECEIVED', payload });
    });
  })());
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const targetPath = (event.notification.data && event.notification.data.url) || '/agent-dashboard?aux=open';

  event.waitUntil((async () => {
    const allClients = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    const targetUrl = new URL(targetPath, self.location.origin).href;

    for (const client of allClients) {
      if (client.url.startsWith(self.location.origin)) {
        await client.focus();
        if ('navigate' in client) {
          try {
            await client.navigate(targetUrl);
          } catch {
            // Abaikan jika navigate gagal pada tab tertentu
          }
        }
        return;
      }
    }
    if (self.clients.openWindow) {
      await self.clients.openWindow(targetUrl);
    }
  })());
});
