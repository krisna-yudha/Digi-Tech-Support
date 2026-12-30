/**
 * Helper Web Push & PWA Service Worker untuk Notifikasi AUX (Mobile & Desktop).
 */

function urlBase64ToUint8Array(base64String) {
  const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
  const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
  const rawData = window.atob(base64);
  const outputArray = new Uint8Array(rawData.length);
  for (let i = 0; i < rawData.length; i += 1) {
    outputArray[i] = rawData.charCodeAt(i);
  }
  return outputArray;
}

function uint8ArrayToBase64Url(buffer) {
  const bytes = new Uint8Array(buffer);
  let binary = '';
  for (let i = 0; i < bytes.byteLength; i += 1) {
    binary += String.fromCharCode(bytes[i]);
  }
  return window.btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}

function buildDeviceLabel() {
  if (typeof navigator === 'undefined') return 'Browser';
  const ua = navigator.userAgent || '';
  if (/Android/i.test(ua)) return 'Android Browser';
  if (/iPhone|iPad|iPod/i.test(ua)) return 'iOS Safari PWA';
  if (/Edg\//i.test(ua)) return 'Desktop Edge';
  if (/Chrome\//i.test(ua)) return 'Desktop Chrome';
  if (/Firefox\//i.test(ua)) return 'Firefox';
  return 'Web Browser';
}

export function getPushEnvironment() {
  if (typeof window === 'undefined' || typeof navigator === 'undefined') {
    return {
      supported: false,
      permission: 'default',
      needsHttps: false,
      needsIosInstall: false,
    };
  }

  const ua = navigator.userAgent || '';
  const isIos = /iPad|iPhone|iPod/i.test(ua)
    || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  const isStandalone = window.matchMedia?.('(display-mode: standalone)')?.matches
    || navigator.standalone === true;

  const isLocalhost = ['localhost', '127.0.0.1', '[::1]'].includes(window.location.hostname);
  const needsHttps = !window.isSecureContext && !isLocalhost;
  const needsIosInstall = isIos && !isStandalone;

  const supported = Boolean(
    !needsHttps
    && 'serviceWorker' in navigator
    && 'PushManager' in window
    && 'Notification' in window
    && !needsIosInstall
  );

  const permission = 'Notification' in window ? Notification.permission : 'default';

  return {
    supported,
    permission,
    needsHttps,
    needsIosInstall,
  };
}

export async function registerAuxServiceWorker() {
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator)) {
    return null;
  }
  const existing = await navigator.serviceWorker.getRegistration('/');
  if (existing) {
    existing.update().catch(() => {});
    return navigator.serviceWorker.ready;
  }
  await navigator.serviceWorker.register('/sw.js', { scope: '/' });
  return navigator.serviceWorker.ready;
}

export async function syncExistingSubscriptionIfGranted(apiClient) {
  const env = getPushEnvironment();
  if (!env.supported || env.permission !== 'granted') {
    return { isSubscribed: false, endpoint: null };
  }
  try {
    const registration = await registerAuxServiceWorker();
    if (!registration?.pushManager) {
      return { isSubscribed: false, endpoint: null };
    }
    const sub = await registration.pushManager.getSubscription();
    if (!sub) {
      return { isSubscribed: false, endpoint: null };
    }
    const json = sub.toJSON();
    if (!json?.endpoint || !json?.keys?.p256dh || !json?.keys?.auth) {
      return { isSubscribed: false, endpoint: null };
    }
    await apiClient.post('/push/subscribe', {
      endpoint: json.endpoint,
      keys: {
        p256dh: json.keys.p256dh,
        auth: json.keys.auth,
      },
      contentEncoding: 'aes128gcm',
      deviceLabel: buildDeviceLabel(),
    });
    return { isSubscribed: true, endpoint: json.endpoint };
  } catch {
    return { isSubscribed: false, endpoint: null };
  }
}

export async function enableWebPush(apiClient) {
  const env = getPushEnvironment();
  if (env.needsIosInstall) {
    return { ok: false, message: 'Di iPhone, tekan Share -> Add to Home Screen terlebih dahulu.' };
  }
  if (env.needsHttps) {
    return { ok: false, message: 'Notifikasi Web Push memerlukan koneksi HTTPS.' };
  }
  if (!env.supported) {
    return { ok: false, message: 'Browser ini belum mendukung Web Push Notification.' };
  }

  let permission = Notification.permission;
  if (permission === 'default') {
    permission = await Notification.requestPermission();
  }
  if (permission !== 'granted') {
    return {
      ok: false,
      message: permission === 'denied'
        ? 'Izin notifikasi diblokir. Buka pengaturan browser lalu izinkan notifikasi.'
        : 'Izin notifikasi belum diberikan.',
    };
  }

  try {
    const registration = await registerAuxServiceWorker();
    if (!registration?.pushManager) {
      return { ok: false, message: 'Service Worker PushManager tidak tersedia.' };
    }

    const { data } = await apiClient.get('/push/vapid-public-key');
    const serverPublicKey = String(data?.publicKey || '').trim();
    if (!serverPublicKey) {
      return { ok: false, message: 'VAPID public key server tidak ditemukan.' };
    }

    const appServerKey = urlBase64ToUint8Array(serverPublicKey);

    let subscription = await registration.pushManager.getSubscription();
    if (subscription?.options?.applicationServerKey) {
      const existingB64 = uint8ArrayToBase64Url(subscription.options.applicationServerKey);
      if (existingB64 !== serverPublicKey) {
        await subscription.unsubscribe().catch(() => {});
        subscription = null;
      }
    }

    if (!subscription) {
      subscription = await registration.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: appServerKey,
      });
    }

    const subJson = subscription.toJSON();
    await apiClient.post('/push/subscribe', {
      endpoint: subJson.endpoint,
      keys: {
        p256dh: subJson.keys.p256dh,
        auth: subJson.keys.auth,
      },
      contentEncoding: 'aes128gcm',
      deviceLabel: buildDeviceLabel(),
    });

    return { ok: true, endpoint: subJson.endpoint };
  } catch (err) {
    const detail = err?.response?.data?.message || err?.message || 'Gagal mendaftarkan perangkat ke Web Push.';
    return { ok: false, message: detail };
  }
}

export async function disableWebPush(apiClient) {
  try {
    if (typeof navigator !== 'undefined' && 'serviceWorker' in navigator) {
      const registration = await navigator.serviceWorker.getRegistration('/');
      const sub = registration?.pushManager ? await registration.pushManager.getSubscription() : null;
      const endpoint = sub?.endpoint || null;
      if (sub) {
        await sub.unsubscribe().catch(() => {});
      }
      await apiClient.post('/push/unsubscribe', endpoint ? { endpoint } : {});
    }
    return { ok: true };
  } catch {
    return { ok: false };
  }
}

export async function sendTestPush(apiClient) {
  try {
    let endpoint = null;
    if (typeof navigator !== 'undefined' && 'serviceWorker' in navigator) {
      const registration = await navigator.serviceWorker.getRegistration('/');
      const sub = registration?.pushManager ? await registration.pushManager.getSubscription() : null;
      endpoint = sub?.endpoint || null;
    }

    const { data } = await apiClient.post('/push/test', endpoint ? { endpoint } : {});
    if (data?.success) {
      return { ok: true, delivered: data.delivered || 1 };
    }
    return {
      ok: false,
      message: data?.error || data?.message || 'Gagal mengirim push ke layanan browser.',
    };
  } catch (err) {
    return {
      ok: false,
      message: err?.response?.data?.message || err?.message || 'Gagal mengirim tes notifikasi.',
    };
  }
}

export async function showLocalAuxNotification(payload) {
  if (typeof window === 'undefined' || !('Notification' in window)) return;
  if (Notification.permission !== 'granted') return;

  const title = payload.title || 'WORKHUB AUX Alert';
  const options = {
    body: payload.body || '',
    icon: '/favicon.png',
    badge: '/favicon.png',
    tag: payload.tag || 'workhub-aux-alert',
    renotify: Boolean(payload.renotify ?? true),
    requireInteraction: Boolean(payload.requireInteraction ?? false),
    vibrate: payload.type === 'aux-overtime' ? [260, 120, 260, 120, 320] : [200, 100, 200],
    data: {
      url: payload.url || '/agent-dashboard?aux=open',
      type: payload.type || 'aux-info',
    },
  };

  try {
    if ('serviceWorker' in navigator) {
      const reg = await registerAuxServiceWorker();
      if (reg && typeof reg.showNotification === 'function') {
        await reg.showNotification(title, options);
        return;
      }
    }
  } catch {
    // Fallback Notification API standar
  }

  try {
    // eslint-disable-next-line no-new
    new Notification(title, options);
  } catch {
    // Browser memblokir inline Notification constructor
  }
}
